<?php

namespace App\Services;

use App\Models\ProcurementSupplierOrder;
use App\Models\ProcurementSupplierOrderLine;
use App\Models\Product;
use App\Models\Variant;
use App\Services\Procurement\NextEtaDateCalculator;
use App\Services\Procurement\NextEtaDateSyncService;
use App\Services\Procurement\ProcurementEtaAttentionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final class ExternalAgentProcurementAccess
{
    public function __construct(
        private readonly ProcurementEtaAttentionService $attention,
        private readonly NextEtaDateCalculator $nextEta,
        private readonly NextEtaDateSyncService $sync,
    ) {}

    public function allows(?string $agent): bool
    {
        $name = strtolower(trim((string) $agent));
        if ($name === '') {
            return false;
        }

        return in_array($name, (array) config('external_agent.procurement_readers', []), true);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function orders(array $filters): Builder
    {
        $query = ProcurementSupplierOrder::query()->orderBy('id');
        $this->constrainOrders($query, $filters);

        return $query;
    }

    public function order(int $id): ?ProcurementSupplierOrder
    {
        return $this->loadOrders(ProcurementSupplierOrder::query()->whereKey($id))->first();
    }

    /**
     * @param  Builder<ProcurementSupplierOrder>  $query
     * @return Builder<ProcurementSupplierOrder>
     */
    public function loadOrders(Builder $query): Builder
    {
        return $query->with([
            'lines' => fn ($lines) => $lines->orderBy('id')->with(['variant.product', 'draft'])->withSum(
                ['receipts as receipts_sum_quantity_received' => fn ($receipts) => $receipts->where('status', 'succeeded')],
                'quantity_received'
            ),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sku(string $sku, bool $outstandingOnly): array
    {
        $normalized = mb_strtolower(trim($sku));
        $variants = Variant::query()
            ->with('product')
            ->whereRaw('LOWER(TRIM(sku)) = ?', [$normalized])
            ->orderBy('id')
            ->get();

        $payloads = [];
        foreach ($variants->groupBy('product_id') as $productVariants) {
            $product = $productVariants->first()?->product;
            if (! $product instanceof Product) {
                continue;
            }
            $payloads[] = $this->skuPayload($product, $productVariants->pluck('id')->all(), $sku, $outstandingOnly);
        }

        return $payloads;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  Builder<ProcurementSupplierOrder>  $query
     */
    private function constrainOrders(Builder $query, array $filters): void
    {
        if (($filters['order_number'] ?? '') !== '') {
            $query->whereRaw('LOWER(order_number) = ?', [mb_strtolower((string) $filters['order_number'])]);
        }
        if (($filters['updated_from'] ?? '') !== '') {
            $query->whereDate('updated_at', '>=', (string) $filters['updated_from']);
        }
        if (($filters['updated_to'] ?? '') !== '') {
            $query->whereDate('updated_at', '<=', (string) $filters['updated_to']);
        }
        if ($this->needsLineFilter($filters)) {
            $query->whereHas('lines', fn (Builder $lines) => $this->constrainLines($lines, $filters));
        }
        if (($filters['status'] ?? '') !== '') {
            $this->constrainOrderStatus($query, (string) $filters['status']);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function needsLineFilter(array $filters): bool
    {
        foreach (['sku', 'line_status', 'product_status', 'eta_from', 'eta_to', 'overdue', 'outstanding_only'] as $key) {
            if (! empty($filters[$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Builder<ProcurementSupplierOrderLine>  $query
     * @param  array<string, mixed>  $filters
     */
    private function constrainLines(Builder $query, array $filters): void
    {
        if (($filters['sku'] ?? '') !== '') {
            $query->whereRaw('LOWER(TRIM(sku)) = ?', [mb_strtolower(trim((string) $filters['sku']))]);
        }
        if (($filters['line_status'] ?? '') !== '') {
            $query->where('status', (string) $filters['line_status']);
        }
        if (($filters['eta_from'] ?? '') !== '') {
            $query->whereDate('eta_date', '>=', (string) $filters['eta_from']);
        }
        if (($filters['eta_to'] ?? '') !== '') {
            $query->whereDate('eta_date', '<=', (string) $filters['eta_to']);
        }
        if (! empty($filters['overdue'])) {
            $query->where('status', 'open')->whereDate('eta_date', '<', $this->attention->today()->toDateString())->whereRaw($this->outstandingSql());
        }
        if (! empty($filters['outstanding_only'])) {
            $query->where('status', 'open')->whereRaw($this->outstandingSql());
        }
        if (($filters['product_status'] ?? '') !== '') {
            $status = mb_strtolower(trim((string) $filters['product_status']));
            $query->whereHas('variant.product', fn (Builder $product) => $product->whereRaw("LOWER(TRIM(COALESCE(status, ''))) = ?", [$status]));
        }
    }

    /**
     * @param  Builder<ProcurementSupplierOrder>  $query
     */
    private function constrainOrderStatus(Builder $query, string $status): void
    {
        $openOutstanding = fn (Builder $lines): Builder => $lines->where('status', 'open')->whereRaw($this->outstandingSql());
        $received = fn (Builder $lines): Builder => $lines->whereHas('receipts', fn (Builder $receipts) => $receipts->where('status', 'succeeded')->where('quantity_received', '>', 0));

        match ($status) {
            'open' => $query->whereHas('lines', $openOutstanding)->whereDoesntHave('lines', $received),
            'partially_received' => $query->whereHas('lines', $openOutstanding)->whereHas('lines', $received),
            'cancelled' => $query->whereHas('lines')->whereDoesntHave('lines', fn (Builder $lines) => $lines->where('status', '!=', 'cancelled')),
            'received' => $query->whereHas('lines', fn (Builder $lines) => $lines->where('status', '!=', 'cancelled'))
                ->whereDoesntHave('lines', $openOutstanding),
            default => $query,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function presentOrder(ProcurementSupplierOrder $order): array
    {
        $lines = $order->lines;
        $suppliers = $lines->map(fn (ProcurementSupplierOrderLine $line): string => trim((string) ($line->variant?->product?->vendor ?? '')))
            ->filter()
            ->unique()
            ->values();

        return [
            'id' => (int) $order->id,
            'order_number' => $order->order_number,
            'supplier_name' => $suppliers->isEmpty() ? null : $suppliers->implode(', '),
            'order_date' => $this->date($order->created_at),
            'status' => $this->attention->orderStatus($order),
            'created_at' => $this->timestamp($order->created_at),
            'updated_at' => $this->timestamp($order->updated_at),
            'lines' => $lines->map(fn (ProcurementSupplierOrderLine $line): array => $this->presentLine($line))->values()->all(),
        ];
    }

    /**
     * @param  list<int>  $variantIds
     * @return array<string, mixed>
     */
    private function skuPayload(Product $product, array $variantIds, string $requestedSku, bool $outstandingOnly): array
    {
        $origin = $this->nextEta->earliestOutstandingLine($product);
        $lines = ProcurementSupplierOrderLine::query()
            ->whereIn('variant_id', $variantIds)
            ->with(['order', 'variant.product'])
            ->withSum(
                ['receipts as receipts_sum_quantity_received' => fn ($receipts) => $receipts->where('status', 'succeeded')],
                'quantity_received'
            )
            ->orderBy('id')
            ->get();
        $outstanding = (int) $lines
            ->filter(fn (ProcurementSupplierOrderLine $line): bool => $line->status === 'open')
            ->sum(fn (ProcurementSupplierOrderLine $line): int => $line->quantity_outstanding);
        if ($outstandingOnly) {
            $lines = $lines->filter(fn (ProcurementSupplierOrderLine $line): bool => $line->status === 'open' && $line->quantity_outstanding > 0)->values();
        }

        return [
            'sku' => mb_strtoupper(trim($requestedSku)),
            'product_name' => trim((string) $product->title) ?: null,
            'product_status' => $this->productStatus($product),
            'next_eta_date' => $origin?->eta_date?->format('Y-m-d'),
            'next_eta_order_line_id' => $origin ? (int) $origin->id : null,
            'next_eta_sku' => $origin?->sku,
            'next_eta_purchase_order_number' => $origin?->order?->order_number,
            'total_outstanding_quantity' => (int) $outstanding,
            'shopify_eta' => [
                'status' => $product->next_eta_date_sync_status,
                'synced_value' => $product->next_eta_date_synced_value?->format('Y-m-d'),
                'synced_at' => $this->timestamp($product->next_eta_date_synced_at),
                'enabled' => $this->sync->enabled(),
            ],
            'lines' => $lines->map(function (ProcurementSupplierOrderLine $line) use ($origin): array {
                return $this->presentLine($line) + [
                    'purchase_order_id' => (int) $line->supplier_order_id,
                    'purchase_order_number' => $line->order?->order_number,
                    'determines_next_eta' => $origin !== null && (int) $origin->id === (int) $line->id,
                ];
            })->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentLine(ProcurementSupplierOrderLine $line): array
    {
        $received = (int) $line->quantity_received;
        $ledgerOutstanding = (int) $line->quantity_outstanding;
        $cancelled = $line->status === 'cancelled' ? $ledgerOutstanding : 0;

        return [
            'id' => (int) $line->id,
            'sku' => (string) $line->sku,
            'product_name' => trim((string) ($line->variant?->product?->title ?? $line->draft?->title ?? '')) ?: (string) $line->sku,
            'product_status' => $line->variant?->product instanceof Product ? $this->productStatus($line->variant->product) : null,
            'quantity_ordered' => (int) $line->quantity_ordered,
            'quantity_received' => $received,
            'quantity_cancelled' => $cancelled,
            'quantity_outstanding' => $line->status === 'open' ? $ledgerOutstanding : 0,
            'eta_date' => $line->eta_date?->format('Y-m-d'),
            'status' => (string) $line->status,
            'updated_at' => $this->timestamp($line->updated_at),
        ];
    }

    private function productStatus(Product $product): string
    {
        return mb_strtolower(trim((string) $product->status));
    }

    private function outstandingSql(): string
    {
        return "quantity_ordered > (select coalesce(sum(quantity_received), 0) from procurement_supplier_receipts where procurement_supplier_receipts.supplier_order_line_id = procurement_supplier_order_lines.id and procurement_supplier_receipts.status = 'succeeded')";
    }

    private function date(mixed $value): ?string
    {
        return $value instanceof Carbon ? $value->timezone($this->attention->timezone())->toDateString() : null;
    }

    private function timestamp(mixed $value): ?string
    {
        return $value instanceof Carbon ? $value->timezone($this->attention->timezone())->toIso8601String() : null;
    }
}
