<?php

namespace App\Services;

use App\Models\Archive;
use App\Models\PatientCare;
use App\Models\PatientRequest;
use App\Models\PatientRequestAttachment;
use App\Models\Professional;
use Exception;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PatientRequestService
{
    private const STORAGE_CONNECTION = 'storage';

    public function __construct(
        protected AuditService $auditService
    ) {}

    private function tfd(): Connection
    {
        return DB::connection();
    }

    private function storage(): Connection
    {
        return DB::connection(self::STORAGE_CONNECTION);
    }

    /*
    |--------------------------------------------------------------------------
    | Gestão de Solicitações (TFD)
    |--------------------------------------------------------------------------
    */

    public function createPatientRequest(Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $ownerProfessional = Professional::where('user_id', auth()->id())->first();

            $patientRequest = PatientRequest::create([
                'report_id'             => $request->report_id,
                'type'                  => $request->type,
                'consultation_date'     => $request->consultation_date,
                'observation'           => $request->observation,
                'hospital_unity_id'     => $request->hospital_unity_id,
                'owner_professional_id' => $ownerProfessional?->id,
            ]);

            $this->tfd()->commit();

            $this->auditService->log('createPatientRequest', [
                'patient_request_id'    => $patientRequest->id,
                'report_id'             => $request->report_id,
                'type'                  => $request->type,
                'owner_professional_id' => $ownerProfessional?->id,
            ], $request);

            return response()->json(['message' => 'Solicitação criada com sucesso.'], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao criar solicitação: ' . $e->getMessage(), [
                'actor_id' => auth()->id(),
                'ip'       => $request->ip(),
                'trace'    => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function updatePatientRequest(PatientRequest $patient_request, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $patient_request->update($request->except('owner_professional_id'));

            $this->tfd()->commit();

            $this->auditService->log('updatePatientRequest', [
                'patient_request_id' => $patient_request->id,
            ], $request);

            return response()->json(['message' => 'Solicitação atualizada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao atualizar solicitação: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => $request->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function deletePatientRequest(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $requestId = $patient_request->id;
            $patient_request->delete();

            $this->tfd()->commit();

            $this->auditService->log('deletePatientRequest', [
                'patient_request_id' => $requestId,
            ]);

            return response()->json(['message' => 'Solicitação deletada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao deletar solicitação: ' . $e->getMessage(), [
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
    | Tramitação, Estado e Movimentação de Solicitações
    |--------------------------------------------------------------------------
    */

    public function haltedPatientRequest(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $previousBookmark = (bool) $patient_request->is_owner_bookmark;
            $nextBookmark = ! $previousBookmark;

            $patient_request->update([
                'is_owner_bookmark' => $nextBookmark,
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
            $this->tfd()->rollBack();

            Log::error('Erro ao alternar sobrestado da solicitação: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function archivePatientRequest(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $patient_request->update(['is_owner_archived' => true]);

            $this->tfd()->commit();

            $this->auditService->log('archivePatientRequest', [
                'patient_request_id' => $patient_request->id,
                'is_owner_archived'  => true,
            ]);

            return response()->json(['message' => 'Solicitação arquivada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao arquivar solicitação: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function processPatientRequest(PatientRequest $patient_request, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $patient_request->update([
                'medical_professional_id'         => $request->medical_professional_id,
                'social_professional_id'          => $request->social_professional_id,
                'travel_professional_id'          => $request->travel_professional_id,
                'cost_assistance_professional_id' => $request->cost_assistance_professional_id,
            ]);

            $patient_request->report()->update(['is_editable' => false]);

            $this->tfd()->commit();

            $this->auditService->log('processPatientRequest', [
                'patient_request_id'              => $patient_request->id,
                'medical_professional_id'         => $request->medical_professional_id,
                'social_professional_id'          => $request->social_professional_id,
                'travel_professional_id'          => $request->travel_professional_id,
                'cost_assistance_professional_id' => $request->cost_assistance_professional_id,
            ], $request);

            return response()->json(['message' => 'Solicitação tramitada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao tramitar solicitação: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => $request->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function movePatientRequestFromProcesses(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $patient_request->update([
                'medical_professional_id'         => null,
                'social_professional_id'          => null,
                'travel_professional_id'          => null,
                'cost_assistance_professional_id' => null,
                'back_to_medical'                 => null,
                'back_to_social'                  => null,
                'back_to_travel'                  => null,
                'back_to_cost_assistance'         => null,
            ]);

            $this->tfd()->commit();

            $this->auditService->log('movePatientRequestFromProcesses', [
                'patient_request_id' => $patient_request->id,
            ]);

            return response()->json(['message' => 'Solicitação transferida com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao mover solicitação de processos: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function movePatientRequestFromOthers(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $previousOwnerId = $patient_request->owner_professional_id;
            $userProfessional = Professional::where('user_id', auth()->id())->first();

            $patient_request->update([
                'owner_professional_id' => $userProfessional?->id,
            ]);

            $this->tfd()->commit();

            $this->auditService->log('movePatientRequestFromOthers', [
                'patient_request_id'    => $patient_request->id,
                'previous_owner_id'     => $previousOwnerId,
                'owner_professional_id' => $userProfessional?->id,
            ]);

            return response()->json(['message' => 'Solicitação transferida com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao mover solicitação de outros: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function movePatientRequestFromArchive(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $previousOwnerId = $patient_request->owner_professional_id;
            $userProfessional = Professional::where('user_id', auth()->id())->first();

            $patient_request->update([
                'owner_professional_id' => $userProfessional?->id,
                'is_owner_archived'     => false,
                'back_to_owner'         => 'Retirou do arquivo.',
            ]);

            $this->tfd()->commit();

            $this->auditService->log('movePatientRequestFromArchive', [
                'patient_request_id'    => $patient_request->id,
                'previous_owner_id'     => $previousOwnerId,
                'owner_professional_id' => $userProfessional?->id,
                'is_owner_archived'     => false,
            ]);

            return response()->json(['message' => 'Solicitação transferida com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao mover solicitação do arquivo: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function undoPatientRequest(PatientRequest $patient_request, Request $request, ?string $way = null): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $way = $way ?? $request->input('way');
            $reason = (string) $request->reason;

            switch ($request->to) {
                case 'user':
                    $patient_request->report()->update(['is_editable' => true]);
                    $patientCare = PatientCare::find($patient_request->report?->patient_care_id);

                    if ($patientCare) {
                        $patientCare->update([
                            'back_to_user' => $this->appendReason($patientCare->back_to_user, $reason),
                            'is_archived'  => false,
                        ]);
                    }
                    break;

                case 'owner':
                    $patient_request->update([
                        'back_to_owner'     => $this->appendReason($patient_request->back_to_owner, $reason),
                        'is_owner_archived' => false,
                    ]);

                    if ($way) {
                        $this->changeWay($patient_request, $patient_request->owner_professional_id, $way);
                    }
                    break;

                case 'medical':
                    $patient_request->update([
                        'back_to_medical'     => $this->appendReason($patient_request->back_to_medical, $reason),
                        'is_medical_archived' => false,
                    ]);

                    if ($way) {
                        $this->changeWay($patient_request, $patient_request->medical_professional_id, $way);
                    }
                    break;

                case 'social':
                    $patient_request->update([
                        'back_to_social'     => $this->appendReason($patient_request->back_to_social, $reason),
                        'is_social_archived' => false,
                    ]);

                    if ($way) {
                        $this->changeWay($patient_request, $patient_request->social_professional_id, $way);
                    }
                    break;

                case 'travel':
                    $patient_request->update([
                        'back_to_travel'     => $this->appendReason($patient_request->back_to_travel, $reason),
                        'is_travel_archived' => false,
                    ]);

                    if ($way) {
                        $this->changeWay($patient_request, $patient_request->travel_professional_id, $way);
                    }
                    break;

                case 'cost_assistance':
                    $patient_request->update([
                        'back_to_cost_assistance'     => $this->appendReason($patient_request->back_to_cost_assistance, $reason),
                        'is_cost_assistance_archived' => false,
                    ]);

                    if ($way) {
                        $this->changeWay($patient_request, $patient_request->cost_assistance_professional_id, $way);
                    }
                    break;
            }

            $this->tfd()->commit();

            $this->auditService->log('undoPatientRequest', [
                'patient_request_id' => $patient_request->id,
                'to'                 => $request->to,
                'way'                => $way,
            ], $request);

            return response()->json(['message' => 'Solicitação retornada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao desfazer/retornar solicitação: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => $request->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function finishBackPatientRequest(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $userProfessionalId = Professional::where('user_id', auth()->id())->value('id');

            $updates = ['back_to_owner' => null];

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

            $patient_request->update($updates);

            $this->tfd()->commit();

            $this->auditService->log('finishBackPatientRequest', [
                'patient_request_id' => $patient_request->id,
            ]);

            return response()->json(['message' => 'Solicitação atualizada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao finalizar retorno da solicitação: ' . $e->getMessage(), [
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
    | Gestão de Anexos da Solicitação
    |--------------------------------------------------------------------------
    */

    public function createPatientRequestAttachment(PatientRequest $patient_request, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $this->storage()->beginTransaction();

            $archiveId = $this->storeArchive($request->file('file'));

            $attachment = $patient_request->attachments()->create([
                'name'       => $request->input('name'),
                'archive_id' => $archiveId,
            ]);

            $this->tfd()->commit();
            $this->storage()->commit();

            $this->auditService->log('createPatientRequestAttachment', [
                'patient_request_id' => $patient_request->id,
                'attachment_id'      => $attachment->id,
                'archive_id'         => $archiveId,
                'name'               => $request->input('name'),
            ], $request);

            return response()->json(['message' => 'Anexo criado com sucesso.'], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            $this->storage()->rollBack();

            Log::error('Erro ao criar anexo da solicitação: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => $request->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function updatePatientRequestAttachment(PatientRequestAttachment $patient_request_attachment, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $this->storage()->beginTransaction();

            $payload = ['name' => $request->input('name')];

            if ($request->hasFile('file')) {
                $payload['archive_id'] = $this->storeArchive(
                    $request->file('file'),
                    $patient_request_attachment->archive_id
                );
            }

            $patient_request_attachment->update($payload);

            $this->tfd()->commit();
            $this->storage()->commit();

            $this->auditService->log('updatePatientRequestAttachment', [
                'patient_request_id' => $patient_request_attachment->patient_request_id,
                'attachment_id'      => $patient_request_attachment->id,
                'archive_id'         => $payload['archive_id'] ?? $patient_request_attachment->archive_id,
                'name'               => $request->input('name'),
            ], $request);

            return response()->json(['message' => 'Anexo atualizado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            $this->storage()->rollBack();

            Log::error('Erro ao atualizar anexo da solicitação: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => $request->ip(),
                'attachment_id'      => $patient_request_attachment->id,
                'patient_request_id' => $patient_request_attachment->patient_request_id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function deletePatientRequestAttachment(PatientRequestAttachment $patient_request_attachment): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $attachmentId = $patient_request_attachment->id;
            $requestId = $patient_request_attachment->patient_request_id;
            $patient_request_attachment->delete();

            $this->tfd()->commit();

            $this->auditService->log('deletePatientRequestAttachment', [
                'patient_request_id' => $requestId,
                'attachment_id'      => $attachmentId,
            ]);

            return response()->json(['message' => 'Anexo deletado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao deletar anexo da solicitação: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'attachment_id'      => $patient_request_attachment->id,
                'patient_request_id' => $patient_request_attachment->patient_request_id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Métodos Auxiliares Privados
    |--------------------------------------------------------------------------
    */

    private function storeArchive(UploadedFile $file, ?int $previousArchiveId = null): int
    {
        $fileContents = file_get_contents($file->getRealPath());
        $base64String = base64_encode($fileContents);
        $mimeType = $file->getClientMimeType();
        $dataUri = "data:{$mimeType};base64,{$base64String}";

        $archive = Archive::on(self::STORAGE_CONNECTION)->create(['archive' => $dataUri]);

        if ($previousArchiveId) {
            Archive::on(self::STORAGE_CONNECTION)
                ->where('id', $previousArchiveId)
                ->update(['ref_id' => $archive->id]);
        }

        return $archive->id;
    }

    private function appendReason(?string $current, string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            return (string) $current;
        }

        return $current ? "{$current}; {$reason}" : $reason;
    }

    private function changeWay(PatientRequest $patient_request, ?int $professionalId, string $way): void
    {
        if (! $professionalId) {
            return;
        }

        switch ($way) {
            case 'medical':
                $patient_request->update(['back_from_medical' => $professionalId]);
                break;
            case 'social':
                $patient_request->update(['back_from_social' => $professionalId]);
                break;
            case 'travel':
                $patient_request->update(['back_from_travel' => $professionalId]);
                break;
            case 'cost assistance':
                $patient_request->update(['back_from_cost_assistance' => $professionalId]);
                break;
        }
    }
}