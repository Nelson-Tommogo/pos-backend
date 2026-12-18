<?php

namespace App\Http;

use App\Jobs\SendPosEmail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SalesController
{
    private const TENDER_METHODS = [...Workspace::METHODS, 'gift_card'];

    public function index(Request $request, Workspace $workspace, ?int $id = null)
    {
        $workspace->authorizeRead(array_unique([...Workspace::SALES, ...Workspace::FINANCE]));
        $query = $workspace->operations('sales');
        if ($id !== null) {
            return response()->json($this->receipt($workspace, $query->where('id', $id)->firstOrFail()));
        }

        $filters = $request->validate([
            'branch_id' => 'sometimes|required|integer',
            'from' => 'sometimes|required|date_format:Y-m-d',
            'to' => 'sometimes|required|date_format:Y-m-d',
            'timezone' => 'sometimes|required|timezone',
            'from_at' => 'sometimes|required|date_format:Y-m-d\TH:i:sP',
            'to_at' => 'sometimes|required|date_format:Y-m-d\TH:i:sP',
        ] + SaleFilters::rules($workspace));
        if (isset($filters['branch_id'])) {
            $query->where('branch_id', $workspace->branch($filters['branch_id']));
        }
        $hasDates = isset($filters['from']) || isset($filters['to']);
        $hasTimes = isset($filters['from_at']) || isset($filters['to_at']);
        if ($hasDates && $hasTimes) {
            throw ValidationException::withMessages(['from_at' => 'Use date filters or timestamp filters.']);
        }
        $zone = $filters['timezone'] ?? 'Africa/Nairobi';
        $start = isset($filters['from_at'])
            ? CarbonImmutable::parse($filters['from_at'])
            : (isset($filters['from']) ? CarbonImmutable::parse($filters['from'], $zone)->startOfDay() : null);
        $end = isset($filters['to_at'])
            ? CarbonImmutable::parse($filters['to_at'])
            : (isset($filters['to']) ? CarbonImmutable::parse($filters['to'], $zone)->startOfDay()->addDay() : null);
        if ($start !== null && $end !== null && $end <= $start) {
            throw ValidationException::withMessages([$hasTimes ? 'to_at' : 'to' => 'The end must follow the start.']);
        }
        if ($start !== null) {
            $query->where('created_at', '>=', $start->utc());
        }
        if ($end !== null) {
            $query->where('created_at', '<', $end->utc());
        }
        SaleFilters::apply($query, $filters, $workspace);

        return $query->select('id', 'branch_id', 'user_id', 'customer_id', 'currency', 'subtotal_minor', 'tax_minor', 'total_minor', 'created_at')
            ->orderByDesc('id')->paginate(50)->withQueryString();
    }

    public function checkout(
        Request $request,
        Workspace $workspace,
        InventoryController $inventory,
        PaymentsController $payments,
        bool $providerSettlement = false,
    )
    {
        $workspace->authorize(Workspace::SALES);
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'branch_id' => 'required|integer',
            'shift_id' => ['sometimes', 'required', 'integer', $workspace->exists('register_shifts')],
            'customer_id' => ['nullable', 'integer', $workspace->exists('customers')],
            'customer' => 'nullable|array:name,phone,email',
            'customer.name' => 'nullable|string|max:160',
            'customer.phone' => 'nullable|string|max:60',
            'customer.email' => 'nullable|email|max:255',
            'email_receipt' => 'sometimes|boolean',
            'discount_minor' => 'sometimes|integer|between:0,100000000000',
            'loyalty_points_redeemed' => 'sometimes|integer|between:0,100000000000',
            'items' => 'required|array|list|min:1|max:100',
            'items.*' => 'required|array:product_id,quantity',
            'items.*.product_id' => ['required', 'integer', 'distinct', $workspace->exists('products')],
            'items.*.quantity' => 'required|integer|between:1,10000',
            'method' => ['required_without:tenders', 'prohibited_with:tenders', Rule::in([...self::TENDER_METHODS, 'credit'])],
            'reference' => 'nullable|string|max:160',
            'gift_card_code' => 'required_if:method,gift_card|prohibited_unless:method,gift_card|string|max:64',
            'tenders' => 'required_without:method|prohibited_with:method|array|list|min:1|max:5',
            'tenders.*' => 'required|array:method,amount_minor,reference,gift_card_code',
            'tenders.*.method' => ['required', Rule::in([...self::TENDER_METHODS, 'credit'])],
            'tenders.*.amount_minor' => 'required|integer|between:1,2000000000000000',
            'tenders.*.reference' => 'nullable|string|max:160',
            'tenders.*.gift_card_code' => 'nullable|string|max:64',
        ]);
        if (! $providerSettlement && (($data['method'] ?? null) === 'mpesa'
            || collect($data['tenders'] ?? [])->contains(fn (array $tender) => $tender['method'] === 'mpesa'))) {
            throw ValidationException::withMessages(['method' => 'M-Pesa checkout requires a verified payment intent.']);
        }
        $branch = $workspace->branch($data['branch_id']);
        if (($data['discount_minor'] ?? 0) > 0) {
            $workspace->authorize(Workspace::MANAGERS);
        }
        usort($data['items'], fn ($a, $b) => $a['product_id'] <=> $b['product_id']);
        $data['items'] = array_map(fn ($item) => [
            'product_id' => (int) $item['product_id'],
            'quantity' => (int) $item['quantity'],
        ], $data['items']);
        if (isset($data['gift_card_code'])) {
            $data['gift_card_code'] = strtoupper($data['gift_card_code']);
        }
        if (isset($data['tenders'])) {
            foreach ($data['tenders'] as &$tender) {
                if (isset($tender['gift_card_code'])) {
                    $tender['gift_card_code'] = strtoupper($tender['gift_card_code']);
                }
            }
            unset($tender);
        }
        $customerDetails = $data['customer'] ?? [];
        ksort($customerDetails);
        $hashData = [
            $branch, (int) ($data['customer_id'] ?? 0), $customerDetails, $data['items'],
            $data['method'] ?? null, $data['reference'] ?? null, $data['gift_card_code'] ?? null,
        ];
        if (isset($data['tenders'])) {
            $hashData[] = $data['tenders'];
        }
        $hashData[] = (int) ($data['discount_minor'] ?? 0);
        $hashData[] = (int) ($data['loyalty_points_redeemed'] ?? 0);
        if (isset($data['shift_id'])) {
            $hashData[] = (int) $data['shift_id'];
        }
        if ($data['email_receipt'] ?? false) {
            $hashData[] = true;
        }
        $hash = hash('sha256', json_encode($hashData, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($workspace, $inventory, $payments, $data, $branch, $hash) {
            $shop = DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->first();
            if (! $providerSettlement && $workspace->records('payment_intents')
                ->where('idempotency_key', $data['idempotency_key'])->exists()) {
                abort(409, 'The checkout key is already assigned to a provider payment intent.');
            }
            $existing = $workspace->records('sales')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing !== null) {
                abort_unless($existing->user_id === $workspace->user->id && hash_equals($existing->request_hash, $hash), 409, 'The checkout key is already in use.');

                return response()->json($this->receipt($workspace, $existing));
            }

            $shift = null;
            if (isset($data['shift_id'])) {
                $shift = $workspace->operations('register_shifts')->where('id', $data['shift_id'])->lockForUpdate()->firstOrFail();
                abort_if(
                    $shift->closed_at !== null || (int) $shift->branch_id !== $branch
                        || (int) $shift->user_id !== (int) $workspace->user->id,
                    409,
                    'The shift is not open for this user and branch.',
                );
            } elseif ($workspace->records('registers')->where('branch_id', $branch)->where('active', true)->exists()) {
                throw ValidationException::withMessages(['shift_id' => 'An open register shift is required for checkout at this branch.']);
            }

            $products = $workspace->records('products')->whereIn('id', array_column($data['items'], 'product_id'))->get()->keyBy('id');
            $items = [];
            $subtotal = 0;
            foreach ($data['items'] as $item) {
                $product = $products[$item['product_id']];
                $lineTotal = $product->price_minor * $item['quantity'];
                $subtotal += $lineTotal;
                $items[] = $item + [
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'category' => $product->category,
                    'price_minor' => $product->price_minor,
                    'cost_minor' => $product->cost_minor,
                    'total_minor' => $lineTotal,
                ];
            }
            $discount = (int) ($data['discount_minor'] ?? 0);
            if ($discount > $subtotal) {
                throw ValidationException::withMessages(['discount_minor' => 'The discount cannot exceed the item subtotal.']);
            }
            $pointsRedeemed = (int) ($data['loyalty_points_redeemed'] ?? 0);
            $loyaltyDiscount = $pointsRedeemed;
            if ($loyaltyDiscount > $subtotal - $discount) {
                throw ValidationException::withMessages(['loyalty_points_redeemed' => 'The redemption cannot exceed the discounted item subtotal.']);
            }
            $this->allocateDiscount($items, $discount, $subtotal, 'discount_minor');
            $this->allocateDiscount($items, $loyaltyDiscount, $subtotal - $discount, 'loyalty_discount_minor');
            $taxableSubtotal = $subtotal - $discount - $loyaltyDiscount;
            $pointsEarned = intdiv($taxableSubtotal, 100);
            $this->allocatePoints($items, $pointsEarned, $taxableSubtotal);
            $tax = intdiv($taxableSubtotal, 10000) * $shop->tax_bps
                + intdiv(($taxableSubtotal % 10000) * $shop->tax_bps + 5000, 10000);
            $total = $taxableSubtotal + $tax;
            $tenders = $data['tenders'] ?? [[
                'method' => $data['method'],
                'amount_minor' => $total,
                'reference' => $data['reference'] ?? null,
                'gift_card_code' => $data['gift_card_code'] ?? null,
            ]];
            if (array_sum(array_column($tenders, 'amount_minor')) !== $total) {
                throw ValidationException::withMessages(['tenders' => 'Tender amounts must equal the sale total.']);
            }
            $creditAmount = array_sum(array_map(
                fn (array $tender) => $tender['method'] === 'credit' ? (int) $tender['amount_minor'] : 0,
                $tenders,
            ));
            if ($creditAmount > 0 && ! isset($data['customer_id'])) {
                throw ValidationException::withMessages(['customer_id' => 'A customer is required for a credit tender.']);
            }
            $customer = null;
            if (isset($data['customer_id'])) {
                $query = $workspace->records('customers')->where('id', $data['customer_id']);
                $customer = (clone $query)->lockForUpdate()->firstOrFail();
                if ($pointsRedeemed > 0 && $pointsRedeemed > (int) $customer->loyalty_points) {
                    throw ValidationException::withMessages(['loyalty_points_redeemed' => 'The customer does not have enough loyalty points.']);
                }
                if ($creditAmount > 0) {
                    if ($customer->credit_limit_minor === 0 || $customer->balance_minor + $creditAmount > $customer->credit_limit_minor) {
                        throw ValidationException::withMessages(['customer_id' => 'The sale exceeds the available credit.']);
                    }
                    $query->increment('balance_minor', $creditAmount);
                }
            } elseif ($pointsRedeemed > 0) {
                throw ValidationException::withMessages(['customer_id' => 'A customer is required to redeem loyalty points.']);
            }
            if ($pointsRedeemed > 0) {
                $workspace->records('customers')->where('id', $customer->id)->decrement('loyalty_points', $pointsRedeemed);
            }
            foreach ($tenders as $tender) {
                if ($tender['method'] === 'gift_card' && empty($tender['gift_card_code'])) {
                    throw ValidationException::withMessages(['tenders' => 'A gift-card code is required for every gift-card tender.']);
                }
                if ($tender['method'] !== 'gift_card' && ! empty($tender['gift_card_code'])) {
                    throw ValidationException::withMessages(['tenders' => 'Gift-card codes can only be used with gift-card tenders.']);
                }
            }
            $details = array_replace(
                $customer ? ['name' => $customer->name, 'phone' => $customer->phone, 'email' => $customer->email] : [],
                $data['customer'] ?? [],
            );

            if (($data['email_receipt'] ?? false) && empty($details['email'])) {
                throw ValidationException::withMessages(['customer.email' => 'Provide an email address to send the receipt.']);
            }

            $sale = DB::table('sales')->insertGetId([
                'shop_id' => $workspace->shop,
                'branch_id' => $branch,
                'user_id' => $workspace->user->id,
                'customer_id' => $customer?->id,
                'customer' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR),
                'idempotency_key' => $data['idempotency_key'],
                'request_hash' => $hash,
                'shift_id' => $shift?->id,
                'currency' => $shop->currency,
                'tax_bps' => $shop->tax_bps,
                'branding' => json_encode((array) json_decode($shop->receipt) + ['name' => $shop->name], JSON_THROW_ON_ERROR),
                'subtotal_minor' => $subtotal,
                'discount_minor' => $discount,
                'loyalty_discount_minor' => $loyaltyDiscount,
                'loyalty_points_redeemed' => $pointsRedeemed,
                'loyalty_points_earned' => $pointsEarned,
                'tax_minor' => $tax,
                'total_minor' => $total,
                'items' => json_encode($items, JSON_THROW_ON_ERROR),
            ]);
            foreach ($items as $item) {
                $inventory->move($workspace, $branch, $item['product_id'], -$item['quantity'], 'sale', $sale);
            }
            $giftCardsByTender = [];
            foreach ($tenders as $tenderIndex => $tender) {
                if ($tender['method'] !== 'gift_card') {
                    continue;
                }
                $code = strtoupper($tender['gift_card_code']);
                $card = $workspace->records('gift_cards')
                    ->where('code_hash', hash('sha256', $code))
                    ->lockForUpdate()
                    ->first();
                if ($card === null || (int) $card->balance_minor < (int) $tender['amount_minor']) {
                    throw ValidationException::withMessages(['tenders' => 'The gift card is invalid or has insufficient balance.']);
                }
                $workspace->records('gift_cards')->where('id', $card->id)->decrement('balance_minor', $tender['amount_minor']);
                $giftCardsByTender[$tenderIndex] = (int) $card->id;
                DB::table('gift_card_transactions')->insert([
                    'shop_id' => $workspace->shop,
                    'gift_card_id' => $card->id,
                    'sale_id' => $sale,
                    'user_id' => $workspace->user->id,
                    'kind' => 'redeem',
                    'amount_minor' => $tender['amount_minor'],
                ]);
                $tender['reference'] = 'gift-card-'.$card->last_four;
            }
            if ($customer !== null && ($pointsRedeemed > 0 || $pointsEarned > 0)) {
                $workspace->records('customers')->where('id', $customer->id)->increment('loyalty_points', $pointsEarned);
                if ($pointsRedeemed > 0) {
                    DB::table('loyalty_transactions')->insert([
                        'shop_id' => $workspace->shop,
                        'customer_id' => $customer->id,
                        'sale_id' => $sale,
                        'points' => -$pointsRedeemed,
                    ]);
                }
                if ($pointsEarned > 0) {
                    DB::table('loyalty_transactions')->insert([
                        'shop_id' => $workspace->shop,
                        'customer_id' => $customer->id,
                        'sale_id' => $sale,
                        'points' => $pointsEarned,
                    ]);
                }
            }
            foreach ($tenders as $tenderIndex => $tender) {
                $payments->record(
                    $workspace,
                    $branch,
                    'sale',
                    $tender['method'],
                    (int) $tender['amount_minor'],
                    $tender['reference'] ?? (isset($tender['gift_card_code']) ? 'gift-card-'.substr(strtoupper($tender['gift_card_code']), -4) : null),
                    $customer?->id,
                    $sale,
                    shift: $shift?->id,
                    giftCard: $giftCardsByTender[$tenderIndex] ?? null,
                );
            }

            if ($data['email_receipt'] ?? false) {
                SendPosEmail::receipt($workspace->shop, $sale);
            }

            return response()->json($this->receipt($workspace, $workspace->operations('sales')->where('id', $sale)->firstOrFail()), 201);
        }, 3);
    }

    public function completeProviderIntent(array $checkout, User $user, string $reference): array
    {
        $checkout['method'] = 'mpesa';
        $checkout['reference'] = $reference;
        unset($checkout['phone'], $checkout['_quote']);
        $request = Request::create('/api/v1/sales/checkout', 'POST', $checkout);
        $request->setUserResolver(fn () => $user);
        $workspace = new Workspace($request);
        $response = $this->checkout($request, $workspace, app(InventoryController::class), app(PaymentsController::class), true);

        return $response->getData(true);
    }

    private function receipt(Workspace $workspace, object $sale): object
    {
        unset($sale->request_hash, $sale->idempotency_key);
        foreach (['items', 'customer', 'branding'] as $column) {
            $sale->$column = $sale->$column === null ? null : json_decode($sale->$column);
        }
        if (! in_array($workspace->user->role, Workspace::FINANCE, true)) {
            foreach ($sale->items as $item) {
                unset($item->cost_minor);
            }
        }
        $sale->payments = $workspace->operations('payments')->where('sale_id', $sale->id)->orderBy('id')->get();

        return $sale;
    }

    private function allocateDiscount(array &$items, int $discount, int $subtotal, string $field): void
    {
        if ($discount === 0 || $subtotal === 0) {
            foreach ($items as &$item) {
                $item[$field] = 0;
                $item['discounted_total_minor'] ??= $item['total_minor'];
            }
            unset($item);

            return;
        }

        $allocated = 0;
        $remainders = [];
        foreach ($items as $index => $item) {
            $lineTotal = (int) ($item['discounted_total_minor'] ?? $item['total_minor']);
            $lineDiscount = $this->multiplyDivide($discount, $lineTotal, $subtotal);
            $items[$index][$field] = $lineDiscount;
            $items[$index]['discounted_total_minor'] = $lineTotal - $lineDiscount;
            $allocated += $lineDiscount;
            $remainders[$index] = $this->multiplyRemainder($discount, $lineTotal, $subtotal);
        }
        $indices = array_keys($items);
        usort($indices, fn (int $a, int $b) => $remainders[$b] <=> $remainders[$a]
            ?: $items[$a]['product_id'] <=> $items[$b]['product_id']);
        for ($remaining = $discount - $allocated; $remaining > 0; $remaining--) {
            $index = $indices[($discount - $allocated - $remaining) % count($indices)];
            $items[$index][$field]++;
            $items[$index]['discounted_total_minor']--;
        }
    }

    private function allocatePoints(array &$items, int $points, int $taxableSubtotal): void
    {
        $allocated = 0;
        $remainders = [];
        foreach ($items as $index => $item) {
            $lineTotal = (int) $item['discounted_total_minor'];
            $itemPoints = $points === 0 || $taxableSubtotal === 0
                ? 0
                : $this->multiplyDivide($points, $lineTotal, $taxableSubtotal);
            $items[$index]['loyalty_points_earned'] = $itemPoints;
            $items[$index]['loyalty_points_redeemed'] = (int) $item['loyalty_discount_minor'];
            $allocated += $itemPoints;
            $remainders[$index] = $points === 0 || $taxableSubtotal === 0
                ? 0
                : $this->multiplyRemainder($points, $lineTotal, $taxableSubtotal);
        }
        if ($points === 0) {
            return;
        }
        $indices = array_keys($items);
        usort($indices, fn (int $a, int $b) => $remainders[$b] <=> $remainders[$a]
            ?: $items[$a]['product_id'] <=> $items[$b]['product_id']);
        for ($remaining = $points - $allocated; $remaining > 0; $remaining--) {
            $index = $indices[($points - $allocated - $remaining) % count($indices)];
            $items[$index]['loyalty_points_earned']++;
        }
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

    private function multiplyRemainder(int $a, int $b, int $divisor): int
    {
        $remainder = 0;
        foreach (str_split(decbin($b)) as $bit) {
            $current = $remainder * 2 + ($bit === '1' ? $a : 0);
            $remainder = $current % $divisor;
        }

        return $remainder;
    }
}
