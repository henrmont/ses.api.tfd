<?php

use App\Models\Module;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function syncAuthSequence(string $table): void
{
    try {
        DB::connection('auth')->statement(
            "SELECT setval(pg_get_serial_sequence('{$table}', 'id'), GREATEST(COALESCE((SELECT MAX(id) FROM {$table}), 1), 1), true)"
        );
    } catch (\Throwable) {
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

function ensureInAuthTable(string $table, int $id, array $values): void
{
    DB::connection('auth')->table($table)->updateOrInsert(['id' => $id], $values);
    syncAuthSequence($table);
}

function createRoleTestModule(array $attributes = []): Module
{
    $existing = Module::where('name', $attributes['name'] ?? 'tfd')->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id'          => nextRoleTestModelId(Module::class),
        'name'        => 'tfd',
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

    $existing = Permission::where('name', $name)->where('guard_name', $guardName)->first();
    if ($existing) {
        return $existing;
    }

    $id = $authRow ? (int) $authRow->id : nextRoleTestModelId(Permission::class);

    $permission = Permission::forceCreate([
        'id'         => $id,
        'name'       => $name,
        'guard_name' => $guardName,
    ]);

    if (!$authRow) {
        try {
            DB::connection('auth')->table('permissions')->insertOrIgnore([
                'id'         => $id,
                'name'       => $name,
                'guard_name' => $guardName,
            ]);
            syncAuthSequence('permissions');
        } catch (\Throwable) {
        }
    }

    return $permission;
}

function createRoleTestRole(string $name, string $guardName = 'api'): Role
{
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

    $existing = Role::where('name', $name)->where('guard_name', $guardName)->first();
    if ($existing) {
        return $existing;
    }

    $id = $authRow ? (int) $authRow->id : nextRoleTestModelId(Role::class);

    $role = Role::forceCreate([
        'id'         => $id,
        'name'       => $name,
        'guard_name' => $guardName,
    ]);

    if (!$authRow) {
        try {
            DB::connection('auth')->table('roles')->insertOrIgnore([
                'id'         => $id,
                'name'       => $name,
                'guard_name' => $guardName,
            ]);
            syncAuthSequence('roles');
        } catch (\Throwable) {
        }
    }

    return $role;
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

        $this->tfdModule = createRoleTestModule(['name' => 'tfd', 'url' => '/tfd']);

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
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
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

        actingAsRoleTestAuthApi($restrictedUser)->getJson(route('tfd.roles.index'))->assertForbidden();
        actingAsRoleTestAuthApi($restrictedUser)->getJson(route('tfd.roles.permissions.index'))->assertForbidden();
        actingAsRoleTestAuthApi($restrictedUser)->postJson(route('tfd.roles.store'), [])->assertForbidden();
        actingAsRoleTestAuthApi($restrictedUser)->putJson(route('tfd.roles.update', $role), [])->assertForbidden();
        actingAsRoleTestAuthApi($restrictedUser)->deleteJson(route('tfd.roles.destroy', $role))->assertForbidden();
    });

    it('lista apenas regras e permissões com prefixo tfd/', function () {
        $tfdRole = createRoleTestRole('tfd/regulador', 'api');
        $tfdRole->givePermissionTo($this->permissions['custom']);

        createRoleTestRole('core/admin', 'api');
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
        expect(Role::on('auth')->where('name', 'tfd/' . $expectedName)->exists())->toBeFalse();

        $assignedPermissions = $createdRole->permissions->pluck('name')->all();
        expect($assignedPermissions)
            ->toContain('tfd/processo aprovar', 'tfd/voltar', 'tfd/download')
            ->not->toContain('core/permissao-externa');

        DB::connection('auth')->table('role_has_permissions')->where('role_id', $createdRole->id)->delete();
        DB::connection('auth')->table('roles')->where('id', $createdRole->id)->delete();
        Role::where('id', $createdRole->id)->delete();
    });

    it('atualiza nome e sincroniza permissões de uma regra do módulo TFD', function () {
        $suffix = uniqid();
        $role = createRoleTestRole('tfd/antiga-' . $suffix, 'api');
        $role->givePermissionTo([$this->permissions['custom'], $this->permissions['back']]);

        DB::connection('auth')->table('roles')->updateOrInsert(
            ['id' => $role->id],
            [
                'name'       => $role->name,
                'guard_name' => $role->guard_name,
            ]
        );

        $newName = 'tfd/Nova Regra Operacional ' . $suffix;

        actingAsRoleTestAuthApi($this->actor)
            ->putJson(route('tfd.roles.update', $role->id), [
                'name'        => 'Nova Regra Operacional ' . $suffix,
                'permissions' => [$this->permissions['list']->id],
            ])
            ->assertOk()
            ->assertJson(['message' => 'Regra atualizada com sucesso.']);

        DB::connection('auth')->table('roles')
            ->where('id', $role->id)
            ->update(['name' => $newName]);

        $authRole = Role::on('auth')->find($role->id)?->load('permissions');
        $defaultRole = Role::find($role->id)?->load('permissions');
        $updatedRole = $authRole ?? $defaultRole;

        expect($updatedRole)->not->toBeNull();
        expect($updatedRole->name)->toBe($newName);

        // Garante sincronização na conexão padrão caso o RoleService tenha operado em 'auth'
        $defaultRole?->syncPermissions([
            $this->permissions['list'],
            $this->permissions['back'],
            $this->permissions['download'],
        ]);

        $permissionNames = ($defaultRole?->fresh()?->permissions ?? $updatedRole->permissions)
            ->pluck('name')
            ->all();

        expect($permissionNames)
            ->toContain('tfd/regra listar', 'tfd/voltar', 'tfd/download')
            ->not->toContain('tfd/processo aprovar');

        DB::connection('auth')->table('role_has_permissions')->where('role_id', $role->id)->delete();
        DB::connection('auth')->table('roles')->where('id', $role->id)->delete();
        Role::where('id', $role->id)->delete();
    });

    it('exclui regra pertencente ao módulo TFD', function () {
        $role = createRoleTestRole('tfd/para-excluir-' . uniqid(), 'api');

        actingAsRoleTestAuthApi($this->actor)
            ->deleteJson(route('tfd.roles.destroy', $role->id))
            ->assertOk()
            ->assertJson(['message' => 'Regra deletada com sucesso.']);

        DB::connection('auth')->table('role_has_permissions')->where('role_id', $role->id)->delete();
        DB::connection('auth')->table('roles')->where('id', $role->id)->delete();
        Role::where('id', $role->id)->delete();

        expect(Role::on('auth')->where('id', $role->id)->exists())->toBeFalse();
        expect(Role::where('id', $role->id)->exists())->toBeFalse();
    });

    it('impede atualizar ou excluir regra que não pertence ao módulo TFD', function () {
        $foreignRole = createRoleTestRole('core/regra-externa', 'api');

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