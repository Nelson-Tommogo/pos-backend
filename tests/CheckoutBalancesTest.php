<?php

namespace Tests;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class CheckoutBalancesTest extends PostgresCase
{
    private int $pushes = 0;
    private ?string $checkoutRequestId = null;
    private ?string $merchantRequestId = null;
    private string $queryResult = '0';
    private int $expectedPushAmount = 100;

    protected function fakeProvider(): void
    {
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'fake-token']),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => function (ClientRequest $request) {
                $this->pushes++;
                $this->assertSame($this->expectedPushAmount, $request['Amount']);
                $this->assertSame('254712345678', $request['PhoneNumber']);
                $this->checkoutRequestId = 'pos-checkout-'.$this->pushes;
                $this->merchantRequestId = 'pos-merchant-'.$this->pushes;

                return Http::response([
                    'ResponseCode' => '0',
                    'CheckoutRequestID' => $this->checkoutRequestId,
                    'MerchantRequestID' => $this->merchantRequestId,
                ]);
            },
            'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => function (ClientRequest $request) {
                return Http::response([
                    'ResponseCode' => '0',
                    'CheckoutRequestID' => $request['CheckoutRequestID'],
                    'MerchantRequestID' => $this->merchantRequestId,
                    'ResultCode' => $this->queryResult,
                ]);
            },
        ]);
    }

    public function testDiscountLoyaltyGiftCardAndReturnsAreBalancedAndScoped(): void
    {
        [$admin] = $this->shop($this->platform(), 'balance-shop');
        $branch = $this->branch($admin);
        [$cashier] = $this->cashier($admin, $branch);
        $manager = $this->api(201, 'POST', 'users', [
            'name' => 'Branch manager',
            'email' => 'manager@example.test',
            'password' => self::PASSWORD,
            'role' => 'branch_manager',
            'branch_id' => $branch,
        ], $admin);
        $managerToken = $this->api(200, 'POST', 'auth/login', [
            'email' => 'manager@example.test',
            'password' => self::PASSWORD,
        ])['token'];
        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Tea', 'sku' => 'BALANCE-TEA', 'price_minor' => 10000, 'cost_minor' => 3000,
        ], $admin)['id'];
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => 10, 'note' => 'Opening stock',
        ], $admin);
        $customer = $this->api(201, 'POST', 'customers', [
            'name' => 'Loyal buyer', 'credit_limit_minor' => 0,
        ], $admin)['id'];
        DB::table('customers')->where('id', $customer)->update(['loyalty_points' => 500]);
        $this->api(200, 'PATCH', 'settings', ['tax_bps' => 1600], $admin);
        $register = $this->api(201, 'POST', 'registers', [
            'branch_id' => $branch, 'assigned_user_id' => $manager['id'], 'name' => 'Manager till',
        ], $admin)['id'];
        $shift = $this->api(201, 'POST', "registers/$register/shifts", [
            'idempotency_key' => $this->key(), 'opening_cash_minor' => 0,
        ], $managerToken)['id'];

        $checkout = [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'shift_id' => $shift,
            'customer_id' => $customer,
            'discount_minor' => 1000,
            'loyalty_points_redeemed' => 200,
            'items' => [['product_id' => $product, 'quantity' => 1]],
            'method' => 'cash',
        ];
        $this->api(403, 'POST', 'sales/checkout', array_replace($checkout, ['discount_minor' => 100]), $cashier);
        $sale = $this->api(201, 'POST', 'sales/checkout', $checkout, $managerToken);
        $this->assertSame(8800, $sale['subtotal_minor'] - $sale['discount_minor'] - $sale['loyalty_discount_minor']);
        $this->assertSame(10208, $sale['total_minor']);
        $this->assertSame(88, $sale['loyalty_points_earned']);
        $this->assertSame(388, (int) DB::table('customers')->where('id', $customer)->value('loyalty_points'));

        $returned = $this->api(201, 'POST', "sales/{$sale['id']}/returns", [
            'idempotency_key' => $this->key(),
            'shift_id' => $shift,
            'refund_method' => 'cash',
            'restock' => true,
            'items' => [['product_id' => $product, 'quantity' => 1]],
        ], $managerToken);
        $this->assertSame(8800, $returned['subtotal_minor']);
        $this->assertSame(10208, $returned['total_minor']);
        $this->assertSame(500, (int) DB::table('customers')->where('id', $customer)->value('loyalty_points'));

        $giftKey = $this->key();
        $gift = $this->api(201, 'POST', 'gift-cards', [
            'idempotency_key' => $giftKey, 'amount_minor' => 5000,
        ], $admin);
        $retryGift = $this->api(200, 'POST', 'gift-cards', [
            'idempotency_key' => $giftKey, 'amount_minor' => 5000,
        ], $admin);
        $this->assertSame($gift['code'], $retryGift['code']);
        $this->api(403, 'POST', 'gift-cards', [
            'idempotency_key' => $this->key(), 'amount_minor' => 1000,
        ], $cashier);

        $giftSale = $this->api(201, 'POST', 'sales/checkout', [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'shift_id' => $shift,
            'items' => [['product_id' => $product, 'quantity' => 1]],
            'tenders' => [
                ['method' => 'gift_card', 'amount_minor' => 5000, 'gift_card_code' => $gift['code']],
                ['method' => 'cash', 'amount_minor' => 6600],
            ],
        ], $managerToken);
        $this->assertSame(11600, $giftSale['total_minor']);
        $this->assertSame(0, (int) DB::table('gift_cards')->where('id', $gift['id'])->value('balance_minor'));
        $this->assertSame(2, DB::table('gift_card_transactions')->where('gift_card_id', $gift['id'])->count());

        $returnGift = $this->api(201, 'POST', 'gift-cards', [
            'idempotency_key' => $this->key(), 'amount_minor' => 11600,
        ], $admin);
        $giftPaidSale = $this->api(201, 'POST', 'sales/checkout', [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'shift_id' => $shift,
            'items' => [['product_id' => $product, 'quantity' => 1]],
            'method' => 'gift_card',
            'gift_card_code' => $returnGift['code'],
        ], $managerToken);
        $giftRefund = $this->api(201, 'POST', "sales/{$giftPaidSale['id']}/returns", [
            'idempotency_key' => $this->key(),
            'shift_id' => $shift,
            'refund_method' => 'gift_card',
            'items' => [['product_id' => $product, 'quantity' => 1]],
        ], $managerToken);
        $this->assertSame(11600, $giftRefund['total_minor']);
        $this->assertSame(11600, (int) DB::table('gift_cards')->where('id', $returnGift['id'])->value('balance_minor'));
        $this->api(422, 'POST', "sales/{$giftSale['id']}/returns", [
            'idempotency_key' => $this->key(),
            'shift_id' => $shift,
            'refund_method' => 'cash',
            'items' => [['product_id' => $product, 'quantity' => 1]],
        ], $managerToken);
    }

    public function testMpesaIntentReservesStockAndOnlySettlesAfterProviderQuery(): void
    {
        [$admin] = $this->shop($this->platform(), 'provider-shop');
        $branch = $this->branch($admin);
        [$cashier] = $this->cashier($admin, $branch);
        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Coffee', 'sku' => 'PROVIDER-COFFEE', 'price_minor' => 10000, 'cost_minor' => 4000,
        ], $admin)['id'];
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => 2, 'note' => 'Opening stock',
        ], $admin);
        $checkout = [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'items' => [['product_id' => $product, 'quantity' => 1]],
            'phone' => '0712345678',
        ];

        $intent = $this->api(202, 'POST', 'sales/payment-intents', $checkout, $cashier);
        $this->assertSame('pending', $intent['state']);
        $this->assertSame(10000, $intent['amount_minor']);
        $this->assertSame(1, (int) $this->api(200, 'GET', "inventory/$branch/$product", token: $admin)['reserved_quantity']);
        $this->api(422, 'POST', 'sales/checkout', [
            ...$checkout,
            'method' => 'mpesa',
        ], $cashier);

        $this->api(200, 'POST', 'payments/mpesa/callback', ['Body' => ['stkCallback' => [
            'CheckoutRequestID' => $this->checkoutRequestId,
            'ResultCode' => 1032,
        ]]]);
        $settled = $this->api(200, 'POST', "sales/payment-intents/{$intent['id']}/reconcile", token: $cashier);
        $this->assertSame('settled', $settled['state']);
        $this->assertNotNull($settled['sale_id']);
        $this->assertSame(1, $this->pushes);
        $this->assertSame(1, DB::table('payments')->where('sale_id', $settled['sale_id'])->where('method', 'mpesa')->count());
        $this->assertSame(1, (int) $this->api(200, 'GET', "inventory/$branch/$product", token: $admin)['quantity']);
        $this->assertSame(0, (int) $this->api(200, 'GET', "inventory/$branch/$product", token: $admin)['reserved_quantity']);
        $this->assertSame($intent['id'], $this->api(200, 'POST', 'sales/payment-intents', $checkout, $cashier)['id']);
    }

    public function testExpiredMpesaIntentReleasesReservationAndLateSuccessNeedsReview(): void
    {
        [$admin] = $this->shop($this->platform(), 'expired-provider-shop');
        $branch = $this->branch($admin);
        [$cashier] = $this->cashier($admin, $branch);
        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Rice', 'sku' => 'PROVIDER-RICE', 'price_minor' => 10000, 'cost_minor' => 5000,
        ], $admin)['id'];
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => 1, 'note' => 'Opening stock',
        ], $admin);
        $intent = $this->api(202, 'POST', 'sales/payment-intents', [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'items' => [['product_id' => $product, 'quantity' => 1]],
            'phone' => '0712345678',
        ], $cashier);
        DB::table('payment_intents')->where('id', $intent['id'])->update(['expires_at' => now()->subMinute()]);

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('pos:reconcile-sale-payments'));
        $expired = $this->api(200, 'GET', "sales/payment-intents/{$intent['id']}", token: $cashier);
        $this->assertSame('review', $expired['state']);
        $this->assertSame(0, (int) $this->api(200, 'GET', "inventory/$branch/$product", token: $admin)['reserved_quantity']);

        $this->queryResult = '0';
        DB::table('payment_intents')->where('id', $intent['id'])->update(['checked_at' => now()->subMinute()]);
        $late = $this->api(200, 'POST', "sales/payment-intents/{$intent['id']}/reconcile", token: $cashier);
        $this->assertSame('review', $late['state']);
        $this->assertNull($late['sale_id']);
        $this->assertSame(0, DB::table('sales')->count());
    }

    public function testPackageIntentReservesAndReleasesTheOriginalBaseUnitQuantity(): void
    {
        [$admin] = $this->shop($this->platform(), 'package-provider-shop');
        $branch = $this->branch($admin);
        [$cashier] = $this->cashier($admin, $branch);
        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Packaged tea',
            'sku' => 'PROVIDER-PACKAGED-TEA',
            'price_minor' => 10000,
            'cost_minor' => 4000,
            'unit_conversions' => ['dozen' => 12],
        ], $admin)['id'];
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => 24, 'note' => 'Opening stock',
        ], $admin);
        $this->expectedPushAmount = 1200;
        $intent = $this->api(202, 'POST', 'sales/payment-intents', [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'items' => [['product_id' => $product, 'quantity' => 1, 'unit' => 'dozen']],
            'phone' => '0712345678',
        ], $cashier);
        $this->assertSame(120000, $intent['amount_minor']);
        $this->assertSame(12, (int) $this->api(200, 'GET', "inventory/$branch/$product", token: $admin)['reserved_quantity']);

        $this->api(200, 'PATCH', "products/$product", [
            'unit_conversions' => ['dozen' => 24],
        ], $admin);
        DB::table('payment_intents')->where('id', $intent['id'])->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('pos:reconcile-sale-payments'));
        $expired = $this->api(200, 'GET', "sales/payment-intents/{$intent['id']}", token: $cashier);
        $this->assertSame('review', $expired['state']);
        $this->assertSame(0, (int) $this->api(200, 'GET', "inventory/$branch/$product", token: $admin)['reserved_quantity']);
        $this->assertSame(24, (int) $this->api(200, 'GET', "inventory/$branch/$product", token: $admin)['quantity']);
    }
}
