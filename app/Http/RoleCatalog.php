<?php

namespace App\Http;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class RoleCatalog
{
    public const PERMISSIONS = [
        'sales.read',
        'sales.read.all',
        'sales.sync',
        'sales.create',
        'sales.cart.manage',
        'sales.discount.approve',
        'sales.price_override.approve',
        'payments.process',
        'payments.read',
        'refunds.request',
        'refunds.approve',
        'receipts.read',
        'products.read',
        'products.cost.read',
        'products.manage',
        'tax_categories.manage',
        'inventory.read',
        'inventory.manage',
        'purchases.manage',
        'suppliers.read',
        'customers.read',
        'customers.manage',
        'expenses.read',
        'expenses.manage',
        'reports.read',
        'shifts.read',
        'shifts.manage',
        'cash_movements.manage',
        'registers.read',
        'registers.manage',
        'users.read',
        'users.manage',
        'roles.manage',
        'settings.read',
        'settings.manage',
        'audit.read',
        'shop.admin',
    ];

    private const CASHIER = [
        'sales.read', 'sales.create', 'sales.cart.manage', 'sales.sync', 'payments.process',
        'refunds.request', 'receipts.read', 'products.read', 'customers.read',
        'shifts.read', 'shifts.manage', 'cash_movements.manage', 'registers.read',
    ];

    private const MANAGER = [
        ...self::CASHIER,
        'sales.read.all',
        'sales.discount.approve', 'sales.price_override.approve', 'refunds.approve',
        'payments.read', 'products.cost.read', 'inventory.read', 'inventory.manage',
        'purchases.manage', 'suppliers.read', 'expenses.read', 'expenses.manage',
        'reports.read', 'registers.manage',
        'users.read', 'settings.read',
    ];

    public static function systemRoles(): array
    {
        return [
            'administrator' => [
                'name' => 'Shop administrator',
                'scope' => 'business',
                'permissions' => [...self::PERMISSIONS],
            ],
            'branch_manager' => [
                'name' => 'Branch manager',
                'scope' => 'branch',
                'permissions' => self::MANAGER,
            ],
            'store_manager' => [
                'name' => 'Store manager',
                'scope' => 'branch',
                'permissions' => self::MANAGER,
            ],
            'cashier' => [
                'name' => 'Cashier',
                'scope' => 'branch',
                'permissions' => self::CASHIER,
            ],
            'teller' => [
                'name' => 'Teller',
                'scope' => 'branch',
                'permissions' => self::CASHIER,
            ],
            'accountant' => [
                'name' => 'Accountant',
                'scope' => 'branch',
                'permissions' => [
                    'sales.read', 'sales.read.all', 'payments.read', 'products.read', 'products.cost.read',
                    'customers.read', 'expenses.read', 'reports.read', 'shifts.read',
                    'suppliers.read',
                ],
            ],
            'stock_clerk' => [
                'name' => 'Stock clerk',
                'scope' => 'branch',
                'permissions' => [
                    'products.read', 'products.cost.read', 'inventory.read',
                    'inventory.manage', 'purchases.manage', 'suppliers.read',
                ],
            ],
        ];
    }

    public static function ensureSystemRoles(int $shopId): void
    {
        foreach (self::systemRoles() as $key => $role) {
            DB::table('roles')->insertOrIgnore([
                'shop_id' => $shopId,
                'role_key' => $key,
                'name' => $role['name'],
                'scope' => $role['scope'],
                'permissions' => json_encode($role['permissions'], JSON_THROW_ON_ERROR),
                'is_system' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public static function forUser(User $user): array
    {
        if ($user->role === 'platform_admin' || $user->shop_id === null) {
            return [];
        }

        $role = DB::table('roles')
            ->where('shop_id', $user->shop_id)
            ->where('role_key', $user->role)
            ->first(['permissions']);

        return $role === null ? [] : json_decode($role->permissions, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function hasAnyRole(User $user, array $roles): bool
    {
        if ($user->role === 'platform_admin') {
            return in_array('platform_admin', $roles, true);
        }
        if (in_array($user->role, $roles, true)) {
            return true;
        }

        $permissions = self::forUser($user);
        if (in_array('shop.admin', $permissions, true)) {
            return in_array('administrator', $roles, true)
                || count(array_diff($roles, ['administrator'])) > 0;
        }
        $required = [];
        foreach ($roles as $role) {
            if ($role === 'administrator') {
                if (count($roles) === 1) {
                    $required[] = 'shop.admin';
                }

                continue;
            }
            $required = [...$required, ...(self::systemRoles()[$role]['permissions'] ?? [])];
        }

        return array_intersect($permissions, array_unique($required)) !== [];
    }

    public static function isBusinessWide(int $shopId, string $roleKey): bool
    {
        return DB::table('roles')
            ->where('shop_id', $shopId)
            ->where('role_key', $roleKey)
            ->where('scope', 'business')
            ->exists();
    }
}
