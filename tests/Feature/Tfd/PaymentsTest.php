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
use App\Services\AuditService;
use App\Services\PDFBuilderService;
use App\Services\PatientRequestService;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function resolvePaymentRoute(array $candidates, ?string $controllerAction = null): ?string
{
    foreach ($candidates as $name) {
        if (Route::has($name)) {
            return $name;
        }
    }

    if ($controllerAction !== null) {
        foreach (Route::getRoutes() as $route) {
            $actionName = $route->getActionName();
            if ($actionName === $controllerAction || str_ends_with($actionName, '\\' . $controllerAction)) {
                $name = $route->getName();
                if ($name) {
                    return $name;
                }
            }
        }
    }

    return null;
}

function sendPaymentNamedRoute($client, ?string $routeName, array $parameters = [], array $payload = [])
{
    if (! $routeName || ! Route::has($routeName)) {
        return null;
    }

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

function paymentRoutesMap(): array
{
    return [
        'index' => resolvePaymentRoute([
            'payments.index',
            'payments.get-payments',
        ], 'PaymentController@getPayments'),
        'archived' => resolvePaymentRoute([
            'payments.archived',
            'payments.get-archive-payments',
        ], 'PaymentController@getArchivePayments'),
        'halt' => resolvePaymentRoute([
            'payments.halt',
            'payments.halted-payment',
        ], 'PaymentController@haltedPayment'),
        'update' => resolvePaymentRoute([
            'payments.update',
            'payments.update-payment',
        ], 'PaymentController@updatePayment'),
        'undo' => resolvePaymentRoute([
            'payments.undo',
            'payments.patient-requests.undo',
            'payments.undo-patient-request',
        ], 'PaymentController@undoPatientRequest'),
        'archive' => resolvePaymentRoute([
            'payments.archive',
            'payments.archive-payment',
        ], 'PaymentController@archivePayment'),
        'move_from_archive' => resolvePaymentRoute([
            'payments.move-from-archive',
            'payments.move-payment-from-archive',
        ], 'PaymentController@movePaymentFromArchive'),
        'move_from_others' => resolvePaymentRoute([
            'payments.move-from-others',
            'payments.move-payment-from-others',
        ], 'PaymentController@movePaymentFromOthers'),
        'merged_pdf' => resolvePaymentRoute([
            'payments.merged-pdf',
            'payments.download-merged-pdf',
        ], 'PaymentController@downloadMergedPdf'),
        'memo_pdf' => resolvePaymentRoute([
            'payments.memo-pdf',
            'payments.download-memo-pdf',
        ], 'PaymentController@downloadMemoPdf'),
    ];
}

function ensurePaymentTestTablesOnce(): void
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

function nextPaymentId(string $modelClass): int
{
    static $seq = 9000;
    $seq++;

    $maxDefault = 0;
    try {
        $maxDefault = (int) $modelClass::max('id');
    } catch (\Throwable) {
        $maxDefault = 0;
    }

    return max($seq, $maxDefault + 1);
}

function createPaymentTestModule(array $attributes = []): Module
{
    $name = $attributes['name'] ?? 'tfd';
    $existing = Module::where('name', $name)->first();
    if ($existing) {
        return $existing;
    }

    return Module::forceCreate(array_merge([
        'id' => nextPaymentId(Module::class),
        'name' => $name,
        'description' => 'Módulo TFD',
        'url' => '/tfd',
    ], $attributes));
}

function createPaymentTestUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'id' => nextPaymentId(User::class),
        'is_valid' => true,
    ], $attributes));
}

function createPaymentTestPermission(string $name, string $guardName = 'api'): Permission
{
    $existing = Permission::where('name', $name)->where('guard_name', $guardName)->first();
    if ($existing) {
        return $existing;
    }

    return Permission::forceCreate([
        'id' => nextPaymentId(Permission::class),
        'name' => $name,
        'guard_name' => $guardName,
    ]);
}

function createPaymentProfessionalRecord(?int $userId = null, array $attributes = []): Professional
{
    if ($userId === null) {
        $moduleId = Module::where('name', 'tfd')->value('id') ?? createPaymentTestModule()->id;
        $userId = createPaymentTestUser(['module_id' => $moduleId])->id;
    }

    $suffix = (string) random_int(100000, 999999);

    return Professional::forceCreate(array_merge([
        'id' => nextPaymentId(Professional::class),
        'user_id' => $userId,
        'name' => 'Profissional Pagamento ' . $suffix,
        'cns' => '898' . str_pad($suffix, 12, '0'),
        'registration' => 'MAT-PAG-' . $suffix,
    ], $attributes));
}

function createPaymentPatientRecord(array $attributes = []): Patient
{
    $suffix = (string) random_int(100000, 999999);

    return Patient::forceCreate(array_merge([
        'id' => nextPaymentId(Patient::class),
        'name' => 'Paciente Pagamento ' . $suffix,
        'cns' => '700' . str_pad($suffix, 12, '0'),
        'document_type' => 'CPF',
        'document' => '12345' . $suffix,
        'birth_date' => '1990-01-01',
        'gender' => 'F',
        'race' => 'Parda',
        'cep' => '78000000',
        'address' => 'Rua Teste',
        'number' => '100',
        'neighborhood' => 'Centro',
    ], $attributes));
}

function createPaymentPatientCareRecord(int $moduleId, int $userId, ?Patient $patient = null, array $attributes = []): PatientCare
{
    $patient ??= createPaymentPatientRecord();

    return PatientCare::forceCreate(array_merge([
        'id' => nextPaymentId(PatientCare::class),
        'patient_id' => $patient->id,
        'module_id' => $moduleId,
        'user_id' => $userId,
        'is_archived' => false,
        'is_valid' => true,
        'back_to_user' => null,
    ], $attributes));
}

function createPaymentCidRecord(array $attributes = []): Cid
{
    ensurePaymentTestTablesOnce();

    $suffix = (string) random_int(100, 999);
    $code = $attributes['code'] ?? ('C' . $suffix . '.' . random_int(0, 9));

    $existing = Cid::where('code', $code)->first();
    if ($existing) {
        return $existing;
    }

    return Cid::forceCreate(array_merge([
        'id' => nextPaymentId(Cid::class),
        'code' => $code,
        'name' => 'CID Teste ' . $suffix,
        'description' => 'CID Teste ' . $suffix,
    ], $attributes));
}

function createPaymentReportRecord(?int $patientCareId = null, ?int $cidId = null, array $attributes = []): Report
{
    ensurePaymentTestTablesOnce();

    if ($patientCareId === null) {
        $moduleId = Module::where('name', 'tfd')->value('id') ?? createPaymentTestModule()->id;
        $userId = User::query()->value('id') ?? createPaymentTestUser(['module_id' => $moduleId])->id;
        $patientCareId = createPaymentPatientCareRecord($moduleId, $userId)->id;
    }

    $cidId ??= createPaymentCidRecord()->id;

    return Report::forceCreate(array_merge([
        'id' => nextPaymentId(Report::class),
        'patient_care_id' => $patientCareId,
        'cid_id' => $cidId,
        'protocol' => 'PROT-PAG-' . random_int(1000, 9999),
        'specialty' => 'Oncologia',
        'diagnosis' => 'Tratamento fora do domicílio',
        'lawsuit' => false,
        'is_editable' => true,
        'is_export' => false,
    ], $attributes));
}

function createPaymentPatientRequestRecord(array $attributes = []): PatientRequest
{
    $reportId = $attributes['report_id'] ?? createPaymentReportRecord()->id;
    $moduleId = Module::where('name', 'tfd')->value('id') ?? createPaymentTestModule()->id;
    $userId = User::query()->value('id') ?? createPaymentTestUser(['module_id' => $moduleId])->id;
    $professionalId = Professional::query()->value('id') ?? createPaymentProfessionalRecord($userId)->id;

    $model = new PatientRequest();
    $connectionName = $model->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $model->getTable();
    $columns = Schema::connection($connectionName)->hasTable($tableName)
        ? Schema::connection($connectionName)->getColumnListing($tableName)
        : [];

    $candidates = array_merge([
        'id' => nextPaymentId(PatientRequest::class),
        'report_id' => $reportId,
        'accountability_professional_id' => $professionalId,
        'type' => 'Agendamento',
        'consultation_date' => '2026-12-18',
        'observation' => 'Solicitação de pagamento',
        'is_accountability_archived' => false,
        'is_accountability_bookmark' => false,
        'back_to_cost_assistance' => null,
        'back_to_owner' => null,
        'back_to_medical' => null,
        'back_to_social' => null,
        'back_to_travel' => null,
    ], $attributes);

    if (! empty($columns)) {
        $candidates = array_intersect_key($candidates, array_flip($columns));
    }

    return PatientRequest::forceCreate($candidates);
}

function createPaymentCostAssistanceRecord(int $patientRequestId, array $attributes = []): CostAssistance
{
    $id = nextPaymentId(CostAssistance::class);
    $model = new CostAssistance();
    $connectionName = $model->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $model->getTable();
    $columns = Schema::connection($connectionName)->hasTable($tableName)
        ? Schema::connection($connectionName)->getColumnListing($tableName)
        : [];

    $candidates = array_merge([
        'id' => $id,
        'patient_request_id' => $patientRequestId,
        'name' => 'Ajuda de Custo ' . $id,
        'is_patient' => true,
        'type' => 'Alimentação',
        'value' => 350.00,
        'description' => 'Ajuda de custo ' . $id,
        'observation' => 'Observação ajuda de custo ' . $id,
        'status' => 'Pendente',
    ], $attributes);

    if (! empty($columns)) {
        $candidates = array_intersect_key($candidates, array_flip($columns));
    }

    return CostAssistance::forceCreate($candidates);
}

function createPaymentTravelRecord(int $patientRequestId, array $attributes = []): Travel
{
    $id = nextPaymentId(Travel::class);
    $model = new Travel();
    $connectionName = $model->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $model->getTable();
    $columns = Schema::connection($connectionName)->hasTable($tableName)
        ? Schema::connection($connectionName)->getColumnListing($tableName)
        : [];

    $candidates = array_merge([
        'id' => $id,
        'patient_request_id' => $patientRequestId,
        'transportation' => 'Terrestre',
        'departure_date' => '2026-12-18',
        'return_date' => '2026-12-20',
        'observation' => 'Viagem pagamento ' . $id,
    ], $attributes);

    if (! empty($columns)) {
        $candidates = array_intersect_key($candidates, array_flip($columns));
    }

    return Travel::forceCreate($candidates);
}

function createPaymentBudgetAllocationRecord(array $attributes = []): BudgetAllocation
{
    $id = nextPaymentId(BudgetAllocation::class);
    $model = new BudgetAllocation();
    $connectionName = $model->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $model->getTable();
    $columns = Schema::connection($connectionName)->hasTable($tableName)
        ? Schema::connection($connectionName)->getColumnListing($tableName)
        : [];

    $candidates = array_merge([
        'id' => $id,
        'name' => 'Dotação TFD ' . $id,
        'code' => 'DOT-' . $id,
        'program' => 'Programa TFD ' . $id,
        'active_project' => 'Projeto Ativo ' . $id,
        'nature_of_expenditure' => '339030',
        'action' => 'Ação TFD ' . $id,
        'element' => '339030',
        'source' => '15001002',
        'year' => 2026,
        'value' => 50000.00,
        'amount' => 50000.00,
    ], $attributes);

    if (! empty($columns)) {
        $candidates = array_intersect_key($candidates, array_flip($columns));
    }

    return BudgetAllocation::forceCreate($candidates);
}

function createPaymentRecord(array $attributes = []): Payment
{
    $id = nextPaymentId(Payment::class);
    $patientRequestId = $attributes['patient_request_id'] ?? createPaymentPatientRequestRecord()->id;
    $costAssistanceId = $attributes['cost_assistance_id'] ?? createPaymentCostAssistanceRecord($patientRequestId)->id;
    $travelId = $attributes['travel_id'] ?? createPaymentTravelRecord($patientRequestId)->id;
    $paymentProfessionalId = $attributes['payment_professional_id']
        ?? (Professional::query()->value('id') ?? createPaymentProfessionalRecord()->id);

    $model = new Payment();
    $connectionName = $model->getConnectionName() ?: config('database.default', 'pgsql');
    $tableName = $model->getTable();
    $columns = Schema::connection($connectionName)->hasTable($tableName)
        ? Schema::connection($connectionName)->getColumnListing($tableName)
        : [];

    $candidates = array_merge([
        'id' => $id,
        'patient_request_id' => $patientRequestId,
        'cost_assistance_id' => $costAssistanceId,
        'travel_id' => $travelId,
        'payment_professional_id' => $paymentProfessionalId,
        'document_number' => 'MEM-' . $id,
        'payment_date' => '2026-12-18',
        'value' => 350.00,
        'status' => 'Pendente',
        'observation' => 'Observação pagamento ' . $id,
        'is_payment_archived' => false,
        'is_payment_bookmark' => false,
    ], $attributes);

    if (! empty($columns)) {
        $candidates = array_intersect_key($candidates, array_flip($columns));
    }

    return Payment::forceCreate($candidates);
}

function actingAsPaymentTestAuthApi(User $user)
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

describe('Rotas de pagamentos (payments) da api.tfd', function () {
    beforeEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(PaymentService::class);
        app()->forgetInstance(PatientRequestService::class);

        $this->routes = paymentRoutesMap();
        $this->tfdModule = createPaymentTestModule(['name' => 'tfd', 'url' => '/tfd']);

        app()->bind(
            PaymentService::class,
            fn ($app) => new PaymentService(
                $app->make(AuditService::class),
                $app->make(PDFBuilderService::class)
            )
        );

        $this->permissions = [
            'list' => createPaymentTestPermission('tfd/pagamento listar', 'api'),
            'update' => createPaymentTestPermission('tfd/pagamento atualizar', 'api'),
        ];

        $this->actor = createPaymentTestUser(['module_id' => $this->tfdModule->id]);
        $this->actor->givePermissionTo(array_map(fn ($p) => $p->name, $this->permissions));
        $this->actorProfessional = createPaymentProfessionalRecord($this->actor->id);
    });

    afterEach(function () {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->forgetInstance(PaymentService::class);
        app()->forgetInstance(PatientRequestService::class);
    });

    it('bloqueia acesso com 400 quando /api/auth/me falha', function () {
        Http::fake([
            '*/api/auth/me' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->withToken('invalid-token')
            ->getJson(route($this->routes['index']))
            ->assertStatus(400);
    });

    it('bloqueia acesso com 403 quando usuário não tem permissão nas rotas de pagamento', function () {
        $restrictedUser = createPaymentTestUser(['module_id' => $this->tfdModule->id]);
        $patientRequest = createPaymentPatientRequestRecord();
        $payment = createPaymentRecord(['patient_request_id' => $patientRequest->id]);

        actingAsPaymentTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['index']))
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['archived']))
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['halt'], ['payment' => $payment->id]))
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['update'], ['payment' => $payment->id]), [])
            ->assertForbidden();

        sendPaymentNamedRoute(
            actingAsPaymentTestAuthApi($restrictedUser),
            $this->routes['undo'],
            ['patient_request' => $patientRequest->id]
        )?->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->patchJson(route($this->routes['archive'], ['payment' => $payment->id]))
            ->assertForbidden();

        sendPaymentNamedRoute(
            actingAsPaymentTestAuthApi($restrictedUser),
            $this->routes['move_from_archive'],
            ['payment' => $payment->id]
        )?->assertForbidden();

        sendPaymentNamedRoute(
            actingAsPaymentTestAuthApi($restrictedUser),
            $this->routes['move_from_others'],
            ['payment' => $payment->id]
        )?->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['merged_pdf'], ['payment' => $payment->id]))
            ->assertForbidden();

        actingAsPaymentTestAuthApi($restrictedUser)
            ->getJson(route($this->routes['memo_pdf'], ['payment' => $payment->id]))
            ->assertForbidden();
    });

    it('lista pagamentos pendentes, arquivados e dotação orçamentária', function () {
        $budget = createPaymentBudgetAllocationRecord();
        $pendingRequest = createPaymentPatientRequestRecord();
        $archivedRequest = createPaymentPatientRequestRecord();

        $pendingPayment = createPaymentRecord([
            'patient_request_id' => $pendingRequest->id,
            'is_payment_archived' => false,
        ]);

        $archivedPayment = createPaymentRecord([
            'patient_request_id' => $archivedRequest->id,
            'is_payment_archived' => true,
        ]);

        $indexResponse = actingAsPaymentTestAuthApi($this->actor)
            ->getJson(route($this->routes['index']))
            ->assertOk();

        $pendingIds = collect($indexResponse->json('payments'))->pluck('id');
        expect($pendingIds)->toContain($pendingPayment->id)
            ->and($indexResponse->json('budget_allocation'))->not->toBeNull();

        $archiveResponse = actingAsPaymentTestAuthApi($this->actor)
            ->getJson(route($this->routes['archived']))
            ->assertOk();

        $archivedIds = collect($archiveResponse->json('payments'))->pluck('id');
        expect($archivedIds)->toContain($archivedPayment->id)
            ->and($archiveResponse->json('budget_allocation.id'))->toBe(BudgetAllocation::first()->id ?? $budget->id);
    });

    it('delega tramitação, atualização, desfazer e emissão de pdfs aos serviços', function () {
        $patientRequest = createPaymentPatientRequestRecord();
        $payment = createPaymentRecord(['patient_request_id' => $patientRequest->id]);

        $this->mock(PaymentService::class, function ($mock) {
            $mock->shouldReceive('haltedPayment')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('updatePayment')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('archivePayment')->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('movePaymentFromArchive')->atMost()->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('movePaymentFromOthers')->atMost()->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
            $mock->shouldReceive('downloadMergedPdf')->once()->andReturn(response('%PDF-1.4', JsonResponse::HTTP_OK, ['Content-Type' => 'application/pdf']));
            $mock->shouldReceive('downloadMemoPdf')->once()->andReturn(response('%PDF-1.4', JsonResponse::HTTP_OK, ['Content-Type' => 'application/pdf']));
        });

        $this->mock(PatientRequestService::class, function ($mock) {
            $mock->shouldReceive('undoPatientRequest')->atMost()->once()->andReturn(response()->json(['message' => 'OK'], JsonResponse::HTTP_OK));
        });

        actingAsPaymentTestAuthApi($this->actor)
            ->patchJson(route($this->routes['halt'], ['payment' => $payment->id]))
            ->assertOk();

        actingAsPaymentTestAuthApi($this->actor)
            ->patchJson(route($this->routes['update'], ['payment' => $payment->id]), ['status' => 'Pago'])
            ->assertOk();

        sendPaymentNamedRoute(
            actingAsPaymentTestAuthApi($this->actor),
            $this->routes['undo'],
            ['patient_request' => $patientRequest->id],
            []
        )?->assertOk();

        actingAsPaymentTestAuthApi($this->actor)
            ->patchJson(route($this->routes['archive'], ['payment' => $payment->id]))
            ->assertOk();

        sendPaymentNamedRoute(
            actingAsPaymentTestAuthApi($this->actor),
            $this->routes['move_from_archive'],
            ['payment' => $payment->id]
        )?->assertOk();

        sendPaymentNamedRoute(
            actingAsPaymentTestAuthApi($this->actor),
            $this->routes['move_from_others'],
            ['payment' => $payment->id]
        )?->assertOk();

        actingAsPaymentTestAuthApi($this->actor)
            ->get(route($this->routes['merged_pdf'], ['payment' => $payment->id]))
            ->assertOk();

        actingAsPaymentTestAuthApi($this->actor)
            ->get(route($this->routes['memo_pdf'], ['payment' => $payment->id]))
            ->assertOk();
    });
});

describe('PaymentService (regras de negócio e auditoria)', function () {
    beforeEach(function () {
        $this->tfdModule = createPaymentTestModule(['name' => 'tfd', 'url' => '/tfd']);
        $this->actor = createPaymentTestUser(['module_id' => $this->tfdModule->id]);
        $this->actorProfessional = createPaymentProfessionalRecord($this->actor->id);
        $this->actingAs($this->actor);

        $this->auditMock = $this->mock(AuditService::class);
        $this->auditMock->shouldReceive('log')->andReturnNull();

        // A geração dos PDFs fica no PDFBuilderService; aqui só a delegação e a resposta.
        $this->pdfBuilderMock = Mockery::mock(PDFBuilderService::class);

        $this->service = new PaymentService($this->auditMock, $this->pdfBuilderMock);
    });

    it('atualiza dados do pagamento e executa transições de estado', function () {
        $otherUser = createPaymentTestUser(['module_id' => $this->tfdModule->id]);
        $otherPro = createPaymentProfessionalRecord($otherUser->id);

        $payment = createPaymentRecord([
            'payment_professional_id' => $otherPro->id,
            'is_payment_archived' => false,
            'is_payment_bookmark' => false,
        ]);

        $updateResponse = $this->service->updatePayment($payment, [
            'document_number' => 'MEM-9999',
            'status' => 'Pago',
            'observation' => 'Atualizado em teste',
            'campo_invalido_ignorado' => 'xyz',
        ]);

        expect($updateResponse->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect($payment->fresh()->document_number)->toBe('MEM-9999');

        expect($this->service->haltedPayment($payment)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect((bool) $payment->fresh()->is_payment_bookmark)->toBeTrue();

        expect($this->service->archivePayment($payment)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect((bool) $payment->fresh()->is_payment_archived)->toBeTrue();

        expect($this->service->movePaymentFromArchive($payment)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect((bool) $payment->fresh()->is_payment_archived)->toBeFalse();

        expect($this->service->movePaymentFromOthers($payment)->getStatusCode())->toBe(JsonResponse::HTTP_OK);
        expect((int) $payment->fresh()->payment_professional_id)->toBe($this->actorProfessional->id);
    });

    it('baixa o PDF mesclado gerado pelo PDFBuilderService', function () {
        $payment = createPaymentRecord();

        $this->pdfBuilderMock->shouldReceive('buildMergedPdf')
            ->once()
            ->withArgs(fn (Payment $arg) => $arg->is($payment))
            ->andReturn('%PDF-1.4 mesclado');

        $response = $this->service->downloadMergedPdf($payment);

        expect($response->getStatusCode())->toBe(JsonResponse::HTTP_OK)
            ->and($response->getContent())->toBe('%PDF-1.4 mesclado')
            ->and($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Content-Disposition'))
                ->toBe("attachment; filename=\"processo_{$payment->id}_completo.pdf\"")
            ->and($response->headers->get('Access-Control-Expose-Headers'))->toBe('Content-Disposition');
    });

    it('baixa o memorando com o número do documento no nome do arquivo', function () {
        $payment = createPaymentRecord(['document_number' => 'MEM-2026-10']);

        $this->pdfBuilderMock->shouldReceive('buildPaymentMemoPdf')
            ->once()
            ->withArgs(fn (Payment $arg) => $arg->is($payment))
            ->andReturn('%PDF-1.4 memorando');

        $response = $this->service->downloadMemoPdf($payment);

        expect($response->getStatusCode())->toBe(JsonResponse::HTTP_OK)
            ->and($response->getContent())->toBe('%PDF-1.4 memorando')
            ->and($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Content-Disposition'))
                ->toBe('attachment; filename="memorando_MEM-2026-10.pdf"');
    });

    it('usa o id do pagamento no nome do memorando quando não há número do documento', function () {
        $payment = createPaymentRecord();
        $payment->document_number = null;

        $this->pdfBuilderMock->shouldReceive('buildPaymentMemoPdf')->once()->andReturn('%PDF-1.4');

        $response = $this->service->downloadMemoPdf($payment);

        expect($response->headers->get('Content-Disposition'))
            ->toBe("attachment; filename=\"memorando_{$payment->id}.pdf\"");
    });

    it('retorna 400, registra log e oculta o motivo com APP_DEBUG desligado quando o PDF falha', function (
        string $method,
        string $builderMethod,
        string $message,
        string $logMessage
    ) {
        config(['app.debug' => false]);
        $payment = createPaymentRecord();

        $this->pdfBuilderMock->shouldReceive($builderMethod)
            ->once()
            ->andThrow(new RuntimeException('falha interna'));

        Log::shouldReceive('error')
            ->once()
            ->withArgs(fn (string $log, array $context) => str_starts_with($log, $logMessage)
                && str_contains($log, 'falha interna')
                && $context['payment_id'] === $payment->id
                && isset($context['local'], $context['trace']));

        $response = $this->service->{$method}($payment);

        expect($response)->toBeInstanceOf(JsonResponse::class)
            ->and($response->getStatusCode())->toBe(JsonResponse::HTTP_BAD_REQUEST)
            ->and($response->getData(true))->toBe(['message' => $message]);
    })->with([
        'PDF mesclado' => ['downloadMergedPdf', 'buildMergedPdf', 'Erro ao gerar o PDF mesclado.', 'Erro ao gerar PDF mesclado do pagamento'],
        'memorando' => ['downloadMemoPdf', 'buildPaymentMemoPdf', 'Erro ao gerar o memorando.', 'Erro ao gerar PDF do memorando de pagamento'],
    ]);

    it('mostra o motivo da falha na mensagem quando APP_DEBUG está ligado', function (
        string $method,
        string $builderMethod,
        string $message
    ) {
        config(['app.debug' => true]);
        $payment = createPaymentRecord();

        $this->pdfBuilderMock->shouldReceive($builderMethod)
            ->once()
            ->andThrow(new RuntimeException('relação inexistente'));

        Log::shouldReceive('error')->once();

        $response = $this->service->{$method}($payment);

        expect($response->getStatusCode())->toBe(JsonResponse::HTTP_BAD_REQUEST)
            ->and($response->getData(true))->toBe(['message' => $message]);
    })->with([
        'PDF mesclado' => ['downloadMergedPdf', 'buildMergedPdf', 'Erro ao gerar o PDF mesclado: relação inexistente'],
        'memorando' => ['downloadMemoPdf', 'buildPaymentMemoPdf', 'Erro ao gerar o memorando: relação inexistente'],
    ]);
});