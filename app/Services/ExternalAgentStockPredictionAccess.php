<?php

namespace App\Services;

use App\Models\ProcurementPrediction;
use App\Models\ProcurementPredictionInput;
use App\Models\ProcurementPredictionRun;
use App\Models\ProductMovementReportRow;
use App\Models\ProductMovementReportRun;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class ExternalAgentStockPredictionAccess
{
    public function allows(?string $agent): bool
    {
        $name = strtolower(trim((string) $agent));
        if ($name === '') {
            return false;
        }

        return in_array($name, (array) config('external_agent.stock_prediction_readers', []), true);
    }

    public function completedRun(?string $calculationDate): ?ProcurementPredictionRun
    {
        $query = ProcurementPredictionRun::query()
            ->where('status', ProcurementPredictionRun::STATUS_COMPLETED)
            ->orderByDesc('calculation_date')
            ->orderByDesc('id');

        if ($calculationDate !== null && $calculationDate !== '') {
            $query->whereDate('calculation_date', $calculationDate);
        }

        return $query->first();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function predictions(ProcurementPredictionRun $run, array $filters): Paginator
    {
        $query = ProcurementPrediction::query()
            ->where('procurement_prediction_run_id', $run->id)
            ->orderBy('id');
        $this->constrainPredictions($query, $filters);

        return $query->simplePaginate((int) $filters['per_page']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{paginator: Paginator, movement_snapshot_available: bool, incoming_stock_snapshot_available: bool}
     */
    public function inputs(ProcurementPredictionRun $run, array $filters): array
    {
        $movementRun = $this->movementRun($run);
        $incomingAvailable = $run->incoming_stock_snapshot_at !== null;

        if ($movementRun instanceof ProductMovementReportRun) {
            $query = ProductMovementReportRow::query()
                ->where('product_movement_report_run_id', $movementRun->id)
                ->orderBy('id');
            $this->constrainMovement($query, $run, $filters);
            $page = $query->simplePaginate((int) $filters['per_page']);
            $inputs = $incomingAvailable ? $this->inputsForMovementPage($run, $page->getCollection()) : collect();
            $page->setCollection($page->getCollection()->map(
                fn (ProductMovementReportRow $row): array => $this->presentInput(
                    $run,
                    $row->sku,
                    $row,
                    $this->matchingInput($inputs, $row->variant_id, $row->shopify_variant_id, $row->sku),
                    true,
                    $incomingAvailable,
                )
            ));

            return [
                'paginator' => $page,
                'movement_snapshot_available' => true,
                'incoming_stock_snapshot_available' => $incomingAvailable,
            ];
        }

        $query = ProcurementPredictionInput::query()
            ->where('procurement_prediction_run_id', $run->id)
            ->orderBy('id');
        $this->constrainInputs($query, $run, $filters);
        $page = $incomingAvailable
            ? $query->simplePaginate((int) $filters['per_page'])
            : $query->whereRaw('1 = 0')->simplePaginate((int) $filters['per_page']);
        $page->setCollection($page->getCollection()->map(
            fn (ProcurementPredictionInput $input): array => $this->presentInput(
                $run,
                $input->sku,
                null,
                $input,
                false,
                $incomingAvailable,
            )
        ));

        return [
            'paginator' => $page,
            'movement_snapshot_available' => false,
            'incoming_stock_snapshot_available' => $incomingAvailable,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sku(ProcurementPredictionRun $run, string $sku): array
    {
        $normalized = mb_strtolower(trim($sku));
        $predictions = ProcurementPrediction::query()
            ->where('procurement_prediction_run_id', $run->id)
            ->whereRaw('LOWER(TRIM(sku)) = ?', [$normalized])
            ->orderBy('id')
            ->get();
        $movementRun = $this->movementRun($run);
        $movementRows = $movementRun instanceof ProductMovementReportRun
            ? ProductMovementReportRow::query()
                ->where('product_movement_report_run_id', $movementRun->id)
                ->whereRaw('LOWER(TRIM(sku)) = ?', [$normalized])
                ->orderBy('id')
                ->get()
            : collect();
        $incomingAvailable = $run->incoming_stock_snapshot_at !== null;
        $inputs = $incomingAvailable
            ? ProcurementPredictionInput::query()
                ->where('procurement_prediction_run_id', $run->id)
                ->whereRaw('LOWER(TRIM(sku)) = ?', [$normalized])
                ->orderBy('id')
                ->get()
            : collect();

        $keys = $predictions->pluck('shopify_variant_id')
            ->merge($movementRows->pluck('shopify_variant_id'))
            ->merge($inputs->pluck('shopify_variant_id'))
            ->filter()
            ->unique()
            ->values();

        if ($keys->isEmpty() && ($predictions->isNotEmpty() || $movementRows->isNotEmpty() || $inputs->isNotEmpty())) {
            $keys = collect(['sku:'.$normalized]);
        }

        $matches = [];
        foreach ($keys as $variantId) {
            $prediction = $predictions->first(
                fn (ProcurementPrediction $row): bool => (string) $row->shopify_variant_id === (string) $variantId
                    || $variantId === 'sku:'.$normalized
            );
            $movement = $movementRows->first(
                fn (ProductMovementReportRow $row): bool => (string) $row->shopify_variant_id === (string) $variantId
                    || $variantId === 'sku:'.$normalized
            );
            $input = $inputs->first(
                fn (ProcurementPredictionInput $row): bool => (string) $row->shopify_variant_id === (string) $variantId
                    || $variantId === 'sku:'.$normalized
            );
            if (! $prediction && ! $movement && ! $input) {
                continue;
            }
            $matches[] = [
                'calculation_date' => $run->calculation_date?->toDateString(),
                'generated_at' => $this->timestamp($prediction?->generated_at ?? $run->completed_at),
                'sku' => strtoupper(trim((string) ($prediction?->sku ?? $movement?->sku ?? $input?->sku ?? $sku))),
                'output_available' => $prediction instanceof ProcurementPrediction,
                'movement_snapshot_available' => $movementRun instanceof ProductMovementReportRun,
                'movement_available' => $movement instanceof ProductMovementReportRow,
                'incoming_stock_snapshot_available' => $incomingAvailable,
                'incoming_stock_available' => $input instanceof ProcurementPredictionInput,
                'output' => $prediction instanceof ProcurementPrediction ? $this->presentOutput($run, $prediction) : null,
                'movement' => $movement instanceof ProductMovementReportRow ? $this->presentMovement($movement) : null,
                'incoming_stock' => $input instanceof ProcurementPredictionInput ? $this->presentIncoming($run, $input) : null,
            ];
        }

        return $matches;
    }

    /**
     * @return array<string, mixed>
     */
    public function presentOutput(ProcurementPredictionRun $run, ProcurementPrediction $row): array
    {
        return [
            'calculation_date' => $run->calculation_date?->toDateString(),
            'generated_at' => $this->timestamp($row->generated_at),
            'sku' => $row->sku,
            'product_name' => $row->product_name,
            'variant_name' => $row->variant_name,
            'shopify_product_id' => $row->shopify_product_id,
            'shopify_variant_id' => $row->shopify_variant_id,
            'vendor' => $row->vendor,
            'product_type' => $row->product_type,
            'current_inventory' => $row->current_inventory,
            'average_weekly_demand' => $row->average_weekly_demand,
            'predicted_weekly_demand' => $row->predicted_weekly_demand,
            'estimated_days_of_stock_remaining' => $row->estimated_days_of_stock_remaining,
            'predicted_runout_date' => $row->predicted_runout_date?->toDateString(),
            'recommended_order_by_date' => $row->recommended_order_by_date?->toDateString(),
            'stock_required_for_attention_horizon' => $row->stock_required_for_attention_horizon,
            'stock_required_for_lead_time' => $row->stock_required_for_lead_time,
            'preliminary_order_quantity' => $row->preliminary_order_quantity,
            'quantity_on_order' => $row->total_quantity_on_order,
            'projected_inventory_position' => $row->projected_inventory_position,
            'recommended_order_before_incoming_stock' => $row->recommended_order_before_incoming_stock,
            'additional_order_required' => $row->additional_order_required,
            'incoming_stock_covers_requirement' => (bool) $row->incoming_stock_covers_requirement,
            'stockout_before_incoming_arrival' => (bool) $row->stockout_before_incoming_arrival,
            'procurement_actioned' => (bool) $row->procurement_actioned,
            'ignore' => (bool) $row->ignore,
            'action_status' => $row->action_status,
            'action_reason' => $row->action_reason,
            'data_quality_status' => $row->data_quality_status,
            'data_quality_warning' => $row->data_quality_warning,
        ];
    }

    private function movementRun(ProcurementPredictionRun $run): ?ProductMovementReportRun
    {
        if ($run->product_movement_report_run_id === null) {
            return null;
        }
        $movement = ProductMovementReportRun::query()->find($run->product_movement_report_run_id);
        if (! $movement instanceof ProductMovementReportRun || $movement->status !== ProductMovementReportRun::STATUS_COMPLETED) {
            return null;
        }

        return $movement;
    }

    /**
     * @param  Builder<ProcurementPrediction>  $query
     * @param  array<string, mixed>  $filters
     */
    private function constrainPredictions(Builder $query, array $filters): void
    {
        if ($filters['sku'] !== '') {
            $query->whereRaw('LOWER(TRIM(sku)) = ?', [mb_strtolower($filters['sku'])]);
        }
        if ($filters['action_status'] !== '') {
            $query->whereRaw('LOWER(action_status) = ?', [mb_strtolower($filters['action_status'])]);
        }
        if ($filters['vendor'] !== '') {
            $query->whereRaw('LOWER(TRIM(COALESCE(vendor, \'\'))) = ?', [mb_strtolower($filters['vendor'])]);
        }
        if ($filters['generated_from'] !== '') {
            $query->whereDate('generated_at', '>=', $filters['generated_from']);
        }
        if ($filters['generated_to'] !== '') {
            $query->whereDate('generated_at', '<=', $filters['generated_to']);
        }
    }

    /**
     * @param  Builder<ProductMovementReportRow>  $query
     * @param  array<string, mixed>  $filters
     */
    private function constrainMovement(Builder $query, ProcurementPredictionRun $run, array $filters): void
    {
        if ($filters['sku'] !== '') {
            $query->whereRaw('LOWER(TRIM(sku)) = ?', [mb_strtolower($filters['sku'])]);
        }
        if ($filters['vendor'] !== '') {
            $query->whereRaw('LOWER(TRIM(COALESCE(vendor, \'\'))) = ?', [mb_strtolower($filters['vendor'])]);
        }
        if ($filters['action_status'] !== '' || $filters['generated_from'] !== '' || $filters['generated_to'] !== '') {
            $query->whereExists(function ($sub) use ($run, $filters): void {
                $sub->selectRaw('1')
                    ->from('procurement_predictions')
                    ->where('procurement_predictions.procurement_prediction_run_id', $run->id)
                    ->whereRaw('LOWER(TRIM(procurement_predictions.sku)) = LOWER(TRIM(product_movement_report_rows.sku))');
                if ($filters['action_status'] !== '') {
                    $sub->whereRaw('LOWER(procurement_predictions.action_status) = ?', [mb_strtolower($filters['action_status'])]);
                }
                if ($filters['generated_from'] !== '') {
                    $sub->whereDate('procurement_predictions.generated_at', '>=', $filters['generated_from']);
                }
                if ($filters['generated_to'] !== '') {
                    $sub->whereDate('procurement_predictions.generated_at', '<=', $filters['generated_to']);
                }
            });
        }
    }

    /**
     * @param  Builder<ProcurementPredictionInput>  $query
     * @param  array<string, mixed>  $filters
     */
    private function constrainInputs(Builder $query, ProcurementPredictionRun $run, array $filters): void
    {
        if ($filters['sku'] !== '') {
            $query->whereRaw('LOWER(TRIM(sku)) = ?', [mb_strtolower($filters['sku'])]);
        }
        if ($filters['vendor'] !== '' || $filters['action_status'] !== '' || $filters['generated_from'] !== '' || $filters['generated_to'] !== '') {
            $query->whereExists(function ($sub) use ($run, $filters): void {
                $sub->selectRaw('1')
                    ->from('procurement_predictions')
                    ->where('procurement_predictions.procurement_prediction_run_id', $run->id)
                    ->whereRaw('LOWER(TRIM(procurement_predictions.sku)) = LOWER(TRIM(procurement_prediction_inputs.sku))');
                if ($filters['vendor'] !== '') {
                    $sub->whereRaw('LOWER(TRIM(COALESCE(procurement_predictions.vendor, \'\'))) = ?', [mb_strtolower($filters['vendor'])]);
                }
                if ($filters['action_status'] !== '') {
                    $sub->whereRaw('LOWER(procurement_predictions.action_status) = ?', [mb_strtolower($filters['action_status'])]);
                }
                if ($filters['generated_from'] !== '') {
                    $sub->whereDate('procurement_predictions.generated_at', '>=', $filters['generated_from']);
                }
                if ($filters['generated_to'] !== '') {
                    $sub->whereDate('procurement_predictions.generated_at', '<=', $filters['generated_to']);
                }
            });
        }
    }

    /**
     * @param  Collection<int, ProductMovementReportRow>  $rows
     * @return Collection<int, ProcurementPredictionInput>
     */
    private function inputsForMovementPage(ProcurementPredictionRun $run, Collection $rows): Collection
    {
        $variantIds = $rows->pluck('variant_id')->filter()->unique()->values();
        $shopifyIds = $rows->pluck('shopify_variant_id')->filter()->unique()->values();
        $skus = $rows->pluck('sku')->filter()->unique()->values();
        if ($variantIds->isEmpty() && $shopifyIds->isEmpty() && $skus->isEmpty()) {
            return collect();
        }

        return ProcurementPredictionInput::query()
            ->where('procurement_prediction_run_id', $run->id)
            ->where(function (Builder $query) use ($variantIds, $shopifyIds, $skus): void {
                if ($variantIds->isNotEmpty()) {
                    $query->orWhereIn('variant_id', $variantIds);
                }
                if ($shopifyIds->isNotEmpty()) {
                    $query->orWhereIn('shopify_variant_id', $shopifyIds);
                }
                if ($skus->isNotEmpty()) {
                    $query->orWhereIn('sku', $skus);
                }
            })
            ->get();
    }

    /**
     * @param  Collection<int, ProcurementPredictionInput>  $inputs
     */
    private function matchingInput(Collection $inputs, mixed $variantId, mixed $shopifyVariantId, mixed $sku): ?ProcurementPredictionInput
    {
        if ($variantId) {
            $match = $inputs->first(fn (ProcurementPredictionInput $input): bool => (int) $input->variant_id === (int) $variantId);
            if ($match instanceof ProcurementPredictionInput) {
                return $match;
            }
        }
        if (filled($shopifyVariantId)) {
            $match = $inputs->first(fn (ProcurementPredictionInput $input): bool => (string) $input->shopify_variant_id === (string) $shopifyVariantId);
            if ($match instanceof ProcurementPredictionInput) {
                return $match;
            }
        }
        $normalized = mb_strtolower(trim((string) $sku));
        if ($normalized === '') {
            return null;
        }

        return $inputs->first(
            fn (ProcurementPredictionInput $input): bool => mb_strtolower(trim((string) $input->sku)) === $normalized
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function presentInput(
        ProcurementPredictionRun $run,
        mixed $sku,
        ?ProductMovementReportRow $movement,
        ?ProcurementPredictionInput $input,
        bool $movementSnapshotAvailable,
        bool $incomingSnapshotAvailable,
    ): array {
        return [
            'calculation_date' => $run->calculation_date?->toDateString(),
            'sku' => $sku,
            'movement_snapshot_available' => $movementSnapshotAvailable,
            'movement_available' => $movement instanceof ProductMovementReportRow,
            'incoming_stock_snapshot_available' => $incomingSnapshotAvailable,
            'incoming_stock_available' => $input instanceof ProcurementPredictionInput,
            'movement' => $movement instanceof ProductMovementReportRow ? $this->presentMovement($movement) : null,
            'incoming_stock' => $input instanceof ProcurementPredictionInput ? $this->presentIncoming($run, $input) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentMovement(ProductMovementReportRow $row): array
    {
        return [
            'sku' => $row->sku,
            'product_id' => $row->product_id,
            'variant_id' => $row->variant_id,
            'product_title' => $row->product_title,
            'variant_title' => $row->variant_title,
            'shopify_product_id' => $row->shopify_product_id,
            'shopify_variant_id' => $row->shopify_variant_id,
            'vendor' => $row->vendor,
            'product_type' => $row->product_type,
            'product_kind' => $row->movement_product_kind,
            'analysis_start_date' => $row->analysis_start_date?->toDateString(),
            'analysis_end_date' => $row->analysis_end_date?->toDateString(),
            'months_analysed' => $row->months_analysed,
            'direct_gross_units_sold' => $row->direct_gross_units_sold,
            'direct_refunded_units' => $row->direct_refunded_units,
            'direct_net_units_sold' => $row->direct_net_units_sold,
            'stack_attributed_gross_units' => $row->stack_attributed_gross_units,
            'stack_attributed_refunded_units' => $row->stack_attributed_refunded_units,
            'stack_attributed_net_units' => $row->stack_attributed_net_units,
            'contributing_stack_skus' => $row->contributing_stack_skus,
            'gross_units_sold' => $row->gross_units_sold,
            'refunded_units' => $row->refunded_units,
            'net_units_sold' => $row->net_units_sold,
            'order_count' => $row->order_count,
            'average_units_per_month' => $row->average_units_per_month,
            'average_units_per_30_days' => $row->average_units_per_30_days,
            'months_with_sales' => $row->months_with_sales,
            'sales_consistency_percentage' => $row->sales_consistency_percentage,
            'first_sale_date' => $row->first_sale_date?->toDateString(),
            'last_sale_date' => $row->last_sale_date?->toDateString(),
            'days_since_last_sale' => $row->days_since_last_sale,
            'first_inventory_snapshot_date' => $row->first_inventory_snapshot_date?->toDateString(),
            'snapshot_days_available' => $row->snapshot_days_available,
            'has_snapshot_history' => $row->has_snapshot_history,
            'in_stock_days' => $row->in_stock_days,
            'out_of_stock_days' => $row->out_of_stock_days,
            'units_sold_per_30_in_stock_days' => $row->units_sold_per_30_in_stock_days,
            'opening_inventory' => $row->opening_snapshot_inventory,
            'average_inventory' => $row->average_snapshot_inventory,
            'closing_inventory' => $row->closing_snapshot_inventory,
            'current_inventory' => $row->current_inventory,
            'inventory_tracked' => $row->inventory_tracked,
            'current_inventory_status' => $row->current_inventory_status,
            'movement_score' => $row->movement_score,
            'movement_classification' => $row->movement_classification,
            'recommended_action' => $row->recommended_action,
            'current_price' => $row->current_price,
            'compare_at_price' => $row->compare_at_price,
            'discount_percentage' => $row->discount_percentage,
            'currently_on_sale' => (bool) $row->currently_on_sale,
            'data_quality_note' => $row->data_quality_note,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentIncoming(ProcurementPredictionRun $run, ProcurementPredictionInput $input): array
    {
        return [
            'sku' => $input->sku,
            'variant_id' => $input->variant_id,
            'shopify_product_id' => $input->shopify_product_id,
            'shopify_variant_id' => $input->shopify_variant_id,
            'calculation_date' => $run->calculation_date?->toDateString(),
            'total_quantity_on_order' => $input->total_quantity_on_order,
            'ignore' => (bool) $input->ignore,
            'procurement_actioned' => (bool) $input->procurement_actioned,
            'source_changed_at' => $this->timestamp($input->source_changed_at),
            'snapshot_at' => $this->timestamp($run->incoming_stock_snapshot_at),
        ];
    }

    private function timestamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $timezone = (string) config('procurement.timezone', 'Africa/Johannesburg');

        return Carbon::parse($value)->timezone($timezone)->toIso8601String();
    }
}
