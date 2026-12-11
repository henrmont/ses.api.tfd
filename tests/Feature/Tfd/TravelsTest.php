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
use App\Services\AuditService;
use App\Services\PatientRequestService;
use App\Services\TravelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function travelRoutesMap(): array
{
    return [
        'requests_index' => 'travels.patient-requests.index',
        'requests_archived' => 'travels.patient-requests.archived',
        'patients_escorts_index' => 'travels.patient-cares.escorts',
        'requests_halt' => 'travels.patient-requests.halt',
        'requests_undo' => 'travels.patient-requests.undo',
        'requests_move_from_archive' => 'travels.patient-requests.move-from-archive',
        'requests_move_from_others' => 'travels.patient-requests.move-from-others',
        'requests_archive' => 'travels.patient-requests.archive',
        'requests_finish_back' => 'travels.patient-requests.finish-back',
        'index' => 'travels.index',
        'store' => 'travels.store',
        'update' => 'travels.update',
        'destroy' => 'travels.destroy',
        'passengers_index' => 'travels.passengers.index',
        'passengers_store' => 'travels.passengers.store',
        'passengers_update' => 'travels.passengers.update',
        'passengers_destroy' => 'travels.passengers.destroy',
        'routes_index' => 'travels.routes.index',
        'routes_store' => 'travels.routes.store',
        'routes_update' => 'travels.routes.update',
        'routes_destroy' => 'travels.routes.destroy',
    ];
}

function ensureTravelTestTablesOnce(): void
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

function nextTravelId(string $modelClass): int
{
    static $seq = 5000;
    $seq++;

    $maxDefault = 0;
    try {
        $maxDefault = (int) $modelClass::max('id');
    } catch (\Throwable) {
        $maxDefault = 0;
    }

    return max($seq, $maxDefault + 1);
}

function createTravelTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id' => nextTravelId(Module::class),
        'name' => $name,
        'description' => 'Módulo TFD',
        'url' => '/tfd',
    ], $attributes));
}

function createTravelTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id' => nextTravelId(User::class),
        'is_valid' => true,
    ], $attributes));
}

function createTravelTestPermission(string $name, string $guardName = 'api'): Permission
{
    $existing = Permission::where('name', $name)->where('guard_name', $guardName)->first();
    if ($existing) {
        return $existing;
    }

    return Permission::forceCreate([
        'id' => nextTravelId(Permission::class),
        'name' => $name,
        'guard_name' => $guardName,
    ]);
}

function createTravelProfessionalRecord(int $userId, array $attributes = []): Professional
{
    $suffix = (string) random_int(100000, 999999);

    return Professional::forceCreate(array_merge([
        'id' => nextTravelId(Professional::class),
        'user_id' => $userId,
        'name' => 'Profissional Passagem '.$suffix,
        'cns' => '898'.str_pad($suffix, 12, '0'),
        'registration' => 'MAT-TRV-'.$suffix,
    ], $attributes));
}

function createTravelPatientRecord(array $attributes = []): Patient
{
    $suffix = (string) random_int(100000, 999999);

    return Patient::forceCreate(array_merge([
        'id' => nextTravelId(Patient::class),
        'name' => 'Paciente Passagem '.$suffix,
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

function createTravelPatientCareRecord(int $moduleId, int $userId, ?Patient $patient = null, array $attributes = []): PatientCare
{
    $patient ??= createTravelPatientRecord();

    return PatientCare::forceCreate(array_merge([
        'id' => nextTravelId(PatientCare::class),
        'patient_id' => $patient->id,
        'module_id' => $moduleId,
        'user_id' => $userId,
        'is_archived' => false,
        'is_valid' => true,
        'back_to_user' => null,
    ], $attributes));
}

function createTravelEscortRecord(PatientCare $care, ?int $patientId = null, array $attributes = []): Escort
{
    $suffix = (string) random_int(100000, 999999);
    $columns = Schema::connection('pgsql')->hasTable('escorts')
        ? Schema::connection('pgsql')->getColumnListing('escorts')
        : [];

    $relation = $care->escorts();
    $parentKey = $relation->getParentKeyName();

    $candidates = array_merge([
        'id' => nextTravelId(Escort::class),
        'patient_id' => $patientId ?? $care->patient_id,
        'name' => 'Acompanhante '.$suffix,
        'cns' => '898'.str_pad($suffix, 12, '0'),
        'document_type' => 'CPF',
        'document' => '55544'.$suffix,
        'kinship' => 'Cônjuge',
        'cep' => '78000000',
        'address' => 'Rua Acompanhante',
        'number' => '100',
        'neighborhood' => 'Centro',
    ], $attributes);

    if (! empty($columns)) {
        $candidates = array_intersect_key($candidates, array_flip($columns));
    }

    $escort = Escort::forceCreate($candidates);

    if (isset($care->{$parentKey}) && ! $relation->whereKey($escort->getKey())->exists()) {
        $relation->attach($escort->getKey());
    }

    return $escort;
}

function createTravelCidRecord(array $attributes = []): Cid
{
    ensureTravelTestTablesOnce();

    $suffix = (string) random_int(100, 999);
    $code = $attributes['code'] ?? ('C'.$suffix.'.'.random_int(0, 9));

    $existing = Cid::where('code', $code)->first();
    if ($existing) {
        return $existing;
    }

    return Cid::forceCreate(array_merge([
        'id' => nextTravelId(Cid::class),
        'code' => $code,
        'name' => 'CID Teste '.$suffix,
        'description' => 'CID Teste '.$suffix,
    ], $attributes));
}

function createTravelReportRecord(?int $patientCareId = null, ?int $cidId = null, array $attributes = []): Report
{
    ensureTravelTestTablesOnce();

    if ($patientCareId === null) {
        $moduleId = Module::where('name', 'tfd')->value('id') ?? createTravelTestModule()->id;
        $userId = User::query()->value('id') ?? createTravelTestUser(['module_id' => $moduleId])->id;
        $patientCareId = createTravelPatientCareRecord($moduleId, $userId)->id;
    }

    $cidId ??= createTravelCidRecord()->id;

    return Report::forceCreate(array_merge([
        'id' => nextTravelId(Report::class),
        'patient_care_id' => $patientCareId,
        'cid_id' => $cidId,
        'protocol' => 'PROT-TRV-'.random_int(1000, 9999),
        'specialty' => 'Cardiologia',
        'diagnosis' => 'Avaliação especializada',
        'lawsuit' => false,
        'is_editable' => true,
        'is_export' => false,
    ], $attributes));
}

function createTravelPatientRequestRecord(array $attributes = []): PatientRequest
{
    $reportId = $attributes['report_id'] ?? createTravelReportRecord()->id;
    $moduleId = Module::where('name', 'tfd')->value('id') ?? createTravelTestModule()->id;
    $userId = User::query()->value('id') ?? createTravelTestUser(['module_id' => $moduleId])->id;
    $travelProfessionalId = $attributes['travel_professional_id']
        ?? Professional::query()->value('id')
        ?? createTravelProfessionalRecord($userId)->id;

    return PatientRequest::forceCreate(array_merge([
        'id' => nextTravelId(PatientRequest::class),
        'report_id' => $reportId,
        'travel_professional_id' => $travelProfessionalId,
        'type' => 'Agendamento',
        'consultation_date' => '2026-12-18',
        'observation' => 'Solicitação de passagem',
        'is_travel_archived' => false,
        'is_travel_bookmark' => false,
        'back_to_travel' => null,
        'back_to_cost_assistance' => null,
        'back_from_travel' => null,
    ], $attributes));
}

function createTravelRecord(array $attributes = []): Travel
{
    $id = nextTravelId(Travel::class);
    $patientRequestId = $attributes['patient_request_id'] ?? createTravelPatientRequestRecord()->id;

    return Travel::forceCreate(array_merge([
        'id' => $id,
        'patient_request_id' => $patientRequestId,
        'os' => 'OS-'.$id,
        'origin' => 'Cuiabá - MT',
        'destination' => 'São Paulo - SP',
        'transportation' => 'Aéreo',
        'type' => 'Ida e Volta',
        'locator' => 'LOC'.$id,
        'departure_date' => '2026-12-20',
        'description' => 'Viagem '.$id,
        'company' => 'LATAM',
    ], $attributes));
}

function createPassengerRecord(array $attributes = []): Passenger
{
    $id = nextTravelId(Passenger::class);
    $travelId = $attributes['travel_id'] ?? createTravelRecord()->id;

    return Passenger::forceCreate(array_merge([
        'id' => $id,
        'travel_id' => $travelId,
        'patient_id' => null,
        'escort_id' => null,
        'is_patient' => true,
        'tariff' => 450.00,
        'tax' => 50.00,
        'type' => 'Adulto',
        'gender' => 'M',
        'seat' => '12A',
        'ticket' => '957'.str_pad((string) $id, 10, '0'),
        'discount' => 0.00,
    ], $attributes));
}

function createTravelRouteRecord(array $attributes = []): TravelRoute
{
    $id = nextTravelId(TravelRoute::class);
    $travelId = $attributes['travel_id'] ?? createTravelRecord()->id;

    return TravelRoute::forceCreate(array_merge([
        'id' => $id,
        'travel_id' => $travelId,
        'departure' => '2026-12-20 08:00',
        'arrival' => '2026-12-20 11:30',
        'origin' => 'CGB',
        'destination' => 'GRU',
        'family' => 'LIGHT',
    ], $attributes));
}

function actingAsTravelTestAuthApi(User $user)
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

describe('Rotas de passagens (travels) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(TravelService::class);
        app()->forgetInstance(PatientRequestService::class);

        $this->routes = travelRoutesMap();
        $this->tfdModule = createTravelTestModule(['name' => 'tfd', 'url' => '/tfd']);

        app()->bind(TravelService::class, fn ($app) => new TravelService($app->make(AuditService::class)));

        $this->permissions = [
            'list' => createTravelTestPermission('tfd/passagem listar', 'api'),
            'create' => createTravelTestPermission('tfd/passagem criar', 'api'),
            'update' => createTravelTestPermission('tfd/passagem atualizar', 'api'),
            'delete' => createTravelTestPermission('tfd/passagem deletar', 'api'),
            'escorts' => createTravelTestPermission('tfd/passagem acompanhantes', 'api'),
        ];

        $this->actor = createTravelTestUser(['module_id' => $this->tfdModule->id]);
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
        $this->actorProfessional = createTravelProfessionalRecord($this->actor->id);
    });

    afterEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(TravelService::class);
        app()->forgetInstance(PatientRequestService::class);
    });

    it('bloqueia acesso com 400 quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->withToken('invalid-token')
            ->getJson(route($this->routes['requests_index']))
            ->assertStatus(400);
    });

    it('bloqueia acesso com 403 quando usuário não tem permissão nas rotas de passagens', function () {
        $restrictedUser = createTravelTestUser(['module_id' => $this->tfdModule->id]);
        $care = createTravelPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $patientRequest = createTravelPatientRequestRecord();
        $travel = createTravelRecord(['patient_request_id' => $patientRequest->id]);
        $passenger = createPassengerRecord(['travel_id' => $travel->id]);
        $routeModel = createTravelRouteRecord(['travel_id' => $travel->id]);

        actingAsTravelTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['requests_index']))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['requests_archived']))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['patients_escorts_index'], ['patient_care' => $care->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_halt'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_undo'], ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_move_from_archive'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_move_from_others'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_archive'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['requests_finish_back'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['index'], ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->postJson(route($this->routes['store'], ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['update'], ['travel' => $travel->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->deleteJson(route($this->routes['destroy'], ['travel' => $travel->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['passengers_index'], ['travel' => $travel->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->postJson(route($this->routes['passengers_store'], ['travel' => $travel->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['passengers_update'], ['passenger' => $passenger->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->deleteJson(route($this->routes['passengers_destroy'], ['passenger' => $passenger->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['routes_index'], ['travel' => $travel->id]))
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->postJson(route($this->routes['routes_store'], ['travel' => $travel->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['routes_update'], ['travel_route' => $routeModel->id]), [])
            ->assertForbidden();

        actingAsTravelTestAuthApi($restrictedUser)
            ->deleteJson(route($this->routes['routes_destroy'], ['travel_route' => $routeModel->id]))
            ->assertForbidden();
    });

    it('lista solicitações pendentes, arquivadas e acompanhantes do atendimento', function () {
        $patient = createTravelPatientRecord();
        $care = createTravelPatientCareRecord($this->tfdModule->id, $this->actor->id, $patient);
        $escort = createTravelEscortRecord($care, $patient->id);
        $report = createTravelReportRecord($care->id);

        $pendingRequest = createTravelPatientRequestRecord([
            'report_id' => $report->id,
            'type' => 'Agendamento',
            'is_travel_archived' => false,
            'back_to_cost_assistance' => null,
        ]);

        $archivedRequest = createTravelPatientRequestRecord([
            'type' => 'Ação Judicial',
            'is_travel_archived' => true,
        ]);

        $pendingIds = collect(
            actingAsTravelTestAuthApi($this->actor)
                ->getJson(route($this->routes['requests_index']))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($pendingIds)->toContain($pendingRequest->id);

        $archivedIds = collect(
            actingAsTravelTestAuthApi($this->actor)
                ->getJson(route($this->routes['requests_archived']))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($archivedIds)->toContain($archivedRequest->id);

        $escortIds = collect(
            actingAsTravelTestAuthApi($this->actor)
                ->getJson(route($this->routes['patients_escorts_index'], ['patient_care' => $care->id]))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($escortIds)->toContain($escort->id);
    });

    it('lista viagens, passageiros e rotas vinculadas', function () {
        $patientRequest = createTravelPatientRequestRecord();
        $travel1 = createTravelRecord(['patient_request_id' => $patientRequest->id]);
        $travel2 = createTravelRecord(['patient_request_id' => $patientRequest->id]);
        createTravelRecord();

        $travelsResponse = actingAsTravelTestAuthApi($this->actor)
            ->getJson(route($this->routes['index'], ['patient_request' => $patientRequest->id]))
            ->assertOk()
            ->assertJsonCount(2);

        $travelIds = collect($travelsResponse->json())->pluck('id');
        expect($travelIds)->toContain($travel1->id, $travel2->id);

        $passenger1 = createPassengerRecord(['travel_id' => $travel1->id]);
        $passenger2 = createPassengerRecord(['travel_id' => $travel1->id]);
        createPassengerRecord();

        $passengersResponse = actingAsTravelTestAuthApi($this->actor)
            ->getJson(route($this->routes['passengers_index'], ['travel' => $travel1->id]))
            ->assertOk()
            ->assertJsonCount(2);

        expect($passengersResponse->json('0.id'))->toBe($passenger1->id)
            ->and($passengersResponse->json('1.id'))->toBe($passenger2->id);

        $route1 = createTravelRouteRecord(['travel_id' => $travel1->id]);
        $route2 = createTravelRouteRecord(['travel_id' => $travel1->id]);
        createTravelRouteRecord();

        $routesResponse = actingAsTravelTestAuthApi($this->actor)
            ->getJson(route($this->routes['routes_index'], ['travel' => $travel1->id]))
            ->assertOk()
            ->assertJsonCount(2);

        expect($routesResponse->json('0.id'))->toBe($route1->id)
            ->and($routesResponse->json('1.id'))->toBe($route2->id);
    });

    it('delega criação, atualização e exclusão de viagem, passageiro e rota ao TravelService', function () {
        $patientRequest = createTravelPatientRequestRecord();
        $travel = createTravelRecord(['patient_request_id' => $patientRequest->id]);
        $passenger = createPassengerRecord(['travel_id' => $travel->id]);
        $routeModel = createTravelRouteRecord(['travel_id' => $travel->id]);

        $this->mock(TravelService::class, function ($mock) {
            $mock->shouldReceive('createTravel')->once()->andReturn(response()->json(['message' => 'Viagem criada com sucesso.'], JsonResponse::HTTP_CREATED));
            $mock->shouldReceive('updateTravel')->once()->andReturn(response()->json(['message' => 'Viagem atualizada com sucesso.'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('deleteTravel')->once()->andReturn(response()->json(['message' => 'Viagem deletada com sucesso.'], JsonResponse::HTTP_OK));

            $mock->shouldReceive('createPassenger')->once()->andReturn(response()->json(['message' => 'Passageiro criado com sucesso.'], JsonResponse::HTTP_CREATED));
            $mock->shouldReceive('updatePassenger')->once()->andReturn(response()->json(['message' => 'Passageiro atualizado com sucesso.'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('deletePassenger')->once()->andReturn(response()->json(['message' => 'Passageiro deletado com sucesso.'], JsonResponse::HTTP_OK));

            $mock->shouldReceive('createTravelRoute')->once()->andReturn(response()->json(['message' => 'Rota criada com sucesso.'], JsonResponse::HTTP_CREATED));
            $mock->shouldReceive('updateTravelRoute')->once()->andReturn(response()->json(['message' => 'Rota atualizada com sucesso.'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('deleteTravelRoute')->once()->andReturn(response()->json(['message' => 'Rota deletada com sucesso.'], JsonResponse::HTTP_OK));
        });

        actingAsTravelTestAuthApi($this->actor)
            ->postJson(route($this->routes['store'], ['patient_request' => $patientRequest->id]), ['os' => 'OS-10'])
            ->assertCreated();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route($this->routes['update'], ['travel' => $travel->id]), ['company' => 'AZUL'])
            ->assertOk();

        actingAsTravelTestAuthApi($this->actor)
            ->postJson(route($this->routes['passengers_store'], ['travel' => $travel->id]), ['is_patient' => true])
            ->assertCreated();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route($this->routes['passengers_update'], ['passenger' => $passenger->id]), ['seat' => '14A'])
            ->assertOk();

        actingAsTravelTestAuthApi($this->actor)
            ->deleteJson(route($this->routes['passengers_destroy'], ['passenger' => $passenger->id]))
            ->assertOk();

        actingAsTravelTestAuthApi($this->actor)
            ->postJson(route($this->routes['routes_store'], ['travel' => $travel->id]), ['origin' => 'CGB'])
            ->assertCreated();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route($this->routes['routes_update'], ['travel_route' => $routeModel->id]), ['destination' => 'CGH'])
            ->assertOk();

        actingAsTravelTestAuthApi($this->actor)
            ->deleteJson(route($this->routes['routes_destroy'], ['travel_route' => $routeModel->id]))
            ->assertOk();

        actingAsTravelTestAuthApi($this->actor)
            ->deleteJson(route($this->routes['destroy'], ['travel' => $travel->id]))
            ->assertOk();
    });

    it('delega undoPatientRequest ao PatientRequestService e ações de fluxo ao TravelService', function () {
        $patientRequest = createTravelPatientRequestRecord();

        $this->mock(PatientRequestService::class, function ($mock) {
            $mock->shouldReceive('undoPatientRequest')
                ->once()
                ->andReturn(response()->json(['message' => 'Solicitação retornada com sucesso.'], JsonResponse::HTTP_OK));
        });

        $this->mock(TravelService::class, function ($mock) {
            $mock->shouldReceive('haltedPatientRequest')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('archivePatientRequest')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('movePatientRequestFromArchive')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('movePatientRequestFromOthers')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('finishBackPatientRequest')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
        });

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_undo'], ['patient_request' => $patientRequest->id]), [
                'to' => 'previous',
                'reason' => 'Ajuste',
            ])->assertOk();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_halt'], ['patient_request' => $patientRequest->id]))
            ->assertOk();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_archive'], ['patient_request' => $patientRequest->id]))
            ->assertOk();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_move_from_archive'], ['patient_request' => $patientRequest->id]))
            ->assertOk();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_move_from_others'], ['patient_request' => $patientRequest->id]))
            ->assertOk();

        actingAsTravelTestAuthApi($this->actor)
            ->patchJson(route($this->routes['requests_finish_back'], ['patient_request' => $patientRequest->id]))
            ->assertOk();
    });
});

describe('TravelService (regras de negócio e auditoria)', function () {
    beforeEach(function () {
        $this->tfdModule = createTravelTestModule(['name' => 'tfd', 'url' => '/tfd']);
        $this->actor = createTravelTestUser(['module_id' => $this->tfdModule->id]);
        $this->actorProfessional = createTravelProfessionalRecord($this->actor->id);
        $this->actingAs($this->actor);

        $this->auditMock = $this->mock(AuditService::class);
        $this->auditMock->shouldReceive('log')->andReturnNull();

        $this->service = new TravelService($this->auditMock);
    });

    it('atualiza e exclui viagem, passageiro e rota/trecho', function () {
        $patient = createTravelPatientRecord();
        $care = createTravelPatientCareRecord($this->tfdModule->id, $this->actor->id, $patient);
        $escort = createTravelEscortRecord($care, $patient->id);
        $travel = createTravelRecord();

        $updateTravelResponse = $this->service->updateTravel(
            $travel,
            Request::create('/test', 'PATCH', [
                'locator' => 'UPDATED99',
                'company' => 'AZUL',
            ])
        );
        expect($updateTravelResponse->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect($travel->fresh()->locator)->toBe('UPDATED99');
        expect($travel->fresh()->company)->toBe('AZUL');

        $createPassengerResponse = $this->service->createPassenger(
            $travel,
            Request::create('/test', 'POST', [
                'is_patient' => true,
                'passenger_id' => $patient->id,
                'tariff' => 500.00,
                'tax' => 45.00,
                'type' => 'Adulto',
                'gender' => 'M',
                'seat' => '10C',
                'ticket' => '1234567890123',
                'discount' => 10.00,
            ])
        );
        expect($createPassengerResponse->getStatusCode())->toBe(JsonResponse::HTTP_CREATED);

        $passenger = Passenger::where('travel_id', $travel->id)->where('patient_id', $patient->id)->first();
        expect($passenger)->not->toBeNull();

        $updatePassengerResponse = $this->service->updatePassenger(
            $passenger,
            Request::create('/test', 'PATCH', [
                'seat' => '14A',
                'tariff' => 520.00,
            ])
        );
        expect($updatePassengerResponse->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect($passenger->fresh()->seat)->toBe('14A');

        expect($this->service->deletePassenger($passenger)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect(Passenger::find($passenger->id))->toBeNull();

        $createEscortPassengerResponse = $this->service->createPassenger(
            $travel,
            Request::create('/test', 'POST', [
                'is_patient' => false,
                'passenger_id' => $escort->id,
                'tariff' => 500.00,
                'tax' => 45.00,
                'type' => 'Adulto',
                'gender' => 'F',
            ])
        );
        expect($createEscortPassengerResponse->getStatusCode())->toBe(JsonResponse::HTTP_CREATED);
        expect(Passenger::where('travel_id', $travel->id)->where('escort_id', $escort->id)->exists())->toBeTrue();

        $createRouteResponse = $this->service->createTravelRoute(
            $travel,
            Request::create('/test', 'POST', [
                'departure' => '2026-12-22 07:00',
                'arrival' => '2026-12-22 10:15',
                'origin' => 'CGB',
                'destination' => 'BSB',
                'family' => 'ECONOMY',
            ])
        );
        expect($createRouteResponse->getStatusCode())->toBe(JsonResponse::HTTP_CREATED);

        $routeModel = TravelRoute::where('travel_id', $travel->id)->first();
        expect($routeModel)->not->toBeNull();

        $updateRouteResponse = $this->service->updateTravelRoute(
            $routeModel,
            Request::create('/test', 'PATCH', [
                'destination' => 'CGH',
                'family' => 'FLEX',
            ])
        );
        expect($updateRouteResponse->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect($routeModel->fresh()->destination)->toBe('CGH');

        expect($this->service->deleteTravelRoute($routeModel)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect(TravelRoute::find($routeModel->id))->toBeNull();

        expect($this->service->deleteTravel($travel)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect(Travel::find($travel->id))->toBeNull();
    });

    it('executa transições de sobrestado, arquivamento, retirada de arquivo, outros e finalização de retorno', function () {
        $otherUser = createTravelTestUser(['module_id' => $this->tfdModule->id]);
        $otherPro = createTravelProfessionalRecord($otherUser->id);

        $patientRequest = createTravelPatientRequestRecord([
            'travel_professional_id' => $otherPro->id,
            'is_travel_archived' => false,
            'is_travel_bookmark' => false,
            'back_from_travel' => $this->actorProfessional->id,
        ]);

        expect($this->service->haltedPatientRequest($patientRequest)->getStatusCode())
            ->toBe(JsonResponse::HTTP_OK);
        expect((bool) $patientRequest->fresh()->is_travel_bookmark)->toBeTrue();

        expect($this->service->archivePatientRequest($patientRequest)->getStatusCode())
            ->toBe(JsonResponse::HTTP_OK);
        expect((bool) $patientRequest->fresh()->is_travel_archived)->toBeTrue();

        expect($this->service->movePatientRequestFromArchive($patientRequest)->getStatusCode())
            ->toBe(JsonResponse::HTTP_OK);
        expect((bool) $patientRequest->fresh()->is_travel_archived)->toBeFalse();
        expect((int) $patientRequest->fresh()->travel_professional_id)->toBe($this->actorProfessional->id);
        expect($patientRequest->fresh()->back_to_travel)->toBe('Retirou do arquivo');

        $patientRequest->update(['travel_professional_id' => $otherPro->id]);
        expect($this->service->movePatientRequestFromOthers($patientRequest)->getStatusCode())
            ->toBe(JsonResponse::HTTP_OK);
        expect((int) $patientRequest->fresh()->travel_professional_id)->toBe($this->actorProfessional->id);

        expect($this->service->finishBackPatientRequest($patientRequest)->getStatusCode())
            ->toBe(JsonResponse::HTTP_OK);
        expect($patientRequest->fresh()->back_to_travel)->toBeNull();
        expect($patientRequest->fresh()->back_from_travel)->toBeNull();
    });
});