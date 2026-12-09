<?php

namespace App\Services;

use App\Models\Archive;
use App\Models\Escort;
use App\Models\Module;
use App\Models\Patient;
use App\Models\PatientCare;
use App\Models\PatientCareEscort;
use App\Models\PatientInfo;
use App\Models\Report;
use App\Models\ReportAttachment;
use Exception;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PatientService
{
    private const MODULE_NAME = 'tfd';
    private const CORE_CONNECTION = 'core';
    private const STORAGE_CONNECTION = 'storage';

    private const PATIENT_FILE_MAP = [
        'file_cns'        => 'file_cns_id',
        'file_document'   => 'file_document_id',
        'file_deficiency' => 'file_deficiency_id',
        'file_address'    => 'file_address_id',
    ];

    private const PATIENT_INFO_FILE_MAP = [
        'file_sigadoc' => 'file_sigadoc_id',
    ];

    private const ESCORT_FILE_MAP = [
        'file_cns'      => 'file_cns_id',
        'file_document' => 'file_document_id',
        'file_address'  => 'file_address_id',
    ];

    private const PATIENT_INFO_FIELDS = [
        'observation',
        'control_number',
        'sigadoc',
    ];

    protected ?Module $module;

    public function __construct(
        protected AuditService $auditService
    ) {
        $this->module = Module::where('name', self::MODULE_NAME)->first();
    }

    private function tfd(): Connection
    {
        return DB::connection();
    }

    private function core(): Connection
    {
        return DB::connection(self::CORE_CONNECTION);
    }

    private function storage(): Connection
    {
        return DB::connection(self::STORAGE_CONNECTION);
    }

    public function calcBalance(PatientCare $patient_care): JsonResponse
    {
        try {
            $patient_care->loadMissing([
                'reports.patientRequests.costAssistances.costAssistanceDailies.dailyCost',
                'reports.patientRequests.accountabilities.accountabilityDailies.dailyCost',
            ]);

            $patientRequests = $patient_care->reports->flatMap->patientRequests;

            $totalCosts = $patientRequests
                ->flatMap->costAssistances
                ->flatMap->costAssistanceDailies
                ->sum(fn ($daily) => (float) $daily->amount * (float) optional($daily->dailyCost)->value);

            $totalAccountabilities = $patientRequests
                ->flatMap->accountabilities
                ->flatMap->accountabilityDailies
                ->sum(fn ($daily) => (float) $daily->amount * (float) optional($daily->dailyCost)->value);

            $balance = round($totalCosts - $totalAccountabilities, 2);

            return response()->json($balance, JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            Log::error('Erro ao calcular saldo do paciente: ' . $e->getMessage(), [
                'actor_id'        => auth()->id(),
                'ip'              => request()->ip(),
                'patient_care_id' => $patient_care->id,
                'trace'           => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function createPatient(Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $this->core()->beginTransaction();
            $this->storage()->beginTransaction();

            $patientPayload = $this->getPatientPayload($request);

            $patient = Patient::on(self::CORE_CONNECTION)
                ->where(function ($query) use ($patientPayload) {
                    if (!empty($patientPayload['cns'])) {
                        $query->where('cns', $patientPayload['cns']);
                    }
                    if (!empty($patientPayload['document'])) {
                        $query->orWhere('document', $patientPayload['document']);
                    }
                })
                ->first();

            if ($patient) {
                $patient->update($patientPayload);
                $patientId = $patient->id;
            } else {
                $patientId = $this->core()->table('patients')->insertGetId($patientPayload);
                $patient = Patient::on(self::CORE_CONNECTION)->findOrFail($patientId);
            }

            $patientCareId = $this->core()
                ->table('patient_cares')
                ->insertGetId([
                    'patient_id' => $patientId,
                    'module_id'  => auth()->user()->module_id,
                    'user_id'    => auth()->user()->id,
                ]);

            $this->processFileAttachments($patient, $request, self::PATIENT_FILE_MAP);

            $patientInfo = PatientInfo::query()->updateOrCreate(
                ['patient_id' => $patientId],
                $request->only(self::PATIENT_INFO_FIELDS)
            );

            $this->processFileAttachments($patientInfo, $request, self::PATIENT_INFO_FILE_MAP);

            $this->tfd()->commit();
            $this->core()->commit();
            $this->storage()->commit();

            $this->auditService->log('createPatient', [
                'patient_care_id' => $patientCareId,
                'patient_id'      => $patientId,
                'cns'             => $patientPayload['cns'] ?? null,
                'document'        => $patientPayload['document'] ?? null,
            ], $request);

            return response()->json(['message' => 'Paciente cadastrado com sucesso.'], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            $this->core()->rollBack();
            $this->storage()->rollBack();

            Log::error('Erro ao cadastrar paciente: ' . $e->getMessage(), [
                'actor_id' => auth()->id(),
                'ip'       => $request->ip(),
                'trace'    => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function updatePatient(PatientCare $patient_care, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $this->core()->beginTransaction();
            $this->storage()->beginTransaction();

            $patient = $patient_care->patient;
            $patientPayload = $this->getPatientPayload($request);
            $patient->update($patientPayload);

            $this->processFileAttachments($patient, $request, self::PATIENT_FILE_MAP);

            $patientInfo = PatientInfo::query()->updateOrCreate(
                ['patient_id' => $patient->id],
                $request->only(self::PATIENT_INFO_FIELDS)
            );

            $this->processFileAttachments($patientInfo, $request, self::PATIENT_INFO_FILE_MAP);

            $this->tfd()->commit();
            $this->core()->commit();
            $this->storage()->commit();

            $this->auditService->log('updatePatient', [
                'patient_care_id' => $patient_care->id,
                'patient_id'      => $patient->id,
                'cns'             => $patientPayload['cns'] ?? null,
                'document'        => $patientPayload['document'] ?? null,
            ], $request);

            return response()->json(['message' => 'Paciente atualizado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            $this->core()->rollBack();
            $this->storage()->rollBack();

            Log::error('Erro ao atualizar paciente: ' . $e->getMessage(), [
                'actor_id'        => auth()->id(),
                'ip'              => $request->ip(),
                'patient_care_id' => $patient_care->id,
                'trace'           => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function archivePatient(PatientCare $patient_care): JsonResponse
    {
        try {
            $this->core()->beginTransaction();
            $patient_care->update(['is_archived' => true]);
            $this->core()->commit();

            $this->auditService->log('archivePatient', [
                'patient_care_id' => $patient_care->id,
                'patient_id'      => $patient_care->patient_id,
                'is_archived'     => true,
            ]);

            return response()->json(['message' => 'Paciente arquivado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->core()->rollBack();
            Log::error('Erro ao arquivar paciente: ' . $e->getMessage(), [
                'actor_id'        => auth()->id(),
                'ip'              => request()->ip(),
                'patient_care_id' => $patient_care->id,
                'trace'           => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function movePatientFromArchive(PatientCare $patient_care): JsonResponse
    {
        try {
            $this->core()->beginTransaction();
            $previousUserId = $patient_care->user_id;

            $patient_care->update([
                'is_archived'  => false,
                'user_id'      => auth()->user()->id,
                'back_to_user' => 'Retirou do arquivo',
            ]);

            $this->core()->commit();

            $this->auditService->log('movePatientFromArchive', [
                'patient_care_id'  => $patient_care->id,
                'patient_id'       => $patient_care->patient_id,
                'previous_user_id' => $previousUserId,
                'new_user_id'      => auth()->id(),
                'is_archived'      => false,
            ]);

            return response()->json(['message' => 'Paciente transferido para sua caixa.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->core()->rollBack();
            Log::error('Erro ao transferir paciente do arquivo: ' . $e->getMessage(), [
                'actor_id'        => auth()->id(),
                'ip'              => request()->ip(),
                'patient_care_id' => $patient_care->id,
                'trace'           => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function movePatientFromOthers(PatientCare $patient_care): JsonResponse
    {
        try {
            $this->core()->beginTransaction();
            $previousUserId = $patient_care->user_id;

            $patient_care->update([
                'user_id' => auth()->user()->id,
            ]);

            $this->core()->commit();

            $this->auditService->log('movePatientFromOthers', [
                'patient_care_id'  => $patient_care->id,
                'patient_id'       => $patient_care->patient_id,
                'previous_user_id' => $previousUserId,
                'new_user_id'      => auth()->id(),
            ]);

            return response()->json(['message' => 'Paciente transferido para sua caixa.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->core()->rollBack();
            Log::error('Erro ao transferir paciente do setor outros: ' . $e->getMessage(), [
                'actor_id'        => auth()->id(),
                'ip'              => request()->ip(),
                'patient_care_id' => $patient_care->id,
                'trace'           => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function validatePatient(PatientCare $patient_care): JsonResponse
    {
        try {
            $this->core()->beginTransaction();
            $previousValid = (bool) $patient_care->is_valid;
            $nextValid = !$previousValid;
            $patient_care->update(['is_valid' => $nextValid]);
            $this->core()->commit();

            $this->auditService->log('validatePatient', [
                'patient_care_id' => $patient_care->id,
                'patient_id'      => $patient_care->patient_id,
                'previous_valid'  => $previousValid,
                'next_valid'      => $nextValid,
            ]);

            $statusText = $nextValid ? 'validado' : 'invalidado';

            return response()->json(['message' => "Paciente {$statusText} com sucesso."], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->core()->rollBack();
            Log::error('Erro ao validar paciente: ' . $e->getMessage(), [
                'actor_id'        => auth()->id(),
                'ip'              => request()->ip(),
                'patient_care_id' => $patient_care->id,
                'trace'           => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function finishBackPatient(PatientCare $patient_care): JsonResponse
    {
        try {
            $this->core()->beginTransaction();
            $previousBackToUser = $patient_care->back_to_user;
            $patient_care->update(['back_to_user' => null]);
            $this->core()->commit();

            $this->auditService->log('finishBackPatient', [
                'patient_care_id'       => $patient_care->id,
                'patient_id'            => $patient_care->patient_id,
                'previous_back_to_user' => $previousBackToUser,
            ]);

            return response()->json(['message' => 'Retorno finalizado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->core()->rollBack();
            Log::error('Erro ao finalizar retorno do paciente: ' . $e->getMessage(), [
                'actor_id'        => auth()->id(),
                'ip'              => request()->ip(),
                'patient_care_id' => $patient_care->id,
                'trace'           => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function createEscort(PatientCare $patient_care, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $this->storage()->beginTransaction();

            $escortPayload = $this->getEscortPayload($request);

            $escort = Escort::query()
                ->where(function ($query) use ($escortPayload) {
                    if (!empty($escortPayload['cns'])) {
                        $query->where('cns', $escortPayload['cns']);
                    }
                    if (!empty($escortPayload['document'])) {
                        $query->orWhere('document', $escortPayload['document']);
                    }
                })
                ->first();

            if ($escort) {
                $escort->update($escortPayload);
                $escort->patientCareEscort()->firstOrCreate([
                    'patient_care_id' => $patient_care->id,
                ]);
            } else {
                $escort = $patient_care->escorts()->create($escortPayload);
            }

            $this->processFileAttachments($escort, $request, self::ESCORT_FILE_MAP);

            $this->tfd()->commit();
            $this->storage()->commit();

            $this->auditService->log('createEscort', [
                'patient_care_id' => $patient_care->id,
                'escort_id'       => $escort->id,
                'cns'             => $escortPayload['cns'] ?? null,
                'document'        => $escortPayload['document'] ?? null,
            ], $request);

            return response()->json(['message' => 'Acompanhante criado com sucesso.'], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            $this->storage()->rollBack();

            Log::error('Erro ao criar acompanhante: ' . $e->getMessage(), [
                'actor_id'        => auth()->id(),
                'ip'              => $request->ip(),
                'patient_care_id' => $patient_care->id,
                'trace'           => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function updateEscort(Escort $escort, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $this->core()->beginTransaction();
            $this->storage()->beginTransaction();

            $escortPayload = $this->getEscortPayload($request);

            if ($escortPayload['is_same_address']) {
                $patient = $escort->patientCareEscort?->patientCare?->patient;

                if ($patient) {
                    $escortPayload = array_merge($escortPayload, [
                        'cep'             => $this->onlyDigits($patient->cep),
                        'address'         => $patient->address,
                        'number'          => $patient->number,
                        'complement'      => $patient->complement,
                        'neighborhood'    => $patient->neighborhood,
                        'city'            => $patient->city,
                        'state'           => $patient->state,
                        'file_address_id' => $request->hasFile('file_address')
                            ? $escort->file_address_id
                            : $patient->file_address_id,
                    ]);
                }
            }

            $escort->update($escortPayload);

            $this->processFileAttachments($escort, $request, self::ESCORT_FILE_MAP);

            $this->tfd()->commit();
            $this->core()->commit();
            $this->storage()->commit();

            $this->auditService->log('updateEscort', [
                'escort_id'       => $escort->id,
                'cns'             => $escortPayload['cns'] ?? null,
                'document'        => $escortPayload['document'] ?? null,
                'is_same_address' => $escortPayload['is_same_address'] ?? false,
            ], $request);

            return response()->json(['message' => 'Acompanhante atualizado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            $this->core()->rollBack();
            $this->storage()->rollBack();

            Log::error('Erro ao atualizar acompanhante: ' . $e->getMessage(), [
                'actor_id'  => auth()->id(),
                'ip'        => $request->ip(),
                'escort_id' => $escort->id,
                'trace'     => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function deleteEscort(PatientCareEscort $patient_care_escort): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $linkId = $patient_care_escort->id;
            $patientCareId = $patient_care_escort->patient_care_id;
            $escortId = $patient_care_escort->escort_id;
            $patient_care_escort->delete();
            $this->tfd()->commit();

            $this->auditService->log('deleteEscort', [
                'patient_care_escort_id' => $linkId,
                'patient_care_id'        => $patientCareId,
                'escort_id'              => $escortId,
            ]);

            return response()->json(['message' => 'Acompanhante deletado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            Log::error('Erro ao deletar acompanhante: ' . $e->getMessage(), [
                'actor_id'               => auth()->id(),
                'ip'                     => request()->ip(),
                'patient_care_escort_id' => $patient_care_escort->id,
                'trace'                  => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function createReport(PatientCare $patient_care, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $reportPayload = $this->getReportPayload($request);
            $report = $patient_care->reports()->create($reportPayload);

            $this->tfd()->commit();

            $this->auditService->log('createReport', [
                'patient_care_id' => $patient_care->id,
                'report_id'       => $report->id,
                'cid_id'          => $reportPayload['cid_id'] ?? null,
                'protocol'        => $reportPayload['protocol'] ?? null,
            ], $request);

            return response()->json(['message' => 'Laudo criado com sucesso.'], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            Log::error('Erro ao criar laudo: ' . $e->getMessage(), [
                'actor_id'        => auth()->id(),
                'ip'              => $request->ip(),
                'patient_care_id' => $patient_care->id,
                'trace'           => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function updateReport(Report $report, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $reportPayload = $this->getReportPayload($request);
            $report->update($reportPayload);

            $this->tfd()->commit();

            $this->auditService->log('updateReport', [
                'report_id'       => $report->id,
                'patient_care_id' => $report->patient_care_id,
                'cid_id'          => $reportPayload['cid_id'] ?? null,
                'protocol'        => $reportPayload['protocol'] ?? null,
            ], $request);

            return response()->json(['message' => 'Laudo atualizado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            Log::error('Erro ao atualizar laudo: ' . $e->getMessage(), [
                'actor_id'  => auth()->id(),
                'ip'        => $request->ip(),
                'report_id' => $report->id,
                'trace'     => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function deleteReport(Report $report): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $reportId = $report->id;
            $patientCareId = $report->patient_care_id;
            $report->delete();
            $this->tfd()->commit();

            $this->auditService->log('deleteReport', [
                'report_id'       => $reportId,
                'patient_care_id' => $patientCareId,
            ]);

            return response()->json(['message' => 'Laudo deletado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            Log::error('Erro ao deletar laudo: ' . $e->getMessage(), [
                'actor_id'  => auth()->id(),
                'ip'        => request()->ip(),
                'report_id' => $report->id,
                'trace'     => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function createReportAttachment(Report $report, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $this->storage()->beginTransaction();

            $archiveId = $this->storeArchive($request->file('file'));

            $attachment = $report->attachments()->create([
                'name'       => $request->input('name'),
                'archive_id' => $archiveId,
            ]);

            $this->tfd()->commit();
            $this->storage()->commit();

            $this->auditService->log('createReportAttachment', [
                'attachment_id' => $attachment->id,
                'report_id'     => $report->id,
                'archive_id'    => $archiveId,
                'name'          => $request->input('name'),
            ], $request);

            return response()->json(['message' => 'Anexo criado com sucesso.'], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            $this->storage()->rollBack();

            Log::error('Erro ao criar anexo do laudo: ' . $e->getMessage(), [
                'actor_id'  => auth()->id(),
                'ip'        => $request->ip(),
                'report_id' => $report->id,
                'trace'     => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function updateReportAttachment(ReportAttachment $attachment, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $this->storage()->beginTransaction();

            $data = [
                'name' => $request->input('name'),
            ];

            if ($request->hasFile('file')) {
                $data['archive_id'] = $this->storeArchive($request->file('file'), $attachment->archive_id);
            }

            $attachment->update($data);

            $this->tfd()->commit();
            $this->storage()->commit();

            $this->auditService->log('updateReportAttachment', [
                'attachment_id' => $attachment->id,
                'report_id'     => $attachment->report_id,
                'archive_id'    => $data['archive_id'] ?? $attachment->archive_id,
                'name'          => $request->input('name'),
            ], $request);

            return response()->json(['message' => 'Anexo atualizado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            $this->storage()->rollBack();

            Log::error('Erro ao atualizar anexo do laudo: ' . $e->getMessage(), [
                'actor_id'      => auth()->id(),
                'ip'            => $request->ip(),
                'attachment_id' => $attachment->id,
                'trace'         => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    public function deleteReportAttachment(ReportAttachment $report_attachment): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();
            $attachmentId = $report_attachment->id;
            $reportId = $report_attachment->report_id;
            $report_attachment->delete();
            $this->tfd()->commit();

            $this->auditService->log('deleteReportAttachment', [
                'attachment_id' => $attachmentId,
                'report_id'     => $reportId,
            ]);

            return response()->json(['message' => 'Anexo deletado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();
            Log::error('Erro ao deletar anexo do laudo: ' . $e->getMessage(), [
                'actor_id'      => auth()->id(),
                'ip'            => request()->ip(),
                'attachment_id' => $report_attachment->id,
                'trace'         => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    private function getPatientPayload(Request $request): array
    {
        return [
            'name'           => $request->name,
            'cns'            => $this->onlyDigits($request->cns),
            'document_type'  => $request->document_type,
            'document'       => $this->onlyDigits($request->document),
            'birth_date'     => $request->birth_date,
            'gender'         => $request->gender,
            'newborn'        => $request->newborn,
            'race'           => $request->race,
            'ethnicity'      => $request->ethnicity,
            'marital_status' => $request->marital_status,
            'mother_name'    => $request->mother_name,
            'father_name'    => $request->father_name,
            'naturalness'    => $request->naturalness,
            'phone'          => $this->onlyDigits($request->phone),
            'cell_phone'     => $this->onlyDigits($request->cell_phone),
            'email'          => $request->email,
            'profession'     => $request->profession,
            'deficiency'     => $request->deficiency,
            'cep'            => $this->onlyDigits($request->cep),
            'address'        => $request->address,
            'number'         => $request->number,
            'complement'     => $request->complement,
            'neighborhood'   => $request->neighborhood,
            'city'           => $request->city,
            'state'          => $request->state,
        ];
    }

    private function getEscortPayload(Request $request): array
    {
        return [
            'cns'             => $this->onlyDigits($request->cns),
            'document'        => $this->onlyDigits($request->document),
            'name'            => $request->name,
            'relation'        => $request->relation,
            'birth_date'      => $request->birth_date,
            'gender'          => $request->gender,
            'is_same_address' => $request->boolean('is_same_address'),
            'cep'             => $this->onlyDigits($request->cep),
            'address'         => $request->address,
            'number'          => $request->number,
            'complement'      => $request->complement,
            'neighborhood'    => $request->neighborhood,
            'city'            => $request->city,
            'state'           => $request->state,
        ];
    }

    protected function getReportPayload(Request $request): array
    {
        return [
            'protocol'    => $request->input('protocol'),
            'specialty'   => $request->input('specialty'),
            'cid_id'      => $request->input('cid_id'),
            'lawsuit'     => $request->boolean('lawsuit'),
            'diagnosis'   => $request->input('diagnosis'),
            'is_editable' => true,
            'is_export'   => false,
        ];
    }

    private function onlyDigits(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return preg_replace('/\D/', '', (string) $value);
    }

    private function processFileAttachments(Model $model, Request $request, array $fileMap): void
    {
        $updates = [];

        foreach ($fileMap as $inputKey => $columnKey) {
            if ($request->hasFile($inputKey)) {
                $updates[$columnKey] = $this->storeArchive($request->file($inputKey));
            }
        }

        if (!empty($updates)) {
            $model->update($updates);
        }
    }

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
}