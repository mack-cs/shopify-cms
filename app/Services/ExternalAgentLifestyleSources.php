<?php

namespace App\Services;

use App\Models\Image;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\ShopifyImageImportBatch;
use App\Models\ShopifyImageImportItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class ExternalAgentLifestyleSources
{
    private const MESSAGES = [
        'shopify_association_unresolved' => 'The Shopify product identifier is missing or invalid.',
        'shopify_creation_unverified' => 'The CMS cannot confirm this Shopify product id from product creation or a later catalog observation.',
        'shopify_handle_missing' => 'The linked product has no Shopify handle.',
        'draft_association_unresolved' => 'The Shopify identifier does not resolve to exactly one eligible New Product draft.',
        'lip_conflicting' => 'Drafts linked to this Shopify identifier have conflicting lifestyle positions.',
        'lip_not_specified' => 'No lifestyle image position is specified.',
        'lip_infeasible' => 'The lifestyle image position must be a positive whole number.',
        'product_information_missing' => 'A product title and variant SKU are required.',
        'gallery_order_unresolved' => 'The gallery has ambiguous positions or unresolved stack ownership.',
        'stack_membership_unresolved' => 'The linked draft does not resolve to a complete supported component list.',
        'stack_rebuild_pending' => 'The stack gallery rebuild is pending, incomplete or failed.',
        'original_identity_unresolved' => 'The complete set of original photographs has not been verified.',
        'original_image_missing' => 'A required original photograph is missing or does not match the verified source.',
        'component_image_missing' => 'A required component original photograph is unavailable.',
        'image_upload_incomplete' => 'A relevant image import has not successfully completed.',
        'image_processing_pending' => 'A relevant image has an unresolved upload or attachment operation.',
        'source_image_unavailable' => 'The verified original cannot be read from managed storage.',
    ];

    public function __construct(
        private readonly ExternalAgentProductAccess $access,
        private readonly ImageUploadOperations $uploads,
        private readonly ImageGenerationEvidence $evidence,
    ) {}

    public function evaluate(Product $product): array
    {
        $product->loadMissing(['variants', 'images.imageAsset']);
        $shopifyId = (string) $product->shopify_id;
        $drafts = filled($shopifyId) ? NewProductDraft::query()->where('shopify_id', $shopifyId)->limit(2)->get() : collect();
        $draft = $drafts->count() === 1 ? $drafts->first() : null;
        $lip = $draft?->lifestyle_image_position;
        $sku = $product->variants->pluck('sku')->first(fn ($sku): bool => filled($sku));
        $codes = [];
        $components = [];
        $sources = [];

        if (! $this->validProductId($shopifyId)) {
            $codes[] = 'shopify_association_unresolved';
        }
        if (blank($product->handle)) {
            $codes[] = 'shopify_handle_missing';
        }
        if (! $this->shopifyCreationConfirmed($product, $draft)) {
            $codes[] = 'shopify_creation_unverified';
        }
        if (! $draft || $draft->isBlockedFromShopifyMissing()) {
            $codes[] = 'draft_association_unresolved';
            if ($drafts->pluck('lifestyle_image_position')->uniqueStrict()->count() > 1) {
                $codes[] = 'lip_conflicting';
            }
        }
        if (blank($product->title) || blank($sku)) {
            $codes[] = 'product_information_missing';
        }
        if ($draft && $lip === null) {
            $codes[] = 'lip_not_specified';
        }

        $stack = $product->isStackProduct() || ($draft?->isBundleOrStack() ?? false) || ($draft?->hasConfiguredStackComponents() ?? false);
        $effective = null;
        if ($lip !== null && $draft && ! $draft->isBlockedFromShopifyMissing()) {
            $effective = $this->checkGallery($product, $stack, (int) $lip, $codes);
            $this->checkImport($product, $codes);
            $this->checkPending($product, $codes);
            if ($stack) {
                $this->stackSources($product, $draft, $components, $sources, $codes);
            } else {
                if ($product->images->isEmpty()) {
                    $codes[] = 'original_image_missing';
                } elseif (! $this->hasDeliverableImage($product)) {
                    $codes[] = 'source_image_unavailable';
                }
                $sources = $this->originals($product, false, $codes);
            }
        }

        return [
            'draft_id' => $draft?->id,
            'sku' => $sku,
            'is_stack' => $stack,
            'lifestyle_image_position' => $lip,
            'effective_lifestyle_image_position' => $effective,
            'status' => $codes === [] ? 'ready' : ($draft && $lip === null && ! $draft->isBlockedFromShopifyMissing() ? 'not_required' : 'blocked'),
            'blockers' => array_map(fn (string $code): array => ['code' => $code, 'message' => self::MESSAGES[$code]], array_values(array_unique($codes))),
            'components' => $components,
            'sources' => $codes === [] ? $sources : [],
        ];
    }

    public function effectiveLifestylePosition(Product $product, int $requested): ?int
    {
        if ($requested < 1) {
            return null;
        }
        $product->loadMissing('images');
        $shopifyId = trim((string) $product->shopify_id);
        $drafts = $shopifyId === '' ? collect() : NewProductDraft::query()->where('shopify_id', $shopifyId)->limit(2)->get();
        $draft = $drafts->count() === 1 ? $drafts->first() : null;
        $stack = $product->isStackProduct() || ($draft?->isBundleOrStack() ?? false) || ($draft?->hasConfiguredStackComponents() ?? false);
        $bounds = $this->galleryBounds($product, $stack);
        if ($bounds['unresolved']) {
            return null;
        }

        return min($requested, $bounds['owned_count'] + 1);
    }

    private function checkGallery(Product $product, bool $stack, int $lip, array &$codes): ?int
    {
        $bounds = $this->galleryBounds($product, $stack);
        if ($bounds['unresolved']) {
            $codes[] = 'gallery_order_unresolved';
        }
        if ($bounds['rebuild_pending']) {
            $codes[] = 'stack_rebuild_pending';
        }
        if ($lip < 1) {
            $codes[] = 'lip_infeasible';

            return null;
        }
        if ($bounds['unresolved']) {
            return null;
        }

        return min($lip, $bounds['owned_count'] + 1);
    }

    /**
     * @return array{owned_count: int, unresolved: bool, rebuild_pending: bool}
     */
    private function galleryBounds(Product $product, bool $stack): array
    {
        $gallery = $product->images->sortBy('position')->values();
        $unresolved = $gallery->contains(fn (Image $image): bool => (int) $image->position < 1)
            || $gallery->pluck('position')->duplicates()->isNotEmpty();
        $ownedCount = $gallery->count();
        $rebuildPending = false;
        if ($stack) {
            $ownedCount = 0;
            $inheritedSeen = false;
            foreach ($gallery as $image) {
                if ($image->ownership === ImageOwnership::COMPONENT_INHERITED) {
                    $inheritedSeen = true;
                } elseif ($image->ownership === ImageOwnership::STACK_OWNED && $image->source_image_id === null && ! $inheritedSeen) {
                    $ownedCount++;
                } else {
                    $unresolved = true;
                }
            }
            $rebuildPending = in_array($product->image_rebuild_status, [
                ShopifyImageImportBatch::REBUILD_PENDING,
                ShopifyImageImportBatch::REBUILD_INCOMPLETE,
                ShopifyImageImportBatch::REBUILD_FAILED,
            ], true) || DB::table('stack_image_sync_tasks')->where('stack_product_id', $product->id)
                ->whereIn('phase', ['pending', 'staging', 'uploading', 'confirming', 'retiring', 'failed', 'exhausted'])
                ->exists();
        }

        return [
            'owned_count' => $ownedCount,
            'unresolved' => $unresolved,
            'rebuild_pending' => $rebuildPending,
        ];
    }

    private function stackSources(Product $stack, NewProductDraft $draft, array &$components, array &$sources, array &$codes): void
    {
        // Use the same persisted component list as StackComponentCatalog, bound to the exact Shopify-ID draft.
        $quantities = $draft->configuredStackComponentQuantities();
        if ($quantities === [] || array_key_exists($stack->id, $quantities)) {
            $codes[] = 'stack_membership_unresolved';

            return;
        }

        $records = Product::query()->whereKey(array_keys($quantities))
            ->with(['variants', 'images.imageAsset'])->get()->keyBy('id');
        $permitted = $this->access->products()->whereKey(array_keys($quantities))->pluck('products.id')->all();
        foreach ($quantities as $id => $quantity) {
            $component = $records->get($id);
            $activeException = $component && strtolower(trim((string) $component->status)) === 'active'
                && Product::query()->where('shopify_id', $component->shopify_id)->count() === 1;
            if (! $component || $component->isStackProduct() || ! $this->validProductId((string) $component->shopify_id)
                || (! $activeException && ! in_array($component->id, $permitted, true))) {
                $codes[] = 'stack_membership_unresolved';

                continue;
            }

            $sku = $component->variants->pluck('sku')->first(fn ($sku): bool => filled($sku));
            if (blank($sku)) {
                $codes[] = 'stack_membership_unresolved';

                continue;
            }
            $this->checkImport($component, $codes);
            $this->checkPending($component, $codes);
            $components[] = [
                'product_id' => $id,
                'shopify_product_id' => $component->shopify_id,
                'title' => $component->title,
                'sku' => $sku,
                'quantity' => $quantity,
            ];
            $originals = $this->originals($component, true, $codes);
            if (! $this->hasDeliverableImage($component)) {
                $codes[] = 'component_image_missing';
            }
            array_push($sources, ...$originals);
        }
    }

    private function originals(Product $owner, bool $component, array &$codes): array
    {
        $persisted = $this->evidence->resolve($owner, $component, $codes);
        if ($persisted !== null) {
            return $this->availableSources($persisted, $codes);
        }

        $evidence = app()->environment('local', 'testing', 'staging')
            ? (config('external_agent.original_sources')[$owner->id] ?? null)
            : null;
        $expected = is_array($evidence) ? ($evidence['images'] ?? []) : [];
        if (! is_array($expected) || $expected === [] || ($evidence['shopify_product_id'] ?? null) !== $owner->shopify_id) {
            return [];
        }

        $items = $this->checkImport($owner, $codes);
        $sources = [];
        $images = $owner->images->keyBy('id');
        foreach ($expected as $imageId => $sha256) {
            $image = $images->get($imageId);
            $asset = $image?->imageAsset;
            if (! $asset || $asset->sha256 !== $sha256 || $image->source_image_id !== null
                || $image->ownership === ImageOwnership::COMPONENT_INHERITED
                || $this->evidence->currentDesignation($image)?->role === 'lifestyle') {
                $codes[] = 'original_image_missing';

                continue;
            }
            if ((! $component || filled($image->s3_filename)) && ! $items->contains(
                fn (ShopifyImageImportItem $item): bool => $item->status === ShopifyImageImportItem::STATUS_UPDATED
                    && (int) $item->product_id === (int) $owner->id && $item->shopify_product_id === $owner->shopify_id
                    && filled($image->s3_filename) && basename($item->s3_key) === $image->s3_filename
            )) {
                $codes[] = 'image_upload_incomplete';
            }
            $sources[] = $image->setAttribute('generation_source_basis', 'fixture_evidence');
        }

        return $this->availableSources($sources, $codes);
    }

    private function availableSources(array $sources, array &$codes): array
    {
        $available = [];
        foreach ($sources as $image) {
            if ($image->shopify_media_create_uncertain || $this->uploads->unresolvedForCurrentPhotograph($image)) {
                $codes[] = 'image_processing_pending';
            }
            if ($image->imageAsset === null || ! $this->usableAsset($image)) {
                $codes[] = 'source_image_unavailable';

                continue;
            }
            $available[] = $image;
        }

        return $available;
    }

    private function checkPending(Product $product, array &$codes): void
    {
        foreach ($product->images as $image) {
            if ($image->shopify_media_create_uncertain || $this->uploads->unresolvedForCurrentPhotograph($image)) {
                $codes[] = 'image_processing_pending';
            }
        }
    }

    private function hasDeliverableImage(Product $product): bool
    {
        foreach ($product->images as $image) {
            if (ExternalAgentImageUrl::publicUrl($image) !== null || ($image->imageAsset !== null && $this->usableAsset($image))) {
                return true;
            }
        }

        return false;
    }

    private function checkImport(Product $product, array &$codes): Collection
    {
        $skus = $product->variants->pluck('sku')->filter(fn ($sku): bool => filled($sku))
            ->map(fn (string $sku): string => strtolower(trim($sku)))->all();
        $query = ShopifyImageImportItem::query()->where(function ($query) use ($product, $skus): void {
            $query->where('product_id', $product->id)->orWhere(function ($unassigned) use ($skus): void {
                $unassigned->whereNull('product_id')->whereIn(DB::raw('LOWER(TRIM(sku))'), $skus);
            });
        });
        $latest = max((int) $product->image_import_batch_id, (int) (clone $query)->max('batch_id'));
        $items = $latest > 0 ? (clone $query)->where('batch_id', $latest)->get() : collect();
        $batch = $latest > 0 ? ShopifyImageImportBatch::find($latest) : null;
        if (($latest > 0 && $batch?->status !== ShopifyImageImportBatch::STATUS_COMPLETED)
            || (clone $query)->whereHas('batch', fn ($batch) => $batch->whereIn('status', [
                ShopifyImageImportBatch::STATUS_PENDING,
                ShopifyImageImportBatch::STATUS_RUNNING,
            ]))->exists()
            || $items->contains(fn (ShopifyImageImportItem $item): bool => $item->status !== ShopifyImageImportItem::STATUS_UPDATED)) {
            $codes[] = 'image_upload_incomplete';
        }

        // An attested set may have been uploaded across more than one successful batch.
        return $latest > 0 ? $query->where('status', ShopifyImageImportItem::STATUS_UPDATED)
            ->whereHas('batch', fn ($batch) => $batch->where('status', ShopifyImageImportBatch::STATUS_COMPLETED))
            ->get() : collect();
    }

    private function usableAsset(Image $image): bool
    {
        $asset = $image->imageAsset;
        $sha = (string) $asset->sha256;
        if (! preg_match('/\A[a-f0-9]{64}\z/', $sha)
            || ! in_array($asset->storage_disk, ['public', 'local', 's3'], true)
            || ! in_array($asset->mime_type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif', 'image/tiff'], true)
            || ! preg_match('~\Aproduct-image-assets/'.substr($sha, 0, 2).'/'.substr($sha, 2, 2).'/'.$sha.'(?:\.[a-z0-9]+)?\z~', (string) $asset->storage_path)) {
            return false;
        }

        try {
            if (! $asset->isAvailable()) {
                return false;
            }
            $size = Storage::disk($asset->storage_disk)->size($asset->storage_path);

            return $size > 0 && ($asset->file_size === null || $size === (int) $asset->file_size);
        } catch (Throwable) {
            return false;
        }
    }

    private function shopifyCreationConfirmed(Product $product, ?NewProductDraft $draft): bool
    {
        if ($product->shopify_created_at !== null) {
            return true;
        }
        if ($product->variants->contains(
            fn ($variant): bool => str_starts_with((string) $variant->shopify_id, 'gid://shopify/ProductVariant/')
                && $variant->last_shopify_seen_at !== null
        )) {
            return true;
        }

        $productId = trim((string) $product->shopify_id);
        $draftId = trim((string) ($draft?->shopify_id ?? ''));
        $productHandle = trim((string) $product->handle);
        $draftHandle = trim((string) ($draft?->handle ?? ''));

        return $draft instanceof NewProductDraft
            && $this->validProductId($productId)
            && $productId === $draftId
            && $productHandle !== ''
            && $productHandle === $draftHandle;
    }

    private function validProductId(string $id): bool
    {
        return preg_match('~\Agid://shopify/Product/[1-9][0-9]*\z~', $id) === 1;
    }
}
