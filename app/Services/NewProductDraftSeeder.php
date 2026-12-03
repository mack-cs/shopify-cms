<?php

namespace App\Services;

use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\ShopifyCollection;
use App\Models\ShopifyMetafield;
use App\Models\ShopifyRow;

final class NewProductDraftSeeder
{
    /**
     * Draft attributes that can be safely copied into an existing blank product,
     * variant, Shopify row, or mirrored metafield during reconciliation.
     *
     * @var array<int, string>
     */
    private const PRODUCT_BACKFILL_ATTRIBUTES = [
        'title',
        'body_html',
        'vendor',
        'tags',
        'type',
        'product_category',
        'google_product_category',
        'status',
        'published',
        'color_string',
        'uvp_short_paragraph',
        'batch',
        'sku',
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
        'siblings_collection_name',
        'sibling_collection',
        'complementary_products',
        'bead_colour_finish',
        'seo_deindex',
        'payload',
    ];

    /** @var array<int, string> */
    private const PRODUCT_MODEL_BACKFILL_ATTRIBUTES = [
        'title',
        'body_html',
        'vendor',
        'tags',
        'type',
        'product_category',
        'google_product_category',
        'status',
        'published',
        'color_string',
        'uvp_short_paragraph',
        'seo_deindex',
        'batch',
    ];

    /** @var array<string, int>|null */
    private ?array $productReferenceMap = null;

    public function __construct(
        private readonly NewProductDraftProductSync $productSync
    ) {}

    /**
     * @return array{created:int, updated:int, skipped:int}
     */
    public function seedMissingFromProducts(int $importId, ?int $userId = null): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        Product::query()
            ->where('import_id', $importId)
            ->whereNotNull('handle')
            ->where('handle', '!=', '')
            ->orderBy('id')
            ->chunkById(200, function ($products) use (&$created, &$updated, &$skipped, $userId): void {
                foreach ($products as $product) {
                    $data = $this->draftDataFromProduct($product, $userId);

                    $draft = $this->resolveExistingDraftForProduct($product);

                    if (! $draft) {
                        NewProductDraft::create($data);
                        $created++;

                        continue;
                    }

                    $productBackfills = $this->productBackfillsFromDraft($draft, $data);
                    $changes = $this->reconcileDraftWithImportedData($draft, $data);

                    if (! empty($changes)) {
                        $draft->fill($changes)->save();
                    }

                    $draft = $draft->fresh() ?? $draft;
                    $productModelBackfilled = $this->backfillBlankProductModelFields($product, $draft);

                    if (! empty($productBackfills)) {
                        $this->productSync->syncToExistingProduct(
                            $draft,
                            ensureApprovalReset: false,
                            attributes: $productBackfills
                        );
                    }

                    if (! empty($changes) || $productModelBackfilled || ! empty($productBackfills)) {
                        $updated++;
                    } else {
                        $skipped++;
                    }
                }
            });

        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
        ];
    }

    public function openForProduct(Product $product, ?int $userId = null): NewProductDraft
    {
        return $this->resolveExistingDraftForProduct($product)
            ?? NewProductDraft::create($this->draftDataFromProduct($product, $userId));
    }

    public function upsertFromProduct(Product $product, ?int $userId = null): NewProductDraft
    {
        $data = $this->draftDataFromProduct($product, $userId);

        $draft = $this->resolveExistingDraftForProduct($product);

        if (! $draft) {
            return NewProductDraft::create($data);
        }

        $productBackfills = $this->productBackfillsFromDraft($draft, $data);
        $changes = $this->reconcileDraftWithImportedData($draft, $data);

        if (! empty($changes)) {
            $draft->fill($changes)->save();
        }

        $draft = $draft->fresh() ?? $draft;
        $this->backfillBlankProductModelFields($product, $draft);

        if (! empty($productBackfills)) {
            $this->productSync->syncToExistingProduct(
                $draft,
                ensureApprovalReset: false,
                attributes: $productBackfills
            );
        }

        return $draft->fresh() ?? $draft;
    }

    private function resolveExistingDraftForProduct(Product $product): ?NewProductDraft
    {
        $handle = trim((string) ($product->handle ?? ''));
        if ($handle !== '') {
            $draft = NewProductDraft::query()
                ->where('handle', $handle)
                ->first();

            if ($draft instanceof NewProductDraft) {
                return $draft;
            }
        }

        $shopifyId = trim((string) ($product->shopify_id ?? ''));
        if ($shopifyId !== '') {
            $draft = NewProductDraft::query()
                ->where('shopify_id', $shopifyId)
                ->first();

            if ($draft instanceof NewProductDraft) {
                return $draft;
            }
        }

        $sku = trim((string) ($product->allVariants()->orderBy('id')->value('sku') ?? ''));
        if ($sku !== '') {
            $draft = NewProductDraft::query()
                ->where('sku', $sku)
                ->first();

            if ($draft instanceof NewProductDraft) {
                return $draft;
            }
        }

        $title = trim((string) ($product->title ?? ''));
        if ($title === '') {
            return null;
        }

        $drafts = NewProductDraft::query()
            ->where('title', $title)
            ->limit(2)
            ->get();

        return $drafts->count() === 1 ? $drafts->first() : null;
    }

    private function isEmptyValue(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            return trim($value) === '';
        }

        if (is_array($value)) {
            return empty($value);
        }

        return false;
    }

    /**
     * Return draft fields whose corresponding imported Shopify value is blank.
     * Populated Shopify values remain in the normal comparison/warning flow.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function productBackfillsFromDraft(NewProductDraft $draft, array $data): array
    {
        $backfills = [];

        foreach (self::PRODUCT_BACKFILL_ATTRIBUTES as $attribute) {
            if (! array_key_exists($attribute, $data)) {
                continue;
            }

            $incomingValue = $this->normalizeStoredIncomingValue($attribute, $data[$attribute]);
            $draftValue = $draft->getAttribute($attribute);

            if ($this->isEmptyValue($draftValue)) {
                continue;
            }

            if (! $this->isEmptyValue($incomingValue)
                && ! $this->isImportedNewProductPlaceholder($draft, $attribute, $incomingValue)) {
                continue;
            }

            $backfills[] = $attribute;
        }

        return $backfills;
    }

    /**
     * Fill the actual Product columns independently from row/metafield fallbacks.
     * This is important for fields such as UVP, whose imported row value may be
     * available even while the Product column shown in the CMS is still blank.
     */
    private function backfillBlankProductModelFields(Product $product, NewProductDraft $draft): bool
    {
        $updates = [];

        foreach (self::PRODUCT_MODEL_BACKFILL_ATTRIBUTES as $attribute) {
            $productValue = $product->getAttribute($attribute);
            $draftValue = $draft->getAttribute($attribute);

            if (! $this->isEmptyValue($productValue) || $this->isEmptyValue($draftValue)) {
                continue;
            }

            $updates[$attribute] = $draftValue;
        }

        if ($updates === []) {
            return false;
        }

        $product->fill($updates)->save();

        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function reconcileDraftWithImportedData(NewProductDraft $draft, array $data): array
    {
        $changes = [];
        $warnings = [];
        $supportsWarnings = NewProductDraft::supportsShopifySyncWarningsColumn();

        $identityFields = ['handle', 'shopify_id'];
        $skipFields = ['created_by'];
        $nonWarningFields = ['origin', 'payload', 'image_url', 'image_path', 'batch'];

        $styleEdit = StyleEditSelection::enabled() ? data_get($draft->payload, StyleEditSelection::KEY) : null;
        if (is_array($styleEdit)) {
            $desired = StyleEditSelection::looks($draft->tags);
            $remote = StyleEditSelection::looks($data['tags'] ?? null);
            if ($desired === ($styleEdit['baseline'] ?? $desired) && empty($styleEdit['pending']) && ! isset($styleEdit['attempt'])) {
                $changes['tags'] = app(StyleEditSelection::class)->apply($draft->tags ?? ($data['tags'] ?? null), $remote);
                if ($changes['tags'] === $draft->tags) {
                    unset($changes['tags']);
                }
                if ($remote !== $desired) {
                    $styleEdit['baseline'] = $remote;
                    $styleEdit['none'] = false;
                    $changes['payload'] = array_replace($draft->payload ?? [], [StyleEditSelection::KEY => $styleEdit]);
                }
            }
            // Keep the saved classification and retry evidence through inbound mirroring.
            unset($data['tags'], $data['payload']);
        }

        foreach ($data as $key => $incomingValue) {
            if ($draft->hasCsvPriceOverride($key)) {
                continue;
            }

            if (in_array($key, $skipFields, true)) {
                continue;
            }

            $incomingValue = $this->normalizeStoredIncomingValue($key, $incomingValue);
            $currentValue = $draft->getAttribute($key);

            if ($key === 'variant_compare_at_price' && $this->draftCompareAtIsCalculated($draft)) {
                continue;
            }

            if (in_array($key, $identityFields, true)) {
                if (! $this->valuesMatch($key, $currentValue, $incomingValue)) {
                    $changes[$key] = $incomingValue;
                }

                continue;
            }

            if ($this->isEmptyValue($incomingValue)) {
                continue;
            }

            if ($key === 'status') {
                $normalizedIncomingStatus = strtolower(trim((string) $incomingValue));

                if ($normalizedIncomingStatus !== '' && $normalizedIncomingStatus !== 'draft') {
                    if (! $this->valuesMatch($key, $currentValue, $incomingValue)
                        || $this->shouldStoreNormalizedMatchingValue($key, $currentValue, $incomingValue)) {
                        $changes[$key] = $incomingValue;
                    }

                    continue;
                }
            }

            if ($this->isEmptyValue($currentValue)) {
                $changes[$key] = $incomingValue;

                continue;
            }

            if (in_array($key, $nonWarningFields, true)) {
                continue;
            }

            if ($this->valuesMatch($key, $currentValue, $incomingValue)) {
                if ($this->shouldStoreNormalizedMatchingValue($key, $currentValue, $incomingValue)) {
                    $changes[$key] = $incomingValue;
                }

                continue;
            }

            if ($this->isImportedNewProductPlaceholder($draft, $key, $incomingValue)) {
                continue;
            }

            if ($supportsWarnings) {
                $warnings[] = $this->warningPayload($key, $currentValue, $incomingValue);
            }
        }

        $existingWarnings = $supportsWarnings ? $draft->shopifySyncWarnings() : [];
        if ($supportsWarnings && $existingWarnings !== $warnings) {
            $changes['shopify_sync_warnings'] = empty($warnings) ? null : $warnings;
        }

        return $changes;
    }

    private function draftCompareAtIsCalculated(NewProductDraft $draft): bool
    {
        foreach ((array) $draft->bundle_product_ids as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                return true;
            }
        }

        return false;
    }

    private function isImportedNewProductPlaceholder(
        NewProductDraft $draft,
        string $field,
        mixed $incomingValue
    ): bool {
        if ($draft->origin !== NewProductDraft::ORIGIN_DRAFT_TOOL) {
            return false;
        }

        $normalized = trim((string) ($incomingValue ?? ''));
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

    /**
     * @param  array<int, array{0:string,1:string}>  $metafieldLookups
     */
    private function valueFromRowOrMetafield(
        Product $product,
        ?ShopifyRow $row,
        string $header,
        array $metafieldLookups = []
    ): ?string {
        $rowValue = $row?->get($header, null);
        if (is_string($rowValue) && trim($rowValue) !== '') {
            return trim($rowValue);
        }

        foreach ($metafieldLookups as [$namespace, $key]) {
            $value = ShopifyMetafield::query()
                ->where('import_id', $product->import_id)
                ->where('handle', $product->handle)
                ->where('namespace', $namespace)
                ->where('key', $key)
                ->value('value');

            $trimmed = is_string($value) ? trim($value) : '';
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function draftDataFromProduct(Product $product, ?int $userId = null): array
    {
        $imageUrl = $product->images()
            ->orderBy('position')
            ->value('src');

        $row = ShopifyRow::query()
            ->where('import_id', $product->import_id)
            ->where('handle', $product->handle)
            ->where('row_type', 'product_primary')
            ->first();

        $data = [
            'handle' => $product->handle,
            'shopify_id' => $product->shopify_id,
            'title' => $product->title,
            'body_html' => $product->body_html,
            'vendor' => $product->vendor,
            'tags' => $product->tags,
            'is_on_sale' => in_array('sale', TagNormalizer::parseTokens((string) ($product->tags ?? '')), true),
            'type' => $product->type,
            'published' => $product->published,
            'product_category' => $product->product_category,
            'google_product_category' => $product->google_product_category,
            'status' => $product->status,
            'color_string' => $product->color_string,
            'uvp_short_paragraph' => $product->uvp_short_paragraph,
            'batch' => $product->batch,
            'image_url' => $imageUrl,
            'origin' => NewProductDraft::ORIGIN_SHOPIFY_SEED,
            'created_by' => $userId,
            'payload' => $this->extraPayloadFromRow($product, $row),
        ];

        if ($row) {
            $data['material_cost'] = $row->get(HeaderStore::MATERIAL_COST, null);
        }
        $data['jewelry_material'] = $this->valueFromRowOrMetafield($product, $row, HeaderStore::JEWELRY_MATERIAL, [
            ['shopify', 'jewelry-material'],
        ]);
        $data['product_materials'] = $this->valueFromRowOrMetafield($product, $row, HeaderStore::PRODUCT_MATERIALS, [
            ['custom', 'product_materials'],
        ]);
        $data['materials_and_dimensions'] = $this->valueFromRowOrMetafield($product, $row, HeaderStore::MATERIALS_AND_DIMENSIONS, [
            ['custom', 'materials_and_dimensions'],
        ]);
        $data['product_design'] = $this->designValueFromRowOrMetafield($product, $row);
        $data['metal'] = $this->valueFromRowOrMetafield($product, $row, HeaderStore::PRODUCT_METALS, [
            ['custom', 'product_metals'],
        ]);
        $data['colour_style'] = $this->valueFromRowOrMetafield($product, $row, HeaderStore::PATTERN_CATEGORY, [
            ['custom', 'pattern_category'],
        ]);
        $data['size'] = $this->valueFromRowOrMetafield($product, $row, HeaderStore::SIZE, [
            ['custom', 'size'],
        ]);
        $data['siblings_collection_name'] = trim((string) ($product->title ?? '')) !== ''
            ? trim((string) $product->title)
            : $this->valueFromRowOrMetafield($product, $row, HeaderStore::SIBLINGS_COLLECTION_NAME, [
                ['stiletto', 'sibling_option_name'],
            ]);
        $data['sibling_collection'] = $this->resolvedSiblingCollectionValue($product, $row);
        if ($data['uvp_short_paragraph'] === null || trim((string) $data['uvp_short_paragraph']) === '') {
            $data['uvp_short_paragraph'] = $this->valueFromRowOrMetafield($product, $row, HeaderStore::UVP_SHORT_PARAGRAPH, [
                ['custom', 'uvp_short_paragraph'],
            ]);
        }
        $data['bead_colour_finish'] = $this->valueFromRowOrMetafield($product, $row, HeaderStore::BEAD_COLOUR_FINISH, [
            ['stiletto', 'bead_colour_finish'],
        ]);
        $data['complementary_products'] = $this->complementaryValueFromMetafieldOrRow($product, $row);

        $variant = $product->variants()
            ->orderBy('id')
            ->first();

        $sku = trim((string) ($variant?->sku ?? ''));
        if ($sku !== '') {
            $data['sku'] = $sku;
        }
        if ($variant?->price !== null) {
            $data['variant_price'] = $variant->price;
        }
        if ($variant?->compare_at_price !== null) {
            $data['variant_compare_at_price'] = $variant->compare_at_price;
        }
        $data['variant_inventory_qty'] = $variant?->inventory_tracked === false
            ? null
            : ($variant?->inventory_qty !== null ? (int) $variant->inventory_qty : null);
        if ($variant?->weight !== null) {
            $data['variant_weight'] = $variant->weight;
        }
        if (filled($variant?->weight_unit)) {
            $data['variant_weight_unit'] = $variant->weight_unit;
        }

        return $data;
    }

    private function resolvedSiblingCollectionValue(Product $product, ?ShopifyRow $row): ?string
    {
        $value = $this->valueFromRowOrMetafield($product, $row, HeaderStore::SIBLING_COLLECTION, [
            ['stiletto', 'sibling_collection'],
        ]);

        $trimmed = is_string($value) ? trim($value) : '';
        if ($trimmed === '') {
            return null;
        }

        if (! str_starts_with($trimmed, 'gid://shopify/Collection/')) {
            return $trimmed;
        }

        $collection = ShopifyCollection::query()
            ->where('shopify_id', $trimmed)
            ->first(['title', 'handle']);

        $title = trim((string) ($collection?->title ?? ''));
        if ($title !== '') {
            return $title;
        }

        $handle = trim((string) ($collection?->handle ?? ''));

        return $handle !== '' ? $handle : $trimmed;
    }

    private function complementaryValueFromMetafieldOrRow(Product $product, ?ShopifyRow $row): ?string
    {
        $metafieldValue = ShopifyMetafield::query()
            ->where('import_id', $product->import_id)
            ->where('handle', $product->handle)
            ->where('namespace', 'shopify--discovery--product_recommendation')
            ->where('key', 'complementary_products')
            ->value('value');

        $metafieldTrimmed = is_string($metafieldValue) ? trim($metafieldValue) : '';
        if ($metafieldTrimmed !== '') {
            return $metafieldTrimmed;
        }

        $rowValue = $row?->get(HeaderStore::COMPLEMENTARY_PRODUCTS, null);
        $rowTrimmed = is_string($rowValue) ? trim($rowValue) : '';

        return $rowTrimmed !== '' ? $rowTrimmed : null;
    }

    private function designValueFromRowOrMetafield(Product $product, ?ShopifyRow $row): ?string
    {
        $resolvedHeader = HeaderStore::designHeaderForTypeAndTags($product->type, $product->tags);
        $headers = $resolvedHeader !== null
            ? array_values(array_unique(array_merge([$resolvedHeader], HeaderStore::designHeaders())))
            : HeaderStore::designHeaders();

        foreach ($headers as $header) {
            $value = $this->valueFromRowOrMetafield(
                $product,
                $row,
                $header,
                $this->designMetafieldLookups($header)
            );

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return array<int, array{0:string,1:string}>
     */
    private function designMetafieldLookups(string $header): array
    {
        return match ($header) {
            HeaderStore::BRACELET_DESIGN => [['shopify', 'bracelet-design']],
            HeaderStore::NECKLACE_DESIGN => [['shopify', 'necklace-design']],
            HeaderStore::EARRING_DESIGN => [['shopify', 'earring-design']],
            default => [],
        };
    }

    /**
     * @return array<string, string>|null
     */
    private function extraPayloadFromRow(Product $product, ?ShopifyRow $row): ?array
    {
        if (! $row) {
            return null;
        }

        $payload = [];
        foreach (HeaderStore::extraProductHeadersForDraftWorkflow($product->import?->headers ?? []) as $header) {
            $value = $row->get($header, null);
            if (! is_string($value)) {
                continue;
            }

            $trimmed = trim($value);
            if ($trimmed === '') {
                continue;
            }

            $payload[$header] = $trimmed;
        }

        return $payload === [] ? null : $payload;
    }

    /**
     * @return array{field:string,label:string,draft_value:string,shopify_value:string}
     */
    private function warningPayload(string $field, mixed $draftValue, mixed $shopifyValue): array
    {
        return [
            'field' => $field,
            'label' => $this->warningLabel($field),
            'draft_value' => $this->stringifyDisplayValue($field, $draftValue),
            'shopify_value' => $this->stringifyDisplayValue($field, $shopifyValue),
            ...($field === 'complementary_products' && $this->hasInactiveComplementaryProducts(array_merge(
                $this->normalizedComplementaryReferenceSet($draftValue), $this->normalizedComplementaryReferenceSet($shopifyValue),
            )) ? ['reason' => 'inactive_complementary'] : []),
        ];
    }

    private function warningLabel(string $field): string
    {
        return match ($field) {
            'body_html' => 'Description',
            'product_category' => 'Product category',
            'google_product_category' => 'Google product category',
            'color_string' => 'Colors',
            'variant_price' => 'Price',
            'variant_compare_at_price' => 'Compare-at price',
            'variant_inventory_qty' => 'Inventory',
            'variant_weight' => 'Weight',
            'variant_weight_unit' => 'Weight unit',
            'material_cost' => 'Material cost',
            'jewelry_material' => 'Jewelry material',
            'product_materials' => 'Product materials',
            'materials_and_dimensions' => 'Materials and dimensions',
            'product_design' => 'Product design',
            'metal' => 'Metal',
            'colour_style' => 'Color Style',
            'siblings_collection_name' => 'Siblings collection name',
            'uvp_short_paragraph' => 'UVP short paragraph',
            'bead_colour_finish' => 'Bead Colour Finish',
            'complementary_products' => 'Complementary products',
            default => ucwords(str_replace('_', ' ', $field)),
        };
    }

    private function valuesMatch(string $field, mixed $left, mixed $right): bool
    {
        if ($field === 'complementary_products') {
            return $this->complementaryProductsMatch($left, $right);
        }

        if (is_array($left) || is_array($right)) {
            return $this->normalizeArrayValue($left) === $this->normalizeArrayValue($right);
        }

        return $this->normalizeComparableValue($field, $left) === $this->normalizeComparableValue($field, $right);
    }

    /**
     * @return array<int|string, mixed>|null
     */
    private function normalizeArrayValue(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        ksort($value);

        return array_map(function (mixed $item): mixed {
            if (is_array($item)) {
                return $this->normalizeArrayValue($item);
            }

            return is_string($item) ? trim($item) : $item;
        }, $value);
    }

    private function stringifyValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            $normalized = $this->normalizeArrayValue($value);

            return $normalized === null ? '' : (json_encode($normalized) ?: '');
        }

        return trim((string) $value);
    }

    private function normalizeComparableValue(string $field, mixed $value): string
    {
        $string = $this->stringifyValue($value);

        return match ($field) {
            'body_html' => $this->normalizeRichTextForComparison($string),
            'uvp_short_paragraph' => $this->normalizeRichTextForComparison($string),
            'tags' => TagNormalizer::normalizeForComparison($string),
            'product_category' => strtolower($this->normalizeCategoryDisplayValue($string)),
            'sibling_collection' => strtolower($this->normalizeSiblingCollectionDisplayValue($string)),
            'variant_price',
            'variant_compare_at_price',
            'material_cost' => $this->normalizeDecimalComparableValue($string, 2),
            'variant_inventory_qty' => $this->normalizeIntegerComparableValue($string),
            'variant_weight' => $this->normalizeDecimalComparableValue($string, 3),
            'variant_weight_unit' => strtolower($string),
            'published',
            'seo_deindex',
            'is_on_sale' => $this->normalizeBooleanComparableValue($string),
            'status' => $this->normalizeStatusComparableValue($string),
            default => $string,
        };
    }

    private function normalizeStoredIncomingValue(string $field, mixed $value): mixed
    {
        return match ($field) {
            'published',
            'seo_deindex' => $this->normalizeBooleanComparableValue($this->stringifyValue($value)),
            'status' => $this->normalizeStatusComparableValue($this->stringifyValue($value)),
            default => $value,
        };
    }

    private function normalizeBooleanComparableValue(string $value): string
    {
        $normalized = strtolower(trim($value));

        return match ($normalized) {
            '1', 'true', 'yes', 'y', 'on' => 'true',
            '0', 'false', 'no', 'n', 'off' => 'false',
            default => $normalized,
        };
    }

    private function normalizeStatusComparableValue(string $value): string
    {
        return strtolower(trim($value));
    }

    private function shouldStoreNormalizedMatchingValue(string $field, mixed $currentValue, mixed $incomingValue): bool
    {
        if (! in_array($field, ['published', 'seo_deindex', 'status'], true)) {
            return false;
        }

        return $this->stringifyValue($currentValue) !== $this->stringifyValue($incomingValue);
    }

    private function normalizeDecimalComparableValue(string $value, int $precision): string
    {
        $normalized = str_replace(' ', '', trim($value));
        if ($normalized === '') {
            return '';
        }

        if (str_contains($normalized, ',') && ! str_contains($normalized, '.')) {
            $normalized = str_replace(',', '.', $normalized);
        } else {
            $normalized = str_replace(',', '', $normalized);
        }

        return is_numeric($normalized)
            ? number_format((float) $normalized, $precision, '.', '')
            : trim($value);
    }

    private function normalizeIntegerComparableValue(string $value): string
    {
        $normalized = trim($value);
        if ($normalized === '') {
            return '';
        }

        return is_numeric($normalized)
            ? (string) (int) $normalized
            : $normalized;
    }

    private function stringifyDisplayValue(string $field, mixed $value): string
    {
        $string = $this->stringifyValue($value);

        return match ($field) {
            'product_category' => $this->normalizeCategoryDisplayValue($string),
            'sibling_collection' => $this->normalizeSiblingCollectionDisplayValue($string),
            'complementary_products' => $this->normalizeComplementaryProductsDisplayValue($value),
            'published',
            'seo_deindex',
            'is_on_sale' => $this->normalizeBooleanComparableValue($string),
            'status' => $this->normalizeStatusComparableValue($string),
            default => $string,
        };
    }

    private function normalizeComplementaryProductsDisplayValue(mixed $value): string
    {
        $tokens = $this->parseComplementaryReferenceTokens($value);
        if ($tokens === []) {
            return '';
        }

        $productIds = [];
        foreach ($tokens as $token) {
            $productId = $this->resolveProductIdFromReferenceToken($token);
            if ($productId !== null) {
                $productIds[] = $productId;
            }
        }

        $titlesById = Product::query()
            ->whereKey(array_values(array_unique($productIds)))
            ->pluck('title', 'id')
            ->all();

        $display = [];
        foreach ($tokens as $token) {
            $productId = $this->resolveProductIdFromReferenceToken($token);
            if ($productId !== null) {
                $title = trim((string) ($titlesById[$productId] ?? ''));
                if ($title !== '') {
                    $display[] = $title;

                    continue;
                }
            }

            $normalized = trim((string) $token);
            if ($normalized !== '') {
                $display[] = $normalized;
            }
        }

        return implode('; ', array_values(array_unique($display)));
    }

    private function normalizeCategoryDisplayValue(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        return trim((string) (CategoryTypeMap::categoryLabelForValue($trimmed) ?? $trimmed));
    }

    private function normalizeSiblingCollectionDisplayValue(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        if (! str_starts_with($trimmed, 'gid://shopify/Collection/')) {
            return $trimmed;
        }

        $collection = ShopifyCollection::query()
            ->where('shopify_id', $trimmed)
            ->first(['title', 'handle']);

        $title = trim((string) ($collection?->title ?? ''));
        if ($title !== '') {
            return $title;
        }

        $handle = trim((string) ($collection?->handle ?? ''));

        return $handle !== '' ? $handle : $trimmed;
    }

    private function normalizeRichTextForComparison(string $value): string
    {
        $html = str_replace(["\xc2\xa0", '&nbsp;'], ' ', $value);
        $html = preg_replace('/<\s*br\s*\/?>/iu', ' ', $html) ?? $html;
        $html = preg_replace('/<\/p>\s*<p[^>]*>/iu', ' ', $html) ?? $html;
        $html = preg_replace('/<[^>]+>/u', ' ', $html) ?? $html;

        $text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', ' ', $text) ?? $text;
        $text = str_replace(['/', '\\'], ' ', $text);
        $text = preg_replace('/[[:punct:]]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', strtolower(trim($text))) ?? strtolower(trim($text));

        return $text;
    }

    private function complementaryProductsMatch(mixed $draftValue, mixed $shopifyValue): bool
    {
        $draftRefs = $this->normalizedComplementaryReferenceSet($draftValue);
        $shopifyRefs = array_slice(
            $this->normalizedComplementaryReferenceSet($shopifyValue),
            0,
            3
        );

        if ($this->hasInactiveComplementaryProducts(array_merge($draftRefs, $shopifyRefs))) {
            return false;
        }

        if ($shopifyRefs === []) {
            return $draftRefs === [];
        }

        foreach ($shopifyRefs as $reference) {
            if (! in_array($reference, $draftRefs, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, string>  $references
     */
    private function hasInactiveComplementaryProducts(array $references): bool
    {
        $ids = [];

        foreach ($references as $reference) {
            if (! str_starts_with($reference, 'id:')) {
                continue;
            }

            $id = (int) substr($reference, 3);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return false;
        }

        $statuses = Product::query()
            ->whereKey($ids)
            ->pluck('status', 'id')
            ->all();

        foreach ($ids as $id) {
            $status = strtolower(trim((string) ($statuses[$id] ?? '')));
            if ($status !== 'active') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function normalizedComplementaryReferenceSet(mixed $value): array
    {
        $tokens = $this->parseComplementaryReferenceTokens($value);
        $resolved = [];

        foreach ($tokens as $token) {
            $productId = $this->resolveProductIdFromReferenceToken($token);
            if ($productId !== null) {
                $resolved[] = 'id:'.$productId;

                continue;
            }

            $normalized = $this->normalizeProductReferenceToken($token);
            if ($normalized !== '') {
                $resolved[] = 'raw:'.$normalized;
            }
        }

        return array_values(array_unique($resolved));
    }

    /**
     * @return array<int, string>
     */
    private function parseComplementaryReferenceTokens(mixed $value): array
    {
        $raw = trim($this->stringifyValue($value));
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $this->parseComplementaryReferenceTokens(implode('; ', array_map('strval', $decoded)));
        }

        $parts = preg_split('/[,\n\r;]+/', $raw) ?: [];

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $item): string => trim((string) $item),
            $parts
        ), static fn (string $item): bool => $item !== '')));
    }

    private function resolveProductIdFromReferenceToken(string $token): ?int
    {
        $normalized = $this->normalizeProductReferenceToken($token);
        if ($normalized === '') {
            return null;
        }

        return $this->productReferenceMap()[$normalized] ?? null;
    }

    /**
     * @return array<string, int>
     */
    private function productReferenceMap(): array
    {
        if ($this->productReferenceMap !== null) {
            return $this->productReferenceMap;
        }

        $map = [];

        Product::query()
            ->select(['id', 'shopify_id', 'handle', 'title'])
            ->chunkById(500, function ($products) use (&$map): void {
                foreach ($products as $product) {
                    foreach ([
                        trim((string) ($product->shopify_id ?? '')),
                        trim((string) ($product->handle ?? '')),
                        trim((string) ($product->title ?? '')),
                    ] as $value) {
                        $normalized = $this->normalizeProductReferenceToken($value);
                        if ($normalized !== '' && ! isset($map[$normalized])) {
                            $map[$normalized] = (int) $product->id;
                        }
                    }
                }
            });

        return $this->productReferenceMap = $map;
    }

    private function normalizeProductReferenceToken(?string $value): string
    {
        $trimmed = trim((string) ($value ?? ''));
        if ($trimmed === '') {
            return '';
        }

        if (preg_match('#gid://shopify/Product/([0-9]+)#i', $trimmed, $matches)) {
            return 'gid://shopify/product/'.$matches[1];
        }

        if (preg_match('#/products/([0-9]+)(?:[/?\\#].*)?$#i', $trimmed, $matches)) {
            return 'gid://shopify/product/'.$matches[1];
        }

        if (preg_match('#(?:^|/)products/([a-z0-9][a-z0-9\\-]*)(?:[/?\\#].*)?$#i', $trimmed, $matches)) {
            $trimmed = $matches[1];
        }

        $trimmed = strtolower($trimmed);
        $trimmed = str_replace('&', 'and', $trimmed);
        $trimmed = preg_replace('/[^a-z0-9]+/', '-', $trimmed) ?? $trimmed;
        $trimmed = preg_replace('/-+/', '-', $trimmed) ?? $trimmed;

        return trim($trimmed, '-');
    }
}
