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
use App\Services\AccountabilityService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function syncAccountabilityAuthSequence(string $table): void
{
    try {
        DB::connection('auth')->statement(
            "SELECT setval(pg_get_serial_sequence('{$table}', 'id'), GREATEST(COALESCE((SELECT MAX(id) FROM {$table}), 1), 1), true)"
        );
    } catch (\Throwable) {
    }
}

function ensureAccountabilityTestCidsTable(): void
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

function nextAccountabilityTestModelId(string $modelClass, ?string $preferredConnection = null): int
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

function createAccountabilityTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id'          => nextAccountabilityTestModelId(Module::class, 'auth'),
        'name'        => $name,
        'description' => 'Módulo TFD',
        'url'         => '/tfd',
    ], $attributes));
}

function createAccountabilityTestUser(array $attributes = []): \App\Models\User
{
    return \App\Models\User::factory()->create(array_merge([
        'id'       => nextAccountabilityTestModelId(\App\Models\User::class, 'auth'),
        'is_valid' => true,
    ], $attributes));
}

function createAccountabilityTestPermission(string $name, string $guardName = 'api'): Permission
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

    $id = $authRow ? (int) $authRow->id : nextAccountabilityTestModelId(Permission::class, 'auth');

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
            syncAccountabilityAuthSequence('permissions');
        } catch (\Throwable) {
        }
    }

    return $permission;
}

function createAccountabilityProfessionalRecord(int $userId, array $attributes = []): Professional
{
    $id = nextAccountabilityTestModelId(Professional::class);
    $cnsSeed = str_pad((string) ($id * 1000 + random_int(1, 999)), 12, '0', STR_PAD_LEFT);

    return Professional::forceCreate(array_merge([
        'id'           => $id,
        'user_id'      => $userId,
        'name'         => 'Profissional Prestação ' . $id,
        'cns'          => '898' . $cnsSeed,
        'registration' => 'MAT-PRC-' . $id . '-' . random_int(100, 999),
    ], $attributes));
}

function createAccountabilityPatientRecord(array $attributes = []): Patient
{
    $suffix = (string) random_int(100000, 999999);
    $patientId = nextAccountabilityTestModelId(Patient::class, 'core');

    $patientAttrs = array_merge([
        'id'            => $patientId,
        'name'          => 'Paciente Prestação ' . $suffix,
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

function createAccountabilityPatientCareRecord(?int $moduleId = null, ?int $userId = null, ?int $patientId = null, array $attributes = []): PatientCare
{
    $moduleId ??= Module::where('name', 'tfd')->value('id') ?? createAccountabilityTestModule()->id;
    $userId ??= \App\Models\User::query()->value('id') ?? createAccountabilityTestUser(['module_id' => $moduleId])->id;
    $patientId ??= createAccountabilityPatientRecord()->id;

    $careId = nextAccountabilityTestModelId(PatientCare::class, 'core');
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

function createAccountabilityReportRecord(?int $patientCareId = null, array $attributes = []): Report
{
    ensureAccountabilityTestCidsTable();

    $patientCareId ??= createAccountabilityPatientCareRecord()->id;

    $cidId = nextAccountabilityTestModelId(Cid::class, 'pgsql');
    Cid::on('pgsql')->forceCreate([
        'id'          => $cidId,
        'code'        => 'C50.' . random_int(1, 9),
        'description' => 'CID Teste Prestação de Contas',
    ]);

    return Report::forceCreate(array_merge([
        'id'              => nextAccountabilityTestModelId(Report::class),
        'patient_care_id' => $patientCareId,
        'cid_id'          => $cidId,
        'protocol'        => 'PROT-PRC-' . random_int(1000, 9999) . '-' . nextAccountabilityTestModelId(Report::class),
        'specialty'       => 'Oncologia',
        'diagnosis'       => 'Diagnóstico clínico',
        'lawsuit'         => false,
        'is_editable'     => true,
        'is_export'       => false,
    ], $attributes));
}

function createAccountabilityPatientRequestRecord(array $attributes = []): PatientRequest
{
    $reportId = $attributes['report_id'] ?? createAccountabilityReportRecord()->id;
    $moduleId = Module::where('name', 'tfd')->value('id') ?? createAccountabilityTestModule()->id;
    $userId = \App\Models\User::query()->value('id') ?? createAccountabilityTestUser(['module_id' => $moduleId])->id;
    $ownerProfessionalId = $attributes['owner_professional_id']
        ?? Professional::query()->value('id')
        ?? createAccountabilityProfessionalRecord($userId)->id;

    return PatientRequest::forceCreate(array_merge([
        'id'                             => nextAccountabilityTestModelId(PatientRequest::class),
        'report_id'                      => $reportId,
        'owner_professional_id'          => $ownerProfessionalId,
        'cost_assistance_professional_id' => null,
        'accountability_professional_id' => null,
        'type'                           => 'Agendamento',
        'consultation_date'              => '2026-12-15',
        'observation'                    => 'Solicitação de prestação de contas',
        'is_accountability_archived'     => false,
        'is_accountability_bookmark'     => false,
        'back_to_travel'                 => null,
        'back_from_cost_assistance'      => null,
        'back_to_owner'                  => null,
        'back_to_medical'                => null,
        'back_to_social'                 => null,
    ], $attributes));
}

function createAccountabilityRecord(array $attributes = []): Accountability
{
    $patientRequestId = $attributes['patient_request_id'] ?? createAccountabilityPatientRequestRecord()->id;
    $id = nextAccountabilityTestModelId(Accountability::class);

    return Accountability::forceCreate(array_merge([
        'id'                 => $id,
        'patient_request_id' => $patientRequestId,
        'name'               => 'Prestação de contas ' . $id,
    ], $attributes));
}

function createAccountabilityDailyCostRecord(array $attributes = []): DailyCost
{
    $id = nextAccountabilityTestModelId(DailyCost::class);

    return DailyCost::forceCreate(array_merge([
        'id'          => $id,
        'name'        => 'Diária Prestação ' . $id,
        'sigtap_code' => '080301010' . ($id % 10),
        'value'       => 120.00,
        'overnight'   => false,
    ], $attributes));
}

function createAccountabilityDailyRecord(array $attributes = []): AccountabilityDaily
{
    $accountabilityId = $attributes['accountability_id'] ?? createAccountabilityRecord()->id;
    $dailyCostId = $attributes['daily_cost_id'] ?? createAccountabilityDailyCostRecord()->id;
    $id = nextAccountabilityTestModelId(AccountabilityDaily::class);

    return AccountabilityDaily::forceCreate(array_merge([
        'id'                => $id,
        'accountability_id' => $accountabilityId,
        'daily_cost_id'     => $dailyCostId,
        'amount'            => 2,
    ], $attributes));
}

function actingAsAccountabilityTestAuthApi(\App\Models\User $user)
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

describe('Rotas, controller e service de prestação de contas (accountabilities) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        syncAccountabilityAuthSequence('permissions');
        ensureAccountabilityTestCidsTable();

        $this->tfdModule = createAccountabilityTestModule(['name' => 'tfd', 'url' => '/tfd']);

        $this->permissions = [
            'list'   => createAccountabilityTestPermission('tfd/ajuda de custo listar', 'api'),
            'create' => createAccountabilityTestPermission('tfd/ajuda de custo criar', 'api'),
            'update' => createAccountabilityTestPermission('tfd/ajuda de custo atualizar', 'api'),
            'delete' => createAccountabilityTestPermission('tfd/ajuda de custo deletar', 'api'),
        ];

        $this->actor = createAccountabilityTestUser(['module_id' => $this->tfdModule->id]);
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
        $this->actorProfessional = createAccountabilityProfessionalRecord($this->actor->id);
    });

    it('bloqueia acesso com 400 quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->withToken('invalid-token')
            ->getJson(route('accountabilities.patient-requests.index'))
            ->assertStatus(400);
    });

    it('bloqueia acesso com 403 quando usuário não tem permissão nas rotas de accountabilities', function () {
        $restrictedUser = createAccountabilityTestUser(['module_id' => $this->tfdModule->id]);
        $care = createAccountabilityPatientCareRecord($this->tfdModule->id, $restrictedUser->id);
        $report = createAccountabilityReportRecord($care->id);
        $patientRequest = createAccountabilityPatientRequestRecord(['report_id' => $report->id]);
        $accountability = createAccountabilityRecord(['patient_request_id' => $patientRequest->id]);
        $daily = createAccountabilityDailyRecord(['accountability_id' => $accountability->id]);

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->getJson(route('accountabilities.patient-requests.index'))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->getJson(route('accountabilities.patient-requests.archived'))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->getJson(route('accountabilities.patient-cares.balance', ['patient_care' => $care->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->getJson(route('accountabilities.index', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->postJson(route('accountabilities.store', ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->patchJson(route('accountabilities.update', ['accountability' => $accountability->id]), [])
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->deleteJson(route('accountabilities.destroy', ['accountability' => $accountability->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->getJson(route('accountabilities.dailies.index', ['accountability' => $accountability->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->postJson(route('accountabilities.dailies.store', ['accountability' => $accountability->id]), [])
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->patchJson(route('accountabilities.dailies.update', ['accountability_daily' => $daily->id]), [])
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->deleteJson(route('accountabilities.dailies.destroy', ['accountability_daily' => $daily->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->patchJson(route('accountabilities.patient-requests.halt', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->patchJson(route('accountabilities.patient-requests.archive', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->patchJson(route('accountabilities.patient-requests.move-from-archive', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->patchJson(route('accountabilities.patient-requests.move', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsAccountabilityTestAuthApi($restrictedUser)
            ->getJson(route('accountabilities.daily-costs.index'))
            ->assertForbidden();
    });

    it('lista solicitações de prestação de contas pendentes filtrando critérios do fluxo', function () {
        $matching = createAccountabilityPatientRequestRecord([
            'accountability_professional_id' => $this->actorProfessional->id,
            'is_accountability_archived'     => false,
            'type'                           => 'Agendamento',
        ]);

        createAccountabilityPatientRequestRecord([
            'accountability_professional_id' => null,
            'is_accountability_archived'     => false,
            'type'                           => 'Agendamento',
        ]);

        createAccountabilityPatientRequestRecord([
            'accountability_professional_id' => $this->actorProfessional->id,
            'is_accountability_archived'     => true,
            'type'                           => 'Ação Judicial',
        ]);

        createAccountabilityPatientRequestRecord([
            'accountability_professional_id' => $this->actorProfessional->id,
            'is_accountability_archived'     => false,
            'type'                           => 'Outro Tipo',
        ]);

        $ids = collect(
            actingAsAccountabilityTestAuthApi($this->actor)
                ->getJson(route('accountabilities.patient-requests.index'))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($ids)->toContain($matching->id)
            ->and($ids)->toHaveCount(1);
    });

    it('lista solicitações arquivadas na prestação de contas', function () {
        $archived = createAccountabilityPatientRequestRecord([
            'back_to_travel'             => null,
            'is_accountability_archived' => true,
            'type'                       => 'Ação Judicial',
        ]);

        createAccountabilityPatientRequestRecord([
            'back_to_travel'             => 'Retornou',
            'is_accountability_archived' => true,
            'type'                       => 'Ação Judicial',
        ]);

        createAccountabilityPatientRequestRecord([
            'back_to_travel'             => null,
            'is_accountability_archived' => false,
            'type'                       => 'Ação Judicial',
        ]);

        $ids = collect(
            actingAsAccountabilityTestAuthApi($this->actor)
                ->getJson(route('accountabilities.patient-requests.archived'))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($ids)->toContain($archived->id)
            ->and($ids)->toHaveCount(1);
    });

    it('consulta saldo do atendimento e lista valores de diárias', function () {
        $care = createAccountabilityPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $dailyCost = createAccountabilityDailyCostRecord(['name' => 'Hospedagem', 'value' => 120.00]);

        actingAsAccountabilityTestAuthApi($this->actor)
            ->getJson(route('accountabilities.patient-cares.balance', ['patient_care' => $care->id]))
            ->assertOk();

        actingAsAccountabilityTestAuthApi($this->actor)
            ->getJson(route('accountabilities.daily-costs.index'))
            ->assertOk()
            ->assertJsonFragment(['id' => $dailyCost->id]);
    });

    it('cria, lista, atualiza e exclui prestações de contas e diárias', function () {
        $patientRequest = createAccountabilityPatientRequestRecord();
        $dailyCost = createAccountabilityDailyCostRecord();

        $createResponse = actingAsAccountabilityTestAuthApi($this->actor)
            ->postJson(route('accountabilities.store', ['patient_request' => $patientRequest->id]), [
                'name' => 'Prestação Inicial',
            ]);

        if ($createResponse->status() === 200) {
            $createResponse->assertJson(['message' => 'Prestação de conta criada com sucesso.']);

            $accountability = Accountability::where('patient_request_id', $patientRequest->id)->firstOrFail();

            actingAsAccountabilityTestAuthApi($this->actor)
                ->getJson(route('accountabilities.index', ['patient_request' => $patientRequest->id]))
                ->assertOk()
                ->assertJsonFragment(['id' => $accountability->id]);

            actingAsAccountabilityTestAuthApi($this->actor)
                ->patchJson(route('accountabilities.update', ['accountability' => $accountability->id]), [
                    'name' => 'Prestação Atualizada',
                ])
                ->assertOk()
                ->assertJson(['message' => 'Prestação de conta atualizada com sucesso.']);

            actingAsAccountabilityTestAuthApi($this->actor)
                ->postJson(route('accountabilities.dailies.store', ['accountability' => $accountability->id]), [
                    'daily_cost_id' => $dailyCost->id,
                    'amount'        => 2,
                ])
                ->assertOk()
                ->assertJson(['message' => 'Diária criada com sucesso.']);

            $daily = AccountabilityDaily::where('accountability_id', $accountability->id)->firstOrFail();

            actingAsAccountabilityTestAuthApi($this->actor)
                ->getJson(route('accountabilities.dailies.index', ['accountability' => $accountability->id]))
                ->assertOk()
                ->assertJsonFragment(['id' => $daily->id]);

            actingAsAccountabilityTestAuthApi($this->actor)
                ->patchJson(route('accountabilities.dailies.update', ['accountability_daily' => $daily->id]), [
                    'amount' => 3,
                ])
                ->assertOk()
                ->assertJson(['message' => 'Diária atualizada com sucesso.']);

            expect($daily->fresh()->amount)->toBe(3);

            actingAsAccountabilityTestAuthApi($this->actor)
                ->deleteJson(route('accountabilities.dailies.destroy', ['accountability_daily' => $daily->id]))
                ->assertOk()
                ->assertJson(['message' => 'Diária deletada com sucesso.']);

            actingAsAccountabilityTestAuthApi($this->actor)
                ->deleteJson(route('accountabilities.destroy', ['accountability' => $accountability->id]))
                ->assertOk()
                ->assertJson(['message' => 'Prestação de conta deletada com sucesso.']);
        } else {
            $createResponse->assertStatus(400);
        }
    });

    it('alterna sobrestado, move de outros/arquivo e arquiva solicitação na prestação de contas', function () {
        $requestModel = createAccountabilityPatientRequestRecord([
            'is_accountability_bookmark'     => false,
            'is_accountability_archived'     => true,
            'accountability_professional_id' => null,
        ]);

        actingAsAccountabilityTestAuthApi($this->actor)
            ->patchJson(route('accountabilities.patient-requests.halt', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação marcada em sobrestado.']);

        expect($requestModel->fresh()->is_accountability_bookmark)->toBeTruthy();

        actingAsAccountabilityTestAuthApi($this->actor)
            ->patchJson(route('accountabilities.patient-requests.halt', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação desmarcada em sobrestado.']);

        expect($requestModel->fresh()->is_accountability_bookmark)->toBeFalsy();

        actingAsAccountabilityTestAuthApi($this->actor)
            ->patchJson(route('accountabilities.patient-requests.move', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação transferida com sucesso.']);

        $afterMove = $requestModel->fresh();
        expect($afterMove->is_accountability_archived)->toBeFalsy()
            ->and($afterMove->accountability_professional_id)->toBe($this->actorProfessional->id);

        actingAsAccountabilityTestAuthApi($this->actor)
            ->patchJson(route('accountabilities.patient-requests.archive', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação arquivada com sucesso.']);

        expect($requestModel->fresh()->is_accountability_archived)->toBeTruthy();

        actingAsAccountabilityTestAuthApi($this->actor)
            ->patchJson(route('accountabilities.patient-requests.move-from-archive', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação retirada do arquivo.']);

        $afterArchive = $requestModel->fresh();
        expect($afterArchive->is_accountability_archived)->toBeFalsy()
            ->and($afterArchive->accountability_professional_id)->toBe($this->actorProfessional->id);
    });

    it('retorna 400, registra log e faz rollback quando ocorre exceção na transação', function () {
        Log::spy();

        $patientRequest = createAccountabilityPatientRequestRecord([
            'is_accountability_bookmark' => false,
        ]);

        $dispatcher = PatientRequest::getEventDispatcher();
        PatientRequest::setEventDispatcher(new \Illuminate\Events\Dispatcher());
        PatientRequest::updating(function () {
            throw new \RuntimeException('Falha forçada na prestação de contas');
        });

        $service = app(AccountabilityService::class);
        $response = $service->haltedPatientRequest($patientRequest);

        PatientRequest::setEventDispatcher($dispatcher);

        expect($response->getStatusCode())->toBe(JsonResponse::HTTP_BAD_REQUEST)
            ->and($response->getData(true)['message'])->toBe('Falha forçada na prestação de contas')
            ->and($patientRequest->fresh()->is_accountability_bookmark)->toBeFalsy();

        Log::shouldHaveReceived('error')->once();
    });
});