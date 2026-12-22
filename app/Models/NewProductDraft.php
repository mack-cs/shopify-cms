<?php

namespace App\Models;

use App\Services\CategoryTypeMap;
use App\Services\HeaderStore;
use App\Services\NewInTagService;
use App\Services\PersistentProductTags;
use App\Services\ProductTagProvenanceService;
use App\Services\SaleTagService;
use App\Services\StackSynchronizationBoundary;
use App\Services\TagNormalizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class NewProductDraft extends Model
{
    public const DEFAULT_VARIANT_INVENTORY_QTY = 15;

    public const DEFAULT_VARIANT_WEIGHT = '46.000';

    public const DEFAULT_VARIANT_WEIGHT_UNIT = 'g';

    public const DEFAULT_MATERIAL_COST = '63.00';

    public const NO_SIBLING_COLLECTION = '__no_sibling_collection__';

    protected static ?bool $supportsShopifySyncWarningsColumnCache = null;

    public const ORIGIN_DRAFT_TOOL = 'draft_tool';

    public const LIFESTYLE_IMAGE_POSITION_RULES = ['nullable', 'numeric', 'regex:/\A[0-9]+\z/', 'min:1', 'max:4294967295'];

    public const ORIGIN_SHOPIFY_SEED = 'shopify_seed';

    public const ORIGIN_PRODUCT_MIRROR = 'product_mirror';

    public function save(array $options = [])
    {
        $held = null;
        if ($this->isDirty('bundle_product_ids') || (! $this->exists && filled($this->bundle_product_ids))) {
            $held = app(StackSynchronizationBoundary::class)->prepareMembershipWrite($this);
        }
        try {
            return parent::save($options);
        } finally {
            $held?->release();
        }
    }

    public const SHOPIFY_MISSING_PENDING_REVIEW = 'pending_review';

    public const SHOPIFY_MISSING_INVESTIGATING = 'investigating';

    public const SHOPIFY_MISSING_CLEANED = 'cleaned';

    public const SHOPIFY_MISSING_RECOVERY_ENABLED = 'recovery_enabled';

    private const SALE_TAG = 'sale';

    private const EXCLUDE_FROM_SALE_TAG = 'exclude-from-the-sale';

    private const LEGACY_ALL_PRODUCTS_TAG = 'all-products-collection';

    private const DEFAULT_NEW_PRODUCT_TAGS = [
        'all-products-collections',
        'all-products',
    ];

    private const PRODUCT_TYPE_TAGS = [
        'anklet',
        'bracelet',
        'bundle',
        'bundles',
        'charm',
        'earring',
        'necklace',
        'ring',
        'stack',
        'stacks',
    ];

    protected $fillable = [
        'handle',
        'shopify_id',
        'shopify_creation_key',
        'sku',
        'title',
        'lifestyle_image_position',
        'body_html',
        'vendor',
        'product_category',
        'google_product_category',
        'type',
        'tags',
        'additional_tags',
        'engraved_options',
        'is_on_sale',
        'color_string',
        'status',
        'unlisted_launch',
        'published',
        'image_path',
        'image_url',
        'batch',
        'variant_price',
        'variant_compare_at_price',
        'variant_inventory_qty',
        'variant_weight',
        'variant_weight_unit',
        'material_cost',
        'jewelry_material',
        'product_materials',
        'materials_and_dimensions',
        'product_design',
        'metal',
        'colour_style',
        'size',
        'siblings',
        'siblings_collection_name',
        'sibling_collection',
        'uvp_short_paragraph',
        'bead_colour_finish',
        'complementary_products',
        'bundle_product_ids',
        'bundle_component_quantities',
        'bundle_image_urls',
        'seo_deindex',
        'variant_inventory_policy',
        'variant_fulfillment_service',
        'payload',
        'origin',
        'shopify_sync_warnings',
        'shopify_missing_detected_at',
        'shopify_missing_status',
        'shopify_missing_sync_blocked',
        'approval_version',
        'created_by',
        'editing_user_id',
        'editing_started_at',
        'editing_expires_at',
    ];

    protected $casts = [
        'lifestyle_image_position' => 'integer',
        'payload' => 'array',
        'shopify_sync_warnings' => 'array',
        'shopify_missing_detected_at' => 'datetime',
        'shopify_missing_sync_blocked' => 'boolean',
        'is_on_sale' => 'boolean',
        'unlisted_launch' => 'boolean',
        'bundle_product_ids' => 'array',
        'bundle_component_quantities' => 'array',
        'bundle_image_urls' => 'array',
        'variant_price' => 'decimal:2',
        'variant_compare_at_price' => 'decimal:2',
        'variant_inventory_qty' => 'integer',
        'variant_weight' => 'decimal:3',
        'material_cost' => 'decimal:2',
        'editing_started_at' => 'datetime',
        'editing_expires_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (NewProductDraft $draft): void {
            if ($draft->material_cost === null) {
                $draft->material_cost = self::DEFAULT_MATERIAL_COST;
            }

            if (in_array($draft->origin, [self::ORIGIN_SHOPIFY_SEED, self::ORIGIN_PRODUCT_MIRROR], true)) {
                return;
            }

            if ($draft->variant_inventory_qty === null) {
                $draft->variant_inventory_qty = self::DEFAULT_VARIANT_INVENTORY_QTY;
            }
            if ($draft->variant_weight === null) {
                $draft->variant_weight = self::DEFAULT_VARIANT_WEIGHT;
            }
            if ($draft->variant_weight_unit === null) {
                $draft->variant_weight_unit = self::DEFAULT_VARIANT_WEIGHT_UNIT;
            }

            if (! $draft->isUnlistedLaunch()) {
                $assigned = app(NewInTagService::class)->tagsForNewProduct(
                    TagNormalizer::parseTokens($draft->tags),
                    $draft->type,
                    $draft->title,
                    productGid: $draft->shopify_id,
                );
                $draft->tags = TagNormalizer::normalizeFromArray($assigned);
            }

            app(PersistentProductTags::class)->syncFromCurrentTags($draft);
        });

        static::saving(function (NewProductDraft $draft): void {
            $current = is_string($draft->google_product_category)
                ? trim($draft->google_product_category)
                : '';

            if ($current === '') {
                $resolved = CategoryTypeMap::resolve(
                    is_string($draft->product_category) ? $draft->product_category : null,
                    is_string($draft->type) ? $draft->type : null,
                    null
                );

                $google = trim((string) ($resolved['google_product_category'] ?? ''));
                if ($google !== '') {
                    $draft->google_product_category = $google;
                }
            }

            if ($draft->isUnlistedLaunch()) {
                $draft->status = 'unlisted';
                $draft->tags = $draft->tagsForUnlistedLaunch();
            } else {
                $draft->applyDefaultSaleTags();
            }

            app(PersistentProductTags::class)->syncFromCurrentTags($draft);
        });

        static::saved(function (NewProductDraft $draft): void {
            if (! $draft->wasRecentlyCreated && ! $draft->wasChanged('tags')) {
                return;
            }
            app(ProductTagProvenanceService::class)->syncDraft($draft);
        });
    }

    public function getGoogleProductCategoryAttribute($value): ?string
    {
        $current = is_string($value) ? trim($value) : '';
        if ($current !== '') {
            return $current;
        }

        $resolved = CategoryTypeMap::resolve(
            is_string($this->attributes['product_category'] ?? null) ? $this->attributes['product_category'] : null,
            is_string($this->attributes['type'] ?? null) ? $this->attributes['type'] : null,
            null
        );

        $google = trim((string) ($resolved['google_product_category'] ?? ''));

        return $google === '' ? null : $google;
    }

    public function imageUrl(): ?string
    {
        $imageUrl = is_string($this->image_url) ? trim($this->image_url) : '';
        if ($imageUrl !== '') {
            return $imageUrl;
        }

        $imagePath = is_string($this->image_path) ? trim($this->image_path) : '';
        if ($imagePath !== '') {
            if (str_starts_with($imagePath, 'http://') || str_starts_with($imagePath, 'https://')) {
                return $imagePath;
            }

            return Storage::disk('public')->url($imagePath);
        }

        return null;
    }

    public function setImageUrlAttribute(mixed $value): void
    {
        $this->attributes['image_url'] = is_string($value) ? trim($value) : $value;
    }

    public function setImagePathAttribute(mixed $value): void
    {
        $this->attributes['image_path'] = is_string($value) ? trim($value) : $value;
    }

    public function setIsOnSaleAttribute(mixed $value): void
    {
        $this->attributes['is_on_sale'] = self::booleanAttributeValue($value) ? 1 : 0;
    }

    private function tagsForUnlistedLaunch(): ?string
    {
        $blocked = array_merge(
            NewInTagService::TAGS,
            self::DEFAULT_NEW_PRODUCT_TAGS,
            [self::LEGACY_ALL_PRODUCTS_TAG]
        );
        $tags = array_values(array_filter(
            TagNormalizer::parseTokens((string) ($this->tags ?? '')),
            function (string $tag) use ($blocked): bool {
                if (in_array($tag, $blocked, true)) {
                    return false;
                }

                return ! str_ends_with($tag, '-new-in');
            }
        ));

        return TagNormalizer::normalizeFromArray($tags);
    }

    private function applyDefaultSaleTags(): void
    {
        $tags = self::normalizeBundleCollectionTags(
            TagNormalizer::parseTokens((string) ($this->attributes['tags'] ?? ''))
        );
        $tags = array_values(array_filter(
            $tags,
            fn (string $tag): bool => $tag !== self::LEGACY_ALL_PRODUCTS_TAG
        ));
        $isOnSale = self::booleanAttributeValue($this->attributes['is_on_sale'] ?? false)
            || in_array(self::SALE_TAG, $tags, true);

        foreach (self::DEFAULT_NEW_PRODUCT_TAGS as $defaultTag) {
            $tags[] = $defaultTag;
        }

        $typeTag = self::hasBundleOrStackTag($tags)
            ? 'bundles'
            : self::defaultTagForType($this->attributes['type'] ?? null);
        if ($typeTag !== null) {
            $tags = array_values(array_filter(
                $tags,
                fn (string $tag): bool => ! in_array($tag, self::PRODUCT_TYPE_TAGS, true) || $tag === $typeTag
            ));
            $tags[] = $typeTag;
        }

        $tags = app(SaleTagService::class)->apply($tags, $isOnSale, $this->attributes['type'] ?? null);
        if (self::hasBundleOrStackTag($tags)) {
            $tags = TagNormalizer::withoutGenericProductTypeTags($tags);
        }

        $this->attributes['is_on_sale'] = $isOnSale ? 1 : 0;
        $this->attributes['tags'] = TagNormalizer::normalizeFromArray(
            self::normalizeBundleCollectionTags($tags)
        );
    }

    private static function booleanAttributeValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }

        if (is_string($value)) {
            $normalized = trim($value);
            if ($normalized === '') {
                return false;
            }

            return filter_var($normalized, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
        }

        return (bool) $value;
    }

    private static function defaultTagForType(mixed $type): ?string
    {
        $token = TagNormalizer::normalizeToken((string) ($type ?? ''));
        if ($token === null) {
            return null;
        }

        return match ($token) {
            'anklet', 'anklets' => 'anklet',
            'bracelet', 'bracelets' => 'bracelet',
            'bundle', 'bundles', 'stack', 'stacks' => 'bundles',
            'charm', 'charms' => 'charm',
            'earring', 'earrings' => 'earring',
            'necklace', 'necklaces' => 'necklace',
            'ring', 'rings' => 'ring',
            default => str_ends_with($token, 's') && strlen($token) > 3
                ? substr($token, 0, -1)
                : $token,
        };
    }

    /**
     * @param  array<int, string>  $tags
     * @return array<int, string>
     */
    private static function normalizeBundleCollectionTags(array $tags): array
    {
        $tags = TagNormalizer::parseTokens(TagNormalizer::normalizeFromArray($tags));
        if (! self::hasBundleOrStackTag($tags)) {
            return $tags;
        }

        $remove = ['bundle', 'stack', 'stacks'];
        foreach ($tags as $tag) {
            foreach (['-bundles', '-bundle', '-stacks', '-stack'] as $suffix) {
                if (! str_ends_with($tag, $suffix)) {
                    continue;
                }

                $base = substr($tag, 0, -strlen($suffix));
                if ($base !== '') {
                    $remove[] = $base;
                }
            }
        }

        $tags = array_values(array_filter(
            $tags,
            fn (string $tag): bool => ! in_array($tag, array_unique($remove), true)
        ));
        $tags[] = 'bundles';

        return TagNormalizer::parseTokens(TagNormalizer::normalizeFromArray($tags));
    }

    /**
     * @param  array<int, string>  $tags
     */
    public function isBundleOrStack(): bool
    {
        $tags = TagNormalizer::parseTokens((string) ($this->attributes['tags'] ?? ''));
        if (self::hasBundleOrStackTag($tags)) {
            return true;
        }

        $type = TagNormalizer::normalizeToken((string) ($this->type ?? ''));

        return in_array($type, ['bundle', 'bundles', 'stack', 'stacks'], true);
    }

    public function hasConfiguredStackComponents(): bool
    {
        foreach ((array) $this->bundle_product_ids as $productId) {
            if ((int) $productId > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Component product id => quantity per stack. Empty when this draft is not a stack.
     *
     * @return array<int, int>
     */
    public function configuredStackComponentQuantities(): array
    {
        $quantities = [];
        foreach ((array) $this->bundle_component_quantities as $row) {
            $productId = is_array($row) ? (int) ($row['product_id'] ?? 0) : 0;
            if ($productId > 0) {
                $quantities[$productId] = ($quantities[$productId] ?? 0) + max(1, (int) ($row['quantity'] ?? 1));
            }
        }
        $configured = [];
        foreach ((array) $this->bundle_product_ids as $productId) {
            if ((int) $productId > 0) {
                $configured[(int) $productId] = ($configured[(int) $productId] ?? 0) + 1;
            }
        }

        foreach ($configured as $productId => $quantity) {
            $configured[$productId] = max($quantity, $quantities[$productId] ?? 0);
        }

        return $configured;
    }

    /**
     * A stack is a draft with at least one component product.
     * A known Shopify product id matches only that product. Handle and SKU are used
     * only when they do not point at a different product, and only when the match is unique.
     * Blank values are not criteria.
     *
     * @param  array<string, mixed>  $lineItem
     */
    public static function configuredStackMatching(?Variant $variant, array $lineItem = []): ?self
    {
        $shopifyId = trim((string) ($variant?->product?->shopify_id ?? ($lineItem['product_id'] ?? '')));
        $handle = trim((string) ($variant?->product?->handle ?? ($lineItem['handle'] ?? '')));
        $sku = trim((string) ($variant?->sku ?: ($lineItem['sku'] ?? '')));
        if ($shopifyId === '' && $handle === '' && $sku === '') {
            return null;
        }
        if ($shopifyId !== '' && ! str_starts_with($shopifyId, 'gid://shopify/')) {
            $shopifyId = 'gid://shopify/Product/'.$shopifyId;
        }

        if ($shopifyId !== '') {
            $exact = self::configuredStackCandidates('shopify_id', $shopifyId);
            if ($exact->count() > 1) {
                throw new \RuntimeException("Stack identity for Shopify product {$shopifyId} is ambiguous across multiple configured stacks.");
            }
            if ($exact->count() === 1) {
                return $exact->first();
            }
        }

        foreach (['handle' => $handle, 'sku' => $sku] as $column => $value) {
            if ($value === '') {
                continue;
            }
            $matches = self::configuredStackCandidates($column, $value)
                ->filter(function (self $draft) use ($shopifyId): bool {
                    $draftId = trim((string) $draft->shopify_id);

                    return $shopifyId === '' || $draftId === '' || $draftId === $shopifyId;
                })->values();
            if ($matches->count() > 1) {
                throw new \RuntimeException("Stack identity for {$column} {$value} is ambiguous across multiple configured stacks.");
            }
            if ($matches->count() === 1) {
                return $matches->first();
            }
        }

        return null;
    }

    /** @return Collection<int, self> */
    private static function configuredStackCandidates(string $column, string $value): Collection
    {
        return self::query()
            ->where($column, $value)
            ->whereNotNull('bundle_product_ids')
            ->get()
            ->filter(fn (self $draft): bool => $draft->hasConfiguredStackComponents())
            ->values();
    }

    /**
     * Shopify product GIDs for custom.stack_components, in the stored component order.
     *
     * @return array<int, string>
     */
    public function stackComponentShopifyGids(): array
    {
        $ids = collect((array) $this->bundle_product_ids)
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $shopifyIds = Product::query()->whereIn('id', $ids->all())->pluck('shopify_id', 'id');
        $gids = [];
        foreach ($ids as $id) {
            $gid = self::productGid((string) ($shopifyIds[$id] ?? ''));
            if ($gid !== null && ! in_array($gid, $gids, true)) {
                $gids[] = $gid;
            }
        }

        return $gids;
    }

    private static function productGid(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (str_starts_with($value, 'gid://shopify/Product/')) {
            return $value;
        }
        if (ctype_digit($value)) {
            return 'gid://shopify/Product/'.$value;
        }

        return null;
    }

    private static function hasBundleOrStackTag(array $tags): bool
    {
        foreach (TagNormalizer::parseTokens(TagNormalizer::normalizeFromArray($tags)) as $tag) {
            if (in_array($tag, ['bundle', 'bundles', 'stack', 'stacks'], true)) {
                return true;
            }

            if (
                str_ends_with($tag, '-bundle')
                || str_ends_with($tag, '-bundles')
                || str_ends_with($tag, '-stack')
                || str_ends_with($tag, '-stacks')
            ) {
                return true;
            }
        }

        return false;
    }

    public function setTitleAttribute(mixed $value): void
    {
        $title = is_string($value) ? trim($value) : $value;

        $this->attributes['title'] = $title;
        $this->attributes['siblings_collection_name'] = self::resolvedSiblingOptionName(
            $title,
            $this->attributes['siblings_collection_name'] ?? null
        );
    }

    public function setSiblingsCollectionNameAttribute(mixed $value): void
    {
        $this->attributes['siblings_collection_name'] = self::resolvedSiblingOptionName(
            $this->attributes['title'] ?? null,
            $value
        );
    }

    public function setSiblingCollectionAttribute(mixed $value): void
    {
        $normalized = trim((string) ($value ?? ''));

        $this->attributes['sibling_collection'] = match (strtolower($normalized)) {
            '' => null,
            'no sibling collection', strtolower(self::NO_SIBLING_COLLECTION) => self::NO_SIBLING_COLLECTION,
            default => $normalized,
        };
    }

    public function getSeoDeindexAttribute(): bool
    {
        $payload = is_array($this->payload) ? $this->payload : [];
        $value = $payload[HeaderStore::SEO_DEINDEX] ?? null;

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function setSeoDeindexAttribute(mixed $value): void
    {
        $payload = is_array($this->payload) ? $this->payload : [];

        if ($value === null || $value === '') {
            unset($payload[HeaderStore::SEO_DEINDEX]);
        } else {
            $payload[HeaderStore::SEO_DEINDEX] = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        }

        $this->attributes['payload'] = $payload;
    }

    private static function resolvedSiblingOptionName(mixed $title, mixed $fallback = null): ?string
    {
        $normalizedTitle = is_string($title) ? trim($title) : trim((string) ($title ?? ''));
        if ($normalizedTitle !== '') {
            return $normalizedTitle;
        }

        $normalizedFallback = is_string($fallback) ? trim($fallback) : trim((string) ($fallback ?? ''));

        return $normalizedFallback !== '' ? $normalizedFallback : null;
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(NewProductDraftApproval::class);
    }

    public function product(): HasOne
    {
        return $this->hasOne(Product::class, 'handle', 'handle');
    }

    public function styleProfiles(): HasMany
    {
        return $this->hasMany(StyleProfile::class, 'handle', 'handle');
    }

    public function editingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'editing_user_id');
    }

    public function deletionRequests(): MorphMany
    {
        return $this->morphMany(DeletionRequest::class, 'deletable');
    }

    public function approvalsForCurrentVersion(): HasMany
    {
        return $this->approvals()->where('approval_version', $this->approval_version);
    }

    public function approvalsForCurrentVersionCount(): int
    {
        return $this->approvalsForCurrentVersion()
            ->distinct('user_id')
            ->count('user_id');
    }

    public function isUnlistedLaunch(): bool
    {
        return (bool) $this->unlisted_launch;
    }

    public function isApprovedByTwo(): bool
    {
        return $this->approvalsForCurrentVersionCount() >= 2;
    }

    public function isPendingApproval(): bool
    {
        if (filled(trim((string) ($this->handle ?? '')))) {
            $product = null;

            $shopifyId = trim((string) ($this->shopify_id ?? ''));
            if ($shopifyId !== '') {
                $product = Product::query()
                    ->where('shopify_id', $shopifyId)
                    ->first();
            }

            if (! $product instanceof Product) {
                $handle = trim((string) ($this->handle ?? ''));
                if ($handle === '') {
                    return false;
                }

                $product = Product::query()
                    ->where('handle', $handle)
                    ->first();
            }

            if (! $product instanceof Product) {
                return false;
            }

            return $product->partialApprovalRequests()
                ->where('approval_version', $product->approval_version)
                ->where('status', ProductPartialApprovalRequest::STATUS_PENDING)
                ->exists();
        }

        $count = $this->approvalsForCurrentVersionCount();

        return $count > 0 && $count < 2;
    }

    public static function supportsShopifySyncWarningsColumn(): bool
    {
        if (self::$supportsShopifySyncWarningsColumnCache !== null) {
            return self::$supportsShopifySyncWarningsColumnCache;
        }

        return self::$supportsShopifySyncWarningsColumnCache = Schema::hasColumn(
            (new static)->getTable(),
            'shopify_sync_warnings'
        );
    }

    public function shopifySyncWarningCount(): int
    {
        return count($this->shopifySyncWarnings());
    }

    public function isBlockedFromShopifyMissing(): bool
    {
        return (bool) ($this->shopify_missing_sync_blocked ?? false);
    }

    public function isActivelyEditedByAnotherUser(?int $userId, int $ttlMinutes = 15): bool
    {
        $this->clearExpiredEditLock($ttlMinutes);

        $editingUserId = (int) ($this->editing_user_id ?? 0);
        if ($editingUserId <= 0) {
            return false;
        }

        if ($userId !== null && $editingUserId === $userId) {
            return false;
        }

        return $this->editing_expires_at !== null && $this->editing_expires_at->isFuture();
    }

    public function acquireEditLock(int $userId, int $ttlMinutes = 15): bool
    {
        return (bool) static::query()
            ->whereKey($this->getKey())
            ->where(function ($query) use ($userId): void {
                $query->whereNull('editing_user_id')
                    ->orWhere('editing_user_id', $userId)
                    ->orWhereNull('editing_expires_at')
                    ->orWhere('editing_expires_at', '<=', now());
            })
            ->update([
                'editing_user_id' => $userId,
                'editing_started_at' => $this->editing_user_id === $userId && $this->editing_started_at
                    ? $this->editing_started_at
                    : now(),
                'editing_expires_at' => now()->addMinutes($ttlMinutes),
                'updated_at' => $this->updated_at,
            ]) > 0;
    }

    public function refreshEditLock(int $userId, int $ttlMinutes = 15): bool
    {
        return (bool) static::query()
            ->whereKey($this->getKey())
            ->where('editing_user_id', $userId)
            ->update([
                'editing_expires_at' => now()->addMinutes($ttlMinutes),
                'updated_at' => $this->updated_at,
            ]) > 0;
    }

    public function releaseEditLock(?int $userId = null): bool
    {
        $query = static::query()->whereKey($this->getKey());
        if ($userId !== null) {
            $query->where('editing_user_id', $userId);
        }

        return (bool) $query->update([
            'editing_user_id' => null,
            'editing_started_at' => null,
            'editing_expires_at' => null,
            'updated_at' => $this->updated_at,
        ]) > 0;
    }

    public function clearExpiredEditLock(int $ttlMinutes = 15): void
    {
        $expiresAt = $this->editing_expires_at;
        if ($this->editing_user_id === null) {
            return;
        }

        if ($expiresAt !== null && $expiresAt->isFuture()) {
            return;
        }

        $this->releaseEditLock();
        $this->refresh();
    }

    /**
     * @return array<int, array{field:string,label:string,draft_value:string,shopify_value:string}>
     */
    public function hasCsvPriceOverride(string $attribute): bool
    {
        return in_array($attribute, (array) ($this->payload['_csv_price_overrides'] ?? []), true);
    }

    public function shopifySyncWarnings(): array
    {
        if (! static::supportsShopifySyncWarningsColumn()) {
            return [];
        }

        $warnings = $this->shopify_sync_warnings;

        if (! is_array($warnings)) {
            return [];
        }

        return array_values(array_filter($warnings, function (mixed $warning): bool {
            $field = is_array($warning) ? trim((string) ($warning['field'] ?? '')) : '';

            return is_array($warning)
                && ! in_array($field, ['image_url', 'image_path', 'batch'], true)
                && is_string($warning['field'] ?? null)
                && is_string($warning['label'] ?? null)
                && array_key_exists('draft_value', $warning)
                && array_key_exists('shopify_value', $warning)
                && ! $this->isImportedNewProductVariantPlaceholderWarning(
                    $field,
                    $warning['shopify_value'] ?? null,
                )
                && (($warning['reason'] ?? null) === 'inactive_complementary' || ! static::shopifySyncWarningValuesMatch(
                    $field,
                    $warning['draft_value'] ?? null,
                    $warning['shopify_value'] ?? null,
                ));
        }));
    }

    private function isImportedNewProductVariantPlaceholderWarning(string $field, mixed $shopifyValue): bool
    {
        if ($this->origin !== static::ORIGIN_DRAFT_TOOL) {
            return false;
        }

        $normalized = trim((string) ($shopifyValue ?? ''));
        if ($normalized === '') {
            return in_array($field, [
                'sku',
                'variant_price',
                'variant_compare_at_price',
                'variant_inventory_qty',
                'variant_weight',
                'variant_weight_unit',
            ], true);
        }

        return in_array($field, [
            'variant_price',
            'variant_compare_at_price',
            'variant_inventory_qty',
            'variant_weight',
        ], true)
            && is_numeric($normalized)
            && (float) $normalized <= 0;
    }

    private static function shopifySyncWarningValuesMatch(string $field, mixed $draftValue, mixed $shopifyValue): bool
    {
        return static::normalizeShopifySyncWarningValue($field, $draftValue)
            === static::normalizeShopifySyncWarningValue($field, $shopifyValue);
    }

    private static function normalizeShopifySyncWarningValue(string $field, mixed $value): string
    {
        $string = trim((string) $value);

        return match ($field) {
            'tags' => TagNormalizer::normalizeForComparison($string),
            'published',
            'seo_deindex',
            'is_on_sale' => static::normalizeBooleanShopifySyncWarningValue($string),
            'status' => strtolower($string),
            default => $string,
        };
    }

    private static function normalizeBooleanShopifySyncWarningValue(string $value): string
    {
        $normalized = strtolower(trim($value));

        return match ($normalized) {
            '1', 'true', 'yes', 'y', 'on' => 'true',
            '0', 'false', 'no', 'n', 'off' => 'false',
            default => $normalized,
        };
    }
}
