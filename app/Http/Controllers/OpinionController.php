<?php

namespace App\Http\Controllers;

use App\Models\Opinion;
use App\Models\PatientRequest;
use App\Models\Report;
use App\Services\OpinionService;
use App\Services\PatientRequestService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OpinionController extends Controller
{
    use AuthorizesRequests;

    private const ALLOWED_TYPES = ['medical', 'social'];

    public function __construct(
        protected OpinionService $opinionService,
        protected PatientRequestService $patientRequestService
    ) {}

    /**
     * Listar solicitações pendentes de parecer/tramitação (GET /tfd/opinions/patient-requests/{type}).
     */
    public function getPatientRequests(string $type): JsonResponse
    {
        $this->authorize('tfd/parecer listar');

        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return response()->json([
                'message' => 'Tipo de parecer inválido. Utilize "medical" ou "social".',
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $patientRequests = PatientRequest::query()
            ->notPatientBack();

        if ($type === 'medical') {
            $patientRequests = $patientRequests
                ->where('is_medical_archived', false)
                ->whereNull('back_from_medical');
        } else {
            $patientRequests = $patientRequests
                ->where('is_social_archived', false)
                ->whereNull('back_from_social');
        }

        $patientRequests = $patientRequests
            ->with($this->patientRequestRelations())
            ->latest('id')
            ->get();

        return response()->json($patientRequests, JsonResponse::HTTP_OK);
    }

    /**
     * Listar solicitações arquivadas no módulo de pareceres (GET /tfd/opinions/patient-requests/{type}/archived).
     */
    public function getArchivePatientRequests(string $type): JsonResponse
    {
        $this->authorize('tfd/parecer listar');

        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return response()->json([
                'message' => 'Tipo de parecer inválido. Utilize "medical" ou "social".',
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $patientRequests = PatientRequest::query()
            ->notPatientBack()
            ->whereNull('back_to_owner');

        if ($type === 'medical') {
            $patientRequests = $patientRequests->where('is_medical_archived', true);
        } else {
            $patientRequests = $patientRequests->where('is_social_archived', true);
        }

        $patientRequests = $patientRequests
            ->with($this->patientRequestRelations())
            ->latest('id')
            ->get();

        return response()->json($patientRequests, JsonResponse::HTTP_OK);
    }

    /**
     * Listar pareceres emitidos de uma solicitação específica (GET /tfd/opinions/patient-requests/{patient_request}/opinions).
     */
    public function getOpinions(PatientRequest $patient_request): JsonResponse
    {
        $this->authorize('tfd/parecer listar');

        $opinions = $patient_request->opinions()
            ->with(['patientRequest.report.patientCare', 'professional'])
            ->oldest('id')
            ->get();

        return response()->json($opinions, JsonResponse::HTTP_OK);
    }

    /**
     * Consultar o histórico das solicitações vinculadas a um laudo (GET /tfd/opinions/reports/{report}/patient-requests/{patient_request}/history).
     */
    public function getHistoryPatientRequests(Report $report, PatientRequest $patient_request): JsonResponse
    {
        $this->authorize('tfd/parecer listar');

        $patientRequests = $report->patientRequests()
            ->with([
                'opinions.professional',
                ...$this->patientRequestRelations(),
            ])
            ->oldest('id')
            ->get();

        return response()->json($patientRequests, JsonResponse::HTTP_OK);
    }

    /**
     * Criar parecer técnico em uma solicitação (POST /tfd/opinions/patient-requests/{patient_request}).
     */
    public function createOpinion(PatientRequest $patient_request, Request $request): JsonResponse
    {
        $this->authorize('tfd/parecer criar');

        return $this->opinionService->createOpinion($patient_request, $request);
    }

    /**
     * Atualizar parecer técnico existente (PATCH /tfd/opinions/{opinion}).
     */
    public function updateOpinion(Opinion $opinion, Request $request): JsonResponse
    {
        $this->authorize('tfd/parecer atualizar');

        return $this->opinionService->updateOpinion($opinion, $request);
    }

    /**
     * Excluir parecer técnico (DELETE /tfd/opinions/{opinion}).
     */
    public function deleteOpinion(Opinion $opinion): JsonResponse
    {
        $this->authorize('tfd/parecer deletar');

        return $this->opinionService->deleteOpinion($opinion);
    }

    /**
     * Devolver/restaurar fluxo de solicitação (PATCH /tfd/opinions/patient-requests/{patient_request}/undo/{type}).
     */
    public function undoPatientRequest(PatientRequest $patient_request, string $type, Request $request): JsonResponse
    {
        $this->authorize('tfd/parecer atualizar');

        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return response()->json([
                'message' => 'Tipo de parecer inválido. Utilize "medical" ou "social".',
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->patientRequestService->undoPatientRequest($patient_request, $request, $type);
    }

    /**
     * Finalizar a devolução da solicitação (PATCH /tfd/opinions/patient-requests/{patient_request}/finish-back/{type}).
     */
    public function finishBackPatientRequest(PatientRequest $patient_request, string $type): JsonResponse
    {
        $this->authorize('tfd/parecer atualizar');

        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return response()->json([
                'message' => 'Tipo de parecer inválido. Utilize "medical" ou "social".',
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->opinionService->finishBackPatientRequest($patient_request, $type);
    }

    /**
     * Arquivar solicitação no módulo de pareceres (PATCH /tfd/opinions/patient-requests/{patient_request}/archive/{type}).
     */
    public function archivePatientRequest(PatientRequest $patient_request, string $type): JsonResponse
    {
        $this->authorize('tfd/parecer atualizar');

        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return response()->json([
                'message' => 'Tipo de parecer inválido. Utilize "medical" ou "social".',
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->opinionService->archivePatientRequest($patient_request, $type);
    }

    /**
     * Alternar estado de sobrestado/paralisação da solicitação (PATCH /tfd/opinions/patient-requests/{patient_request}/halted/{type}).
     */
    public function haltedPatientRequest(PatientRequest $patient_request, string $type): JsonResponse
    {
        $this->authorize('tfd/parecer atualizar');

        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return response()->json([
                'message' => 'Tipo de parecer inválido. Utilize "medical" ou "social".',
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->opinionService->haltedPatientRequest($patient_request, $type);
    }

    /**
     * Mover solicitação a partir do arquivo (PATCH /tfd/opinions/patient-requests/{patient_request}/move-from-archive/{type}).
     */
    public function movePatientRequestFromArchive(PatientRequest $patient_request, string $type): JsonResponse
    {
        $this->authorize('tfd/parecer atualizar');

        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return response()->json([
                'message' => 'Tipo de parecer inválido. Utilize "medical" ou "social".',
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->opinionService->movePatientRequestFromArchive($patient_request, $type);
    }

    /**
     * Mover solicitação a partir do setor "Outros" (PATCH /tfd/opinions/patient-requests/{patient_request}/move-from-others/{type}).
     */
    public function movePatientRequestFromOthers(PatientRequest $patient_request, string $type): JsonResponse
    {
        $this->authorize('tfd/parecer atualizar');

        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return response()->json([
                'message' => 'Tipo de parecer inválido. Utilize "medical" ou "social".',
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->opinionService->movePatientRequestFromOthers($patient_request, $type);
    }

    /**
     * Relacionamentos padrão carregados nas listagens de solicitações.
     */
    private function patientRequestRelations(): array
    {
        return [
            'report.patientCare.patient',
            'report.patientCare.user.professional',
            'report.cid',
            'report.attachments',
            'attachments',
            'hospitalUnity',
            'medicalProfessional',
            'ownerProfessional',
            'socialProfessional',
            'travelProfessional',
            'costAssistanceProfessional',
            'accountabilityProfessional',
            'travels.passengers.patient',
            'travels.passengers.escort',
            'costAssistances.costAssistanceDailies.dailyCost',
            'accountabilities.accountabilityDailies.dailyCost',
        ];
    }
}