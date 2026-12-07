<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StyleProfile;

class StyleProfileSeoTimelineService
{
    public const APPROVAL_SOURCE_FULL = 'full_product_approval';
    public const APPROVAL_SOURCE_PARTIAL = 'partial_seo_approval';

    public function markApprovedForSync(
        Product $product,
        ?int $userId = null,
        ?int $requestId = null,
        ?string $source = null
    ): void {
        $attributes = [
            'seo_approved_at' => now(),
            'seo_approved_by' => $userId,
            'seo_approval_source' => $source,
            'seo_approval_request_id' => $requestId,
            'seo_sync_status' => 'approved',
            'seo_synced_at' => null,
            'seo_shopify_verified_at' => null,
            'seo_synced_by' => null,
            'seo_sync_batch_id' => null,
        ];

        $product->styleProfiles()->update($attributes);
    }

    public function markSynced(StyleProfile $profile, ?int $userId = null, ?string $syncBatchId = null): void
    {
        $confirmedAt = now();
        $attributes = [
            'seo_sync_status' => 'synced',
            'seo_synced_at' => $confirmedAt,
            'seo_shopify_verified_at' => $confirmedAt,
            'seo_synced_by' => $userId,
            'seo_sync_batch_id' => $syncBatchId,
        ];

        StyleProfile::query()->whereKey($profile->id)
            ->where('product_id', $profile->product_id)
            ->where('seo_sync_status', $profile->seo_sync_status)
            ->where('seo_approved_at', $profile->getRawOriginal('seo_approved_at'))
            ->where('draft_seo_title', $profile->draft_seo_title)
            ->where('draft_seo_description', $profile->draft_seo_description)
            ->update($attributes);
    }
}
