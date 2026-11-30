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
use App\Services\OpinionService;
use App\Services\PatientRequestService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function syncOpinionAuthSequence(string $table): void
{
    try {
        DB::connection('auth')->statement(
            "SELECT setval(pg_get_serial_sequence('{$table}', 'id'), GREATEST(COALESCE((SELECT MAX(id) FROM {$table}), 1), 1), true)"
        );
    } catch (\Throwable) {
    }
}

function ensureOpinionTestCidsTable(): void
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

function nextOpinionTestModelId(string $modelClass, ?string $preferredConnection = null): int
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

function createOpinionTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id'          => nextOpinionTestModelId(Module::class, 'auth'),
        'name'        => $name,
        'description' => 'Módulo TFD',
        'url'         => '/tfd',
    ], $attributes));
}

function createOpinionTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id'       => nextOpinionTestModelId(User::class, 'auth'),
        'is_valid' => true,
    ], $attributes));
}

function createOpinionTestPermission(string $name, string $guardName = 'api'): Permission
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

    $id = $authRow ? (int) $authRow->id : nextOpinionTestModelId(Permission::class, 'auth');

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
            syncOpinionAuthSequence('permissions');
        } catch (\Throwable) {
        }
    }

    return $permission;
}

function createOpinionProfessionalRecord(int $userId, array $attributes = []): Professional
{
    $id = nextOpinionTestModelId(Professional::class);
    $cnsSeed = str_pad((string) ($id * 1000 + random_int(1, 999)), 12, '0', STR_PAD_LEFT);

    return Professional::forceCreate(array_merge([
        'id'           => $id,
        'user_id'      => $userId,
        'name'         => 'Profissional Parecer ' . $id,
        'cns'          => '898' . $cnsSeed,
        'registration' => 'MAT-PAR-' . $id . '-' . random_int(100, 999),
    ], $attributes));
}

function createOpinionPatientCareRecord(int $moduleId, int $userId, array $attributes = []): PatientCare
{
    $suffix = (string) random_int(100000, 999999);
    $patientId = nextOpinionTestModelId(Patient::class, 'core');

    $patientAttrs = [
        'id'            => $patientId,
        'name'          => 'Paciente Parecer ' . $suffix,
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
    ];

    Patient::forceCreate($patientAttrs);

    $defaultPatientConn = (new Patient())->getConnectionName() ?: config('database.default');
    if (!Patient::on($defaultPatientConn)->where('id', $patientId)->exists()) {
        try {
            Patient::on($defaultPatientConn)->forceCreate($patientAttrs);
        } catch (\Throwable) {
        }
    }

    $careId = nextOpinionTestModelId(PatientCare::class, 'core');
    $careAttrs = array_merge([
        'id'           => $careId,
        'patient_id'   => $patientId,
        'module_id'    => $moduleId,
        'user_id'      => $userId,
        'is_archived'  => false,
        'is_valid'     => true,
        'back_to_user' => null,
    ], $attributes);

    $care = PatientCare::forceCreate($careAttrs);

    $defaultCareConn = (new PatientCare())->getConnectionName() ?: config('database.default');
    if (!PatientCare::on($defaultCareConn)->where('id', $careId)->exists()) {
        try {
            PatientCare::on($defaultCareConn)->forceCreate($careAttrs);
        } catch (\Throwable) {
        }
    }

    return $care;
}

function createOpinionReportRecord(?int $patientCareId = null, array $attributes = []): Report
{
    ensureOpinionTestCidsTable();

    if ($patientCareId === null) {
        $moduleId = Module::where('name', 'tfd')->value('id') ?? createOpinionTestModule()->id;
        $userId = User::query()->value('id') ?? createOpinionTestUser(['module_id' => $moduleId])->id;
        $patientCareId = createOpinionPatientCareRecord($moduleId, $userId)->id;
    }

    $cidId = nextOpinionTestModelId(Cid::class, 'pgsql');
    Cid::on('pgsql')->forceCreate([
        'id'          => $cidId,
        'code'        => 'C50.' . random_int(1, 9),
        'description' => 'CID Teste Parecer',
    ]);

    return Report::forceCreate(array_merge([
        'id'              => nextOpinionTestModelId(Report::class),
        'patient_care_id' => $patientCareId,
        'cid_id'          => $cidId,
        'protocol'        => 'PROT-PAR-' . random_int(1000, 9999) . '-' . nextOpinionTestModelId(Report::class),
        'specialty'       => 'Oncologia',
        'diagnosis'       => 'Diagnóstico clínico',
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
        'id'                    => nextOpinionTestModelId(PatientRequest::class),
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
    $id = nextOpinionTestModelId(Opinion::class);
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
        'name'               => "Parecer {$id}",
        'content'            => "Conteúdo {$id}",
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

describe('Rotas e controller de pareceres (opinions) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        syncOpinionAuthSequence('permissions');
        ensureOpinionTestCidsTable();

        $this->tfdModule = createOpinionTestModule(['name' => 'tfd', 'url' => '/tfd']);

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

    it('lista solicitações arquivadas médicas sem back_to_owner', function () {
        $archived = createOpinionPatientRequestRecord([
            'is_medical_archived' => true,
            'back_to_owner'       => null,
        ]);

        createOpinionPatientRequestRecord([
            'is_medical_archived' => true,
            'back_to_owner'       => $this->actorProfessional->id,
        ]);

        $ids = collect(
            actingAsOpinionTestAuthApi($this->actor)
                ->getJson(route('opinions.patient-requests.archived', ['type' => 'medical']))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($ids)->toContain($archived->id)
            ->and($ids)->toHaveCount(1);
    });

    it('lista solicitações arquivadas sociais', function () {
        $archived = createOpinionPatientRequestRecord([
            'is_social_archived' => true,
            'back_to_owner'      => null,
        ]);

        createOpinionPatientRequestRecord([
            'is_social_archived' => true,
            'back_to_owner'      => $this->actorProfessional->id,
        ]);

        $ids = collect(
            actingAsOpinionTestAuthApi($this->actor)
                ->getJson(route('opinions.patient-requests.archived', ['type' => 'social']))
                ->assertOk()
                ->json()
        )->pluck('id');

        expect($ids)->toContain($archived->id)
            ->and($ids)->toHaveCount(1);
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
            ])->assertStatus(JsonResponse::HTTP_CREATED);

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