<?php

namespace App\Services;

use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleService
{
    private const MODULE_PREFIX = 'tfd/';
    private const DB_CONNECTION = 'auth';
    private const DEFAULT_PERMISSIONS = [
        'tfd/voltar',
        'tfd/download',
    ];

    public function __construct(
        protected AuditService $auditService
    ) {}

    public function getAllRoles(): Collection
    {
        return Role::query()
            ->with('permissions')
            ->where('name', 'LIKE', self::MODULE_PREFIX . '%')
            ->orderByDesc('id')
            ->get();
    }

    public function getAllPermissions(): Collection
    {
        return Permission::query()
            ->where('name', 'LIKE', self::MODULE_PREFIX . '%')
            ->get();
    }

    public function createRole(array $data, ?Request $request = null): Role
    {
        $formattedName = $this->formatRoleName($data['name']);

        $role = DB::connection(self::DB_CONNECTION)->transaction(function () use ($formattedName, $data) {
            $role = Role::on(self::DB_CONNECTION)->create([
                'name' => $formattedName,
            ]);

            $permissions = $this->resolvePermissions($data['permissions'] ?? []);
            $role->givePermissionTo($permissions);

            return $role;
        });

        $this->auditService->log('createRole', [
            'role_id'          => $role->id,
            'role_name'        => $role->name,
            'permission_ids'   => $role->permissions->pluck('id')->values()->all(),
            'permission_names' => $role->permissions->pluck('name')->values()->all(),
        ], $request);

        return $role;
    }

    public function updateRole(Role $role, array $data, ?Request $request = null): Role
    {
        $this->ensureBelongsToModule($role);

        $previousName = $role->name;
        $previousPermissions = $role->permissions->pluck('name')->values()->all();
        $formattedName = $this->formatRoleName($data['name']);

        DB::connection(self::DB_CONNECTION)->transaction(function () use ($role, $formattedName, $data) {
            $role->update([
                'name' => $formattedName,
            ]);

            $permissions = $this->resolvePermissions($data['permissions'] ?? []);
            $role->syncPermissions($permissions);
        });

        $role->refresh()->load('permissions');

        $this->auditService->log('updateRole', [
            'role_id'              => $role->id,
            'previous_role_name'   => $previousName,
            'role_name'            => $role->name,
            'previous_permissions' => $previousPermissions,
            'permission_ids'       => $role->permissions->pluck('id')->values()->all(),
            'permission_names'     => $role->permissions->pluck('name')->values()->all(),
        ], $request);

        return $role;
    }

    public function deleteRole(Role $role, ?Request $request = null): void
    {
        $this->ensureBelongsToModule($role);

        $roleId = $role->id;
        $roleName = $role->name;
        $permissionNames = $role->permissions->pluck('name')->values()->all();

        DB::connection(self::DB_CONNECTION)->transaction(function () use ($role) {
            $role->delete();
        });

        $this->auditService->log('deleteRole', [
            'role_id'          => $roleId,
            'role_name'        => $roleName,
            'permission_names' => $permissionNames,
        ], $request);
    }

    private function formatRoleName(string $name): string
    {
        $cleanName = preg_replace('/^' . preg_quote(self::MODULE_PREFIX, '/') . '/i', '', trim($name));

        return self::MODULE_PREFIX . $cleanName;
    }

    private function ensureBelongsToModule(Role $role): void
    {
        if (!str_starts_with($role->name, self::MODULE_PREFIX)) {
            throw new DomainException('A regra informada não pertence ao módulo.');
        }
    }

    private function resolvePermissions(array $permissionIds): Collection
    {
        $selectedPermissions = Permission::query()
            ->where('name', 'LIKE', self::MODULE_PREFIX . '%')
            ->whereIn('id', $permissionIds)
            ->get();

        $defaultPermissions = Permission::query()
            ->whereIn('name', self::DEFAULT_PERMISSIONS)
            ->get();

        return $selectedPermissions->merge($defaultPermissions);
    }
}