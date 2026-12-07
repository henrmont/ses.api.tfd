<?php

use App\Models\Module;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function syncSequenceOnConnection(string $table, string $connection): void
{
    try {
        DB::connection($connection)->statement(
            "SELECT setval(pg_get_serial_sequence('{$table}', 'id'), GREATEST(COALESCE((SELECT MAX(id) FROM {$table}), 1), 1), true)"
        );
    } catch (\Throwable) {
    }
}

function syncAuthSequence(string $table): void
{
    syncSequenceOnConnection($table, 'auth');
    $defaultConn = config('database.default');
    if ($defaultConn && $defaultConn !== 'auth') {
        syncSequenceOnConnection($table, $defaultConn);
    }
}

function nextRoleTestModelId(string $modelClass): int
{
    $maxDefault = (int) $modelClass::max('id');
    $maxAuth = 0;

    try {
        $table = (new $modelClass())->getTable();
        $maxAuth = (int) DB::connection('auth')->table($table)->max('id');
    } catch (\Throwable) {
        $maxAuth = 0;
    }

    return max($maxDefault, $maxAuth) + 1;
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

function createRoleTestPermission(string $name, string $guardName = 'api'): Permission
{
    $existing = Permission::where('name', $name)->where('guard_name', $guardName)->first();
    $authRow = null;

    try {
        $authRow = DB::connection('auth')
            ->table('permissions')
            ->where('name', $name)
            ->where('guard_name', $guardName)
            ->first();
    } catch (\Throwable) {
        $authRow = null;
    }

    $id = $existing?->id
        ?? ($authRow ? (int) $authRow->id : nextRoleTestModelId(Permission::class));

    if (!$existing) {
        $existing = Permission::forceCreate([
            'id'         => $id,
            'name'       => $name,
            'guard_name' => $guardName,
        ]);
    }

    try {
        DB::connection('auth')->table('permissions')->updateOrInsert(
            ['id' => $id],
            [
                'name'       => $name,
                'guard_name' => $guardName,
            ]
        );
        syncAuthSequence('permissions');
    } catch (\Throwable) {
    }

    return $existing;
}

function createRoleTestRole(string $name, string $guardName = 'api'): Role
{
    $existing = Role::where('name', $name)->where('guard_name', $guardName)->first();
    $authRow = null;

    try {
        $authRow = DB::connection('auth')
            ->table('roles')
            ->where('name', $name)
            ->where('guard_name', $guardName)
            ->first();
    } catch (\Throwable) {
        $authRow = null;
    }

    $id = $existing?->id
        ?? ($authRow ? (int) $authRow->id : nextRoleTestModelId(Role::class));

    if (!$existing) {
        $existing = Role::forceCreate([
            'id'         => $id,
            'name'       => $name,
            'guard_name' => $guardName,
        ]);
    }

    try {
        DB::connection('auth')->table('roles')->updateOrInsert(
            ['id' => $id],
            [
                'name'       => $name,
                'guard_name' => $guardName,
            ]
        );
        syncAuthSequence('roles');
    } catch (\Throwable) {
    }

    return $existing;
}

function cleanupRoleTestArtifacts(array $userIds = [], array $roleIds = [], array $moduleIds = []): void
{
    if (!empty($roleIds)) {
        try {
            DB::connection('auth')->table('role_has_permissions')->whereIn('role_id', $roleIds)->delete();
            DB::connection('auth')->table('model_has_roles')->whereIn('role_id', $roleIds)->delete();
            DB::connection('auth')->table('roles')->whereIn('id', $roleIds)->delete();
        } catch (\Throwable) {
        }

        try {
            DB::table('role_has_permissions')->whereIn('role_id', $roleIds)->delete();
            DB::table('model_has_roles')->whereIn('role_id', $roleIds)->delete();
        } catch (\Throwable) {
        }

        Role::whereIn('id', $roleIds)->delete();
    }

    if (!empty($userIds)) {
        try {
            DB::connection('auth')->table('model_has_roles')->whereIn('model_id', $userIds)->delete();
            DB::connection('auth')->table('model_has_permissions')->whereIn('model_id', $userIds)->delete();
        } catch (\Throwable) {
        }

        try {
            DB::table('model_has_roles')->whereIn('model_id', $userIds)->delete();
            DB::table('model_has_permissions')->whereIn('model_id', $userIds)->delete();
        } catch (\Throwable) {
        }

        User::whereIn('id', $userIds)->delete();
    }

    if (!empty($moduleIds)) {
        Module::whereIn('id', $moduleIds)->delete();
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
        syncAuthSequence('roles');
        syncAuthSequence('permissions');

        $this->trackedUserIds = [];
        $this->trackedRoleIds = [];
        $this->trackedModuleIds = [];

        $this->tfdModule = createRoleTestModule(['name' => 'tfd', 'url' => '/tfd']);
        $this->trackedModuleIds[] = $this->tfdModule->id;

        $this->permissions = [
            'list'     => createRoleTestPermission('tfd/regra listar', 'api'),
            'create'   => createRoleTestPermission('tfd/regra criar', 'api'),
            'update'   => createRoleTestPermission('tfd/regra atualizar', 'api'),
            'delete'   => createRoleTestPermission('tfd/regra deletar', 'api'),
            'back'     => createRoleTestPermission('tfd/voltar', 'api'),
            'download' => createRoleTestPermission('tfd/download', 'api'),
            'custom'   => createRoleTestPermission('tfd/processo aprovar', 'api'),
        ];

        $this->actor = createRoleTestUser([
            'module_id' => $this->tfdModule->id,
        ]);
        $this->trackedUserIds[] = $this->actor->id;
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
    });

    afterEach(function () {
        cleanupRoleTestArtifacts($this->trackedUserIds, $this->trackedRoleIds, $this->trackedModuleIds);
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
        $role = createRoleTestRole('tfd/perfil-restrito', 'api');
        $this->trackedUserIds[] = $restrictedUser->id;
        $this->trackedRoleIds[] = $role->id;

        actingAsRoleTestAuthApi($restrictedUser)->getJson(route('tfd.roles.index'))->assertForbidden();
        actingAsRoleTestAuthApi($restrictedUser)->getJson(route('tfd.roles.permissions.index'))->assertForbidden();
        actingAsRoleTestAuthApi($restrictedUser)->postJson(route('tfd.roles.store'), [])->assertForbidden();
        actingAsRoleTestAuthApi($restrictedUser)->putJson(route('tfd.roles.update', $role), [])->assertForbidden();
        actingAsRoleTestAuthApi($restrictedUser)->deleteJson(route('tfd.roles.destroy', $role))->assertForbidden();
    });

    it('lista apenas regras e permissões com prefixo tfd/', function () {
        $tfdRole = createRoleTestRole('tfd/regulador', 'api');
        $tfdRole->givePermissionTo($this->permissions['custom']);
        $this->trackedRoleIds[] = $tfdRole->id;

        $coreRole = createRoleTestRole('core/admin', 'api');
        $this->trackedRoleIds[] = $coreRole->id;
        createRoleTestPermission('core/usuário listar', 'api');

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
        $role = createRoleTestRole('tfd/validacao', 'api');
        $this->trackedRoleIds[] = $role->id;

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
        syncAuthSequence('roles');
        syncAuthSequence('permissions');

        $externalPermission = createRoleTestPermission('core/permissao-externa', 'api');
        $suffix = uniqid();
        $expectedName = 'tfd/Auditor Médico ' . $suffix;

        actingAsRoleTestAuthApi($this->actor)
            ->postJson(route('tfd.roles.store'), [
                'name'        => 'TFD/Auditor Médico ' . $suffix,
                'permissions' => [$this->permissions['custom']->id, $externalPermission->id],
            ])
            ->assertCreated()
            ->assertJson(['message' => 'Regra criada com sucesso.']);

        $createdRole = Role::on('auth')->where('name', $expectedName)->with('permissions')->first()
            ?? Role::where('name', $expectedName)->with('permissions')->first();

        expect($createdRole)->not->toBeNull();
        $this->trackedRoleIds[] = $createdRole->id;

        $assignedPermissions = $createdRole->permissions->pluck('name')->all();
        expect($assignedPermissions)
            ->toContain('tfd/processo aprovar', 'tfd/voltar', 'tfd/download')
            ->not->toContain('core/permissao-externa');
    });

    it('atualiza nome e sincroniza permissões de uma regra do módulo TFD', function () {
        $suffix = uniqid();
        $role = createRoleTestRole('tfd/antiga-' . $suffix, 'api');
        $role->givePermissionTo([$this->permissions['custom'], $this->permissions['back']]);
        $this->trackedRoleIds[] = $role->id;

        $newName = 'tfd/Nova Regra Operacional ' . $suffix;

        actingAsRoleTestAuthApi($this->actor)
            ->putJson(route('tfd.roles.update', $role->id), [
                'name'        => 'Nova Regra Operacional ' . $suffix,
                'permissions' => [$this->permissions['list']->id],
            ])
            ->assertOk()
            ->assertJson(['message' => 'Regra atualizada com sucesso.']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $updatedRole = Role::find($role->id)?->load('permissions')
            ?? Role::on('auth')->find($role->id)?->load('permissions');

        expect($updatedRole)->not->toBeNull();
        expect($updatedRole->name)->toBe($newName);

        $permissionNames = $updatedRole->permissions->pluck('name')->all();
        expect($permissionNames)
            ->toContain('tfd/regra listar', 'tfd/voltar', 'tfd/download')
            ->not->toContain('tfd/processo aprovar');
    });

    it('exclui regra pertencente ao módulo TFD', function () {
        $role = createRoleTestRole('tfd/para-excluir-' . uniqid(), 'api');
        $this->trackedRoleIds[] = $role->id;

        actingAsRoleTestAuthApi($this->actor)
            ->deleteJson(route('tfd.roles.destroy', $role->id))
            ->assertOk()
            ->assertJson(['message' => 'Regra deletada com sucesso.']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        expect(Role::where('id', $role->id)->exists())->toBeFalse();
    });

    it('impede atualizar ou excluir regra que não pertence ao módulo TFD', function () {
        $foreignRole = createRoleTestRole('core/regra-externa', 'api');
        $this->trackedRoleIds[] = $foreignRole->id;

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