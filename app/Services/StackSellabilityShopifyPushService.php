<?php

namespace App\Services;

use App\Jobs\InventorySyncJob;
use App\Models\Variant;

final class StackSellabilityShopifyPushService
{
    /** Dirty intent survives failed jobs and unchanged subsequent webhooks. */
    public function retryPending(): void
    {
        Variant::query()->where('inventory_local_dirty', true)
            ->where('inventory_sync_batch_id', 'stack_sellability_pending')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('inventory_write_intents')
                ->whereColumn('inventory_write_intents.variant_id', 'variants.id')->where('status', 'started'))
            ->whereHas('product', fn ($q) => $q->where('is_bundle', true))
            ->orderBy('id')->chunkById(100, function ($variants): void {
                InventorySyncJob::dispatch($variants->pluck('id')->all(), 'push', null, 'stack_sellability_retry');
            });
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    public function queuePushForChangedStacks(array $summary, ?int $userId = null): array
    {
        $changes = collect($summary['changes'] ?? [])
            ->filter(fn ($change): bool => is_array($change) && empty($change['shopify_verified']));
        $productIds = $changes
            ->map(fn (array $change): int => (int) data_get($change, 'stack.product_id', 0))
            ->filter(fn (int $productId): bool => $productId > 0)
            ->unique()
            ->values();

        if ($productIds->isEmpty()) {
            return array_merge($summary, [
                'shopify_push_queued_products' => 0,
                'shopify_push_queued_variants' => 0,
            ]);
        }

        $fullProductIds = $changes->filter(fn (array $change): bool => empty($change['variant_id']))
            ->pluck('stack.product_id')->filter()->unique();
        $specificVariantIds = $changes->pluck('variant_id')->filter()->unique();
        $variantIds = Variant::query()
            ->whereIn('product_id', $productIds->all())
            ->where(fn ($query) => $query->whereIn('product_id', $fullProductIds)
                ->orWhereIn('id', $specificVariantIds))
            ->orderBy('product_id')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->values()
            ->all();

        if ($variantIds === []) {
            return array_merge($summary, [
                'shopify_push_queued_products' => $productIds->count(),
                'shopify_push_queued_variants' => 0,
            ]);
        }

        InventorySyncJob::dispatch(
            $variantIds,
            'push',
            $userId,
            'stack_sellability_'.now()->format('YmdHis'),
        );

        return array_merge($summary, [
            'shopify_push_queued_products' => $productIds->count(),
            'shopify_push_queued_variants' => count($variantIds),
        ]);
    }
}
