<?php

namespace App\Services;

use App\Models\Opinion;
use App\Models\PatientRequest;
use App\Models\Professional;
use App\Models\Report;
use Exception;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OpinionService
{
    private const OPINION_FIELDS = [
        'name',
        'content',
        'is_approved',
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

    public function createOpinion(PatientRequest $patient_request, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $professionalId = $this->currentProfessionalId();
            $payload = $this->getOpinionPayload($request);

            $opinion = $patient_request->opinions()->create(array_merge(
                ['professional_id' => $professionalId],
                $payload
            ));

            if ($patient_request->report_id) {
                Report::where('id', $patient_request->report_id)->update(['is_editable' => false]);
            }

            $this->tfd()->commit();

            $this->auditService->log('createOpinion', [
                'opinion_id'         => $opinion->id,
                'patient_request_id' => $patient_request->id,
                'professional_id'    => $professionalId,
                'is_approved'        => $payload['is_approved'] ?? null,
            ], $request);

            return response()->json(['message' => 'Parecer criado com sucesso.'], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao criar parecer: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => $request->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function updateOpinion(Opinion $opinion, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $payload = $this->getOpinionPayload($request);
            $opinion->update($payload);

            $reportId = $opinion->patientRequest?->report_id;
            if ($reportId) {
                Report::where('id', $reportId)->update(['is_editable' => false]);
            }

            $this->tfd()->commit();

            $this->auditService->log('updateOpinion', [
                'opinion_id'         => $opinion->id,
                'patient_request_id' => $opinion->patient_request_id,
                'updated_fields'     => array_keys($payload),
                'is_approved'        => $payload['is_approved'] ?? $opinion->is_approved,
            ], $request);

            return response()->json(['message' => 'Parecer atualizado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao atualizar parecer: ' . $e->getMessage(), [
                'actor_id'   => auth()->id(),
                'ip'         => $request->ip(),
                'opinion_id' => $opinion->id,
                'trace'      => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function deleteOpinion(Opinion $opinion): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $opinionId = $opinion->id;
            $patientRequestId = $opinion->patient_request_id;

            $opinion->delete();

            $this->tfd()->commit();

            $this->auditService->log('deleteOpinion', [
                'opinion_id'         => $opinionId,
                'patient_request_id' => $patientRequestId,
            ]);

            return response()->json(['message' => 'Parecer deletado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao deletar parecer: ' . $e->getMessage(), [
                'actor_id'   => auth()->id(),
                'ip'         => request()->ip(),
                'opinion_id' => $opinion->id,
                'trace'      => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function archivePatientRequest(PatientRequest $patient_request, string $type): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $field = $type === 'medical' ? 'is_medical_archived' : 'is_social_archived';
            $patient_request->update([$field => true]);

            $this->tfd()->commit();

            $this->auditService->log('archivePatientRequest', [
                'patient_request_id' => $patient_request->id,
                'type'               => $type,
                'field'              => $field,
            ]);

            return response()->json(['message' => 'Solicitação arquivada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao arquivar parecer da solicitação: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'type'               => $type,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function haltedPatientRequest(PatientRequest $patient_request, string $type): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            if ($type === 'medical') {
                $nextBookmark = !$patient_request->is_medical_bookmark;
                $patient_request->update(['is_medical_bookmark' => $nextBookmark]);
            } else {
                $nextBookmark = !$patient_request->is_social_bookmark;
                $patient_request->update(['is_social_bookmark' => $nextBookmark]);
            }

            $this->tfd()->commit();

            $this->auditService->log('haltedPatientRequest', [
                'patient_request_id' => $patient_request->id,
                'type'               => $type,
                'is_bookmarked'      => $nextBookmark,
            ]);

            $message = $nextBookmark
                ? 'Solicitação marcada em sobrestado.'
                : 'Solicitação desmarcada em sobrestado.';

            return response()->json(['message' => $message], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao alternar sobrestado da solicitação: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'type'               => $type,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function movePatientRequestFromArchive(PatientRequest $patient_request, string $type): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $professionalId = $this->currentProfessionalId();

            if ($type === 'medical') {
                $updates = [
                    'is_medical_archived'     => false,
                    'back_to_medical'         => 'Retirou do arquivo',
                    'medical_professional_id' => $professionalId,
                ];
            } else {
                $updates = [
                    'is_social_archived'     => false,
                    'back_to_social'         => 'Retirou do arquivo',
                    'social_professional_id' => $professionalId,
                ];
            }

            $patient_request->update($updates);

            $this->tfd()->commit();

            $this->auditService->log('movePatientRequestFromArchive', [
                'patient_request_id' => $patient_request->id,
                'type'               => $type,
                'professional_id'    => $professionalId,
            ]);

            return response()->json(['message' => 'Solicitação retirada do arquivo.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao mover solicitação do arquivo: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'type'               => $type,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function movePatientRequestFromOthers(PatientRequest $patient_request, string $type): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $professionalId = $this->currentProfessionalId();
            $field = $type === 'medical' ? 'medical_professional_id' : 'social_professional_id';

            $patient_request->update([$field => $professionalId]);

            $this->tfd()->commit();

            $this->auditService->log('movePatientRequestFromOthers', [
                'patient_request_id' => $patient_request->id,
                'type'               => $type,
                'professional_id'    => $professionalId,
            ]);

            return response()->json(['message' => 'Solicitação transferida com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao mover solicitação de outros: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'type'               => $type,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function finishBackPatientRequest(PatientRequest $patient_request, string $type): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $updates = [];

            if ($type === 'medical') {
                $updates['back_to_medical'] = null;
            } else {
                $updates['back_to_social'] = null;
            }

            $userProfessionalId = $this->currentProfessionalId();

            if ($patient_request->back_from_medical == $userProfessionalId) {
                $updates['back_from_medical'] = null;
            }

            if ($patient_request->back_from_social == $userProfessionalId) {
                $updates['back_from_social'] = null;
            }

            if ($patient_request->back_from_travel == $userProfessionalId) {
                $updates['back_from_travel'] = null;
            }

            if ($patient_request->back_from_cost_assistance == $userProfessionalId) {
                $updates['back_from_cost_assistance'] = null;
            }

            if ($updates !== []) {
                $patient_request->update($updates);
            }

            $this->tfd()->commit();

            $this->auditService->log('finishBackPatientRequest', [
                'patient_request_id' => $patient_request->id,
                'type'               => $type,
                'professional_id'    => $userProfessionalId,
                'updated_fields'     => array_keys($updates),
            ]);

            return response()->json(['message' => 'Solicitação atualizada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao finalizar retorno da solicitação: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'type'               => $type,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    private function getOpinionPayload(Request $request): array
    {
        return $request->only(self::OPINION_FIELDS);
    }
}