<?php

use App\Models\Cid;
use App\Models\Escort;
use App\Models\Module;
use App\Models\Passenger;
use App\Models\Patient;
use App\Models\PatientCare;
use App\Models\PatientRequest;
use App\Models\Professional;
use App\Models\Report;
use App\Models\Travel;
use App\Models\TravelRoute;
use App\Models\User;
use App\Services\PatientRequestService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function syncTravelAuthSequence(string $table): void
{
    try {
        DB::connection('auth')->statement(
            "SELECT setval(pg_get_serial_sequence('{$table}', 'id'), GREATEST(COALESCE((SELECT MAX(id) FROM {$table}), 1), 1), true)"
        );
    } catch (\Throwable) {
    }
}

function ensureTravelTestCidsTable(): void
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

function nextTravelTestModelId(string $modelClass, ?string $preferredConnection = null): int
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

function createTravelTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id'          => nextTravelTestModelId(Module::class, 'auth'),
        'name'        => $name,
        'description' => 'Módulo TFD',
        'url'         => '/tfd',
    ], $attributes));
}

function createTravelTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id'       => nextTravelTestModelId(User::class, 'auth'),
        'is_valid' => true,
    ], $attributes));
}

function createTravelTestPermission(string $name, string $guardName = 'api'): Permission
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

    $id = $authRow ? (int) $authRow->id : nextTravelTestModelId(Permission::class, 'auth');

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
            syncTravelAuthSequence('permissions');
        } catch (\Throwable) {
        }
    }

    return $permission;
}

function createTravelProfessionalRecord(int $userId, array $attributes = []): Professional
{
    $id = nextTravelTestModelId(Professional::class);
    $cnsSeed = str_pad((string) ($id * 1000 + random_int(1, 999)), 12, '0', STR_PAD_LEFT);

    return Professional::forceCreate(array_merge([
        'id'           => $id,
        'user_id'      => $userId,
        'name'         => 'Profissional Viagem ' . $id,
        'cns'          => '898' . $cnsSeed,
        'registration' => 'MAT-VIA-' . $id . '-' . random_int(100, 999),
    ], $attributes));
}

function createTravelPatientRecord(array $attributes = []): Patient
{
    $suffix = (string) random_int(100000, 999999);
    $patientId = nextTravelTestModelId(Patient::class, 'core');

    $patientAttrs = array_merge([
        'id'            => $patientId,
        'name'          => 'Paciente Viagem ' . $suffix,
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

function createTravelPatientCareRecord(?int $moduleId = null, ?int $userId = null, ?int $patientId = null, array $attributes = []): PatientCare
{
    $moduleId ??= Module::where('name', 'tfd')->value('id') ?? createTravelTestModule()->id;
    $userId ??= User::query()->value('id') ?? createTravelTestUser(['module_id' => $moduleId])->id;
    $patientId ??= createTravelPatientRecord()->id;

    $careId = nextTravelTestModelId(PatientCare::class, 'core');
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

function createTravelEscortRecord(?int $patientCareId = null, array $attributes = []): Escort
{
    $suffix = (string) random_int(100000, 999999);
    $escort = Escort::forceCreate(array_merge([
        'id'           => nextTravelTestModelId(Escort::class),
        'name'         => 'Acompanhante ' . $suffix,
        'cns'          => '898' . str_pad($suffix, 12, '0'),
        'document'     => '98765' . $suffix,
        'cep'          => '78000000',
        'address'      => 'Rua Teste',
        'number'       => '100',
        'neighborhood' => 'Centro',
    ], $attributes));

    if ($patientCareId !== null) {
        try {
            $care = PatientCare::find($patientCareId);
            if ($care && method_exists($care, 'escorts')) {
                $care->escorts()->syncWithoutDetaching([$escort->id]);
            }
        } catch (\Throwable) {
        }
    }

    return $escort;
}

function createTravelReportRecord(?int $patientCareId = null, array $attributes = []): Report
{
    ensureTravelTestCidsTable();

    $patientCareId ??= createTravelPatientCareRecord()->id;

    $cidId = nextTravelTestModelId(Cid::class, 'pgsql');
    Cid::on('pgsql')->forceCreate([
        'id'          => $cidId,
        'code'        => 'C50.' . random_int(1, 9),
        'description' => 'CID Teste Viagem',
    ]);

    return Report::forceCreate(array_merge([
        'id'              => nextTravelTestModelId(Report::class),
        'patient_care_id' => $patientCareId,
        'cid_id'          => $cidId,
        'protocol'        => 'PROT-VIA-' . random_int(1000, 9999) . '-' . nextTravelTestModelId(Report::class),
        'specialty'       => 'Oncologia',
        'diagnosis'       => 'Diagnóstico clínico',
        'lawsuit'         => false,
        'is_editable'     => true,
        'is_export'       => false,
    ], $attributes));
}

function createTravelPatientRequestRecord(array $attributes = []): PatientRequest
{
    $reportId = $attributes['report_id'] ?? createTravelReportRecord()->id;
    $moduleId = Module::where('name', 'tfd')->value('id') ?? createTravelTestModule()->id;
    $userId = User::query()->value('id') ?? createTravelTestUser(['module_id' => $moduleId])->id;
    $ownerProfessionalId = $attributes['owner_professional_id']
        ?? Professional::query()->value('id')
        ?? createTravelProfessionalRecord($userId)->id;

    return PatientRequest::forceCreate(array_merge([
        'id'                        => nextTravelTestModelId(PatientRequest::class),
        'report_id'                 => $reportId,
        'owner_professional_id'     => $ownerProfessionalId,
        'travel_professional_id'    => null,
        'type'                      => 'Agendamento',
        'consultation_date'         => '2026-12-15',
        'observation'               => 'Solicitação de viagem',
        'is_travel_archived'        => false,
        'is_travel_bookmark'        => false,
        'back_to_travel'            => null,
        'back_from_travel'          => null,
        'back_to_cost_assistance'   => null,
        'back_from_cost_assistance' => null,
        'back_to_owner'             => null,
        'back_to_medical'           => null,
        'back_from_medical'         => null,
        'back_to_social'            => null,
        'back_from_social'          => null,
    ], $attributes));
}

function createTravelRecord(array $attributes = []): Travel
{
    $patientRequestId = $attributes['patient_request_id'] ?? createTravelPatientRequestRecord()->id;
    $id = nextTravelTestModelId(Travel::class);

    return Travel::forceCreate(array_merge([
        'id'                 => $id,
        'patient_request_id' => $patientRequestId,
        'os'                 => 'OS-' . $id . '-' . random_int(100, 999),
        'origin'             => 'CGB',
        'destination'        => 'GRU',
        'type'               => 'Aéreo',
        'transportation'     => 'Aéreo',
        'locator'            => 'LOC' . $id,
        'departure_date'     => '2026-12-15',
        'description'        => 'Viagem TFD',
        'company'            => 'LATAM',
    ], $attributes));
}

function createTravelPassengerRecord(array $attributes = []): Passenger
{
    $travelId = $attributes['travel_id'] ?? createTravelRecord()->id;
    $patientId = $attributes['patient_id'] ?? createTravelPatientRecord()->id;

    return Passenger::forceCreate(array_merge([
        'id'         => nextTravelTestModelId(Passenger::class),
        'travel_id'  => $travelId,
        'patient_id' => $patientId,
        'escort_id'  => null,
        'is_patient' => true,
        'tariff'     => 350.00,
        'tax'        => 45.00,
        'type'       => 'ADT',
        'gender'     => 'F',
        'seat'       => '12A',
        'ticket'     => 'TK-' . random_int(1000, 9999),
        'discount'   => 0,
    ], $attributes));
}

function createTravelRouteRecord(array $attributes = []): TravelRoute
{
    $travelId = $attributes['travel_id'] ?? createTravelRecord()->id;

    return TravelRoute::forceCreate(array_merge([
        'id'          => nextTravelTestModelId(TravelRoute::class),
        'travel_id'   => $travelId,
        'origin'      => 'CGB',
        'destination' => 'GRU',
        'departure'   => '2026-12-15 08:00:00',
        'arrival'     => '2026-12-15 11:30:00',
        'family'      => 'ECONOMICA',
    ], $attributes));
}

function actingAsTravelTestAuthApi(User $user)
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

describe('Rotas, controller e service de viagens (travels) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        syncTravelAuthSequence('permissions');
        ensureTravelTestCidsTable();

        $this->tfdModule = createTravelTestModule(['name' => 'tfd', 'url' => '/tfd']);

        $this->permissions = [
            'list'    => createTravelTestPermission('tfd/passagem listar', 'api'),
            'escorts' => createTravelTestPermission('tfd/passagem acompanhantes', 'api'),
            'create'  => createTravelTestPermission('tfd/passagem criar', 'api'),
            'update'  => createTravelTestPermission('tfd/passagem atualizar', 'api'),
            'delete'  => createTravelTestPermission('tfd/passagem deletar', 'api'),
            'import'  => createTravelTestPermission('tfd/passagem importar', 'api'),
        ];

        $this->actor = createTravelTestUser(['module_id' => $this->tfdModule->id]);
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
        $this->actorProfessional = createTravelProfessionalRecord($this->actor->id);
    });

    it('bloqueia acesso com 400 quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->withToken('invalid-token')
            ->getJson(route('travels.patient-requests.index'))
            ->assertStatus(400);
    });

    it('bloqueia acesso com 403 quando usuário não tem permissão nas rotas de travels', function () {
        $restrictedUser = createTravelTestUser(['module_id' => $this->tfdModule->id]);
        $care = createTravelPatientCareRecord($this->tfdModule->id, $restrictedUser->id);
        $patientRequest = createTravelPatientRequestRecord();
        $travel = createTravelRecord(['patient_request_id' => $patientRequest->id]);
        $passenger = createTravelPassengerRecord(['travel_id' => $travel->id]);
        $route = createTravelRouteRecord(['travel_id' => $travel->id]);

        actingAsTravelTestAuthApi($restrictedUser)
            ->getJson(route('travels.patient-requests.index'))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->getJson(route('travels.patient-requests.archived'))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->getJson(route('travels.patient-cares.escorts', ['patient_care' => $care->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->getJson(route('travels.index', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->postJson(route('travels.store', ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route('travels.update', ['travel' => $travel->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->deleteJson(route('travels.destroy', ['travel' => $travel->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->postJson(route('travels.import'), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->getJson(route('travels.passengers.index', ['travel' => $travel->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->postJson(route('travels.passengers.store', ['travel' => $travel->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route('travels.passengers.update', ['passenger' => $passenger->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->deleteJson(route('travels.passengers.destroy', ['passenger' => $passenger->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->getJson(route('travels.routes.index', ['travel' => $travel->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->postJson(route('travels.routes.store', ['travel' => $travel->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route('travels.routes.update', ['travel_route' => $route->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->deleteJson(route('travels.routes.destroy', ['travel_route' => $route->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route('travels.patient-requests.undo', ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route('travels.patient-requests.finish-back', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route('travels.patient-requests.archive', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route('travels.patient-requests.halt', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route('travels.patient-requests.move-from-archive', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route('travels.patient-requests.move-from-others', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();
    });

    it('lista solicitações de passagem pendentes filtrando critérios do fluxo', function () {
        $matching = createTravelPatientRequestRecord([
            'is_travel_archived'      => false,
            'type'                    => 'Agendamento',
            'back_to_cost_assistance' => null,
            'back_to_owner'           => null,
            'back_from_travel'        => null,
            'back_to_medical'         => null,
            'back_to_social'          => null,
        ]);

        createTravelPatientRequestRecord([
            'is_travel_archived' => true,
            'type'               => 'Agendamento',
        ]);

        createTravelPatientRequestRecord([
            'is_travel_archived' => false,
            'type'               => 'Outro Tipo',
        ]);

        createTravelPatientRequestRecord([
            'is_travel_archived'      => false,
            'type'                    => 'Ação Judicial',
            'back_to_cost_assistance' => $this->actorProfessional->id,
        ]);

        $ids = collect(
            actingAsTravelTestAuthApi($this->actor)
                ->getJson(route('travels.patient-requests.index'))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($ids)->toContain($matching->id)
            ->and($ids)->toHaveCount(1);
    });

    it('lista solicitações arquivadas no setor de passagens', function () {
        $archived = createTravelPatientRequestRecord([
            'is_travel_archived' => true,
            'back_to_owner'      => null,
            'back_from_travel'   => null,
            'back_to_medical'    => null,
            'back_to_social'     => null,
        ]);

        createTravelPatientRequestRecord([
            'is_travel_archived' => false,
        ]);

        $ids = collect(
            actingAsTravelTestAuthApi($this->actor)
                ->getJson(route('travels.patient-requests.archived'))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($ids)->toContain($archived->id)
            ->and($ids)->toHaveCount(1);
    });

    it('lista acompanhantes do atendimento, viagens da solicitação, passageiros e rotas da viagem', function () {
        $care = createTravelPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $escort = createTravelEscortRecord($care->id);
        $report = createTravelReportRecord($care->id);
        $patientRequest = createTravelPatientRequestRecord(['report_id' => $report->id]);
        $travel = createTravelRecord(['patient_request_id' => $patientRequest->id]);
        $passenger = createTravelPassengerRecord(['travel_id' => $travel->id]);
        $route = createTravelRouteRecord(['travel_id' => $travel->id]);

        actingAsTravelTestAuthApi($this->actor)
            ->getJson(route('travels.patient-cares.escorts', ['patient_care' => $care->id]))
            ->assertOk()
            ->assertJsonFragment(['id' => $escort->id]);

        actingAsTravelTestAuthApi($this->actor)
            ->getJson(route('travels.index', ['patient_request' => $patientRequest->id]))
            ->assertOk()
            ->assertJsonFragment(['id' => $travel->id]);

        actingAsTravelTestAuthApi($this->actor)
            ->getJson(route('travels.passengers.index', ['travel' => $travel->id]))
            ->assertOk()
            ->assertJsonFragment(['id' => $passenger->id]);

        actingAsTravelTestAuthApi($this->actor)
            ->getJson(route('travels.routes.index', ['travel' => $travel->id]))
            ->assertOk()
            ->assertJsonFragment(['id' => $route->id]);
    });

    it('alterna marcação de sobrestado, retira do arquivo, transfere de outros, finaliza retorno e arquiva solicitação', function () {
        $requestModel = createTravelPatientRequestRecord([
            'is_travel_bookmark'        => false,
            'is_travel_archived'        => true,
            'back_to_travel'            => 'Devolvido',
            'back_from_medical'         => $this->actorProfessional->id,
            'back_from_social'          => $this->actorProfessional->id,
            'back_from_travel'          => $this->actorProfessional->id,
            'back_from_cost_assistance' => $this->actorProfessional->id,
            'travel_professional_id'    => null,
        ]);

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route('travels.patient-requests.halt', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação marcada em sobrestado.']);

        expect($requestModel->fresh()->is_travel_bookmark)->toBeTruthy();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route('travels.patient-requests.halt', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação desmarcada em sobrestado.']);

        expect($requestModel->fresh()->is_travel_bookmark)->toBeFalsy();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route('travels.patient-requests.move-from-archive', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação retirada do arquivo.']);

        $afterMoveArchive = $requestModel->fresh();
        expect($afterMoveArchive->is_travel_archived)->toBeFalsy()
            ->and($afterMoveArchive->back_to_travel)->toBe('Retirou do arquivo')
            ->and($afterMoveArchive->travel_professional_id)->toBe($this->actorProfessional->id);

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route('travels.patient-requests.move-from-others', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação transferida com sucesso.']);

        expect($requestModel->fresh()->travel_professional_id)->toBe($this->actorProfessional->id);

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route('travels.patient-requests.finish-back', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação atualizada com sucesso.']);

        $afterFinishBack = $requestModel->fresh();
        expect($afterFinishBack->back_to_travel)->toBeNull()
            ->and($afterFinishBack->back_from_medical)->toBeNull()
            ->and($afterFinishBack->back_from_social)->toBeNull()
            ->and($afterFinishBack->back_from_travel)->toBeNull()
            ->and($afterFinishBack->back_from_cost_assistance)->toBeNull();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route('travels.patient-requests.archive', ['patient_request' => $requestModel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação arquivada com sucesso.']);

        expect($requestModel->fresh()->is_travel_archived)->toBeTruthy();
    });

    it('delega undoPatientRequest ao PatientRequestService', function () {
        $patientRequest = createTravelPatientRequestRecord();

        $this->mock(PatientRequestService::class, function ($mock) {
            $mock->shouldReceive('undoPatientRequest')
                ->once()
                ->andReturn(response()->json(['message' => 'Desfeito com sucesso.'], JsonResponse::HTTP_OK));
        });

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route('travels.patient-requests.undo', ['patient_request' => $patientRequest->id]), [
                'to'     => 'previous',
                'reason' => 'Motivo',
            ])->assertOk();
    });

    it('cria, atualiza e exclui viagens, passageiros (paciente e acompanhante) e rotas', function () {
        $patientRequest = createTravelPatientRequestRecord();
        $patient = createTravelPatientRecord();
        $care = createTravelPatientCareRecord($this->tfdModule->id, $this->actor->id, $patient->id);
        $escort = createTravelEscortRecord($care->id);

        actingAsTravelTestAuthApi($this->actor)
            ->postJson(route('travels.store', ['patient_request' => $patientRequest->id]), [
                'os'             => 'OS-TESTE-01',
                'origin'         => 'CGB',
                'destination'    => 'GRU',
                'type'           => 'Aéreo',
                'transportation' => 'Aéreo',
                'locator'        => 'LOC01',
                'departure_date' => '2026-12-15',
                'company'        => 'LATAM',
            ])
            ->assertOk()
            ->assertJson(['message' => 'Viagem criada com sucesso.']);

        $travel = Travel::where('os', 'OS-TESTE-01')->firstOrFail();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route('travels.update', ['travel' => $travel->id]), [
                'locator' => 'LOC01-ALT',
            ])
            ->assertOk()
            ->assertJson(['message' => 'Viagem atualizada com sucesso.']);

        expect($travel->fresh()->locator)->toBe('LOC01-ALT');

        actingAsTravelTestAuthApi($this->actor)
            ->postJson(route('travels.passengers.store', ['travel' => $travel->id]), [
                'is_patient'   => true,
                'passenger_id' => $patient->id,
                'tariff'       => 350.00,
                'tax'          => 45.00,
                'type'         => 'ADT',
                'gender'       => 'F',
                'seat'         => '12A',
                'ticket'       => 'TK-01',
                'discount'     => 0,
            ])
            ->assertOk()
            ->assertJson(['message' => 'Passageiro criado com sucesso.']);

        actingAsTravelTestAuthApi($this->actor)
            ->postJson(route('travels.passengers.store', ['travel' => $travel->id]), [
                'is_patient'   => false,
                'passenger_id' => $escort->id,
                'tariff'       => 350.00,
                'tax'          => 45.00,
                'type'         => 'ADT',
                'gender'       => 'M',
                'seat'         => '12B',
                'ticket'       => 'TK-02',
                'discount'     => 0,
            ])
            ->assertOk()
            ->assertJson(['message' => 'Passageiro criado com sucesso.']);

        $passenger = Passenger::where('travel_id', $travel->id)->firstOrFail();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route('travels.passengers.update', ['passenger' => $passenger->id]), [
                'seat' => '15D',
            ])
            ->assertOk()
            ->assertJson(['message' => 'Passageiro atualizado com sucesso.']);

        expect($passenger->fresh()->seat)->toBe('15D');

        actingAsTravelTestAuthApi($this->actor)
            ->deleteJson(route('travels.passengers.destroy', ['passenger' => $passenger->id]))
            ->assertOk()
            ->assertJson(['message' => 'Passageiro deletado com sucesso.']);

        actingAsTravelTestAuthApi($this->actor)
            ->postJson(route('travels.routes.store', ['travel' => $travel->id]), [
                'origin'      => 'CGB',
                'destination' => 'GRU',
                'departure'   => '2026-12-15 08:00:00',
                'arrival'     => '2026-12-15 11:30:00',
                'family'      => 'ECONOMICA',
            ])
            ->assertOk()
            ->assertJson(['message' => 'Rota criada com sucesso.']);

        $route = TravelRoute::where('travel_id', $travel->id)->firstOrFail();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route('travels.routes.update', ['travel_route' => $route->id]), [
                'family' => 'EXECUTIVA',
            ])
            ->assertOk()
            ->assertJson(['message' => 'Rota atualizada com sucesso.']);

        expect($route->fresh()->family)->toBe('EXECUTIVA');

        actingAsTravelTestAuthApi($this->actor)
            ->deleteJson(route('travels.routes.destroy', ['travel_route' => $route->id]))
            ->assertOk()
            ->assertJson(['message' => 'Rota deletada com sucesso.']);

        actingAsTravelTestAuthApi($this->actor)
            ->deleteJson(route('travels.destroy', ['travel' => $travel->id]))
            ->assertOk()
            ->assertJson(['message' => 'Viagem deletada com sucesso.']);
    });

    // Ignorado temporariamente enquanto alinhamos o formato XML esperado pelo webservice de importação.
    it('importa passagens via webservice atualizando viagem, rotas e passageiros', function () {
        $this->markTestSkipped('Ignorado temporariamente.');
    });

    it('retorna 400, registra log e faz rollback quando ocorre exceção em operações do TravelService', function () {
        Log::spy();
        $patientRequest = createTravelPatientRequestRecord();
        $travel = createTravelRecord(['patient_request_id' => $patientRequest->id, 'locator' => 'ORIGINAL']);
        $passenger = createTravelPassengerRecord(['travel_id' => $travel->id]);
        $route = createTravelRouteRecord(['travel_id' => $travel->id]);

        Http::fake([
            '*/api/auth/me' => Http::response([
                'id'        => $this->actor->id,
                'name'      => $this->actor->name,
                'email'     => $this->actor->email,
                'module_id' => $this->actor->module_id,
                'is_valid'  => $this->actor->is_valid,
                'user'      => [
                    'id'        => $this->actor->id,
                    'name'      => $this->actor->name,
                    'email'     => $this->actor->email,
                    'module_id' => $this->actor->module_id,
                    'is_valid'  => $this->actor->is_valid,
                ],
            ], 200),
            'https://www.westonline.tur.br/tfdWS/TFD/vendas*' => Http::response('<<<xml-invalido>>>', 200),
        ]);

        $this->withToken('test-jwt-token')
            ->postJson(route('travels.import'), [
                'import_at' => '2026-12-03',
            ])
            ->assertStatus(400);

        Log::shouldHaveReceived('error')->once();

        expect($travel->fresh()->locator)->toBe('ORIGINAL')
            ->and($passenger->fresh())->not->toBeNull()
            ->and($route->fresh())->not->toBeNull();
    });
});