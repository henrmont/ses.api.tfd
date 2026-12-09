<?php

use App\Models\Archive;
use App\Models\Cid;
use App\Models\Escort;
use App\Models\Module;
use App\Models\Patient;
use App\Models\PatientCare;
use App\Models\PatientCareEscort;
use App\Models\PatientInfo;
use App\Models\Report;
use App\Models\ReportAttachment;
use App\Models\User;
use App\Services\AuditService;
use App\Services\PatientService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function ensurePatientCidTableOnce(): void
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

function nextPatientId(string $modelClass): int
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

function createPatientTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id'          => nextPatientId(Module::class),
        'name'        => $name,
        'description' => 'Módulo TFD',
        'url'         => '/tfd',
    ], $attributes));
}

function createPatientTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id'       => nextPatientId(User::class),
        'is_valid' => true,
    ], $attributes));
}

function createPatientTestPermission(string $name, string $guardName = 'api'): Permission
{
    $existing = Permission::where('name', $name)->where('guard_name', $guardName)->first();
    if ($existing) {
        return $existing;
    }

    return Permission::forceCreate([
        'id'         => nextPatientId(Permission::class),
        'name'       => $name,
        'guard_name' => $guardName,
    ]);
}

function createPatientRecord(array $attributes = []): Patient
{
    $suffix = (string) random_int(100000, 999999);

    return Patient::forceCreate(array_merge([
        'id'            => nextPatientId(Patient::class),
        'name'          => 'Paciente Teste '.$suffix,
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

function createPatientCareRecord(int $moduleId, int $userId, ?Patient $patient = null, array $attributes = []): PatientCare
{
    $patient ??= createPatientRecord();

    return PatientCare::forceCreate(array_merge([
        'id'           => nextPatientId(PatientCare::class),
        'patient_id'   => $patient->id,
        'module_id'    => $moduleId,
        'user_id'      => $userId,
        'is_archived'  => false,
        'is_valid'     => false,
        'back_to_user' => null,
    ], $attributes));
}

function createEscortRecord(array $attributes = []): Escort
{
    $suffix = (string) random_int(100000, 999999);

    return Escort::forceCreate(array_merge([
        'id'              => nextPatientId(Escort::class),
        'name'            => 'Acompanhante Teste '.$suffix,
        'cns'             => '898'.str_pad($suffix, 12, '0'),
        'document'        => '98765'.$suffix,
        'birth_date'      => '1985-03-15',
        'gender'          => 'M',
        'is_same_address' => false,
        'cep'             => '78000000',
        'address'         => 'Rua Acompanhante',
        'number'          => '50',
        'neighborhood'    => 'Centro',
    ], $attributes));
}

function createCidRecord(array $attributes = []): Cid
{
    ensurePatientCidTableOnce();

    $suffix = (string) random_int(100, 999);
    $code = $attributes['code'] ?? ('C'.$suffix.'.'.random_int(0, 9));

    $existing = Cid::where('code', $code)->first();
    if ($existing) {
        return $existing;
    }

    return Cid::forceCreate(array_merge([
        'id'          => nextPatientId(Cid::class),
        'code'        => $code,
        'name'        => 'CID Teste '.$suffix,
        'description' => 'CID Teste '.$suffix,
    ], $attributes));
}

function createReportRecord(int $patientCareId, ?int $cidId = null, array $attributes = []): Report
{
    ensurePatientCidTableOnce();
    $cidId ??= createCidRecord()->id;

    return Report::forceCreate(array_merge([
        'id'              => nextPatientId(Report::class),
        'patient_care_id' => $patientCareId,
        'cid_id'          => $cidId,
        'protocol'        => 'PROT-'.random_int(1000, 9999),
        'specialty'       => 'Oncologia',
        'diagnosis'       => 'Diagnóstico clínico inicial',
        'lawsuit'         => false,
        'is_editable'     => true,
        'is_export'       => false,
    ], $attributes));
}

function createReportAttachmentRecord(int $reportId, array $attributes = []): ReportAttachment
{
    return ReportAttachment::forceCreate(array_merge([
        'id'         => nextPatientId(ReportAttachment::class),
        'report_id'  => $reportId,
        'name'       => 'Anexo Teste.pdf',
        'archive_id' => null,
    ], $attributes));
}

function actingAsPatientTestAuthApi(User $user)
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

describe('Rotas de pacientes (patients) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(PatientService::class);

        $this->tfdModule = createPatientTestModule(['name' => 'tfd', 'url' => '/tfd']);

        app()->bind(PatientService::class, fn ($app) => new PatientService($app->make(AuditService::class)));

        $this->permissions = [
            'list'     => createPatientTestPermission('tfd/paciente listar', 'api'),
            'create'   => createPatientTestPermission('tfd/paciente criar', 'api'),
            'update'   => createPatientTestPermission('tfd/paciente atualizar', 'api'),
            'validate' => createPatientTestPermission('tfd/paciente validar', 'api'),
            'escorts'  => createPatientTestPermission('tfd/paciente acompanhantes', 'api'),
            'reports'  => createPatientTestPermission('tfd/paciente laudos', 'api'),
        ];

        $this->actor = createPatientTestUser([
            'module_id' => $this->tfdModule->id,
        ]);
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
    });

    afterEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(PatientService::class);
    });

    it('bloqueia acesso com 400 quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $care = createPatientCareRecord($this->tfdModule->id, $this->actor->id);

        $this->withToken('invalid-token')
            ->getJson(route('patients.index'))
            ->assertStatus(400);

        $this->withToken('invalid-token')
            ->getJson(route('patients.search', ['cns' => $care->patient->cns]))
            ->assertStatus(400);
    });

    it('bloqueia acesso com 403 quando usuário não tem permissão nas rotas de patients', function () {
        $restrictedUser = createPatientTestUser(['module_id' => $this->tfdModule->id]);
        $care = createPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $escort = createEscortRecord();
        $pivot = PatientCareEscort::forceCreate([
            'id'              => nextPatientId(PatientCareEscort::class),
            'patient_care_id' => $care->id,
            'escort_id'       => $escort->id,
        ]);
        $report = createReportRecord($care->id);
        $attachment = createReportAttachmentRecord($report->id);

        actingAsPatientTestAuthApi($restrictedUser)->getJson(route('patients.index'))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->getJson(route('patients.archived'))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->getJson(route('patients.search'))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->postJson(route('patients.store'), [])->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->putJson(route('patients.update', $care), [])->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->patchJson(route('patients.archive', $care))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->patchJson(route('patients.move-from-archive', $care))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->patchJson(route('patients.move-from-others', $care))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->patchJson(route('patients.validate', $care))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->patchJson(route('patients.finish-back', $care))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->getJson(route('patients.escorts.index', $care))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->getJson(route('patients.escorts.search'))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->postJson(route('patients.escorts.store', $care), [])->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->putJson(route('patients.escorts.update', [$care, $escort]), [])->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->deleteJson(route('patients.escorts.destroy', [$care, $pivot]))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->getJson(route('patients.reports.index', $care))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->getJson(route('patients.cids.index', $care))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->postJson(route('patients.reports.store', $care), [])->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->putJson(route('patients.reports.update', [$care, $report]), [])->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->deleteJson(route('patients.reports.destroy', [$care, $report]))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->getJson(route('patients.reports.attachments.index', [$care, $report]))->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->postJson(route('patients.reports.attachments.store', [$care, $report]), [])->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->putJson(route('patients.reports.attachments.update', [$care, $report, $attachment]), [])->assertForbidden();
        actingAsPatientTestAuthApi($restrictedUser)->deleteJson(route('patients.reports.attachments.destroy', [$care, $report, $attachment]))->assertForbidden();
    });

    it('lista pacientes ativos e arquivados apenas do módulo TFD', function () {
        $otherModule = createPatientTestModule(['name' => 'outro-modulo', 'url' => '/outro']);

        $activeTfd = createPatientCareRecord($this->tfdModule->id, $this->actor->id, null, ['is_archived' => false]);
        $archivedTfd = createPatientCareRecord($this->tfdModule->id, $this->actor->id, null, ['is_archived' => true]);
        $otherActive = createPatientCareRecord($otherModule->id, $this->actor->id, null, ['is_archived' => false]);
        $otherArchived = createPatientCareRecord($otherModule->id, $this->actor->id, null, ['is_archived' => true]);

        $activeIds = collect(
            actingAsPatientTestAuthApi($this->actor)->getJson(route('patients.index'))->assertOk()->json()
        )->pluck('id');

        expect($activeIds)
            ->toContain($activeTfd->id)
            ->not->toContain($archivedTfd->id, $otherActive->id, $otherArchived->id);

        $archivedIds = collect(
            actingAsPatientTestAuthApi($this->actor)->getJson(route('patients.archived'))->assertOk()->json()
        )->pluck('id');

        expect($archivedIds)
            ->toContain($archivedTfd->id)
            ->not->toContain($activeTfd->id, $otherActive->id, $otherArchived->id);
    });

    it('busca paciente por cns ou document e retorna 422 sem parâmetros', function () {
        $patient = createPatientRecord([
            'cns'      => '700000111222333',
            'document' => '11122233344',
        ]);
        createPatientCareRecord($this->tfdModule->id, $this->actor->id, $patient);

        actingAsPatientTestAuthApi($this->actor)
            ->getJson(route('patients.search'))
            ->assertUnprocessable()
            ->assertJson(['message' => 'Informe o parâmetro cns ou document para busca.']);

        $byCns = actingAsPatientTestAuthApi($this->actor)
            ->getJson(route('patients.search', ['cns' => '700.0001.1122.2333']))
            ->assertOk();

        expect((int) $byCns->json('id'))->toBe($patient->id);
        expect((bool) $byCns->json('exists_in_tfd'))->toBeTrue();

        $byDoc = actingAsPatientTestAuthApi($this->actor)
            ->getJson(route('patients.search', ['document' => '111.222.333-44']))
            ->assertOk();

        expect((int) $byDoc->json('id'))->toBe($patient->id);
    });

    it('cria paciente com higienização de dígitos, PatientInfo e anexos', function () {
        $cns = '700555666777888';
        $document = '33344455566';

        $payload = [
            'name'           => 'Maria Silva Teste',
            'cns'            => '700.5556.6677.7888',
            'document_type'  => 'CPF',
            'document'       => '333.444.555-66',
            'birth_date'     => '1990-05-10',
            'gender'         => 'F',
            'race'           => 'Parda',
            'phone'          => '(65) 3322-1100',
            'cell_phone'     => '(65) 99988-7766',
            'cep'            => '78.000-000',
            'address'        => 'Rua das Flores',
            'number'         => '123',
            'neighborhood'   => 'Centro',
            'city'           => 'Cuiabá',
            'state'          => 'MT',
            'observation'    => 'Observação inicial',
            'control_number' => 1001,
            'sigadoc'        => 'SIG-2026-001',
            'file_cns'       => UploadedFile::fake()->create('cns.pdf', 10, 'application/pdf'),
            'file_sigadoc'   => UploadedFile::fake()->create('sigadoc.pdf', 10, 'application/pdf'),
        ];

        $response = actingAsPatientTestAuthApi($this->actor)
            ->post(route('patients.store'), $payload);

        if ($response->status() !== 201) {
            $this->fail('patients.store retornou '.$response->status().': '.json_encode($response->json()));
        }

        $response->assertCreated()
            ->assertJson(['message' => 'Paciente cadastrado com sucesso.']);

        $patient = Patient::where('cns', $cns)->first();
        expect($patient)->not->toBeNull();
        expect($patient->document)->toBe($document);
        expect($patient->phone)->toBe('6533221100');
        expect($patient->cell_phone)->toBe('65999887766');
        expect($patient->cep)->toBe('78000000');
        expect($patient->file_cns_id)->not->toBeNull();
        expect(Archive::on('storage')->where('id', $patient->file_cns_id)->exists())->toBeTrue();

        $patientInfo = PatientInfo::where('patient_id', $patient->id)->first();
        expect($patientInfo)->not->toBeNull();
        expect((int) $patientInfo->control_number)->toBe(1001);
        expect($patientInfo->file_sigadoc_id)->not->toBeNull();
        expect(Archive::on('storage')->where('id', $patientInfo->file_sigadoc_id)->exists())->toBeTrue();

        $care = PatientCare::where('patient_id', $patient->id)->first();
        expect($care)->not->toBeNull();
        expect((int) $care->module_id)->toBeGreaterThan(0);
        expect((int) $care->user_id)->toBeGreaterThan(0);
    });

    it('atualiza dados do paciente e do PatientInfo no atendimento', function () {
        $cns = '700555666777999';
        $document = '33344455577';
        $patient = createPatientRecord([
            'name'     => 'Maria Silva Original',
            'cns'      => $cns,
            'document' => $document,
        ]);
        $care = createPatientCareRecord($this->tfdModule->id, $this->actor->id, $patient);
        $patientInfo = PatientInfo::forceCreate([
            'id'             => nextPatientId(PatientInfo::class),
            'patient_id'     => $patient->id,
            'control_number' => 1001,
            'sigadoc'        => 'SIG-2026-001',
            'observation'    => 'Observação inicial',
        ]);

        $updateResponse = actingAsPatientTestAuthApi($this->actor)
            ->put(route('patients.update', $care->id), [
                'name'           => 'Maria Silva Atualizada',
                'cns'            => $cns,
                'document_type'  => 'CPF',
                'document'       => $document,
                'birth_date'     => '1990-05-10',
                'gender'         => 'F',
                'race'           => 'Parda',
                'cep'            => '78000000',
                'address'        => 'Rua das Flores',
                'number'         => '123',
                'neighborhood'   => 'Centro',
                'observation'    => 'Observação atualizada',
                'control_number' => 1002,
                'sigadoc'        => 'SIG-2026-002',
            ]);

        if ($updateResponse->status() !== 200) {
            $this->fail('patients.update retornou '.$updateResponse->status().': '.json_encode($updateResponse->json()));
        }

        $updateResponse->assertOk()
            ->assertJson(['message' => 'Paciente atualizado com sucesso.']);

        expect((int) $patientInfo->fresh()->control_number)->toBe(1002);
        expect($patientInfo->fresh()->sigadoc)->toBe('SIG-2026-002');
    });

    it('executa transições de estado do atendimento', function () {
        $otherUser = createPatientTestUser(['module_id' => $this->tfdModule->id]);
        $care = createPatientCareRecord($this->tfdModule->id, $otherUser->id, null, [
            'is_archived'  => false,
            'is_valid'     => false,
            'back_to_user' => 'Aguardando parecer',
        ]);

        actingAsPatientTestAuthApi($this->actor)
            ->patchJson(route('patients.archive', $care))
            ->assertOk()
            ->assertJson(['message' => 'Paciente arquivado com sucesso.']);
        expect((bool) $care->fresh()->is_archived)->toBeTrue();

        actingAsPatientTestAuthApi($this->actor)
            ->patchJson(route('patients.move-from-archive', $care))
            ->assertOk()
            ->assertJson(['message' => 'Paciente transferido para sua caixa.']);
        expect((bool) $care->fresh()->is_archived)->toBeFalse();
        expect((int) $care->fresh()->user_id)->toBe($this->actor->id);
        expect($care->fresh()->back_to_user)->toBe('Retirou do arquivo');

        $care->update(['user_id' => $otherUser->id]);
        actingAsPatientTestAuthApi($this->actor)
            ->patchJson(route('patients.move-from-others', $care))
            ->assertOk()
            ->assertJson(['message' => 'Paciente transferido para sua caixa.']);
        expect((int) $care->fresh()->user_id)->toBe($this->actor->id);

        actingAsPatientTestAuthApi($this->actor)
            ->patchJson(route('patients.validate', $care))
            ->assertOk()
            ->assertJson(['message' => 'Paciente validado com sucesso.']);
        expect((bool) $care->fresh()->is_valid)->toBeTrue();

        actingAsPatientTestAuthApi($this->actor)
            ->patchJson(route('patients.validate', $care))
            ->assertOk()
            ->assertJson(['message' => 'Paciente invalidado com sucesso.']);
        expect((bool) $care->fresh()->is_valid)->toBeFalse();

        actingAsPatientTestAuthApi($this->actor)
            ->patchJson(route('patients.finish-back', $care))
            ->assertOk()
            ->assertJson(['message' => 'Retorno finalizado com sucesso.']);
        expect($care->fresh()->back_to_user)->toBeNull();
    });

    it('busca, cria, atualiza e exclui acompanhantes vinculados ao atendimento', function () {
        $patient = createPatientRecord([
            'cep'             => '78.200-100',
            'address'         => 'Av. do Paciente',
            'number'          => '400',
            'complement'      => 'Casa B',
            'neighborhood'    => 'Jardim',
            'city'            => 'Cuiabá',
            'state'           => 'MT',
            'file_address_id' => 999,
        ]);
        $care = createPatientCareRecord($this->tfdModule->id, $this->actor->id, $patient);

        actingAsPatientTestAuthApi($this->actor)
            ->getJson(route('patients.escorts.search'))
            ->assertUnprocessable();

        actingAsPatientTestAuthApi($this->actor)
            ->postJson(route('patients.escorts.store', $care), [
                'name'            => 'João Acompanhante',
                'cns'             => '898.1112.2233.3444',
                'document'        => '444.555.666-77',
                'relation'        => 'Cônjuge',
                'birth_date'      => '1985-03-15',
                'gender'          => 'M',
                'is_same_address' => false,
                'cep'             => '78.100-000',
                'address'         => 'Rua Acompanhante',
                'number'          => '50',
                'neighborhood'    => 'Centro',
            ])
            ->assertCreated()
            ->assertJson(['message' => 'Acompanhante criado com sucesso.']);

        $escort = Escort::where('cns', '898111222333444')->first();
        expect($escort)->not->toBeNull();
        expect($escort->cep)->toBe('78100000');

        $byCns = actingAsPatientTestAuthApi($this->actor)
            ->getJson(route('patients.escorts.search', ['cns' => '898111222333444']))
            ->assertOk();
        expect((int) $byCns->json('id'))->toBe($escort->id);

        $indexResponse = actingAsPatientTestAuthApi($this->actor)
            ->getJson(route('patients.escorts.index', $care))
            ->assertOk();
        expect(collect($indexResponse->json())->pluck('id'))->toContain($escort->id);

        actingAsPatientTestAuthApi($this->actor)
            ->putJson(route('patients.escorts.update', [$care, $escort]), [
                'name'            => 'João Acompanhante Editado',
                'cns'             => '898111222333444',
                'document'        => '44455566677',
                'relation'        => 'Filho',
                'birth_date'      => '1985-03-15',
                'gender'          => 'M',
                'is_same_address' => false,
                'cep'             => '78100000',
                'address'         => 'Rua Acompanhante',
                'number'          => '50',
                'neighborhood'    => 'Centro',
            ])
            ->assertOk()
            ->assertJson(['message' => 'Acompanhante atualizado com sucesso.']);
        expect($escort->fresh()->name)->toBe('João Acompanhante Editado');

        actingAsPatientTestAuthApi($this->actor)
            ->putJson(route('patients.escorts.update', [$care, $escort]), [
                'name'            => 'João Acompanhante Mesmo Endereço',
                'cns'             => '898111222333444',
                'document'        => '44455566677',
                'relation'        => 'Filho',
                'birth_date'      => '1985-03-15',
                'gender'          => 'M',
                'is_same_address' => true,
            ])
            ->assertOk()
            ->assertJson(['message' => 'Acompanhante atualizado com sucesso.']);

        $sameAddressEscort = $escort->fresh();
        expect((bool) $sameAddressEscort->is_same_address)->toBeTrue();
        expect($sameAddressEscort->cep)->toBe('78200100');
        expect($sameAddressEscort->address)->toBe('Av. do Paciente');
        expect((string) $sameAddressEscort->number)->toBe('400');
        expect((int) $sameAddressEscort->file_address_id)->toBe(999);

        $pivot = PatientCareEscort::where('patient_care_id', $care->id)
            ->where('escort_id', $escort->id)
            ->first();
        expect($pivot)->not->toBeNull();

        actingAsPatientTestAuthApi($this->actor)
            ->deleteJson(route('patients.escorts.destroy', [$care, $pivot]))
            ->assertOk()
            ->assertJson(['message' => 'Acompanhante deletado com sucesso.']);

        expect(PatientCareEscort::where('id', $pivot->id)->exists())->toBeFalse();
    });

    it('lista CIDs disponíveis e executa CRUD de laudos e anexos', function () {
        $care = createPatientCareRecord($this->tfdModule->id, $this->actor->id);
        $cid1 = createCidRecord(['code' => 'C50.9']);
        $cid2 = createCidRecord(['code' => 'I10']);

        actingAsPatientTestAuthApi($this->actor)
            ->postJson(route('patients.reports.store', $care), [
                'protocol'  => 'PROT-001',
                'specialty' => 'Cardiologia',
                'cid_id'    => $cid1->id,
                'lawsuit'   => true,
                'diagnosis' => 'Hipertensão arterial',
            ])
            ->assertCreated()
            ->assertJson(['message' => 'Laudo criado com sucesso.']);

        $report = Report::where('patient_care_id', $care->id)->where('cid_id', $cid1->id)->first();
        expect($report)->not->toBeNull();
        expect((bool) $report->lawsuit)->toBeTrue();
        expect((bool) $report->is_editable)->toBeTrue();

        $availableCidIds = collect(
            actingAsPatientTestAuthApi($this->actor)
                ->getJson(route('patients.cids.index', $care))
                ->assertOk()
                ->json()
        )->pluck('id');
        expect($availableCidIds)->toContain($cid2->id)->not->toContain($cid1->id);

        $reportsList = actingAsPatientTestAuthApi($this->actor)
            ->getJson(route('patients.reports.index', $care))
            ->assertOk()
            ->json();
        expect(collect($reportsList)->pluck('id'))->toContain($report->id);

        actingAsPatientTestAuthApi($this->actor)
            ->putJson(route('patients.reports.update', [$care, $report]), [
                'protocol'  => 'PROT-001-ALT',
                'specialty' => 'Cardiologia Clínica',
                'cid_id'    => $cid1->id,
                'lawsuit'   => false,
                'diagnosis' => 'Diagnóstico atualizado',
            ])
            ->assertOk()
            ->assertJson(['message' => 'Laudo atualizado com sucesso.']);
        expect($report->fresh()->protocol)->toBe('PROT-001-ALT');

        actingAsPatientTestAuthApi($this->actor)
            ->post(route('patients.reports.attachments.store', [$care, $report]), [
                'name' => 'Laudo Médico.pdf',
                'file' => UploadedFile::fake()->create('laudo.pdf', 15, 'application/pdf'),
            ])
            ->assertCreated()
            ->assertJson(['message' => 'Anexo criado com sucesso.']);

        $attachment = ReportAttachment::where('report_id', $report->id)->first();
        expect($attachment)->not->toBeNull();
        expect($attachment->archive_id)->not->toBeNull();
        $firstArchiveId = $attachment->archive_id;

        actingAsPatientTestAuthApi($this->actor)
            ->getJson(route('patients.reports.attachments.index', [$care, $report]))
            ->assertOk();

        actingAsPatientTestAuthApi($this->actor)
            ->post(route('patients.reports.attachments.update', [$care, $report, $attachment]), [
                'name' => 'Laudo Médico Revisado.pdf',
                'file' => UploadedFile::fake()->create('laudo_v2.pdf', 20, 'application/pdf'),
            ])
            ->assertOk()
            ->assertJson(['message' => 'Anexo atualizado com sucesso.']);

        $updatedAttachment = $attachment->fresh();
        expect($updatedAttachment->name)->toBe('Laudo Médico Revisado.pdf');
        expect($updatedAttachment->archive_id)->not->toBe($firstArchiveId);

        $previousArchive = Archive::on('storage')->find($firstArchiveId);
        expect((int) $previousArchive->ref_id)->toBe((int) $updatedAttachment->archive_id);

        actingAsPatientTestAuthApi($this->actor)
            ->deleteJson(route('patients.reports.attachments.destroy', [$care, $report, $updatedAttachment]))
            ->assertOk()
            ->assertJson(['message' => 'Anexo deletado com sucesso.']);

        expect(ReportAttachment::where('id', $updatedAttachment->id)->exists())->toBeFalse();
    });
});