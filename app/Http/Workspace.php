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
    public ?int $shop;

    public function __construct(Request $request, ?int $shopId = null)
    {
        $this->user = $request->user();
        if ($this->user->role === 'platform_admin') {
            $selectedShop = $shopId ?? $request->input('shop_id');
            if ($selectedShop !== null) {
                $data = validator(['shop_id' => $selectedShop], [
                    'shop_id' => 'required|integer|min:1|exists:shops,id',
                ])->validate();
                $this->shop = (int) $data['shop_id'];
                $request->attributes->set('active_shop_id', $this->shop);

                return;
            }

            $this->shop = $this->shopForMutation($request);
            if ($this->shop !== null) {
                $request->attributes->set('active_shop_id', $this->shop);
            }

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
        $query = DB::table($table);
        if ($this->shop !== null) {
            $query->where($table.'.shop_id', $this->shop);
        }

        return $query;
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
        $rule = Rule::exists($table, 'id');
        if ($this->shop !== null) {
            $rule->where('shop_id', $this->shop);
        }

        return $rule;
    }

    public function settings(): object
    {
        if ($this->shop === null) {
            abort(422, 'This operation requires an explicit shop context.');
        }

        return DB::table('shops')->where('id', $this->shop)->first();
    }

    public function capabilities(): object
    {
        if ($this->shop === null) {
            abort(422, 'Select a shop to read its capabilities.');
        }
        DB::table('shop_settings')->insertOrIgnore(['shop_id' => $this->shop]);

        return DB::table('shop_settings')->where('shop_id', $this->shop)->firstOrFail();
    }

    private function shopForMutation(Request $request): ?int
    {
        $route = $request->route();
        $entities = [
            'shop' => 'shops',
            'branch' => 'branches',
            'product' => 'products',
            'customer' => 'customers',
            'sale' => 'sales',
            'paymentId' => 'payments',
            'register' => 'registers',
            'shift' => 'register_shifts',
            'gift_card' => 'gift_cards',
            'role' => 'roles',
            'invoice' => 'subscription_invoices',
            'attempt' => str_contains($request->path(), '/sales/payment-intents/')
                ? 'payment_intents'
                : 'subscription_payment_attempts',
            'id' => $this->routeEntity($request),
        ];
        foreach ($route?->parameters() ?? [] as $name => $value) {
            $entity = $entities[$name] ?? null;
            if ($entity !== null && is_numeric($value)) {
                $shop = DB::table($entity)->where('id', $value)->value('shop_id');
                if ($shop !== null) {
                    return (int) $shop;
                }
            }
        }

        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }

        foreach ([
            'branch_id' => 'branches',
            'from_branch_id' => 'branches',
            'to_branch_id' => 'branches',
            'product_id' => 'products',
            'customer_id' => 'customers',
            'sale_id' => 'sales',
            'register_id' => 'registers',
            'shift_id' => 'register_shifts',
            'shop_id' => 'shops',
        ] as $field => $entity) {
            $id = $request->input($field);
            if (is_numeric($id)) {
                $shop = $entity === 'shops'
                    ? DB::table('shops')->where('id', $id)->value('id')
                    : DB::table($entity)->where('id', $id)->value('shop_id');
                if ($shop !== null) {
                    return (int) $shop;
                }
            }
        }

        if ($request->isMethod('POST') && $this->isShopOwnedCreate($request)) {
            validator([], [
                'shop_id' => 'required|integer|min:1|exists:shops,id',
            ])->validate();
        }

        return null;
    }

    private function routeEntity(Request $request): ?string
    {
        $path = trim($request->path(), '/');
        $parts = explode('/', $path);
        $resource = $parts[2] ?? null;
        if ($resource === 'billing') {
            return match ($parts[3] ?? null) {
                'plans' => 'subscription_plans',
                'invoices' => 'subscription_invoices',
                'payments' => 'subscription_payment_attempts',
                default => null,
            };
        }

        return match ($resource) {
            'team', 'users' => 'users',
            'sales', 'receipts' => 'sales',
            'credit-customers' => 'customers',
            default => $resource,
        };
    }

    private function isShopOwnedCreate(Request $request): bool
    {
        $path = trim($request->path(), '/');
        return preg_match(
            '#\Aapi/v1/(branches|customers|products|suppliers|expenses|users|users/invitations|roles|tax-categories|registers|purchases|gift-cards|sales|billing/invoices|inventory/(adjustments|transfers)|(products|customers|suppliers|users)/import)\z#',
            $path,
        ) === 1;
    }
}
