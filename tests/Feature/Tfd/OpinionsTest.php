<?php

use App\Models\Cid;
use App\Models\Module;
use App\Models\Opinion;
use App\Models\Patient;
use App\Models\PatientCare;
use App\Models\PatientRequest;
use App\Models\Professional;
use App\Models\Report;
use App\Models\User;
use App\Services\AuditService;
use App\Services\OpinionService;
use App\Services\PatientRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function ensureOpinionCidTableOnce(): void
{
    $cid = new Cid();
    $connectionName = $cid->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $cid->getTable();
    $schema = Schema::connection($connectionName);

    if ($schema->hasTable($tableName)) {
        return;
    }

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

function nextOpinionId(string $modelClass): int
{
    static $seq = 4000;
    $seq++;

    $maxDefault = 0;
    try {
        $maxDefault = (int) $modelClass::max('id');
    } catch (\Throwable) {
        $maxDefault = 0;
    }

    return max($seq, $maxDefault + 1);
}

function createOpinionTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id'          => nextOpinionId(Module::class),
        'name'        => $name,
        'description' => 'Módulo TFD',
        'url'         => '/tfd',
    ], $attributes));
}

function createOpinionTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id'       => nextOpinionId(User::class),
        'is_valid' => true,
    ], $attributes));
}

function createOpinionTestPermission(string $name, string $guardName = 'api'): Permission
{
    $existing = Permission::where('name', $name)->where('guard_name', $guardName)->first();
    if ($existing) {
        return $existing;
    }

    return Permission::forceCreate([
        'id'         => nextOpinionId(Permission::class),
        'name'       => $name,
        'guard_name' => $guardName,
    ]);
}

function createOpinionProfessionalRecord(int $userId, array $attributes = []): Professional
{
    $suffix = (string) random_int(100000, 999999);

    return Professional::forceCreate(array_merge([
        'id'           => nextOpinionId(Professional::class),
        'user_id'      => $userId,
        'name'         => 'Profissional Parecer '.$suffix,
        'cns'          => '898'.str_pad($suffix, 12, '0'),
        'registration' => 'MAT-PAR-'.$suffix,
    ], $attributes));
}

function createOpinionPatientRecord(array $attributes = []): Patient
{
    $suffix = (string) random_int(100000, 999999);

    return Patient::forceCreate(array_merge([
        'id'            => nextOpinionId(Patient::class),
        'name'          => 'Paciente Parecer '.$suffix,
        'cns'           => '700'.str_pad($suffix, 12, '0'),
        'document_type' => 'CPF',
        'document'      => '12345'.$suffix,
        'birth_date'    => '1990-01-01',
        'gender'        => 'F',
        'race'          => 'Parda',
        'cep'           => '78000000',
        'address'       => 'Rua Teste',
        'number'        => '100',
        'neighborhood'  => 'Centro',
    ], $attributes));
}

function createOpinionPatientCareRecord(int $moduleId, int $userId, ?Patient $patient = null, array $attributes = []): PatientCare
{
    $patient ??= createOpinionPatientRecord();

    return PatientCare::forceCreate(array_merge([
        'id'           => nextOpinionId(PatientCare::class),
        'patient_id'   => $patient->id,
        'module_id'    => $moduleId,
        'user_id'      => $userId,
        'is_archived'  => false,
        'is_valid'     => true,
        'back_to_user' => null,
    ], $attributes));
}

function createOpinionCidRecord(array $attributes = []): Cid
{
    ensureOpinionCidTableOnce();

    $suffix = (string) random_int(100, 999);
    $code = $attributes['code'] ?? ('C'.$suffix.'.'.random_int(0, 9));

    $existing = Cid::where('code', $code)->first();
    if ($existing) {
        return $existing;
    }

    return Cid::forceCreate(array_merge([
        'id'          => nextOpinionId(Cid::class),
        'code'        => $code,
        'name'        => 'CID Teste '.$suffix,
        'description' => 'CID Teste '.$suffix,
    ], $attributes));
}

function createOpinionReportRecord(?int $patientCareId = null, ?int $cidId = null, array $attributes = []): Report
{
    ensureOpinionCidTableOnce();

    if ($patientCareId === null) {
        $moduleId = Module::where('name', 'tfd')->value('id') ?? createOpinionTestModule()->id;
        $userId = User::query()->value('id') ?? createOpinionTestUser(['module_id' => $moduleId])->id;
        $patientCareId = createOpinionPatientCareRecord($moduleId, $userId)->id;
    }

    $cidId ??= createOpinionCidRecord()->id;

    return Report::forceCreate(array_merge([
        'id'              => nextOpinionId(Report::class),
        'patient_care_id' => $patientCareId,
        'cid_id'          => $cidId,
        'protocol'        => 'PROT-PAR-'.random_int(1000, 9999),
        'specialty'       => 'Oncologia',
        'diagnosis'       => 'Diagnóstico clínico inicial',
        'lawsuit'         => false,
        'is_editable'     => true,
        'is_export'       => false,
    ], $attributes));
}

function createOpinionPatientRequestRecord(array $attributes = []): PatientRequest
{
    $reportId = $attributes['report_id'] ?? createOpinionReportRecord()->id;
    $moduleId = Module::where('name', 'tfd')->value('id') ?? createOpinionTestModule()->id;
    $userId = User::query()->value('id') ?? createOpinionTestUser(['module_id' => $moduleId])->id;
    $ownerProfessionalId = $attributes['owner_professional_id']
        ?? Professional::query()->value('id')
        ?? createOpinionProfessionalRecord($userId)->id;

    return PatientRequest::forceCreate(array_merge([
        'id'                    => nextOpinionId(PatientRequest::class),
        'report_id'             => $reportId,
        'owner_professional_id' => $ownerProfessionalId,
        'type'                  => 'Tratamento',
        'consultation_date'     => '2026-12-15',
        'observation'           => 'Solicitação de parecer',
        'is_medical_archived'   => false,
        'is_social_archived'    => false,
        'back_from_medical'     => null,
        'back_from_social'      => null,
        'back_to_owner'         => null,
    ], $attributes));
}

function createOpinionRecord(array $attributes = []): Opinion
{
    $id = nextOpinionId(Opinion::class);
    $patientRequestId = $attributes['patient_request_id'] ?? createOpinionPatientRequestRecord()->id;
    $moduleId = Module::where('name', 'tfd')->value('id') ?? createOpinionTestModule()->id;
    $userId = User::query()->value('id') ?? createOpinionTestUser(['module_id' => $moduleId])->id;
    $professionalId = $attributes['professional_id']
        ?? Professional::query()->value('id')
        ?? createOpinionProfessionalRecord($userId)->id;

    return Opinion::forceCreate(array_merge([
        'id'                 => $id,
        'patient_request_id' => $patientRequestId,
        'professional_id'    => $professionalId,
        'name'               => 'Parecer '.$id,
        'content'            => 'Conteúdo '.$id,
        'is_approved'        => true,
    ], $attributes));
}

function actingAsOpinionTestAuthApi(User $user)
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

describe('Rotas de pareceres (opinions) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(OpinionService::class);
        app()->forgetInstance(PatientRequestService::class);

        $this->tfdModule = createOpinionTestModule(['name' => 'tfd', 'url' => '/tfd']);

        app()->bind(OpinionService::class, fn ($app) => new OpinionService($app->make(AuditService::class)));

        $this->permissions = [
            'list'   => createOpinionTestPermission('tfd/parecer listar', 'api'),
            'create' => createOpinionTestPermission('tfd/parecer criar', 'api'),
            'update' => createOpinionTestPermission('tfd/parecer atualizar', 'api'),
            'delete' => createOpinionTestPermission('tfd/parecer deletar', 'api'),
        ];

        $this->actor = createOpinionTestUser(['module_id' => $this->tfdModule->id]);
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
        $this->actorProfessional = createOpinionProfessionalRecord($this->actor->id);
    });

    afterEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(OpinionService::class);
        app()->forgetInstance(PatientRequestService::class);
    });

    it('bloqueia acesso com 400 quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->withToken('invalid-token')
            ->getJson(route('opinions.patient-requests.index', ['type' => 'medical']))
            ->assertStatus(400);
    });

    it('bloqueia acesso com 403 quando usuário não tem permissão nas rotas de opinions', function () {
        $restrictedUser = createOpinionTestUser(['module_id' => $this->tfdModule->id]);
        $patientRequest = createOpinionPatientRequestRecord();
        $report = createOpinionReportRecord();
        $opinion = createOpinionRecord(['patient_request_id' => $patientRequest->id]);

        actingAsOpinionTestAuthApi($restrictedUser)
            ->getJson(route('opinions.patient-requests.index', ['type' => 'medical']))
            ->assertForbidden();

        actingAsOpinionTestAuthApi($restrictedUser)
            ->getJson(route('opinions.patient-requests.archived', ['type' => 'medical']))
            ->assertForbidden();

        actingAsOpinionTestAuthApi($restrictedUser)
            ->getJson(route('opinions.index', ['patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsOpinionTestAuthApi($restrictedUser)
            ->getJson(route('opinions.patient-requests.history', ['report' => $report->id, 'patient_request' => $patientRequest->id]))
            ->assertForbidden();

        actingAsOpinionTestAuthApi($restrictedUser)
            ->postJson(route('opinions.store', ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsOpinionTestAuthApi($restrictedUser)
            ->patchJson(route('opinions.update', ['opinion' => $opinion->id]), [])
            ->assertForbidden();

        actingAsOpinionTestAuthApi($restrictedUser)
            ->deleteJson(route('opinions.destroy', ['opinion' => $opinion->id]))
            ->assertForbidden();

        actingAsOpinionTestAuthApi($restrictedUser)
            ->patchJson(route('opinions.patient-requests.undo', ['patient_request' => $patientRequest->id, 'type' => 'medical']), [])
            ->assertForbidden();

        actingAsOpinionTestAuthApi($restrictedUser)
            ->patchJson(route('opinions.patient-requests.finish-back', ['patient_request' => $patientRequest->id, 'type' => 'medical']))
            ->assertForbidden();

        actingAsOpinionTestAuthApi($restrictedUser)
            ->patchJson(route('opinions.patient-requests.archive', ['patient_request' => $patientRequest->id, 'type' => 'social']))
            ->assertForbidden();

        actingAsOpinionTestAuthApi($restrictedUser)
            ->patchJson(route('opinions.patient-requests.halt', ['patient_request' => $patientRequest->id, 'type' => 'medical']))
            ->assertForbidden();

        actingAsOpinionTestAuthApi($restrictedUser)
            ->patchJson(route('opinions.patient-requests.move-from-archive', ['patient_request' => $patientRequest->id, 'type' => 'social']))
            ->assertForbidden();

        actingAsOpinionTestAuthApi($restrictedUser)
            ->patchJson(route('opinions.patient-requests.move-from-others', ['patient_request' => $patientRequest->id, 'type' => 'medical']))
            ->assertForbidden();
    });

    it('retorna 422 quando o parâmetro type é inválido', function () {
        $patientRequest = createOpinionPatientRequestRecord();

        actingAsOpinionTestAuthApi($this->actor)
            ->getJson(route('opinions.patient-requests.index', ['type' => 'invalid']))
            ->assertUnprocessable();

        actingAsOpinionTestAuthApi($this->actor)
            ->getJson(route('opinions.patient-requests.archived', ['type' => 'invalid']))
            ->assertUnprocessable();

        actingAsOpinionTestAuthApi($this->actor)
            ->patchJson(route('opinions.patient-requests.archive', ['patient_request' => $patientRequest->id, 'type' => 'invalid']))
            ->assertUnprocessable();
    });

    it('lista solicitações pendentes médicas filtrando notPatientBack, não arquivadas e sem back_from_medical', function () {
        $matching = createOpinionPatientRequestRecord([
            'is_medical_archived' => false,
            'back_from_medical'   => null,
        ]);

        createOpinionPatientRequestRecord([
            'is_medical_archived' => true,
            'back_from_medical'   => null,
        ]);

        createOpinionPatientRequestRecord([
            'is_medical_archived' => false,
            'back_from_medical'   => $this->actorProfessional->id,
        ]);

        $ids = collect(
            actingAsOpinionTestAuthApi($this->actor)
                ->getJson(route('opinions.patient-requests.index', ['type' => 'medical']))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($ids)->toContain($matching->id)
            ->and($ids)->toHaveCount(1);
    });

    it('lista solicitações pendentes sociais filtrando is_social_archived e back_from_social', function () {
        $matching = createOpinionPatientRequestRecord([
            'is_social_archived' => false,
            'back_from_social'   => null,
        ]);

        createOpinionPatientRequestRecord([
            'is_social_archived' => true,
            'back_from_social'   => null,
        ]);

        createOpinionPatientRequestRecord([
            'is_social_archived' => false,
            'back_from_social'   => $this->actorProfessional->id,
        ]);

        $ids = collect(
            actingAsOpinionTestAuthApi($this->actor)
                ->getJson(route('opinions.patient-requests.index', ['type' => 'social']))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($ids)->toContain($matching->id)
            ->and($ids)->toHaveCount(1);
    });

    it('lista solicitações arquivadas médicas e sociais sem back_to_owner', function () {
        $archivedMedical = createOpinionPatientRequestRecord([
            'is_medical_archived' => true,
            'back_to_owner'       => null,
        ]);

        createOpinionPatientRequestRecord([
            'is_medical_archived' => true,
            'back_to_owner'       => $this->actorProfessional->id,
        ]);

        $medicalIds = collect(
            actingAsOpinionTestAuthApi($this->actor)
                ->getJson(route('opinions.patient-requests.archived', ['type' => 'medical']))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($medicalIds)->toContain($archivedMedical->id)
            ->and($medicalIds)->toHaveCount(1);

        $archivedSocial = createOpinionPatientRequestRecord([
            'is_social_archived' => true,
            'back_to_owner'      => null,
        ]);

        createOpinionPatientRequestRecord([
            'is_social_archived' => true,
            'back_to_owner'      => $this->actorProfessional->id,
        ]);

        $socialIds = collect(
            actingAsOpinionTestAuthApi($this->actor)
                ->getJson(route('opinions.patient-requests.archived', ['type' => 'social']))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($socialIds)->toContain($archivedSocial->id)
            ->and($socialIds)->toHaveCount(1);
    });

    it('lista pareceres de uma solicitação ordenados por id', function () {
        $patientRequest = createOpinionPatientRequestRecord();
        $opinion1 = createOpinionRecord(['patient_request_id' => $patientRequest->id]);
        $opinion2 = createOpinionRecord(['patient_request_id' => $patientRequest->id]);
        createOpinionRecord();

        $response = actingAsOpinionTestAuthApi($this->actor)
            ->getJson(route('opinions.index', ['patient_request' => $patientRequest->id]))
            ->assertOk()
            ->assertJsonCount(2);

        expect($response->json('0.id'))->toBe($opinion1->id)
            ->and($response->json('1.id'))->toBe($opinion2->id);
    });

    it('lista histórico de solicitações vinculadas a um laudo', function () {
        $care = createOpinionPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $report = createOpinionReportRecord($care->id);
        $req1 = createOpinionPatientRequestRecord(['report_id' => $report->id]);
        $req2 = createOpinionPatientRequestRecord(['report_id' => $report->id]);
        createOpinionPatientRequestRecord();

        $ids = collect(
            actingAsOpinionTestAuthApi($this->actor)
                ->getJson(route('opinions.patient-requests.history', ['report' => $report->id, 'patient_request' => $req1->id]))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($ids)->toContain($req1->id, $req2->id)
            ->and($ids)->toHaveCount(2);
    });

    it('delega criação, atualização e exclusão de parecer ao OpinionService', function () {
        $patientRequest = createOpinionPatientRequestRecord();
        $opinion = createOpinionRecord(['patient_request_id' => $patientRequest->id]);

        $this->mock(OpinionService::class, function ($mock) {
            $mock->shouldReceive('createOpinion')
                ->once()
                ->andReturn(response()->json(['message' => 'Parecer criado com sucesso.'], JsonResponse::HTTP_CREATED));

            $mock->shouldReceive('updateOpinion')
                ->once()
                ->andReturn(response()->json(['message' => 'Parecer atualizado com sucesso.'], JsonResponse::HTTP_OK));

            $mock->shouldReceive('deleteOpinion')
                ->once()
                ->andReturn(response()->json(['message' => 'Parecer deletado com sucesso.'], JsonResponse::HTTP_OK));
        });

        actingAsOpinionTestAuthApi($this->actor)
            ->postJson(route('opinions.store', ['patient_request' => $patientRequest->id]), [
                'name'        => 'Parecer Inicial',
                'content'     => 'Conteúdo',
                'is_approved' => true,
            ])->assertCreated();

        actingAsOpinionTestAuthApi($this->actor)
            ->patchJson(route('opinions.update', ['opinion' => $opinion->id]), [
                'name'        => 'Parecer Editado',
                'content'     => 'Novo conteúdo',
                'is_approved' => false,
            ])->assertOk();

        actingAsOpinionTestAuthApi($this->actor)
            ->deleteJson(route('opinions.destroy', ['opinion' => $opinion->id]))
            ->assertOk();
    });

    it('delega undoPatientRequest ao PatientRequestService e ações de fluxo ao OpinionService', function () {
        $patientRequest = createOpinionPatientRequestRecord();

        $this->mock(PatientRequestService::class, function ($mock) {
            $mock->shouldReceive('undoPatientRequest')
                ->once()
                ->andReturn(response()->json(['message' => 'Desfeito com sucesso.'], JsonResponse::HTTP_OK));
        });

        $this->mock(OpinionService::class, function ($mock) {
            $mock->shouldReceive('finishBackPatientRequest')
                ->once()
                ->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));

            $mock->shouldReceive('archivePatientRequest')
                ->once()
                ->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));

            $mock->shouldReceive('haltedPatientRequest')
                ->once()
                ->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));

            $mock->shouldReceive('movePatientRequestFromArchive')
                ->once()
                ->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));

            $mock->shouldReceive('movePatientRequestFromOthers')
                ->once()
                ->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
        });

        actingAsOpinionTestAuthApi($this->actor)
            ->patchJson(route('opinions.patient-requests.undo', ['patient_request' => $patientRequest->id, 'type' => 'medical']), [
                'to'     => 'previous',
                'reason' => 'Motivo',
            ])->assertOk();

        actingAsOpinionTestAuthApi($this->actor)
            ->patchJson(route('opinions.patient-requests.finish-back', ['patient_request' => $patientRequest->id, 'type' => 'medical']))
            ->assertOk();

        actingAsOpinionTestAuthApi($this->actor)
            ->patchJson(route('opinions.patient-requests.archive', ['patient_request' => $patientRequest->id, 'type' => 'social']))
            ->assertOk();

        actingAsOpinionTestAuthApi($this->actor)
            ->patchJson(route('opinions.patient-requests.halt', ['patient_request' => $patientRequest->id, 'type' => 'medical']))
            ->assertOk();

        actingAsOpinionTestAuthApi($this->actor)
            ->patchJson(route('opinions.patient-requests.move-from-archive', ['patient_request' => $patientRequest->id, 'type' => 'social']))
            ->assertOk();

        actingAsOpinionTestAuthApi($this->actor)
            ->patchJson(route('opinions.patient-requests.move-from-others', ['patient_request' => $patientRequest->id, 'type' => 'medical']))
            ->assertOk();
    });
});

describe('OpinionService (regras de negócio e auditoria)', function () {
    beforeEach(function () {
        $this->tfdModule = createOpinionTestModule(['name' => 'tfd', 'url' => '/tfd']);
        $this->actor = createOpinionTestUser(['module_id' => $this->tfdModule->id]);
        $this->actorProfessional = createOpinionProfessionalRecord($this->actor->id);
        $this->actingAs($this->actor);

        $this->auditMock = $this->mock(AuditService::class);
        $this->auditMock->shouldReceive('log')->andReturnNull();

        $this->service = new OpinionService($this->auditMock);
    });

    it('cria parecer vinculando profissional autenticado e bloqueia edição do laudo', function () {
        $care = createOpinionPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $report = createOpinionReportRecord($care->id, null, ['is_editable' => true]);
        $patientRequest = createOpinionPatientRequestRecord(['report_id' => $report->id]);

        $request = Request::create('/test', 'POST', [
            'name'        => 'Parecer Médico Favorável',
            'content'     => 'Paciente apto ao TFD.',
            'is_approved' => true,
        ]);

        $response = $this->service->createOpinion($patientRequest, $request);

        expect($response->getStatusCode())->toBe(JsonResponse::HTTP_CREATED);

        $opinion = Opinion::where('patient_request_id', $patientRequest->id)->first();
        expect($opinion)->not->toBeNull();
        expect((int) $opinion->professional_id)->toBe($this->actorProfessional->id);
        expect($opinion->name)->toBe('Parecer Médico Favorável');
        expect((bool) $opinion->is_approved)->toBeTrue();
        expect((bool) $report->fresh()->is_editable)->toBeFalse();
    });

    it('atualiza e exclui parecer existente mantendo bloqueio do laudo', function () {
        $care = createOpinionPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $report = createOpinionReportRecord($care->id, null, ['is_editable' => true]);
        $patientRequest = createOpinionPatientRequestRecord(['report_id' => $report->id]);
        $opinion = createOpinionRecord([
            'patient_request_id' => $patientRequest->id,
            'name'               => 'Original',
            'content'            => 'Texto original',
            'is_approved'        => true,
        ]);

        $updateRequest = Request::create('/test', 'PATCH', [
            'name'        => 'Parecer Revisado',
            'content'     => 'Texto revisado',
            'is_approved' => false,
        ]);

        $updateResponse = $this->service->updateOpinion($opinion, $updateRequest);
        expect($updateResponse->getStatusCode())->toBe(JsonResponse::HTTP_OK);

        expect($opinion->fresh()->name)->toBe('Parecer Revisado');
        expect((bool) $opinion->fresh()->is_approved)->toBeFalse();
        expect((bool) $report->fresh()->is_editable)->toBeFalse();

        $deleteResponse = $this->service->deleteOpinion($opinion);
        expect($deleteResponse->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect(Opinion::find($opinion->id))->toBeNull();
    });

    it('executa transições de arquivamento, sobrestado, retirada de arquivo, outros e retorno', function () {
        $patientRequest = createOpinionPatientRequestRecord([
            'is_medical_archived'       => false,
            'is_social_bookmark'        => false,
            'back_to_medical'           => 'Retorno pendente',
            'back_from_medical'         => $this->actorProfessional->id,
            'back_from_social'          => $this->actorProfessional->id,
            'back_from_travel'          => $this->actorProfessional->id,
            'back_from_cost_assistance' => $this->actorProfessional->id,
        ]);

        expect($this->service->archivePatientRequest($patientRequest, 'medical')->getStatusCode())
            ->toBe(JsonResponse::HTTP_OK);
        expect((bool) $patientRequest->fresh()->is_medical_archived)->toBeTrue();

        expect($this->service->movePatientRequestFromArchive($patientRequest, 'medical')->getStatusCode())
            ->toBe(JsonResponse::HTTP_OK);
        expect((bool) $patientRequest->fresh()->is_medical_archived)->toBeFalse();
        expect($patientRequest->fresh()->back_to_medical)->toBe('Retirou do arquivo');
        expect((int) $patientRequest->fresh()->medical_professional_id)->toBe($this->actorProfessional->id);

        expect($this->service->haltedPatientRequest($patientRequest, 'social')->getStatusCode())
            ->toBe(JsonResponse::HTTP_OK);
        expect((bool) $patientRequest->fresh()->is_social_bookmark)->toBeTrue();

        expect($this->service->movePatientRequestFromOthers($patientRequest, 'social')->getStatusCode())
            ->toBe(JsonResponse::HTTP_OK);
        expect((int) $patientRequest->fresh()->social_professional_id)->toBe($this->actorProfessional->id);

        $finishResponse = $this->service->finishBackPatientRequest($patientRequest, 'medical');
        expect($finishResponse->getStatusCode())->toBe(JsonResponse::HTTP_OK);

        $fresh = $patientRequest->fresh();
        expect($fresh->back_to_medical)->toBeNull();
        expect($fresh->back_from_medical)->toBeNull();
        expect($fresh->back_from_social)->toBeNull();
        expect($fresh->back_from_travel)->toBeNull();
        expect($fresh->back_from_cost_assistance)->toBeNull();
    });
});