<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class OmnipowerDemoSeeder extends Seeder
{
    private const SHOP_NAME = 'Omnipower Demo Shop';
    private const ADMIN_EMAIL = 'admin@omnipower.test';
    private const CASHIER_EMAIL = 'cashier@omnipower.test';
    private const DEMO_PASSWORD = 'Omnipower-Demo-123!';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('The demo seeder can only run in local or testing environments.');
        }

        DB::transaction(function (): void {
            $admin = User::where('email', self::ADMIN_EMAIL)->first();

            if ($admin === null) {
                $shopId = DB::table('shops')->insertGetId(['name' => self::SHOP_NAME]);
                $admin = User::create([
                    'shop_id' => $shopId,
                    'name' => 'Demo Administrator',
                    'email' => self::ADMIN_EMAIL,
                    'password' => self::DEMO_PASSWORD,
                    'role' => 'administrator',
                ]);
            } elseif (
                $admin->role !== 'administrator'
                || $admin->shop_id === null
                || $admin->branch_id !== null
                || DB::table('shops')->where('id', $admin->shop_id)->value('name') !== self::SHOP_NAME
            ) {
                throw new RuntimeException('The demo administrator email is already used by a different account.');
            }

            $shopId = (int) $admin->shop_id;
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
                ['shop_id' => $shopId, 'name' => 'Omnipower Supplies'],
                [
                    'email' => 'supplies@omnipower.test',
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
                DB::table('customers')->updateOrInsert(
                    ['shop_id' => $shopId, 'email' => $customer['email']],
                    $customer,
                );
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
                        'user_id' => $admin->id,
                        'delta' => $quantity,
                        'reason' => 'adjustment',
                        'note' => 'Opening stock from demo seed',
                    ]);
                }
            }
        });
    }
}
