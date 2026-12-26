<?php

namespace App\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReturnsController
{
    public function index(Workspace $workspace, int $sale)
    {
        $workspace->authorizeAnyPermission(['sales.read', 'payments.read']);
        $workspace->operations('sales')->where('id', $sale)->firstOrFail();

        return $workspace->operations('sale_returns')->where('sale_id', $sale)->orderByDesc('id')->paginate(50)
            ->through(fn (object $return) => $this->details($workspace, $return));
    }

    public function create(Request $request, Workspace $workspace, InventoryController $inventory, int $sale)
    {
        $workspace->authorizePermission('refunds.request');
        if ($workspace->capabilities()->refund_requires_manager) {
            $workspace->authorizePermission('refunds.approve');
        }
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'shift_id' => ['required', 'integer', $workspace->exists('register_shifts')],
            'refund_method' => 'required|in:cash,mpesa,card,bank_transfer,credit,gift_card',
            'payment_id' => ['sometimes', 'required', 'integer', $workspace->exists('payments')],
            'reference' => 'nullable|string|max:160',
            'restock' => 'sometimes|boolean',
            'note' => 'nullable|string|max:255',
            'items' => 'required|array|list|min:1|max:100',
            'items.*' => 'required|array:product_id,quantity,weight',
            'items.*.product_id' => 'required|integer|distinct',
            'items.*.quantity' => 'sometimes|required|integer|between:1,10000',
            'items.*.weight' => 'sometimes|required|numeric|gt:0|lte:10000',
        ]);
        $data['items'] = $this->normalizeReturnItems($data['items']);
        $hash = hash('sha256', json_encode([
            (int) $sale,
            (int) $data['shift_id'],
            $data['refund_method'],
            (int) ($data['payment_id'] ?? 0),
            $data['reference'] ?? null,
            (bool) ($data['restock'] ?? false),
            $data['note'] ?? null,
            $data['items'],
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $workspace, $inventory, $sale, $data, $hash) {
            DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->first();
            $existing = $workspace->records('sale_returns')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing !== null) {
                abort_unless(
                    (int) $existing->user_id === (int) $workspace->user->id && hash_equals($existing->request_hash, $hash),
                    409,
                    'The return key is already in use.',
                );
                $request->attributes->set('audit_replay', true);

                return response()->json($this->details($workspace, $existing));
            }

            $saleRecord = $workspace->operations('sales')->where('id', $sale)->lockForUpdate()->firstOrFail();
            $shift = $workspace->operations('register_shifts')->where('id', $data['shift_id'])->lockForUpdate()->firstOrFail();
            abort_if(
                $shift->closed_at !== null || (int) $shift->branch_id !== (int) $saleRecord->branch_id
                    || (int) $shift->user_id !== (int) $workspace->user->id,
                409,
                'The shift is not open for this user and sale branch.',
            );
            $originalItems = collect(json_decode($saleRecord->items, true))->keyBy('product_id');
            $alreadyReturned = DB::table('sale_return_items')
                ->where('shop_id', $workspace->shop)->where('sale_id', $saleRecord->id)
                ->select('product_id')
                ->selectRaw('sum(quantity) AS quantity, sum(tax_minor)::bigint AS tax_minor')
                ->groupBy('product_id')->get()->keyBy('product_id');
            $requestedSubtotal = 0;
            $requestedTax = 0;
            $hasLineTax = true;
            $fullyReturned = true;
            $lines = [];
            foreach ($data['items'] as $item) {
                $original = $originalItems->get($item['product_id']);
                if ($original === null) {
                    throw ValidationException::withMessages(['items' => 'A returned product was not on the original sale.']);
                }
                $weighed = isset($original['weight']);
                if ($weighed !== isset($item['weight']) || $weighed === isset($item['quantity'])) {
                    throw ValidationException::withMessages(['items' => 'Return a weighed item by weight and a counted item by quantity.']);
                }
                $originalMilli = $weighed
                    ? $this->toMilli($original['weight'])
                    : ((int) $original['quantity'] * 1000);
                $returnedMilli = $this->toMilli($alreadyReturned->get($item['product_id'])->quantity ?? 0);
                $requestedMilli = $weighed
                    ? $this->toMilli($item['weight'])
                    : ((int) $item['quantity'] * 1000);
                $remainingMilli = $originalMilli - $returnedMilli;
                if ($requestedMilli > $remainingMilli) {
                    throw ValidationException::withMessages([
                        'items' => "The return exceeds the remaining quantity or weight for product {$item['product_id']}.",
                    ]);
                }
                $netLineTotal = (int) ($original['discounted_total_minor']
                    ?? ((int) $original['price_minor'] * ($weighed ? $originalMilli : intdiv($originalMilli, 1000))));
                $lineSubtotal = $this->multiplyDivide(
                    $netLineTotal,
                    $returnedMilli + $requestedMilli,
                    $originalMilli,
                ) - $this->multiplyDivide($netLineTotal, $returnedMilli, $originalMilli);
                $lineTax = null;
                if (array_key_exists('tax_minor', $original)) {
                    $originalLineTax = (int) $original['tax_minor'];
                    $lineTax = $this->multiplyDivide(
                        $originalLineTax,
                        $returnedMilli + $requestedMilli,
                        $originalMilli,
                    ) - $this->multiplyDivide($originalLineTax, $returnedMilli, $originalMilli);
                    $requestedTax += $lineTax;
                } else {
                    $hasLineTax = false;
                }
                $pointsRestored = $this->proportionalReturn(
                    (int) ($original['loyalty_points_redeemed'] ?? 0),
                    $returnedMilli,
                    $requestedMilli,
                    $originalMilli,
                );
                $pointsReversed = $this->proportionalReturn(
                    (int) ($original['loyalty_points_earned'] ?? 0),
                    $returnedMilli,
                    $requestedMilli,
                    $originalMilli,
                );
                $requestedSubtotal += $lineSubtotal;
                $returnQuantity = $weighed ? $this->milliString($requestedMilli) : intdiv($requestedMilli, 1000);
                $lines[] = [
                    'product_id' => (int) $item['product_id'],
                    'quantity' => $returnQuantity,
                    ...($weighed ? ['weight' => $this->milliString($requestedMilli)] : []),
                    'unit_price_minor' => (int) $original['price_minor'],
                    'subtotal_minor' => $lineSubtotal,
                    'tax_minor' => $lineTax,
                    'points_restored' => $pointsRestored,
                    'points_reversed' => $pointsReversed,
                    'track_stock' => (bool) ($original['track_stock'] ?? true),
                ];
                if ($requestedMilli < $remainingMilli) {
                    $fullyReturned = false;
                }
            }
            foreach ($originalItems as $productId => $original) {
                $weighed = isset($original['weight']);
                $originalMilli = $weighed
                    ? $this->toMilli($original['weight'])
                    : ((int) $original['quantity'] * 1000);
                $wasReturned = $this->toMilli($alreadyReturned->get($productId)->quantity ?? 0);
                $requestItem = collect($data['items'])->firstWhere('product_id', (int) $productId);
                $requested = $requestItem === null
                    ? 0
                    : ($weighed ? $this->toMilli($requestItem['weight']) : ((int) $requestItem['quantity'] * 1000));
                if ($wasReturned + $requested < $originalMilli) {
                    $fullyReturned = false;
                    break;
                }
            }
            if ($hasLineTax) {
                $tax = $requestedTax;
            } else {
                $previousTax = (int) DB::table('sale_returns')->where('shop_id', $workspace->shop)
                    ->where('sale_id', $saleRecord->id)->sum('tax_minor');
                $tax = $fullyReturned
                    ? (int) $saleRecord->tax_minor - $previousTax
                    : min(
                        (int) $saleRecord->tax_minor - $previousTax,
                        intdiv($requestedSubtotal, 10000) * $saleRecord->tax_bps
                            + intdiv(($requestedSubtotal % 10000) * $saleRecord->tax_bps + 5000, 10000),
                    );
                $this->allocateTax($lines, $tax, $saleRecord->tax_bps);
            }
            $total = $requestedSubtotal + $tax;
            $paymentId = null;
            if (isset($data['payment_id'])) {
                $payment = $workspace->operations('payments')->where('sale_id', $saleRecord->id)
                    ->where('id', $data['payment_id'])->lockForUpdate()->firstOrFail();
                if ($payment->method !== $data['refund_method'] || $payment->method === 'credit') {
                    throw ValidationException::withMessages(['payment_id' => 'Choose a confirmed payment using the selected refund method.']);
                }
                if ($payment->status !== 'confirmed') {
                    throw ValidationException::withMessages(['payment_id' => 'Only confirmed payments can be refunded.']);
                }
                $reservedRefunds = (int) $workspace->operations('sale_returns')->where('payment_id', $payment->id)->sum('total_minor');
                if ($total > (int) $payment->amount_minor - $reservedRefunds) {
                    throw ValidationException::withMessages(['payment_id' => 'The refund exceeds the remaining amount for this payment.']);
                }
                $paymentId = (int) $payment->id;
            }
            $giftCardId = null;
            $giftCardPayments = $workspace->operations('payments')->where('sale_id', $saleRecord->id)
                ->where('method', 'gift_card')->whereIn('status', ['confirmed', 'refunded'])->get();
            $giftCardPaid = (int) $giftCardPayments->sum('amount_minor');
            $giftCardRefunded = (int) $workspace->operations('sale_returns')->where('sale_id', $saleRecord->id)
                ->where('refund_method', 'gift_card')->sum('total_minor');
            if ($data['refund_method'] === 'gift_card') {
                if ($giftCardPayments->count() !== 1) {
                    throw ValidationException::withMessages(['refund_method' => 'A gift-card refund requires exactly one original gift-card tender.']);
                }
                $giftCardId = (int) $giftCardPayments->first()->gift_card_id;
                if ($total > (int) $giftCardPayments->first()->amount_minor - $giftCardRefunded) {
                    throw ValidationException::withMessages(['refund_method' => 'The gift-card refund exceeds the original gift-card tender balance.']);
                }
            } elseif ($giftCardPaid > 0) {
                $otherTenderPaid = (int) $workspace->operations('payments')->where('sale_id', $saleRecord->id)
                    ->where('method', '<>', 'gift_card')->whereIn('status', ['confirmed', 'refunded'])->sum('amount_minor');
                $otherRefunded = (int) $workspace->operations('sale_returns')->where('sale_id', $saleRecord->id)
                    ->where('refund_method', '<>', 'gift_card')->sum('total_minor');
                if ($total > $otherTenderPaid - $otherRefunded) {
                    throw ValidationException::withMessages(['refund_method' => 'The refund exceeds the amount paid by non-gift-card tenders.']);
                }
            }
            if ($data['refund_method'] === 'cash' && $total > ShiftCashBalance::expected($workspace, $shift)) {
                throw ValidationException::withMessages(['refund_method' => 'The cash refund exceeds the available till balance.']);
            }
            if ($data['refund_method'] === 'credit') {
                if ($saleRecord->customer_id === null) {
                    throw ValidationException::withMessages(['refund_method' => 'A credit refund requires a customer account on the original sale.']);
                }
                $creditTenderAmount = (int) $workspace->operations('payments')->where('sale_id', $saleRecord->id)
                    ->where('method', 'credit')->whereIn('status', ['confirmed', 'refunded'])->sum('amount_minor');
                $priorCreditRefunds = (int) $workspace->operations('sale_returns')->where('sale_id', $saleRecord->id)
                    ->where('refund_method', 'credit')->sum('total_minor');
                if ($total > $creditTenderAmount - $priorCreditRefunds) {
                    throw ValidationException::withMessages(['refund_method' => 'The credit refund exceeds the original sale credit balance.']);
                }
                $customer = $workspace->records('customers')->where('id', $saleRecord->customer_id)->lockForUpdate()->firstOrFail();
                if ($total > $customer->balance_minor) {
                    throw ValidationException::withMessages(['refund_method' => 'The credit refund exceeds the current outstanding balance.']);
                }
                $workspace->records('customers')->where('id', $customer->id)->decrement('balance_minor', $total);
            }

            $returnId = DB::table('sale_returns')->insertGetId([
                'shop_id' => $workspace->shop,
                'branch_id' => $saleRecord->branch_id,
                'sale_id' => $saleRecord->id,
                'user_id' => $workspace->user->id,
                'shift_id' => $shift->id,
                'idempotency_key' => $data['idempotency_key'],
                'request_hash' => $hash,
                'subtotal_minor' => $requestedSubtotal,
                'tax_minor' => $tax,
                'total_minor' => $total,
                'refund_method' => $data['refund_method'],
                'payment_id' => $paymentId,
                'gift_card_id' => $giftCardId,
                'reference' => $data['reference'] ?? null,
                'restocked' => $data['restock'] ?? false,
                'note' => $data['note'] ?? null,
            ]);
            if ($giftCardId !== null) {
                $workspace->records('gift_cards')->where('id', $giftCardId)->lockForUpdate()->firstOrFail();
                $workspace->records('gift_cards')->where('id', $giftCardId)->increment('balance_minor', $total);
                DB::table('gift_card_transactions')->insert([
                    'shop_id' => $workspace->shop,
                    'gift_card_id' => $giftCardId,
                    'sale_id' => $saleRecord->id,
                    'return_id' => $returnId,
                    'user_id' => $workspace->user->id,
                    'kind' => 'return',
                    'amount_minor' => $total,
                ]);
            }
            $pointsRestored = array_sum(array_column($lines, 'points_restored'));
            $pointsReversed = array_sum(array_column($lines, 'points_reversed'));
            if ($saleRecord->customer_id !== null && ($pointsRestored > 0 || $pointsReversed > 0)) {
                $customer = $workspace->records('customers')->where('id', $saleRecord->customer_id)->lockForUpdate()->firstOrFail();
                $workspace->records('customers')->where('id', $customer->id)
                    ->update(['loyalty_points' => (int) $customer->loyalty_points + $pointsRestored - $pointsReversed]);
                foreach ([[$pointsRestored, 1], [$pointsReversed, -1]] as [$points, $sign]) {
                    if ($points === 0) {
                        continue;
                    }
                    DB::table('loyalty_transactions')->insert([
                        'shop_id' => $workspace->shop,
                        'customer_id' => $customer->id,
                        'sale_id' => $saleRecord->id,
                        'return_id' => $returnId,
                        'points' => $points * $sign,
                    ]);
                }
            }
            foreach ($lines as $line) {
                DB::table('sale_return_items')->insert([
                    'shop_id' => $workspace->shop,
                    'branch_id' => $saleRecord->branch_id,
                    'return_id' => $returnId,
                    'sale_id' => $saleRecord->id,
                    'product_id' => $line['product_id'],
                    'quantity' => $line['quantity'],
                    'unit_price_minor' => $line['unit_price_minor'],
                    'unit_cost_minor' => (int) $originalItems->get($line['product_id'])['cost_minor'],
                    'subtotal_minor' => $line['subtotal_minor'],
                    'tax_minor' => $line['tax_minor'],
                ]);
                if (($data['restock'] ?? false) && $line['track_stock']) {
                    $inventory->move(
                        $workspace,
                        $saleRecord->branch_id,
                        $line['product_id'],
                        $line['quantity'],
                        'return',
                        $returnId,
                        $data['note'] ?? 'Returned goods accepted into sellable stock',
                    );
                }
            }
            $request->attributes->set('audit_subject_id', $returnId);
            $request->attributes->set('audit_branch_id', $saleRecord->branch_id);
            $request->attributes->set('audit_details', [
                'sale_id' => $saleRecord->id,
                'total_minor' => $total,
                'refund_method' => $data['refund_method'],
                'restocked' => (bool) ($data['restock'] ?? false),
            ]);

            return response()->json($this->details(
                $workspace,
                $workspace->operations('sale_returns')->where('id', $returnId)->firstOrFail(),
            ), 201);
        }, 3);
    }

    public function fullRefund(
        Request $request,
        Workspace $workspace,
        InventoryController $inventory,
        PaymentsController $payments,
        int $sale,
    )
    {
        $workspace->authorizePermission('refunds.approve');
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'shift_id' => ['required', 'integer', $workspace->exists('register_shifts')],
            'refund_method' => 'required|in:cash,mpesa,card,bank_transfer,credit,gift_card',
            'payment_id' => ['sometimes', 'required', 'integer', $workspace->exists('payments')],
            'reference' => 'nullable|string|max:160',
            'note' => 'nullable|string|max:255',
        ]);

        return DB::transaction(function () use ($request, $workspace, $inventory, $payments, $sale, $data) {
            $original = $workspace->operations('sales')->where('id', $sale)->lockForUpdate()->firstOrFail();
            $existing = $workspace->records('sale_returns')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing !== null) {
                $originalByProduct = collect(json_decode($original->items, true, flags: JSON_THROW_ON_ERROR))->keyBy('product_id');
                $existingItems = DB::table('sale_return_items')->where('shop_id', $workspace->shop)
                    ->where('return_id', $existing->id)->orderBy('product_id')
                    ->get(['product_id', 'quantity'])->map(function (object $item) use ($originalByProduct): array {
                        $line = $originalByProduct->get($item->product_id);
                        return isset($line['weight'])
                            ? ['product_id' => (int) $item->product_id, 'weight' => $this->milliString($this->toMilli($item->quantity))]
                            : ['product_id' => (int) $item->product_id, 'quantity' => (int) $item->quantity];
                    })->all();
                $existingHash = hash('sha256', json_encode([
                    (int) $sale,
                    (int) $data['shift_id'],
                    $data['refund_method'],
                    (int) ($existing->payment_id ?? 0),
                    $data['reference'] ?? null,
                    true,
                    $data['note'] ?? null,
                    $existingItems,
                ], JSON_THROW_ON_ERROR));
                abort_unless(
                    (int) $existing->user_id === (int) $workspace->user->id
                        && $existing->refund_method === $data['refund_method']
                        && hash_equals($existing->request_hash, $existingHash),
                    409,
                    'The refund key is already in use.',
                );
                if ($existing->payment_id !== null) {
                    $paymentRefundRequest = Request::create('/api/v1/sales/'.$sale.'/payments/'.$existing->payment_id.'/refund', 'POST', [
                        'idempotency_key' => $data['idempotency_key'],
                        'return_id' => $existing->id,
                    ]);
                    $paymentRefundRequest->setUserResolver(fn () => $workspace->user);
                    $payments->refundForSale(
                        $paymentRefundRequest,
                        new Workspace($paymentRefundRequest),
                        $sale,
                        (int) $existing->payment_id,
                    );
                }
                $request->attributes->set('audit_replay', true);

                return response()->json($this->details($workspace, $existing));
            }
            $returned = DB::table('sale_return_items')->where('shop_id', $workspace->shop)->where('sale_id', $sale)
                ->select('product_id')->selectRaw('sum(quantity) AS quantity')->groupBy('product_id')
                ->get()->keyBy('product_id');
            $items = [];
            foreach (json_decode($original->items, true, flags: JSON_THROW_ON_ERROR) as $line) {
                $weighed = isset($line['weight']);
                $originalMilli = $weighed ? $this->toMilli($line['weight']) : ((int) $line['quantity'] * 1000);
                $returnedMilli = $this->toMilli($returned->get($line['product_id'])->quantity ?? 0);
                $remaining = $originalMilli - $returnedMilli;
                if ($remaining > 0) {
                    $items[] = $weighed
                        ? ['product_id' => (int) $line['product_id'], 'weight' => $this->milliString($remaining)]
                        : ['product_id' => (int) $line['product_id'], 'quantity' => intdiv($remaining, 1000)];
                }
            }
            if ($items === []) {
                throw ValidationException::withMessages(['sale' => 'This sale has no remaining items to refund.']);
            }
            if (! isset($data['payment_id']) && $data['refund_method'] !== 'credit') {
                $matchingPayments = $workspace->operations('payments')->where('sale_id', $sale)
                    ->where('method', $data['refund_method'])->where('status', 'confirmed')->get();
                if ($matchingPayments->count() === 1) {
                    $data['payment_id'] = (int) $matchingPayments->first()->id;
                } elseif ($matchingPayments->count() > 1) {
                    throw ValidationException::withMessages(['payment_id' => 'Choose the original tender to refund.']);
                }
            }
            $payload = $data + ['restock' => true, 'items' => $items];
            $refundRequest = Request::create('/api/v1/sales/'.$sale.'/returns', 'POST', $payload);
            $refundRequest->setUserResolver(fn () => $workspace->user);
            $response = $this->create($refundRequest, new Workspace($refundRequest), $inventory, $sale);
            $refund = $response->getData(true);
            if (isset($data['payment_id'])) {
                $paymentRefundRequest = Request::create('/api/v1/sales/'.$sale.'/payments/'.$data['payment_id'].'/refund', 'POST', [
                    'idempotency_key' => $data['idempotency_key'],
                    'return_id' => $refund['id'],
                ]);
                $paymentRefundRequest->setUserResolver(fn () => $workspace->user);
                $payments->refundForSale(
                    $paymentRefundRequest,
                    new Workspace($paymentRefundRequest),
                    $sale,
                    (int) $data['payment_id'],
                );
            }
            $request->attributes->set('audit_subject_id', (int) $refund['id']);
            $request->attributes->set('audit_branch_id', (int) $original->branch_id);
            $request->attributes->set('audit_details', ['sale_id' => $sale, 'total_minor' => (int) $refund['total_minor']]);

            return response()->json($refund, $response->getStatusCode());
        }, 3);
    }

    private function allocateTax(array &$lines, int $tax, int $taxBps): void
    {
        $allocated = 0;
        foreach ($lines as &$line) {
            $base = intdiv($line['subtotal_minor'], 10000) * $taxBps
                + intdiv(($line['subtotal_minor'] % 10000) * $taxBps + 5000, 10000);
            $line['tax_minor'] = $base;
            $allocated += $line['tax_minor'];
        }

        unset($line);
        $difference = $tax - $allocated;
        $index = 0;
        while ($difference > 0) {
            $lines[$index++ % count($lines)]['tax_minor']++;
            $difference--;
        }
        $index = 0;
        while ($difference < 0) {
            $lineIndex = $index++ % count($lines);
            if ($lines[$lineIndex]['tax_minor'] > 0) {
                $lines[$lineIndex]['tax_minor']--;
                $difference++;
            }
        }
    }

    private function proportionalReturn(int $total, int $previousQuantity, int $quantity, int $saleQuantity): int
    {
        return $this->multiplyDivide($total, $previousQuantity + $quantity, $saleQuantity)
            - $this->multiplyDivide($total, $previousQuantity, $saleQuantity);
    }

    private function multiplyDivide(int $a, int $b, int $divisor): int
    {
        $quotient = 0;
        $remainder = 0;
        foreach (str_split(decbin($b)) as $bit) {
            $current = $remainder * 2 + ($bit === '1' ? $a : 0);
            $quotient = $quotient * 2 + intdiv($current, $divisor);
            $remainder = $current % $divisor;
        }

        return $quotient;
    }

    private function details(Workspace $workspace, object $return): object
    {
        unset($return->request_hash, $return->idempotency_key);
        $return->items = DB::table('sale_return_items')->where('shop_id', $workspace->shop)
            ->where('return_id', $return->id)->orderBy('id')->get()
            ->map(function (object $item): object {
                $number = round((float) $item->quantity, 3);
                $item->quantity = $number === (float) (int) $number ? (int) $number : $number;

                return $item;
            });

        return $return;
    }

    private function normalizeReturnItems(array $items): array
    {
        usort($items, fn (array $a, array $b) => (int) $a['product_id'] <=> (int) $b['product_id']);

        return array_map(function (array $item): array {
            $normalized = ['product_id' => (int) $item['product_id']];
            if (isset($item['quantity'])) {
                $normalized['quantity'] = (int) $item['quantity'];
            }
            if (isset($item['weight'])) {
                $normalized['weight'] = $this->milliString($this->toMilli($item['weight']));
            }

            return $normalized;
        }, $items);
    }

    private function toMilli(int|float|string $value): int
    {
        $decimal = (string) $value;
        if (preg_match('/\A([0-9]+)(?:\.([0-9]{1,3}))?\z/D', $decimal, $matches) !== 1) {
            throw ValidationException::withMessages(['items' => 'Quantity or weight must be a positive number with at most three decimal places.']);
        }

        return ((int) $matches[1] * 1000) + (int) str_pad($matches[2] ?? '', 3, '0');
    }

    private function milliString(int $milli): string
    {
        return intdiv($milli, 1000).'.'.str_pad((string) ($milli % 1000), 3, '0', STR_PAD_LEFT);
    }
}
