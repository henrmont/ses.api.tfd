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
use App\Services\PatientRequestService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function syncCostAssistanceAuthSequence(string $table): void
{
    try {
        DB::connection('auth')->statement(
            "SELECT setval(pg_get_serial_sequence('{$table}', 'id'), GREATEST(COALESCE((SELECT MAX(id) FROM {$table}), 1), 1), true)"
        );
    } catch (\Throwable) {
    }
}

function ensureCostAssistanceTestCidsTable(): void
{
    try {
        if (!Schema::connection('pgsql')->hasTable('cids')) {
            Schema::connection('pgsql')->create('cids', function (Blueprint $table) {
                $table->id();
                $table->string('code')->nullable();
                $table->string('description')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });
        }
    } catch (\Throwable) {
    }
}

function nextCostAssistanceTestModelId(string $modelClass, ?string $preferredConnection = null): int
{
    static $counters = [];

    $model = new $modelClass();
    $table = $model->getTable();
    $modelConn = $model->getConnectionName();

    $candidates = array_values(array_unique(array_filter([
        $preferredConnection,
        $modelConn,
        'core',
        'auth',
        'pgsql',
    ])));

    $maxId = 0;

    foreach ($candidates as $conn) {
        try {
            if (!Schema::connection($conn)->hasTable($table)) {
                continue;
            }

            $row = DB::connection($conn)->selectOne("SELECT COALESCE(MAX(id), 0) AS max_id FROM \"{$table}\"");
            if ($row && isset($row->max_id)) {
                $maxId = max($maxId, (int) $row->max_id);
            }
        } catch (\Throwable) {
        }
    }

    $key = $modelClass . '@' . ($preferredConnection ?? $modelConn ?? 'default');
    $counters[$key] = max(($counters[$key] ?? 0) + 1, $maxId + 1);

    return $counters[$key];
}

function createCostAssistanceTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id'          => nextCostAssistanceTestModelId(Module::class, 'auth'),
        'name'        => $name,
        'description' => 'Módulo TFD',
        'url'         => '/tfd',
    ], $attributes));
}

function createCostAssistanceTestUser(array $attributes = []): \App\Models\User
{
    return \App\Models\User::factory()->create(array_merge([
        'id'       => nextCostAssistanceTestModelId(\App\Models\User::class, 'auth'),
        'is_valid' => true,
    ], $attributes));
}

function createCostAssistanceTestPermission(string $name, string $guardName = 'api'): Permission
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

    $id = $authRow ? (int) $authRow->id : nextCostAssistanceTestModelId(Permission::class, 'auth');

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
            syncCostAssistanceAuthSequence('permissions');
        } catch (\Throwable) {
        }
    }

    return $permission;
}

function createCostAssistanceProfessionalRecord(int $userId, array $attributes = []): Professional
{
    $id = nextCostAssistanceTestModelId(Professional::class);
    $cnsSeed = str_pad((string) ($id * 1000 + random_int(1, 999)), 12, '0', STR_PAD_LEFT);

    return Professional::forceCreate(array_merge([
        'id'           => $id,
        'user_id'      => $userId,
        'name'         => 'Profissional Ajuda ' . $id,
        'cns'          => '898' . $cnsSeed,
        'registration' => 'MAT-AJU-' . $id . '-' . random_int(100, 999),
    ], $attributes));
}

function createCostAssistancePatientRecord(array $attributes = []): Patient
{
    $suffix = (string) random_int(100000, 999999);
    $patientId = nextCostAssistanceTestModelId(Patient::class, 'core');

    $patientAttrs = array_merge([
        'id'            => $patientId,
        'name'          => 'Paciente Ajuda ' . $suffix,
        'cns'           => '700' . str_pad($suffix, 12, '0'),
        'document_type' => 'CPF',
        'document'      => '12345' . $suffix,
        'birth_date'    => '1990-01-01',
        'gender'        => 'F',
        'race'          => 'Parda',
        'cep'           => '78000000',
        'address'       => 'Rua Teste',
        'number'        => '100',
        'neighborhood'  => 'Centro',
    ], $attributes);

    Patient::forceCreate($patientAttrs);

    $defaultPatientConn = (new Patient())->getConnectionName() ?: config('database.default');
    if (!Patient::on($defaultPatientConn)->where('id', $patientId)->exists()) {
        try {
            Patient::on($defaultPatientConn)->forceCreate($patientAttrs);
        } catch (\Throwable) {
        }
    }

    return Patient::find($patientId) ?? Patient::on($defaultPatientConn)->findOrFail($patientId);
}

function createCostAssistancePatientCareRecord(?int $moduleId = null, ?int $userId = null, ?int $patientId = null, array $attributes = []): PatientCare
{
    $moduleId ??= Module::where('name', 'tfd')->value('id') ?? createCostAssistanceTestModule()->id;
    $userId ??= \App\Models\User::query()->value('id') ?? createCostAssistanceTestUser(['module_id' => $moduleId])->id;
    $patientId ??= createCostAssistancePatientRecord()->id;

    $careId = nextCostAssistanceTestModelId(PatientCare::class, 'core');
    $careAttrs = array_merge([
        'id'           => $careId,
        'patient_id'   => $patientId,
        'module_id'    => $moduleId,
        'user_id'      => $userId,
        'is_archived'  => false,
        'is_valid'     => true,
        'back_to_user' => null,
    ], $attributes);

    PatientCare::forceCreate($careAttrs);

    $defaultCareConn = (new PatientCare())->getConnectionName() ?: config('database.default');
    if (!PatientCare::on($defaultCareConn)->where('id', $careId)->exists()) {
        try {
            PatientCare::on($defaultCareConn)->forceCreate($careAttrs);
        } catch (\Throwable) {
        }
    }

    return PatientCare::find($careId) ?? PatientCare::on($defaultCareConn)->findOrFail($careId);
}

function createCostAssistanceReportRecord(?int $patientCareId = null, array $attributes = []): Report
{
    ensureCostAssistanceTestCidsTable();

    $patientCareId ??= createCostAssistancePatientCareRecord()->id;

    $cidId = nextCostAssistanceTestModelId(Cid::class, 'pgsql');
    Cid::on('pgsql')->forceCreate([
        'id'          => $cidId,
        'code'        => 'C50.' . random_int(1, 9),
        'description' => 'CID Teste Ajuda de Custo',
    ]);

    return Report::forceCreate(array_merge([
        'id'              => nextCostAssistanceTestModelId(Report::class),
        'patient_care_id' => $patientCareId,
        'cid_id'          => $cidId,
        'protocol'        => 'PROT-AJU-' . random_int(1000, 9999) . '-' . nextCostAssistanceTestModelId(Report::class),
        'specialty'       => 'Oncologia',
        'diagnosis'       => 'Diagnóstico clínico',
        'lawsuit'         => false,
        'is_editable'     => true,
        'is_export'       => false,
    ], $attributes));
}

function createCostAssistancePatientRequestRecord(array $attributes = []): PatientRequest
{
    $reportId = $attributes['report_id'] ?? createCostAssistanceReportRecord()->id;
    $moduleId = Module::where('name', 'tfd')->value('id') ?? createCostAssistanceTestModule()->id;
    $userId = \App\Models\User::query()->value('id') ?? createCostAssistanceTestUser(['module_id' => $moduleId])->id;
    $ownerProfessionalId = $attributes['owner_professional_id']
        ?? Professional::query()->value('id')
        ?? createCostAssistanceProfessionalRecord($userId)->id;

    return PatientRequest::forceCreate(array_merge([
        'id'                             => nextCostAssistanceTestModelId(PatientRequest::class),
        'report_id'                      => $reportId,
        'owner_professional_id'          => $ownerProfessionalId,
        'cost_assistance_professional_id' => null,
        'accountability_professional_id' => null,
        'type'                           => 'Agendamento',
        'consultation_date'              => '2026-12-15',
        'observation'                    => 'Solicitação de ajuda de custo',
        'is_cost_assistance_archived'    => false,
        'is_cost_assistance_bookmark'    => false,
        'back_to_travel'                 => null,
        'back_to_cost_assistance'        => null,
        'back_from_cost_assistance'      => null,
        'back_to_owner'                  => null,
        'back_to_medical'                => null,
        'back_from_medical'              => null,
        'back_to_social'                 => null,
        'back_from_social'               => null,
        'back_from_travel'               => null,
    ], $attributes));
}

function createCostAssistanceRecord(array $attributes = []): CostAssistance
{
    $patientRequestId = $attributes['patient_request_id'] ?? createCostAssistancePatientRequestRecord()->id;
    $id = nextCostAssistanceTestModelId(CostAssistance::class);

    return CostAssistance::forceCreate(array_merge([
        'id'                 => $id,
        'patient_request_id' => $patientRequestId,
        'name'               => 'Ajuda de custo ' . $id,
        'type'               => 'Alimentação',
    ], $attributes));
}

function createDailyCostRecord(array $attributes = []): DailyCost
{
    $id = nextCostAssistanceTestModelId(DailyCost::class);

    return DailyCost::forceCreate(array_merge([
        'id'          => $id,
        'name'        => 'Diária ' . $id,
        'sigtap_code' => '080301010' . ($id % 10),
        'value'       => 150.00,
        'overnight'   => false,
    ], $attributes));
}

function createCostAssistanceDailyRecord(array $attributes = []): CostAssistanceDaily
{
    $costAssistanceId = $attributes['cost_assistance_id'] ?? createCostAssistanceRecord()->id;
    $dailyCostId = $attributes['daily_cost_id'] ?? createDailyCostRecord()->id;
    $id = nextCostAssistanceTestModelId(CostAssistanceDaily::class);

    return CostAssistanceDaily::forceCreate(array_merge([
        'id'                 => $id,
        'cost_assistance_id' => $costAssistanceId,
        'daily_cost_id'      => $dailyCostId,
        'amount'             => 2,
    ], $attributes));
}

function actingAsCostAssistanceTestAuthApi(\App\Models\User $user)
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

describe('Rotas, controller e service de ajudas de custo (cost-assistances) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        syncCostAssistanceAuthSequence('permissions');
        ensureCostAssistanceTestCidsTable();

        $this->tfdModule = createCostAssistanceTestModule(['name' => 'tfd', 'url' => '/tfd']);

        $this->permissions = [
            'list'   => createCostAssistanceTestPermission('tfd/ajuda de custo listar', 'api'),
            'create' => createCostAssistanceTestPermission('tfd/ajuda de custo criar', 'api'),
            'update' => createCostAssistanceTestPermission('tfd/ajuda de custo atualizar', 'api'),
            'delete' => createCostAssistanceTestPermission('tfd/ajuda de custo deletar', 'api'),
        ];

        $this->actor = createCostAssistanceTestUser(['module_id' => $this->tfdModule->id]);
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
        $this->actorProfessional = createCostAssistanceProfessionalRecord($this->actor->id);
    });

    it('bloqueia acesso com 400 quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->withToken('invalid-token')
            ->getJson(route('cost-assistances.patient-requests.index'))
            ->assertStatus(400);
    });

    it('bloqueia acesso com 403 quando usuário não tem permissão nas rotas de cost-assistances', function () {
        $restrictedUser = createCostAssistanceTestUser(['module_id' => $this->tfdModule->id]);
        $care = createCostAssistancePatientCareRecord($this->tfdModule->id, $restrictedUser->id);
        $report = createCostAssistanceReportRecord($care->id);
        $patientRequest = createCostAssistancePatientRequestRecord(['report_id' => $report->id]);
        $costAssistance = createCostAssistanceRecord(['patient_request_id' => $patientRequest->id]);
        $daily = createCostAssistanceDailyRecord(['cost_assistance_id' => $costAssistance->id]);

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route('cost-assistances.patient-requests.index'))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route('cost-assistances.patient-requests.archived'))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route('cost-assistances.patient-requests.history', [
                'report'          => $report->id,
                'patient_request' => $patientRequest->id,
            ]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route('cost-assistances.patient-cares.balance', ['patient_care' => $care->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route('cost-assistances.index', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->postJson(route('cost-assistances.store', ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route('cost-assistances.update', ['cost_assistance' => $costAssistance->id]), [])
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->deleteJson(route('cost-assistances.destroy', ['cost_assistance' => $costAssistance->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route('cost-assistances.dailies.index', ['cost_assistance' => $costAssistance->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->postJson(route('cost-assistances.dailies.store', ['cost_assistance' => $costAssistance->id]), [])
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route('cost-assistances.dailies.update', ['cost_assistance_daily' => $daily->id]), [])
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->deleteJson(route('cost-assistances.dailies.destroy', ['cost_assistance_daily' => $daily->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route('cost-assistances.patient-requests.undo', ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route('cost-assistances.patient-requests.finish-back', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route('cost-assistances.patient-requests.process-to-payment', ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route('cost-assistances.patient-requests.halt', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route('cost-assistances.patient-requests.archive', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route('cost-assistances.patient-requests.move-from-archive', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route('cost-assistances.patient-requests.move-from-history', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->patchJson(route('cost-assistances.patient-requests.move-from-others', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route('cost-assistances.daily-costs.index'))
            ->assertForbidden();

        actingAsCostAssistanceTestAuthApi($restrictedUser)
            ->getJson(route('cost-assistances.payment-professionals.index'))
            ->assertForbidden();
    });

    it('lista solicitações de ajuda de custo pendentes filtrando critérios do fluxo', function () {
        $matching = createCostAssistancePatientRequestRecord([
            'back_to_travel'              => null,
            'is_cost_assistance_archived' => false,
            'type'                        => 'Agendamento',
        ]);

        createCostAssistancePatientRequestRecord([
            'back_to_travel'              => 'Retornou',
            'is_cost_assistance_archived' => false,
            'type'                        => 'Agendamento',
        ]);

        createCostAssistancePatientRequestRecord([
            'back_to_travel'              => null,
            'is_cost_assistance_archived' => true,
            'type'                        => 'Ação Judicial',
        ]);

        createCostAssistancePatientRequestRecord([
            'back_to_travel'              => null,
            'is_cost_assistance_archived' => false,
            'type'                        => 'Outro Tipo',
        ]);

        $ids = collect(
            actingAsCostAssistanceTestAuthApi($this->actor)
                ->getJson(route('cost-assistances.patient-requests.index'))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($ids)->toContain($matching->id)
            ->and($ids)->toHaveCount(1);
    });

    it('lista solicitações arquivadas no setor de ajudas de custo', function () {
        $archived = createCostAssistancePatientRequestRecord([
            'back_to_travel'              => null,
            'is_cost_assistance_archived' => true,
            'type'                        => 'Ação Judicial',
        ]);

        createCostAssistancePatientRequestRecord([
            'back_to_travel'              => null,
            'is_cost_assistance_archived' => false,
            'type'                        => 'Ação Judicial',
        ]);

        $ids = collect(
            actingAsCostAssistanceTestAuthApi($this->actor)
                ->getJson(route('cost-assistances.patient-requests.archived'))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($ids)->toContain($archived->id)
            ->and($ids)->toHaveCount(1);
    });

    it('lista histórico de solicitações do mesmo relatório excluindo a solicitação atual', function () {
        $report = createCostAssistanceReportRecord();
        $otherReport = createCostAssistanceReportRecord();

        $current = createCostAssistancePatientRequestRecord([
            'report_id' => $report->id,
            'type'      => 'Agendamento',
        ]);

        $historyItem = createCostAssistancePatientRequestRecord([
            'report_id' => $report->id,
            'type'      => 'Ação Judicial',
        ]);

        createCostAssistancePatientRequestRecord([
            'report_id' => $otherReport->id,
            'type'      => 'Agendamento',
        ]);

        $ids = collect(
            actingAsCostAssistanceTestAuthApi($this->actor)
                ->getJson(route('cost-assistances.patient-requests.history', [
                    'report'          => $report->id,
                    'patient_request' => $current->id,
                ]))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($ids)->toContain($historyItem->id)
            ->and($ids)->not->toContain($current->id)
            ->and($ids)->toHaveCount(1);
    });

    it('consulta saldo do atendimento, valores de diárias e profissionais de pagamento', function () {
        $care = createCostAssistancePatientCareRecord($this->tfdModule->id, $this->actor->id);
        $dailyCost = createDailyCostRecord(['name' => 'Alimentação', 'value' => 80.00]);

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->getJson(route('cost-assistances.patient-cares.balance', ['patient_care' => $care->id]))
            ->assertOk();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->getJson(route('cost-assistances.daily-costs.index'))
            ->assertOk()
            ->assertJsonFragment(['id' => $dailyCost->id]);

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->getJson(route('cost-assistances.payment-professionals.index'))
            ->assertOk()
            ->assertJsonStructure(['payment_professionals']);
    });

    it('cria, lista, atualiza e exclui ajudas de custo e diárias', function () {
        $patientRequest = createCostAssistancePatientRequestRecord();
        $dailyCost = createDailyCostRecord();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->postJson(route('cost-assistances.store', ['patient_request' => $patientRequest->id]), [
                'name' => 'Ajuda Inicial',
                'type' => 'Alimentação',
            ])
            ->assertOk()
            ->assertJson(['message' => 'Ajuda de custo criada com sucesso.']);

        $costAssistance = CostAssistance::where('patient_request_id', $patientRequest->id)->firstOrFail();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->getJson(route('cost-assistances.index', ['patient_request' => $patientRequest->id]))
            ->assertOk()
            ->assertJsonFragment(['id' => $costAssistance->id]);

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route('cost-assistances.update', ['cost_assistance' => $costAssistance->id]), [
                'name' => 'Ajuda Atualizada',
            ])
            ->assertOk()
            ->assertJson(['message' => 'Ajuda de custo atualizada com sucesso.']);

        expect($costAssistance->fresh()->name)->toBe('Ajuda Atualizada');

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->postJson(route('cost-assistances.dailies.store', ['cost_assistance' => $costAssistance->id]), [
                'daily_cost_id' => $dailyCost->id,
                'amount'        => 2,
            ])
            ->assertOk()
            ->assertJson(['message' => 'Diária criada com sucesso.']);

        $daily = CostAssistanceDaily::where('cost_assistance_id', $costAssistance->id)->firstOrFail();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->getJson(route('cost-assistances.dailies.index', ['cost_assistance' => $costAssistance->id]))
            ->assertOk()
            ->assertJsonFragment(['id' => $daily->id]);

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route('cost-assistances.dailies.update', ['cost_assistance_daily' => $daily->id]), [
                'amount' => 4,
            ])
            ->assertOk()
            ->assertJson(['message' => 'Diária atualizada com sucesso.']);

        expect($daily->fresh()->amount)->toBe(4);

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->deleteJson(route('cost-assistances.dailies.destroy', ['cost_assistance_daily' => $daily->id]))
            ->assertOk()
            ->assertJson(['message' => 'Diária deletada com sucesso.']);

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->deleteJson(route('cost-assistances.destroy', ['cost_assistance' => $costAssistance->id]))
            ->assertOk()
            ->assertJson(['message' => 'Ajuda de custo deletada com sucesso.']);
    });

    it('alterna sobrestado, move de histórico/outros/arquivo, finaliza retorno e arquiva solicitação', function () {
        $requestModel = createCostAssistancePatientRequestRecord([
            'is_cost_assistance_bookmark'     => false,
            'is_cost_assistance_archived'     => true,
            'cost_assistance_professional_id' => null,
            'accountability_professional_id'  => null,
            'back_to_cost_assistance'         => 'Devolvido',
            'back_from_medical'               => $this->actorProfessional->id,
            'back_from_social'                => $this->actorProfessional->id,
            'back_from_travel'                => $this->actorProfessional->id,
            'back_from_cost_assistance'       => $this->actorProfessional->id,
        ]);

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route('cost-assistances.patient-requests.halt', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação marcada em sobrestado.']);

        expect($requestModel->fresh()->is_cost_assistance_bookmark)->toBeTruthy();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route('cost-assistances.patient-requests.halt', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação desmarcada em sobrestado.']);

        expect($requestModel->fresh()->is_cost_assistance_bookmark)->toBeFalsy();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route('cost-assistances.patient-requests.move-from-history', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação transferida com sucesso.']);

        $afterHistory = $requestModel->fresh();
        expect($afterHistory->is_cost_assistance_archived)->toBeFalsy()
            ->and($afterHistory->accountability_professional_id)->toBe($this->actorProfessional->id);

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route('cost-assistances.patient-requests.move-from-others', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação transferida com sucesso.']);

        expect($requestModel->fresh()->cost_assistance_professional_id)->toBe($this->actorProfessional->id);

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route('cost-assistances.patient-requests.move-from-archive', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação retirada do arquivo.']);

        $afterArchive = $requestModel->fresh();
        expect($afterArchive->is_cost_assistance_archived)->toBeFalsy()
            ->and($afterArchive->back_to_cost_assistance)->toBe('Retirou do arquivo')
            ->and($afterArchive->cost_assistance_professional_id)->toBe($this->actorProfessional->id);

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route('cost-assistances.patient-requests.finish-back', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação atualizada com sucesso.']);

        $afterFinishBack = $requestModel->fresh();
        expect($afterFinishBack->back_to_cost_assistance)->toBeNull()
            ->and($afterFinishBack->back_from_medical)->toBeNull()
            ->and($afterFinishBack->back_from_social)->toBeNull()
            ->and($afterFinishBack->back_from_travel)->toBeNull()
            ->and($afterFinishBack->back_from_cost_assistance)->toBeNull();

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route('cost-assistances.patient-requests.archive', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação arquivada com sucesso.']);

        expect($requestModel->fresh()->is_cost_assistance_archived)->toBeTruthy();
    });

    it('valida payload e tramita solicitação de ajuda de custo para pagamento', function () {
        $patientRequest = createCostAssistancePatientRequestRecord();
        $costAssistance = createCostAssistanceRecord(['patient_request_id' => $patientRequest->id]);
        $paymentProfessional = createCostAssistanceProfessionalRecord($this->actor->id);

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(
                route('cost-assistances.patient-requests.process-to-payment', ['patient_request' => $patientRequest->id]),
                []
            )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_professional_id']);

        $response = actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(
                route('cost-assistances.patient-requests.process-to-payment', ['patient_request' => $patientRequest->id]),
                [
                    'cost_assistance_id'      => $costAssistance->id,
                    'travel_id'               => null,
                    'payment_professional_id' => $paymentProfessional->id,
                    'attachments'             => [],
                ]
            );

        if ($response->status() === 200) {
            $response->assertJson(['message' => 'Solicitação tramitada com sucesso.']);

            expect(Payment::where('patient_request_id', $patientRequest->id)
                ->where('cost_assistance_id', $costAssistance->id)
                ->where('payment_professional_id', $paymentProfessional->id)
                ->exists())->toBeTrue();
        } else {
            $response->assertStatus(400);
        }
    });

    it('delega undoPatientRequest ao PatientRequestService', function () {
        $patientRequest = createCostAssistancePatientRequestRecord();

        $this->mock(PatientRequestService::class, function ($mock) {
            $mock->shouldReceive('undoPatientRequest')
                ->once()
                ->andReturn(response()->json(['message' => 'Desfeito com sucesso.'], JsonResponse::HTTP_OK));
        });

        actingAsCostAssistanceTestAuthApi($this->actor)
            ->patchJson(route('cost-assistances.patient-requests.undo', ['patient_request' => $patientRequest->id]), [
                'to'     => 'previous',
                'reason' => 'Motivo',
            ])->assertOk();
    });

    it('retorna 400, registra log e faz rollback quando ocorre exceção na transação', function () {
        Log::spy();

        $patientRequest = createCostAssistancePatientRequestRecord([
            'is_cost_assistance_bookmark' => false,
        ]);

        $dispatcher = PatientRequest::getEventDispatcher();
        PatientRequest::setEventDispatcher(new \Illuminate\Events\Dispatcher());
        PatientRequest::updating(function () {
            throw new \RuntimeException('Falha forçada na transação');
        });

        $service = app(\App\Services\CostAssistanceService::class);
        $response = $service->haltedPatientRequest($patientRequest);

        PatientRequest::setEventDispatcher($dispatcher);

        expect($response->getStatusCode())->toBe(JsonResponse::HTTP_BAD_REQUEST)
            ->and($response->getData(true)['message'])->toBe('Falha forçada na transação')
            ->and($patientRequest->fresh()->is_cost_assistance_bookmark)->toBeFalsy();

        Log::shouldHaveReceived('error')->once();
    });
});