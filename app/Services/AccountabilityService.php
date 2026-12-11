<?php

namespace App\Services;

use App\Models\Accountability;
use App\Models\AccountabilityDaily;
use App\Models\PatientRequest;
use App\Models\Professional;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AccountabilityService
{
    private const ACCOUNTABILITY_FIELDS = [
        'name',
        'is_patient',
        'type',
        'value',
        'description',
        'observation',
        'status',
    ];

    private const DAILY_FIELDS = [
        'daily_cost_id',
        'amount',
        'quantity',
        'value',
        'observation',
    ];

    public function __construct(
        protected AuditService $auditService
    ) {}

    /**
     * Conexão com o banco padrão (TFD).
     */
    private function tfd(): Connection
    {
        return DB::connection();
    }

    /*
    |--------------------------------------------------------------------------
    | Tramitação e Mudança de Estados da Solicitação
    |--------------------------------------------------------------------------
    */

    /**
     * Alternar marcação de sobrestado/paralisação da prestação de contas.
     */
    public function haltedPatientRequest(PatientRequest $patient_request): JsonResponse
    {
        try {
            $nextBookmark = ! (bool) $patient_request->is_accountability_bookmark;

            $this->tfd()->transaction(function () use ($patient_request, $nextBookmark) {
                $patient_request->update([
                    'is_accountability_bookmark' => $nextBookmark,
                ]);
            });

            $this->auditService->log($patient_request);

            $message = $nextBookmark
                ? 'Solicitação marcada em sobrestado.'
                : 'Solicitação desmarcada em sobrestado.';

            return response()->json(['message' => $message], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao alternar sobrestado da prestação de contas: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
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
            $professionalId = $this->currentProfessionalId();

            $this->tfd()->transaction(function () use ($patient_request, $professionalId) {
                $patient_request->update([
                    'accountability_professional_id' => $professionalId,
                    'is_accountability_archived' => false,
                ]);
            });

            $this->auditService->log($patient_request);

            return response()->json(['message' => 'Solicitação transferida com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao mover solicitação na prestação de contas: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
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
            $professionalId = $this->currentProfessionalId();

            $this->tfd()->transaction(function () use ($patient_request, $professionalId) {
                $patient_request->update([
                    'back_to_accountability' => 'Retirou do arquivo',
                    'accountability_professional_id' => $professionalId,
                    'is_accountability_archived' => false,
                ]);
            });

            $this->auditService->log($patient_request);

            return response()->json(['message' => 'Solicitação retirada do arquivo.'], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao mover solicitação do arquivo: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Arquivar a etapa da solicitação.
     */
    public function archivePatientRequest(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->transaction(function () use ($patient_request) {
                $patient_request->update([
                    'is_accountability_archived' => true,
                ]);
            });

            $this->auditService->log($patient_request);

            return response()->json(['message' => 'Solicitação arquivada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao arquivar prestação de contas da solicitação: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Gestão de Prestações de Contas (Accountabilities)
    |--------------------------------------------------------------------------
    */

    /**
     * Criar registro de prestação de contas.
     */
    public function createAccountability(PatientRequest $patient_request, array $data): JsonResponse
    {
        try {
            $payload = Arr::only($data, self::ACCOUNTABILITY_FIELDS);

            $accountability = $this->tfd()->transaction(function () use ($patient_request, $payload) {
                return $patient_request->accountabilities()->create($payload);
            });

            $this->auditService->log($accountability);

            return response()->json([
                'message' => 'Prestação de conta criada com sucesso.',
                'data' => $accountability,
            ], JsonResponse::HTTP_CREATED);
        } catch (Throwable $e) {
            Log::error('Erro ao criar prestação de contas: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Atualizar registro de prestação de contas.
     */
    public function updateAccountability(Accountability $accountability, array $data): JsonResponse
    {
        try {
            $payload = Arr::only($data, self::ACCOUNTABILITY_FIELDS);

            $this->tfd()->transaction(function () use ($accountability, $payload) {
                $accountability->update($payload);
            });

            $this->auditService->log($accountability);

            return response()->json([
                'message' => 'Prestação de conta atualizada com sucesso.',
                'data' => $accountability->fresh(),
            ], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao atualizar prestação de contas: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Excluir registro de prestação de contas.
     */
    public function deleteAccountability(Accountability $accountability): JsonResponse
    {
        try {
            $this->tfd()->transaction(function () use ($accountability) {
                $accountability->delete();
            });

            $this->auditService->log($accountability);

            return response()->json(['message' => 'Prestação de conta deletada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao deletar prestação de contas: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Gestão de Diárias da Prestação de Contas (AccountabilityDailies)
    |--------------------------------------------------------------------------
    */

    /**
     * Cadastrar diária na prestação de contas.
     */
    public function createAccountabilityDaily(Accountability $accountability, array $data): JsonResponse
    {
        try {
            $payload = Arr::only($data, self::DAILY_FIELDS);

            $daily = $this->tfd()->transaction(function () use ($accountability, $payload) {
                return $accountability->accountabilityDailies()->create($payload);
            });

            $this->auditService->log($daily);

            return response()->json([
                'message' => 'Diária criada com sucesso.',
                'data' => $daily,
            ], JsonResponse::HTTP_CREATED);
        } catch (Throwable $e) {
            Log::error('Erro ao criar diária da prestação de contas: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Atualizar diária da prestação de contas.
     */
    public function updateAccountabilityDaily(AccountabilityDaily $accountability_daily, array $data): JsonResponse
    {
        try {
            $payload = Arr::only($data, self::DAILY_FIELDS);

            $this->tfd()->transaction(function () use ($accountability_daily, $payload) {
                $accountability_daily->update($payload);
            });

            $this->auditService->log($accountability_daily);

            return response()->json([
                'message' => 'Diária atualizada com sucesso.',
                'data' => $accountability_daily->fresh(),
            ], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao atualizar diária da prestação de contas: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Excluir diária da prestação de contas.
     */
    public function deleteAccountabilityDaily(AccountabilityDaily $accountability_daily): JsonResponse
    {
        try {
            $this->tfd()->transaction(function () use ($accountability_daily) {
                $accountability_daily->delete();
            });

            $this->auditService->log($accountability_daily);

            return response()->json(['message' => 'Diária deletada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao deletar diária da prestação de contas: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Auxiliares de Tramitação
    |--------------------------------------------------------------------------
    */

    /**
     * Retornar o ID do profissional vinculado ao usuário autenticado.
     */
    private function currentProfessionalId(): ?int
    {
        return Professional::where('user_id', auth()->id())->value('id');
    }
}