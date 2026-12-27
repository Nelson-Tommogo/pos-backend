<?php

namespace Database\Seeders;

use App\Models\User;
use App\Http\RoleCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class NTGlobalTechnologiesDemoSeeder extends Seeder
{
    private const SHOP_NAME = 'NTGlobalTechnologies Demo Shop';
    private const ADMIN_EMAIL = 'admin@ntglobaltechnologies.test';
    private const SHOP_ADMIN_EMAIL = 'shopadmin@ntglobaltechnologies.test';
    private const CASHIER_EMAIL = 'cashier@ntglobaltechnologies.test';
    private const DEMO_PASSWORD = 'NTGlobalTechnologies-Demo-123!';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('The demo seeder can only run in local or testing environments.');
        }

        DB::transaction(function (): void {
            $platformAdmin = User::where('email', self::ADMIN_EMAIL)->first();
            $legacyAdmin = null;
            $shopId = DB::table('shops')->where('name', self::SHOP_NAME)->value('id');

            if ($platformAdmin?->role === 'administrator'
                && $platformAdmin->shop_id !== null
                && $platformAdmin->branch_id === null
                && (int) $platformAdmin->shop_id === (int) $shopId) {
                $legacyAdmin = $platformAdmin;
            } elseif ($platformAdmin !== null
                && ($platformAdmin->role !== 'platform_admin' || $platformAdmin->shop_id !== null || $platformAdmin->branch_id !== null)) {
                throw new RuntimeException('The demo platform administrator email is already used by a different account.');
            }

            if ($shopId === null) {
                $shopId = DB::table('shops')->insertGetId(['name' => self::SHOP_NAME]);
            }
            $shopId = (int) $shopId;
            RoleCatalog::ensureSystemRoles($shopId);

            if ($platformAdmin === null) {
                $platformAdmin = User::create([
                    'name' => 'NTGlobalTechnologies Platform Administrator',
                    'email' => self::ADMIN_EMAIL,
                    'password' => self::DEMO_PASSWORD,
                    'role' => 'platform_admin',
                ]);
            }

            $branchName = 'Main Branch';
            DB::table('branches')->insertOrIgnore([
                'shop_id' => $shopId,
                'name' => $branchName,
                'address' => 'Nairobi, Kenya',
            ]);
            $branchId = (int) DB::table('branches')
                ->where('shop_id', $shopId)
                ->where('name', $branchName)
                ->value('id');

            $businessAdmin = User::where('email', self::SHOP_ADMIN_EMAIL)->first();
            if ($businessAdmin === null) {
                $businessAdmin = User::create([
                    'shop_id' => $shopId,
                    'name' => 'Demo Business Administrator',
                    'email' => self::SHOP_ADMIN_EMAIL,
                    'password' => self::DEMO_PASSWORD,
                    'role' => 'administrator',
                ]);
            } elseif (
                $businessAdmin->role !== 'administrator'
                || (int) $businessAdmin->shop_id !== $shopId
                || $businessAdmin->branch_id !== null
            ) {
                throw new RuntimeException('The demo business administrator email is already used by a different account.');
            }

            if ($legacyAdmin !== null) {
                foreach (['sales', 'payments', 'register_shifts', 'shift_cash_movements', 'sale_returns'] as $table) {
                    if (DB::table($table)->where('shop_id', $shopId)->where('user_id', $legacyAdmin->id)->exists()) {
                        throw new RuntimeException("Cannot promote the legacy demo administrator while {$table} records reference the account.");
                    }
                }
                DB::table('stock_movements')
                    ->where('shop_id', $shopId)
                    ->where('user_id', $legacyAdmin->id)
                    ->update(['user_id' => $businessAdmin->id]);
                $legacyAdmin->forceFill([
                    'shop_id' => null,
                    'branch_id' => null,
                    'role' => 'platform_admin',
                ])->save();
            }

            $cashier = User::where('email', self::CASHIER_EMAIL)->first();
            if ($cashier === null) {
                $cashier = User::create([
                    'shop_id' => $shopId,
                    'branch_id' => $branchId,
                    'name' => 'Demo Cashier',
                    'email' => self::CASHIER_EMAIL,
                    'password' => self::DEMO_PASSWORD,
                    'role' => 'cashier',
                ]);
            } elseif (
                $cashier->role !== 'cashier'
                || (int) $cashier->shop_id !== $shopId
                || (int) $cashier->branch_id !== $branchId
            ) {
                throw new RuntimeException('The demo cashier email is already used by a different account.');
            }

            DB::table('registers')->insertOrIgnore([
                'shop_id' => $shopId,
                'branch_id' => $branchId,
                'assigned_user_id' => $cashier->id,
                'name' => 'Main Register',
                'active' => true,
            ]);

            DB::table('suppliers')->updateOrInsert(
                ['shop_id' => $shopId, 'name' => 'NTGlobalTechnologies Supplies'],
                [
                    'email' => 'supplies@ntglobaltechnologies.test',
                    'phone' => '+254700000101',
                    'address' => 'Nairobi, Kenya',
                ],
            );

            foreach ([
                [
                    'name' => 'Grace Wanjiku',
                    'email' => 'grace@example.test',
                    'phone' => '+254700000201',
                    'address' => 'Nairobi, Kenya',
                    'credit_limit_minor' => 1000000,
                    'balance_minor' => 0,
                ],
                [
                    'name' => 'Peter Otieno',
                    'email' => 'peter@example.test',
                    'phone' => '+254700000202',
                    'address' => 'Nairobi, Kenya',
                    'credit_limit_minor' => 0,
                    'balance_minor' => 0,
                ],
            ] as $customer) {
                $exists = DB::table('customers')
                    ->where('shop_id', $shopId)
                    ->where('email', $customer['email'])
                    ->exists();
                if (! $exists) {
                    DB::table('customers')->insert(['shop_id' => $shopId] + $customer);
                }
            }

            foreach ([
                ['name' => 'Maize Flour 2kg', 'sku' => 'DEMO-FLOUR-2KG', 'barcode' => '6164000000011', 'category' => 'Groceries', 'variant' => '2kg', 'price_minor' => 18000, 'cost_minor' => 14500, 'quantity' => 40, 'reorder_level' => 10],
                ['name' => 'Cooking Oil 1L', 'sku' => 'DEMO-OIL-1L', 'barcode' => '6164000000028', 'category' => 'Groceries', 'variant' => '1L', 'price_minor' => 32000, 'cost_minor' => 27500, 'quantity' => 25, 'reorder_level' => 8],
                ['name' => 'Tea Leaves 500g', 'sku' => 'DEMO-TEA-500G', 'barcode' => '6164000000035', 'category' => 'Groceries', 'variant' => '500g', 'price_minor' => 25000, 'cost_minor' => 21000, 'quantity' => 4, 'reorder_level' => 6],
                ['name' => 'Laundry Soap Bar', 'sku' => 'DEMO-SOAP-BAR', 'barcode' => '6164000000042', 'category' => 'Household', 'variant' => null, 'price_minor' => 6000, 'cost_minor' => 4500, 'quantity' => 60, 'reorder_level' => 15],
            ] as $product) {
                $quantity = $product['quantity'];
                $reorderLevel = $product['reorder_level'];
                unset($product['quantity'], $product['reorder_level']);

                DB::table('products')->updateOrInsert(
                    ['shop_id' => $shopId, 'sku' => $product['sku']],
                    $product,
                );
                $productId = (int) DB::table('products')
                    ->where('shop_id', $shopId)
                    ->where('sku', $product['sku'])
                    ->value('id');
                $productIds[$product['sku']] = $productId;
                $inventoryKey = [
                    'shop_id' => $shopId,
                    'branch_id' => $branchId,
                    'product_id' => $productId,
                ];
                $inserted = DB::table('inventory')->insertOrIgnore($inventoryKey + [
                    'quantity' => $quantity,
                    'reorder_level' => $reorderLevel,
                ]);

                if ($inserted === 1 && $quantity > 0) {
                    DB::table('stock_movements')->insert($inventoryKey + [
                        'user_id' => $businessAdmin->id,
                        'delta' => $quantity,
                        'reason' => 'adjustment',
                        'note' => 'Opening stock from demo seed',
                    ]);
                }
            }

            $supplierId = (int) DB::table('suppliers')
                ->where('shop_id', $shopId)
                ->where('name', 'NTGlobalTechnologies Supplies')
                ->value('id');
            $customerIds = DB::table('customers')
                ->where('shop_id', $shopId)
                ->whereIn('email', ['grace@example.test', 'peter@example.test'])
                ->pluck('id', 'email');
            $this->seedPurchases($shopId, $branchId, $businessAdmin->id, $supplierId, $productIds);
            $this->seedExpenses($shopId, $branchId);
            $this->seedSales($shopId, $branchId, $cashier->id, $customerIds, $productIds);
        });
    }

    private function seedPurchases(int $shopId, int $branchId, int $userId, int $supplierId, array $productIds): void
    {
        $orders = [
            [
                'items' => [
                    ['product_id' => $productIds['DEMO-FLOUR-2KG'], 'quantity' => 10, 'cost_minor' => 14000],
                    ['product_id' => $productIds['DEMO-OIL-1L'], 'quantity' => 8, 'cost_minor' => 27000],
                ],
                'received' => true,
            ],
            [
                'items' => [
                    ['product_id' => $productIds['DEMO-TEA-500G'], 'quantity' => 12, 'cost_minor' => 20500],
                    ['product_id' => $productIds['DEMO-SOAP-BAR'], 'quantity' => 20, 'cost_minor' => 4400],
                ],
                'received' => false,
            ],
        ];

        foreach ($orders as $order) {
            $items = json_encode($order['items'], JSON_THROW_ON_ERROR);
            $query = DB::table('purchases')
                ->where('shop_id', $shopId)
                ->where('branch_id', $branchId)
                ->where('supplier_id', $supplierId);
            $purchase = (clone $query)
                ->when($order['received'], fn ($query) => $query->whereNotNull('received_at'), fn ($query) => $query->whereNull('received_at'))
                ->get()
                ->first(fn ($candidate) => $this->purchaseItemsMatch($candidate->items, $order['items']));

            if ($purchase === null) {
                $purchaseId = DB::table('purchases')->insertGetId([
                    'shop_id' => $shopId,
                    'branch_id' => $branchId,
                    'supplier_id' => $supplierId,
                    'items' => $items,
                    'received_at' => $order['received'] ? now()->subDays(2) : null,
                    'created_at' => now()->subDays($order['received'] ? 3 : 1),
                ]);
                $purchase = DB::table('purchases')->where('id', $purchaseId)->first();
            }

            if (! $order['received']) {
                continue;
            }

            foreach ($order['items'] as $item) {
                $movement = DB::table('stock_movements')
                    ->where('shop_id', $shopId)
                    ->where('branch_id', $branchId)
                    ->where('product_id', $item['product_id'])
                    ->where('reason', 'purchase')
                    ->where('reference_id', $purchase->id)
                    ->first();

                if ($movement !== null) {
                    continue;
                }

                DB::table('inventory')
                    ->where('shop_id', $shopId)
                    ->where('branch_id', $branchId)
                    ->where('product_id', $item['product_id'])
                    ->increment('quantity', $item['quantity']);
                DB::table('stock_movements')->insert([
                    'shop_id' => $shopId,
                    'branch_id' => $branchId,
                    'product_id' => $item['product_id'],
                    'user_id' => $userId,
                    'delta' => $item['quantity'],
                    'reason' => 'purchase',
                    'reference_id' => $purchase->id,
                    'note' => 'Received demo purchase order',
                    'created_at' => $purchase->received_at,
                ]);
            }
        }
    }

    private function purchaseItemsMatch(string $storedItems, array $expectedItems): bool
    {
        $normalize = static function (array $items): array {
            $normalized = array_map(fn (array $item) => [
                'product_id' => (int) $item['product_id'],
                'quantity' => (int) $item['quantity'],
                'cost_minor' => (int) $item['cost_minor'],
            ], $items);
            usort($normalized, fn (array $left, array $right) => $left['product_id'] <=> $right['product_id']);

            return $normalized;
        };

        return $normalize(json_decode($storedItems, true, flags: JSON_THROW_ON_ERROR)) === $normalize($expectedItems);
    }

    private function seedExpenses(int $shopId, int $branchId): void
    {
        foreach ([
            ['description' => 'Shop rent', 'amount_minor' => 2500000, 'days_ago' => 4],
            ['description' => 'Transport and delivery', 'amount_minor' => 185000, 'days_ago' => 2],
            ['description' => 'Internet and utilities', 'amount_minor' => 95000, 'days_ago' => 1],
        ] as $expense) {
            DB::table('expenses')->updateOrInsert(
                [
                    'shop_id' => $shopId,
                    'branch_id' => $branchId,
                    'description' => $expense['description'],
                ],
                [
                    'amount_minor' => $expense['amount_minor'],
                    'incurred_on' => CarbonImmutable::today()->subDays($expense['days_ago'])->toDateString(),
                ],
            );
        }
    }

    private function seedSales(int $shopId, int $branchId, int $userId, $customerIds, array $productIds): void
    {
        $shop = DB::table('shops')->where('id', $shopId)->first();
        $sales = [
            [
                'key' => '90000000-0000-4000-8000-000000000001',
                'days_ago' => 3,
                'customer' => 'peter@example.test',
                'method' => 'cash',
                'items' => [['sku' => 'DEMO-FLOUR-2KG', 'quantity' => 2], ['sku' => 'DEMO-OIL-1L', 'quantity' => 1]],
            ],
            [
                'key' => '90000000-0000-4000-8000-000000000002',
                'days_ago' => 2,
                'customer' => 'peter@example.test',
                'method' => 'mpesa',
                'items' => [['sku' => 'DEMO-SOAP-BAR', 'quantity' => 3]],
            ],
            [
                'key' => '90000000-0000-4000-8000-000000000003',
                'days_ago' => 1,
                'customer' => 'peter@example.test',
                'method' => 'card',
                'items' => [['sku' => 'DEMO-TEA-500G', 'quantity' => 1]],
            ],
            [
                'key' => '90000000-0000-4000-8000-000000000004',
                'days_ago' => 0,
                'customer' => 'grace@example.test',
                'method' => 'credit',
                'items' => [['sku' => 'DEMO-FLOUR-2KG', 'quantity' => 1]],
            ],
        ];

        foreach ($sales as $saleData) {
            if (DB::table('sales')->where('shop_id', $shopId)->where('idempotency_key', $saleData['key'])->exists()) {
                continue;
            }

            $items = [];
            $subtotal = 0;
            foreach ($saleData['items'] as $line) {
                $product = DB::table('products')->where('shop_id', $shopId)->where('id', $productIds[$line['sku']])->first();
                $lineTotal = (int) $product->price_minor * $line['quantity'];
                $subtotal += $lineTotal;
                $items[] = [
                    'product_id' => (int) $product->id,
                    'quantity' => $line['quantity'],
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'category' => $product->category,
                    'price_minor' => (int) $product->price_minor,
                    'cost_minor' => (int) $product->cost_minor,
                    'total_minor' => $lineTotal,
                    'discounted_total_minor' => $lineTotal,
                    'tax_bps' => $product->tax_bps === null ? (int) $shop->tax_bps : (int) $product->tax_bps,
                    'tax_inclusive' => (bool) $product->tax_inclusive,
                    'tax_minor' => 0,
                ];
            }
            $tax = intdiv($subtotal, 10000) * $shop->tax_bps
                + intdiv(($subtotal % 10000) * $shop->tax_bps + 5000, 10000);
            $total = $subtotal + $tax;
            $customerId = (int) $customerIds[$saleData['customer']];
            $customer = DB::table('customers')->where('id', $customerId)->first();
            $createdAt = now()->subDays($saleData['days_ago']);
            $receiptDate = CarbonImmutable::instance($createdAt)->setTimezone($shop->timezone)->toDateString();
            $receiptKey = ['shop_id' => $shopId, 'branch_id' => $branchId, 'receipt_date' => $receiptDate];
            DB::table('receipt_counters')->insertOrIgnore($receiptKey + ['next_number' => 1]);
            $receiptCounter = DB::table('receipt_counters')->where($receiptKey)->lockForUpdate()->firstOrFail();
            DB::table('receipt_counters')->where($receiptKey)->update(['next_number' => $receiptCounter->next_number + 1]);
            $receiptNumber = CarbonImmutable::parse($receiptDate)->format('Ymd').'-'
                .str_pad((string) $receiptCounter->next_number, 6, '0', STR_PAD_LEFT);
            $saleId = DB::table('sales')->insertGetId([
                'shop_id' => $shopId,
                'branch_id' => $branchId,
                'receipt_number' => $receiptNumber,
                'user_id' => $userId,
                'customer_id' => $customerId,
                'customer' => json_encode([
                    'name' => $customer->name,
                    'phone' => $customer->phone,
                    'email' => $customer->email,
                ], JSON_THROW_ON_ERROR),
                'idempotency_key' => $saleData['key'],
                'request_hash' => hash('sha256', $saleData['key']),
                'currency' => $shop->currency,
                'tax_bps' => $shop->tax_bps,
                'branding' => json_encode((array) json_decode($shop->receipt) + ['name' => $shop->name], JSON_THROW_ON_ERROR),
                'subtotal_minor' => $subtotal,
                'tax_minor' => $tax,
                'total_minor' => $total,
                'items' => json_encode($items, JSON_THROW_ON_ERROR),
                'created_at' => $createdAt,
                'finalized_at' => $createdAt,
            ]);

            foreach ($items as $item) {
                $updated = DB::table('inventory')
                    ->where('shop_id', $shopId)
                    ->where('branch_id', $branchId)
                    ->where('product_id', $item['product_id'])
                    ->where('quantity', '>=', $item['quantity'])
                    ->decrement('quantity', $item['quantity']);
                if ($updated !== 1) {
                    throw new RuntimeException("Insufficient demo inventory for product {$item['product_id']}.");
                }
                DB::table('stock_movements')->insert([
                    'shop_id' => $shopId,
                    'branch_id' => $branchId,
                    'product_id' => $item['product_id'],
                    'user_id' => $userId,
                    'delta' => -$item['quantity'],
                    'reason' => 'sale',
                    'reference_id' => $saleId,
                    'note' => 'Demo sale',
                    'created_at' => $createdAt,
                ]);
            }

            DB::table('payments')->insert([
                'shop_id' => $shopId,
                'branch_id' => $branchId,
                'user_id' => $userId,
                'sale_id' => $saleId,
                'customer_id' => $customerId,
                'method' => $saleData['method'],
                'kind' => 'sale',
                'amount_minor' => $total,
                'status' => 'confirmed',
                'confirmed_at' => $createdAt,
                'created_at' => $createdAt,
            ]);

            if ($saleData['method'] === 'credit') {
                DB::table('customers')->where('shop_id', $shopId)->where('id', $customerId)->increment('balance_minor', $total);
            }
        }
    }
}
