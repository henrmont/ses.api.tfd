<?php

use App\Models\BudgetAllocation;
use App\Models\DailyCost;
use App\Models\Module;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function syncSettingAuthSequence(string $table): void
{
    try {
        DB::connection('auth')->statement(
            "SELECT setval(pg_get_serial_sequence('{$table}', 'id'), GREATEST(COALESCE((SELECT MAX(id) FROM {$table}), 1), 1), true)"
        );
    } catch (\Throwable) {
    }
}

function nextSettingTestModelId(string $modelClass): int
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

function createSettingTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id'          => nextSettingTestModelId(Module::class),
        'name'        => $name,
        'description' => 'Módulo TFD',
        'url'         => '/tfd',
    ], $attributes));
}

function createSettingTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id'       => nextSettingTestModelId(User::class),
        'is_valid' => true,
    ], $attributes));
}

function createSettingTestPermission(string $name, string $guardName = 'api'): Permission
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

    $id = $authRow ? (int) $authRow->id : nextSettingTestModelId(Permission::class);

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
            syncSettingAuthSequence('permissions');
        } catch (\Throwable) {
        }
    }

    return $permission;
}

function createSettingDailyCost(array $attributes = []): DailyCost
{
    $suffix = uniqid();

    return DailyCost::forceCreate(array_merge([
        'id'          => nextSettingTestModelId(DailyCost::class),
        'name'        => 'Diária ' . $suffix,
        'sigtap_code' => '0803010100',
        'overnight'   => false,
        'value'       => 150.00,
    ], $attributes));
}

function createSettingBudgetAllocation(array $attributes = []): BudgetAllocation
{
    return BudgetAllocation::forceCreate(array_merge([
        'id'                    => nextSettingTestModelId(BudgetAllocation::class),
        'program'               => 'Programa TFD Teste',
        'active_project'        => '2001',
        'nature_of_expenditure' => '339030',
        'source'                => '15001002',
    ], $attributes));
}

function cleanupSettingTestArtifacts(
    array $userIds = [],
    array $dailyCostIds = [],
    array $budgetAllocationIds = [],
    array $moduleIds = []
): void {
    if (!empty($dailyCostIds)) {
        DailyCost::whereIn('id', $dailyCostIds)->delete();
    }

    if (!empty($budgetAllocationIds)) {
        BudgetAllocation::whereIn('id', $budgetAllocationIds)->delete();
    }

    if (!empty($userIds)) {
        try {
            DB::connection('auth')->table('model_has_roles')->whereIn('model_id', $userIds)->delete();
            DB::connection('auth')->table('model_has_permissions')->whereIn('model_id', $userIds)->delete();
        } catch (\Throwable) {
        }
        User::whereIn('id', $userIds)->delete();
    }

    if (!empty($moduleIds)) {
        Module::whereIn('id', $moduleIds)->delete();
    }
}

function actingAsSettingTestAuthApi(User $user)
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

describe('Rotas de configurações (settings) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        syncSettingAuthSequence('permissions');

        $this->trackedUserIds = [];
        $this->trackedDailyCostIds = [];
        $this->trackedBudgetAllocationIds = [];
        $this->trackedModuleIds = [];

        $this->tfdModule = createSettingTestModule(['name' => 'tfd', 'url' => '/tfd']);
        $this->trackedModuleIds[] = $this->tfdModule->id;

        $this->permissions = [
            'list'   => createSettingTestPermission('tfd/configuração listar', 'api'),
            'update' => createSettingTestPermission('tfd/configuração atualizar', 'api'),
        ];

        $this->actor = createSettingTestUser([
            'module_id' => $this->tfdModule->id,
        ]);
        $this->trackedUserIds[] = $this->actor->id;

        $this->actor->givePermissionTo([
            $this->permissions['list']->name,
            $this->permissions['update']->name,
        ]);
    });

    afterEach(function () {
        cleanupSettingTestArtifacts(
            $this->trackedUserIds,
            $this->trackedDailyCostIds,
            $this->trackedBudgetAllocationIds,
            $this->trackedModuleIds
        );
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });

    it('bloqueia acesso quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response([
                'message' => 'Unauthenticated.',
            ], 401),
        ]);

        $dailyCost = createSettingDailyCost();
        $budgetAllocation = createSettingBudgetAllocation();
        $this->trackedDailyCostIds[] = $dailyCost->id;
        $this->trackedBudgetAllocationIds[] = $budgetAllocation->id;

        $this->withToken('invalid-token')
            ->getJson(route('settings.daily-costs.index'))
            ->assertStatus(400);

        $this->withToken('invalid-token')
            ->patchJson(route('settings.daily-costs.update', $dailyCost), ['value' => 200])
            ->assertStatus(400);

        $this->withToken('invalid-token')
            ->getJson(route('settings.budget-allocation.index'))
            ->assertStatus(400);

        $this->withToken('invalid-token')
            ->patchJson(route('settings.budget-allocation.update', $budgetAllocation), [
                'program'               => 'Prog',
                'active_project'        => 'Proj',
                'nature_of_expenditure' => 'Nat',
                'source'                => 'Fonte',
            ])
            ->assertStatus(400);
    });

    it('bloqueia acesso com 403 quando usuário não tem as permissões necessárias', function () {
        $restrictedUser = createSettingTestUser();
        $dailyCost = createSettingDailyCost();
        $budgetAllocation = createSettingBudgetAllocation();

        $this->trackedUserIds[] = $restrictedUser->id;
        $this->trackedDailyCostIds[] = $dailyCost->id;
        $this->trackedBudgetAllocationIds[] = $budgetAllocation->id;

        actingAsSettingTestAuthApi($restrictedUser)
            ->getJson(route('settings.daily-costs.index'))
            ->assertForbidden();

        actingAsSettingTestAuthApi($restrictedUser)
            ->patchJson(route('settings.daily-costs.update', $dailyCost), ['value' => 220.50])
            ->assertForbidden();

        actingAsSettingTestAuthApi($restrictedUser)
            ->getJson(route('settings.budget-allocation.index'))
            ->assertForbidden();

        actingAsSettingTestAuthApi($restrictedUser)
            ->patchJson(route('settings.budget-allocation.update', $budgetAllocation), [
                'program'               => 'Novo Programa',
                'active_project'        => '2002',
                'nature_of_expenditure' => '339039',
                'source'                => '16000000',
            ])
            ->assertForbidden();
    });

    it('lista os custos de diárias ordenados por id', function () {
        $costA = createSettingDailyCost(['value' => 300.00]);
        $costB = createSettingDailyCost(['value' => 120.00]);
        $this->trackedDailyCostIds[] = $costA->id;
        $this->trackedDailyCostIds[] = $costB->id;

        [$lowerIdCost, $higherIdCost] = $costA->id < $costB->id
            ? [$costA, $costB]
            : [$costB, $costA];

        $response = actingAsSettingTestAuthApi($this->actor)
            ->getJson(route('settings.daily-costs.index'))
            ->assertOk();

        $ids = collect($response->json())->pluck('id')->all();
        $lowerIndex = array_search($lowerIdCost->id, $ids, true);
        $higherIndex = array_search($higherIdCost->id, $ids, true);

        expect($lowerIndex)->not->toBeFalse();
        expect($higherIndex)->not->toBeFalse();
        expect($lowerIndex)->toBeLessThan($higherIndex);
    });

    it('valida payload ao atualizar custo de diária', function () {
        $dailyCost = createSettingDailyCost(['value' => 150.00]);
        $this->trackedDailyCostIds[] = $dailyCost->id;

        actingAsSettingTestAuthApi($this->actor)
            ->patchJson(route('settings.daily-costs.update', $dailyCost), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value']);

        actingAsSettingTestAuthApi($this->actor)
            ->patchJson(route('settings.daily-costs.update', $dailyCost), ['value' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value']);

        actingAsSettingTestAuthApi($this->actor)
            ->patchJson(route('settings.daily-costs.update', $dailyCost), ['value' => 'abc'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value']);
    });

    it('atualiza o valor de um custo de diária com sucesso', function () {
        $dailyCost = createSettingDailyCost(['value' => 150.00]);
        $this->trackedDailyCostIds[] = $dailyCost->id;

        actingAsSettingTestAuthApi($this->actor)
            ->patchJson(route('settings.daily-costs.update', $dailyCost), [
                'value' => 275.50,
            ])
            ->assertOk()
            ->assertJson([
                'message' => 'Diária atualizada com sucesso.',
            ]);

        expect((float) $dailyCost->fresh()->value)->toBe(275.50);
    });

    it('retorna a alocação orçamentária vigente', function () {
        $allocation = createSettingBudgetAllocation([
            'program'               => 'Assistência TFD',
            'active_project'        => '4501',
            'nature_of_expenditure' => '339030',
            'source'                => '15001002',
        ]);
        $this->trackedBudgetAllocationIds[] = $allocation->id;

        $response = actingAsSettingTestAuthApi($this->actor)
            ->getJson(route('settings.budget-allocation.index'))
            ->assertOk();

        expect($response->json('program'))->toBe('Assistência TFD');
        expect($response->json('active_project'))->toBe('4501');
        expect($response->json('nature_of_expenditure'))->toBe('339030');
        expect($response->json('source'))->toBe('15001002');
        expect($response->json('id'))->not->toBeNull();
    });

    it('valida payload obrigatório ao atualizar alocação orçamentária', function () {
        $allocation = createSettingBudgetAllocation();
        $this->trackedBudgetAllocationIds[] = $allocation->id;

        actingAsSettingTestAuthApi($this->actor)
            ->patchJson(route('settings.budget-allocation.update', $allocation), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'program',
                'active_project',
                'nature_of_expenditure',
                'source',
            ]);
    });

    it('atualiza os dados da alocação orçamentária com sucesso', function () {
        $allocation = createSettingBudgetAllocation([
            'program'               => 'Programa Antigo',
            'active_project'        => '1000',
            'nature_of_expenditure' => '339014',
            'source'                => '15000000',
        ]);
        $this->trackedBudgetAllocationIds[] = $allocation->id;

        $payload = [
            'program'               => 'Programa TFD Atualizado',
            'active_project'        => '2045',
            'nature_of_expenditure' => '339030',
            'source'                => '16001002',
        ];

        actingAsSettingTestAuthApi($this->actor)
            ->patchJson(route('settings.budget-allocation.update', $allocation), $payload)
            ->assertOk()
            ->assertJson([
                'message' => 'Alocação orçamentária atualizada com sucesso.',
            ]);

        $fresh = $allocation->fresh();
        expect($fresh->program)->toBe($payload['program']);
        expect($fresh->active_project)->toBe($payload['active_project']);
        expect($fresh->nature_of_expenditure)->toBe($payload['nature_of_expenditure']);
        expect($fresh->source)->toBe($payload['source']);
    });
});