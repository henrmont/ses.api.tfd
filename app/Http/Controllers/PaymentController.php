<?php

namespace App\Http\Controllers;

use App\Models\BudgetAllocation;
use App\Models\PatientRequest;
use App\Models\Payment;
use App\Services\PatientRequestService;
use App\Services\PaymentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PaymentController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected PaymentService $paymentService,
        protected PatientRequestService $patientRequestService
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Gestão de Pagamentos do TFD
    |--------------------------------------------------------------------------
    */

    /**
     * Listar pagamentos pendentes e dotação orçamentária.
     */
    public function getPayments(): JsonResponse
    {
        $this->authorize('tfd/pagamento listar');

        $payments = $this->basePaymentsQuery()
            ->where('is_payment_archived', false)
            ->latest('id')
            ->get();

        $budgetAllocation = BudgetAllocation::first();

        return response()->json([
            'payments'          => $payments,
            'budget_allocation' => $budgetAllocation,
        ], JsonResponse::HTTP_OK);
    }

    /**
     * Listar pagamentos arquivados no setor de pagamentos.
     */
    public function getArchivePayments(): JsonResponse
    {
        $this->authorize('tfd/pagamento listar');

        $payments = $this->basePaymentsQuery()
            ->where('is_payment_archived', true)
            ->latest('id')
            ->get();

        $budgetAllocation = BudgetAllocation::first();

        return response()->json([
            'payments'          => $payments,
            'budget_allocation' => $budgetAllocation,
        ], JsonResponse::HTTP_OK);
    }

    /*
    |--------------------------------------------------------------------------
    | Tramitação e Mudança de Estados do Pagamento
    |--------------------------------------------------------------------------
    */

    /**
     * Sobrestar/paralisar a solicitação de pagamento.
     */
    public function haltedPayment(Payment $payment): JsonResponse
    {
        $this->authorize('tfd/pagamento atualizar');

        return $this->paymentService->haltedPayment($payment);
    }

    /**
     * Atualizar os dados do pagamento.
     */
    public function updatePayment(Payment $payment, Request $request): JsonResponse
    {
        $this->authorize('tfd/pagamento atualizar');

        return $this->paymentService->updatePayment($payment, $request->all());
    }

    /**
     * Desfazer ação / devolver solicitação no fluxo de pagamentos.
     */
    public function undoPatientRequest(PatientRequest $patient_request, Request $request): JsonResponse
    {
        $this->authorize('tfd/pagamento atualizar');

        return $this->patientRequestService->undoPatientRequest($patient_request, $request);
    }

    /**
     * Arquivar a solicitação de pagamento.
     */
    public function archivePayment(Payment $payment): JsonResponse
    {
        $this->authorize('tfd/pagamento atualizar');

        return $this->paymentService->archivePayment($payment);
    }

    /**
     * Mover solicitação a partir do arquivo.
     */
    public function movePaymentFromArchive(Payment $payment): JsonResponse
    {
        $this->authorize('tfd/pagamento atualizar');

        return $this->paymentService->movePaymentFromArchive($payment);
    }

    /**
     * Mover solicitação a partir do setor "Outros".
     */
    public function movePaymentFromOthers(Payment $payment): JsonResponse
    {
        $this->authorize('tfd/pagamento atualizar');

        return $this->paymentService->movePaymentFromOthers($payment);
    }

    /*
    |--------------------------------------------------------------------------
    | Emissão de Documentos e PDFs
    |--------------------------------------------------------------------------
    */

    /**
     * Baixar PDF mesclado completo da solicitação.
     */
    public function downloadMergedPdf(Payment $payment): Response|JsonResponse
    {
        $this->authorize('tfd/pagamento listar');

        return $this->paymentService->downloadMergedPdf($payment);
    }

    /**
     * Baixar PDF do Memorando de pagamento.
     */
    public function downloadMemoPdf(Payment $payment): Response|JsonResponse
    {
        $this->authorize('tfd/pagamento listar');

        return $this->paymentService->downloadMemoPdf($payment);
    }

    /*
    |--------------------------------------------------------------------------
    | Consultas e Relacionamentos Auxiliares
    |--------------------------------------------------------------------------
    */

    /**
     * Query base para listagens de pagamentos.
     */
    private function basePaymentsQuery(): Builder
    {
        return Payment::query()
            ->whereHas('patientRequest', function ($query) {
                $query->notPatientBack()
                    ->whereNull('back_to_cost_assistance')
                    ->whereNull('back_to_owner')
                    ->whereNull('back_to_medical')
                    ->whereNull('back_to_social')
                    ->whereNull('back_to_travel');
            })
            ->with($this->paymentRelations());
    }

    /**
     * Relacionamentos padrão carregados nas listagens de pagamentos.
     */
    private function paymentRelations(): array
    {
        return [
            'costAssistance.costAssistanceDailies.dailyCost',
            'travel.passengers.escort',
            'paymentProfessional',
            'paymentAttachments',
            'patientRequest.report.patientCare.patient',
            'patientRequest.report.patientCare.user.professional',
            'patientRequest.report.cid',
            'patientRequest.report.attachments',
            'patientRequest.attachments',
            'patientRequest.hospitalUnity',
            'patientRequest.medicalProfessional',
            'patientRequest.ownerProfessional',
            'patientRequest.socialProfessional',
            'patientRequest.travelProfessional',
            'patientRequest.costAssistanceProfessional',
            'patientRequest.accountabilityProfessional',
            'patientRequest.travels.passengers.patient',
            'patientRequest.travels.passengers.escort',
            'patientRequest.costAssistances.costAssistanceDailies.dailyCost',
            'patientRequest.accountabilities.accountabilityDailies.dailyCost',
        ];
    }
}