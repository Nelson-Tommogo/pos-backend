<?php

namespace App\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RolesController
{
    public function index(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('roles.manage');
        if ($workspace->isPlatformAdmin() && $workspace->shop === null) {
            return response()->json(DB::table('shops')->orderBy('id')->get()->map(
                fn (object $shop) => $this->index($request, new Workspace($request, (int) $shop->id))->getData(true),
            ));
        }

        return response()->json([
            'shop_id' => $workspace->shop,
            'permissions' => RoleCatalog::PERMISSIONS,
            'roles' => $workspace->records('roles')->orderBy('is_system', 'desc')->orderBy('name')
                ->get(['id', 'role_key', 'name', 'scope', 'permissions', 'is_system', 'created_at', 'updated_at'])
                ->map(fn (object $role) => $this->present($role)),
        ]);
    }

    public function show(Workspace $workspace, int $role)
    {
        $workspace->authorizePermission('roles.manage');

        return response()->json($this->present($workspace->records('roles')->where('id', $role)->firstOrFail()));
    }

    public function store(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('roles.manage');
        $data = $this->validated($request, $workspace);
        $this->assertPermissionsWithinActor($workspace, $data['permissions']);
        $roleKey = 'custom_'.Str::slug($data['name'], '_');
        if (strlen($roleKey) > 32) {
            $roleKey = substr($roleKey, 0, 32);
        }
        if (in_array($roleKey, ['platform_admin', ...array_keys(RoleCatalog::systemRoles())], true)) {
            throw ValidationException::withMessages(['name' => 'This role name is reserved.']);
        }

        $id = DB::transaction(function () use ($workspace, $data, $roleKey): int {
            DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->firstOrFail();
            if ($workspace->records('roles')->where('role_key', $roleKey)->exists()) {
                throw ValidationException::withMessages(['name' => 'A role with this generated key already exists.']);
            }

            return $workspace->records('roles')->insertGetId([
                'shop_id' => $workspace->shop,
                'role_key' => $roleKey,
                'name' => $data['name'],
                'scope' => $data['scope'],
                'permissions' => json_encode($data['permissions'], JSON_THROW_ON_ERROR),
                'is_system' => false,
                'created_by' => $workspace->user->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 3);
        $request->attributes->set('audit_subject_id', $id);
        $request->attributes->set('audit_shop_id', $workspace->shop);
        $request->attributes->set('audit_details', ['role_key' => $roleKey, 'permissions' => $data['permissions']]);

        return response()->json($this->present($workspace->records('roles')->where('id', $id)->firstOrFail()), 201);
    }

    public function update(Request $request, Workspace $workspace, int $role)
    {
        $workspace->authorizePermission('roles.manage');
        $record = DB::transaction(function () use ($request, $workspace, $role): object {
            $query = $workspace->records('roles')->where('id', $role);
            $current = (clone $query)->lockForUpdate()->firstOrFail();
            abort_if($current->is_system, 403, 'Built-in roles cannot be changed.');
            $data = $this->validated($request, $workspace, partial: true, roleId: $role);
            if (isset($data['permissions'])) {
                $this->assertPermissionsWithinActor($workspace, $data['permissions']);
            }
            if (isset($data['scope']) && $data['scope'] !== $current->scope
                && $workspace->records('users')->where('role', $current->role_key)->exists()) {
                throw ValidationException::withMessages(['scope' => 'Reassign users before changing the role scope.']);
            }
            if ($data !== []) {
                $query->update(array_intersect_key($data, array_flip(['name', 'scope', 'permissions']))
                    + ['updated_at' => now()]);
            }

            return $query->firstOrFail();
        }, 3);
        $request->attributes->set('audit_subject_id', $role);
        $request->attributes->set('audit_shop_id', $workspace->shop);
        $request->attributes->set('audit_details', ['updated_fields' => array_keys($request->all())]);

        return response()->json($this->present($record));
    }

    public function destroy(Request $request, Workspace $workspace, int $role)
    {
        $workspace->authorizePermission('roles.manage');
        $record = DB::transaction(function () use ($workspace, $role): object {
            $record = $workspace->records('roles')->where('id', $role)->lockForUpdate()->firstOrFail();
            abort_if($record->is_system, 403, 'Built-in roles cannot be deleted.');
            abort_if(
                $workspace->records('users')->where('role', $record->role_key)->exists(),
                409,
                'Reassign users before deleting this role.',
            );
            $workspace->records('roles')->where('id', $role)->delete();

            return $record;
        }, 3);
        $request->attributes->set('audit_subject_id', $role);
        $request->attributes->set('audit_shop_id', $workspace->shop);
        $request->attributes->set('audit_details', ['role_key' => $record->role_key]);

        return response()->noContent();
    }

    private function validated(Request $request, Workspace $workspace, bool $partial = false, ?int $roleId = null): array
    {
        $required = $partial ? 'sometimes|required' : 'required';
        $nameUnique = Rule::unique('roles', 'name')->where('shop_id', $workspace->shop);
        if ($roleId !== null) {
            $nameUnique->ignore($roleId);
        }

        return $request->validate([
            'name' => ["$required", 'string', 'max:80', 'regex:/\A[\pL\pN][\pL\pN _.-]{0,79}\z/u', $nameUnique],
            'scope' => "$required|in:business,branch",
            'permissions' => "$required|array|list|min:1|max:".count(RoleCatalog::PERMISSIONS),
            'permissions.*' => ['required', 'string', 'distinct', Rule::in(RoleCatalog::PERMISSIONS)],
        ]);
    }

    private function assertPermissionsWithinActor(Workspace $workspace, array $permissions): void
    {
        if ($workspace->isPlatformAdmin() || $workspace->hasPermission('shop.admin')) {
            return;
        }
        $excess = array_filter(
            $permissions,
            fn (string $permission) => ! $workspace->hasPermission($permission),
        );
        if ($excess !== []) {
            throw ValidationException::withMessages([
                'permissions' => 'A role cannot grant permissions that you do not have.',
            ]);
        }
    }

    private function present(object $role): object
    {
        $role->permissions = is_array($role->permissions)
            ? $role->permissions
            : json_decode($role->permissions, true, flags: JSON_THROW_ON_ERROR);
        $role->is_system = (bool) $role->is_system;

        return $role;
    }
}
