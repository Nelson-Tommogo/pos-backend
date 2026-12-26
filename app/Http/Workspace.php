<?php

namespace App\Http;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class Workspace
{
    private const PERMISSION_IMPLICATIONS = [
        'products.manage' => ['products.read'],
        'inventory.manage' => ['inventory.read'],
        'purchases.manage' => ['purchases.read'],
        'suppliers.manage' => ['suppliers.read'],
        'customers.manage' => ['customers.read'],
        'expenses.manage' => ['expenses.read'],
        'registers.manage' => ['registers.read'],
        'users.manage' => ['users.read'],
        'settings.manage' => ['settings.read'],
    ];

    public const ROLES = ['administrator', 'branch_manager', 'store_manager', 'cashier', 'teller', 'accountant', 'stock_clerk'];
    public const SALES = ['administrator', 'branch_manager', 'store_manager', 'cashier', 'teller'];
    public const STOCK = ['administrator', 'branch_manager', 'store_manager', 'stock_clerk'];
    public const FINANCE = ['administrator', 'branch_manager', 'store_manager', 'accountant'];
    public const MANAGERS = ['administrator', 'branch_manager', 'store_manager'];
    public const METHODS = ['cash', 'mpesa', 'card', 'bank_transfer'];

    public User $user;
    public int $shop;

    public function __construct(Request $request, ?int $shopId = null)
    {
        $this->user = $request->user();
        if ($this->user->role === 'platform_admin') {
            if ($shopId !== null) {
                $this->shop = $shopId;

                return;
            }

            $data = $request->validate([
                'shop_id' => 'required|integer|min:1|exists:shops,id',
            ]);
            $this->shop = (int) $data['shop_id'];

            return;
        }

        abort_if($shopId !== null, 403);
        abort_unless($this->user->shop_id, 403);
        $this->shop = $this->user->shop_id;
    }

    public function authorizeRead(array $roles): void
    {
        $this->authorize($roles);
    }

    public function authorizeDirectoryRead(string $resource): void
    {
        $permissions = match ($resource) {
            'branches' => ['registers.read'],
            'products' => ['products.read'],
            'customers' => ['customers.read'],
            'suppliers' => ['suppliers.read'],
            'expenses' => ['expenses.read'],
            default => [],
        };
        $this->authorizeAnyPermission($permissions);
    }

    public function authorize(array $roles): void
    {
        abort_unless(
            $this->user->role === 'platform_admin'
                || in_array('shop.admin', RoleCatalog::forUser($this->user), true)
                || RoleCatalog::hasAnyRole($this->user, $roles),
            403,
        );
    }

    public function authorizePermission(string $permission): void
    {
        abort_unless($this->hasPermission($permission), 403);
    }

    public function authorizeAnyPermission(array $permissions): void
    {
        abort_unless($this->hasAnyPermission($permissions), 403);
    }

    public function hasPermission(string $permission): bool
    {
        return $this->hasAnyPermission([$permission]);
    }

    public function hasAnyPermission(array $permissions): bool
    {
        $userPermissions = RoleCatalog::forUser($this->user);
        foreach (self::PERMISSION_IMPLICATIONS as $grant => $implied) {
            if (in_array($grant, $userPermissions, true)) {
                $userPermissions = [...$userPermissions, ...$implied];
            }
        }

        return $this->user->role === 'platform_admin'
            || in_array('shop.admin', $userPermissions, true)
            || array_intersect($permissions, $userPermissions) !== [];
    }

    public function hasAnyRole(array $roles): bool
    {
        return RoleCatalog::hasAnyRole($this->user, $roles);
    }

    public function userHasAnyRole(User $user, array $roles): bool
    {
        return RoleCatalog::hasAnyRole($user, $roles);
    }

    public function isPlatformAdmin(): bool
    {
        return $this->user->role === 'platform_admin';
    }

    public function records(string $table): Builder
    {
        return DB::table($table)->where($table.'.shop_id', $this->shop);
    }

    public function operations(string $table): Builder
    {
        $query = $this->records($table);
        if ($this->user->branch_id !== null) {
            $query->where('branch_id', $this->user->branch_id);
        }

        return $query;
    }

    public function branch(int $branch): int
    {
        abort_if($this->user->branch_id !== null && $this->user->branch_id !== $branch, 403);
        abort_unless($this->records('branches')->where('id', $branch)->exists(), 404);

        return $branch;
    }

    public function exists(string $table)
    {
        return Rule::exists($table, 'id')->where('shop_id', $this->shop);
    }

    public function settings(): object
    {
        return DB::table('shops')->where('id', $this->shop)->first();
    }

    public function capabilities(): object
    {
        DB::table('shop_settings')->insertOrIgnore(['shop_id' => $this->shop]);

        return DB::table('shop_settings')->where('shop_id', $this->shop)->firstOrFail();
    }
}
