<?php

namespace App\Services;

use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\Variant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ExternalAgentProductAccess
{
    public function products(): Builder
    {
        return $this->identifiedProducts()
            ->whereIn(DB::raw("LOWER(TRIM(COALESCE(products.status, '')))"), $this->readStatuses());
    }

    /**
     * Products with one non-blank Shopify id, before the read or write status policy.
     */
    public function identifiedProducts(): Builder
    {
        $uniqueProductIds = Product::query()->select('shopify_id')
            ->groupBy('shopify_id')->havingRaw('COUNT(*) = 1');

        return Product::query()
            ->whereRaw("TRIM(COALESCE(products.shopify_id, '')) <> ''")
            ->whereIn('products.shopify_id', $uniqueProductIds);
    }

    public function drafts(): Builder
    {
        $statuses = $this->readStatuses();
        $linkedProduct = $this->products()->whereColumn('products.shopify_id', 'new_product_drafts.shopify_id');

        return NewProductDraft::query()->select('new_product_drafts.*')
            ->addSelect([
                'linked_product_id' => (clone $linkedProduct)->select('products.id'),
                'linked_product_status' => (clone $linkedProduct)->select('products.status'),
            ])->where(function (Builder $drafts) use ($statuses, $linkedProduct): void {
            $drafts->whereExists((clone $linkedProduct)->selectRaw('1'));

            if (in_array('draft', $statuses, true)) {
                $drafts->orWhere(function (Builder $local): void {
                    $local->whereRaw("TRIM(COALESCE(new_product_drafts.shopify_id, '')) = ''")
                        ->whereNotExists(Product::query()->selectRaw('1')
                            ->whereColumn('products.handle', 'new_product_drafts.handle')
                            ->whereRaw("TRIM(COALESCE(products.handle, '')) <> ''"))
                        ->whereNotExists(Variant::query()->selectRaw('1')
                            ->whereRaw("TRIM(COALESCE(variants.sku, '')) <> ''")
                            ->whereRaw('LOWER(TRIM(variants.sku)) = LOWER(TRIM(new_product_drafts.sku))'));
                });
            }
        });
    }

    /**
     * @param  list<string>  $skus
     */
    public function whereProductSkus(Builder $query, array $skus): Builder
    {
        $normalized = $this->normalizedSkus($skus);
        if ($normalized === []) {
            // An empty filter must not fall through to the unfiltered catalogue.
            return $query->whereRaw('0 = 1');
        }

        return $query->whereHas('variants', function (Builder $variants) use ($normalized): void {
            $variants->whereIn(DB::raw('LOWER(TRIM(variants.sku))'), $normalized);
        });
    }

    /**
     * @param  list<string>  $skus
     */
    public function whereDraftSkus(Builder $query, array $skus): Builder
    {
        $normalized = $this->normalizedSkus($skus);
        if ($normalized === []) {
            return $query->whereRaw('0 = 1');
        }

        $linkedVariant = $this->products()
            ->whereColumn('products.shopify_id', 'new_product_drafts.shopify_id')
            ->whereHas('variants', function (Builder $variants) use ($normalized): void {
                $variants->whereIn(DB::raw('LOWER(TRIM(variants.sku))'), $normalized);
            });

        return $query->where(function (Builder $matches) use ($normalized, $linkedVariant): void {
            $matches->whereIn(DB::raw('LOWER(TRIM(new_product_drafts.sku))'), $normalized)
                ->orWhereExists((clone $linkedVariant)->selectRaw('1'));
        });
    }

    /**
     * @param  list<string>  $skus
     * @return list<string>
     */
    private function normalizedSkus(array $skus): array
    {
        $normalized = [];
        foreach ($skus as $sku) {
            if (! is_string($sku)) {
                continue;
            }
            $value = mb_strtolower(trim($sku));
            if ($value !== '') {
                $normalized[$value] = $value;
            }
        }

        return array_values($normalized);
    }

    /**
     * A product with one non-blank Shopify id, before the read or write status policy.
     */
    public function identifiedProduct(int $id): ?Product
    {
        return $this->identifiedProducts()->whereKey($id)->first();
    }

    /**
     * A product whose gallery the agent may already see: the read allowlist,
     * or the unique active component exception used by stack details.
     */
    public function galleryProduct(int $id): ?Product
    {
        $readable = $this->products()->find($id);
        if ($readable instanceof Product) {
            return $readable;
        }

        $product = $this->identifiedProducts()->whereKey($id)->first();
        if (! $product instanceof Product) {
            return null;
        }

        return strtolower(trim((string) $product->status)) === 'active' ? $product : null;
    }

    /**
     * @return list<string>
     */
    public function writeStatuses(): array
    {
        return array_values(array_filter(array_map(
            static fn (string $status): string => strtolower(trim($status)),
            (array) config('external_agent.write_statuses'),
        ), static fn (string $status): bool => $status !== ''));
    }

    private function readStatuses(): array
    {
        return array_values(array_filter(array_map(
            static fn (string $status): string => strtolower(trim($status)),
            (array) config('external_agent.read_statuses'),
        ), static fn (string $status): bool => $status !== ''));
    }
}
