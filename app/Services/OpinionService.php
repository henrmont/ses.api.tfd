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
    /**
     * Conexão com o banco padrão (TFD).
     */
    private function tfd(): Connection
    {
        return DB::connection();
    }

    /**
     * Criar um novo parecer para a solicitação e bloquear edição do laudo.
     */
    public function createOpinion(PatientRequest $patient_request, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $professional = Professional::where('user_id', auth()->id())->first();

            $patient_request->opinions()->create([
                'professional_id' => $professional?->id,
                'name'            => $request->input('name'),
                'content'         => $request->input('content'),
                'is_approved'     => $request->input('is_approved'),
            ]);

            $patient_request->report()->update(['is_editable' => false]);

            $this->tfd()->commit();

            return response()->json(['message' => 'Parecer criado com sucesso.'], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao criar parecer: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Atualizar um parecer existente e manter o laudo bloqueado para edição.
     */
    public function updateOpinion(Opinion $opinion, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $opinion->update($this->getOpinionPayload($request));

            $reportId = $opinion->patientRequest?->report_id;
            if ($reportId) {
                Report::where('id', $reportId)->update(['is_editable' => false]);
            }

            $this->tfd()->commit();

            return response()->json(['message' => 'Parecer atualizado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao atualizar parecer: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Excluir um parecer.
     */
    public function deleteOpinion(Opinion $opinion): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $opinion->delete();

            $this->tfd()->commit();

            return response()->json(['message' => 'Parecer deletado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao deletar parecer: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Arquivar solicitação no módulo de pareceres (Médico ou Social).
     */
    public function archivePatientRequest(PatientRequest $patient_request, string $type): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            if ($type === 'medical') {
                $patient_request->update(['is_medical_archived' => true]);
            } else {
                $patient_request->update(['is_social_archived' => true]);
            }

            $this->tfd()->commit();

            return response()->json(['message' => 'Solicitação arquivada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao arquivar parecer da solicitação: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Alternar marcação de sobrestado/paralisação (Médico ou Social).
     */
    public function haltedPatientRequest(PatientRequest $patient_request, string $type): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            if ($type === 'medical') {
                $patient_request->update(['is_medical_bookmark' => !$patient_request->is_medical_bookmark]);
                $isBookmarked = $patient_request->is_medical_bookmark;
            } else {
                $patient_request->update(['is_social_bookmark' => !$patient_request->is_social_bookmark]);
                $isBookmarked = $patient_request->is_social_bookmark;
            }

            $this->tfd()->commit();

            $message = $isBookmarked
                ? 'Solicitação marcada em sobrestado.'
                : 'Solicitação desmarcada em sobrestado.';

            return response()->json(['message' => $message], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao alternar sobrestado da solicitação: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Restaurar solicitação arquivada.
     */
    public function movePatientRequestFromArchive(PatientRequest $patient_request, string $type): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $professionalId = Professional::where('user_id', auth()->id())->value('id');

            if ($type === 'medical') {
                $patient_request->update([
                    'is_medical_archived'     => false,
                    'back_to_medical'         => 'Retirou do arquivo',
                    'medical_professional_id' => $professionalId,
                ]);
            } else {
                $patient_request->update([
                    'is_social_archived'     => false,
                    'back_to_social'         => 'Retirou do arquivo',
                    'social_professional_id' => $professionalId,
                ]);
            }

            $this->tfd()->commit();

            return response()->json(['message' => 'Solicitação retirada do arquivo.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao mover solicitação do arquivo: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Transferir solicitação a partir do setor "Outros".
     */
    public function movePatientRequestFromOthers(PatientRequest $patient_request, string $type): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $professionalId = Professional::where('user_id', auth()->id())->value('id');

            if ($type === 'medical') {
                $patient_request->update([
                    'medical_professional_id' => $professionalId,
                ]);
            } else {
                $patient_request->update([
                    'social_professional_id' => $professionalId,
                ]);
            }

            $this->tfd()->commit();

            return response()->json(['message' => 'Solicitação transferida com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao mover solicitação de outros: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Finalizar devolução/retorno atribuído à solicitação.
     */
    public function finishBackPatientRequest(PatientRequest $patient_request, string $type): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            if ($type === 'medical') {
                $patient_request->update(['back_to_medical' => null]);
            } else {
                $patient_request->update(['back_to_social' => null]);
            }

            $userProfessionalId = Professional::where('user_id', auth()->id())->value('id');

            if ($patient_request->back_from_medical == $userProfessionalId) {
                $patient_request->update(['back_from_medical' => null]);
            }

            if ($patient_request->back_from_social == $userProfessionalId) {
                $patient_request->update(['back_from_social' => null]);
            }

            if ($patient_request->back_from_travel == $userProfessionalId) {
                $patient_request->update(['back_from_travel' => null]);
            }

            if ($patient_request->back_from_cost_assistance == $userProfessionalId) {
                $patient_request->update(['back_from_cost_assistance' => null]);
            }

            $this->tfd()->commit();

            return response()->json(['message' => 'Solicitação atualizada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao finalizar retorno da solicitação: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Extrai os campos permitidos para atualização de parecer.
     */
    private function getOpinionPayload(Request $request): array
    {
        return $request->only([
            'name',
            'content',
            'is_approved',
        ]);
    }
}