<?php

namespace App\Services;

use App\Models\BudgetAllocation;
use App\Models\DailyCost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SettingService
{
    private const DAILY_COST_MIN_VALUE = 0.01;
    private const BUDGET_ALLOCATION_FIELDS = [
        'program',
        'active_project',
        'nature_of_expenditure',
        'source',
    ];

    public function __construct(
        protected AuditService $auditService
    ) {}

    /**
     * Atualizar o valor de um custo de diária específico.
     */
    public function updateDailyCost(DailyCost $dailyCost, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'value' => ['required', 'numeric', 'min:' . self::DAILY_COST_MIN_VALUE],
        ]);

        try {
            $previousValue = $dailyCost->value;

            DB::transaction(function () use ($dailyCost, $validated) {
                $dailyCost->update([
                    'value' => $validated['value'],
                ]);
            });

            $dailyCost->refresh();

            $this->auditService->log('updateDailyCost', [
                'daily_cost_id'  => $dailyCost->id,
                'description'    => $dailyCost->description ?? $dailyCost->type ?? null,
                'previous_value' => $previousValue,
                'new_value'      => $dailyCost->value,
            ], $request);

            return response()->json([
                'message' => 'Diária atualizada com sucesso.',
            ], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao atualizar custo de diária: ' . $e->getMessage(), [
                'actor_id'      => auth()->id(),
                'ip'            => $request->ip(),
                'daily_cost_id' => $dailyCost->id,
                'trace'         => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Erro ao atualizar o custo da diária.',
            ], JsonResponse::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Atualizar os dados da alocação orçamentária.
     */
    public function updateBudgetAllocation(BudgetAllocation $budgetAllocation, Request $request): JsonResponse
    {
        $validated = $request->validate(
            collect(self::BUDGET_ALLOCATION_FIELDS)
                ->mapWithKeys(fn (string $field) => [$field => ['required', 'string', 'max:255']])
                ->all()
        );

        try {
            $previousValues = $budgetAllocation->only(self::BUDGET_ALLOCATION_FIELDS);

            DB::transaction(function () use ($budgetAllocation, $validated) {
                $budgetAllocation->update($validated);
            });

            $budgetAllocation->refresh();

            $this->auditService->log('updateBudgetAllocation', [
                'budget_allocation_id' => $budgetAllocation->id,
                'previous_values'      => $previousValues,
                'new_values'           => $budgetAllocation->only(self::BUDGET_ALLOCATION_FIELDS),
                'updated_fields'       => self::BUDGET_ALLOCATION_FIELDS,
            ], $request);

            return response()->json([
                'message' => 'Alocação orçamentária atualizada com sucesso.',
            ], JsonResponse::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('Erro ao atualizar alocação orçamentária: ' . $e->getMessage(), [
                'actor_id'             => auth()->id(),
                'ip'                   => $request->ip(),
                'budget_allocation_id' => $budgetAllocation->id,
                'trace'                => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Erro ao atualizar a alocação orçamentária.',
            ], JsonResponse::HTTP_BAD_REQUEST);
        }
    }
}