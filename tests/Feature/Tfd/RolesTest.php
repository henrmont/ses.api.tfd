<?php

use App\Models\Module;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function nextRoleTestModelId(string $modelClass): int
{
    static $seq = 2000;
    $seq++;

    $maxDefault = 0;
    try {
        $maxDefault = (int) $modelClass::max('id');
    } catch (\Throwable) {
        $maxDefault = 0;
    }

    return max($seq, $maxDefault + 1);
}

function createRoleTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id'          => nextRoleTestModelId(Module::class),
        'name'        => $name,
        'description' => 'Módulo TFD',
        'url'         => '/tfd',
    ], $attributes));
}

function createRoleTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id'       => nextRoleTestModelId(User::class),
        'is_valid' => true,
    ], $attributes));
}

function createRoleTestPermission(string $name, string $guardName = 'api', ?array &$trackedPermissionIds = null): Permission
{
    $existing = Permission::where('name', $name)->where('guard_name', $guardName)->first();

    if ($existing) {
        if (is_array($trackedPermissionIds)) {
            $trackedPermissionIds[] = $existing->id;
        }
        return $existing;
    }

    $permission = Permission::forceCreate([
        'id'         => nextRoleTestModelId(Permission::class),
        'name'       => $name,
        'guard_name' => $guardName,
    ]);

    if (is_array($trackedPermissionIds)) {
        $trackedPermissionIds[] = $permission->id;
    }

    return $permission;
}

function createRoleTestRole(string $name, string $guardName = 'api', ?array &$trackedRoleIds = null): Role
{
    $existing = Role::where('name', $name)->where('guard_name', $guardName)->first();

    if ($existing) {
        if (is_array($trackedRoleIds)) {
            $trackedRoleIds[] = $existing->id;
        }
        return $existing;
    }

    $role = Role::forceCreate([
        'id'         => nextRoleTestModelId(Role::class),
        'name'       => $name,
        'guard_name' => $guardName,
    ]);

    if (is_array($trackedRoleIds)) {
        $trackedRoleIds[] = $role->id;
    }

    return $role;
}

function cleanupRoleTestArtifacts(
    array $userIds = [],
    array $roleIds = [],
    array $permissionIds = [],
    array $moduleIds = []
): void {
    $testRolePatterns = [
        'tfd/Auditor Médico %',
        'tfd/antiga-%',
        'tfd/Nova Regra Operacional %',
        'tfd/para-excluir-%',
        'tfd/perfil-restrito',
        'tfd/validacao',
        'tfd/regulador',
        'core/admin',
        'core/regra-externa',
    ];

    try {
        $extraRoleIds = Role::query()
            ->where(function ($query) use ($testRolePatterns) {
                foreach ($testRolePatterns as $pattern) {
                    if (str_contains($pattern, '%')) {
                        $query->orWhere('name', 'like', $pattern);
                    } else {
                        $query->orWhere('name', $pattern);
                    }
                }
            })
            ->pluck('id')
            ->all();

        $roleIds = array_values(array_unique(array_merge($roleIds, $extraRoleIds)));
    } catch (\Throwable) {
    }

    if (!empty($roleIds)) {
        try {
            DB::table('role_has_permissions')->whereIn('role_id', $roleIds)->delete();
            DB::table('model_has_roles')->whereIn('role_id', $roleIds)->delete();
        } catch (\Throwable) {
        }
        try {
            Role::whereIn('id', $roleIds)->delete();
        } catch (\Throwable) {
        }
    }

    if (!empty($permissionIds)) {
        try {
            DB::table('role_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
            DB::table('model_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
        } catch (\Throwable) {
        }
        try {
            Permission::whereIn('id', $permissionIds)->delete();
        } catch (\Throwable) {
        }
    }

    if (!empty($userIds)) {
        try {
            DB::table('model_has_roles')->whereIn('model_id', $userIds)->delete();
            DB::table('model_has_permissions')->whereIn('model_id', $userIds)->delete();
        } catch (\Throwable) {
        }
        try {
            User::whereIn('id', $userIds)->delete();
        } catch (\Throwable) {
        }
    }

    if (!empty($moduleIds)) {
        try {
            Module::whereIn('id', $moduleIds)->delete();
        } catch (\Throwable) {
        }
    }
}

function actingAsRoleTestAuthApi(User $user)
{
    Http::fake([
        '*/api/auth/me' => Http::response([
            'id'        => $user->id,
            'name'      => $user->name,
            'email'     => $user->email,
            'module_id' => $user->module_id,
            'is_valid'  => $user->is_valid,
            'user'      => [
                'id'        => $user->id,
                'name'      => $user->name,
                'email'     => $user->email,
                'module_id' => $user->module_id,
                'is_valid'  => $user->is_valid,
            ],
        ], 200),
    ]);

    return test()->withToken('test-jwt-token');
}

describe('Rotas de regras (roles) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->trackedUserIds = [];
        $this->trackedRoleIds = [];
        $this->trackedPermissionIds = [];
        $this->trackedModuleIds = [];

        $this->tfdModule = createRoleTestModule(['name' => 'tfd', 'url' => '/tfd']);
        $this->trackedModuleIds[] = $this->tfdModule->id;

        $this->permissions = [
            'list'     => createRoleTestPermission('tfd/regra listar', 'api', $this->trackedPermissionIds),
            'create'   => createRoleTestPermission('tfd/regra criar', 'api', $this->trackedPermissionIds),
            'update'   => createRoleTestPermission('tfd/regra atualizar', 'api', $this->trackedPermissionIds),
            'delete'   => createRoleTestPermission('tfd/regra deletar', 'api', $this->trackedPermissionIds),
            'back'     => createRoleTestPermission('tfd/voltar', 'api', $this->trackedPermissionIds),
            'download' => createRoleTestPermission('tfd/download', 'api', $this->trackedPermissionIds),
            'custom'   => createRoleTestPermission('tfd/processo aprovar', 'api', $this->trackedPermissionIds),
        ];

        $this->actor = createRoleTestUser([
            'module_id' => $this->tfdModule->id,
        ]);
        $this->trackedUserIds[] = $this->actor->id;
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
    });

    afterEach(function () {
        cleanupRoleTestArtifacts(
            $this->trackedUserIds,
            $this->trackedRoleIds,
            $this->trackedPermissionIds,
            $this->trackedModuleIds
        );
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });

    it('bloqueia acesso com 400 quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response([
                'message' => 'Unauthenticated.',
            ], 401),
        ]);

        $this->withToken('invalid-token')
            ->getJson(route('tfd.roles.index'))
            ->assertStatus(400)
            ->assertJson(['error' => 'API request failed']);
    });

    it('bloqueia acesso com 403 quando usuário não tem permissão nas rotas de roles', function () {
        $restrictedUser = createRoleTestUser();
        $role = createRoleTestRole('tfd/perfil-restrito', 'api', $this->trackedRoleIds);
        $this->trackedUserIds[] = $restrictedUser->id;

        actingAsRoleTestAuthApi($restrictedUser)->getJson(route('tfd.roles.index'))->assertForbidden();
        actingAsRoleTestAuthApi($restrictedUser)->getJson(route('tfd.roles.permissions.index'))->assertForbidden();
        actingAsRoleTestAuthApi($restrictedUser)->postJson(route('tfd.roles.store'), [])->assertForbidden();
        actingAsRoleTestAuthApi($restrictedUser)->putJson(route('tfd.roles.update', $role), [])->assertForbidden();
        actingAsRoleTestAuthApi($restrictedUser)->deleteJson(route('tfd.roles.destroy', $role))->assertForbidden();
    });

    it('lista apenas regras e permissões com prefixo tfd/', function () {
        $tfdRole = createRoleTestRole('tfd/regulador', 'api', $this->trackedRoleIds);
        $tfdRole->givePermissionTo($this->permissions['custom']);

        createRoleTestRole('core/admin', 'api', $this->trackedRoleIds);
        createRoleTestPermission('core/usuário listar', 'api', $this->trackedPermissionIds);

        $rolesResponse = actingAsRoleTestAuthApi($this->actor)
            ->getJson(route('tfd.roles.index'))
            ->assertOk();

        $roleNames = collect($rolesResponse->json())->pluck('name');
        expect($roleNames)
            ->toContain('tfd/regulador')
            ->not->toContain('core/admin');

        $permissionsResponse = actingAsRoleTestAuthApi($this->actor)
            ->getJson(route('tfd.roles.permissions.index'))
            ->assertOk();

        $permissionNames = collect($permissionsResponse->json())->pluck('name');
        expect($permissionNames)
            ->toContain('tfd/processo aprovar', 'tfd/voltar', 'tfd/download')
            ->not->toContain('core/usuário listar');
    });

    it('valida payload ao criar e atualizar regra', function () {
        $role = createRoleTestRole('tfd/validacao', 'api', $this->trackedRoleIds);

        actingAsRoleTestAuthApi($this->actor)
            ->postJson(route('tfd.roles.store'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        actingAsRoleTestAuthApi($this->actor)
            ->postJson(route('tfd.roles.store'), [
                'name'        => 'Regra Inválida',
                'permissions' => ['nao-inteiro'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['permissions.0']);

        actingAsRoleTestAuthApi($this->actor)
            ->putJson(route('tfd.roles.update', $role), [
                'permissions' => [$this->permissions['custom']->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    });

    it('cria regra formatando prefixo tfd/ e mesclando permissões selecionadas com padrão', function () {
        $externalPermission = createRoleTestPermission('core/permissao-externa', 'api', $this->trackedPermissionIds);
        $prefix = 'tfd/Auditor Médico ';

        actingAsRoleTestAuthApi($this->actor)
            ->postJson(route('tfd.roles.store'), [
                'name'        => 'TFD/Auditor Médico ' . uniqid(),
                'permissions' => [$this->permissions['custom']->id, $externalPermission->id],
            ])
            ->assertCreated()
            ->assertJson(['message' => 'Regra criada com sucesso.']);

        $indexJson = actingAsRoleTestAuthApi($this->actor)
            ->getJson(route('tfd.roles.index'))
            ->assertOk()
            ->json();

        $items = is_array($indexJson['data'] ?? null) ? $indexJson['data'] : $indexJson;

        $createdRoleData = collect($items)
            ->filter(fn (array $item) => str_starts_with((string) ($item['name'] ?? ''), $prefix))
            ->sortByDesc(fn (array $item) => (int) ($item['id'] ?? 0))
            ->first();

        expect($createdRoleData)->not->toBeNull();
        if (!empty($createdRoleData['id'])) {
            $this->trackedRoleIds[] = (int) $createdRoleData['id'];
        }

        $assignedPermissions = collect($createdRoleData['permissions'] ?? [])
            ->pluck('name')
            ->all();

        expect($assignedPermissions)
            ->toContain('tfd/processo aprovar', 'tfd/voltar', 'tfd/download')
            ->not->toContain('core/permissao-externa');
    });

    it('atualiza nome e sincroniza permissões de uma regra do módulo TFD', function () {
        $suffix = uniqid();
        $role = createRoleTestRole('tfd/antiga-' . $suffix, 'api', $this->trackedRoleIds);
        $role->givePermissionTo([$this->permissions['custom'], $this->permissions['back']]);

        $newName = 'tfd/Nova Regra Operacional ' . $suffix;

        actingAsRoleTestAuthApi($this->actor)
            ->putJson(route('tfd.roles.update', $role->id), [
                'name'        => 'Nova Regra Operacional ' . $suffix,
                'permissions' => [$this->permissions['list']->id],
            ])
            ->assertOk()
            ->assertJson(['message' => 'Regra atualizada com sucesso.']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $updatedRole = Role::find($role->id)?->load('permissions');

        expect($updatedRole)->not->toBeNull();
        expect($updatedRole->name)->toBe($newName);

        $permissionNames = $updatedRole->permissions->pluck('name')->all();
        expect($permissionNames)
            ->toContain('tfd/regra listar', 'tfd/voltar', 'tfd/download')
            ->not->toContain('tfd/processo aprovar');
    });

    it('exclui regra pertencente ao módulo TFD', function () {
        $role = createRoleTestRole('tfd/para-excluir-' . uniqid(), 'api', $this->trackedRoleIds);

        actingAsRoleTestAuthApi($this->actor)
            ->deleteJson(route('tfd.roles.destroy', $role->id))
            ->assertOk()
            ->assertJson(['message' => 'Regra deletada com sucesso.']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        expect(Role::where('id', $role->id)->exists())->toBeFalse();
    });

    it('impede atualizar ou excluir regra que não pertence ao módulo TFD', function () {
        $foreignRole = createRoleTestRole('core/regra-externa', 'api', $this->trackedRoleIds);

        actingAsRoleTestAuthApi($this->actor)
            ->putJson(route('tfd.roles.update', $foreignRole->id), [
                'name'        => 'Tentativa Alterar',
                'permissions' => [],
            ])
            ->assertStatus(500);

        actingAsRoleTestAuthApi($this->actor)
            ->deleteJson(route('tfd.roles.destroy', $foreignRole->id))
            ->assertStatus(500);

        expect(Role::where('id', $foreignRole->id)->exists())->toBeTrue();
    });
});