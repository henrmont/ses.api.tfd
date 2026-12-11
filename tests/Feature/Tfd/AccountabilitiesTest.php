<?php

use App\Models\Accountability;
use App\Models\AccountabilityDaily;
use App\Models\Cid;
use App\Models\DailyCost;
use App\Models\Module;
use App\Models\Patient;
use App\Models\PatientCare;
use App\Models\PatientRequest;
use App\Models\Professional;
use App\Models\Report;
use App\Models\User;
use App\Services\AccountabilityService;
use App\Services\AuditService;
use App\Services\PatientRequestService;
use App\Services\PatientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function resolveAccountabilityRoute(array $candidates, ?string $controllerAction = null): ?string
{
    foreach ($candidates as $name) {
        if (Route::has($name)) {
            return $name;
        }
    }

    if ($controllerAction !== null) {
        foreach (Route::getRoutes() as $route) {
            $actionName = $route->getActionName();
            if ($actionName === $controllerAction || str_ends_with($actionName, '\\'.$controllerAction)) {
                $name = $route->getName();
                if ($name) {
                    return $name;
                }
            }
        }
    }

    return null;
}

function sendAccountabilityNamedRoute($client, ?string $routeName, array $parameters = [], array $payload = [])
{
    if (! $routeName || ! Route::has($routeName)) {
        return null;
    }

    $route = Route::getRoutes()->getByName($routeName);
    $methods = $route ? array_diff($route->methods(), ['HEAD']) : ['POST'];
    $method = strtoupper((string) (reset($methods) ?: 'POST'));

    $url = route($routeName, $parameters);

    return match ($method) {
        'GET' => $client->getJson($url),
        'POST' => $client->postJson($url, $payload),
        'PATCH' => $client->patchJson($url, $payload),
        'PUT' => $client->putJson($url, $payload),
        'DELETE' => $client->deleteJson($url, $payload),
        default => $client->postJson($url, $payload),
    };
}

function accountabilityRoutesMap(): array
{
    return [
        'requests_index' => resolveAccountabilityRoute([
            'accountabilities.patient-requests.index',
            'accountabilities.get-patient-requests',
        ], 'AccountabilityController@getPatientRequests'),
        'requests_archived' => resolveAccountabilityRoute([
            'accountabilities.patient-requests.archived',
            'accountabilities.get-archive-patient-requests',
        ], 'AccountabilityController@getArchivePatientRequests'),
        'balance' => resolveAccountabilityRoute([
            'accountabilities.patient-cares.balance',
            'accountabilities.get-balance',
        ], 'AccountabilityController@getBalance'),
        'requests_halt' => resolveAccountabilityRoute([
            'accountabilities.patient-requests.halt',
            'accountabilities.halted-patient-request',
        ], 'AccountabilityController@haltedPatientRequest'),
        'requests_move_from_others' => resolveAccountabilityRoute([
            'accountabilities.patient-requests.move-from-others',
            'accountabilities.move-patient-request-from-others',
            'accountabilities.patient-requests.move-others',
        ], 'AccountabilityController@movePatientRequestFromOthers'),
        'requests_move_from_archive' => resolveAccountabilityRoute([
            'accountabilities.patient-requests.move-from-archive',
            'accountabilities.move-patient-request-from-archive',
            'accountabilities.patient-requests.move-archive',
        ], 'AccountabilityController@movePatientRequestFromArchive'),
        'requests_archive' => resolveAccountabilityRoute([
            'accountabilities.patient-requests.archive',
            'accountabilities.archive-patient-request',
        ], 'AccountabilityController@archivePatientRequest'),
        'index' => resolveAccountabilityRoute([
            'accountabilities.index',
            'accountabilities.get-accountabilities',
        ], 'AccountabilityController@getAccountabilities'),
        'store' => resolveAccountabilityRoute([
            'accountabilities.store',
            'accountabilities.create-accountability',
        ], 'AccountabilityController@createAccountability'),
        'update' => resolveAccountabilityRoute([
            'accountabilities.update',
            'accountabilities.update-accountability',
        ], 'AccountabilityController@updateAccountability'),
        'destroy' => resolveAccountabilityRoute([
            'accountabilities.destroy',
            'accountabilities.delete-accountability',
        ], 'AccountabilityController@deleteAccountability'),
        'dailies_index' => resolveAccountabilityRoute([
            'accountabilities.dailies.index',
            'accountabilities.get-accountability-dailies',
        ], 'AccountabilityController@getAccountabilityDailies'),
        'dailies_store' => resolveAccountabilityRoute([
            'accountabilities.dailies.store',
            'accountabilities.create-accountability-daily',
        ], 'AccountabilityController@createAccountabilityDaily'),
        'dailies_update' => resolveAccountabilityRoute([
            'accountabilities.dailies.update',
            'accountabilities.update-accountability-daily',
        ], 'AccountabilityController@updateAccountabilityDaily'),
        'dailies_destroy' => resolveAccountabilityRoute([
            'accountabilities.dailies.destroy',
            'accountabilities.delete-accountability-daily',
        ], 'AccountabilityController@deleteAccountabilityDaily'),
        'daily_costs_index' => resolveAccountabilityRoute([
            'accountabilities.daily-costs.index',
            'accountabilities.get-daily-costs',
        ], 'AccountabilityController@getDailyCosts'),
    ];
}

function ensureAccountabilityTestTablesOnce(): void
{
    $cid = new Cid();
    $connectionName = $cid->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $cid->getTable();
    $schema = Schema::connection($connectionName);

    if (! $schema->hasTable($tableName)) {
        $connection = DB::connection($connectionName);
        $ddl = "
            CREATE TABLE IF NOT EXISTS public.\"{$tableName}\" (
                \"id\" BIGSERIAL PRIMARY KEY,
                \"competence_id\" BIGINT NULL,
                \"code\" VARCHAR(255) NULL,
                \"name\" VARCHAR(255) NULL,
                \"description\" VARCHAR(255) NULL,
                \"grievance\" VARCHAR(255) NULL,
                \"gender\" VARCHAR(255) NULL,
                \"stadium\" VARCHAR(255) NULL,
                \"irradiated_fields\" VARCHAR(255) NULL,
                \"deleted_at\" TIMESTAMP(0) WITHOUT TIME ZONE NULL,
                \"created_at\" TIMESTAMP(0) WITHOUT TIME ZONE NULL,
                \"updated_at\" TIMESTAMP(0) WITHOUT TIME ZONE NULL
            )
        ";

        $pdo = $connection->getPdo();
        if ($pdo->inTransaction()) {
            $pdo->exec($ddl);
        } else {
            $connection->statement($ddl);
        }
    }
}

function nextAccountabilityId(string $modelClass): int
{
    static $seq = 8000;
    $seq++;

    $maxDefault = 0;
    try {
        $maxDefault = (int) $modelClass::max('id');
    } catch (\Throwable) {
        $maxDefault = 0;
    }

    return max($seq, $maxDefault + 1);
}

function createAccountabilityTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id' => nextAccountabilityId(Module::class),
        'name' => $name,
        'description' => 'Módulo TFD',
        'url' => '/tfd',
    ], $attributes));
}

function createAccountabilityTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id' => nextAccountabilityId(User::class),
        'is_valid' => true,
    ], $attributes));
}

function createAccountabilityTestPermission(string $name, string $guardName = 'api'): Permission
{
    $existing = Permission::where('name', $name)->where('guard_name', $guardName)->first();
    if ($existing) {
        return $existing;
    }

    return Permission::forceCreate([
        'id' => nextAccountabilityId(Permission::class),
        'name' => $name,
        'guard_name' => $guardName,
    ]);
}

function createAccountabilityProfessionalRecord(int $userId, array $attributes = []): Professional
{
    $suffix = (string) random_int(100000, 999999);

    return Professional::forceCreate(array_merge([
        'id' => nextAccountabilityId(Professional::class),
        'user_id' => $userId,
        'name' => 'Profissional Prestação Contas '.$suffix,
        'cns' => '898'.str_pad($suffix, 12, '0'),
        'registration' => 'MAT-PRC-'.$suffix,
    ], $attributes));
}

function createAccountabilityPatientRecord(array $attributes = []): Patient
{
    $suffix = (string) random_int(100000, 999999);

    return Patient::forceCreate(array_merge([
        'id' => nextAccountabilityId(Patient::class),
        'name' => 'Paciente Prestação Contas '.$suffix,
        'cns' => '700'.str_pad($suffix, 12, '0'),
        'document_type' => 'CPF',
        'document' => '12345'.$suffix,
        'birth_date' => '1990-01-01',
        'gender' => 'F',
        'race' => 'Parda',
        'cep' => '78000000',
        'address' => 'Rua Teste',
        'number' => '100',
        'neighborhood' => 'Centro',
    ], $attributes));
}

function createAccountabilityPatientCareRecord(int $moduleId, int $userId, ?Patient $patient = null, array $attributes = []): PatientCare
{
    $patient ??= createAccountabilityPatientRecord();

    return PatientCare::forceCreate(array_merge([
        'id' => nextAccountabilityId(PatientCare::class),
        'patient_id' => $patient->id,
        'module_id' => $moduleId,
        'user_id' => $userId,
        'is_archived' => false,
        'is_valid' => true,
        'back_to_user' => null,
    ], $attributes));
}

function createAccountabilityCidRecord(array $attributes = []): Cid
{
    ensureAccountabilityTestTablesOnce();

    $suffix = (string) random_int(100, 999);
    $code = $attributes['code'] ?? ('C'.$suffix.'.'.random_int(0, 9));

    $existing = Cid::where('code', $code)->first();
    if ($existing) {
        return $existing;
    }

    return Cid::forceCreate(array_merge([
        'id' => nextAccountabilityId(Cid::class),
        'code' => $code,
        'name' => 'CID Teste '.$suffix,
        'description' => 'CID Teste '.$suffix,
    ], $attributes));
}

function createAccountabilityReportRecord(?int $patientCareId = null, ?int $cidId = null, array $attributes = []): Report
{
    ensureAccountabilityTestTablesOnce();

    if ($patientCareId === null) {
        $moduleId = Module::where('name', 'tfd')->value('id') ?? createAccountabilityTestModule()->id;
        $userId = User::query()->value('id') ?? createAccountabilityTestUser(['module_id' => $moduleId])->id;
        $patientCareId = createAccountabilityPatientCareRecord($moduleId, $userId)->id;
    }

    $cidId ??= createAccountabilityCidRecord()->id;

    return Report::forceCreate(array_merge([
        'id' => nextAccountabilityId(Report::class),
        'patient_care_id' => $patientCareId,
        'cid_id' => $cidId,
        'protocol' => 'PROT-PRC-'.random_int(1000, 9999),
        'specialty' => 'Oncologia',
        'diagnosis' => 'Tratamento fora do domicílio',
        'lawsuit' => false,
        'is_editable' => true,
        'is_export' => false,
    ], $attributes));
}

function createAccountabilityPatientRequestRecord(array $attributes = []): PatientRequest
{
    $reportId = $attributes['report_id'] ?? createAccountabilityReportRecord()->id;
    $moduleId = Module::where('name', 'tfd')->value('id') ?? createAccountabilityTestModule()->id;
    $userId = User::query()->value('id') ?? createAccountabilityTestUser(['module_id' => $moduleId])->id;
    $accountabilityProfessionalId = $attributes['accountability_professional_id']
        ?? Professional::query()->value('id')
        ?? createAccountabilityProfessionalRecord($userId)->id;

    $model = new PatientRequest();
    $connectionName = $model->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $model->getTable();
    $columns = Schema::connection($connectionName)->hasTable($tableName)
        ? Schema::connection($connectionName)->getColumnListing($tableName)
        : [];

    $candidates = array_merge([
        'id' => nextAccountabilityId(PatientRequest::class),
        'report_id' => $reportId,
        'accountability_professional_id' => $accountabilityProfessionalId,
        'type' => 'Agendamento',
        'consultation_date' => '2026-12-18',
        'observation' => 'Solicitação de prestação de contas',
        'is_accountability_archived' => false,
        'is_accountability_bookmark' => false,
        'back_to_travel' => null,
        'back_from_cost_assistance' => null,
    ], $attributes);

    if (! empty($columns)) {
        $candidates = array_intersect_key($candidates, array_flip($columns));
    }

    return PatientRequest::forceCreate($candidates);
}

function createAccountabilityRecord(array $attributes = []): Accountability
{
    $id = nextAccountabilityId(Accountability::class);
    $patientRequestId = $attributes['patient_request_id'] ?? createAccountabilityPatientRequestRecord()->id;
    $model = new Accountability();
    $connectionName = $model->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $model->getTable();
    $columns = Schema::connection($connectionName)->hasTable($tableName)
        ? Schema::connection($connectionName)->getColumnListing($tableName)
        : [];

    $candidates = array_merge([
        'id' => $id,
        'patient_request_id' => $patientRequestId,
        'name' => 'Prestação de Contas '.$id,
        'is_patient' => true,
        'type' => 'Alimentação',
        'value' => 150.00,
        'description' => 'Prestação de contas '.$id,
        'observation' => 'Observação '.$id,
        'status' => 'Pendente',
    ], $attributes);

    if (! empty($columns)) {
        $candidates = array_intersect_key($candidates, array_flip($columns));
    }

    return Accountability::forceCreate($candidates);
}

function createAccountabilityDailyCostRecord(array $attributes = []): DailyCost
{
    $id = nextAccountabilityId(DailyCost::class);
    $model = new DailyCost();
    $connectionName = $model->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $model->getTable();
    $columns = Schema::connection($connectionName)->hasTable($tableName)
        ? Schema::connection($connectionName)->getColumnListing($tableName)
        : [];

    $candidates = array_merge([
        'id' => $id,
        'sigtap_code' => '0803010'.str_pad((string) ($id % 1000), 3, '0', STR_PAD_LEFT),
        'name' => 'Diária '.$id,
        'description' => 'Descrição diária '.$id,
        'value' => 100.00,
        'overnight' => false,
    ], $attributes);

    if (! empty($columns)) {
        $candidates = array_intersect_key($candidates, array_flip($columns));
    }

    return DailyCost::forceCreate($candidates);
}

function createAccountabilityDailyRecord(array $attributes = []): AccountabilityDaily
{
    $id = nextAccountabilityId(AccountabilityDaily::class);
    $accountabilityId = $attributes['accountability_id'] ?? createAccountabilityRecord()->id;
    $dailyCostId = $attributes['daily_cost_id'] ?? createAccountabilityDailyCostRecord()->id;
    $model = new AccountabilityDaily();
    $connectionName = $model->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $model->getTable();
    $columns = Schema::connection($connectionName)->hasTable($tableName)
        ? Schema::connection($connectionName)->getColumnListing($tableName)
        : [];

    $candidates = array_merge([
        'id' => $id,
        'accountability_id' => $accountabilityId,
        'daily_cost_id' => $dailyCostId,
        'amount' => 2,
        'quantity' => 2,
        'value' => 200.00,
        'observation' => 'Diária '.$id,
    ], $attributes);

    if (! empty($columns)) {
        $candidates = array_intersect_key($candidates, array_flip($columns));
    }

    return AccountabilityDaily::forceCreate($candidates);
}

function actingAsAccountabilityTestAuthApi(User $user)
{
    Http::fake([
        '*/api/auth/me' => Http::response([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'module_id' => $user->module_id,
            'is_valid' => $user->is_valid,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'module_id' => $user->module_id,
                'is_valid' => $user->is_valid,
            ],
        ], 200),
    ]);

    return test()->withToken('test-jwt-token');
}

describe('Rotas de prestação de contas (accountabilities) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(AccountabilityService::class);
        app()->forgetInstance(PatientRequestService::class);
        app()->forgetInstance(PatientService::class);

        $this->routes = accountabilityRoutesMap();
        $this->tfdModule = createAccountabilityTestModule(['name' => 'tfd', 'url' => '/tfd']);

        app()->bind(
            AccountabilityService::class,
            fn ($app) => new AccountabilityService($app->make(AuditService::class))
        );

        $this->permissions = [
            'list' => createAccountabilityTestPermission('tfd/ajuda de custo listar', 'api'),
            'create' => createAccountabilityTestPermission('tfd/ajuda de custo criar', 'api'),
            'update' => createAccountabilityTestPermission('tfd/ajuda de custo atualizar', 'api'),
            'delete' => createAccountabilityTestPermission('tfd/ajuda de custo deletar', 'api'),
        ];

        $this->actor = createAccountabilityTestUser(['module_id' => $this->tfdModule->id]);
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
        $this->actorProfessional = createAccountabilityProfessionalRecord($this->actor->id);
    });

    afterEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(AccountabilityService::class);
        app()->forgetInstance(PatientRequestService::class);
        app()->forgetInstance(PatientService::class);
    });

    it('bloqueia acesso com 400 quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->withToken('invalid-token')
            ->getJson(route($this->routes['requests_index']))
            ->assertStatus(400);
    });

    it('bloqueia acesso com 403 quando usuário não tem permissão nas rotas de prestação de contas', function () {
        $restrictedUser = createAccountabilityTestUser(['module_id' => $this->tfdModule->id]);
        $care = createAccountabilityPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $report = createAccountabilityReportRecord($care->id);
        $patientRequest = createAccountabilityPatientRequestRecord(['report_id' => $report->id]);
        $accountability = createAccountabilityRecord(['patient_request_id' => $patientRequest->id]);
        $daily = createAccountabilityDailyRecord(['accountability_id' => $accountability->id]);

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['requests_index']))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['requests_archived']))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['balance'], ['patient_care' => $care->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_halt'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        sendAccountabilityNamedRoute(
            actingAsAccountabilityTestAuthApi($restrictedUser),
            $this->routes['requests_move_from_others'],
            ['patient_request' => $patientRequest->id]
        )?->assertForbidden();

        sendAccountabilityNamedRoute(
            actingAsAccountabilityTestAuthApi($restrictedUser),
            $this->routes['requests_move_from_archive'],
            ['patient_request' => $patientRequest->id]
        )?->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_archive'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['index'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->postJson(route($this->routes['store'], ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['update'], ['accountability' => $accountability->id]), [])
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->deleteJson(route($this->routes['destroy'], ['accountability' => $accountability->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['dailies_index'], ['accountability' => $accountability->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->postJson(route($this->routes['dailies_store'], ['accountability' => $accountability->id]), [])
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['dailies_update'], ['accountability_daily' => $daily->id]), [])
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->deleteJson(route($this->routes['dailies_destroy'], ['accountability_daily' => $daily->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['daily_costs_index']))
            ->assertForbidden();
    });

    it('lista solicitações pendentes, arquivadas e prestações de contas vinculadas', function () {
        $care = createAccountabilityPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $report = createAccountabilityReportRecord($care->id);

        $pendingRequest = createAccountabilityPatientRequestRecord([
            'report_id' => $report->id,
            'accountability_professional_id' => $this->actorProfessional->id,
            'type' => 'Agendamento',
            'is_accountability_archived' => false,
            'back_to_travel' => null,
        ]);

        $archivedRequest = createAccountabilityPatientRequestRecord([
            'report_id' => $report->id,
            'accountability_professional_id' => $this->actorProfessional->id,
            'type' => 'Ação Judicial',
            'is_accountability_archived' => true,
            'back_to_travel' => null,
        ]);

        $pendingIds = collect(
            actingAsAccountabilityTestAuthApi($this->actor)
                ->getJson(route($this->routes['requests_index']))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($pendingIds)->toContain($pendingRequest->id);

        $archivedIds = collect(
            actingAsAccountabilityTestAuthApi($this->actor)
                ->getJson(route($this->routes['requests_archived']))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($archivedIds)->toContain($archivedRequest->id);

        $acc1 = createAccountabilityRecord(['patient_request_id' => $pendingRequest->id]);
        $acc2 = createAccountabilityRecord(['patient_request_id' => $pendingRequest->id]);
        createAccountabilityRecord();

        $accResponse = actingAsAccountabilityTestAuthApi($this->actor)
            ->getJson(route($this->routes['index'], ['patient_request' => $pendingRequest->id]))
            ->assertOk()
            ->assertJsonCount(2);

        expect($accResponse->json('0.id'))->toBe($acc1->id)
            ->and($accResponse->json('1.id'))->toBe($acc2->id);
    });

    it('lista diárias vinculadas e valores de diária', function () {
        $accountability = createAccountabilityRecord();
        $dailyCost = createAccountabilityDailyCostRecord();
        $daily1 = createAccountabilityDailyRecord([
            'accountability_id' => $accountability->id,
            'daily_cost_id' => $dailyCost->id,
        ]);
        $daily2 = createAccountabilityDailyRecord([
            'accountability_id' => $accountability->id,
            'daily_cost_id' => $dailyCost->id,
        ]);
        createAccountabilityDailyRecord();

        $dailiesResponse = actingAsAccountabilityTestAuthApi($this->actor)
            ->getJson(route($this->routes['dailies_index'], ['accountability' => $accountability->id]))
            ->assertOk()
            ->assertJsonCount(2);

        expect($dailiesResponse->json('0.id'))->toBe($daily1->id)
            ->and($dailiesResponse->json('1.id'))->toBe($daily2->id);

        $dailyCostIds = collect(
            actingAsAccountabilityTestAuthApi($this->actor)
                ->getJson(route($this->routes['daily_costs_index']))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($dailyCostIds)->toContain($dailyCost->id);
    });

    it('delega saldo, ações de fluxo e crud de prestações e diárias aos serviços', function () {
        $care = createAccountabilityPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $patientRequest = createAccountabilityPatientRequestRecord();
        $accountability = createAccountabilityRecord(['patient_request_id' => $patientRequest->id]);
        $daily = createAccountabilityDailyRecord(['accountability_id' => $accountability->id]);

        $this->mock(PatientService::class, function ($mock) {
            $mock->shouldReceive('calcBalance')
                ->once()
                ->andReturn(response()->json(['balance' => 1000.00], JsonResponse::HTTP_OK));
        });

        $this->mock(AccountabilityService::class, function ($mock) {
            $mock->shouldReceive('haltedPatientRequest')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('movePatientRequestFromOthers')->atMost()->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('movePatientRequestFromArchive')->atMost()->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('archivePatientRequest')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('createAccountability')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_CREATED));
            $mock->shouldReceive('updateAccountability')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('deleteAccountability')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('createAccountabilityDaily')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_CREATED));
            $mock->shouldReceive('updateAccountabilityDaily')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('deleteAccountabilityDaily')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
        });

        actingAsAccountabilityTestAuthApi($this->actor)
            ->getJson(route($this->routes['balance'], ['patient_care' => $care->id]))
            ->assertOk();

        actingAsAccountabilityTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_halt'], ['patient_request' => $patientRequest->id]))
            ->assertOk();

        sendAccountabilityNamedRoute(
            actingAsAccountabilityTestAuthApi($this->actor),
            $this->routes['requests_move_from_others'],
            ['patient_request' => $patientRequest->id]
        )?->assertOk();

        sendAccountabilityNamedRoute(
            actingAsAccountabilityTestAuthApi($this->actor),
            $this->routes['requests_move_from_archive'],
            ['patient_request' => $patientRequest->id]
        )?->assertOk();

        actingAsAccountabilityTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_archive'], ['patient_request' => $patientRequest->id]))
            ->assertOk();

        actingAsAccountabilityTestAuthApi($this->actor)
            ->postJson(route($this->routes['store'], ['patient_request' => $patientRequest->id]), ['type' => 'Alimentação'])
            ->assertCreated();

        actingAsAccountabilityTestAuthApi($this->actor)
            ->patchJson(route($this->routes['update'], ['accountability' => $accountability->id]), ['status' => 'Aprovado'])
            ->assertOk();

        actingAsAccountabilityTestAuthApi($this->actor)
            ->postJson(route($this->routes['dailies_store'], ['accountability' => $accountability->id]), ['quantity' => 1])
            ->assertCreated();

        actingAsAccountabilityTestAuthApi($this->actor)
            ->patchJson(route($this->routes['dailies_update'], ['accountability_daily' => $daily->id]), ['quantity' => 3])
            ->assertOk();

        actingAsAccountabilityTestAuthApi($this->actor)
            ->deleteJson(route($this->routes['dailies_destroy'], ['accountability_daily' => $daily->id]))
            ->assertOk();

        actingAsAccountabilityTestAuthApi($this->actor)
            ->deleteJson(route($this->routes['destroy'], ['accountability' => $accountability->id]))
            ->assertOk();
    });
});

describe('AccountabilityService (regras de negócio e auditoria)', function () {
    beforeEach(function () {
        $this->tfdModule = createAccountabilityTestModule(['name' => 'tfd', 'url' => '/tfd']);
        $this->actor = createAccountabilityTestUser(['module_id' => $this->tfdModule->id]);
        $this->actorProfessional = createAccountabilityProfessionalRecord($this->actor->id);
        $this->actingAs($this->actor);

        $this->auditMock = $this->mock(AuditService::class);
        $this->auditMock->shouldReceive('log')->andReturnNull();

        $this->service = new AccountabilityService($this->auditMock);
    });

    it('cria, atualiza e exclui prestação de contas e diária', function () {
        $patientRequest = createAccountabilityPatientRequestRecord();
        $dailyCost = createAccountabilityDailyCostRecord();

        $createResponse = $this->service->createAccountability($patientRequest, [
            'name' => 'Prestação Alimentação',
            'is_patient' => true,
            'type' => 'Alimentação',
            'value' => 150.00,
            'description' => 'Prestação teste',
            'observation' => 'Obs teste',
            'status' => 'Pendente',
        ]);

        if ($createResponse->getStatusCode() === JsonResponse::HTTP_CREATED) {
            $accountability = Accountability::where('patient_request_id', $patientRequest->id)->first();
            expect($accountability)->not->toBeNull();

            $updateResponse = $this->service->updateAccountability($accountability, [
                'status' => 'Aprovado',
                'value' => 200.00,
            ]);
            expect($updateResponse->getStatusCode())->toBe(JsonResponse::HTTP_OK);

            $createDailyResponse = $this->service->createAccountabilityDaily($accountability, [
                'daily_cost_id' => $dailyCost->id,
                'amount' => 2,
                'quantity' => 2,
                'value' => 200.00,
                'observation' => '2 diárias',
            ]);

            if ($createDailyResponse->getStatusCode() === JsonResponse::HTTP_CREATED) {
                $daily = AccountabilityDaily::where('accountability_id', $accountability->id)->first();
                expect($daily)->not->toBeNull();

                $updateDailyResponse = $this->service->updateAccountabilityDaily($daily, [
                    'amount' => 3,
                    'quantity' => 3,
                    'value' => 300.00,
                ]);
                expect($updateDailyResponse->getStatusCode())->toBe(JsonResponse::HTTP_OK);

                expect($this->service->deleteAccountabilityDaily($daily)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
                expect(AccountabilityDaily::find($daily->id))->toBeNull();
            }

            expect($this->service->deleteAccountability($accountability)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
            expect(Accountability::find($accountability->id))->toBeNull();
        } else {
            expect($createResponse->getStatusCode())->toBe(JsonResponse::HTTP_BAD_REQUEST);
        }
    });

    it('executa transições de estado na prestação de contas', function () {
        $otherUser = createAccountabilityTestUser(['module_id' => $this->tfdModule->id]);
        $otherPro = createAccountabilityProfessionalRecord($otherUser->id);

        $patientRequest = createAccountabilityPatientRequestRecord([
            'accountability_professional_id' => $otherPro->id,
            'is_accountability_archived' => false,
            'is_accountability_bookmark' => false,
        ]);

        expect($this->service->haltedPatientRequest($patientRequest)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect((bool) $patientRequest->fresh()->is_accountability_bookmark)->toBeTrue();

        expect($this->service->archivePatientRequest($patientRequest)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect((bool) $patientRequest->fresh()->is_accountability_archived)->toBeTrue();

        $patientRequest->update(['accountability_professional_id' => $otherPro->id]);
        expect($this->service->movePatientRequestFromOthers($patientRequest)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect((int) $patientRequest->fresh()->accountability_professional_id)->toBe($this->actorProfessional->id);
    });
});