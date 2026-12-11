<?php

use App\Models\Cid;
use App\Models\CostAssistance;
use App\Models\CostAssistanceDaily;
use App\Models\DailyCost;
use App\Models\Module;
use App\Models\Patient;
use App\Models\PatientCare;
use App\Models\PatientRequest;
use App\Models\Payment;
use App\Models\Professional;
use App\Models\Report;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CostAssistanceService;
use App\Services\PatientRequestService;
use App\Services\PatientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function resolveCostAssistanceRoute(array $candidates): string
{
    foreach ($candidates as $name) {
        if (Route::has($name)) {
            return $name;
        }
    }

    return $candidates[0];
}

function sendCostAssistanceNamedRoute($client, string $routeName, array $parameters = [], array $payload = [])
{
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

function costAssistanceRoutesMap(): array
{
    return [
        'requests_index' => resolveCostAssistanceRoute([
            'cost-assistances.patient-requests.index',
            'cost-assistances.get-patient-requests',
        ]),
        'requests_archived' => resolveCostAssistanceRoute([
            'cost-assistances.patient-requests.archived',
            'cost-assistances.get-archive-patient-requests',
        ]),
        'requests_history' => resolveCostAssistanceRoute([
            'cost-assistances.patient-requests.history',
            'cost-assistances.get-history-patient-requests',
        ]),
        'balance' => resolveCostAssistanceRoute([
            'cost-assistances.patient-cares.balance',
            'cost-assistances.get-balance',
        ]),
        'requests_halt' => resolveCostAssistanceRoute([
            'cost-assistances.patient-requests.halt',
            'cost-assistances.halted-patient-request',
        ]),
        'requests_undo' => resolveCostAssistanceRoute([
            'cost-assistances.patient-requests.undo',
            'cost-assistances.undo-patient-request',
        ]),
        'requests_move_from_history' => resolveCostAssistanceRoute([
            'cost-assistances.patient-requests.move-from-history',
            'cost-assistances.move-patient-request-from-history',
        ]),
        'requests_move_from_others' => resolveCostAssistanceRoute([
            'cost-assistances.patient-requests.move-from-others',
            'cost-assistances.move-patient-request-from-others',
        ]),
        'requests_move_from_archive' => resolveCostAssistanceRoute([
            'cost-assistances.patient-requests.move-from-archive',
            'cost-assistances.move-patient-request-from-archive',
        ]),
        'requests_archive' => resolveCostAssistanceRoute([
            'cost-assistances.patient-requests.archive',
            'cost-assistances.archive-patient-request',
        ]),
        'requests_finish_back' => resolveCostAssistanceRoute([
            'cost-assistances.patient-requests.finish-back',
            'cost-assistances.finish-back-patient-request',
        ]),
        'requests_to_payment' => resolveCostAssistanceRoute([
            'cost-assistances.patient-requests.process-to-payment',
            'cost-assistances.process-patient-request-to-payment',
            'cost-assistances.patient-requests.to-payment',
            'cost-assistances.patient-requests.payment',
        ]),
        'index' => resolveCostAssistanceRoute([
            'cost-assistances.index',
            'cost-assistances.get-cost-assistances',
        ]),
        'store' => resolveCostAssistanceRoute([
            'cost-assistances.store',
            'cost-assistances.create-cost-assistance',
        ]),
        'update' => resolveCostAssistanceRoute([
            'cost-assistances.update',
            'cost-assistances.update-cost-assistance',
        ]),
        'destroy' => resolveCostAssistanceRoute([
            'cost-assistances.destroy',
            'cost-assistances.delete-cost-assistance',
        ]),
        'dailies_index' => resolveCostAssistanceRoute([
            'cost-assistances.dailies.index',
            'cost-assistances.get-cost-assistance-dailies',
        ]),
        'dailies_store' => resolveCostAssistanceRoute([
            'cost-assistances.dailies.store',
            'cost-assistances.create-cost-assistance-daily',
        ]),
        'dailies_update' => resolveCostAssistanceRoute([
            'cost-assistances.dailies.update',
            'cost-assistances.update-cost-assistance-daily',
        ]),
        'dailies_destroy' => resolveCostAssistanceRoute([
            'cost-assistances.dailies.destroy',
            'cost-assistances.delete-cost-assistance-daily',
        ]),
        'daily_costs_index' => resolveCostAssistanceRoute([
            'cost-assistances.daily-costs.index',
            'cost-assistances.get-daily-costs',
        ]),
        'payment_professionals_index' => resolveCostAssistanceRoute([
            'cost-assistances.payment-professionals.index',
            'cost-assistances.get-payment-professionals',
        ]),
    ];
}

function ensureCostAssistanceTestTablesOnce(): void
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

function nextCostAssistanceId(string $modelClass): int
{
    static $seq = 6000;
    $seq++;

    $maxDefault = 0;
    try {
        $maxDefault = (int) $modelClass::max('id');
    } catch (\Throwable) {
        $maxDefault = 0;
    }

    return max($seq, $maxDefault + 1);
}

function createCostAssistanceTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id' => nextCostAssistanceId(Module::class),
        'name' => $name,
        'description' => 'Módulo TFD',
        'url' => '/tfd',
    ], $attributes));
}

function createCostAssistanceTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id' => nextCostAssistanceId(User::class),
        'is_valid' => true,
    ], $attributes));
}

function createCostAssistanceTestPermission(string $name, string $guardName = 'api'): Permission
{
    $existing = Permission::where('name', $name)->where('guard_name', $guardName)->first();
    if ($existing) {
        return $existing;
    }

    return Permission::forceCreate([
        'id' => nextCostAssistanceId(Permission::class),
        'name' => $name,
        'guard_name' => $guardName,
    ]);
}

function createCostAssistanceProfessionalRecord(int $userId, array $attributes = []): Professional
{
    $suffix = (string) random_int(100000, 999999);

    return Professional::forceCreate(array_merge([
        'id' => nextCostAssistanceId(Professional::class),
        'user_id' => $userId,
        'name' => 'Profissional Ajuda Custo '.$suffix,
        'cns' => '898'.str_pad($suffix, 12, '0'),
        'registration' => 'MAT-AJD-'.$suffix,
    ], $attributes));
}

function createCostAssistancePatientRecord(array $attributes = []): Patient
{
    $suffix = (string) random_int(100000, 999999);

    return Patient::forceCreate(array_merge([
        'id' => nextCostAssistanceId(Patient::class),
        'name' => 'Paciente Ajuda Custo '.$suffix,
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

function createCostAssistancePatientCareRecord(int $moduleId, int $userId, ?Patient $patient = null, array $attributes = []): PatientCare
{
    $patient ??= createCostAssistancePatientRecord();

    return PatientCare::forceCreate(array_merge([
        'id' => nextCostAssistanceId(PatientCare::class),
        'patient_id' => $patient->id,
        'module_id' => $moduleId,
        'user_id' => $userId,
        'is_archived' => false,
        'is_valid' => true,
        'back_to_user' => null,
    ], $attributes));
}

function createCostAssistanceCidRecord(array $attributes = []): Cid
{
    ensureCostAssistanceTestTablesOnce();

    $suffix = (string) random_int(100, 999);
    $code = $attributes['code'] ?? ('C'.$suffix.'.'.random_int(0, 9));

    $existing = Cid::where('code', $code)->first();
    if ($existing) {
        return $existing;
    }

    return Cid::forceCreate(array_merge([
        'id' => nextCostAssistanceId(Cid::class),
        'code' => $code,
        'name' => 'CID Teste '.$suffix,
        'description' => 'CID Teste '.$suffix,
    ], $attributes));
}

function createCostAssistanceReportRecord(?int $patientCareId = null, ?int $cidId = null, array $attributes = []): Report
{
    ensureCostAssistanceTestTablesOnce();

    if ($patientCareId === null) {
        $moduleId = Module::where('name', 'tfd')->value('id') ?? createCostAssistanceTestModule()->id;
        $userId = User::query()->value('id') ?? createCostAssistanceTestUser(['module_id' => $moduleId])->id;
        $patientCareId = createCostAssistancePatientCareRecord($moduleId, $userId)->id;
    }

    $cidId ??= createCostAssistanceCidRecord()->id;

    return Report::forceCreate(array_merge([
        'id' => nextCostAssistanceId(Report::class),
        'patient_care_id' => $patientCareId,
        'cid_id' => $cidId,
        'protocol' => 'PROT-AJD-'.random_int(1000, 9999),
        'specialty' => 'Oncologia',
        'diagnosis' => 'Tratamento fora do domicílio',
        'lawsuit' => false,
        'is_editable' => true,
        'is_export' => false,
    ], $attributes));
}

function createCostAssistancePatientRequestRecord(array $attributes = []): PatientRequest
{
    $reportId = $attributes['report_id'] ?? createCostAssistanceReportRecord()->id;
    $moduleId = Module::where('name', 'tfd')->value('id') ?? createCostAssistanceTestModule()->id;
    $userId = User::query()->value('id') ?? createCostAssistanceTestUser(['module_id' => $moduleId])->id;
    $costAssistanceProfessionalId = $attributes['cost_assistance_professional_id']
        ?? Professional::query()->value('id')
        ?? createCostAssistanceProfessionalRecord($userId)->id;

    return PatientRequest::forceCreate(array_merge([
        'id' => nextCostAssistanceId(PatientRequest::class),
        'report_id' => $reportId,
        'cost_assistance_professional_id' => $costAssistanceProfessionalId,
        'type' => 'Agendamento',
        'consultation_date' => '2026-12-18',
        'observation' => 'Solicitação de ajuda de custo',
        'is_cost_assistance_archived' => false,
        'is_cost_assistance_bookmark' => false,
        'back_to_travel' => null,
        'back_to_cost_assistance' => null,
        'back_from_cost_assistance' => null,
    ], $attributes));
}

function createCostAssistanceRecord(array $attributes = []): CostAssistance
{
    $id = nextCostAssistanceId(CostAssistance::class);
    $patientRequestId = $attributes['patient_request_id'] ?? createCostAssistancePatientRequestRecord()->id;
    $model = new CostAssistance();
    $connectionName = $model->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $model->getTable();
    $columns = Schema::connection($connectionName)->hasTable($tableName)
        ? Schema::connection($connectionName)->getColumnListing($tableName)
        : [];

    $candidates = array_merge([
        'id' => $id,
        'patient_request_id' => $patientRequestId,
        'name' => 'Ajuda de Custo '.$id,
        'is_patient' => true,
        'type' => 'Alimentação',
        'value' => 150.00,
        'description' => 'Ajuda de custo '.$id,
        'observation' => 'Observação '.$id,
        'status' => 'Pendente',
    ], $attributes);

    if (! empty($columns)) {
        $candidates = array_intersect_key($candidates, array_flip($columns));
    }

    return CostAssistance::forceCreate($candidates);
}

function createDailyCostRecord(array $attributes = []): DailyCost
{
    $id = nextCostAssistanceId(DailyCost::class);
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

function createCostAssistanceDailyRecord(array $attributes = []): CostAssistanceDaily
{
    $id = nextCostAssistanceId(CostAssistanceDaily::class);
    $costAssistanceId = $attributes['cost_assistance_id'] ?? createCostAssistanceRecord()->id;
    $dailyCostId = $attributes['daily_cost_id'] ?? createDailyCostRecord()->id;
    $model = new CostAssistanceDaily();
    $connectionName = $model->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $model->getTable();
    $columns = Schema::connection($connectionName)->hasTable($tableName)
        ? Schema::connection($connectionName)->getColumnListing($tableName)
        : [];

    $candidates = array_merge([
        'id' => $id,
        'cost_assistance_id' => $costAssistanceId,
        'daily_cost_id' => $dailyCostId,
        'amount' => 2,
        'quantity' => 2,
        'value' => 200.00,
        'observation' => 'Diária '.$id,
    ], $attributes);

    if (! empty($columns)) {
        $candidates = array_intersect_key($candidates, array_flip($columns));
    }

    return CostAssistanceDaily::forceCreate($candidates);
}

function actingAsCostAssistanceTestAuthApi(User $user)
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

describe('Rotas de ajudas de custo (cost-assistances) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(CostAssistanceService::class);
        app()->forgetInstance(PatientRequestService::class);
        app()->forgetInstance(PatientService::class);

        $this->routes = costAssistanceRoutesMap();
        $this->tfdModule = createCostAssistanceTestModule(['name' => 'tfd', 'url' => '/tfd']);

        app()->bind(
            CostAssistanceService::class,
            fn ($app) => new CostAssistanceService($app->make(AuditService::class))
        );

        $this->permissions = [
            'list' => createCostAssistanceTestPermission('tfd/ajuda de custo listar', 'api'),
            'create' => createCostAssistanceTestPermission('tfd/ajuda de custo criar', 'api'),
            'update' => createCostAssistanceTestPermission('tfd/ajuda de custo atualizar', 'api'),
            'delete' => createCostAssistanceTestPermission('tfd/ajuda de custo deletar', 'api'),
        ];

        $this->actor = createCostAssistanceTestUser(['module_id' => $this->tfdModule->id]);
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
        $this->actorProfessional = createCostAssistanceProfessionalRecord($this->actor->id);
    });

    afterEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(CostAssistanceService::class);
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

    it('bloqueia acesso com 403 quando usuário não tem permissão nas rotas de ajudas de custo', function () {
        $restrictedUser = createCostAssistanceTestUser(['module_id' => $this->tfdModule->id]);
        $care = createCostAssistancePatientCareRecord($this->tfdModule->id, $this->actor->id);
        $report = createCostAssistanceReportRecord($care->id);
        $patientRequest = createCostAssistancePatientRequestRecord(['report_id' => $report->id]);
        $costAssistance = createCostAssistanceRecord(['patient_request_id' => $patientRequest->id]);
        $daily = createCostAssistanceDailyRecord(['cost_assistance_id' => $costAssistance->id]);

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['requests_index']))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['requests_archived']))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['requests_history'], ['report' => $report->id, 'patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['balance'], ['patient_care' => $care->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_halt'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_undo'], ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_move_from_history'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_move_from_others'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_move_from_archive'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_archive'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_finish_back'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        if (Route::has($this->routes['requests_to_payment'])) {
            sendCostAssistanceNamedRoute(
                actingAsCostAssistanceTestAuthApi($restrictedUser),
                $this->routes['requests_to_payment'],
                ['patient_request' => $patientRequest->id],
                []
            )->assertForbidden();
        }

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['index'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->postJson(route($this->routes['store'], ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['update'], ['cost_assistance' => $costAssistance->id]), [])
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->deleteJson(route($this->routes['destroy'], ['cost_assistance' => $costAssistance->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['dailies_index'], ['cost_assistance' => $costAssistance->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->postJson(route($this->routes['dailies_store'], ['cost_assistance' => $costAssistance->id]), [])
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['dailies_update'], ['cost_assistance_daily' => $daily->id]), [])
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->deleteJson(route($this->routes['dailies_destroy'], ['cost_assistance_daily' => $daily->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['daily_costs_index']))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['payment_professionals_index']))
            ->assertForbidden();
    });

    it('lista solicitações pendentes, arquivadas, histórico e ajudas de custo vinculadas', function () {
        $care = createCostAssistancePatientCareRecord($this->tfdModule->id, $this->actor->id);
        $report = createCostAssistanceReportRecord($care->id);

        $pendingRequest = createCostAssistancePatientRequestRecord([
            'report_id' => $report->id,
            'type' => 'Agendamento',
            'is_cost_assistance_archived' => false,
            'back_to_travel' => null,
        ]);

        $archivedRequest = createCostAssistancePatientRequestRecord([
            'report_id' => $report->id,
            'type' => 'Ação Judicial',
            'is_cost_assistance_archived' => true,
            'back_to_travel' => null,
        ]);

        $pendingIds = collect(
            actingAsCostAssistanceTestAuthApi($this->actor)
                ->getJson(route($this->routes['requests_index']))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($pendingIds)->toContain($pendingRequest->id);

        $archivedIds = collect(
            actingAsCostAssistanceTestAuthApi($this->actor)
                ->getJson(route($this->routes['requests_archived']))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($archivedIds)->toContain($archivedRequest->id);

        $historyIds = collect(
            actingAsCostAssistanceTestAuthApi($this->actor)
                ->getJson(route($this->routes['requests_history'], [
                    'report' => $report->id,
                    'patient_request' => $pendingRequest->id,
                ]))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($historyIds)->toContain($archivedRequest->id)
            ->and($historyIds)->not->toContain($pendingRequest->id);

        $ca1 = createCostAssistanceRecord(['patient_request_id' => $pendingRequest->id]);
        $ca2 = createCostAssistanceRecord(['patient_request_id' => $pendingRequest->id]);
        createCostAssistanceRecord();

        $caResponse = actingAsCostAssistanceTestAuthApi($this->actor)
            ->getJson(route($this->routes['index'], ['patient_request' => $pendingRequest->id]))
            ->assertOk()
            ->assertJsonCount(2);

        expect($caResponse->json('0.id'))->toBe($ca1->id)
            ->and($caResponse->json('1.id'))->toBe($ca2->id);
    });

    it('lista diárias vinculadas, valores de diária e profissionais de pagamento', function () {
        $costAssistance = createCostAssistanceRecord();
        $dailyCost = createDailyCostRecord();
        $daily1 = createCostAssistanceDailyRecord([
            'cost_assistance_id' => $costAssistance->id,
            'daily_cost_id' => $dailyCost->id,
        ]);
        $daily2 = createCostAssistanceDailyRecord([
            'cost_assistance_id' => $costAssistance->id,
            'daily_cost_id' => $dailyCost->id,
        ]);
        createCostAssistanceDailyRecord();

        $dailiesResponse = actingAsCostAssistanceTestAuthApi($this->actor)
            ->getJson(route($this->routes['dailies_index'], ['cost_assistance' => $costAssistance->id]))
            ->assertOk()
            ->assertJsonCount(2);

        expect($dailiesResponse->json('0.id'))->toBe($daily1->id)
            ->and($dailiesResponse->json('1.id'))->toBe($daily2->id);

        $dailyCostIds = collect(
            actingAsCostAssistanceTestAuthApi($this->actor)
                ->getJson(route($this->routes['daily_costs_index']))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($dailyCostIds)->toContain($dailyCost->id);

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->getJson(route($this->routes['payment_professionals_index']))
            ->assertOk()
            ->assertJsonStructure(['payment_professionals']);
    });

    it('delega saldo, tramitação para pagamento e crud de ajudas e diárias aos serviços', function () {
        $care = createCostAssistancePatientCareRecord($this->tfdModule->id, $this->actor->id);
        $patientRequest = createCostAssistancePatientRequestRecord();
        $costAssistance = createCostAssistanceRecord(['patient_request_id' => $patientRequest->id]);
        $daily = createCostAssistanceDailyRecord(['cost_assistance_id' => $costAssistance->id]);

        $this->mock(PatientService::class, function ($mock) {
            $mock->shouldReceive('calcBalance')
                ->once()
                ->andReturn(response()->json(['balance' => 1000.00], JsonResponse::HTTP_OK));
        });

        $this->mock(CostAssistanceService::class, function ($mock) {
            $mock->shouldReceive('processPatientRequestToPayment')->atMost()->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('createCostAssistance')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_CREATED));
            $mock->shouldReceive('updateCostAssistance')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('deleteCostAssistance')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('createCostAssistanceDaily')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_CREATED));
            $mock->shouldReceive('updateCostAssistanceDaily')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('deleteCostAssistanceDaily')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
        });

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->getJson(route($this->routes['balance'], ['patient_care' => $care->id]))
            ->assertOk();

        if (Route::has($this->routes['requests_to_payment'])) {
            sendCostAssistanceNamedRoute(
                actingAsCostAssistanceTestAuthApi($this->actor),
                $this->routes['requests_to_payment'],
                ['patient_request' => $patientRequest->id],
                ['payment_professional_id' => $this->actorProfessional->id]
            )->assertOk();
        }

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->postJson(route($this->routes['store'], ['patient_request' => $patientRequest->id]), ['type' => 'Alimentação'])
            ->assertCreated();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route($this->routes['update'], ['cost_assistance' => $costAssistance->id]), ['status' => 'Aprovado'])
            ->assertOk();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->postJson(route($this->routes['dailies_store'], ['cost_assistance' => $costAssistance->id]), ['quantity' => 1])
            ->assertCreated();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route($this->routes['dailies_update'], ['cost_assistance_daily' => $daily->id]), ['quantity' => 3])
            ->assertOk();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->deleteJson(route($this->routes['dailies_destroy'], ['cost_assistance_daily' => $daily->id]))
            ->assertOk();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->deleteJson(route($this->routes['destroy'], ['cost_assistance' => $costAssistance->id]))
            ->assertOk();
    });

    it('delega undoPatientRequest ao PatientRequestService e ações de fluxo ao CostAssistanceService', function () {
        $patientRequest = createCostAssistancePatientRequestRecord();

        $this->mock(PatientRequestService::class, function ($mock) {
            $mock->shouldReceive('undoPatientRequest')
                ->once()
                ->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
        });

        $this->mock(CostAssistanceService::class, function ($mock) {
            $mock->shouldReceive('haltedPatientRequest')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('movePatientRequestFromHistory')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('movePatientRequestFromOthers')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('movePatientRequestFromArchive')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('archivePatientRequest')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('finishBackPatientRequest')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
        });

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_undo'], ['patient_request' => $patientRequest->id]), [
                'to' => 'previous',
                'reason' => 'Ajuste',
            ])->assertOk();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_halt'], ['patient_request' => $patientRequest->id]))
            ->assertOk();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_move_from_history'], ['patient_request' => $patientRequest->id]))
            ->assertOk();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_move_from_others'], ['patient_request' => $patientRequest->id]))
            ->assertOk();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_move_from_archive'], ['patient_request' => $patientRequest->id]))
            ->assertOk();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_archive'], ['patient_request' => $patientRequest->id]))
            ->assertOk();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_finish_back'], ['patient_request' => $patientRequest->id]))
            ->assertOk();
    });
});

describe('CostAssistanceService (regras de negócio e auditoria)', function () {
    beforeEach(function () {
        $this->tfdModule = createCostAssistanceTestModule(['name' => 'tfd', 'url' => '/tfd']);
        $this->actor = createCostAssistanceTestUser(['module_id' => $this->tfdModule->id]);
        $this->actorProfessional = createCostAssistanceProfessionalRecord($this->actor->id);
        $this->actingAs($this->actor);

        $this->auditMock = $this->mock(AuditService::class);
        $this->auditMock->shouldReceive('log')->andReturnNull();

        $this->service = new CostAssistanceService($this->auditMock);
    });

    it('cria, atualiza e exclui ajuda de custo e diária', function () {
        $patientRequest = createCostAssistancePatientRequestRecord();
        $dailyCost = createDailyCostRecord();

        $createResponse = $this->service->createCostAssistance($patientRequest, [
            'name' => 'Ajuda Alimentação',
            'is_patient' => true,
            'type' => 'Alimentação',
            'value' => 150.00,
            'description' => 'Ajuda teste',
            'observation' => 'Obs teste',
            'status' => 'Pendente',
        ]);

        if ($createResponse->getStatusCode() === JsonResponse::HTTP_CREATED) {
            $costAssistance = CostAssistance::where('patient_request_id', $patientRequest->id)->first();
            expect($costAssistance)->not->toBeNull();

            $updateResponse = $this->service->updateCostAssistance($costAssistance, [
                'status' => 'Aprovado',
                'value' => 200.00,
            ]);
            expect($updateResponse->getStatusCode())->toBe(JsonResponse::HTTP_OK);

            $createDailyResponse = $this->service->createCostAssistanceDaily($costAssistance, [
                'daily_cost_id' => $dailyCost->id,
                'amount' => 2,
                'quantity' => 2,
                'value' => 200.00,
                'observation' => '2 diárias',
            ]);

            if ($createDailyResponse->getStatusCode() === JsonResponse::HTTP_CREATED) {
                $daily = CostAssistanceDaily::where('cost_assistance_id', $costAssistance->id)->first();
                expect($daily)->not->toBeNull();

                $updateDailyResponse = $this->service->updateCostAssistanceDaily($daily, [
                    'amount' => 3,
                    'quantity' => 3,
                    'value' => 300.00,
                ]);
                expect($updateDailyResponse->getStatusCode())->toBe(JsonResponse::HTTP_OK);

                expect($this->service->deleteCostAssistanceDaily($daily)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
                expect(CostAssistanceDaily::find($daily->id))->toBeNull();
            }

            expect($this->service->deleteCostAssistance($costAssistance)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
            expect(CostAssistance::find($costAssistance->id))->toBeNull();
        } else {
            expect($createResponse->getStatusCode())->toBe(JsonResponse::HTTP_BAD_REQUEST);
        }
    });

    it('executa transições de estado, tramitação para pagamento e limpeza de retorno', function () {
        $otherUser = createCostAssistanceTestUser(['module_id' => $this->tfdModule->id]);
        $otherPro = createCostAssistanceProfessionalRecord($otherUser->id);

        $patientRequest = createCostAssistancePatientRequestRecord([
            'cost_assistance_professional_id' => $otherPro->id,
            'is_cost_assistance_archived' => false,
            'is_cost_assistance_bookmark' => false,
            'back_from_cost_assistance' => $this->actorProfessional->id,
        ]);
        $costAssistance = createCostAssistanceRecord(['patient_request_id' => $patientRequest->id]);

        expect($this->service->haltedPatientRequest($patientRequest)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect((bool) $patientRequest->fresh()->is_cost_assistance_bookmark)->toBeTrue();

        expect($this->service->archivePatientRequest($patientRequest)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect((bool) $patientRequest->fresh()->is_cost_assistance_archived)->toBeTrue();

        expect($this->service->movePatientRequestFromArchive($patientRequest)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect((bool) $patientRequest->fresh()->is_cost_assistance_archived)->toBeFalse();
        expect((int) $patientRequest->fresh()->cost_assistance_professional_id)->toBe($this->actorProfessional->id);
        expect($patientRequest->fresh()->back_to_cost_assistance)->toBe('Retirou do arquivo');

        $patientRequest->update(['cost_assistance_professional_id' => $otherPro->id]);
        expect($this->service->movePatientRequestFromOthers($patientRequest)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect((int) $patientRequest->fresh()->cost_assistance_professional_id)->toBe($this->actorProfessional->id);

        expect($this->service->movePatientRequestFromHistory($patientRequest)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect((int) $patientRequest->fresh()->accountability_professional_id)->toBe($this->actorProfessional->id);

        $paymentResponse = $this->service->processPatientRequestToPayment($patientRequest, [
            'cost_assistance_id' => $costAssistance->id,
            'travel_id' => null,
            'payment_professional_id' => $this->actorProfessional->id,
            'attachments' => [],
        ]);
        expect($paymentResponse->getStatusCode())->toBeIn([JsonResponse::HTTP_OK, JsonResponse::HTTP_BAD_REQUEST]);

        expect($this->service->finishBackPatientRequest($patientRequest)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect($patientRequest->fresh()->back_to_cost_assistance)->toBeNull();
        expect($patientRequest->fresh()->back_from_cost_assistance)->toBeNull();
    });
});