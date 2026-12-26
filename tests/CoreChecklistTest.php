<?php

namespace Tests;

use App\Http\RoleCatalog;
use Illuminate\Support\Facades\DB;

final class CoreChecklistTest extends PostgresCase
{
    public function testIndexedProductFieldsAndManagerApprovedCartCompletion(): void
    {
        [$admin] = $this->shop($this->platform(), 'catalog-cart');
        $branch = $this->branch($admin);
        [$cashier] = $this->cashier($admin, $branch);
        $cashierId = DB::table('users')->where('email', 'cashier@example.test')->value('id');
        $product = $this->api(201, 'POST', 'products', [
            'name' => 'White Tea',
            'sku' => 'WHITE-TEA',
            'barcode' => '880001',
            'unit' => 'kg',
            'tax_bps' => 1600,
            'tax_inclusive' => true,
            'variants' => [['size' => 'large', 'color' => 'white']],
            'low_stock_threshold' => 2,
            'price_minor' => 11600,
            'cost_minor' => 4000,
        ], $admin);
        $productId = $product['id'];
        $this->assertSame('kg', $product['unit']);
        $this->assertSame([['size' => 'large', 'color' => 'white']], $product['variants']);
        $this->assertSame($productId, $this->api(200, 'GET', 'products/lookup?barcode=880001', token: $cashier)['id']);
        $this->assertSame($productId, $this->api(200, 'GET', 'products/search?q=white', token: $cashier)[0]['id']);
        $this->api(403, 'PUT', "products/$productId", ['price_minor' => 10000], $cashier);
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $productId, 'delta' => 3, 'note' => 'Opening stock',
        ], $admin);

        $register = $this->api(201, 'POST', 'registers', [
            'branch_id' => $branch, 'assigned_user_id' => $cashierId, 'name' => 'Catalog counter',
        ], $admin)['id'];
        $shift = $this->api(201, 'POST', "registers/$register/shifts", [
            'idempotency_key' => $this->key(), 'opening_cash_minor' => 0,
        ], $cashier)['id'];
        $clientUuid = $this->key();
        $cartPayload = [
            'client_uuid' => $clientUuid,
            'branch_id' => $branch,
            'register_id' => $register,
            'device_id' => 'register-01',
            'items' => [['product_id' => $productId, 'quantity' => 1]],
        ];
        $cart = $this->api(201, 'POST', 'sales', $cartPayload, $cashier);
        $this->assertSame($cart['id'], $this->api(200, 'POST', 'sales', $cartPayload, $cashier)['id']);
        $this->api(403, 'POST', "sales/{$cart['id']}/override-price", [
            'product_id' => $productId, 'price_minor' => 10000, 'reason' => 'Manager approval required',
        ], $cashier);
        $this->api(200, 'POST', "sales/{$cart['id']}/discount", ['discount_minor' => 0], $admin);
        $this->api(200, 'POST', "sales/{$cart['id']}/override-price", [
            'product_id' => $productId, 'price_minor' => 10000, 'reason' => 'Approved promotion',
        ], $admin);
        $completion = [
            'idempotency_key' => $this->key(),
            'shift_id' => $shift,
            'method' => 'cash',
            'amount_tendered_minor' => 12000,
        ];
        $sale = $this->api(201, 'POST', "sales/{$cart['id']}/complete", $completion, $cashier);
        $this->assertSame(8621, $sale['subtotal_minor']);
        $this->assertSame(1379, $sale['tax_minor']);
        $this->assertSame(10000, $sale['total_minor']);
        $this->assertNotEmpty($sale['receipt_number']);
        $this->assertSame(2000, $sale['payments'][0]['change_minor']);
        $this->assertSame('register-01', $sale['device_id']);
        $this->assertSame(2, $this->api(200, 'GET', "inventory/$branch/$productId", token: $admin)['quantity']);

        $retry = $this->api(200, 'POST', "sales/{$cart['id']}/complete", $completion, $cashier);
        $this->assertSame($sale['id'], $retry['id']);
        $this->api(409, 'POST', "sales/{$cart['id']}/complete", array_replace($completion, ['idempotency_key' => $this->key()]), $cashier);
        $reprint = $this->api(200, 'GET', "sales/{$sale['id']}/receipt?reprint=1", token: $cashier);
        $this->assertTrue($reprint['is_reprint']);
        $this->assertSame($sale['receipt_number'], $reprint['receipt_number']);
        $this->api(409, 'PATCH', "sales/{$cart['id']}", [
            'items' => [['product_id' => $productId, 'quantity' => 1]],
        ], $cashier);
    }

    public function testOfflineSyncPaymentStateAndCurrentShiftReport(): void
    {
        [$admin] = $this->shop($this->platform(), 'sync-payments');
        $branch = $this->branch($admin);
        [$cashier] = $this->cashier($admin, $branch);
        $cashierId = DB::table('users')->where('email', 'cashier@example.test')->value('id');
        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Coffee', 'sku' => 'SYNC-COFFEE', 'price_minor' => 1000, 'cost_minor' => 400,
        ], $admin)['id'];
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => 10, 'note' => 'Opening stock',
        ], $admin);
        $register = $this->api(201, 'POST', 'registers', [
            'branch_id' => $branch, 'assigned_user_id' => $cashierId, 'name' => 'Sync counter',
        ], $admin)['id'];
        $shift = $this->api(201, 'POST', "registers/$register/shifts", [
            'idempotency_key' => $this->key(), 'opening_cash_minor' => 2000,
        ], $cashier)['id'];
        $this->assertSame($shift, $this->api(200, 'GET', 'shifts/current', token: $cashier)['shift']['id']);

        $offlineSale = [
            'client_uuid' => $this->key(),
            'branch_id' => $branch,
            'device_id' => 'offline-register',
            'shift_id' => $shift,
            'items' => [['product_id' => $product, 'quantity' => 1]],
            'method' => 'cash',
        ];
        $sync = ['sales' => [$offlineSale]];
        $first = $this->api(200, 'POST', 'sync/sales', $sync, $cashier)['sales'][0];
        $second = $this->api(200, 'POST', 'sync/sales', $sync, $cashier)['sales'][0];
        $this->assertSame('synced', $first['sync_status']);
        $this->assertSame($first['sale']['id'], $second['sale']['id']);
        $this->assertSame(9, $this->api(200, 'GET', "inventory/$branch/$product", token: $admin)['quantity']);
        $conflictedOfflineSale = array_replace($offlineSale, [
            'client_uuid' => $this->key(),
            'items' => [['product_id' => $product, 'quantity' => 100]],
        ]);
        $conflict = $this->api(200, 'POST', 'sync/sales', ['sales' => [$conflictedOfflineSale]], $cashier)['sales'][0];
        $this->assertSame('conflict', $conflict['sync_status']);
        $syncStatus = $this->api(200, 'GET', 'sync/sales/'.$conflictedOfflineSale['client_uuid'], token: $cashier);
        $this->assertSame('conflict', $syncStatus['sync_status']);
        $this->assertSame(1, $this->api(200, 'GET', "reports/sales/today?timezone=Africa%2FNairobi", token: $admin)['totals']['sale_count']);
        $topProduct = $this->api(200, 'GET', 'reports/products/top', token: $admin)['products'][0]['product_id'];
        $this->assertSame($product, (int) $topProduct);

        $customer = $this->api(201, 'POST', 'customers', [
            'name' => 'Credit customer', 'credit_limit_minor' => 5000,
        ], $admin)['id'];
        $creditSale = $this->api(201, 'POST', 'sales/checkout', [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'shift_id' => $shift,
            'customer_id' => $customer,
            'items' => [['product_id' => $product, 'quantity' => 1]],
            'method' => 'credit',
        ], $cashier);
        $paymentRequest = [
            'idempotency_key' => $this->key(),
            'method' => 'cash',
            'amount_minor' => 400,
            'amount_tendered_minor' => 500,
            'shift_id' => $shift,
        ];
        $payment = $this->api(201, 'POST', "sales/{$creditSale['id']}/payments", $paymentRequest, $cashier);
        $this->assertSame('pending', $payment['status']);
        $this->assertSame(100, $payment['change_minor']);
        $this->assertSame($payment['id'], $this->api(200, 'POST', "sales/{$creditSale['id']}/payments", $paymentRequest, $cashier)['id']);
        $confirmation = ['idempotency_key' => $this->key()];
        $confirmed = $this->api(200, 'POST', "sales/{$creditSale['id']}/payments/{$payment['id']}/confirm", $confirmation, $cashier);
        $this->assertSame('confirmed', $confirmed['status']);
        $this->assertSame('confirmed', $this->api(200, 'POST', "sales/{$creditSale['id']}/payments/{$payment['id']}/confirm", $confirmation, $cashier)['status']);
        $this->assertSame(600, (int) DB::table('customers')->where('id', $customer)->value('balance_minor'));
        $report = $this->api(200, 'GET', "reports/shifts/$shift", token: $admin);
        $this->assertSame(3400, $report['expected_cash_minor']);
        $this->api(409, 'POST', "registers/".(
            $this->api(201, 'POST', 'registers', [
                'branch_id' => $branch, 'assigned_user_id' => $cashierId, 'name' => 'Second cashier till',
            ], $admin)['id']
        ).'/shifts', [
            'idempotency_key' => $this->key(), 'opening_cash_minor' => 0,
        ], $cashier);
    }

    public function testFullRefundRestocksAndReversesPaymentExactlyOnce(): void
    {
        [$admin] = $this->shop($this->platform(), 'refund-flow');
        $branch = $this->branch($admin);
        $managerUser = $this->api(201, 'POST', 'users', [
            'name' => 'Branch manager',
            'email' => 'branch-manager@example.test',
            'password' => self::PASSWORD,
            'role' => 'branch_manager',
            'branch_id' => $branch,
        ], $admin);
        $manager = $this->api(200, 'POST', 'auth/login', [
            'email' => 'branch-manager@example.test',
            'password' => self::PASSWORD,
        ])['token'];
        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Refund item', 'sku' => 'REFUND-ITEM', 'price_minor' => 1000, 'cost_minor' => 400,
        ], $admin)['id'];
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => 2, 'note' => 'Opening stock',
        ], $admin);
        $register = $this->api(201, 'POST', 'registers', [
            'branch_id' => $branch, 'assigned_user_id' => $managerUser['id'], 'name' => 'Manager till',
        ], $admin)['id'];
        $shift = $this->api(201, 'POST', "registers/$register/shifts", [
            'idempotency_key' => $this->key(), 'opening_cash_minor' => 5000,
        ], $manager)['id'];
        $sale = $this->api(201, 'POST', 'sales/checkout', [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'shift_id' => $shift,
            'items' => [['product_id' => $product, 'quantity' => 1]],
            'method' => 'cash',
        ], $manager);
        $refundRequest = [
            'idempotency_key' => $this->key(),
            'shift_id' => $shift,
            'refund_method' => 'cash',
        ];
        $refund = $this->api(201, 'POST', "sales/{$sale['id']}/refund", $refundRequest, $manager);
        $this->assertSame(1000, $refund['total_minor']);
        $this->assertSame(2, $this->api(200, 'GET', "inventory/$branch/$product", token: $admin)['quantity']);
        $payment = DB::table('payments')->where('sale_id', $sale['id'])->first();
        $this->assertSame('refunded', $payment->status);
        $this->assertSame(1000, (int) $payment->refunded_minor);

        $retry = $this->api(200, 'POST', "sales/{$sale['id']}/refund", $refundRequest, $manager);
        $this->assertSame($refund['id'], $retry['id']);
        $this->assertSame(2, $this->api(200, 'GET', "inventory/$branch/$product", token: $admin)['quantity']);
    }

    public function testShopCapabilitiesTaxCategoriesAndWeighedCheckout(): void
    {
        [$admin] = $this->shop($this->platform(), 'shop-capabilities');
        $branch = $this->branch($admin);

        $disabledProduct = $this->api(422, 'POST', 'products', [
            'name' => 'Weighted product', 'sku' => 'WEIGHTED-OFF', 'unit' => 'kg',
            'is_weighed' => true, 'price_minor' => 1000, 'cost_minor' => 400,
        ], $admin);
        $this->assertArrayHasKey('is_weighed', $disabledProduct['errors']);

        $settings = $this->api(200, 'PUT', 'settings', [
            'supports_weighed_items' => true,
        ], $admin);
        $this->assertTrue($settings['capabilities']['supports_weighed_items']);

        $category = $this->api(201, 'POST', 'tax-categories', [
            'name' => 'Standard rate',
            'rate_bps' => 1600,
            'pricing_mode' => 'exclusive',
        ], $admin);
        $this->assertSame($category['id'], $this->api(200, 'GET', 'tax-categories', token: $admin)[0]['id']);

        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Weighted product',
            'sku' => 'WEIGHTED-ON',
            'unit' => 'kg',
            'is_weighed' => true,
            'tax_category_id' => $category['id'],
            'price_minor' => 1000,
            'cost_minor' => 400,
        ], $admin);
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch,
            'product_id' => $product['id'],
            'delta' => 10,
            'note' => 'Opening stock',
        ], $admin);

        $sale = $this->api(201, 'POST', 'sales/checkout', [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'items' => [['product_id' => $product['id'], 'weight' => 0.250]],
            'method' => 'cash',
        ], $admin);
        $this->assertSame(250, $sale['subtotal_minor']);
        $this->assertSame(40, $sale['tax_minor']);
        $this->assertSame(290, $sale['total_minor']);
        $this->assertSame('0.250', $sale['items'][0]['weight']);
        $this->assertSame(9.75, $this->api(200, 'GET', "inventory/$branch/{$product['id']}", token: $admin)['quantity']);

        $managerUser = $this->api(201, 'POST', 'users', [
            'name' => 'Weighted items manager',
            'email' => 'weighted-manager@example.test',
            'password' => self::PASSWORD,
            'role' => 'branch_manager',
            'branch_id' => $branch,
        ], $admin);
        $manager = $this->api(200, 'POST', 'auth/login', [
            'email' => 'weighted-manager@example.test',
            'password' => self::PASSWORD,
        ])['token'];
        $register = $this->api(201, 'POST', 'registers', [
            'branch_id' => $branch,
            'assigned_user_id' => $managerUser['id'],
            'name' => 'Weighted items register',
        ], $admin)['id'];
        $shift = $this->api(201, 'POST', "registers/$register/shifts", [
            'idempotency_key' => $this->key(),
            'opening_cash_minor' => 1000,
        ], $manager)['id'];
        $refund = $this->api(201, 'POST', "sales/{$sale['id']}/refund", [
            'idempotency_key' => $this->key(),
            'shift_id' => $shift,
            'refund_method' => 'cash',
        ], $manager);
        $this->assertSame(290, $refund['total_minor']);
        $this->assertSame(10, $this->api(200, 'GET', "inventory/$branch/{$product['id']}", token: $admin)['quantity']);

        $service = $this->api(201, 'POST', 'products', [
            'name' => 'Consultation',
            'sku' => 'CONSULT-001',
            'track_stock' => false,
            'price_minor' => 500,
            'cost_minor' => 0,
        ], $admin);
        $serviceSale = $this->api(201, 'POST', 'sales/checkout', [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'shift_id' => $shift,
            'items' => [['product_id' => $service['id'], 'quantity' => 1]],
            'method' => 'cash',
        ], $manager);
        $this->assertSame(500, $serviceSale['total_minor']);
        $this->assertSame(0, DB::table('inventory')->where('product_id', $service['id'])->count());
    }

    public function testShopScopedRolesAndPermissionBasedAuthorization(): void
    {
        $platform = $this->platform();
        [$admin, $shopId] = $this->shop($platform, 'custom-roles');
        $branch = $this->branch($admin);
        [, $otherShopId] = $this->shop($platform, 'other-role-shop');
        [$cashierToken] = $this->cashier($admin, $branch);
        foreach (RoleCatalog::systemRoles() as $roleKey => $definition) {
            $storedPermissions = json_decode(
                DB::table('roles')->where('shop_id', $shopId)->where('role_key', $roleKey)->value('permissions'),
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            $expectedPermissions = $definition['permissions'];
            sort($storedPermissions);
            sort($expectedPermissions);
            $this->assertSame($expectedPermissions, $storedPermissions, "Seeded permissions differ for {$roleKey}.");
        }

        $role = $this->api(201, 'POST', 'roles', [
            'name' => 'Sales associate',
            'scope' => 'branch',
            'permissions' => [
                'sales.read', 'sales.create', 'sales.cart.manage', 'sales.sync',
                'payments.process', 'refunds.request', 'receipts.read',
                'products.read', 'customers.read', 'shifts.read', 'shifts.manage',
                'cash_movements.manage', 'registers.read',
            ],
        ], $admin);
        $this->assertSame('custom_sales_associate', $role['role_key']);
        $this->assertSame($shopId, $role['shop_id']);

        $roleIndex = $this->api(200, 'GET', 'roles', token: $admin);
        $this->assertContains('sales.create', $roleIndex['permissions']);
        $this->assertSame($role['id'], collect($roleIndex['roles'])->firstWhere('id', $role['id'])['id']);
        $this->api(403, 'GET', 'roles', token: $cashierToken);
        $this->api(403, 'POST', 'roles', [
            'name' => 'Cashier role',
            'scope' => 'branch',
            'permissions' => ['sales.read'],
        ], $cashierToken);

        $reportRole = $this->api(201, 'POST', 'roles', [
            'name' => 'Report reader',
            'scope' => 'branch',
            'permissions' => ['reports.read'],
        ], $admin);
        $reportUser = $this->api(201, 'POST', 'users', [
            'name' => 'Report reader',
            'email' => 'report-reader@example.test',
            'password' => self::PASSWORD,
            'role' => $reportRole['role_key'],
            'branch_id' => $branch,
        ], $admin);
        $reportToken = $this->api(200, 'POST', 'auth/login', [
            'email' => $reportUser['email'],
            'password' => self::PASSWORD,
        ])['token'];
        $this->api(200, 'GET', 'reports/sales/today', token: $reportToken);
        $this->api(403, 'GET', 'payments', token: $reportToken);
        $this->api(403, 'GET', 'sales', token: $reportToken);

        $platformRole = $this->api(201, 'POST', 'roles', [
            'shop_id' => $otherShopId,
            'name' => 'Platform-created cashier',
            'scope' => 'branch',
            'permissions' => ['sales.read', 'sales.create', 'products.read'],
        ], $platform);
        $this->assertSame($otherShopId, $platformRole['shop_id']);
        $this->api(404, 'GET', "roles/{$platformRole['id']}", token: $admin);

        $user = $this->api(201, 'POST', 'users', [
            'name' => 'Custom cashier',
            'email' => 'custom-cashier@example.test',
            'password' => self::PASSWORD,
            'role' => $role['role_key'],
            'branch_id' => $branch,
        ], $admin);
        $cashier = $this->api(200, 'POST', 'auth/login', [
            'email' => 'custom-cashier@example.test',
            'password' => self::PASSWORD,
        ])['token'];
        $this->api(403, 'POST', 'products', [
            'name' => 'Not allowed', 'sku' => 'CUSTOM-NO-PRODUCTS',
            'price_minor' => 100, 'cost_minor' => 50,
        ], $cashier);

        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Permitted product', 'sku' => 'CUSTOM-POS-ITEM',
            'price_minor' => 1000, 'cost_minor' => 500,
        ], $admin);
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product['id'], 'delta' => 2, 'note' => 'Opening stock',
        ], $admin);
        $sale = $this->api(201, 'POST', 'sales/checkout', [
            'idempotency_key' => $this->key(),
            'branch_id' => $branch,
            'items' => [['product_id' => $product['id'], 'quantity' => 1]],
            'method' => 'cash',
        ], $cashier);
        $this->assertSame($user['id'], $sale['user_id']);
        $this->api(403, 'GET', 'settings', token: $cashier);

        $this->api(409, 'DELETE', "roles/{$role['id']}", [], $admin);
        $this->assertSame($otherShopId, $this->api(200, 'GET', 'roles', ['shop_id' => $otherShopId], $platform)['shop_id']);
    }
}
