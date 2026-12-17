<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Professional;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PaymentService
{
    /**
     * Campos editáveis pelo formulário de atualização do pagamento.
     * Devem existir no $fillable da model Payment.
     */
    private const PAYMENT_FIELDS = [
        'sigadoc',
        'creditor',
        'document_number',
    ];

    public function __construct(
        protected AuditService $auditService,
        protected PDFBuilderService $pdfBuilderService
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
    | Tramitação e Mudança de Estados do Pagamento
    |--------------------------------------------------------------------------
    */

    /**
     * Alternar marcação de sobrestado/paralisação do pagamento.
     */
    public function haltedPayment(Payment $payment): JsonResponse
    {
        try {
            $nextBookmark = ! (bool) $payment->is_payment_bookmark;

            $this->tfd()->transaction(function () use ($payment, $nextBookmark) {
                $payment->update([
                    'is_payment_bookmark' => $nextBookmark,
                ]);
            });

            $this->auditService->log($payment);

            $message = $nextBookmark
                ? 'Solicitação marcada em sobrestado.'
                : 'Solicitação desmarcada em sobrestado.';

            return response()->json(['message' => $message], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao alternar sobrestado do pagamento: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Arquivar etapa de pagamento da solicitação.
     */
    public function archivePayment(Payment $payment): JsonResponse
    {
        try {
            $this->tfd()->transaction(function () use ($payment) {
                $payment->update([
                    'is_payment_archived' => true,
                ]);
            });

            $this->auditService->log($payment);

            return response()->json(['message' => 'Solicitação arquivada com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao arquivar pagamento: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Atualizar dados cadastrais do pagamento.
     */
    public function updatePayment(Payment $payment, array $data): JsonResponse
    {
        try {
            $payload = Arr::only($data, self::PAYMENT_FIELDS);

            if (empty($payload)) {
                return response()->json(
                    ['message' => 'Nenhum campo válido foi informado para atualização.'],
                    JsonResponse::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            $this->tfd()->transaction(function () use ($payment, $payload) {
                $payment->update($payload);
            });

            $this->auditService->log($payment);

            return response()->json(['message' => 'Pagamento atualizado com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao atualizar pagamento: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Restaurar pagamento arquivado.
     */
    public function movePaymentFromArchive(Payment $payment): JsonResponse
    {
        try {
            $this->tfd()->transaction(function () use ($payment) {
                $payment->update([
                    'is_payment_archived' => false,
                ]);
            });

            $this->auditService->log($payment);

            return response()->json(['message' => 'Solicitação retirada do arquivo.'], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao mover pagamento do arquivo: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Transferir pagamento a partir do setor "Outros" para o profissional atual.
     */
    public function movePaymentFromOthers(Payment $payment): JsonResponse
    {
        try {
            $professionalId = $this->currentProfessionalId();

            if (! $professionalId) {
                return response()->json(
                    ['message' => 'Profissional vinculado ao usuário não encontrado.'],
                    JsonResponse::HTTP_FORBIDDEN
                );
            }

            $this->tfd()->transaction(function () use ($payment, $professionalId) {
                $payment->update([
                    'payment_professional_id' => $professionalId,
                ]);
            });

            $this->auditService->log($payment);

            return response()->json(['message' => 'Solicitação transferida com sucesso.'], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao mover pagamento de outros: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => $e->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Geração e Exportação de PDFs
    |--------------------------------------------------------------------------
    */

    /**
     * Gerar e realizar o download do PDF mesclado completo da solicitação.
     */
    public function downloadMergedPdf(Payment $payment): Response|JsonResponse
    {
        try {
            $pdfBinary = $this->pdfBuilderService->buildMergedPdf($payment);

            return $this->pdfResponse($pdfBinary, "processo_{$payment->id}_completo.pdf");
        } catch (Throwable $e) {
            Log::error('Erro ao gerar PDF mesclado do pagamento: ' . $e->getMessage(), ['payment_id' => $payment->id, 'local' => $e->getFile() . ':' . $e->getLine(), 'trace' => $e->getTraceAsString()]);

            return response()->json([
                'message' => config('app.debug') ? 'Erro ao gerar o PDF mesclado: ' . $e->getMessage() : 'Erro ao gerar o PDF mesclado.',
            ], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Gerar e realizar o download do PDF do Memorando de pagamento.
     */
    public function downloadMemoPdf(Payment $payment): Response|JsonResponse
    {
        try {
            $pdfBinary  = $this->pdfBuilderService->buildPaymentMemoPdf($payment);
            $identifier = $payment->document_number ?: $payment->id;

            return $this->pdfResponse($pdfBinary, "memorando_{$identifier}.pdf");
        } catch (Throwable $e) {
            Log::error('Erro ao gerar PDF do memorando de pagamento: ' . $e->getMessage(), ['payment_id' => $payment->id, 'local' => $e->getFile() . ':' . $e->getLine(), 'trace' => $e->getTraceAsString()]);

            return response()->json([
                'message' => config('app.debug') ? 'Erro ao gerar o memorando: ' . $e->getMessage() : 'Erro ao gerar o memorando.',
            ], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Auxiliares de Tramitação e Relacionamentos
    |--------------------------------------------------------------------------
    */

    /**
     * Retornar o ID do profissional vinculado ao usuário autenticado.
     */
    private function currentProfessionalId(): ?int
    {
        return Professional::where('user_id', auth()->id())->value('id');
    }

    /**
     * Resposta de download de PDF.
     */
    private function pdfResponse(string $pdfBinary, string $filename): Response
    {
        return response($pdfBinary, JsonResponse::HTTP_OK, [
            'Content-Type'                  => 'application/pdf',
            'Content-Disposition'           => "attachment; filename=\"{$filename}\"",
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ]);
    }
}