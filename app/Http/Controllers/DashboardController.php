<?php

namespace App\Http\Controllers;

use App\Models\PatientRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DashboardController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Dashboard 1 — Dados literais
    |--------------------------------------------------------------------------
    | GET tfd/dashboard/literal-data
    |
    | Formato da resposta (consumido pelo componente literal-data do front):
    | { "data": [ { "key": "open_requests", "current": 120, "previous": 131 }, ... ] }
    |
    | - current:  valor atual
    | - previous: valor na virada do mês (início do mês corrente), base da comparação
    */
    public function getLiteralData(): JsonResponse
    {
        $startOfMonth = Carbon::now()->startOfMonth();

        $metrics = [
            [
                'key' => 'open_requests',
                'current' => $this->openRequestsQuery()->count(),
                'previous' => $this->openRequestsQuery($startOfMonth)->count(),
            ],

            // Indicadores ainda não implementados (zerados até montarmos as consultas)
            $this->pendingMetric('completed_requests'),
            $this->pendingMetric('issued_tickets'),
            $this->pendingMetric('cost_assistances'),
            $this->pendingMetric('accountabilities'),
            $this->pendingMetric('total_daily_allowances'),
            $this->pendingMetric('paid_daily_allowances'),
            $this->pendingMetric('appointments'),
        ];

        return response()->json(['data' => $metrics]);
    }

    /*
    |--------------------------------------------------------------------------
    | Dashboard 2 — Ajuda de custo paga x Prestação de contas
    |--------------------------------------------------------------------------
    | GET tfd/dashboard/cost-assistance-vs-accountability?months=6
    |
    | Para cada mês (pela data de criação da solicitação), conta as solicitações:
    | - cost_assistances: com ao menos uma ajuda de custo com pagamento concluído
    | - accountabilities: com ao menos uma prestação de contas concluída
    |
    | Formato da resposta (consumido pelo componente cost-assistance-vs-accountability-data):
    | { "data": [ { "month": "2026-07", "cost_assistances": 12, "accountabilities": 9 }, ... ] }
    |
    | Os meses vêm em ordem cronológica, terminando no mês atual, inclusive os zerados.
    */
    public function getCostAssistanceVsAccountability(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'months' => ['sometimes', 'integer', 'min:1', 'max:24'],
        ]);

        $months = (int) ($validated['months'] ?? 6);
        $firstMonth = Carbon::now()->startOfMonth()->subMonths($months - 1);

        $points = [];

        for ($i = 0; $i < $months; $i++) {
            $start = $firstMonth->copy()->addMonths($i);
            $end = $start->copy()->endOfMonth();

            $points[] = [
                'month' => $start->format('Y-m'),
                'cost_assistances' => $this->requestsCreatedBetween($start, $end)
                    ->whereHas('costAssistances.payment', fn (Builder $payment) => $this->wherePaymentCompleted($payment))
                    ->count(),
                'accountabilities' => $this->requestsCreatedBetween($start, $end)
                    ->whereHas('accountabilities', fn (Builder $accountability) => $this->whereAccountabilityCompleted($accountability))
                    ->count(),
            ];
        }

        return response()->json(['data' => $points]);
    }

    /*
    |--------------------------------------------------------------------------
    | Consultas
    |--------------------------------------------------------------------------
    */

    /**
     * Solicitações em aberto: as que NÃO têm nenhuma ajuda de custo com
     * pagamento concluído (Payment::status = true, ou seja, sigadoc, credor e
     * número do documento preenchidos).
     *
     * Com $until, devolve as solicitações que estavam em aberto naquele momento:
     * - criadas antes de $until;
     * - sem pagamento concluído antes de $until (usa o updated_at do pagamento
     *   como data de conclusão, já que não há uma coluna própria para isso).
     */
    private function openRequestsQuery(?Carbon $until = null): Builder
    {
        return PatientRequest::query()
            ->when($until, fn (Builder $query) => $query->where('created_at', '<', $until))
            ->whereDoesntHave('costAssistances.payment', function (Builder $payment) use ($until) {
                $this->wherePaymentCompleted($payment)
                    ->when($until, fn (Builder $query) => $query->where('updated_at', '<', $until));
            });
    }

    /**
     * Mesma regra do accessor Payment::status, em SQL:
     * sigadoc, creditor e document_number preenchidos (nem nulos, nem vazios).
     */
    private function wherePaymentCompleted(Builder $payment): Builder
    {
        foreach (['sigadoc', 'creditor', 'document_number'] as $column) {
            $payment->whereNotNull($column)->whereRaw("TRIM({$column}) <> ''");
        }

        return $payment;
    }

    /**
     * Mesma regra do accessor Accountability::status, em SQL:
     * a prestação de contas tem ao menos uma diária lançada.
     */
    private function whereAccountabilityCompleted(Builder $accountability): Builder
    {
        return $accountability->whereHas('accountabilityDailies');
    }

    /** Solicitações criadas dentro do período informado. */
    private function requestsCreatedBetween(Carbon $start, Carbon $end): Builder
    {
        return PatientRequest::query()->whereBetween('created_at', [$start, $end]);
    }

    /*
    |--------------------------------------------------------------------------
    | Auxiliares
    |--------------------------------------------------------------------------
    */

    /** Indicador ainda sem consulta: vai zerado para o front exibir o card. */
    private function pendingMetric(string $key): array
    {
        return ['key' => $key, 'current' => 0, 'previous' => 0];
    }
}