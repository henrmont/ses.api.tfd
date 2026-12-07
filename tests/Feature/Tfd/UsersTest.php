<?php

use App\Models\Module;
use App\Models\Professional;
use App\Models\User;
use App\Models\UserModule;
use App\Services\AuditService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function nextModelId(string $modelClass): int
{
    return ((int) $modelClass::max('id')) + 1;
}

function nextTableId(string $table, string $connection = 'pgsql'): int
{
    return ((int) DB::connection($connection)->table($table)->max('id')) + 1;
}

function userModuleConnection(): string
{
    return (new UserModule())->getConnectionName() ?: config('database.default');
}

function createTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id'          => nextModelId(Module::class),
        'name'        => $name,
        'description' => 'Módulo TFD',
        'url'         => '/tfd',
    ], $attributes));
}

function createTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id'       => nextModelId(User::class),
        'is_valid' => true,
    ], $attributes));
}

function createTestProfessional(array $attributes = []): Professional
{
    return Professional::create(array_merge([
        'name'                  => 'Profissional Teste',
        'cns'                   => '700000000000000',
        'registration'          => 'REG-' . random_int(1000, 9999),
        'professional_register' => 'CRM-MT ' . random_int(100, 999),
        'cbo'                   => '225125',
    ], $attributes));
}

function createUserModuleLink(User $user, Module $module, array $attributes = []): void
{
    $pivotAttributes = array_merge([
        'is_valid'    => true,
        'is_editable' => true,
    ], $attributes);

    $connName = userModuleConnection();

    $existing = DB::connection($connName)
        ->table('user_modules')
        ->where('user_id', $user->id)
        ->where('module_id', $module->id)
        ->first();

    if ($existing) {
        DB::connection($connName)
            ->table('user_modules')
            ->where('id', $existing->id)
            ->update($pivotAttributes);

        return;
    }

    DB::connection($connName)->table('user_modules')->insert(array_merge([
        'id'        => nextTableId('user_modules', $connName),
        'user_id'   => $user->id,
        'module_id' => $module->id,
    ], $pivotAttributes));
}

function createTestPermission(string $name, string $guardName = 'api'): Permission
{
    $existing = Permission::where('name', $name)->where('guard_name', $guardName)->first();
    if ($existing) {
        return $existing;
    }

    return Permission::forceCreate([
        'id'         => nextModelId(Permission::class),
        'name'       => $name,
        'guard_name' => $guardName,
    ]);
}

function createTestRole(string $name, string $guardName = 'api'): Role
{
    $existing = Role::where('name', $name)->where('guard_name', $guardName)->first();
    if ($existing) {
        return $existing;
    }

    return Role::forceCreate([
        'id'         => nextModelId(Role::class),
        'name'       => $name,
        'guard_name' => $guardName,
    ]);
}

function cleanupTestArtifacts(array $userIds = [], array $moduleIds = []): void
{
    $connName = userModuleConnection();

    if (!empty($userIds)) {
        $professionalIds = Professional::whereIn('user_id', $userIds)->pluck('id');
        if ($professionalIds->isNotEmpty()) {
            DB::table('professional_types')->whereIn('professional_id', $professionalIds)->delete();
            Professional::whereIn('id', $professionalIds)->delete();
        }

        DB::connection($connName)->table('user_modules')->whereIn('user_id', $userIds)->delete();
        DB::connection('auth')->table('user_modules')->whereIn('user_id', $userIds)->delete();
        DB::connection('auth')->table('model_has_roles')->whereIn('model_id', $userIds)->delete();
        DB::connection('auth')->table('model_has_permissions')->whereIn('model_id', $userIds)->delete();
        User::whereIn('id', $userIds)->delete();
    }

    if (!empty($moduleIds)) {
        DB::connection($connName)->table('user_modules')->whereIn('module_id', $moduleIds)->delete();
        DB::connection('auth')->table('user_modules')->whereIn('module_id', $moduleIds)->delete();
        Module::whereIn('id', $moduleIds)->delete();
    }
}

function actingAsViaAuthApi(User $user)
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

describe('Rotas de usuários da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(UserService::class);

        $this->trackedUserIds = [];
        $this->trackedModuleIds = [];

        $this->tfdModule = createTestModule(['name' => 'tfd', 'url' => '/tfd']);
        $this->trackedModuleIds[] = $this->tfdModule->id;

        app()->bind(UserService::class, fn ($app) => new UserService($app->make(AuditService::class)));

        $this->permissions = [
            'list'     => createTestPermission('tfd/usuário listar', 'api'),
            'create'   => createTestPermission('tfd/usuário criar', 'api'),
            'update'   => createTestPermission('tfd/usuário atualizar', 'api'),
            'delete'   => createTestPermission('tfd/usuário deletar', 'api'),
            'lock'     => createTestPermission('tfd/usuário travar', 'api'),
            'validate' => createTestPermission('tfd/usuário validar', 'api'),
        ];

        $this->actor = createTestUser([
            'module_id' => $this->tfdModule->id,
        ]);
        $this->trackedUserIds[] = $this->actor->id;
        createUserModuleLink($this->actor, $this->tfdModule);

        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
    });

    afterEach(function () {
        cleanupTestArtifacts($this->trackedUserIds, $this->trackedModuleIds);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(UserService::class);
    });

    it('bloqueia acesso com 400 quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response([
                'message' => 'Unauthenticated.',
            ], 401),
        ]);

        $this->withToken('invalid-token')
            ->getJson(route('users.me'))
            ->assertStatus(400)
            ->assertJson(['error' => 'API request failed']);
    });

    it('bloqueia acesso com 403 quando usuário autenticado não tem permissão', function () {
        $restrictedUser = createTestUser();
        $target = createTestUser();
        $this->trackedUserIds[] = $restrictedUser->id;
        $this->trackedUserIds[] = $target->id;

        actingAsViaAuthApi($restrictedUser)->getJson(route('users.index'))->assertForbidden();
        actingAsViaAuthApi($restrictedUser)->getJson(route('users.roles.index'))->assertForbidden();
        actingAsViaAuthApi($restrictedUser)->getJson(route('users.availability', ['email' => 'a@b.com']))->assertForbidden();
        actingAsViaAuthApi($restrictedUser)->postJson(route('users.store'), [])->assertForbidden();
        actingAsViaAuthApi($restrictedUser)->putJson(route('users.update', $target), [])->assertForbidden();
        actingAsViaAuthApi($restrictedUser)->deleteJson(route('users.destroy', $target))->assertForbidden();
        actingAsViaAuthApi($restrictedUser)->patchJson(route('users.lock', $target))->assertForbidden();
        actingAsViaAuthApi($restrictedUser)->patchJson(route('users.validate', $target))->assertForbidden();
        actingAsViaAuthApi($restrictedUser)->putJson(route('users.roles.update', $target), [])->assertForbidden();
    });

    it('retorna o usuário autenticado em GET /api/tfd/users/me com relacionamentos', function () {
        $role = createTestRole('tfd-gestor', 'api');
        $role->givePermissionTo($this->permissions['list']);
        $this->actor->assignRole($role);

        $professional = createTestProfessional([
            'user_id' => $this->actor->id,
            'name'    => 'Gestor TFD',
            'cns'     => '700000000000001',
        ]);
        $professional->types()->create(['type' => 'gestor']);

        actingAsViaAuthApi($this->actor)
            ->getJson(route('users.me'))
            ->assertOk()
            ->assertJsonPath('id', $this->actor->id)
            ->assertJsonStructure([
                'id',
                'email',
                'roles' => [['permissions']],
                'professional' => ['types'],
            ]);
    });

    it('lista usuários do módulo TFD excluindo admin e lista roles tfd*', function () {
        $tfdUser = createTestUser([
            'email'     => 'operador@tfd.com',
            'module_id' => $this->tfdModule->id,
        ]);
        $this->trackedUserIds[] = $tfdUser->id;
        createUserModuleLink($tfdUser, $this->tfdModule);
        createTestProfessional([
            'user_id' => $tfdUser->id,
            'name'    => 'Operador TFD',
            'cns'     => '700000000000002',
        ]);

        $adminUser = createTestUser([
            'email'     => 'admin.tfd@saude.mt.gov.br',
            'module_id' => $this->tfdModule->id,
        ]);
        $this->trackedUserIds[] = $adminUser->id;
        createUserModuleLink($adminUser, $this->tfdModule);

        $otherUser = createTestUser([
            'email'     => 'outro@modulo.com',
            'module_id' => null,
        ]);
        $this->trackedUserIds[] = $otherUser->id;

        $usersResponse = actingAsViaAuthApi($this->actor)
            ->getJson(route('users.index'))
            ->assertOk();

        $emails = collect($usersResponse->json())->pluck('email');
        expect($emails)
            ->toContain('operador@tfd.com')
            ->not->toContain('admin.tfd@saude.mt.gov.br')
            ->not->toContain('outro@modulo.com');

        $tfdRole = createTestRole('tfd-auditor', 'api');
        $tfdRole->givePermissionTo($this->permissions['list']);
        createTestRole('admin-sistema', 'api');

        $rolesResponse = actingAsViaAuthApi($this->actor)
            ->getJson(route('users.roles.index'))
            ->assertOk();

        $roleNames = collect($rolesResponse->json())->pluck('name');
        expect($roleNames)
            ->toContain('tfd-auditor')
            ->not->toContain('admin-sistema');
    });

    it('verifica disponibilidade de email e cns respeitando ignore e retorna 422 sem parâmetros', function () {
        $existingUser = createTestUser([
            'email'     => 'joao@saude.gov.br',
            'module_id' => $this->tfdModule->id,
        ]);
        $this->trackedUserIds[] = $existingUser->id;
        createUserModuleLink($existingUser, $this->tfdModule);
        createTestProfessional([
            'user_id' => $existingUser->id,
            'name'    => 'João Silva',
            'cns'     => '123456789012345',
        ]);

        actingAsViaAuthApi($this->actor)
            ->getJson(route('users.availability', ['email' => 'JOAO@saude.gov.br']))
            ->assertOk()
            ->assertExactJson(['available' => false, 'exists' => true]);

        actingAsViaAuthApi($this->actor)
            ->getJson(route('users.availability', [
                'email'  => 'joao@saude.gov.br',
                'ignore' => 'joao@saude.gov.br',
            ]))
            ->assertOk()
            ->assertExactJson(['available' => true, 'exists' => false]);

        actingAsViaAuthApi($this->actor)
            ->getJson(route('users.availability', ['cns' => '123.4567.8901.2345']))
            ->assertOk()
            ->assertExactJson(['available' => false, 'exists' => true]);

        actingAsViaAuthApi($this->actor)
            ->getJson(route('users.availability', [
                'cns'    => '123456789012345',
                'ignore' => '123456789012345',
            ]))
            ->assertOk()
            ->assertExactJson(['available' => true, 'exists' => false]);

        actingAsViaAuthApi($this->actor)
            ->getJson(route('users.availability'))
            ->assertUnprocessable();
    });

    it('cria um novo usuário no módulo TFD com profissional, types e log de auditoria', function () {
        Log::spy();

        $email = 'novo.profissional.' . uniqid() . '@saude.gov.br';
        $expectedPassword = config('services.users.default_password', '3c0#54ud3#m7');
        $payload = [
            'email'                 => $email,
            'name'                  => 'Dr. Carlos Silva',
            'cns'                   => '987654321098765',
            'registration'          => 'MAT-1020',
            'professional_register' => 'CRM-MT 1234',
            'cbo'                   => '225125',
            'types'                 => ['medico', 'regulador'],
        ];

        actingAsViaAuthApi($this->actor)
            ->postJson(route('users.store'), $payload)
            ->assertCreated()
            ->assertJson(['message' => 'Usuário criado com sucesso.']);

        $createdUser = DB::connection('auth')->table('users')->where('email', $email)->first();
        expect($createdUser)->not->toBeNull();
        $this->trackedUserIds[] = $createdUser->id;

        expect($createdUser->module_id)->toBe($this->tfdModule->id);
        expect((bool) $createdUser->is_valid)->toBeTrue();
        expect(Hash::check($expectedPassword, $createdUser->password))->toBeTrue();

        $this->assertDatabaseHas('professionals', [
            'user_id'               => $createdUser->id,
            'name'                  => 'Dr. Carlos Silva',
            'cns'                   => '987654321098765',
            'registration'          => 'MAT-1020',
            'professional_register' => 'CRM-MT 1234',
            'cbo'                   => '225125',
        ]);

        $professional = Professional::where('user_id', $createdUser->id)->first();
        expect($professional->types()->pluck('type')->all())
            ->toEqualCanonicalizing(['medico', 'regulador']);

        Log::shouldHaveReceived('info')->withArgs(
            fn (string $message, array $context) => str_contains($message, 'createUser')
                && ($context['target_email'] ?? null) === $email
                && array_key_exists('ip', $context)
        )->once();
    });

    it('associa um usuário já existente ao módulo TFD sem duplicar na tabela users', function () {
        $existingUser = createTestUser([
            'email'     => 'existente@saude.gov.br',
            'is_valid'  => false,
            'module_id' => null,
        ]);
        $this->trackedUserIds[] = $existingUser->id;

        actingAsViaAuthApi($this->actor)
            ->postJson(route('users.store'), [
                'email'                 => 'existente@saude.gov.br',
                'name'                  => 'Enfermeira Ana',
                'cns'                   => '111222333444555',
                'registration'          => 'MAT-2020',
                'professional_register' => 'COREN-MT 789',
                'cbo'                   => '223505',
                'types'                 => ['enfermeiro'],
            ])
            ->assertCreated();

        expect(User::where('email', 'existente@saude.gov.br')->count())->toBe(1);

        $existingUser->refresh();
        expect($existingUser->is_valid)->toBeTrue();
        expect($existingUser->module_id)->toBe($this->tfdModule->id);
    });

    it('atualiza dados do profissional e substitui os types do usuário', function () {
        $targetUser = createTestUser(['module_id' => $this->tfdModule->id]);
        $this->trackedUserIds[] = $targetUser->id;

        $professional = createTestProfessional([
            'user_id' => $targetUser->id,
            'name'    => 'Nome Antigo',
            'cns'     => '700000000000003',
            'cbo'     => '223505',
        ]);
        $professional->types()->createMany([
            ['type' => 'enfermeiro'],
            ['type' => 'auditor'],
        ]);

        actingAsViaAuthApi($this->actor)
            ->putJson(route('users.update', $targetUser), [
                'name'                  => 'Nome Atualizado',
                'cns'                   => '555444333222111',
                'registration'          => 'MAT-999',
                'professional_register' => 'COREN-MT 555',
                'cbo'                   => '223510',
                'types'                 => ['coordenador'],
            ])
            ->assertOk()
            ->assertJson(['message' => 'Usuário atualizado com sucesso.']);

        $professional->refresh();
        expect($professional->name)->toBe('Nome Atualizado');
        expect($professional->cbo)->toBe('223510');
        expect($professional->types()->pluck('type')->all())->toBe(['coordenador']);
    });

    it('alterna lock (is_editable) e validate (is_valid) do usuário no módulo TFD', function () {
        $targetUser = createTestUser([
            'module_id' => $this->tfdModule->id,
            'is_valid'  => true,
        ]);
        $this->trackedUserIds[] = $targetUser->id;

        createUserModuleLink($targetUser, $this->tfdModule, [
            'is_editable' => true,
            'is_valid'    => true,
        ]);

        $connName = userModuleConnection();

        actingAsViaAuthApi($this->actor)
            ->patchJson(route('users.lock', $targetUser))
            ->assertOk()
            ->assertJson(['message' => 'Usuário travado com sucesso.']);

        expect((bool) DB::connection($connName)->table('user_modules')
            ->where('user_id', $targetUser->id)
            ->where('module_id', $this->tfdModule->id)
            ->value('is_editable'))->toBeFalse();

        actingAsViaAuthApi($this->actor)
            ->patchJson(route('users.validate', $targetUser))
            ->assertOk()
            ->assertJson(['message' => 'Usuário invalidado com sucesso.']);

        $targetUser->refresh();
        expect($targetUser->module_id)->toBeNull();
        expect($targetUser->is_valid)->toBeFalse();

        actingAsViaAuthApi($this->actor)
            ->patchJson(route('users.validate', $targetUser))
            ->assertOk()
            ->assertJson(['message' => 'Usuário validado com sucesso.']);

        expect($targetUser->fresh()->is_valid)->toBeTrue();
    });

    it('remove vínculo do usuário com o módulo TFD e invalida/desvincula o usuário', function () {
        $targetUser = createTestUser([
            'module_id' => $this->tfdModule->id,
            'is_valid'  => true,
        ]);
        $this->trackedUserIds[] = $targetUser->id;

        createUserModuleLink($targetUser, $this->tfdModule, [
            'is_valid' => true,
        ]);

        createTestProfessional([
            'user_id' => $targetUser->id,
            'name'    => 'Profissional Remover',
            'cns'     => '700000000000004',
        ]);

        $connName = userModuleConnection();

        actingAsViaAuthApi($this->actor)
            ->deleteJson(route('users.destroy', $targetUser))
            ->assertOk()
            ->assertJson(['message' => 'Usuário excluído com sucesso.']);

        $this->assertDatabaseMissing('user_modules', [
            'user_id'   => $targetUser->id,
            'module_id' => $this->tfdModule->id,
        ], $connName);

        $targetUser->refresh();
        expect($targetUser->module_id)->toBeNull();
        expect($targetUser->is_valid)->toBeFalse();
    });

    it('sincroniza roles do usuário aceitando array de IDs e objeto roles', function () {
        $targetUser = createTestUser(['module_id' => $this->tfdModule->id]);
        $this->trackedUserIds[] = $targetUser->id;

        $roleA = createTestRole('tfd-perfil-a', 'api');
        $roleB = createTestRole('tfd-perfil-b', 'api');

        actingAsViaAuthApi($this->actor)
            ->putJson(route('users.roles.update', $targetUser), [
                'roles' => [$roleA->id, $roleB->id],
            ])
            ->assertOk()
            ->assertJson(['message' => 'Regras do usuário atualizadas com sucesso.']);

        expect($targetUser->fresh()->roles->pluck('name')->all())
            ->toEqualCanonicalizing(['tfd-perfil-a', 'tfd-perfil-b']);

        actingAsViaAuthApi($this->actor)
            ->putJson(route('users.roles.update', $targetUser), [
                ['id' => $roleB->id],
            ])
            ->assertOk();

        expect($targetUser->fresh()->roles->pluck('name')->all())
            ->toBe(['tfd-perfil-b']);
    });

    it('retorna 400 quando ocorre erro no UserService', function () {
        $targetUser = createTestUser(['module_id' => $this->tfdModule->id]);
        $this->trackedUserIds[] = $targetUser->id;

        actingAsViaAuthApi($this->actor);

        $this->partialMock(UserService::class, function ($mock) {
            $mock->shouldReceive('lockUser')
                ->once()
                ->andReturn(response()->json(['message' => 'Erro ao alternar trava'], 400));
        });

        $this->patchJson(route('users.lock', $targetUser))
            ->assertStatus(400)
            ->assertJson(['message' => 'Erro ao alternar trava']);
    });
});