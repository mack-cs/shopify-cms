<?php

namespace App\Services;

use App\Models\Image;
use App\Models\Product;
use App\Models\ShopifyImageImportBatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Gallery slots for agent submissions. The agent sends an image type.
 * Positions live here so another type can be added without a new endpoint.
 *
 * Individual products: original photograph, then lifestyle, then flat lay.
 * Stacks: lifestyle, then flat lay, then other stack-owned images, then inherited components.
 * Manual CMS ordering is not forced through these rules.
 */
final class AgentImagePlacement
{
    public const TYPE_LIFESTYLE = 'lifestyle';

    public const TYPE_FLAT_LAY = 'flat_lay';

    public const OPERATION_INSERT = 'insert';

    public const OPERATION_REPLACE = 'replace';

    /**
     * @var array<string, array{stack: int, individual: int, label: string}>
     */
    private const TYPES = [
        self::TYPE_LIFESTYLE => ['stack' => 1, 'individual' => 2, 'label' => 'lifestyle'],
        self::TYPE_FLAT_LAY => ['stack' => 2, 'individual' => 3, 'label' => 'flat lay'],
    ];

    /**
     * @return list<string>
     */
    public function types(): array
    {
        return array_keys(self::TYPES);
    }

    /**
     * @return list<string>
     */
    public function operations(): array
    {
        return [self::OPERATION_INSERT, self::OPERATION_REPLACE];
    }

    public function canonicalPosition(Product $product, string $imageType): int
    {
        $type = self::TYPES[$imageType] ?? null;
        if ($type === null) {
            return 0;
        }

        return $product->isStackProduct() ? $type['stack'] : $type['individual'];
    }

    /**
     * @return array{
     *     intended: int,
     *     effective: ?int,
     *     blockers: array<string, string>,
     *     classified: ?Image
     * }
     */
    public function plan(Product $product, string $imageType, string $operation, ?int $position = null): array
    {
        $intended = $this->canonicalPosition($product, $imageType);
        $label = self::TYPES[$imageType]['label'] ?? $imageType;
        $blockers = [];
        if ($intended < 1) {
            $blockers['image_type'] = 'Supported image types are lifestyle and flat_lay.';
        }
        if (! in_array($operation, $this->operations(), true)) {
            $blockers['operation'] = 'Operation must be insert or replace.';
        }

        $product->unsetRelation('images');
        $product->load('images');
        $gallery = $product->images->sortBy(fn (Image $image): array => [(int) $image->position, $image->id])->values();
        $historical = $this->historicalImportedGallery($product, $gallery);
        if ($position !== null) {
            $planned = $this->planAtPosition($product, $gallery, $imageType, $operation, $position, $intended, $label, $blockers, $historical);
            if ($historical && $this->positionsBroken($gallery)) {
                $planned['blockers']['gallery_order_unresolved'] = 'The gallery order is ambiguous. Resolve duplicate, missing, or non-contiguous positions before submitting an agent image.';
                $planned['effective'] = null;
                $planned['classified'] = null;
            }

            return $planned;
        }
        if ((! $historical && $this->orderUnresolved($product, $gallery)) || ($historical && $this->positionsBroken($gallery))) {
            $blockers['gallery_order_unresolved'] = 'The gallery order is ambiguous. Resolve duplicate, missing, or non-contiguous positions, and stack ownership, before submitting an agent image.';
        }
        if ($product->isStackProduct() && $this->rebuildPending($product)) {
            $blockers['stack_rebuild_pending'] = 'The stack gallery rebuild is pending, incomplete, or failed.';
        }

        $classified = $this->classifiedImages($gallery, $imageType);
        $match = null;
        if ($classified['stale'] !== []) {
            $blockers['classification_ambiguous'] = 'The '.$label.' classification no longer matches the current photograph. Review it in the CMS before submitting.';
        } elseif ($classified['matches']->count() > 1) {
            $blockers['classification_ambiguous'] = 'More than one '.$label.' image is recorded for this product.';
        } elseif ($classified['matches']->count() === 1) {
            $match = $classified['matches']->first();
            if ($match instanceof Image && $this->protectedTarget($match) !== null) {
                $blockers[$this->protectedTarget($match)] = $this->protectedTarget($match) === 'inherited_image_protected'
                    ? 'Inherited component images cannot be replaced or overwritten by an agent submission.'
                    : 'Original product images cannot be replaced by an agent submission.';
                $match = null;
            }
        }

        if ($historical && $imageType === self::TYPE_LIFESTYLE && ! $match instanceof Image && $classified['stale'] === [] && ! isset($blockers['classification_ambiguous'])) {
            $atOne = $gallery->filter(fn (Image $image): bool => (int) $image->position === 1)->values();
            $candidate = $atOne->count() === 1 ? $atOne->first() : null;
            if ($candidate instanceof Image && $this->protectedTarget($candidate) === null) {
                $role = app(ImageGenerationEvidence::class)->currentDesignation($candidate)?->role;
                if (is_string($role) && $role !== self::TYPE_LIFESTYLE) {
                    $blockers['classification_conflict'] = 'Position 1 is classified as '.$role.', which conflicts with the submitted lifestyle image.';
                } else {
                    $match = $candidate;
                }
            }
        }

        if ($operation === self::OPERATION_INSERT && $match instanceof Image && ! isset($blockers['classification_ambiguous'])) {
            $blockers['classification_exists'] = 'This product already has a '.$label.' image. Use replace to change it.';
        }
        if ($operation === self::OPERATION_REPLACE && ! $match instanceof Image && ! isset($blockers['classification_ambiguous']) && ! isset($blockers['classification_exists']) && ! isset($blockers['classification_conflict'])) {
            $blockers['classification_missing'] = 'This product has no '.$label.' image to replace.';
        }

        $effective = null;
        if ($blockers === [] && $operation === self::OPERATION_INSERT) {
            $effective = $this->insertionPosition($product, $gallery, $imageType, $historical);
        }
        if ($blockers === [] && $operation === self::OPERATION_REPLACE && $match instanceof Image) {
            $effective = (int) $match->position;
        }

        return [
            'intended' => $intended,
            'effective' => $effective,
            'blockers' => $blockers,
            'classified' => $match instanceof Image ? $match : null,
        ];
    }

    /**
     * Replace one existing gallery image. The position identifies it.
     * An unclassified image is eligible only at the canonical slot for its type,
     * and a stack image is eligible only when ownership says it is stack-owned.
     *
     * @param  Collection<int, Image>  $gallery
     * @param  array<string, string>  $blockers
     * @return array{intended: int, effective: ?int, blockers: array<string, string>, classified: ?Image}
     */
    private function planAtPosition(Product $product, Collection $gallery, string $imageType, string $operation, int $position, int $intended, string $label, array $blockers, bool $historical): array
    {
        if ($operation !== self::OPERATION_REPLACE) {
            $blockers['position'] = 'Insert position is chosen by the CMS. Omit position.';
        }
        if ($position < 1) {
            $blockers['position'] = 'Position must be a positive whole number.';
        }
        $matches = $gallery->filter(fn (Image $image): bool => (int) $image->position === $position)->values();
        $image = $matches->count() === 1 ? $matches->first() : null;
        if ($matches->count() > 1) {
            $blockers['position_ambiguous'] = 'More than one image is at position '.$position.'.';
        } elseif (! $image instanceof Image && $position >= 1 && $operation === self::OPERATION_REPLACE) {
            $blockers['position_not_found'] = 'There is no image at position '.$position.'.';
        }
        if ($image instanceof Image && ! isset($blockers['position']) && ! isset($blockers['image_type']) && ! isset($blockers['operation'])) {
            $blockers = array_merge($blockers, $this->positionEligibility($product, $image, $imageType, $label, $historical));
        }

        return [
            'intended' => $intended,
            'effective' => $blockers === [] && $image instanceof Image ? $position : null,
            'blockers' => $blockers,
            'classified' => $blockers === [] && $image instanceof Image ? $image : null,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function positionEligibility(Product $product, Image $image, string $imageType, string $label, bool $historical): array
    {
        if ($image->ownership === ImageOwnership::COMPONENT_INHERITED || $image->source_image_id !== null) {
            return ['inherited_image_protected' => 'Inherited component images cannot be replaced or overwritten by an agent submission.'];
        }
        if ($this->designationIsStale($image)) {
            return ['classification_ambiguous' => 'The classification no longer matches the current photograph. Review it in the CMS before submitting.'];
        }
        $role = app(ImageGenerationEvidence::class)->currentDesignation($image)?->role;
        if ($role === 'original') {
            return ['original_image_protected' => 'Original product images cannot be replaced by an agent submission.'];
        }
        if (is_string($role) && $role !== $imageType) {
            return ['classification_conflict' => 'Position '.$image->position.' is classified as '.$role.', which conflicts with the submitted '.$label.' image.'];
        }
        if ($historical && $role === null) {
            if ($imageType === self::TYPE_LIFESTYLE && (int) $image->position === 1) {
                return [];
            }
            if ((int) $image->position === 1) {
                return ['classification_conflict' => 'Position 1 is the historical lifestyle photograph, which conflicts with the submitted '.$label.' image.'];
            }

            return ['position_not_eligible' => 'Position '.$image->position.' is a historical component photograph and cannot be replaced.'];
        }
        if ($product->isStackProduct() && $image->ownership !== ImageOwnership::STACK_OWNED) {
            return ['ownership_unresolved' => 'This stack image has no stack-owned record. Classify it as stack-owned or inherited in Image alt text recovery before replacing it. Position alone does not establish ownership.'];
        }
        if ($role === $imageType) {
            return [];
        }
        if (! $product->isStackProduct() && (int) $image->position === 1) {
            return ['original_image_protected' => 'Position 1 is the original product photograph and cannot be replaced.'];
        }
        if ((int) $image->position !== $this->canonicalPosition($product, $imageType)) {
            return ['position_not_eligible' => 'Position '.$image->position.' is not the '.$label.' position for this product.'];
        }

        return [];
    }

    private function designationIsStale(Image $image): bool
    {
        if (app(ImageGenerationEvidence::class)->currentDesignation($image) !== null) {
            return false;
        }

        return DB::table('image_generation_designations')->where('image_id', $image->id)->where('product_id', $image->product_id)->exists();
    }

    /**
     * @param  Collection<int, Image>  $gallery
     */
    private function insertionPosition(Product $product, Collection $gallery, string $imageType, bool $historical = false): int
    {
        $count = $gallery->count();
        $lifestyle = $this->classifiedImages($gallery, self::TYPE_LIFESTYLE)['matches']->first();
        $flatLay = $this->classifiedImages($gallery, self::TYPE_FLAT_LAY)['matches']->first();
        $stack = $product->isStackProduct();

        if ($imageType === self::TYPE_LIFESTYLE) {
            if ($flatLay instanceof Image) {
                return max(1, (int) $flatLay->position);
            }

            return $stack ? 1 : min(2, $count + 1);
        }

        if ($lifestyle instanceof Image) {
            return (int) $lifestyle->position + 1;
        }
        if ($historical) {
            return 2;
        }

        return $stack ? 1 : min(2, $count + 1);
    }

    /**
     * @param  Collection<int, Image>  $gallery
     * @return array{matches: Collection<int, Image>, stale: list<int>}
     */
    private function classifiedImages(Collection $gallery, string $imageType): array
    {
        $evidence = app(ImageGenerationEvidence::class);
        $matches = collect();
        $stale = [];
        if ($gallery->isEmpty() || ! array_key_exists($imageType, self::TYPES)) {
            return ['matches' => $matches, 'stale' => $stale];
        }
        $rows = DB::table('image_generation_designations')
            ->whereIn('image_id', $gallery->pluck('id'))
            ->where('role', $imageType)
            ->get()
            ->keyBy('image_id');
        foreach ($gallery as $image) {
            if (! $image instanceof Image) {
                continue;
            }
            $current = $evidence->currentDesignation($image);
            if ($current !== null && $current->role === $imageType) {
                $matches->push($image);

                continue;
            }
            if ($rows->has($image->id)) {
                $stale[] = (int) $image->id;
            }
        }

        return ['matches' => $matches->values(), 'stale' => $stale];
    }

    /**
     * A catalogue import stores Shopify ProductImage ids and does not record ownership.
     * A rebuilt stack records inherited ownership, a component source, provenance, or a rebuild.
     * Missing ownership by itself does not select the historical convention.
     *
     * @param  Collection<int, Image>  $gallery
     */
    private function historicalImportedGallery(Product $product, Collection $gallery): bool
    {
        if (! $product->isStackProduct() || $gallery->isEmpty()) {
            return false;
        }
        if (filled($product->image_rebuild_status) || filled($product->image_rebuild_batch_id)) {
            return false;
        }
        foreach ($gallery as $image) {
            if ($image->ownership === ImageOwnership::COMPONENT_INHERITED || $image->source_image_id !== null) {
                return false;
            }
        }
        $ids = $gallery->map(fn (Image $image): int => (int) $image->id)->all();
        if (DB::table('inherited_image_sources')->whereIn('image_id', $ids)->whereNull('removed_at')->exists()) {
            return false;
        }
        if (DB::table('stack_image_sync_tasks')->where('stack_product_id', $product->id)->exists()) {
            return false;
        }
        foreach ($gallery as $image) {
            $shopifyId = trim((string) $image->shopify_id);
            if (preg_match('#\Agid://shopify/ProductImage/\d+\z#', $shopifyId) === 1 || $image->last_shopify_seen_at !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, Image>  $gallery
     */
    private function positionsBroken(Collection $gallery): bool
    {
        $positions = $gallery->map(fn (Image $image): int => (int) $image->position)->sort()->values()->all();

        return $positions !== range(1, count($positions));
    }

    /**
     * @param  Collection<int, Image>  $gallery
     */
    private function orderUnresolved(Product $product, Collection $gallery): bool
    {
        if ($this->positionsBroken($gallery)) {
            return true;
        }
        if (! $product->isStackProduct()) {
            return false;
        }
        $inheritedSeen = false;
        foreach ($gallery as $image) {
            if ($image->ownership === ImageOwnership::COMPONENT_INHERITED) {
                $inheritedSeen = true;
            } elseif ($image->ownership === ImageOwnership::STACK_OWNED && $image->source_image_id === null && ! $inheritedSeen) {
                continue;
            } else {
                return true;
            }
        }

        return false;
    }

    private function rebuildPending(Product $product): bool
    {
        return in_array($product->image_rebuild_status, [
            ShopifyImageImportBatch::REBUILD_PENDING,
            ShopifyImageImportBatch::REBUILD_INCOMPLETE,
            ShopifyImageImportBatch::REBUILD_FAILED,
        ], true) || DB::table('stack_image_sync_tasks')->where('stack_product_id', $product->id)
            ->whereIn('phase', ['pending', 'staging', 'uploading', 'confirming', 'retiring', 'failed', 'exhausted'])
            ->exists();
    }

    private function protectedTarget(Image $image): ?string
    {
        if ($image->ownership === ImageOwnership::COMPONENT_INHERITED || $image->source_image_id !== null) {
            return 'inherited_image_protected';
        }
        $role = app(ImageGenerationEvidence::class)->currentDesignation($image)?->role;
        if ($role === 'original') {
            return 'original_image_protected';
        }

        return null;
    }
}
