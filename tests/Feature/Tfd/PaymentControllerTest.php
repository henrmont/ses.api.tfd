<?php

use App\Models\BudgetAllocation;
use App\Models\Cid;
use App\Models\CostAssistance;
use App\Models\Module;
use App\Models\Patient;
use App\Models\PatientCare;
use App\Models\PatientRequest;
use App\Models\Payment;
use App\Models\Professional;
use App\Models\Report;
use App\Models\Travel;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function syncPaymentAuthSequence(string $table): void
{
    try {
        DB::connection('auth')->statement(
            "SELECT setval(pg_get_serial_sequence('{$table}', 'id'), GREATEST(COALESCE((SELECT MAX(id) FROM {$table}), 1), 1), true)"
        );
    } catch (\Throwable) {
    }
}

function ensurePaymentTestCidsTable(): void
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

function nextPaymentTestModelId(string $modelClass, ?string $preferredConnection = null): int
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

function createPaymentTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id'          => nextPaymentTestModelId(Module::class, 'auth'),
        'name'        => $name,
        'description' => 'Módulo TFD',
        'url'         => '/tfd',
    ], $attributes));
}

function createPaymentTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id'       => nextPaymentTestModelId(User::class, 'auth'),
        'is_valid' => true,
    ], $attributes));
}

function createPaymentTestPermission(string $name, string $guardName = 'api'): Permission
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

    $id = $authRow ? (int) $authRow->id : nextPaymentTestModelId(Permission::class, 'auth');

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
            syncPaymentAuthSequence('permissions');
        } catch (\Throwable) {
        }
    }

    return $permission;
}

function createPaymentProfessionalRecord(int $userId, array $attributes = []): Professional
{
    $id = nextPaymentTestModelId(Professional::class);
    $cnsSeed = str_pad((string) ($id * 1000 + random_int(1, 999)), 12, '0', STR_PAD_LEFT);

    return Professional::forceCreate(array_merge([
        'id'           => $id,
        'user_id'      => $userId,
        'name'         => 'Profissional Pagamento ' . $id,
        'cns'          => '898' . $cnsSeed,
        'registration' => 'MAT-PAG-' . $id . '-' . random_int(100, 999),
    ], $attributes));
}

function createPaymentPatientRecord(array $attributes = []): Patient
{
    $suffix = (string) random_int(100000, 999999);
    $patientId = nextPaymentTestModelId(Patient::class, 'core');

    $patientAttrs = array_merge([
        'id'            => $patientId,
        'name'          => 'Paciente Pagamento ' . $suffix,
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

function createPaymentPatientCareRecord(?int $moduleId = null, ?int $userId = null, ?int $patientId = null, array $attributes = []): PatientCare
{
    $moduleId ??= Module::where('name', 'tfd')->value('id') ?? createPaymentTestModule()->id;
    $userId ??= User::query()->value('id') ?? createPaymentTestUser(['module_id' => $moduleId])->id;
    $patientId ??= createPaymentPatientRecord()->id;

    $careId = nextPaymentTestModelId(PatientCare::class, 'core');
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

function createPaymentReportRecord(?int $patientCareId = null, array $attributes = []): Report
{
    ensurePaymentTestCidsTable();

    $patientCareId ??= createPaymentPatientCareRecord()->id;

    $cidId = nextPaymentTestModelId(Cid::class, 'pgsql');
    Cid::on('pgsql')->forceCreate([
        'id'          => $cidId,
        'code'        => 'C50.' . random_int(1, 9),
        'description' => 'CID Teste Pagamentos',
    ]);

    return Report::forceCreate(array_merge([
        'id'              => nextPaymentTestModelId(Report::class),
        'patient_care_id' => $patientCareId,
        'cid_id'          => $cidId,
        'protocol'        => 'PROT-PAG-' . random_int(1000, 9999) . '-' . nextPaymentTestModelId(Report::class),
        'specialty'       => 'Oncologia',
        'diagnosis'       => 'Diagnóstico clínico',
        'lawsuit'         => false,
        'is_editable'     => true,
        'is_export'       => false,
    ], $attributes));
}

function createPaymentPatientRequestRecord(array $attributes = []): PatientRequest
{
    $reportId = $attributes['report_id'] ?? createPaymentReportRecord()->id;
    $moduleId = Module::where('name', 'tfd')->value('id') ?? createPaymentTestModule()->id;
    $userId = User::query()->value('id') ?? createPaymentTestUser(['module_id' => $moduleId])->id;
    $ownerProfessionalId = $attributes['owner_professional_id']
        ?? Professional::query()->value('id')
        ?? createPaymentProfessionalRecord($userId)->id;

    return PatientRequest::forceCreate(array_merge([
        'id'                      => nextPaymentTestModelId(PatientRequest::class),
        'report_id'               => $reportId,
        'owner_professional_id'   => $ownerProfessionalId,
        'type'                    => 'Agendamento',
        'consultation_date'       => '2026-12-15',
        'observation'             => 'Solicitação de pagamento',
        'back_to_cost_assistance' => null,
        'back_to_owner'           => null,
        'back_to_medical'         => null,
        'back_to_social'          => null,
        'back_to_travel'          => null,
    ], $attributes));
}

function createPaymentBudgetAllocationRecord(array $attributes = []): BudgetAllocation
{
    $id = nextPaymentTestModelId(BudgetAllocation::class);

    return BudgetAllocation::forceCreate(array_merge([
        'id'                    => $id,
        'program'               => 'Programa TFD ' . $id,
        'active_project'        => 'Projeto Ativo ' . $id,
        'nature_of_expenditure' => '339030',
        'source'                => 'Fonte 1500',
    ], $attributes));
}

function createPaymentCostAssistanceRecord(int $patientRequestId, array $attributes = []): CostAssistance
{
    $id = nextPaymentTestModelId(CostAssistance::class);

    return CostAssistance::forceCreate(array_merge([
        'id'                 => $id,
        'patient_request_id' => $patientRequestId,
        'name'               => 'Ajuda de Custo ' . $id,
        'type'               => 'Paciente',
    ], $attributes));
}

function createPaymentTravelRecord(int $patientRequestId, array $attributes = []): Travel
{
    $id = nextPaymentTestModelId(Travel::class);

    return Travel::forceCreate(array_merge([
        'id'                 => $id,
        'patient_request_id' => $patientRequestId,
        'transportation'     => 'Terrestre',
    ], $attributes));
}

function createPaymentRecord(array $attributes = []): Payment
{
    $patientRequestId = $attributes['patient_request_id'] ?? createPaymentPatientRequestRecord()->id;
    $costAssistanceId = $attributes['cost_assistance_id']
        ?? createPaymentCostAssistanceRecord($patientRequestId)->id;
    $travelId = $attributes['travel_id']
        ?? createPaymentTravelRecord($patientRequestId)->id;
    $moduleId = Module::where('name', 'tfd')->value('id') ?? createPaymentTestModule()->id;
    $userId = User::query()->value('id') ?? createPaymentTestUser(['module_id' => $moduleId])->id;
    $paymentProfessionalId = array_key_exists('payment_professional_id', $attributes)
        ? $attributes['payment_professional_id']
        : (Professional::query()->value('id') ?? createPaymentProfessionalRecord($userId)->id);
    $id = nextPaymentTestModelId(Payment::class);

    return Payment::forceCreate(array_merge([
        'id'                      => $id,
        'patient_request_id'      => $patientRequestId,
        'cost_assistance_id'      => $costAssistanceId,
        'travel_id'               => $travelId,
        'payment_professional_id' => $paymentProfessionalId,
        'is_payment_archived'     => false,
        'is_payment_bookmark'     => false,
        'sigadoc'                 => null,
        'creditor'                => null,
        'document_number'         => null,
    ], $attributes));
}

function actingAsPaymentTestAuthApi(User $user)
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

describe('Rotas, controller e service de pagamentos (payments) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        syncPaymentAuthSequence('permissions');
        ensurePaymentTestCidsTable();

        $this->tfdModule = createPaymentTestModule(['name' => 'tfd', 'url' => '/tfd']);

        $this->permissions = [
            'list'   => createPaymentTestPermission('tfd/pagamento listar', 'api'),
            'update' => createPaymentTestPermission('tfd/pagamento atualizar', 'api'),
        ];

        $this->actor = createPaymentTestUser(['module_id' => $this->tfdModule->id]);
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
        $this->actorProfessional = createPaymentProfessionalRecord($this->actor->id);
    });

    it('bloqueia acesso com 400 quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->withToken('invalid-token')
            ->getJson(route('payments.index'))
            ->assertStatus(400);
    });

    it('bloqueia acesso com 403 quando usuário não tem permissão nas rotas de payments', function () {
        $restrictedUser = createPaymentTestUser(['module_id' => $this->tfdModule->id]);
        $payment = createPaymentRecord();
        $patientRequest = createPaymentPatientRequestRecord();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->getJson(route('payments.index'))
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->getJson(route('payments.archived'))
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->patchJson(route('payments.update', ['payment' => $payment->id]), [])
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->patchJson(route('payments.halt', ['payment' => $payment->id]))
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->patchJson(route('payments.archive', ['payment' => $payment->id]))
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->patchJson(route('payments.move-from-archive', ['payment' => $payment->id]))
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->patchJson(route('payments.move-from-others', ['payment' => $payment->id]))
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->patchJson(route('payments.patient-requests.undo', ['patient_request' => $patientRequest->id]), [])
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->get(route('payments.download-merged-pdf', ['payment' => $payment->id]))
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->get(route('payments.download-memo-pdf', ['payment' => $payment->id]))
            ->assertForbidden();
    });

    it('lista pagamentos pendentes filtrando solicitações válidas e retorna dotação orçamentária', function () {
        $budget = createPaymentBudgetAllocationRecord();

        $validRequest = createPaymentPatientRequestRecord([
            'back_to_cost_assistance' => null,
            'back_to_owner'           => null,
            'back_to_medical'         => null,
            'back_to_social'          => null,
            'back_to_travel'          => null,
        ]);

        $backRequest = createPaymentPatientRequestRecord([
            'back_to_medical' => 'Devolvido',
        ]);

        $activePayment = createPaymentRecord([
            'patient_request_id'  => $validRequest->id,
            'is_payment_archived' => false,
        ]);

        createPaymentRecord([
            'patient_request_id'  => $validRequest->id,
            'is_payment_archived' => true,
        ]);

        createPaymentRecord([
            'patient_request_id'  => $backRequest->id,
            'is_payment_archived' => false,
        ]);

        $response = actingAsPaymentTestAuthApi($this->actor)
            ->getJson(route('payments.index'))
            ->assertOk()
            ->assertJsonStructure([
                'payments',
                'budget_allocation',
            ]);

        $ids = collect($response->json('payments'))->pluck('id');
        expect($ids)->toContain($activePayment->id)
            ->and($ids)->toHaveCount(1)
            ->and($response->json('budget_allocation.id'))->toBe($budget->id);
    });

    it('lista pagamentos arquivados filtrando solicitações válidas e retorna dotação orçamentária', function () {
        $budget = createPaymentBudgetAllocationRecord();

        $validRequest = createPaymentPatientRequestRecord([
            'back_to_cost_assistance' => null,
            'back_to_owner'           => null,
            'back_to_medical'         => null,
            'back_to_social'          => null,
            'back_to_travel'          => null,
        ]);

        $archivedPayment = createPaymentRecord([
            'patient_request_id'  => $validRequest->id,
            'is_payment_archived' => true,
        ]);

        createPaymentRecord([
            'patient_request_id'  => $validRequest->id,
            'is_payment_archived' => false,
        ]);

        $response = actingAsPaymentTestAuthApi($this->actor)
            ->getJson(route('payments.archived'))
            ->assertOk()
            ->assertJsonStructure([
                'payments',
                'budget_allocation',
            ]);

        $ids = collect($response->json('payments'))->pluck('id');
        expect($ids)->toContain($archivedPayment->id)
            ->and($ids)->toHaveCount(1)
            ->and($response->json('budget_allocation.id'))->toBe($budget->id);
    });

    it('atualiza dados do pagamento, alterna sobrestado, arquiva, move do arquivo e move de outros', function () {
        $otherProfessional = createPaymentProfessionalRecord(
            createPaymentTestUser(['module_id' => $this->tfdModule->id])->id
        );

        $payment = createPaymentRecord([
            'is_payment_bookmark'     => false,
            'is_payment_archived'     => false,
            'payment_professional_id' => $otherProfessional->id,
        ]);

        actingAsPaymentTestAuthApi($this->actor)
            ->patchJson(route('payments.update', ['payment' => $payment->id]), [
                'sigadoc'         => 'SIG-2026-10',
                'creditor'        => 'CRED-2026',
                'document_number' => 'DOC-2026',
            ])
            ->assertOk()
            ->assertJson(['message' => 'Pagamento atualizado com sucesso.']);

        expect($payment->fresh())
            ->sigadoc->toBe('SIG-2026-10')
            ->creditor->toBe('CRED-2026')
            ->document_number->toBe('DOC-2026');

        actingAsPaymentTestAuthApi($this->actor)
            ->patchJson(route('payments.halt', ['payment' => $payment->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação marcada em sobrestado.']);

        expect($payment->fresh()->is_payment_bookmark)->toBeTruthy();

        actingAsPaymentTestAuthApi($this->actor)
            ->patchJson(route('payments.halt', ['payment' => $payment->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação desmarcada em sobrestado.']);

        expect($payment->fresh()->is_payment_bookmark)->toBeFalsy();

        actingAsPaymentTestAuthApi($this->actor)
            ->patchJson(route('payments.archive', ['payment' => $payment->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação arquivada com sucesso.']);

        expect($payment->fresh()->is_payment_archived)->toBeTruthy();

        actingAsPaymentTestAuthApi($this->actor)
            ->patchJson(route('payments.move-from-archive', ['payment' => $payment->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação retirada do arquivo.']);

        expect($payment->fresh()->is_payment_archived)->toBeFalsy();

        actingAsPaymentTestAuthApi($this->actor)
            ->patchJson(route('payments.move-from-others', ['payment' => $payment->id]))
            ->assertOk()
            ->assertJson(['message' => 'Solicitação transferida com sucesso.']);

        expect($payment->fresh()->payment_professional_id)->toBe($this->actorProfessional->id);
    });

    it('retorna 400, registra log e faz rollback quando ocorre exceção na transação', function () {
        Log::spy();

        $payment = createPaymentRecord([
            'is_payment_bookmark' => false,
        ]);

        $dispatcher = Payment::getEventDispatcher();
        Payment::setEventDispatcher(new Dispatcher());
        Payment::updating(function () {
            throw new \RuntimeException('Falha forçada no pagamento');
        });

        $service = app(PaymentService::class);
        $response = $service->haltedPayment($payment);

        Payment::setEventDispatcher($dispatcher);

        expect($response->getStatusCode())->toBe(JsonResponse::HTTP_BAD_REQUEST)
            ->and($response->getData(true)['message'])->toBe('Falha forçada no pagamento')
            ->and($payment->fresh()->is_payment_bookmark)->toBeFalsy();

        Log::shouldHaveReceived('error')->once();
    });
});