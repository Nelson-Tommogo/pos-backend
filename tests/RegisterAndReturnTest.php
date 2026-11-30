<?php

namespace Tests;

use Illuminate\Support\Facades\DB;

final class RegisterAndReturnTest extends PostgresCase
{
    public function testCreditTenderAndCreditReturnStayWithinOriginalReceivable(): void
    {
        [$admin] = $this->shop($this->platform(), 'credit-shop');
        $branch = $this->branch($admin);
        [$cashier] = $this->cashier($admin, $branch);
        $cashierId = DB::table('users')->where('email', 'cashier@example.test')->value('id');
        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Coffee', 'sku' => 'COFFEE-CREDIT', 'price_minor' => 10000, 'cost_minor' => 4000,
        ], $admin)['id'];
        $customer = $this->api(201, 'POST', 'customers', [
            'name' => 'Credit buyer', 'credit_limit_minor' => 20000,
        ], $admin)['id'];
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => 2, 'note' => 'Opening stock',
        ], $admin);
        $register = $this->api(201, 'POST', 'registers', [
            'branch_id' => $branch, 'assigned_user_id' => $cashierId, 'name' => 'Credit till',
        ], $admin)['id'];
        $shift = $this->api(201, 'POST', "registers/$register/shifts", [
            'idempotency_key' => $this->key(), 'opening_cash_minor' => 0,
        ], $cashier)['id'];
        $sale = $this->api(201, 'POST', 'sales/checkout', [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'shift_id' => $shift,
            'customer_id' => $customer,
            'items' => [['product_id' => $product, 'quantity' => 1]],
            'method' => 'credit',
        ], $cashier);
        $this->assertSame(10000, (int) DB::table('customers')->where('id', $customer)->value('balance_minor'));

        $returned = $this->api(201, 'POST', "sales/{$sale['id']}/returns", [
            'idempotency_key' => $this->key(),
            'shift_id' => $shift,
            'refund_method' => 'credit',
            'items' => [['product_id' => $product, 'quantity' => 1]],
        ], $cashier);
        $this->assertSame(10000, $returned['total_minor']);
        $this->assertSame(0, (int) DB::table('customers')->where('id', $customer)->value('balance_minor'));
        $this->api(422, 'POST', "sales/{$sale['id']}/returns", [
            'idempotency_key' => $this->key(),
            'shift_id' => $shift,
            'refund_method' => 'credit',
            'items' => [['product_id' => $product, 'quantity' => 1]],
        ], $cashier);
    }

    public function testSplitTendersReturnsAndShiftCloseoutAreAtomicAndIdempotent(): void
    {
        [$admin] = $this->shop($this->platform());
        $branch = $this->branch($admin);
        [$cashier] = $this->cashier($admin, $branch);
        $cashierId = DB::table('users')->where('email', 'cashier@example.test')->value('id');
        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Tea', 'sku' => 'TEA-RETURN', 'price_minor' => 10000, 'cost_minor' => 3500,
        ], $admin)['id'];
        $this->api(200, 'PATCH', 'settings', ['tax_bps' => 1600], $admin);
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => 10, 'note' => 'Opening stock',
        ], $admin);
        $register = $this->api(201, 'POST', 'registers', [
            'branch_id' => $branch, 'assigned_user_id' => $cashierId, 'name' => 'Front counter',
        ], $admin)['id'];
        $this->api(422, 'PATCH', "users/$cashierId", ['role' => 'stock_clerk'], $admin);
        $openShift = ['idempotency_key' => $this->key(), 'opening_cash_minor' => 2000];
        $shift = $this->api(201, 'POST', "registers/$register/shifts", $openShift, $cashier)['id'];
        $this->assertSame($shift, $this->api(200, 'POST', "registers/$register/shifts", $openShift, $cashier)['id']);

        $sale = $this->api(201, 'POST', 'sales/checkout', [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'shift_id' => $shift,
            'items' => [['product_id' => $product, 'quantity' => 2]],
            'tenders' => [
                ['method' => 'cash', 'amount_minor' => 5000],
                ['method' => 'card', 'amount_minor' => 18200, 'reference' => 'terminal-1'],
            ],
        ], $cashier);
        $this->assertSame(23200, $sale['total_minor']);
        $this->assertCount(2, $sale['payments']);
        $this->assertSame(8, $this->api(200, 'GET', "inventory/$branch/$product", token: $admin)['quantity']);

        $firstReturn = [
            'idempotency_key' => $this->key(),
            'shift_id' => $shift,
            'refund_method' => 'card',
            'reference' => 'card-refund-1',
            'restock' => true,
            'items' => [['product_id' => $product, 'quantity' => 1]],
        ];
        $returned = $this->api(201, 'POST', "sales/{$sale['id']}/returns", $firstReturn, $cashier);
        $this->assertSame(11600, $returned['total_minor']);
        $this->assertTrue($returned['restocked']);
        $this->assertSame($returned['id'], $this->api(200, 'POST', "sales/{$sale['id']}/returns", $firstReturn, $cashier)['id']);

        $secondReturn = [
            'idempotency_key' => $this->key(),
            'shift_id' => $shift,
            'refund_method' => 'mpesa',
            'items' => [['product_id' => $product, 'quantity' => 1]],
        ];
        $second = $this->api(201, 'POST', "sales/{$sale['id']}/returns", $secondReturn, $cashier);
        $this->assertFalse($second['restocked']);
        $this->api(422, 'POST', "sales/{$sale['id']}/returns", array_replace($secondReturn, ['idempotency_key' => $this->key()]), $cashier);
        $this->assertSame(9, $this->api(200, 'GET', "inventory/$branch/$product", token: $admin)['quantity']);

        $this->api(422, 'POST', "shifts/$shift/cash-movements", [
            'idempotency_key' => $this->key(),
            'direction' => 'out', 'reason' => 'payout', 'amount_minor' => 8000, 'note' => 'Exceeds till',
        ], $cashier);
        $paidIn = [
            'idempotency_key' => $this->key(),
            'direction' => 'in', 'reason' => 'paid_in', 'amount_minor' => 1000, 'note' => 'Till float top-up',
        ];
        $paidInResult = $this->api(201, 'POST', "shifts/$shift/cash-movements", $paidIn, $cashier);
        $this->assertSame($paidInResult['id'], $this->api(200, 'POST', "shifts/$shift/cash-movements", $paidIn, $cashier)['id']);
        $this->api(201, 'POST', "shifts/$shift/cash-movements", [
            'idempotency_key' => $this->key(),
            'direction' => 'out', 'reason' => 'payout', 'amount_minor' => 1000, 'note' => 'Approved payout',
        ], $cashier);
        $closeout = [
            'idempotency_key' => $this->key(),
            'counted_cash_minor' => 7000,
        ];
        $closed = $this->api(200, 'POST', "shifts/$shift/close", $closeout, $cashier);
        $this->api(200, 'POST', "shifts/$shift/close", $closeout, $cashier);
        $this->api(409, 'POST', "shifts/$shift/close", array_replace($closeout, ['counted_cash_minor' => 7001]), $cashier);
        $this->assertSame(7000, $closed['expected_cash_minor']);
        $this->assertSame(0, $closed['variance_cash_minor']);
        $this->assertNotNull($closed['closed_at']);
        $this->assertSame(2, DB::table('audit_events')->where('action', 'sale.return')->count());
        $analytics = $this->api(200, 'GET', 'analytics?branch_id='.$branch, token: $admin);
        $this->assertSame(2, $analytics['returns']['return_count']);
        $this->assertSame(0, $analytics['net_sales_minor']);
        $this->assertSame(-3500, $analytics['gross_profit_minor']);
    }
}
