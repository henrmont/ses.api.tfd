<?php

use App\Models\Archive;
use App\Models\Cid;
use App\Models\HospitalUnity;
use App\Models\Module;
use App\Models\Patient;
use App\Models\PatientCare;
use App\Models\PatientRequest;
use App\Models\PatientRequestAttachment;
use App\Models\Professional;
use App\Models\ProfessionalType;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function syncRequestAuthSequence(string $table): void
{
    try {
        DB::connection('auth')->statement(
            "SELECT setval(pg_get_serial_sequence('{$table}', 'id'), GREATEST(COALESCE((SELECT MAX(id) FROM {$table}), 1), 1), true)"
        );
    } catch (\Throwable) {
    }
}

function ensureRequestTestCidsTable(): void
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

function nextRequestTestModelId(string $modelClass, ?string $preferredConnection = null): int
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

function createRequestTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id'          => nextRequestTestModelId(Module::class, 'auth'),
        'name'        => $name,
        'description' => 'Módulo TFD',
        'url'         => '/tfd',
    ], $attributes));
}

function createRequestTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id'       => nextRequestTestModelId(User::class, 'auth'),
        'is_valid' => true,
    ], $attributes));
}

function createRequestTestPermission(string $name, string $guardName = 'api'): Permission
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

    $id = $authRow ? (int) $authRow->id : nextRequestTestModelId(Permission::class, 'auth');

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
            syncRequestAuthSequence('permissions');
        } catch (\Throwable) {
        }
    }

    return $permission;
}

function createRequestProfessionalRecord(int $userId, ?string $typeName = null, array $attributes = []): Professional
{
    $id = nextRequestTestModelId(Professional::class);
    $cnsSeed = str_pad((string) ($id * 1000 + random_int(1, 999)), 12, '0', STR_PAD_LEFT);

    $professional = Professional::forceCreate(array_merge([
        'id'           => $id,
        'user_id'      => $userId,
        'name'         => 'Profissional Teste ' . $id,
        'cns'          => '898' . $cnsSeed,
        'registration' => 'MAT-' . $id . '-' . random_int(100, 999),
    ], $attributes));

    if ($typeName !== null) {
        $relation = $professional->types();
        $foreignKey = $relation->getForeignKeyName();
        $typeConn = $relation->getRelated()->getConnectionName() ?: config('database.default');

        ProfessionalType::on($typeConn)->forceCreate([
            'id'        => nextRequestTestModelId(ProfessionalType::class, $typeConn),
            $foreignKey => $professional->id,
            'type'      => $typeName,
        ]);
    }

    return $professional;
}

function createRequestPatientCareRecord(int $moduleId, int $userId, array $attributes = []): PatientCare
{
    $suffix = (string) random_int(100000, 999999);
    $patientId = nextRequestTestModelId(Patient::class, 'core');

    $patientAttrs = [
        'id'            => $patientId,
        'name'          => 'Paciente Solicitação ' . $suffix,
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

    $careId = nextRequestTestModelId(PatientCare::class, 'core');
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

function createRequestReportRecord(int $patientCareId, array $attributes = []): Report
{
    ensureRequestTestCidsTable();

    $cidId = nextRequestTestModelId(Cid::class, 'pgsql');
    Cid::on('pgsql')->forceCreate([
        'id'          => $cidId,
        'code'        => 'C50.' . random_int(1, 9),
        'description' => 'CID Teste Solicitação',
    ]);

    return Report::forceCreate(array_merge([
        'id'              => nextRequestTestModelId(Report::class),
        'patient_care_id' => $patientCareId,
        'cid_id'          => $cidId,
        'protocol'        => 'PROT-' . random_int(1000, 9999),
        'specialty'       => 'Oncologia',
        'diagnosis'       => 'Diagnóstico clínico',
        'lawsuit'         => false,
        'is_editable'     => true,
        'is_export'       => false,
    ], $attributes));
}

function createRequestHospitalUnityRecord(array $attributes = []): HospitalUnity
{
    $id = nextRequestTestModelId(HospitalUnity::class);
    $cnes = str_pad((string) ($id * 100 + random_int(1, 99)), 7, '0', STR_PAD_LEFT);

    return HospitalUnity::forceCreate(array_merge([
        'id'                      => $id,
        'cnes'                    => $cnes,
        'name'                    => 'Hospital Universitário ' . $id,
        'has_sus_ambulatory_care' => false,
        'has_surgical_center'     => false,
        'has_obstetric_center'    => false,
        'has_neonatal_center'     => false,
        'has_hospital_care'       => false,
        'has_support_services'    => false,
        'has_ambulatory_care'     => false,
    ], $attributes));
}

function createPatientRequestRecord(array $attributes = []): PatientRequest
{
    $reportId = $attributes['report_id'] ?? null;
    $ownerProfessionalId = $attributes['owner_professional_id'] ?? null;

    $moduleId = Module::where('name', 'tfd')->value('id') ?? createRequestTestModule()->id;
    $userId = User::query()->value('id') ?? createRequestTestUser(['module_id' => $moduleId])->id;

    if ($reportId === null) {
        $care = createRequestPatientCareRecord($moduleId, $userId);
        $reportId = createRequestReportRecord($care->id)->id;
    }

    if ($ownerProfessionalId === null) {
        $ownerProfessionalId = Professional::query()->value('id')
            ?? createRequestProfessionalRecord($userId)->id;
    }

    return PatientRequest::forceCreate(array_merge([
        'id'                    => nextRequestTestModelId(PatientRequest::class),
        'report_id'             => $reportId,
        'owner_professional_id' => $ownerProfessionalId,
        'type'                  => 'Tratamento',
        'consultation_date'     => '2026-12-15',
        'observation'           => 'Solicitação de teste',
        'hospital_unity_id'     => $attributes['hospital_unity_id'] ?? null,
        'is_owner_archived'     => false,
        'is_owner_bookmark'     => false,
        'back_to_owner'         => null,
    ], $attributes));
}

function createPatientRequestAttachmentRecord(int $patientRequestId, array $attributes = []): PatientRequestAttachment
{
    return PatientRequestAttachment::forceCreate(array_merge([
        'id'                 => nextRequestTestModelId(PatientRequestAttachment::class),
        'patient_request_id' => $patientRequestId,
        'name'               => 'Anexo Solicitação.pdf',
        'archive_id'         => null,
    ], $attributes));
}

function actingAsRequestTestAuthApi(User $user)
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

describe('Rotas de solicitações (patient-requests) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        syncRequestAuthSequence('permissions');
        ensureRequestTestCidsTable();

        $this->tfdModule = createRequestTestModule(['name' => 'tfd', 'url' => '/tfd']);

        $this->permissions = [
            'list'   => createRequestTestPermission('tfd/solicitação listar', 'api'),
            'create' => createRequestTestPermission('tfd/solicitação criar', 'api'),
            'update' => createRequestTestPermission('tfd/solicitação atualizar', 'api'),
            'delete' => createRequestTestPermission('tfd/solicitação deletar', 'api'),
            'files'  => createRequestTestPermission('tfd/solicitação anexos', 'api'),
        ];

        $this->actor = createRequestTestUser(['module_id' => $this->tfdModule->id]);
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));

        $this->actorProfessional = createRequestProfessionalRecord($this->actor->id);
    });

    it('bloqueia acesso com 400 quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->withToken('invalid-token')
            ->getJson(route('patient-requests.index'))
            ->assertStatus(400);
    });

    it('bloqueia acesso com 403 quando usuário não tem permissão nas rotas de patient-requests', function () {
        $restrictedUser = createRequestTestUser(['module_id' => $this->tfdModule->id]);
        $care = createRequestPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $requestModel = createPatientRequestRecord();
        $attachment = createPatientRequestAttachmentRecord($requestModel->id);

        actingAsRequestTestAuthApi($restrictedUser)->getJson(route('patient-requests.patients.index'))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->getJson(route('patient-requests.patients.reports.index', $care))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->getJson(route('patient-requests.hospital-unities.index'))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->getJson(route('patient-requests.professionals.index'))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->getJson(route('patient-requests.index'))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->getJson(route('patient-requests.archived'))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->postJson(route('patient-requests.store'), [])->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->putJson(route('patient-requests.update', $requestModel), [])->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->deleteJson(route('patient-requests.destroy', $requestModel))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->patchJson(route('patient-requests.halt', $requestModel))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->patchJson(route('patient-requests.archive', $requestModel))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->patchJson(route('patient-requests.process', $requestModel))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->patchJson(route('patient-requests.move-from-processes', $requestModel))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->patchJson(route('patient-requests.move-from-others', $requestModel))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->patchJson(route('patient-requests.move-from-archive', $requestModel))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->patchJson(route('patient-requests.undo', $requestModel))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->patchJson(route('patient-requests.finish-back', $requestModel))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->getJson(route('patient-requests.attachments.index', $requestModel))->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->postJson(route('patient-requests.attachments.store', $requestModel), [])->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->putJson(route('patient-requests.attachments.update', $attachment), [])->assertForbidden();
        actingAsRequestTestAuthApi($restrictedUser)->deleteJson(route('patient-requests.attachments.destroy', $attachment))->assertForbidden();
    });

    it('retorna consultas auxiliares de pacientes, laudos, unidades hospitalares e profissionais', function () {
        $care = createRequestPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $report = createRequestReportRecord($care->id);
        $unity = createRequestHospitalUnityRecord();

        $medUser = createRequestTestUser(['module_id' => $this->tfdModule->id]);
        $medPro = createRequestProfessionalRecord($medUser->id, 'Médico');

        $socUser = createRequestTestUser(['module_id' => $this->tfdModule->id]);
        $socPro = createRequestProfessionalRecord($socUser->id, 'Assistente Social');

        $travUser = createRequestTestUser(['module_id' => $this->tfdModule->id]);
        $travPro = createRequestProfessionalRecord($travUser->id, 'Passagem');

        $costUser = createRequestTestUser(['module_id' => $this->tfdModule->id]);
        $costPro = createRequestProfessionalRecord($costUser->id, 'Ajuda de Custo');

        $patientsIds = collect(
            actingAsRequestTestAuthApi($this->actor)
                ->getJson(route('patient-requests.patients.index'))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($patientsIds)->toContain($care->id);

        $reportsIds = collect(
            actingAsRequestTestAuthApi($this->actor)
                ->getJson(route('patient-requests.patients.reports.index', $care))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($reportsIds)->toContain($report->id);

        $unitiesIds = collect(
            actingAsRequestTestAuthApi($this->actor)
                ->getJson(route('patient-requests.hospital-unities.index'))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($unitiesIds)->toContain($unity->id);

        $professionalsPayload = actingAsRequestTestAuthApi($this->actor)
            ->getJson(route('patient-requests.professionals.index'))
            ->assertOk()
            ->json();

        expect(collect($professionalsPayload['medical_professionals'] ?? [])->pluck('id'))->toContain($medPro->id);
        expect(collect($professionalsPayload['social_professionals'] ?? [])->pluck('id'))->toContain($socPro->id);
        expect(collect($professionalsPayload['travel_professionals'] ?? [])->pluck('id'))->toContain($travPro->id);
        expect(collect($professionalsPayload['cost_assistance_professionals'] ?? [])->pluck('id'))->toContain($costPro->id);
    });

    it('cria, lista ativas/arquivadas, atualiza e exclui solicitações', function () {
        $care = createRequestPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $report = createRequestReportRecord($care->id);
        $unity = createRequestHospitalUnityRecord();

        $storeResponse = actingAsRequestTestAuthApi($this->actor)
            ->postJson(route('patient-requests.store'), [
                'report_id'         => $report->id,
                'type'              => 'Consulta',
                'consultation_date' => '2026-12-20',
                'observation'       => 'Observação inicial',
                'hospital_unity_id' => $unity->id,
            ]);

        if ($storeResponse->status() !== 201) {
            dump('POST patient-requests.store response:', $storeResponse->status(), $storeResponse->json());
        }

        $storeResponse->assertCreated()
            ->assertJson(['message' => 'Solicitação criada com sucesso.']);

        $requestModel = PatientRequest::where('report_id', $report->id)->first();
        expect($requestModel)->not->toBeNull();
        expect((int) $requestModel->owner_professional_id)->toBe($this->actorProfessional->id);
        expect((bool) $requestModel->is_owner_archived)->toBeFalse();

        $activeIds = collect(
            actingAsRequestTestAuthApi($this->actor)
                ->getJson(route('patient-requests.index'))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($activeIds)->toContain($requestModel->id);

        $updateResponse = actingAsRequestTestAuthApi($this->actor)
            ->putJson(route('patient-requests.update', $requestModel), [
                'type'                  => 'Cirurgia',
                'observation'           => 'Observação atualizada',
                'owner_professional_id' => 999999,
            ]);

        if ($updateResponse->status() !== 200) {
            dump('PUT patient-requests.update response:', $updateResponse->status(), $updateResponse->json());
        }

        $updateResponse->assertOk()
            ->assertJson(['message' => 'Solicitação atualizada com sucesso.']);

        $fresh = $requestModel->fresh();
        expect($fresh->type)->toBe('Cirurgia');
        expect($fresh->observation)->toBe('Observação atualizada');
        expect((int) $fresh->owner_professional_id)->toBe($this->actorProfessional->id);

        $requestModel->update(['is_owner_archived' => true]);
        $archivedIds = collect(
            actingAsRequestTestAuthApi($this->actor)
                ->getJson(route('patient-requests.archived'))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($archivedIds)->toContain($requestModel->id);

        actingAsRequestTestAuthApi($this->actor)
            ->deleteJson(route('patient-requests.destroy', $requestModel))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação deletada com sucesso.']);

        expect(PatientRequest::where('id', $requestModel->id)->exists())->toBeFalse();
    });

    it('executa ações de estado, tramitação, movimentação e devolução da solicitação', function () {
        $care = createRequestPatientCareRecord($this->tfdModule->id, $this->actor->id, [
            'is_archived'  => true,
            'back_to_user' => null,
        ]);
        $report = createRequestReportRecord($care->id, ['is_editable' => true]);

        $otherUser = createRequestTestUser(['module_id' => $this->tfdModule->id]);
        $otherPro = createRequestProfessionalRecord($otherUser->id);

        $medUser = createRequestTestUser(['module_id' => $this->tfdModule->id]);
        $medPro = createRequestProfessionalRecord($medUser->id, 'Médico');

        $requestModel = createPatientRequestRecord([
            'report_id'             => $report->id,
            'owner_professional_id' => $otherPro->id,
            'is_owner_archived'     => false,
            'is_owner_bookmark'     => false,
        ]);

        // Sobrestar / desmarcar sobrestado
        actingAsRequestTestAuthApi($this->actor)
            ->patchJson(route('patient-requests.halt', $requestModel))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação marcada em sobrestado.']);
        expect((bool) $requestModel->fresh()->is_owner_bookmark)->toBeTrue();

        actingAsRequestTestAuthApi($this->actor)
            ->patchJson(route('patient-requests.halt', $requestModel))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação desmarcada em sobrestado.']);
        expect((bool) $requestModel->fresh()->is_owner_bookmark)->toBeFalse();

        // Arquivar e restaurar do arquivo
        actingAsRequestTestAuthApi($this->actor)
            ->patchJson(route('patient-requests.archive', $requestModel))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação arquivada com sucesso.']);
        expect((bool) $requestModel->fresh()->is_owner_archived)->toBeTrue();

        actingAsRequestTestAuthApi($this->actor)
            ->patchJson(route('patient-requests.move-from-archive', $requestModel))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação transferida com sucesso.']);
        expect((bool) $requestModel->fresh()->is_owner_archived)->toBeFalse();
        expect((int) $requestModel->fresh()->owner_professional_id)->toBe($this->actorProfessional->id);
        expect($requestModel->fresh()->back_to_owner)->toBe('Retirou do arquivo.');

        // Transferir a partir de "Outros"
        $requestModel->update(['owner_professional_id' => $otherPro->id]);
        actingAsRequestTestAuthApi($this->actor)
            ->patchJson(route('patient-requests.move-from-others', $requestModel))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação transferida com sucesso.']);
        expect((int) $requestModel->fresh()->owner_professional_id)->toBe($this->actorProfessional->id);

        // Tramitar para profissionais e bloquear edição do laudo
        actingAsRequestTestAuthApi($this->actor)
            ->patchJson(route('patient-requests.process', $requestModel), [
                'medical_professional_id' => $medPro->id,
            ])
            ->assertOk()
            ->assertJson(['message' => 'Solicitação tramitada com sucesso.']);
        expect((int) $requestModel->fresh()->medical_professional_id)->toBe($medPro->id);
        expect((bool) $report->fresh()->is_editable)->toBeFalse();

        // Mover de processos limpando profissionais
        actingAsRequestTestAuthApi($this->actor)
            ->patchJson(route('patient-requests.move-from-processes', $requestModel))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação transferida com sucesso.']);
        expect($requestModel->fresh()->medical_professional_id)->toBeNull();

        // Devolver para 'user' e desbloquear laudo
        actingAsRequestTestAuthApi($this->actor)
            ->patchJson(route('patient-requests.undo', $requestModel), [
                'to'     => 'user',
                'reason' => 'Complementar exames',
            ])
            ->assertOk()
            ->assertJson(['message' => 'Solicitação retornada com sucesso.']);
        expect((bool) $report->fresh()->is_editable)->toBeTrue();
        expect($care->fresh()->back_to_user)->toBe('Complementar exames');

        // Devolver para 'owner' e finalizar retorno
        actingAsRequestTestAuthApi($this->actor)
            ->patchJson(route('patient-requests.undo', $requestModel), [
                'to'     => 'owner',
                'reason' => 'Revisar unidade',
            ])
            ->assertOk()
            ->assertJson(['message' => 'Solicitação retornada com sucesso.']);
        expect($requestModel->fresh()->back_to_owner)->toContain('Revisar unidade');

        actingAsRequestTestAuthApi($this->actor)
            ->patchJson(route('patient-requests.finish-back', $requestModel))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação atualizada com sucesso.']);
        expect($requestModel->fresh()->back_to_owner)->toBeNull();
    });

    it('executa CRUD de anexos da solicitação e vincula arquivo no storage', function () {
        $requestModel = createPatientRequestRecord();

        $storeAttResponse = actingAsRequestTestAuthApi($this->actor)
            ->post(route('patient-requests.attachments.store', $requestModel), [
                'name' => 'Encaminhamento.pdf',
                'file' => UploadedFile::fake()->create('encaminhamento.pdf', 12, 'application/pdf'),
            ]);

        if ($storeAttResponse->status() !== 201) {
            dump('POST attachments.store response:', $storeAttResponse->status(), $storeAttResponse->json());
        }

        $storeAttResponse->assertCreated()
            ->assertJson(['message' => 'Anexo criado com sucesso.']);

        $attachment = PatientRequestAttachment::where('patient_request_id', $requestModel->id)->first();
        expect($attachment)->not->toBeNull();
        expect($attachment->archive_id)->not->toBeNull();
        expect(Archive::on('storage')->where('id', $attachment->archive_id)->exists())->toBeTrue();
        $firstArchiveId = $attachment->archive_id;

        actingAsRequestTestAuthApi($this->actor)
            ->getJson(route('patient-requests.attachments.index', $requestModel))
            ->assertOk();

        actingAsRequestTestAuthApi($this->actor)
            ->post(route('patient-requests.attachments.update', $attachment), [
                'name' => 'Encaminhamento Atualizado.pdf',
                'file' => UploadedFile::fake()->create('encaminhamento_v2.pdf', 18, 'application/pdf'),
            ])
            ->assertOk()
            ->assertJson(['message' => 'Anexo atualizado com sucesso.']);

        $updatedAttachment = $attachment->fresh();
        expect($updatedAttachment->name)->toBe('Encaminhamento Atualizado.pdf');
        expect($updatedAttachment->archive_id)->not->toBe($firstArchiveId);

        $previousArchive = Archive::on('storage')->find($firstArchiveId);
        expect((int) $previousArchive?->ref_id)->toBe((int) $updatedAttachment->archive_id);

        actingAsRequestTestAuthApi($this->actor)
            ->deleteJson(route('patient-requests.attachments.destroy', $updatedAttachment))
            ->assertOk()
            ->assertJson(['message' => 'Anexo deletado com sucesso.']);

        expect(PatientRequestAttachment::where('id', $updatedAttachment->id)->exists())->toBeFalse();
    });
});