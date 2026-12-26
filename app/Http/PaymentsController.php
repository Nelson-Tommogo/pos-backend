<?php

namespace App\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PaymentsController
{
    public function index(Workspace $workspace, ?int $id = null)
    {
        $workspace->authorizePermission('payments.read');
        $query = $workspace->operations('payments');

        return $id === null ? $query->orderByDesc('id')->paginate(50) : response()->json($query->where('id', $id)->firstOrFail());
    }

    public function createForSale(Request $request, Workspace $workspace, int $sale)
    {
        $workspace->authorizePermission('payments.process');
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'method' => ['required', Rule::in(['cash', 'card', 'bank_transfer'])],
            'amount_minor' => 'required|integer|between:1,2000000000000000',
            'amount_tendered_minor' => 'sometimes|integer|between:1,2000000000000000',
            'reference' => 'nullable|string|max:160',
            'shift_id' => ['sometimes', 'required', 'integer', $workspace->exists('register_shifts')],
        ]);
        if ($data['method'] === 'cash' && ($data['amount_tendered_minor'] ?? $data['amount_minor']) < $data['amount_minor']) {
            throw ValidationException::withMessages(['amount_tendered_minor' => 'Cash tendered cannot be less than the payment amount.']);
        }
        if ($data['method'] !== 'cash' && isset($data['amount_tendered_minor'])) {
            throw ValidationException::withMessages(['amount_tendered_minor' => 'Only cash payments may include an amount tendered.']);
        }
        $hash = hash('sha256', json_encode([
            $sale,
            $data['method'],
            (int) $data['amount_minor'],
            $data['amount_tendered_minor'] ?? null,
            $data['reference'] ?? null,
            isset($data['shift_id']) ? (int) $data['shift_id'] : null,
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($workspace, $sale, $data, $hash) {
            DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->firstOrFail();
            $existing = DB::table('sale_payment_requests')->where('shop_id', $workspace->shop)
                ->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing !== null) {
                abort_unless(
                    (int) $existing->sale_id === $sale && (int) $existing->user_id === (int) $workspace->user->id
                        && hash_equals($existing->request_hash, $hash),
                    409,
                    'The payment key is already in use.',
                );

                return response()->json($workspace->operations('payments')->where('id', $existing->payment_id)->firstOrFail());
            }

            $saleRecord = $workspace->operations('sales')->where('id', $sale)->lockForUpdate()->firstOrFail();
            $netSaleTotal = max(
                0,
                (int) $saleRecord->total_minor
                    - (int) $workspace->operations('sale_returns')->where('sale_id', $sale)->sum('total_minor'),
            );
            $settlementPayments = $workspace->operations('payments')->where('sale_id', $sale)
                ->where('method', '<>', 'credit')->whereIn('status', ['pending', 'confirmed', 'refunded'])
                ->get(['id', 'amount_minor', 'refunded_minor']);
            $linkedRefunds = $workspace->operations('sale_returns')->where('sale_id', $sale)
                ->whereIn('payment_id', $settlementPayments->pluck('id'))
                ->select('payment_id')->selectRaw('sum(total_minor)::bigint AS total_minor')
                ->groupBy('payment_id')->get()->keyBy('payment_id');
            $settledOrPending = 0;
            foreach ($settlementPayments as $settlementPayment) {
                $reversed = max(
                    (int) $settlementPayment->refunded_minor,
                    (int) ($linkedRefunds->get($settlementPayment->id)->total_minor ?? 0),
                );
                $settledOrPending += max(0, (int) $settlementPayment->amount_minor - $reversed);
            }
            $settledOrPending = max(
                0,
                $settledOrPending - (int) $workspace->operations('sale_returns')->where('sale_id', $sale)
                    ->whereNull('payment_id')->where('refund_method', '<>', 'credit')->sum('total_minor'),
            );
            if ($netSaleTotal <= $settledOrPending || (int) $data['amount_minor'] > $netSaleTotal - $settledOrPending) {
                throw ValidationException::withMessages(['amount_minor' => 'The payment exceeds the outstanding sale balance.']);
            }

            $shift = null;
            if (isset($data['shift_id'])) {
                $shift = $workspace->operations('register_shifts')->where('id', $data['shift_id'])->lockForUpdate()->firstOrFail();
                abort_if(
                    $shift->closed_at !== null || (int) $shift->branch_id !== (int) $saleRecord->branch_id
                        || (int) $shift->user_id !== (int) $workspace->user->id,
                    409,
                    'The shift is not open for this user and sale branch.',
                );
            } else {
                $shift = $workspace->operations('register_shifts')->where('user_id', $workspace->user->id)
                    ->where('branch_id', $saleRecord->branch_id)->whereNull('closed_at')->lockForUpdate()->first();
                if ($data['method'] === 'cash' && $shift === null
                    && $workspace->records('registers')->where('branch_id', $saleRecord->branch_id)->where('active', true)->exists()) {
                    throw ValidationException::withMessages(['shift_id' => 'An open register shift is required for a cash payment at this branch.']);
                }
            }

            $amount = (int) $data['amount_minor'];
            $tendered = $data['method'] === 'cash' ? (int) ($data['amount_tendered_minor'] ?? $amount) : null;
            $paymentId = DB::table('payments')->insertGetId([
                'shop_id' => $workspace->shop,
                'branch_id' => $saleRecord->branch_id,
                'user_id' => $workspace->user->id,
                'sale_id' => $sale,
                'shift_id' => $shift?->id,
                'customer_id' => $saleRecord->customer_id,
                'kind' => 'sale',
                'method' => $data['method'],
                'amount_minor' => $amount,
                'amount_tendered_minor' => $tendered,
                'change_minor' => $tendered === null ? 0 : $tendered - $amount,
                'status' => 'pending',
                'reference' => $data['reference'] ?? null,
            ]);
            DB::table('sale_payment_requests')->insert([
                'shop_id' => $workspace->shop,
                'sale_id' => $sale,
                'payment_id' => $paymentId,
                'user_id' => $workspace->user->id,
                'idempotency_key' => $data['idempotency_key'],
                'request_hash' => $hash,
            ]);

            return response()->json($workspace->operations('payments')->where('id', $paymentId)->firstOrFail(), 201);
        }, 3);
    }

    public function confirmForSale(Request $request, Workspace $workspace, int $sale, int $paymentId)
    {
        $workspace->authorizePermission('payments.process');
        $data = $request->validate(['idempotency_key' => 'required|uuid']);
        $hash = hash('sha256', json_encode([$sale, $paymentId], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($workspace, $sale, $paymentId, $data, $hash) {
            DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->firstOrFail();
            $payment = $workspace->operations('payments')->where('sale_id', $sale)->where('id', $paymentId)
                ->lockForUpdate()->firstOrFail();
            $requestRecord = DB::table('sale_payment_requests')->where('shop_id', $workspace->shop)
                ->where('sale_id', $sale)->where('payment_id', $paymentId)->lockForUpdate()->firstOrFail();
            if ($requestRecord->confirmation_key !== null) {
                abort_unless(
                    $requestRecord->confirmation_key === $data['idempotency_key']
                        && hash_equals($requestRecord->confirmation_hash, $hash),
                    409,
                    'This payment was already confirmed with a different key.',
                );

                return response()->json($payment);
            }
            abort_unless($payment->status === 'pending', 409, 'Only pending payments can be confirmed.');
            $saleRecord = $workspace->operations('sales')->where('id', $sale)->lockForUpdate()->firstOrFail();
            if ($saleRecord->customer_id !== null) {
                $account = $workspace->records('customers')->where('id', $saleRecord->customer_id)->lockForUpdate()->firstOrFail();
                if ((int) $payment->amount_minor > (int) $account->balance_minor) {
                    throw ValidationException::withMessages(["amount_minor" => "The payment exceeds the customer's outstanding balance."]);
                }
                $workspace->records('customers')->where('id', $account->id)->decrement('balance_minor', $payment->amount_minor);
            }
            DB::table('sale_payment_requests')->where('id', $requestRecord->id)->update([
                'confirmation_key' => $data['idempotency_key'],
                'confirmation_hash' => $hash,
            ]);
            $workspace->operations('payments')->where('id', $paymentId)->update([
                'status' => 'confirmed',
                'confirmed_at' => now(),
            ]);

            return response()->json($workspace->operations('payments')->where('id', $paymentId)->firstOrFail());
        }, 3);
    }

    public function failForSale(Request $request, Workspace $workspace, int $sale, int $paymentId)
    {
        $workspace->authorizePermission('payments.process');
        $data = $request->validate(['idempotency_key' => 'required|uuid']);
        $hash = hash('sha256', json_encode([$sale, $paymentId, 'failed'], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($workspace, $sale, $paymentId, $data, $hash) {
            DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->firstOrFail();
            $payment = $workspace->operations('payments')->where('sale_id', $sale)->where('id', $paymentId)
                ->lockForUpdate()->firstOrFail();
            $requestRecord = DB::table('sale_payment_requests')->where('shop_id', $workspace->shop)
                ->where('sale_id', $sale)->where('payment_id', $paymentId)->lockForUpdate()->firstOrFail();
            if ($requestRecord->confirmation_key !== null) {
                abort_unless(
                    $requestRecord->confirmation_key === $data['idempotency_key']
                        && hash_equals($requestRecord->confirmation_hash, $hash)
                        && $payment->status === 'failed',
                    409,
                    'This payment already has a different final state.',
                );

                return response()->json($payment);
            }
            abort_unless($payment->status === 'pending', 409, 'Only pending payments can be failed.');
            DB::table('sale_payment_requests')->where('id', $requestRecord->id)->update([
                'confirmation_key' => $data['idempotency_key'],
                'confirmation_hash' => $hash,
            ]);
            $workspace->operations('payments')->where('id', $paymentId)->update(['status' => 'failed']);

            return response()->json($workspace->operations('payments')->where('id', $paymentId)->firstOrFail());
        }, 3);
    }

    public function refundForSale(Request $request, Workspace $workspace, int $sale, int $paymentId)
    {
        $workspace->authorizePermission('refunds.approve');
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'return_id' => ['required', 'integer', $workspace->exists('sale_returns')],
        ]);
        $hash = hash('sha256', json_encode([$sale, $paymentId, (int) $data['return_id']], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $workspace, $sale, $paymentId, $data, $hash) {
            DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->firstOrFail();
            $existing = DB::table('sale_payment_refund_requests')->where('shop_id', $workspace->shop)
                ->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing !== null) {
                abort_unless(
                    (int) $existing->sale_id === $sale && (int) $existing->payment_id === $paymentId
                        && (int) $existing->return_id === (int) $data['return_id']
                        && hash_equals($existing->request_hash, $hash),
                    409,
                    'The payment refund key is already in use.',
                );
                $request->attributes->set('audit_replay', true);

                return response()->json($workspace->operations('payments')->where('id', $paymentId)->firstOrFail());
            }
            $payment = $workspace->operations('payments')->where('sale_id', $sale)->where('id', $paymentId)
                ->lockForUpdate()->firstOrFail();
            $return = $workspace->operations('sale_returns')->where('sale_id', $sale)
                ->where('id', $data['return_id'])->where('payment_id', $paymentId)->firstOrFail();
            abort_unless($payment->status === 'confirmed', 409, 'Only confirmed payments can be refunded.');
            abort_unless((int) $return->total_minor > 0, 409, 'The return has no refundable amount.');
            $refundAmount = (int) $return->total_minor;
            abort_unless($refundAmount <= (int) $payment->amount_minor - (int) $payment->refunded_minor, 409, 'The refund exceeds the remaining payment amount.');

            DB::table('sale_payment_refund_requests')->insert([
                'shop_id' => $workspace->shop,
                'sale_id' => $sale,
                'payment_id' => $paymentId,
                'return_id' => $return->id,
                'user_id' => $workspace->user->id,
                'idempotency_key' => $data['idempotency_key'],
                'request_hash' => $hash,
            ]);
            $refunded = (int) $payment->refunded_minor + $refundAmount;
            $workspace->operations('payments')->where('id', $paymentId)->update([
                'refunded_minor' => $refunded,
                'status' => $refunded === (int) $payment->amount_minor ? 'refunded' : 'confirmed',
            ]);
            $request->attributes->set('audit_subject_id', $paymentId);
            $request->attributes->set('audit_branch_id', (int) $payment->branch_id);
            $request->attributes->set('audit_details', ['return_id' => (int) $return->id, 'amount_minor' => (int) $return->total_minor]);

            return response()->json($workspace->operations('payments')->where('id', $paymentId)->firstOrFail());
        }, 3);
    }

    public function creditCustomers(Workspace $workspace)
    {
        $workspace->authorizePermission('shop.admin');

        return $workspace->records('customers')->where('credit_limit_minor', '>', 0)->orderBy('id')->paginate(50);
    }

    public function save(Request $request, Workspace $workspace, ?int $customer = null)
    {
        $workspace->authorizePermission($customer === null ? 'payments.process' : 'shop.admin');
        $data = $request->validate([
            'branch_id' => 'required|integer',
            'shift_id' => ['sometimes', 'required', 'integer', $workspace->exists('register_shifts')],
            'idempotency_key' => 'required|uuid',
            'method' => ['required', Rule::in(Workspace::METHODS)],
            'amount_minor' => 'required|integer|between:1,100000000000',
            'reference' => 'nullable|string|max:160',
        ]);
        if ($data['method'] === 'mpesa') {
            throw ValidationException::withMessages(['method' => 'Use a verified M-Pesa payment intent for provider settlement.']);
        }
        $branch = $workspace->branch($data['branch_id']);

        return DB::transaction(function () use ($workspace, $customer, $branch, $data) {
            DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->first();
            $existing = $workspace->records('payments')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing !== null) {
                abort_unless(
                    (int) $existing->branch_id === $branch && (int) $existing->user_id === (int) $workspace->user->id
                        && ($existing->customer_id === null ? null : (int) $existing->customer_id) === $customer
                        && $existing->method === $data['method']
                        && $existing->amount_minor === (int) $data['amount_minor'] && $existing->reference === ($data['reference'] ?? null)
                        && ($existing->shift_id === null ? null : (int) $existing->shift_id) === (isset($data['shift_id']) ? (int) $data['shift_id'] : null),
                    409,
                    'The payment key is already in use.',
                );

                return response()->json($existing);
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
            }

            if ($customer !== null) {
                $query = $workspace->records('customers')->where('id', $customer);
                $account = (clone $query)->lockForUpdate()->firstOrFail();
                if ($data['amount_minor'] > $account->balance_minor) {
                    throw ValidationException::withMessages(['amount_minor' => 'Repayment exceeds the outstanding balance.']);
                }
                $query->decrement('balance_minor', $data['amount_minor']);
            }
            $id = $this->record(
                $workspace, $branch, $customer === null ? 'manual' : 'repayment',
                $data['method'], $data['amount_minor'], $data['reference'] ?? null, $customer, key: $data['idempotency_key'],
                shift: $shift?->id,
            );

            return response()->json($workspace->operations('payments')->where('id', $id)->firstOrFail(), 201);
        }, 3);
    }

    public function record(
        Workspace $workspace,
        int $branch,
        string $kind,
        string $method,
        int $amount,
        ?string $reference,
        ?int $customer = null,
        ?int $sale = null,
        ?string $key = null,
        ?int $shift = null,
        ?int $giftCard = null,
        ?int $tendered = null,
    ): int
    {
        return DB::table('payments')->insertGetId([
            'shop_id' => $workspace->shop,
            'branch_id' => $branch,
            'user_id' => $workspace->user->id,
            'sale_id' => $sale,
            'shift_id' => $shift,
            'gift_card_id' => $giftCard,
            'idempotency_key' => $key,
            'customer_id' => $customer,
            'kind' => $kind,
            'method' => $method,
            'amount_minor' => $amount,
            'amount_tendered_minor' => $tendered,
            'change_minor' => $tendered === null ? 0 : $tendered - $amount,
            'reference' => $reference,
            'status' => 'confirmed',
            'confirmed_at' => now(),
        ]);
    }
}
