<?php

namespace App\Services\Procurement;

use App\Filament\Resources\ProcurementSupplierOrderResource;
use App\Models\ProcurementSupplierOrder;
use App\Models\ProcurementSupplierOrderLine;
use App\Models\Variant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class ProcurementEtaAttentionService
{
    public const OVERDUE = 'overdue';

    public const DUE_TODAY = 'due_today';

    public const UPCOMING = 'upcoming';

    public const STATUS_ACTIVE_DRAFT = 'active_draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DRAFT = 'draft';

    public function timezone(): string
    {
        $timezone = trim((string) config('procurement.timezone', 'Africa/Johannesburg'));

        return $timezone !== '' ? $timezone : 'Africa/Johannesburg';
    }

    public function horizonDays(): int
    {
        return max(1, (int) config('procurement.eta_attention_days', 7));
    }

    public function today(): Carbon
    {
        return Carbon::now($this->timezone())->startOfDay();
    }

    public function horizon(): Carbon
    {
        return $this->today()->copy()->addDays($this->horizonDays());
    }

    public function calendarDate(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            $text = $value->format('Y-m-d');
        } else {
            $text = trim((string) $value);
            if ($text === '') {
                return null;
            }
            try {
                $text = Carbon::parse($text)->format('Y-m-d');
            } catch (\Throwable) {
                return null;
            }
        }

        $date = Carbon::createFromFormat('!Y-m-d', $text, $this->timezone());

        return $date === false ? null : $date->startOfDay();
    }

    public function categoryFor(mixed $value): ?string
    {
        $date = $this->calendarDate($value);
        if ($date === null) {
            return null;
        }

        $today = $this->today();
        if ($date->lt($today)) {
            return self::OVERDUE;
        }
        if ($date->equalTo($today)) {
            return self::DUE_TODAY;
        }
        if ($date->lte($today->copy()->addDays($this->horizonDays()))) {
            return self::UPCOMING;
        }

        return null;
    }

    public function categoryLabel(?string $category): string
    {
        return match ($category) {
            self::OVERDUE => 'Overdue',
            self::DUE_TODAY => 'Due today',
            self::UPCOMING => 'Upcoming',
            default => 'Outside window',
        };
    }

    /**
     * @return array<int, string>
     */
    public function statusesFor(string $filter): array
    {
        return match ($filter) {
            self::STATUS_ACTIVE => ['active'],
            self::STATUS_DRAFT => ['draft'],
            default => ['active', 'draft'],
        };
    }

    /**
     * @param  array{search?:string,category?:string,stock?:string,sort?:string,product_status?:string}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(array $filters = []): Collection
    {
        $rows = $this->attentionLines($this->statusesFor((string) ($filters['product_status'] ?? self::STATUS_ACTIVE_DRAFT)))
            ->map(fn (ProcurementSupplierOrderLine $line): array => $this->present($line));
        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        if ($search !== '') {
            $rows = $rows->filter(function (array $row) use ($search): bool {
                return str_contains(strtolower((string) $row['sku']), $search)
                    || str_contains(strtolower((string) $row['product_name']), $search)
                    || str_contains(strtolower((string) $row['order_number']), $search);
            });
        }

        $category = (string) ($filters['category'] ?? 'all');
        if (in_array($category, [self::OVERDUE, self::DUE_TODAY, self::UPCOMING], true)) {
            $rows = $rows->where('category', $category);
        }

        $stock = (string) ($filters['stock'] ?? 'all');
        if ($stock === 'in_stock') {
            $rows = $rows->where('in_stock', true);
        } elseif ($stock === 'out_of_stock') {
            $rows = $rows->where('in_stock', false);
        }

        $descending = ($filters['sort'] ?? 'oldest') === 'newest';

        return $rows->sortBy([
            ['eta', $descending ? 'desc' : 'asc'],
            ['sku', 'asc'],
            ['order_number', 'asc'],
        ])->values();
    }

    /**
     * @param  array{search?:string,category?:string,stock?:string,sort?:string,product_status?:string}  $filters
     * @return array<string, mixed>
     */
    public function report(array $filters = []): array
    {
        $rows = $this->rows($filters);

        return [
            'timezone' => $this->timezone(),
            'today' => $this->today()->toDateString(),
            'horizon' => $this->horizon()->toDateString(),
            'summary' => $this->summarize($rows),
            'rows' => $rows,
            'by_order' => $rows->groupBy('order_id')->map(function (Collection $lines): array {
                $first = $lines->first();

                return [
                    'order_id' => $first['order_id'],
                    'order_number' => $first['order_number'],
                    'order_url' => $first['order_url'],
                    'lines' => $lines->values()->all(),
                ];
            })->values(),
            'in_stock_overdue' => $rows
                ->filter(fn (array $row): bool => $row['category'] === self::OVERDUE && $row['in_stock'] === true)
                ->values(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, array{products:int,lines:int}>
     */
    public function summarize(Collection $rows): array
    {
        $summary = [];
        foreach ([self::OVERDUE, self::DUE_TODAY, self::UPCOMING, 'total'] as $key) {
            $subset = $key === 'total' ? $rows : $rows->where('category', $key);
            $summary[$key] = [
                'products' => $subset->pluck('product_id')->filter()->unique()->count(),
                'lines' => $subset->count(),
            ];
        }

        return $summary;
    }

    public function orderStatus(ProcurementSupplierOrder $order): string
    {
        $lines = $order->relationLoaded('lines')
            ? $order->lines
            : $order->lines()->withSum(
                ['receipts as receipts_sum_quantity_received' => fn ($query) => $query->where('status', 'succeeded')],
                'quantity_received'
            )->get();

        $openOutstanding = $lines->contains(
            fn (ProcurementSupplierOrderLine $line): bool => $line->status === 'open' && $line->quantity_outstanding > 0
        );
        if ($openOutstanding) {
            return $lines->contains(fn (ProcurementSupplierOrderLine $line): bool => $line->quantity_received > 0)
                ? 'Partially received'
                : 'Open';
        }

        return $lines->every(fn (ProcurementSupplierOrderLine $line): bool => $line->status === 'cancelled')
            ? 'Cancelled'
            : 'Received';
    }

    /**
     * @return Collection<int, ProcurementSupplierOrderLine>
     */
    public function outstandingLinesForOrder(int $orderId): Collection
    {
        return $this->baseQuery($this->statusesFor(self::STATUS_ACTIVE_DRAFT))
            ->where('supplier_order_id', $orderId)
            ->get()
            ->filter(fn (ProcurementSupplierOrderLine $line): bool => $line->quantity_outstanding > 0)
            ->values();
    }

    /**
     * Every open outstanding line on the order, including archived products.
     *
     * @return Collection<int, ProcurementSupplierOrderLine>
     */
    public function allOutstandingLinesForOrder(int $orderId): Collection
    {
        return ProcurementSupplierOrderLine::query()
            ->where('supplier_order_id', $orderId)
            ->where('status', 'open')
            ->with(['order', 'variant.product'])
            ->withSum(
                ['receipts as receipts_sum_quantity_received' => fn ($query) => $query->where('status', 'succeeded')],
                'quantity_received'
            )
            ->whereRaw(
                'quantity_ordered > (select coalesce(sum(quantity_received), 0) from procurement_supplier_receipts where procurement_supplier_receipts.supplier_order_line_id = procurement_supplier_order_lines.id and procurement_supplier_receipts.status = ?)',
                ['succeeded']
            )
            ->get()
            ->filter(fn (ProcurementSupplierOrderLine $line): bool => $line->quantity_outstanding > 0)
            ->values();
    }

    /**
     * @param  array<int, string>  $statuses
     * @return Collection<int, ProcurementSupplierOrderLine>
     */
    private function attentionLines(array $statuses): Collection
    {
        return $this->baseQuery($statuses)
            ->whereNotNull('eta_date')
            ->whereDate('eta_date', '<=', $this->horizon()->toDateString())
            ->get()
            ->filter(function (ProcurementSupplierOrderLine $line): bool {
                return $line->quantity_outstanding > 0 && $this->categoryFor($line->eta_date) !== null;
            })
            ->values();
    }

    /**
     * @param  array<int, string>  $statuses
     */
    private function baseQuery(array $statuses)
    {
        $placeholders = implode(', ', array_fill(0, count($statuses), '?'));

        return ProcurementSupplierOrderLine::query()
            ->where('status', 'open')
            ->whereRaw('LOWER(COALESCE(sku, "")) NOT LIKE ?', ['%test%'])
            ->whereHas('variant', function ($query) use ($statuses, $placeholders) {
                $query->active()->whereHas('product', function ($product) use ($statuses, $placeholders): void {
                    $product->whereRaw('LOWER(TRIM(COALESCE(status, ""))) in ('.$placeholders.')', $statuses)
                        ->excludeTestProducts();
                });
            })
            ->with([
                'order',
                'variant.product',
            ])
            ->withSum(
                ['receipts as receipts_sum_quantity_received' => fn ($query) => $query->where('status', 'succeeded')],
                'quantity_received'
            )
            ->whereRaw(
                'quantity_ordered > (select coalesce(sum(quantity_received), 0) from procurement_supplier_receipts where procurement_supplier_receipts.supplier_order_line_id = procurement_supplier_order_lines.id and procurement_supplier_receipts.status = ?)',
                ['succeeded']
            );
    }

    /**
     * @return array<string, mixed>
     */
    public function present(ProcurementSupplierOrderLine $line): array
    {
        $variant = $line->variant;
        $product = $variant?->product;
        $stock = $this->stockQuantity($variant);
        $eta = $line->eta_date?->format('Y-m-d');
        $category = $this->categoryFor($eta);

        return [
            'line_id' => (int) $line->id,
            'updated_at' => $line->updated_at?->timezone((string) config('app.timezone'))->format('Y-m-d H:i:s') ?? '',
            'sku' => (string) $line->sku,
            'product_name' => trim((string) ($product?->title ?? '')) ?: (string) $line->sku,
            'product_id' => $product?->id ? (int) $product->id : null,
            'product_status' => strtolower(trim((string) ($product?->status ?? ''))),
            'product_status_label' => match (strtolower(trim((string) ($product?->status ?? '')))) {
                'active' => 'Active',
                'draft' => 'Draft',
                'archived' => 'Archived',
                default => 'Other',
            },
            'order_id' => (int) $line->supplier_order_id,
            'order_number' => trim((string) ($line->order?->order_number ?? '')) ?: 'Legacy order',
            'order_url' => $line->order ? ProcurementSupplierOrderResource::getUrl('view', ['record' => $line->order]) : null,
            'stock' => $stock,
            'in_stock' => $stock > 0,
            'quantity_ordered' => (int) $line->quantity_ordered,
            'quantity_received' => (int) $line->quantity_received,
            'outstanding' => (int) $line->quantity_outstanding,
            'eta' => $eta,
            'eta_display' => $eta === null ? '—' : $this->calendarDate($eta)?->format('d/m/Y'),
            'category' => $category,
            'category_label' => $this->categoryLabel($category),
        ];
    }

    public function stockQuantity(?Variant $variant): int
    {
        if (! $variant instanceof Variant) {
            return 0;
        }

        return (int) ($variant->current_available_quantity ?? $variant->inventory_qty ?? 0);
    }
}
