<?php

namespace App\Services\Procurement;

use App\Models\ProcurementSupplierOrderLine;
use App\Models\Product;
use App\Models\Variant;

/**
 * Earliest open supplier-order ETA for a product.
 *
 * Matches the Inventory "Next ETA" column: open lines, outstanding quantity
 * above zero, and a real ETA. Past dates stay eligible. The date is the
 * earliest across the product's active variants because the Shopify metafield
 * is product-level. Draft lines with no variant are ignored until they are linked.
 */
final class NextEtaDateCalculator
{
    public function forProduct(Product $product): ?string
    {
        $date = $this->earliestOutstandingLine($product)?->eta_date;

        return $date === null ? null : $date->format('Y-m-d');
    }

    /**
     * The open outstanding line whose ETA is the product's Next ETA Date.
     */
    public function earliestOutstandingLine(Product $product): ?ProcurementSupplierOrderLine
    {
        $variantIds = $product->variants()->pluck('id');
        if ($variantIds->isEmpty()) {
            return null;
        }

        return ProcurementSupplierOrderLine::query()
            ->whereIn('variant_id', $variantIds->all())
            ->where('status', 'open')
            ->whereNotNull('eta_date')
            ->with('order')
            ->withSum(
                ['receipts as receipts_sum_quantity_received' => fn ($query) => $query->where('status', 'succeeded')],
                'quantity_received'
            )
            ->get()
            ->filter(fn (ProcurementSupplierOrderLine $line): bool => $line->quantity_outstanding > 0)
            ->sortBy(fn (ProcurementSupplierOrderLine $line): string => $line->eta_date?->format('Y-m-d') ?? '9999-12-31')
            ->first();
    }

    public function forVariant(Variant $variant): ?string
    {
        $variant->loadMissing('product');
        if (! $variant->product instanceof Product) {
            return null;
        }

        return $this->forProduct($variant->product);
    }
}
