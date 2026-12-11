<?php

namespace App\Services;

use App\Models\CostAssistance;
use App\Models\CostAssistanceDaily;
use App\Models\PatientRequest;
use App\Models\Payment;
use App\Models\Professional;
use Exception;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CostAssistanceService
{
    private const COST_ASSISTANCE_FIELDS = [
        'passenger_id',
        'is_patient',
        'type',
        'value',
        'description',
        'observation',
        'status',
    ];

    private const DAILY_FIELDS = [
        'daily_cost_id',
        'quantity',
        'value',
        'observation',
    ];

    public function __construct(
        protected AuditService $auditService
    ) {}

    private function tfd(): Connection
    {
        return DB::connection();
    }

    private function currentProfessionalId(): ?int
    {
        return Professional::where('user_id', auth()->id())->value('id');
    }

    /*
    |--------------------------------------------------------------------------
    | Tramitação e Mudança de Estados da Solicitação
    |--------------------------------------------------------------------------
    */

    /**
     * Alternar marcação de sobrestado/paralisação da ajuda de custo.
     */
    public function haltedPatientRequest(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $previousBookmark = (bool) $patient_request->is_cost_assistance_bookmark;
            $nextBookmark = !$previousBookmark;

            $patient_request->update([
                'is_cost_assistance_bookmark' => $nextBookmark,
            ]);

            $this->tfd()->commit();

            $this->auditService->log('haltedPatientRequest', [
                'patient_request_id' => $patient_request->id,
                'previous_bookmark'  => $previousBookmark,
                'next_bookmark'      => $nextBookmark,
            ]);

            $message = $nextBookmark
                ? 'Solicitação marcada em sobrestado.'
                : 'Solicitação desmarcada em sobrestado.';

            return response()->json(['message' => $message], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao alternar sobrestado da ajuda de custo: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Transferir solicitação a partir do histórico para o profissional atual.
     */
    public function movePatientRequestFromHistory(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $professionalId = $this->currentProfessionalId();

            $patient_request->update([
                'is_cost_assistance_archived'    => false,
                'accountability_professional_id' => $professionalId,
            ]);

            $this->tfd()->commit();

            $this->auditService->log('movePatientRequestFromHistory', [
                'patient_request_id'             => $patient_request->id,
                'accountability_professional_id' => $professionalId,
                'is_cost_assistance_archived'    => false,
            ]);

            return response()->json(['message' => 'Solicitação transferida com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao mover solicitação do histórico: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Transferir solicitação a partir do setor "Outros".
     */
    public function movePatientRequestFromOthers(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $previousProfessionalId = $patient_request->cost_assistance_professional_id;
            $professionalId = $this->currentProfessionalId();

            $patient_request->update([
                'cost_assistance_professional_id' => $professionalId,
            ]);

            $this->tfd()->commit();

            $this->auditService->log('movePatientRequestFromOthers', [
                'patient_request_id'                       => $patient_request->id,
                'previous_cost_assistance_professional_id' => $previousProfessionalId,
                'cost_assistance_professional_id'          => $professionalId,
            ]);

            return response()->json(['message' => 'Solicitação transferida com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao mover solicitação de outros: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Restaurar solicitação arquivada.
     */
    public function movePatientRequestFromArchive(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $professionalId = $this->currentProfessionalId();

            $patient_request->update([
                'back_to_cost_assistance'         => 'Retirou do arquivo',
                'cost_assistance_professional_id' => $professionalId,
                'is_cost_assistance_archived'     => false,
            ]);

            $this->tfd()->commit();

            $this->auditService->log('movePatientRequestFromArchive', [
                'patient_request_id'              => $patient_request->id,
                'cost_assistance_professional_id' => $professionalId,
                'is_cost_assistance_archived'     => false,
            ]);

            return response()->json(['message' => 'Solicitação retirada do arquivo.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao mover solicitação do arquivo: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Arquivar etapa de ajuda de custo da solicitação.
     */
    public function archivePatientRequest(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $patient_request->update([
                'is_cost_assistance_archived' => true,
            ]);

            $this->tfd()->commit();

            $this->auditService->log('archivePatientRequest', [
                'patient_request_id'          => $patient_request->id,
                'is_cost_assistance_archived' => true,
            ]);

            return response()->json(['message' => 'Solicitação arquivada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao arquivar ajuda de custo da solicitação: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Finalizar devolução/retorno atribuído à ajuda de custo.
     */
    public function finishBackPatientRequest(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $patient_request->update(['back_to_cost_assistance' => null]);

            $this->clearBackFromForCurrentUser($patient_request);

            $this->tfd()->commit();

            $this->auditService->log('finishBackPatientRequest', [
                'patient_request_id' => $patient_request->id,
            ]);

            return response()->json(['message' => 'Solicitação atualizada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao finalizar retorno da ajuda de custo: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Tramitar a solicitação de ajuda de custo para o setor de pagamento.
     */
    public function processPatientRequestToPayment(PatientRequest $patient_request, array $data): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $payment = Payment::updateOrCreate(
                [
                    'patient_request_id' => $patient_request->id,
                    'cost_assistance_id' => Arr::get($data, 'cost_assistance_id'),
                    'travel_id'          => Arr::get($data, 'travel_id'),
                ],
                [
                    'payment_professional_id' => Arr::get($data, 'payment_professional_id'),
                ]
            );

            $payment->paymentAttachments()->delete();

            foreach (Arr::get($data, 'attachments', []) as $attachment) {
                $attachmentId = $attachment['file_id'] ?? $attachment['id'] ?? null;

                if ($attachmentId) {
                    $payment->paymentAttachments()->create([
                        'patient_request_attachment_id' => $attachmentId,
                    ]);
                }
            }

            $this->tfd()->commit();

            $this->auditService->log('processPatientRequestToPayment', [
                'patient_request_id' => $patient_request->id,
                'payment_id'         => $payment->id,
            ]);

            return response()->json(['message' => 'Solicitação tramitada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao processar solicitação para pagamento: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Gestão de Ajudas de Custo (CostAssistances)
    |--------------------------------------------------------------------------
    */

    /**
     * Criar registro de ajuda de custo.
     */
    public function createCostAssistance(PatientRequest $patient_request, array $data): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $costAssistance = $patient_request->costAssistances()->create(
                Arr::only($data, self::COST_ASSISTANCE_FIELDS)
            );

            $this->tfd()->commit();

            $this->auditService->log('createCostAssistance', [
                'patient_request_id' => $patient_request->id,
                'cost_assistance_id' => $costAssistance->id,
            ]);

            return response()->json([
                'message' => 'Ajuda de custo criada com sucesso.',
                'data'    => $costAssistance,
            ], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao criar ajuda de custo: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Atualizar dados da ajuda de custo.
     */
    public function updateCostAssistance(CostAssistance $cost_assistance, array $data): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $cost_assistance->update(Arr::only($data, self::COST_ASSISTANCE_FIELDS));

            $this->tfd()->commit();

            $this->auditService->log('updateCostAssistance', [
                'cost_assistance_id' => $cost_assistance->id,
                'patient_request_id' => $cost_assistance->patient_request_id,
            ]);

            return response()->json(['message' => 'Ajuda de custo atualizada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao atualizar ajuda de custo: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'cost_assistance_id' => $cost_assistance->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Excluir registro de ajuda de custo.
     */
    public function deleteCostAssistance(CostAssistance $cost_assistance): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $costAssistanceId = $cost_assistance->id;
            $patientRequestId = $cost_assistance->patient_request_id;
            $cost_assistance->delete();

            $this->tfd()->commit();

            $this->auditService->log('deleteCostAssistance', [
                'cost_assistance_id' => $costAssistanceId,
                'patient_request_id' => $patientRequestId,
            ]);

            return response()->json(['message' => 'Ajuda de custo deletada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao deletar ajuda de custo: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'cost_assistance_id' => $cost_assistance->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Gestão de Diárias das Ajudas de Custo (CostAssistanceDailies)
    |--------------------------------------------------------------------------
    */

    /**
     * Cadastrar diária na ajuda de custo.
     */
    public function createCostAssistanceDaily(CostAssistance $cost_assistance, array $data): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $daily = $cost_assistance->costAssistanceDailies()->create(
                Arr::only($data, self::DAILY_FIELDS)
            );

            $this->tfd()->commit();

            $this->auditService->log('createCostAssistanceDaily', [
                'cost_assistance_id'       => $cost_assistance->id,
                'cost_assistance_daily_id' => $daily->id,
            ]);

            return response()->json([
                'message' => 'Diária criada com sucesso.',
                'data'    => $daily,
            ], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao criar diária da ajuda de custo: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'cost_assistance_id' => $cost_assistance->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Atualizar diária da ajuda de custo.
     */
    public function updateCostAssistanceDaily(CostAssistanceDaily $cost_assistance_daily, array $data): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $cost_assistance_daily->update(Arr::only($data, self::DAILY_FIELDS));

            $this->tfd()->commit();

            $this->auditService->log('updateCostAssistanceDaily', [
                'cost_assistance_daily_id' => $cost_assistance_daily->id,
                'cost_assistance_id'       => $cost_assistance_daily->cost_assistance_id,
            ]);

            return response()->json(['message' => 'Diária atualizada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao atualizar diária da ajuda de custo: ' . $e->getMessage(), [
                'actor_id'                   => auth()->id(),
                'ip'                         => request()->ip(),
                'cost_assistance_daily_id' => $cost_assistance_daily->id,
                'trace'                      => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Excluir diária da ajuda de custo.
     */
    public function deleteCostAssistanceDaily(CostAssistanceDaily $cost_assistance_daily): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $dailyId = $cost_assistance_daily->id;
            $costAssistanceId = $cost_assistance_daily->cost_assistance_id;
            $cost_assistance_daily->delete();

            $this->tfd()->commit();

            $this->auditService->log('deleteCostAssistanceDaily', [
                'cost_assistance_daily_id' => $dailyId,
                'cost_assistance_id'       => $costAssistanceId,
            ]);

            return response()->json(['message' => 'Diária deletada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao deletar diária da ajuda de custo: ' . $e->getMessage(), [
                'actor_id'                   => auth()->id(),
                'ip'                         => request()->ip(),
                'cost_assistance_daily_id' => $cost_assistance_daily->id,
                'trace'                      => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Auxiliares Privados
    |--------------------------------------------------------------------------
    */

    /**
     * Limpar campos de retorno atribuídos ao profissional atual.
     */
    private function clearBackFromForCurrentUser(PatientRequest $patient_request): void
    {
        $userProfessionalId = $this->currentProfessionalId();

        if (!$userProfessionalId) {
            return;
        }

        $backFromFields = [
            'back_from_medical',
            'back_from_social',
            'back_from_travel',
            'back_from_cost_assistance',
        ];

        $updates = [];

        foreach ($backFromFields as $field) {
            if ((int) $patient_request->{$field} === (int) $userProfessionalId) {
                $updates[$field] = null;
            }
        }

        if (!empty($updates)) {
            $patient_request->update($updates);
        }
    }
}