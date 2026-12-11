<?php

namespace App\Services;

use App\Models\Escort;
use App\Models\Passenger;
use App\Models\Patient;
use App\Models\PatientRequest;
use App\Models\Professional;
use App\Models\Travel;
use App\Models\TravelRoute;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TravelService
{
    private const TRAVEL_FIELDS = [
        'origin',
        'destination',
        'transportation',
        'type',
        'locator',
        'departure_date',
        'description',
        'company',
        'os',
    ];

    private const PASSENGER_FIELDS = [
        'tariff',
        'tax',
        'type',
        'gender',
        'seat',
        'ticket',
        'discount',
    ];

    private const ROUTE_FIELDS = [
        'departure',
        'arrival',
        'origin',
        'destination',
        'flight',
        'airplane',
        'class',
        'scales',
        'family',
        'distance',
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
     * Alternar marcação de sobrestado/paralisação da viagem.
     */
    public function haltedPatientRequest(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $previousBookmark = (bool) $patient_request->is_travel_bookmark;
            $nextBookmark = !$previousBookmark;

            $patient_request->update(['is_travel_bookmark' => $nextBookmark]);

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

            Log::error('Erro ao alternar sobrestado da viagem: ' . $e->getMessage(), [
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
                'back_to_travel'         => 'Retirou do arquivo',
                'is_travel_archived'     => false,
                'travel_professional_id' => $professionalId,
            ]);

            $this->tfd()->commit();

            $this->auditService->log('movePatientRequestFromArchive', [
                'patient_request_id'     => $patient_request->id,
                'travel_professional_id' => $professionalId,
                'is_travel_archived'     => false,
            ]);

            return response()->json(['message' => 'Solicitação retirada do arquivo.'], JsonResponse::HTTP_OK);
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

    /**
     * Transferir solicitação a partir do setor "Outros".
     */
    public function movePatientRequestFromOthers(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $previousProfessionalId = $patient_request->travel_professional_id;
            $professionalId = $this->currentProfessionalId();

            $patient_request->update([
                'travel_professional_id' => $professionalId,
            ]);

            $this->tfd()->commit();

            $this->auditService->log('movePatientRequestFromOthers', [
                'patient_request_id'              => $patient_request->id,
                'previous_travel_professional_id' => $previousProfessionalId,
                'travel_professional_id'          => $professionalId,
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

    /**
     * Finalizar devolução/retorno atribuído à viagem.
     */
    public function finishBackPatientRequest(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $userProfessionalId = $this->currentProfessionalId();
            $updates = ['back_to_travel' => null];

            if ($userProfessionalId !== null) {
                foreach (['back_from_medical', 'back_from_social', 'back_from_travel', 'back_from_cost_assistance'] as $field) {
                    if ((int) $patient_request->{$field} === $userProfessionalId) {
                        $updates[$field] = null;
                    }
                }
            }

            $patient_request->update($updates);

            $this->tfd()->commit();

            $this->auditService->log('finishBackPatientRequest', [
                'patient_request_id' => $patient_request->id,
                'cleared_fields'     => array_keys($updates),
            ]);

            return response()->json(['message' => 'Solicitação atualizada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao finalizar retorno da viagem: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => request()->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Arquivar etapa de viagem da solicitação.
     */
    public function archivePatientRequest(PatientRequest $patient_request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $patient_request->update(['is_travel_archived' => true]);

            $this->tfd()->commit();

            $this->auditService->log('archivePatientRequest', [
                'patient_request_id' => $patient_request->id,
                'is_travel_archived' => true,
            ]);

            return response()->json(['message' => 'Solicitação arquivada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao arquivar viagem da solicitação: ' . $e->getMessage(), [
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
    | Integração e Importação de Passagens
    |--------------------------------------------------------------------------
    */

    /**
     * Importar passagens/viagens via Webservice externo.
     */
    public function importTravels(Request $request): JsonResponse
    {
        try {
            $importAt = $request->input('import_at');
            $issueDate = Carbon::parse($importAt)->format('d/m/Y');

            $response = Http::timeout(300)->get(config('services.tfd_ws.url'), [
                'user'      => config('services.tfd_ws.user'),
                'pwd'       => config('services.tfd_ws.password'),
                'dtEmissao' => $issueDate,
            ]);

            if ($response->failed()) {
                return response()->json([
                    'message' => 'Falha ao consultar o webservice de passagens.',
                ], JsonResponse::HTTP_BAD_GATEWAY);
            }

            libxml_use_internal_errors(true);
            $xmlObject = simplexml_load_string($response->body());
            libxml_clear_errors();

            if ($xmlObject === false) {
                return response()->json([
                    'message' => 'Resposta XML inválida recebida do webservice.',
                ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }

            $reservations = $this->extractReservations($xmlObject);

            $this->tfd()->beginTransaction();

            $updatedOs = [];

            foreach ($reservations as $reservation) {
                $os = $reservation['numeroOs'] ?? null;

                if (empty($os)) {
                    continue;
                }

                $travel = Travel::where('os', $os)->first();

                if (!$travel) {
                    continue;
                }

                if (!in_array($os, $updatedOs, true)) {
                    $travel->update([
                        'origin'         => $reservation['origem'] ?? $travel->origin,
                        'destination'    => $reservation['destino'] ?? $travel->destination,
                        'type'           => $reservation['tipo'] ?? $travel->type,
                        'locator'        => $reservation['localizador'] ?? $travel->locator,
                        'departure_date' => !empty($reservation['dataEmbarque'])
                            ? Carbon::parse($reservation['dataEmbarque'])->format('Y-m-d')
                            : $travel->departure_date,
                        'description'    => $reservation['descricaoOs'] ?? $travel->description,
                        'company'        => $reservation['cia'] ?? $travel->company,
                    ]);

                    foreach ($this->normalizeList($reservation['trechos']['trecho'] ?? null) as $route) {
                        $travel->travelRoutes()->create([
                            'departure'   => $route['dataPartida'] ?? null,
                            'arrival'     => $route['dataChegada'] ?? null,
                            'origin'      => $route['dsOrigem'] ?? null,
                            'destination' => $route['dsDestino'] ?? null,
                            'family'      => $route['familia'] ?? null,
                        ]);
                    }

                    $updatedOs[] = $os;
                }

                foreach ($this->normalizeList($reservation['passageiros']['passageiro'] ?? null) as $passengerData) {
                    $this->createPassengerFromImport($travel, $passengerData);
                }
            }

            $this->tfd()->commit();

            $this->auditService->log('importTravels', [
                'import_at'  => $importAt,
                'issue_date' => $issueDate,
                'updated_os' => $updatedOs,
            ], $request);

            return response()->json(['message' => 'Passagens importadas com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            if ($this->tfd()->transactionLevel() > 0) {
                $this->tfd()->rollBack();
            }

            Log::error('Erro ao importar passagens: ' . $e->getMessage(), [
                'actor_id' => auth()->id(),
                'ip'       => $request->ip(),
                'trace'    => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Gestão de Viagens (Travels)
    |--------------------------------------------------------------------------
    */

    /**
     * Criar registro de viagem.
     */
    public function createTravel(PatientRequest $patient_request, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $travelData = array_merge(
                $request->only(self::TRAVEL_FIELDS),
                [
                    'transportation' => $request->input('transportation', ''),
                ]
            );

            $travel = $patient_request->travels()->create($travelData);

            $this->tfd()->commit();

            $this->auditService->log('createTravel', [
                'patient_request_id' => $patient_request->id,
                'travel_id'          => $travel->id,
            ], $request);

            return response()->json([
                'message' => 'Viagem criada com sucesso.',
                'data'    => $travel,
            ], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao criar viagem: ' . $e->getMessage(), [
                'actor_id'           => auth()->id(),
                'ip'                 => $request->ip(),
                'patient_request_id' => $patient_request->id,
                'trace'              => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Atualizar dados da viagem.
     */
    public function updateTravel(Travel $travel, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $travel->update($request->only(self::TRAVEL_FIELDS));

            $this->tfd()->commit();

            $this->auditService->log('updateTravel', [
                'travel_id'          => $travel->id,
                'patient_request_id' => $travel->patient_request_id,
            ], $request);

            return response()->json(['message' => 'Viagem atualizada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao atualizar viagem: ' . $e->getMessage(), [
                'actor_id'  => auth()->id(),
                'ip'        => $request->ip(),
                'travel_id' => $travel->id,
                'trace'     => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Excluir registro de viagem.
     */
    public function deleteTravel(Travel $travel): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $travelId = $travel->id;
            $patientRequestId = $travel->patient_request_id;
            $travel->delete();

            $this->tfd()->commit();

            $this->auditService->log('deleteTravel', [
                'travel_id'          => $travelId,
                'patient_request_id' => $patientRequestId,
            ]);

            return response()->json(['message' => 'Viagem deletada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao deletar viagem: ' . $e->getMessage(), [
                'actor_id'  => auth()->id(),
                'ip'        => request()->ip(),
                'travel_id' => $travel->id,
                'trace'     => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Gestão de Passageiros (Passengers)
    |--------------------------------------------------------------------------
    */

    /**
     * Adicionar passageiro à viagem.
     */
    public function createPassenger(Travel $travel, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $isPatient = filter_var($request->input('is_patient'), FILTER_VALIDATE_BOOLEAN);

            $passengerData = array_merge(
                $request->only(self::PASSENGER_FIELDS),
                [
                    'is_patient' => $isPatient,
                    'patient_id' => $isPatient ? $request->input('passenger_id') : null,
                    'escort_id'  => !$isPatient ? $request->input('passenger_id') : null,
                ]
            );

            $passenger = $travel->passengers()->create($passengerData);

            $this->tfd()->commit();

            $this->auditService->log('createPassenger', [
                'travel_id'    => $travel->id,
                'passenger_id' => $passenger->id,
                'is_patient'   => $isPatient,
            ], $request);

            return response()->json([
                'message' => 'Passageiro criado com sucesso.',
                'data'    => $passenger,
            ], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao criar passageiro: ' . $e->getMessage(), [
                'actor_id'  => auth()->id(),
                'ip'        => $request->ip(),
                'travel_id' => $travel->id,
                'trace'     => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Atualizar dados do passageiro.
     */
    public function updatePassenger(Passenger $passenger, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $passenger->update(
                $request->only(['tariff', 'tax', 'gender', 'seat', 'ticket', 'discount'])
            );

            $this->tfd()->commit();

            $this->auditService->log('updatePassenger', [
                'passenger_id' => $passenger->id,
                'travel_id'    => $passenger->travel_id,
            ], $request);

            return response()->json(['message' => 'Passageiro atualizado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao atualizar passageiro: ' . $e->getMessage(), [
                'actor_id'     => auth()->id(),
                'ip'           => $request->ip(),
                'passenger_id' => $passenger->id,
                'trace'        => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Excluir passageiro da viagem.
     */
    public function deletePassenger(Passenger $passenger): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $passengerId = $passenger->id;
            $travelId = $passenger->travel_id;
            $passenger->delete();

            $this->tfd()->commit();

            $this->auditService->log('deletePassenger', [
                'passenger_id' => $passengerId,
                'travel_id'    => $travelId,
            ]);

            return response()->json(['message' => 'Passageiro deletado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao deletar passageiro: ' . $e->getMessage(), [
                'actor_id'     => auth()->id(),
                'ip'           => request()->ip(),
                'passenger_id' => $passenger->id,
                'trace'        => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Gestão de Rotas/Trechos de Viagem (TravelRoutes)
    |--------------------------------------------------------------------------
    */

    /**
     * Criar rota/trecho para a viagem.
     */
    public function createTravelRoute(Travel $travel, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $route = $travel->routes()->create(
                $request->only(self::ROUTE_FIELDS)
            );

            $this->tfd()->commit();

            $this->auditService->log('createTravelRoute', [
                'travel_id'       => $travel->id,
                'travel_route_id' => $route->id,
            ], $request);

            return response()->json([
                'message' => 'Rota criada com sucesso.',
                'data'    => $route,
            ], JsonResponse::HTTP_CREATED);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao criar rota da viagem: ' . $e->getMessage(), [
                'actor_id'  => auth()->id(),
                'ip'        => $request->ip(),
                'travel_id' => $travel->id,
                'trace'     => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Atualizar rota/trecho da viagem.
     */
    public function updateTravelRoute(TravelRoute $travel_route, Request $request): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $travel_route->update($request->only(self::ROUTE_FIELDS));

            $this->tfd()->commit();

            $this->auditService->log('updateTravelRoute', [
                'travel_route_id' => $travel_route->id,
                'travel_id'       => $travel_route->travel_id,
            ], $request);

            return response()->json(['message' => 'Rota atualizada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao atualizar rota da viagem: ' . $e->getMessage(), [
                'actor_id'        => auth()->id(),
                'ip'              => $request->ip(),
                'travel_route_id' => $travel_route->id,
                'trace'           => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Excluir rota/trecho da viagem.
     */
    public function deleteTravelRoute(TravelRoute $travel_route): JsonResponse
    {
        try {
            $this->tfd()->beginTransaction();

            $routeId = $travel_route->id;
            $travelId = $travel_route->travel_id;
            $travel_route->delete();

            $this->tfd()->commit();

            $this->auditService->log('deleteTravelRoute', [
                'travel_route_id' => $routeId,
                'travel_id'       => $travelId,
            ]);

            return response()->json(['message' => 'Rota deletada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Exception $e) {
            $this->tfd()->rollBack();

            Log::error('Erro ao deletar rota da viagem: ' . $e->getMessage(), [
                'actor_id'        => auth()->id(),
                'ip'              => request()->ip(),
                'travel_route_id' => $travel_route->id,
                'trace'           => $e->getTraceAsString(),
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
     * @return array<int, array<string, mixed>>
     */
    private function extractReservations(\SimpleXMLElement $xmlObject): array
    {
        $decoded = json_decode(json_encode($xmlObject), true);

        if (!is_array($decoded)) {
            return [];
        }

        $firstGroup = reset($decoded);

        return $this->normalizeList($firstGroup);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeList(mixed $value): array
    {
        if (!is_array($value) || empty($value)) {
            return [];
        }

        return array_is_list($value) ? $value : [$value];
    }

    /**
     * @param  array<string, mixed>  $passengerData
     */
    private function createPassengerFromImport(Travel $travel, array $passengerData): void
    {
        $isEscort = filter_var($passengerData['isAcompanhante'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $document = $passengerData['cpf'] ?? null;

        $baseAttributes = [
            'tariff'   => $passengerData['tarifa'] ?? null,
            'tax'      => $passengerData['taxas'] ?? null,
            'type'     => $passengerData['tipo'] ?? null,
            'gender'   => $passengerData['sexo'] ?? null,
            'ticket'   => $passengerData['numeroDoBilhete'] ?? null,
            'discount' => $passengerData['du'] ?? null,
        ];

        if ($isEscort) {
            $escortId = $document ? Escort::where('document', $document)->value('id') : null;

            $travel->passengers()->create(array_merge($baseAttributes, [
                'is_patient' => false,
                'escort_id'  => $escortId,
            ]));

            return;
        }

        $patientId = $document ? Patient::where('document', $document)->value('id') : null;

        $travel->passengers()->create(array_merge($baseAttributes, [
            'is_patient' => true,
            'patient_id' => $patientId,
        ]));
    }
}