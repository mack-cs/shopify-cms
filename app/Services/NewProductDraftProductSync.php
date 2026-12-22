<?php

namespace App\Services;

use App\Models\Import;
use App\Models\Image;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\ShopifyMetafield;
use App\Models\ShopifyRow;
use App\Models\StyleProfile;
use App\Models\Variant;
use Illuminate\Support\Collection;

final class NewProductDraftProductSync
{
    public function __construct(
        private readonly ProductSeoTracker $seoTracker
    ) {}

    public function syncToExistingProduct(
        NewProductDraft $draft,
        bool $ensureApprovalReset = true,
        ?array $attributes = null
    ): bool {
        if (! $draft->handle && ! $draft->shopify_id && ! $draft->sku) {
            return false;
        }

        if ($draft->isBlockedFromShopifyMissing()) {
            return false;
        }

        $product = $this->findExistingProduct($draft);

        if (! $product) {
            return false;
        }

        $this->linkDraftToProduct($draft, $product);

        $initialApprovalVersion = (int) ($product->approval_version ?? 1);
        $attributes = $this->normalizeAttributes($attributes);
        $data = $this->mapDraftToProduct($draft, $attributes);

        if (! empty($data)) {
            $product->fill($data)->save();
        }
        $this->syncVariantFromDraft($product, $draft, $attributes);
        $this->syncImageFromDraft($product, $draft, $attributes);
        $this->syncCostPerItemRow($product, $draft, $attributes);
        $this->syncShopifyRowFieldsFromDraft($product, $draft, $attributes);
        $this->syncShopifyMetafieldFieldsFromDraft($product, $draft, $attributes);

        $product->refresh();
        if ($ensureApprovalReset && (int) ($product->approval_version ?? 1) === $initialApprovalVersion) {
            Product::withoutEvents(function () use ($product): void {
                $product->forceFill([
                    'approval_version' => ((int) ($product->approval_version ?? 1)) + 1,
                ])->save();
            });
        }

        app(Normalizer::class)->recalculateErrorsForProduct($product);

        return true;
    }

    /**
     * @param  Collection<int, NewProductDraft>|null  $drafts
     * @return array{updated:int, created:int, skipped_unapproved:int, skipped_missing_handle:int, skipped_missing_import:int, skipped_blocked:int}
     */
    public function syncApprovedDrafts(?Collection $drafts = null): array
    {
        $updated = 0;
        $created = 0;
        $skippedUnapproved = 0;
        $skippedMissingHandle = 0;
        $skippedMissingImport = 0;
        $skippedBlocked = 0;

        $drafts = $drafts ?? NewProductDraft::query()
            ->where(function ($query): void {
                $query->whereNotNull('handle')
                    ->where('handle', '!=', '')
                    ->orWhere(function ($idQuery): void {
                        $idQuery->whereNotNull('shopify_id')
                            ->where('shopify_id', '!=', '');
                    });
            })
            ->get();

        foreach ($drafts as $draft) {
            if (! $draft instanceof NewProductDraft) {
                continue;
            }

            if ($draft->isBlockedFromShopifyMissing()) {
                $skippedBlocked++;

                continue;
            }

            if (! $draft->handle && ! $draft->shopify_id) {
                $skippedMissingHandle++;

                continue;
            }

            if (! $draft->isApprovedByTwo() && ! $draft->isUnlistedLaunch()) {
                $skippedUnapproved++;

                continue;
            }

            $product = $this->findExistingProduct($draft);

            $data = $this->mapDraftToProduct($draft);

            if ($product) {
                $this->syncToExistingProduct($draft, ensureApprovalReset: false);
                $updated++;

                continue;
            }

            if (! $draft->handle) {
                $skippedMissingHandle++;

                continue;
            }

            $import = Import::where('is_current', true)->first();
            if (! $import) {
                $skippedMissingImport++;

                continue;
            }

            Product::create(array_merge(
                ['import_id' => $import->id, 'handle' => $draft->handle],
                $data
            ));
            $this->syncToExistingProduct($draft, ensureApprovalReset: false);
            $created++;
        }

        return [
            'updated' => $updated,
            'created' => $created,
            'skipped_unapproved' => $skippedUnapproved,
            'skipped_missing_handle' => $skippedMissingHandle,
            'skipped_missing_import' => $skippedMissingImport,
            'skipped_blocked' => $skippedBlocked,
        ];
    }

    private function findExistingProduct(NewProductDraft $draft): ?Product
    {
        $shopifyId = trim((string) ($draft->shopify_id ?? ''));

        if ($shopifyId !== '') {
            $product = Product::query()
                ->where('shopify_id', $shopifyId)
                ->first();

            if ($product) {
                return $product;
            }
        }

        $handle = trim((string) ($draft->handle ?? ''));

        if ($handle !== '') {
            $product = Product::query()
                ->where('handle', $handle)
                ->first();

            if ($product) {
                return $product;
            }
        }

        $sku = trim((string) ($draft->sku ?? ''));

        if ($sku !== '') {
            $product = Product::query()
                ->whereHas('allVariants', fn ($query) => $query->where('sku', $sku))
                ->first();

            if ($product) {
                return $product;
            }
        }

        return $this->findUniqueProductByTitle($draft->title);
    }

    private function linkDraftToProduct(NewProductDraft $draft, Product $product): void
    {
        $draftHandle = trim((string) ($draft->handle ?? ''));
        $draftShopifyId = trim((string) ($draft->shopify_id ?? ''));
        $productHandle = trim((string) ($product->handle ?? ''));
        $productShopifyId = trim((string) ($product->shopify_id ?? ''));

        $updates = [];
        if ($draftHandle === '' && $productHandle !== '') {
            $updates['handle'] = $productHandle;
        }
        if ($draftShopifyId === '' && $productShopifyId !== '') {
            $updates['shopify_id'] = $productShopifyId;
        }

        if ($updates === []) {
            return;
        }

        NewProductDraft::withoutEvents(function () use ($draft, $updates): void {
            $draft->forceFill($updates)->save();
        });
    }

    private function findUniqueProductByTitle(mixed $title): ?Product
    {
        $title = trim((string) ($title ?? ''));
        if ($title === '') {
            return null;
        }

        $matches = Product::query()
            ->where('title', $title)
            ->limit(2)
            ->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapDraftToProduct(NewProductDraft $draft, ?array $attributes = null): array
    {
        $data = [
            'shopify_id' => $draft->shopify_id,
            'title' => $draft->title,
            'body_html' => $draft->body_html,
            'vendor' => $draft->vendor,
            'tags' => app(\App\Services\PersistentProductTags::class)->mergeIntoTags($draft->tags, $draft),
            'additional_tags' => $draft->additional_tags,
            'engraved_options' => $draft->engraved_options,
            'type' => $draft->type,
            'product_category' => $draft->product_category,
            'google_product_category' => $draft->google_product_category,
            'status' => $draft->status,
            'published' => $draft->published,
            'color_string' => $draft->color_string,
            'uvp_short_paragraph' => $draft->uvp_short_paragraph,
            'bead_colour_finish' => $draft->bead_colour_finish,
            'seo_deindex' => $draft->seo_deindex,
            'batch' => $draft->batch,
        ];

        if ($draft->isUnlistedLaunch()) {
            $sku = strtolower(trim((string) ($draft->sku ?? '')));
            $profile = $sku === ''
                ? null
                : StyleProfile::query()
                    ->whereRaw('LOWER(TRIM(sku)) = ?', [$sku])
                    ->orderByDesc('id')
                    ->first();
            $seoTitle = trim((string) ($profile?->draft_seo_title ?? ''));
            $seoDescription = trim((string) ($profile?->draft_seo_description ?? ''));
            if ($seoTitle !== '') {
                $data['seo_title'] = $seoTitle;
            }
            if ($seoDescription !== '') {
                $data['seo_description'] = $seoDescription;
            }
        }

        if ($attributes === null) {
            return array_filter($data, static fn ($value) => $value !== null);
        }

        $selected = [];
        foreach ($attributes as $attribute) {
            if (! array_key_exists($attribute, $data)) {
                continue;
            }

            $selected[$attribute] = $data[$attribute];
        }

        return $selected;
    }

    private function syncVariantFromDraft(Product $product, NewProductDraft $draft, ?array $attributes = null): void
    {
        $variant = Variant::where('product_id', $product->id)->orderBy('id')->first();
        if (! $variant) {
            $this->createVariantFromDraft($product, $draft, $attributes);

            return;
        }

        $updates = [];
        $draftSku = trim((string) ($draft->sku ?? ''));
        if ($draftSku !== '' && (
            $this->shouldSyncDraftAttribute('sku', $attributes, $draftSku)
            || trim((string) ($variant->sku ?? '')) === ''
            || trim((string) ($variant->barcode ?? '')) === ''
        )) {
            $updates['sku'] = $draftSku;
            $updates['barcode'] = $draftSku;
        }
        if ($this->shouldSyncDraftAttribute('variant_price', $attributes, $draft->variant_price)
            || $this->shouldBackfillBlankValue($variant->price, $draft->variant_price)) {
            $updates['price'] = $draft->variant_price;
        }
        if ($this->shouldSyncDraftAttribute('variant_compare_at_price', $attributes, $draft->variant_compare_at_price)
            || $this->shouldBackfillBlankValue($variant->compare_at_price, $draft->variant_compare_at_price)) {
            $updates['compare_at_price'] = $draft->variant_compare_at_price;
        }
        if ($this->shouldSyncDraftAttribute('variant_inventory_qty', $attributes, $draft->variant_inventory_qty)
            || $this->shouldBackfillBlankValue($variant->inventory_qty, $draft->variant_inventory_qty)) {
            $updates['inventory_qty'] = $draft->variant_inventory_qty;
        }
        if ($this->shouldSyncDraftAttribute('variant_weight', $attributes, $draft->variant_weight)
            || $this->shouldBackfillBlankValue($variant->weight, $draft->variant_weight)) {
            $updates['weight'] = $draft->variant_weight;
        }
        if ($this->shouldSyncDraftAttribute('variant_weight_unit', $attributes, $draft->variant_weight_unit)
            || $this->shouldBackfillBlankValue($variant->weight_unit, $draft->variant_weight_unit)) {
            $updates['weight_unit'] = $draft->variant_weight_unit;
        }
        if ($this->shouldSyncDraftAttribute('variant_inventory_policy', $attributes, $draft->variant_inventory_policy)) {
            $updates['inventory_policy'] = $draft->variant_inventory_policy;
        }

        if (
            (array_key_exists('price', $updates) || array_key_exists('compare_at_price', $updates))
            && $variant->sync_state === Variant::SYNC_STATE_CONFLICT
        ) {
            $updates['sync_state'] = Variant::SYNC_STATE_LOCAL_UPDATED;
            $updates['local_dirty'] = true;
        }

        if (! empty($updates)) {
            $variant->update($updates);
        }
    }

    private function createVariantFromDraft(Product $product, NewProductDraft $draft, ?array $attributes = null): void
    {
        $draftSku = trim((string) ($draft->sku ?? ''));
        $hasVariantValue = $draftSku !== ''
            || $draft->variant_price !== null
            || $draft->variant_compare_at_price !== null
            || $draft->variant_inventory_qty !== null
            || $draft->variant_weight !== null
            || trim((string) ($draft->variant_weight_unit ?? '')) !== '';

        if (! $hasVariantValue) {
            return;
        }

        Variant::create([
            'product_id' => $product->id,
            'sync_state' => Variant::SYNC_STATE_LOCAL_NEW,
            'local_dirty' => true,
            'inventory_local_dirty' => true,
            'sku' => $draftSku !== '' ? $draftSku : null,
            'barcode' => $draftSku !== '' ? $draftSku : null,
            'price' => $draft->variant_price,
            'compare_at_price' => $draft->variant_compare_at_price,
            'inventory_qty' => $draft->variant_inventory_qty,
            'inventory_policy' => $draft->variant_inventory_policy,
            'weight' => $draft->variant_weight,
            'weight_unit' => $draft->variant_weight_unit,
            'position' => ((int) $product->allVariants()->max('position')) + 1,
        ]);
    }

    private function syncImageFromDraft(Product $product, NewProductDraft $draft, ?array $attributes = null): void
    {
        $imageUrl = $draft->imageUrl();
        $imagePath = trim((string) ($draft->image_path ?? ''));

        if ($imageUrl === null || trim($imageUrl) === '') {
            return;
        }

        $hasImages = $product->allImages()
            ->whereNotIn('sync_state', [Image::SYNC_STATE_LOCAL_DELETED, Image::SYNC_STATE_REMOTE_DELETED])
            ->exists();

        $imageChanged = $this->shouldSyncDraftAttribute('image_path', $attributes, $draft->image_path)
            || $this->shouldSyncDraftAttribute('image_url', $attributes, $draft->image_url);

        if ($hasImages && ! $imageChanged) {
            return;
        }

        $existing = $product->allImages()
            ->where(function ($query) use ($imageUrl, $imagePath): void {
                $query->where('src', $imageUrl);

                if ($imagePath !== '') {
                    $query->orWhere('image_path', $imagePath);
                }
            })
            ->whereNotIn('sync_state', [Image::SYNC_STATE_LOCAL_DELETED, Image::SYNC_STATE_REMOTE_DELETED])
            ->first();

        if ($existing instanceof Image) {
            return;
        }

        Image::create([
            'product_id' => $product->id,
            'sync_state' => Image::SYNC_STATE_LOCAL_NEW,
            'local_dirty' => true,
            'src' => $imageUrl,
            'image_path' => $imagePath !== '' && ! str_starts_with($imagePath, 'http') ? $imagePath : null,
            'alt_text' => trim((string) ($draft->title ?? '')) ?: $draft->sku,
            'position' => ((int) $product->allImages()->max('position')) + 1,
            'needs_shopify_image_sync' => true,
            'shopify_image_sync_error' => null,
        ]);
    }

    private function syncCostPerItemRow(Product $product, NewProductDraft $draft, ?array $attributes = null): void
    {
        $syncMaterialCost = $this->shouldSyncDraftAttribute('material_cost', $attributes, $draft->material_cost);
        $syncInventory = $this->shouldSyncDraftAttribute('variant_inventory_qty', $attributes, $draft->variant_inventory_qty);
        $syncWeight = $this->shouldSyncDraftAttribute('variant_weight', $attributes, $draft->variant_weight);
        $syncWeightUnit = $this->shouldSyncDraftAttribute('variant_weight_unit', $attributes, $draft->variant_weight_unit);

        if (! $syncMaterialCost && ! $syncInventory && ! $syncWeight && ! $syncWeightUnit) {
            return;
        }

        $row = $this->primaryShopifyRowForDraft($product, $draft);

        if (! $row) {
            return;
        }

        if ($syncMaterialCost) {
            $row->set(HeaderStore::COST_PER_ITEM, (string) $draft->material_cost);
        }
        if ($syncInventory) {
            $row->set(HeaderStore::VARIANT_INVENTORY_QTY, (string) $draft->variant_inventory_qty);
        }
        if ($syncWeight) {
            $row->set(HeaderStore::VARIANT_GRAMS, (string) $draft->variant_weight);
        }
        if ($syncWeightUnit) {
            $row->set(HeaderStore::VARIANT_WEIGHT_UNIT, (string) $draft->variant_weight_unit);
        }
        $row->save();
    }

    private function syncShopifyRowFieldsFromDraft(Product $product, NewProductDraft $draft, ?array $attributes = null): void
    {
        $row = $this->primaryShopifyRowForDraft($product, $draft);

        if (! $row) {
            return;
        }

        $updates = [];

        $draftSku = trim((string) ($draft->sku ?? ''));
        if ($draftSku !== '' && (
            $this->shouldSyncDraftAttribute('sku', $attributes, $draftSku)
            || trim((string) ($row->get(HeaderStore::VARIANT_SKU, '') ?? '')) === ''
            || trim((string) ($row->get(HeaderStore::VARIANT_BARCODE, '') ?? '')) === ''
        )) {
            $updates[HeaderStore::VARIANT_SKU] = $draftSku;
            $updates[HeaderStore::VARIANT_BARCODE] = $draftSku;
        }

        $this->addRowUpdate($updates, HeaderStore::VARIANT_PRICE, $draft->variant_price, 'variant_price', $attributes, $row);
        $this->addRowUpdate($updates, HeaderStore::VARIANT_COMPARE_AT, $draft->variant_compare_at_price, 'variant_compare_at_price', $attributes, $row);
        $this->addRowUpdate($updates, HeaderStore::VARIANT_INVENTORY_QTY, $draft->variant_inventory_qty, 'variant_inventory_qty', $attributes, $row);
        $this->addRowUpdate($updates, HeaderStore::VARIANT_GRAMS, $draft->variant_weight, 'variant_weight', $attributes, $row);
        $this->addRowUpdate($updates, HeaderStore::VARIANT_WEIGHT_UNIT, $draft->variant_weight_unit, 'variant_weight_unit', $attributes, $row);
        $this->addRowUpdate($updates, HeaderStore::MATERIAL_COST, $draft->material_cost, 'material_cost', $attributes, $row);
        $this->addRowUpdate($updates, HeaderStore::JEWELRY_MATERIAL, $draft->jewelry_material, 'jewelry_material', $attributes, $row);
        $this->addRowUpdate($updates, HeaderStore::PRODUCT_MATERIALS, $draft->product_materials, 'product_materials', $attributes, $row);
        $this->addRowUpdate($updates, HeaderStore::MATERIALS_AND_DIMENSIONS, $draft->materials_and_dimensions, 'materials_and_dimensions', $attributes, $row);

        if ($this->shouldSyncDraftAttribute('product_design', $attributes, $draft->product_design)) {
            foreach (HeaderStore::designHeaders() as $designHeader) {
                $updates[$designHeader] = '';
            }

            $resolvedDesignHeader = HeaderStore::designHeaderForTypeAndTags($draft->type, $draft->tags);
            if ($resolvedDesignHeader !== null) {
                $updates[$resolvedDesignHeader] = trim((string) ($draft->product_design ?? ''));
            }
        }

        if ($this->shouldSyncDraftAttribute('metal', $attributes, $draft->metal)) {
            $updates[HeaderStore::PRODUCT_METALS] = trim((string) ($draft->metal ?? ''));
        }
        if ($this->shouldSyncDraftAttribute('colour_style', $attributes, $draft->colour_style)) {
            $updates[HeaderStore::PATTERN_CATEGORY] = trim((string) ($draft->colour_style ?? ''));
        }
        $this->addRowUpdate($updates, HeaderStore::SIZE, $draft->size, 'size', $attributes, $row);
        if ($this->shouldSyncDraftAttribute('title', $attributes, $draft->title)) {
            $updates[HeaderStore::TITLE] = trim((string) ($draft->title ?? ''));
            $updates[HeaderStore::SIBLINGS_COLLECTION_NAME] = trim((string) ($draft->title ?? ''));
        } elseif ($this->shouldSyncDraftAttribute('siblings_collection_name', $attributes, $draft->title)) {
            $updates[HeaderStore::SIBLINGS_COLLECTION_NAME] = trim((string) ($draft->title ?? ''));
        }
        $siblingCollection = $draft->sibling_collection === NewProductDraft::NO_SIBLING_COLLECTION
            ? ''
            : $draft->sibling_collection;
        $this->addRowUpdate($updates, HeaderStore::SIBLING_COLLECTION, $siblingCollection, 'sibling_collection', $attributes, $row);
        $this->addRowUpdate($updates, HeaderStore::UVP_SHORT_PARAGRAPH, $draft->uvp_short_paragraph, 'uvp_short_paragraph', $attributes, $row);
        $this->addRowUpdate($updates, HeaderStore::BEAD_COLOUR_FINISH, $draft->bead_colour_finish, 'bead_colour_finish', $attributes, $row);
        $this->addRowUpdate($updates, HeaderStore::COMPLEMENTARY_PRODUCTS, $draft->complementary_products, 'complementary_products', $attributes, $row);
        foreach ($this->defaultExtraShopifyPayload() as $header => $value) {
            if ($this->shouldBackfillBlankValue($row->get($header, null), $value)) {
                $updates[$header] = $value;
            }
        }
        if ($this->shouldSyncDraftAttribute('seo_deindex', $attributes, $draft->seo_deindex)) {
            $updates[HeaderStore::SEO_DEINDEX] = $draft->seo_deindex ? 'true' : 'false';
        }

        if ($this->shouldSyncDraftAttribute('payload', $attributes, $draft->payload)) {
            foreach ($this->extraDraftPayloadHeaders($product) as $header) {
                if (! array_key_exists($header, $updates)) {
                    $updates[$header] = '';
                }
            }
            foreach ($this->payloadRowUpdates($draft, $product) as $header => $value) {
                if (! array_key_exists($header, $updates)) {
                    $updates[$header] = $value;
                }
            }
        }

        if (empty($updates)) {
            return;
        }

        $seoDeindexChanged = false;
        if (array_key_exists(HeaderStore::SEO_DEINDEX, $updates)) {
            $currentSeoDeindex = (string) ($row->get(HeaderStore::SEO_DEINDEX, '') ?? '');
            $nextSeoDeindex = (string) ($updates[HeaderStore::SEO_DEINDEX] ?? '');
            $seoDeindexChanged = $currentSeoDeindex !== $nextSeoDeindex;
        }

        foreach ($updates as $header => $value) {
            $row->set($header, $value);
        }

        $row->handle = $product->handle;
        $row->save();

        if ($seoDeindexChanged) {
            $this->seoTracker->markSeoUpdated($product);
        }
    }

    private function syncShopifyMetafieldFieldsFromDraft(Product $product, NewProductDraft $draft, ?array $attributes = null): void
    {
        $this->syncDraftMetafieldSnapshot(
            $product,
            'complementary_products',
            'shopify--discovery--product_recommendation',
            'complementary_products',
            'list.product_reference',
            $draft->complementary_products,
            $attributes
        );

    }

    private function syncDraftMetafieldSnapshot(
        Product $product,
        string $attribute,
        string $namespace,
        string $key,
        string $type,
        mixed $value,
        ?array $attributes = null
    ): void {
        if (! $this->shouldSyncDraftAttribute($attribute, $attributes, $value)) {
            return;
        }

        ShopifyMetafield::query()->updateOrCreate(
            [
                'import_id' => $product->import_id,
                'handle' => $product->handle,
                'namespace' => $namespace,
                'key' => $key,
            ],
            [
                'type' => $type,
                'value' => is_scalar($value) ? trim((string) $value) : '',
            ]
        );
    }

    private function addRowUpdate(
        array &$updates,
        string $header,
        mixed $value,
        string $attribute,
        ?array $attributes = null,
        ?ShopifyRow $row = null
    ): void {
        if (! $this->shouldSyncDraftAttribute($attribute, $attributes, $value)
            && ! $this->shouldBackfillBlankValue($row?->get($header, null), $value)) {
            return;
        }

        $updates[$header] = is_scalar($value) ? (string) $value : '';
    }

    private function shouldBackfillBlankValue(mixed $currentValue, mixed $draftValue): bool
    {
        if ($draftValue === null) {
            return false;
        }

        if (is_string($draftValue) && trim($draftValue) === '') {
            return false;
        }

        if ($currentValue === null) {
            return true;
        }

        return is_string($currentValue) && trim($currentValue) === '';
    }

    private function primaryShopifyRowForDraft(Product $product, NewProductDraft $draft): ?ShopifyRow
    {
        if (!$product->import_id) {
            return null;
        }

        $row = ShopifyRow::query()
            ->where('import_id', $product->import_id)
            ->where('handle', $product->handle)
            ->where('row_type', 'product_primary')
            ->first();

        if ($row instanceof ShopifyRow) {
            return $row;
        }

        $sku = trim((string) ($draft->sku ?? ''));
        if ($sku === '') {
            $sku = trim((string) ($product->allVariants()->orderBy('id')->value('sku') ?? ''));
        }

        if ($sku !== '') {
            $row = ShopifyRow::query()
                ->where('import_id', $product->import_id)
                ->where('row_type', 'product_primary')
                ->get()
                ->first(function (ShopifyRow $candidate) use ($sku): bool {
                    return strcasecmp(
                        trim((string) ($candidate->get(HeaderStore::VARIANT_SKU, '') ?? '')),
                        $sku
                    ) === 0;
                });

            if ($row instanceof ShopifyRow) {
                $row->handle = $product->handle;
                return $row;
            }
        }

        $rowIndex = ((int) ShopifyRow::query()
            ->where('import_id', $product->import_id)
            ->max('row_index')) + 1;

        return new ShopifyRow([
            'import_id' => $product->import_id,
            'row_index' => $rowIndex,
            'handle' => $product->handle,
            'row_type' => 'product_primary',
            'data' => [],
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function extraDraftPayloadHeaders(Product $product): array
    {
        return HeaderStore::extraProductHeadersForDraftWorkflow($product->import?->headers ?? []);
    }

    /**
     * @return array<string, string>
     */
    private function extraDraftPayloadUpdates(NewProductDraft $draft, Product $product): array
    {
        $payload = is_array($draft->payload) ? $draft->payload : [];
        $payload += $this->defaultExtraShopifyPayload();
        $allowed = array_flip($this->payloadAllowedHeaders($product));

        $updates = [];
        foreach ($payload as $header => $value) {
            if (! is_string($header) || ! isset($allowed[$header])) {
                continue;
            }

            if (is_array($value)) {
                $value = implode('; ', array_values(array_filter(array_map(
                    fn (mixed $item): string => trim((string) $item),
                    $value
                ))));
            }

            $updates[$header] = is_scalar($value) ? trim((string) $value) : '';
        }

        return $updates;
    }

    /**
     * @return array<string, string>
     */
    private function defaultExtraShopifyPayload(): array
    {
        return [
            HeaderStore::JEWELRY_TYPE => 'handcrafted-jewellery',
            HeaderStore::TARGET_GENDER => 'Unisex',
            HeaderStore::AGE_GROUP => 'Universal',
            HeaderStore::GOOGLE_SHOPPING_AGE_GROUP => 'adult',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function payloadRowUpdates(NewProductDraft $draft, Product $product): array
    {
        return $this->extraDraftPayloadUpdates($draft, $product);
    }

    /**
     * @return array<int, string>
     */
    private function payloadAllowedHeaders(Product $product): array
    {
        $headers = $product->import?->headers ?? [];
        if (! empty($headers)) {
            return array_values(array_filter(array_map(
                static fn (mixed $header): string => trim((string) $header),
                $headers
            ), static fn (string $header): bool => $header !== ''));
        }

        return HeaderStore::knownHeaders();
    }

    private function shouldSyncDraftAttribute(string $attribute, ?array $attributes, mixed $value): bool
    {
        if ($attributes === null) {
            return $value !== null;
        }

        return in_array($attribute, $attributes, true);
    }

    /**
     * @param  array<int, mixed>|null  $attributes
     * @return array<int, string>|null
     */
    private function normalizeAttributes(?array $attributes): ?array
    {
        if ($attributes === null) {
            return null;
        }

        $normalized = [];
        foreach ($attributes as $attribute) {
            if (! is_string($attribute)) {
                continue;
            }

            $attribute = trim($attribute);
            if ($attribute === '') {
                continue;
            }

            $normalized[$attribute] = $attribute;
        }

        return array_values($normalized);
    }
}
