<?php

namespace App\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegisterController
{
    public function index(Workspace $workspace)
    {
        $workspace->authorizeRead(array_unique([...Workspace::SALES, ...Workspace::FINANCE]));

        $registers = $workspace->operations('registers');
        if ($workspace->user->role !== 'platform_admin'
            && ! in_array($workspace->user->role, ['administrator', 'branch_manager', 'store_manager'], true)) {
            $registers->where('assigned_user_id', $workspace->user->id);
        }

        return $registers->orderBy('branch_id')->orderBy('name')->paginate(50)
            ->through(function (object $register) use ($workspace): object {
                $register->open_shift = $workspace->operations('register_shifts')
                    ->where('register_id', $register->id)->whereNull('closed_at')->first();
                if ($register->open_shift !== null) {
                    $register->open_shift = $this->summary($register->open_shift);
                }

                return $register;
            });
    }

    public function create(Request $request, Workspace $workspace)
    {
        $workspace->authorize(['administrator', 'branch_manager', 'store_manager']);
        $data = $request->validate([
            'branch_id' => 'required|integer',
            'assigned_user_id' => ['required', 'integer', $workspace->exists('users')],
            'name' => 'required|string|max:120',
        ]);
        $branch = $workspace->branch($data['branch_id']);
        $assignedUser = $workspace->records('users')->where('id', $data['assigned_user_id'])->firstOrFail();
        if ((int) $assignedUser->branch_id !== $branch || ! in_array($assignedUser->role, Workspace::SALES, true)) {
            throw ValidationException::withMessages([
                'assigned_user_id' => 'Assign a sales-role user from the register branch.',
            ]);
        }

        $register = $workspace->records('registers')->insertGetId([
            'shop_id' => $workspace->shop,
            'branch_id' => $branch,
            'assigned_user_id' => $assignedUser->id,
            'name' => $data['name'],
        ]);

        return response()->json($workspace->operations('registers')->where('id', $register)->firstOrFail(), 201);
    }

    public function update(Request $request, Workspace $workspace, int $register)
    {
        $workspace->authorize(['administrator', 'branch_manager', 'store_manager']);
        $data = $request->validate([
            'assigned_user_id' => ['sometimes', 'required', 'integer', $workspace->exists('users')],
            'name' => 'sometimes|required|string|max:120',
            'active' => 'sometimes|required|boolean',
        ]);

        return DB::transaction(function () use ($workspace, $register, $data) {
            $query = $workspace->operations('registers')->where('id', $register);
            $current = (clone $query)->lockForUpdate()->firstOrFail();
            if (isset($data['assigned_user_id'])) {
                $assignedUser = $workspace->records('users')->where('id', $data['assigned_user_id'])->firstOrFail();
                if ((int) $assignedUser->branch_id !== (int) $current->branch_id || ! in_array($assignedUser->role, Workspace::SALES, true)) {
                    throw ValidationException::withMessages([
                        'assigned_user_id' => 'Assign a sales-role user from the register branch.',
                    ]);
                }
            }
            $hasOpenShift = $workspace->records('register_shifts')->where('register_id', $register)->whereNull('closed_at')->exists();
            if (isset($data['active']) && ! $data['active'] && $hasOpenShift) {
                throw ValidationException::withMessages(['active' => 'Close the open shift before deactivating this register.']);
            }
            if (isset($data['assigned_user_id']) && (int) $data['assigned_user_id'] !== (int) $current->assigned_user_id && $hasOpenShift) {
                throw ValidationException::withMessages(['assigned_user_id' => 'Close the open shift before reassigning this register.']);
            }
            if ($data !== []) {
                $query->update($data);
            }

            return response()->json($query->firstOrFail());
        }, 3);
    }

    public function open(Request $request, Workspace $workspace, int $register)
    {
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'opening_cash_minor' => 'required|integer|between:0,2000000000000000',
        ]);

        return DB::transaction(function () use ($request, $workspace, $register, $data) {
            DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->first();
            $existing = $workspace->records('register_shifts')->where('open_idempotency_key', $data['idempotency_key'])->first();
            if ($existing !== null) {
                abort_unless(
                    (int) $existing->register_id === $register && (int) $existing->user_id === $workspace->user->id
                        && (int) $existing->opening_cash_minor === (int) $data['opening_cash_minor'],
                    409,
                    'The shift opening key is already in use.',
                );
                $request->attributes->set('audit_replay', true);

                return response()->json($this->details($workspace, $existing));
            }
            $record = $workspace->operations('registers')->where('id', $register)->lockForUpdate()->firstOrFail();
            $this->authorizeAssignedUser($workspace, $record);
            abort_unless($record->active, 409, 'This register is inactive.');
            if ($workspace->records('register_shifts')->where('register_id', $register)->whereNull('closed_at')->exists()) {
                abort(409, 'This register already has an open shift.');
            }
            if ($workspace->records('register_shifts')->where('user_id', $workspace->user->id)->whereNull('closed_at')->exists()) {
                abort(409, 'This cashier already has an open shift.');
            }

            $shift = DB::table('register_shifts')->insertGetId([
                'shop_id' => $workspace->shop,
                'branch_id' => $record->branch_id,
                'register_id' => $record->id,
                'user_id' => $workspace->user->id,
                'open_idempotency_key' => $data['idempotency_key'],
                'opening_cash_minor' => $data['opening_cash_minor'],
            ]);
            $request->attributes->set('audit_subject_id', $shift);
            $request->attributes->set('audit_branch_id', $record->branch_id);
            $request->attributes->set('audit_details', ['register_id' => $record->id, 'opening_cash_minor' => (int) $data['opening_cash_minor']]);

            return response()->json($this->details(
                $workspace,
                $workspace->operations('register_shifts')->where('id', $shift)->firstOrFail(),
            ), 201);
        }, 3);
    }

    public function show(Workspace $workspace, int $shift)
    {
        $record = $workspace->operations('register_shifts')->where('id', $shift)->firstOrFail();
        $this->authorizeShiftReadAccess($workspace, $record);

        return response()->json($this->details($workspace, $record));
    }

    public function current(Workspace $workspace)
    {
        $workspace->authorizeRead(array_unique([...Workspace::SALES, ...Workspace::FINANCE]));
        $record = $workspace->records('register_shifts')->where('user_id', $workspace->user->id)
            ->whereNull('closed_at')->first();

        return response()->json(['shift' => $record === null ? null : $this->details($workspace, $record)]);
    }

    public function report(Workspace $workspace, int $shift)
    {
        $workspace->authorizeRead(Workspace::MANAGERS);
        $record = $workspace->operations('register_shifts')->where('id', $shift)->firstOrFail();
        $sales = $workspace->operations('sales')->where('shift_id', $shift);
        $payments = $workspace->operations('payments')->where('shift_id', $shift)->where('status', 'confirmed');
        $returns = $workspace->operations('sale_returns')->where('shift_id', $shift);
        $cashMovements = DB::table('shift_cash_movements')->where('shop_id', $workspace->shop)->where('shift_id', $shift);
        $expected = ShiftCashBalance::expected($workspace, $record);
        $report = $this->details($workspace, $record);
        $report->expected_cash_minor = $expected;
        $report->sales_summary = [
            'order_count' => (int) (clone $sales)->count(),
            'total_minor' => (int) (clone $sales)->sum('total_minor'),
        ];
        $report->payment_breakdown = (clone $payments)->selectRaw('method, sum(amount_minor)::bigint AS total_minor')
            ->groupBy('method')->orderBy('method')->get();
        $report->cash_in_minor = (int) (clone $cashMovements)->where('direction', 'in')->sum('amount_minor');
        $report->cash_out_minor = (int) (clone $cashMovements)->where('direction', 'out')->sum('amount_minor');
        $report->cash_sales_minor = (int) (clone $payments)->where('method', 'cash')->where('kind', 'sale')->sum('amount_minor');
        $report->cash_refunds_minor = (int) (clone $returns)->where('refund_method', 'cash')->sum('total_minor');

        return response()->json($report);
    }

    public function movements(Request $request, Workspace $workspace, int $shift)
    {
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'direction' => 'required|in:in,out',
            'reason' => 'required|in:paid_in,payout,drop',
            'amount_minor' => 'required|integer|between:1,2000000000000000',
            'note' => 'required|string|max:255',
        ]);
        if (($data['direction'] === 'in') !== ($data['reason'] === 'paid_in')) {
            throw ValidationException::withMessages(['reason' => 'Paid-ins add cash; payouts and drops remove cash.']);
        }
        $requestHash = hash('sha256', json_encode([
            (int) $shift, $data['direction'], $data['reason'], (int) $data['amount_minor'], $data['note'],
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $workspace, $shift, $data, $requestHash) {
            $record = $workspace->operations('register_shifts')->where('id', $shift)->lockForUpdate()->firstOrFail();
            $this->authorizeAssignedUser($workspace, DB::table('registers')->where('shop_id', $workspace->shop)->where('id', $record->register_id)->firstOrFail());
            $existing = DB::table('shift_cash_movements')->where('shop_id', $workspace->shop)
                ->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing !== null) {
                abort_unless(
                    (int) $existing->shift_id === $shift && (int) $existing->user_id === $workspace->user->id
                        && hash_equals($existing->request_hash, $requestHash),
                    409,
                    'The cash movement key is already in use.',
                );
                $request->attributes->set('audit_replay', true);

                return response()->json($this->movement($existing));
            }
            abort_if($record->closed_at !== null, 409, 'The shift is already closed.');
            if ($data['direction'] === 'out' && (int) $data['amount_minor'] > ShiftCashBalance::expected($workspace, $record)) {
                throw ValidationException::withMessages(['amount_minor' => 'The cash movement exceeds the available till balance.']);
            }
            $id = DB::table('shift_cash_movements')->insertGetId([
                'shop_id' => $workspace->shop,
                'branch_id' => $record->branch_id,
                'shift_id' => $record->id,
                'user_id' => $workspace->user->id,
                'direction' => $data['direction'],
                'reason' => $data['reason'],
                'idempotency_key' => $data['idempotency_key'],
                'request_hash' => $requestHash,
                'amount_minor' => $data['amount_minor'],
                'note' => $data['note'],
            ]);
            $request->attributes->set('audit_subject_id', $id);
            $request->attributes->set('audit_branch_id', $record->branch_id);
            $request->attributes->set('audit_details', [
                'shift_id' => $record->id,
                'direction' => $data['direction'],
                'reason' => $data['reason'],
                'amount_minor' => (int) $data['amount_minor'],
            ]);

            return response()->json($this->movement(DB::table('shift_cash_movements')->where('id', $id)->first()), 201);
        }, 3);
    }

    public function close(Request $request, Workspace $workspace, int $shift)
    {
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'counted_cash_minor' => 'required|integer|between:0,2000000000000000',
            'close_note' => 'nullable|string|max:255',
        ]);
        $requestHash = hash('sha256', json_encode([
            (int) $shift, (int) $data['counted_cash_minor'], $data['close_note'] ?? null,
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $workspace, $shift, $data, $requestHash) {
            $record = $workspace->operations('register_shifts')->where('id', $shift)->lockForUpdate()->firstOrFail();
            $this->authorizeAssignedUser($workspace, DB::table('registers')->where('shop_id', $workspace->shop)->where('id', $record->register_id)->firstOrFail());
            if ($record->closed_at !== null) {
                abort_unless(
                    $record->close_idempotency_key === $data['idempotency_key']
                        && hash_equals($record->close_request_hash, $requestHash),
                    409,
                    'The shift is already closed with different closeout details.',
                );
                $request->attributes->set('audit_replay', true);

                return response()->json($this->details($workspace, $record));
            }

            $expected = ShiftCashBalance::expected($workspace, $record);
            if ($expected < 0) {
                throw ValidationException::withMessages(['counted_cash_minor' => 'Recorded cash activity makes the expected till balance negative.']);
            }
            $workspace->operations('register_shifts')->where('id', $shift)->update([
                'expected_cash_minor' => $expected,
                'counted_cash_minor' => $data['counted_cash_minor'],
                'variance_cash_minor' => $data['counted_cash_minor'] - $expected,
                'close_note' => $data['close_note'] ?? null,
                'close_idempotency_key' => $data['idempotency_key'],
                'close_request_hash' => $requestHash,
                'closed_at' => now(),
            ]);
            $closed = $workspace->operations('register_shifts')->where('id', $shift)->firstOrFail();
            $request->attributes->set('audit_details', [
                'expected_cash_minor' => $expected,
                'counted_cash_minor' => (int) $data['counted_cash_minor'],
                'variance_cash_minor' => (int) $closed->variance_cash_minor,
            ]);

            return response()->json($this->details($workspace, $closed));
        }, 3);
    }

    private function details(Workspace $workspace, object $shift): object
    {
        $shift = $this->summary($shift);
        $shift->cash_movements = DB::table('shift_cash_movements')->where('shop_id', $workspace->shop)
            ->where('shift_id', $shift->id)->orderBy('id')->get()
            ->map(fn (object $movement) => $this->movement($movement));

        return $shift;
    }

    private function summary(object $shift): object
    {
        unset($shift->open_idempotency_key, $shift->close_idempotency_key, $shift->close_request_hash);

        return $shift;
    }

    private function movement(object $movement): object
    {
        unset($movement->idempotency_key, $movement->request_hash);

        return $movement;
    }

    private function authorizeAssignedUser(Workspace $workspace, object $register): void
    {
        abort_unless((int) $register->assigned_user_id === (int) $workspace->user->id, 403);
    }

    private function authorizeShiftReadAccess(Workspace $workspace, object $shift): void
    {
        if ($workspace->user->role === 'platform_admin') {
            return;
        }

        if ($workspace->user->branch_id !== null) {
            abort_unless($workspace->user->branch_id === $shift->branch_id, 403);
        }
        $register = $workspace->records('registers')->where('id', $shift->register_id)->firstOrFail();
        if ((int) $register->assigned_user_id !== (int) $workspace->user->id) {
            $workspace->authorize(['branch_manager', 'store_manager']);
        }
    }
}
