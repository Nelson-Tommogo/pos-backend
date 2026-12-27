<?php

namespace App\Http;

use App\Jobs\SendPosEmail;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AdministrationController
{
    public function shops(Request $request)
    {
        abort_unless($request->user()->role === 'platform_admin', 403);

        return DB::table('shops')->orderBy('id')->paginate(50);
    }

    public function onboard(Request $request)
    {
        abort_unless($request->user()->role === 'platform_admin', 403);
        $data = $this->administratorData($request, ['shop_name' => 'required|string|max:160']);

        return DB::transaction(function () use ($data) {
            $shop = DB::table('shops')->insertGetId(['name' => $data['shop_name']]);
            RoleCatalog::ensureSystemRoles((int) $shop);
            unset($data['shop_name']);
            $administrator = $this->createAdministrator($shop, $data);

            return response()->json(['shop_id' => $shop, 'administrator' => $administrator], 201);
        });
    }

    public function addAdministrator(Request $request, int $shop)
    {
        abort_unless($request->user()->role === 'platform_admin', 403);
        DB::table('shops')->where('id', $shop)->firstOrFail();
        $administrator = $this->createAdministrator($shop, $this->administratorData($request));

        return response()->json($administrator, 201);
    }

    private function administratorData(Request $request, array $extraRules = []): array
    {
        $input = $request->all();
        if (is_string($input['email'] ?? null)) {
            $input['email'] = strtolower($input['email']);
        }
        if (! isset($input['password']) || $input['password'] === '') {
            $input['password'] = Str::random(48);
        }

        return validator($input, [
            'name' => 'required|string|max:160',
            'email' => 'required|email|max:255|unique:users',
            'password' => ['sometimes', 'required', 'string', 'min:12', 'regex:/\\A[^\\x00]{1,72}\\z/'],
        ] + $extraRules)->validate();
    }

    private function createAdministrator(int $shop, array $data): User
    {
        $user = User::create($data + ['shop_id' => $shop, 'role' => 'administrator', 'branch_id' => null]);
        SendPosEmail::account($user);

        return $user;
    }

    public function team(Workspace $workspace, ?int $id = null)
    {
        $workspace->authorizePermission('users.read');
        $query = User::query();
        if ($workspace->shop !== null) {
            $query->where('shop_id', $workspace->shop);
        } elseif ($workspace->isPlatformAdmin()) {
            $query->whereNotNull('shop_id');
        }
        if ($workspace->user->branch_id !== null) {
            $query->where('branch_id', $workspace->user->branch_id);
        }

        return $id === null ? $query->orderBy('id')->paginate(50) : $query->findOrFail($id);
    }

    public function user(Request $request, Workspace $workspace, ?int $id = null)
    {
        $workspace->authorizePermission('users.manage');
        $data = $request->all();
        return DB::transaction(function () use ($workspace, $id, $data) {
            $user = $id === null ? null : User::where('shop_id', $workspace->shop)->lockForUpdate()->findOrFail($id);
            $saved = $this->saveUser($workspace, $data, $user);

            return response()->json($saved, $id === null ? 201 : 200);
        });
    }

    public function invite(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('users.manage');

        return DB::transaction(function () use ($request, $workspace) {
            $user = $this->saveUser($workspace, $request->only('name', 'email', 'role', 'branch_id'));

            return response()->json($user, 201);
        });
    }

    public function saveUser(Workspace $workspace, array $input, ?User $user = null): User
    {
        $required = $user ? 'sometimes|required' : 'required';
        if ($user === null && (! isset($input['password']) || $input['password'] === '')) {
            $input['password'] = Str::random(48);
        }
        if (is_string($input['email'] ?? null)) {
            $input['email'] = strtolower($input['email']);
        }
        $email = Rule::unique('users', 'email');
        if ($user) {
            $email->ignore($user->id);
        }
        $data = validator($input, [
            'name' => "$required|string|max:160",
            'email' => [$required, 'email', 'max:255', $email],
            'password' => [$required, 'string', 'min:12', 'regex:/\\A[^\\x00]{1,72}\\z/'],
            'role' => [
                $required,
                Rule::exists('roles', 'role_key')->where('shop_id', $workspace->shop),
            ],
            'branch_id' => ['nullable', 'integer', $workspace->exists('branches')],
        ])->validate();
        $role = $data['role'] ?? $user?->role;
        $branch = array_key_exists('branch_id', $data) ? $data['branch_id'] : $user?->branch_id;
        $roleRecord = $workspace->records('roles')->where('role_key', $role)->lockForUpdate()->firstOrFail();
        $rolePermissions = json_decode($roleRecord->permissions, true, flags: JSON_THROW_ON_ERROR);
        if (! $workspace->isPlatformAdmin() && ! $workspace->hasPermission('shop.admin')
            && array_filter($rolePermissions, fn (string $permission) => ! $workspace->hasPermission($permission)) !== []) {
            throw ValidationException::withMessages(['role' => 'You cannot assign a role with permissions you do not have.']);
        }
        $businessWide = $roleRecord->scope === 'business';
        if (! $businessWide && $branch === null) {
            throw ValidationException::withMessages(['branch_id' => 'A branch is required for this role.']);
        }
        if ($businessWide && $branch !== null) {
            throw ValidationException::withMessages(['branch_id' => 'Business-wide roles must not be assigned to a branch.']);
        }
        if ($user?->id === $workspace->user->id
            && in_array('shop.admin', RoleCatalog::forUser($user), true)
            && ! in_array('shop.admin', $rolePermissions, true)) {
            throw ValidationException::withMessages(['role' => 'You cannot remove your own business administrator access.']);
        }
        $data['branch_id'] = $businessWide ? null : $branch;
        if ($user !== null && DB::table('registers')->where('shop_id', $workspace->shop)->where('assigned_user_id', $user->id)->exists()) {
            $candidate = clone $user;
            $candidate->role = $role;
            if ((int) $data['branch_id'] !== (int) $user->branch_id
                || ! in_array('sales.create', RoleCatalog::forUser($candidate), true)) {
                throw ValidationException::withMessages(['role' => 'Reassign registers before changing this user\'s branch or role.']);
            }
        }

        if ($user === null) {
            $user = User::create($data + ['shop_id' => $workspace->shop]);
            SendPosEmail::account($user);

            return $user;
        }

        $user->update($data);
        if ($user->wasChanged(['password', 'role', 'branch_id', 'email'])) {
            $user->tokens()->delete();
        }

        return $user;
    }

    public function settings(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('settings.read');
        if ($workspace->isPlatformAdmin() && $workspace->shop === null) {
            return response()->json(DB::table('shops')->orderBy('id')->get()->map(
                fn (object $shop) => $this->settings(new Workspace($request, (int) $shop->id))->getData(true),
            ));
        }
        $shop = $workspace->settings();
        $shop->receipt = $this->receiptWithLogoUrl($shop->receipt);
        $shop->capabilities = $workspace->capabilities();
        unset($shop->capabilities->shop_id, $shop->capabilities->created_at, $shop->capabilities->updated_at);

        return response()->json($shop);
    }

    public function updateCapabilities(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('settings.manage');
        if ($workspace->isPlatformAdmin() && $workspace->shop === null) {
            return response()->json(DB::table('shops')->orderBy('id')->get()->map(
                fn (object $shop) => $this->updateCapabilities($request, new Workspace($request, (int) $shop->id))->getData(true),
            ));
        }
        $flags = [
            'supports_weighed_items', 'supports_variants', 'supports_modifiers',
            'supports_batch_expiry', 'supports_table_orders', 'supports_recipe_deduction',
            'requires_prescription', 'allow_negative_stock', 'tax_inclusive_pricing',
            'refund_requires_manager',
        ];
        $rules = array_fill_keys($flags, 'sometimes|boolean');
        $rules['currency'] = 'sometimes|string|regex:/\A[A-Z]{3}\z/D';
        $rules['timezone'] = 'sometimes|timezone';
        $rules['receipt_footer_text'] = 'sometimes|nullable|string|max:500';
        $data = $request->validate($rules);
        DB::transaction(function () use ($workspace, $request, $data, $flags): void {
            $shop = DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->firstOrFail();
            $settings = $workspace->capabilities();
            $this->assertCapabilitiesCanBeDisabled($workspace, $data, $settings);
            $values = array_intersect_key($data, array_flip($flags));
            if (array_key_exists('receipt_footer_text', $data)) {
                $values['receipt_footer_text'] = $data['receipt_footer_text'];
            }
            if ($values !== []) {
                DB::table('shop_settings')->where('shop_id', $workspace->shop)->update($values + ['updated_at' => now()]);
            }
            $shopValues = array_intersect_key($data, array_flip(['currency', 'timezone']));
            if (isset($shopValues['currency']) && $shopValues['currency'] !== $shop->currency
                && ($workspace->records('sales')->exists() || $workspace->records('payments')->exists()
                    || $workspace->records('expenses')->exists() || $workspace->records('purchases')->exists()
                    || $workspace->records('products')->exists() || $workspace->records('customers')->where('credit_limit_minor', '>', 0)->exists())) {
                throw ValidationException::withMessages(['currency' => 'Currency can only change before monetary records exist.']);
            }
            if ($shopValues !== []) {
                DB::table('shops')->where('id', $workspace->shop)->update($shopValues);
            }
            $request->attributes->set('audit_subject_id', $workspace->shop);
            $request->attributes->set('audit_details', ['updated_fields' => array_keys($data)]);
        }, 3);

        return $this->settings($request, $workspace);
    }

    private function assertCapabilitiesCanBeDisabled(Workspace $workspace, array $data, object $settings): void
    {
        $inUse = [
            'supports_weighed_items' => $workspace->records('products')->where('is_weighed', true)->exists(),
            'supports_variants' => $workspace->records('products')->whereRaw("variants <> '[]'::jsonb")->exists(),
            'supports_modifiers' => $workspace->records('products')->whereRaw("modifiers <> '[]'::jsonb")->exists(),
            'supports_batch_expiry' => $workspace->records('products')
                ->where(fn ($query) => $query->whereNotNull('batch_number')->orWhereNotNull('expiry_date'))->exists(),
            'requires_prescription' => $workspace->records('products')->where('requires_prescription', true)->exists(),
        ];
        foreach ($inUse as $flag => $used) {
            if ($used && ($data[$flag] ?? $settings->{$flag}) === false) {
                throw ValidationException::withMessages([$flag => 'This capability is in use by existing products.']);
            }
        }
    }

    public function receiptSettings(Request $request, Workspace $workspace)
    {
        if ($workspace->isPlatformAdmin() && $workspace->shop === null) {
            return response()->json(DB::table('shops')->orderBy('id')->get()->map(
                fn (object $shop) => [
                    'shop_id' => $shop->id,
                    'receipt' => $this->receiptWithLogoUrl($shop->receipt),
                ],
            ));
        }

        return response()->json($this->receiptWithLogoUrl($workspace->settings()->receipt));
    }

    public function updateReceiptSettings(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('settings.manage');
        $receipt = $this->validateReceipt($request->all());
        if ($workspace->isPlatformAdmin() && $workspace->shop === null) {
            return response()->json(DB::table('shops')->orderBy('id')->get()->map(function (object $shop) use ($receipt, $request): array {
                $workspace = new Workspace($request, (int) $shop->id);
                $this->saveReceiptSettings($workspace, $receipt);

                $updated = DB::table('shops')->where('id', $shop->id)->firstOrFail();

                return ['shop_id' => $shop->id, 'receipt' => $this->receiptWithLogoUrl($updated->receipt)];
            }));
        }
        $this->saveReceiptSettings($workspace, $receipt);

        return $this->receiptSettings($request, $workspace);
    }

    public function uploadReceiptLogo(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('settings.manage');
        if ($workspace->isPlatformAdmin() && $workspace->shop === null) {
            return response()->json(DB::table('shops')->orderBy('id')->get()->map(function (object $shop) use ($request): array {
                $response = $this->uploadReceiptLogo($request, new Workspace($request, (int) $shop->id));

                return ['shop_id' => $shop->id, 'receipt' => $response->getData(true)];
            }));
        }
        $image = $request->validate([
            'image' => 'required|image|mimes:jpeg,png,webp|max:5120',
        ])['image'];
        $path = "shops/{$workspace->shop}/receipt/".Str::uuid().'.'.$image->extension();
        $stored = $image->storeAs(dirname($path), basename($path), 'public');
        if ($stored === false) {
            throw new RuntimeException('The receipt logo could not be stored.');
        }

        try {
            $previousPath = DB::transaction(function () use ($workspace, $stored, $request): ?string {
                $shop = DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->firstOrFail();
                $receipt = (array) json_decode($shop->receipt, true);
                $previousPath = $receipt['logo_path'] ?? null;
                $receipt['logo_path'] = $stored;
                DB::table('shops')->where('id', $workspace->shop)->update([
                    'receipt' => json_encode((object) $receipt, JSON_THROW_ON_ERROR),
                ]);
                $request->attributes->set('audit_subject_id', $workspace->shop);

                return $previousPath;
            });
        } catch (\Throwable $exception) {
            if (! Storage::disk('public')->delete($stored)) {
                report(new RuntimeException('The newly uploaded receipt logo could not be cleaned up after a failed database update.'));
            }
            throw $exception;
        }

        if ($previousPath !== null && ! Storage::disk('public')->delete($previousPath)) {
            throw new RuntimeException('The previous receipt logo could not be removed.');
        }

        return $this->receiptSettings($request, $workspace);
    }

    public function deleteReceiptLogo(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('settings.manage');
        if ($workspace->isPlatformAdmin() && $workspace->shop === null) {
            return response()->json(DB::table('shops')->orderBy('id')->get()->map(function (object $shop) use ($request): array {
                $response = $this->deleteReceiptLogo($request, new Workspace($request, (int) $shop->id));

                return ['shop_id' => $shop->id, 'receipt' => $response->getData(true)];
            }));
        }
        $previousPath = DB::transaction(function () use ($workspace, $request): ?string {
            $shop = DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->firstOrFail();
            $receipt = (array) json_decode($shop->receipt, true);
            $previousPath = $receipt['logo_path'] ?? null;
            unset($receipt['logo_path']);
            DB::table('shops')->where('id', $workspace->shop)->update([
                'receipt' => json_encode((object) $receipt, JSON_THROW_ON_ERROR),
            ]);
            $request->attributes->set('audit_subject_id', $workspace->shop);

            return $previousPath;
        });

        if ($previousPath !== null && ! Storage::disk('public')->delete($previousPath)) {
            throw new RuntimeException('The receipt logo could not be removed.');
        }

        return $this->receiptSettings($request, $workspace);
    }

    public function updateSettings(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('settings.manage');
        if ($workspace->isPlatformAdmin() && $workspace->shop === null) {
            return response()->json(DB::table('shops')->orderBy('id')->get()->map(
                fn (object $shop) => $this->updateSettings($request, new Workspace($request, (int) $shop->id))->getData(true),
            ));
        }
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:160',
            'currency' => 'sometimes|required|regex:/^[A-Z]{3}$/',
            'tax_bps' => 'sometimes|required|integer|between:0,10000',
            'receipt' => 'sometimes|array',
        ]);
        if (array_key_exists('receipt', $data)) {
            $data['receipt'] = $this->validateReceipt($data['receipt']);
        }
        DB::transaction(function () use ($workspace, $data): void {
            $shop = DB::table('shops')->where('id', $workspace->shop);
            $current = (clone $shop)->lockForUpdate()->first();
            if (isset($data['currency']) && $data['currency'] !== $current->currency
                && ($workspace->records('sales')->exists() || $workspace->records('payments')->exists()
                    || $workspace->records('expenses')->exists() || $workspace->records('purchases')->exists()
                    || $workspace->records('products')->exists() || $workspace->records('customers')->where('credit_limit_minor', '>', 0)->exists())) {
                throw ValidationException::withMessages(['currency' => 'Currency can only change before monetary records exist.']);
            }
            if (isset($data['receipt'])) {
                $data['receipt'] = json_encode(
                    (object) array_replace((array) json_decode($current->receipt, true), $data['receipt']),
                    JSON_THROW_ON_ERROR,
                );
            }
            if ($data !== []) {
                $shop->update($data);
            }
        });

        return $this->settings($request, $workspace);
    }

    private function saveReceiptSettings(Workspace $workspace, array $receipt): void
    {
        DB::transaction(function () use ($workspace, $receipt): void {
            $shop = DB::table('shops')->where('id', $workspace->shop);
            $current = $shop->lockForUpdate()->firstOrFail();
            $merged = array_replace((array) json_decode($current->receipt, true), $receipt);
            $shop->update(['receipt' => json_encode((object) $merged, JSON_THROW_ON_ERROR)]);
        });
    }

    private function validateReceipt(array $receipt): array
    {
        validator(['receipt' => $receipt], ['receipt' => 'required|array'])->validate();
        if (strlen(json_encode($receipt, JSON_THROW_ON_ERROR)) > 16384
            || ! $this->validReceiptValue($receipt, 0, 0)
            || array_key_exists('logo_path', $receipt)
            || array_key_exists('logo_url', $receipt)) {
            throw ValidationException::withMessages([
                'receipt' => 'Receipt settings must be valid JSON under 16 KB. Upload the logo through the receipt logo endpoint.',
            ]);
        }

        return $receipt;
    }

    private function validReceiptValue(mixed $value, int $depth, int $nodes): bool
    {
        if ($depth > 8 || $nodes > 500) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                if ((! is_int($key) && (! is_string($key) || strlen($key) > 100))
                    || ! $this->validReceiptValue($child, $depth + 1, $nodes + 1)) {
                    return false;
                }
            }

            return true;
        }
        if (is_string($value)) {
            return strlen($value) <= 2000;
        }

        return $value === null || is_bool($value) || is_int($value) || is_float($value);
    }

    private function receiptWithLogoUrl(string $receipt): object
    {
        $settings = (array) json_decode($receipt, true);
        $logoPath = $settings['logo_path'] ?? null;
        unset($settings['logo_path']);
        if ($logoPath !== null) {
            $settings['logo_url'] = Storage::disk('public')->url($logoPath);
        }

        return (object) $settings;
    }

    public function preferences(Request $request)
    {
        $data = $request->validate([
            'theme' => ['sometimes', Rule::in(['meadow', 'ocean', 'plum', 'graphite', 'dark'])],
            'paper_mm' => 'sometimes|integer|in:58,80,210',
            'print_after_checkout' => 'sometimes|boolean',
        ]);
        return DB::transaction(function () use ($request, $data): object {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            $user->update(['preferences' => (object) array_replace($user->preferences, $data)]);

            return (object) $user->preferences;
        });
    }
}
