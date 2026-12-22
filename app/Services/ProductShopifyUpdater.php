<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Image;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\SaleProductUpdate;
use App\Models\ShopifyCollection;
use App\Models\ShopifyMetafield;
use App\Models\ShopifyRow;
use App\Models\Variant;
use App\Services\EngravedBeads\EngravedBeadConfiguration;
use App\Services\Procurement\MarkForArchiveMutationAuthorization;
use App\Services\Procurement\NextEtaDateMutationAuthorization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ProductShopifyUpdater
{
    public const IMAGE_SYNC_LOCK_PREFIX = 'shopify-image-sync:product:';

    private const COMPLEMENTARY_PRODUCTS_SYNC_LIMIT = 3;

    private bool $imageSyncLockHeld = false;

    private ?ImageSyncMutex $imageSyncMutex = null;

    private array $imageOutcomes = [];

    /** @var array<int, array<int, array{attached:bool, blocker:?string}>> */
    private array $photographPublication = [];

    public const SYNC_SCOPE_PRODUCT = 'product';

    public const SYNC_SCOPE_SEO = 'seo';

    public const SYNC_SCOPE_METAFIELDS = 'metafields';

    public const SYNC_SCOPE_VARIANTS = 'variants';

    public const SYNC_SCOPE_PRICE = 'price';

    public const SYNC_SCOPE_COMPARE_AT = 'compare_at';

    public const SYNC_SCOPE_IMAGES = 'images';

    public const SYNC_SCOPE_IMAGE_ALT = 'image_alt';

    public const CORE_FIELD_TITLE = 'title';

    public const CORE_FIELD_VENDOR = 'vendor';

    public const CORE_FIELD_PRODUCT_TYPE = 'product_type';

    public const CORE_FIELD_BODY_HTML = 'body_html';

    public const CORE_FIELD_TAGS = 'tags';

    public const CORE_FIELD_STATUS = 'status';

    public const CORE_FIELD_HANDLE = 'handle';

    public const CORE_FIELD_CATEGORY = 'category';

    public const CORE_FIELD_COLOR = 'color';

    public const CORE_FIELD_MATERIALS_AND_DIMENSIONS = 'materials_and_dimensions';

    public const CORE_FIELD_JEWELRY_MATERIAL = 'jewelry_material';

    public const CORE_FIELD_JEWELRY_TYPE = 'jewelry_type';

    public const CORE_FIELD_TARGET_GENDER = 'target_gender';

    public const CORE_FIELD_AGE_GROUP = 'age_group';

    public const CORE_FIELD_BRACELET_DESIGN = 'bracelet_design';

    public const CORE_FIELD_PATTERN_CATEGORY = 'pattern_category';

    public const CORE_FIELD_PRODUCT_METALS = 'product_metals';

    public const CORE_FIELD_SIBLINGS = 'siblings';

    public const CORE_FIELD_SIBLING_OPTION_NAME = 'sibling_option_name';

    public const CORE_FIELD_SIBLING_COLLECTION = 'sibling_collection';

    public const CORE_FIELD_COMPLEMENTARY_PRODUCTS = 'complementary_products';

    public const CORE_FIELD_UVP_SHORT_PARAGRAPH = 'uvp_short_paragraph';

    public const CORE_FIELD_STACK_COMPONENTS = 'stack_components';

    public const CORE_FIELD_BEAD_COLOUR_FINISH = 'bead_colour_finish';

    public const CORE_FIELD_SEO_DEINDEX = 'seo_deindex';

    public const VARIANT_FIELD_SKU = 'variant_sku';

    public const VARIANT_FIELD_BARCODE = 'variant_barcode';

    public const VARIANT_FIELD_OPTIONS = 'variant_options';

    public const VARIANT_FIELD_WEIGHT = 'variant_weight';

    public const VARIANT_FIELD_COST = 'variant_cost';

    /** @var array<string, string> */
    private const PATTERN_CATEGORY_METAOBJECT_GIDS = [
        'multicolour' => 'gid://shopify/Metaobject/205977026696',
        'multicolor' => 'gid://shopify/Metaobject/205977026696',
        'solid' => 'gid://shopify/Metaobject/205977059464',
    ];

    /** @var array<string, array<int, string>> */
    private const METAOBJECT_TYPE_OVERRIDES_BY_LOOKUP = [
        'custom.pattern_category' => ['colour_style'],
    ];

    /** @var array<string, array<string, string>> */
    private array $referenceLookupCache = [];

    /** @var array<string, array<int, string>> */
    private array $metaobjectTypesByLookupCache = [];

    /** @var array<string, array<int, array{id:string,displayName:string,handle:string,fields:array<int, array{key:string,value:string}>}>> */
    private array $metaobjectsByTypeCache = [];

    /** @var array<string, string>|null */
    private ?array $productReferenceLookupCache = null;

    /** @var array<string, string>|null */
    private ?array $collectionReferenceLookupCache = null;

    /** @var array<string, string|null> */
    private array $productReferenceRemoteCache = [];

    /** @var array<string, array<string, string>>|null */
    private ?array $acceptedValuesByHeaderCache = null;

    /** @var array<string, string|null> */
    private array $categoryIdByTypeCache = [];

    /** @var array<string, string|null> */
    private array $categoryIdByNameCache = [];

    /** @var array<string, string|null> */
    private array $categoryNameByGidCache = [];

    private ?bool $categoryGraphqlSupported = null;

    public function __construct(
        private readonly ShopifyApiClient $client,
        private readonly ProductHandleService $handleService,
        private readonly ProductPartialApprovalService $partialApprovalService,
        private readonly SaleTagService $saleTags,
        private readonly ComplementaryProductAuditService $complementaryProducts,
    ) {}

    /**
     * Apply only the Design and Colour Style values owned by Shop Your Vibe.
     * Values not present in the mapping catalogue are preserved.
     */
    public function syncShopYourVibeAttributes(
        Product $product,
        array $designsToAdd,
        array $colourStylesToAdd,
        array $designsToRemove,
        array $colourStylesToRemove
    ): void {
        $designsToAdd = $this->nonBlankUniqueLabels($designsToAdd);
        $colourStylesToAdd = $this->nonBlankUniqueLabels($colourStylesToAdd);
        $designsToRemove = $this->nonBlankUniqueLabels($designsToRemove);
        $colourStylesToRemove = $this->nonBlankUniqueLabels($colourStylesToRemove);
        if ($designsToAdd === [] && $colourStylesToAdd === [] && $designsToRemove === [] && $colourStylesToRemove === []) {
            return;
        }

        $productId = trim((string) $product->shopify_id);
        if ($productId === '') {
            throw new \RuntimeException('The product has no Shopify ID.');
        }

        $primaryRow = ShopifyRow::query()
            ->where('import_id', $product->import_id)
            ->where('handle', $product->handle)
            ->where('row_type', 'product_primary')
            ->latest('id')
            ->first();
        if (! $primaryRow) {
            throw new \RuntimeException('The latest Shopify product data is unavailable. Refresh the product import and retry.');
        }

        $designHeader = HeaderStore::designHeaderForTypeAndTags($product->type, $product->tags);
        if ($designsToAdd !== [] && $designHeader === null) {
            throw new \RuntimeException('A Design mapping cannot be applied because this product has no supported jewellery type.');
        }

        $updates = [];
        if ($designHeader !== null && ($designsToAdd !== [] || $designsToRemove !== [])) {
            $updates[$designHeader] = $this->mergeChangedLabels(
                (string) $primaryRow->get($designHeader, ''),
                $designsToRemove,
                $designsToAdd
            );
        }
        if ($colourStylesToAdd !== [] || $colourStylesToRemove !== []) {
            $updates[HeaderStore::PATTERN_CATEGORY] = $this->mergeChangedLabels(
                (string) $primaryRow->get(HeaderStore::PATTERN_CATEGORY, ''),
                $colourStylesToRemove,
                $colourStylesToAdd
            );
        }
        if ($updates === []) {
            return;
        }

        $details = $this->productDetails($product, null, $productId);
        $categoryId = trim((string) (data_get($details, 'category.id') ?: data_get($details, 'productCategory.productTaxonomyNode.id', '')));
        $categoryName = trim((string) (data_get($details, 'category.name') ?: data_get($details, 'productCategory.productTaxonomyNode.fullName', '')));
        $raw = $this->productMetafieldRawValues($product, null, $productId);
        $payload = collect($updates)->map(fn (array $values) => json_encode(array_values($values)))->all();
        $warnings = $this->updateMetafields(
            $product,
            $productId,
            $payload,
            $raw,
            $categoryId !== '' ? $categoryId : null,
            $categoryName !== '' ? $categoryName : null
        );
        if ($warnings !== []) {
            throw new \RuntimeException(collect($warnings)->pluck('warning')->join('; '));
        }

        foreach ($updates as $header => $values) {
            $primaryRow->set($header, implode('; ', $values));
        }
        $primaryRow->save();
    }

    /**
     * Push the existing-product tag/metafield editor values from Shop Your Vibe.
     *
     * @param  array<string, string>  $updates  HeaderStore header => normalized display value
     */
    public function syncShopYourVibeTagFields(Product $product, array $updates): void
    {
        $allowedHeaders = [
            HeaderStore::MATERIALS_AND_DIMENSIONS => true,
            HeaderStore::COLOR_METAFIELD => true,
            HeaderStore::JEWELRY_MATERIAL => true,
            HeaderStore::BEAD_COLOUR_FINISH => true,
        ];

        $updates = collect($updates)
            ->filter(fn (mixed $value, string $header): bool => isset($allowedHeaders[$header]) && is_scalar($value) && trim((string) $value) !== '')
            ->map(fn (mixed $value): string => trim((string) $value))
            ->all();

        if ($updates === []) {
            return;
        }

        $productId = trim((string) $product->shopify_id);
        if ($productId === '') {
            throw new \RuntimeException('The product has no Shopify ID.');
        }

        $primaryRow = ShopifyRow::query()
            ->where('import_id', $product->import_id)
            ->where('handle', $product->handle)
            ->where('row_type', 'product_primary')
            ->latest('id')
            ->first();
        if (! $primaryRow) {
            throw new \RuntimeException('The latest Shopify product data is unavailable. Refresh the product import and retry.');
        }

        $details = $this->productDetails($product, null, $productId);
        $categoryId = trim((string) (data_get($details, 'category.id') ?: data_get($details, 'productCategory.productTaxonomyNode.id', '')));
        $categoryName = trim((string) (data_get($details, 'category.name') ?: data_get($details, 'productCategory.productTaxonomyNode.fullName', '')));
        $raw = $this->productMetafieldRawValues($product, null, $productId);

        $warnings = $this->updateMetafields(
            $product,
            $productId,
            $updates,
            $raw,
            $categoryId !== '' ? $categoryId : null,
            $categoryName !== '' ? $categoryName : null
        );

        if ($warnings !== []) {
            throw new \RuntimeException(collect($warnings)->pluck('warning')->join('; '));
        }

        foreach ($updates as $header => $value) {
            $primaryRow->set($header, $value);
        }
        $primaryRow->save();
    }

    /** @return array<int, string> */
    private function mergeChangedLabels(string $current, array $remove, array $add): array
    {
        $tokens = $this->referenceTokensFromRaw($current);
        $removeKeys = collect($remove)->mapWithKeys(fn ($value) => [mb_strtolower(trim((string) $value)) => true]);
        $kept = array_values(array_filter($tokens, fn ($value) => ! $removeKeys->has(mb_strtolower(trim($value)))));

        return collect(array_merge($kept, $add))
            ->map(fn ($value) => trim((string) $value))->filter()->unique(fn ($value) => mb_strtolower($value))->values()->all();
    }

    /** @return array<int, string> */
    private function nonBlankUniqueLabels(array $values): array
    {
        return collect($values)->map(fn ($value) => trim((string) $value))->filter()
            ->unique(fn ($value) => mb_strtolower($value))->values()->all();
    }

    /**
     * @return array{product_id:int,shopify_product_id:string,variant_id:int|null,shopify_variant_id:string,tags:array<int,string>,price:string,compare_at_price:string}
     */
    public function syncSaleProductUpdate(SaleProductUpdate $saleUpdate): array
    {
        $saleUpdate->loadMissing(['product', 'variant']);

        $product = $saleUpdate->product;
        if (! $product instanceof Product) {
            throw new \RuntimeException('Sale update has no linked product.');
        }

        $productId = $this->resolveProductId($product);
        if ($productId === null) {
            throw new \RuntimeException('Product has no Shopify ID and could not be resolved by handle.');
        }

        $tags = $this->saleTags->apply(
            (string) ($saleUpdate->prepared_tags ?: $product->tags),
            true,
            $product->type,
        );
        $saleProduct = $product->replicate();
        $saleProduct->tags = TagNormalizer::normalizeFromArray($tags);
        $saleProduct->additional_tags = $product->additional_tags;
        $saleProduct->engraved_options = $product->engraved_options;
        $tags = $this->concurrentShopifyTags(
            $product,
            $productId,
            app(\App\Services\PersistentProductTags::class)->tagsForProduct($saleProduct),
        );

        $productData = $this->graphql($this->productUpdateMutation(), [
            'input' => [
                'id' => $productId,
                'tags' => $tags,
            ],
        ]);

        $productErrors = data_get($productData, 'productUpdate.userErrors', []);
        if (is_array($productErrors) && $productErrors !== []) {
            $messages = $this->formatUserErrors($productErrors);
            throw new \RuntimeException($messages !== '' ? $messages : 'Shopify rejected the sale tag update.');
        }

        $details = $this->productDetails($product, null, $productId);
        $shopifyVariantId = $this->shopifyVariantIdForSaleUpdate($saleUpdate, $details);
        if ($shopifyVariantId === null) {
            throw new \RuntimeException('Could not resolve Shopify variant for sale SKU '.$saleUpdate->sku.'.');
        }

        $price = number_format((float) $saleUpdate->sale_price, 2, '.', '');
        $compareAt = number_format((float) $saleUpdate->compare_at_price, 2, '.', '');
        $variantInput = [
            'id' => $shopifyVariantId,
            'price' => $price,
            'compareAtPrice' => $compareAt,
        ];

        $variantData = $this->graphql($this->variantsBulkUpdateMutation(), [
            'productId' => $productId,
            'variants' => [$variantInput],
        ]);

        $variantErrors = data_get($variantData, 'productVariantsBulkUpdate.userErrors', []);
        if (is_array($variantErrors) && $variantErrors !== []) {
            $messages = $this->formatUserErrors($variantErrors);
            throw new \RuntimeException($messages !== '' ? $messages : 'Shopify rejected the sale variant price update.');
        }

        logger()->info('Shopify sale product update completed', [
            'sale_product_update_id' => $saleUpdate->id,
            'product_id' => $product->id,
            'shopify_product_id' => $productId,
            'variant_id' => $saleUpdate->variant_id,
            'shopify_variant_id' => $shopifyVariantId,
            'sku' => $saleUpdate->sku,
        ]);

        return [
            'product_id' => (int) $product->id,
            'shopify_product_id' => $productId,
            'variant_id' => $saleUpdate->variant_id ? (int) $saleUpdate->variant_id : null,
            'shopify_variant_id' => $shopifyVariantId,
            'tags' => $tags,
            'price' => $price,
            'compare_at_price' => $compareAt,
        ];
    }

    /**
     * Set product metafield custom.mark_for_archive. Does not change status, publication, or inventory.
     *
     * @return array{product_id:int,shopify_product_id:string,value:bool,readback:bool}
     */
    public function setMarkForArchiveMetafield(Product $product, bool $value): array
    {
        $productId = $this->resolveProductId($product);
        if ($productId === null) {
            throw new \RuntimeException('Product has no Shopify ID and could not be resolved by handle.');
        }

        $stringValue = $value ? 'true' : 'false';
        $authorization = app(MarkForArchiveMutationAuthorization::class);
        $data = $authorization->run($productId, fn (): array => $this->graphql($this->metafieldsSetMutationWithValue(), [
            'metafields' => [[
                'ownerId' => $productId,
                'namespace' => 'custom',
                'key' => 'mark_for_archive',
                'type' => 'boolean',
                'value' => $stringValue,
            ]],
        ]));

        $errors = data_get($data, 'metafieldsSet.userErrors', []);
        if (is_array($errors) && $errors !== []) {
            $messages = $this->formatUserErrors($errors);
            throw new \RuntimeException($messages !== '' ? $messages : 'Shopify rejected the mark_for_archive metafield update.');
        }

        $returned = data_get($data, 'metafieldsSet.metafields.0.value');
        if ($returned !== null && (string) $returned !== $stringValue) {
            throw new \RuntimeException(
                "Shopify metafieldsSet returned unexpected mark_for_archive value [{$returned}]; expected [{$stringValue}]."
            );
        }

        $readback = $this->readMarkForArchiveMetafield($productId);
        if ($readback !== $value) {
            throw new \RuntimeException(
                'Shopify did not confirm custom.mark_for_archive after metafieldsSet '
                .'(readback='.($readback === null ? 'null' : ($readback ? 'true' : 'false')).').'
            );
        }

        return [
            'product_id' => (int) $product->id,
            'shopify_product_id' => $productId,
            'value' => $value,
            'readback' => $readback,
        ];
    }

    public function readMarkForArchiveMetafield(string $productId): ?bool
    {
        $data = $this->graphql(<<<'GQL'
query ReadMarkForArchive($id: ID!) {
  product(id: $id) {
    id
    markForArchive: metafield(namespace: "custom", key: "mark_for_archive") {
      value
      type
    }
  }
}
GQL, ['id' => $productId]);

        $raw = data_get($data, 'product.markForArchive.value');
        if ($raw === null || $raw === '') {
            return null;
        }

        $normalized = strtolower(trim((string) $raw));
        if (in_array($normalized, ['true', '1'], true)) {
            return true;
        }
        if (in_array($normalized, ['false', '0'], true)) {
            return false;
        }

        throw new \RuntimeException("Unexpected custom.mark_for_archive value [{$raw}] on {$productId}.");
    }

    /**
     * Set product metafield custom.next_eta_date. Does not change any other product data.
     *
     * @return array{product_id:int,shopify_product_id:string,value:string,readback:string}
     */
    public function setNextEtaDateMetafield(Product $product, string $value): array
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw new \RuntimeException("Next ETA date [{$value}] must be YYYY-MM-DD.");
        }

        $productId = $this->resolveProductId($product);
        if ($productId === null) {
            throw new \RuntimeException('Product has no Shopify ID and could not be resolved by handle.');
        }

        $authorization = app(NextEtaDateMutationAuthorization::class);
        $data = $authorization->run($productId, fn (): array => $this->graphql($this->metafieldsSetMutationWithValue(), [
            'metafields' => [[
                'ownerId' => $productId,
                'namespace' => NextEtaDateMutationAuthorization::NAMESPACE,
                'key' => NextEtaDateMutationAuthorization::KEY,
                'type' => NextEtaDateMutationAuthorization::TYPE,
                'value' => $value,
            ]],
        ]));

        $errors = data_get($data, 'metafieldsSet.userErrors', []);
        if (is_array($errors) && $errors !== []) {
            $messages = $this->formatUserErrors($errors);
            throw new \RuntimeException($messages !== '' ? $messages : 'Shopify rejected the next_eta_date metafield update.');
        }

        $returned = data_get($data, 'metafieldsSet.metafields.0.value');
        if ($returned !== null && (string) $returned !== $value) {
            throw new \RuntimeException(
                "Shopify metafieldsSet returned unexpected next_eta_date value [{$returned}]; expected [{$value}]."
            );
        }

        $readback = $this->readNextEtaDateMetafield($productId);
        if ($readback !== $value) {
            throw new \RuntimeException(
                'Shopify did not confirm custom.next_eta_date after metafieldsSet '
                .'(readback='.($readback ?? 'null').').'
            );
        }

        return [
            'product_id' => (int) $product->id,
            'shopify_product_id' => $productId,
            'value' => $value,
            'readback' => $readback,
        ];
    }

    /**
     * Remove product metafield custom.next_eta_date. An empty date is never sent.
     *
     * @return array{product_id:int,shopify_product_id:string,value:null,readback:null}
     */
    public function deleteNextEtaDateMetafield(Product $product): array
    {
        $productId = $this->resolveProductId($product);
        if ($productId === null) {
            throw new \RuntimeException('Product has no Shopify ID and could not be resolved by handle.');
        }

        $authorization = app(NextEtaDateMutationAuthorization::class);
        $data = $authorization->run($productId, fn (): array => $this->graphql(<<<'GQL'
mutation MetafieldsDelete($metafields: [MetafieldIdentifierInput!]!) {
  metafieldsDelete(metafields: $metafields) {
    deletedMetafields { ownerId namespace key }
    userErrors { field message }
  }
}
GQL, [
            'metafields' => [[
                'ownerId' => $productId,
                'namespace' => NextEtaDateMutationAuthorization::NAMESPACE,
                'key' => NextEtaDateMutationAuthorization::KEY,
            ]],
        ]));

        $errors = data_get($data, 'metafieldsDelete.userErrors', []);
        if (is_array($errors) && $errors !== [] && ! $this->metafieldAlreadyAbsent($errors)) {
            $messages = $this->formatUserErrors($errors);
            throw new \RuntimeException($messages !== '' ? $messages : 'Shopify rejected the next_eta_date metafield delete.');
        }

        $readback = $this->readNextEtaDateMetafield($productId);
        if ($readback !== null) {
            throw new \RuntimeException(
                "Shopify still has custom.next_eta_date [{$readback}] after metafieldsDelete."
            );
        }

        return [
            'product_id' => (int) $product->id,
            'shopify_product_id' => $productId,
            'value' => null,
            'readback' => null,
        ];
    }

    public function readNextEtaDateMetafield(string $productId): ?string
    {
        $data = $this->graphql(<<<'GQL'
query ReadNextEtaDate($id: ID!) {
  product(id: $id) {
    id
    nextEtaDate: metafield(namespace: "custom", key: "next_eta_date") {
      value
      type
    }
  }
}
GQL, ['id' => $productId]);

        $product = data_get($data, 'product');
        if (! is_array($product) || blank($product['id'] ?? null)) {
            throw new \RuntimeException("Shopify product {$productId} was not found when reading custom.next_eta_date.");
        }

        $raw = data_get($product, 'nextEtaDate.value');
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        $raw = trim((string) $raw);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})$/', $raw, $matches) !== 1) {
            throw new \RuntimeException("Unexpected custom.next_eta_date value [{$raw}] on {$productId}.");
        }

        return $matches[1];
    }

    /**
     * @param  array<int, string>  $productIds
     * @return array<string, ?string>
     */
    public function readNextEtaDates(array $productIds): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($productIds)), 50) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $data = $this->graphql(<<<'GQL'
query ReadNextEtaDates($ids: [ID!]!) {
  nodes(ids: $ids) {
    __typename
    ... on Product {
      id
      nextEtaDate: metafield(namespace: "custom", key: "next_eta_date") {
        value
      }
    }
  }
}
GQL, ['ids' => $chunk]);

            foreach (data_get($data, 'nodes', []) as $node) {
                if (! is_array($node) || ($node['__typename'] ?? null) !== 'Product' || blank($node['id'] ?? null)) {
                    continue;
                }
                $raw = data_get($node, 'nextEtaDate.value');
                $id = (string) $node['id'];
                if ($raw === null || trim((string) $raw) === '') {
                    $found[$id] = null;

                    continue;
                }
                $raw = trim((string) $raw);
                if (preg_match('/^(\d{4}-\d{2}-\d{2})$/', $raw, $matches) !== 1) {
                    throw new \RuntimeException("Unexpected custom.next_eta_date value [{$raw}] on {$id}.");
                }
                $found[$id] = $matches[1];
            }
        }

        return $found;
    }

    /**
     * @param  array<int, array{message?:string|null}>  $errors
     */
    private function metafieldAlreadyAbsent(array $errors): bool
    {
        if ($errors === []) {
            return false;
        }

        foreach ($errors as $error) {
            $message = strtolower(trim((string) ($error['message'] ?? '')));
            if ($message === '' || (! str_contains($message, 'not found') && ! str_contains($message, 'does not exist'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{product_id:int,variant_id:int,shopify_product_id:string,shopify_variant_id:string,price:string}
     */
    public function updateVariantPrice(Variant $variant, string $price): array
    {
        $variant->loadMissing('product');
        $product = $variant->product;
        if (! $product instanceof Product) {
            throw new \RuntimeException('Variant has no linked product.');
        }

        $productId = $this->resolveProductId($product);
        if ($productId === null) {
            throw new \RuntimeException('Product has no Shopify ID and could not be resolved by handle.');
        }

        $variantId = trim((string) $variant->shopify_id);
        if ($variantId === '') {
            throw new \RuntimeException('Variant has no Shopify ID.');
        }

        $confirmedPrice = number_format((float) $price, 2, '.', '');
        $data = $this->graphql($this->variantsBulkUpdateMutation(), [
            'productId' => $productId,
            'variants' => [[
                'id' => $variantId,
                'price' => $confirmedPrice,
            ]],
        ]);

        $errors = data_get($data, 'productVariantsBulkUpdate.userErrors', []);
        if (is_array($errors) && $errors !== []) {
            $messages = $this->formatUserErrors($errors);
            throw new \RuntimeException($messages !== '' ? $messages : 'Shopify rejected the procurement price update.');
        }

        return [
            'product_id' => (int) $product->id,
            'variant_id' => (int) $variant->id,
            'shopify_product_id' => $productId,
            'shopify_variant_id' => $variantId,
            'price' => $confirmedPrice,
        ];
    }

    /**
     * @return array{product_id:int,variant_id:int,shopify_product_id:string,shopify_variant_id:string,cost:string}
     */
    public function updateVariantCost(Variant $variant, string $cost): array
    {
        $variant->loadMissing('product');
        $product = $variant->product;
        if (! $product instanceof Product) {
            throw new \RuntimeException('Variant has no linked product.');
        }

        $productId = $this->resolveProductId($product);
        if ($productId === null) {
            throw new \RuntimeException('Product has no Shopify ID and could not be resolved by handle.');
        }

        $variantId = trim((string) $variant->shopify_id);
        if ($variantId === '') {
            throw new \RuntimeException('Variant has no Shopify ID.');
        }

        $confirmedCost = number_format((float) $cost, 2, '.', '');
        $data = $this->graphql($this->variantsBulkUpdateMutation(), [
            'productId' => $productId,
            'variants' => [[
                'id' => $variantId,
                'inventoryItem' => [
                    'cost' => (float) $confirmedCost,
                ],
            ]],
        ]);

        $errors = data_get($data, 'productVariantsBulkUpdate.userErrors', []);
        if (is_array($errors) && $errors !== []) {
            $messages = $this->formatUserErrors($errors);
            throw new \RuntimeException($messages !== '' ? $messages : 'Shopify rejected the procurement cost update.');
        }

        return [
            'product_id' => (int) $product->id,
            'variant_id' => (int) $variant->id,
            'shopify_product_id' => $productId,
            'shopify_variant_id' => $variantId,
            'cost' => $confirmedCost,
        ];
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  array<int, string>|null  $scopes
     * @param  array<int, string>|null  $coreFields
     * @return array{
     *   updated:int,
     *   updated_product_ids:array<int, int>,
     *   skipped_not_approved:int,
     *   skipped_missing_handle:int,
     *   skipped_blocked:int,
     *   failed:int,
     *   warnings:array<int, array{product_id:int, warning:string}>,
     *   failures:array<int, array{product_id:int, reason:string, details:string|null}>
     * }
     */
    public function updateApprovedProducts(Collection $products, ?array $scopes = null, ?array $coreFields = null, ?string $syncBatchId = null, ?int $userId = null): array
    {
        $this->imageOutcomes = [];
        $this->photographPublication = [];
        $resolvedScopes = $this->normalizeSyncScopes($scopes);
        $resolvedCoreFields = $this->normalizeCoreFields($coreFields);
        $fullSyncScopes = $this->normalizeSyncScopes(null);
        $fullSyncCoreFields = $this->normalizeCoreFields(null);
        if ($scopes !== null && empty($resolvedScopes)) {
            return [
                'updated' => 0,
                'updated_product_ids' => [],
                'skipped_not_approved' => 0,
                'skipped_missing_handle' => 0,
                'skipped_blocked' => 0,
                'failed' => 0,
                'warnings' => [],
                'failures' => [],
                'image_outcomes' => [],
            ];
        }

        $updated = 0;
        $updatedProductIds = [];
        $skippedNotApproved = 0;
        $skippedMissingHandle = 0;
        $failed = 0;
        $skippedBlocked = 0;
        $warnings = [];
        $failures = [];

        foreach ($products as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            logger()->info('Shopify product sync candidate', [
                'product_id' => $product->id,
                'current_handle' => $product->handle,
                'approved_handle' => $product->approved_handle,
                'requested_scopes' => $scopes,
                'requested_core_fields' => $coreFields,
                'is_fully_approved' => $product->isApprovedByTwo(),
            ]);

            if (! $product->handle) {
                $skippedMissingHandle++;
                logger()->warning('Shopify product sync skipped: missing handle', [
                    'product_id' => $product->id,
                ]);

                continue;
            }

            if ($this->isBlockedByShopifyMissingDraft($product)) {
                $skippedBlocked++;
                logger()->warning('Shopify product sync skipped: blocked by Shopify missing draft', [
                    'product_id' => $product->id,
                    'handle' => $product->handle,
                ]);

                continue;
            }

            if ($resolvedScopes !== [self::SYNC_SCOPE_SEO]
                && $product->isApprovedByTwo()
                && ! $this->complementaryProducts->hasRequiredMinimumForProduct($product)) {
                $skippedBlocked++;
                logger()->warning('Shopify product sync skipped: missing required complementary products', [
                    'product_id' => $product->id,
                    'handle' => $product->handle,
                    'minimum' => ComplementaryProductAuditService::SHOPIFY_TARGET_COUNT,
                ]);

                continue;
            }

            $approvalMode = $product->isApprovedByTwo() ? 'full' : 'partial';
            $scopeSource = 'unresolved';

            if ($product->isApprovedByTwo()) {
                if ($scopes === null) {
                    $effectiveScopes = $fullSyncScopes;
                    $effectiveCoreFields = $fullSyncCoreFields;
                    $scopeSource = 'full_approval';
                } else {
                    $effectiveScopes = $resolvedScopes;
                    $effectiveCoreFields = $coreFields === null ? [] : $resolvedCoreFields;
                    $scopeSource = 'explicit_full_request';
                }
            } else {
                if (! $this->partialApprovalService->isActiveProduct($product) && ! $this->isUnlistedLaunchProduct($product)) {
                    $skippedNotApproved++;
                    logger()->warning('Shopify product sync rejected', [
                        'origin' => 'products',
                        'user_id' => $userId,
                        'product_id' => $product->id,
                        'approval_mode' => 'partial',
                        'reason' => 'Partial approval sync only runs for active products.',
                        'requested_scopes' => $scopes,
                    ]);

                    continue;
                }

                $allowed = $this->partialApprovalService->allowedSelections($product, $scopes === null ? [] : $resolvedScopes, $resolvedCoreFields);
                if ($scopes === null) {
                    $effectiveScopes = $allowed['scopes'];
                    $effectiveCoreFields = $allowed['core_fields'];
                    $scopeSource = 'stored_partial_approval';
                } else {
                    $requestedFields = $coreFields === null ? [] : $resolvedCoreFields;
                    $effectiveScopes = array_values(array_intersect($resolvedScopes, $allowed['scopes']));
                    $effectiveCoreFields = array_values(array_intersect($requestedFields, $allowed['core_fields']));
                    $scopeSource = 'explicit_partial_request';
                }

                if (
                    $scopes !== null
                    && $resolvedScopes === [self::SYNC_SCOPE_PRODUCT]
                    && $resolvedCoreFields === [self::CORE_FIELD_HANDLE]
                    && $this->partialApprovalService->hasApprovedTitleForCurrentVersion($product)
                ) {
                    $effectiveScopes = [self::SYNC_SCOPE_PRODUCT];
                    $effectiveCoreFields = [self::CORE_FIELD_HANDLE];
                    $scopeSource = 'approved_handle_change';
                }

                if ($effectiveScopes === []) {
                    $skippedNotApproved++;
                    logger()->warning('Shopify product sync rejected', [
                        'origin' => 'products',
                        'user_id' => $userId,
                        'product_id' => $product->id,
                        'approval_mode' => 'partial',
                        'scope_source' => $scopeSource,
                        'reason' => 'No explicitly approved fields remained for this sync.',
                        'requested_scopes' => $scopes,
                        'requested_core_fields' => $coreFields,
                    ]);

                    continue;
                }

                if (in_array(self::SYNC_SCOPE_PRODUCT, $effectiveScopes, true) && $effectiveCoreFields === []) {
                    $effectiveScopes = array_values(array_filter(
                        $effectiveScopes,
                        fn (string $scope): bool => $scope !== self::SYNC_SCOPE_PRODUCT
                    ));
                }

                if (
                    in_array(self::SYNC_SCOPE_METAFIELDS, $effectiveScopes, true)
                    && empty(array_intersect($effectiveCoreFields, self::availableMetafieldFields()))
                ) {
                    $effectiveScopes = array_values(array_filter(
                        $effectiveScopes,
                        fn (string $scope): bool => $scope !== self::SYNC_SCOPE_METAFIELDS
                    ));
                }

                if (
                    in_array(self::SYNC_SCOPE_VARIANTS, $effectiveScopes, true)
                    && empty(array_intersect($effectiveCoreFields, self::availableVariantFields()))
                ) {
                    $effectiveScopes = array_values(array_filter(
                        $effectiveScopes,
                        fn (string $scope): bool => $scope !== self::SYNC_SCOPE_VARIANTS
                    ));
                }

                if ($effectiveScopes === []) {
                    $skippedNotApproved++;
                    logger()->warning('Shopify product sync rejected', [
                        'origin' => 'products',
                        'user_id' => $userId,
                        'product_id' => $product->id,
                        'approval_mode' => 'partial',
                        'scope_source' => $scopeSource,
                        'reason' => 'No explicitly approved fields remained for this sync.',
                        'requested_scopes' => $scopes,
                        'requested_core_fields' => $coreFields,
                    ]);

                    continue;
                }
            }

            if ($scopeSource === 'full_approval' && in_array(self::SYNC_SCOPE_VARIANTS, $effectiveScopes, true)) {
                $effectiveCoreFields = array_values(array_unique(array_merge(
                    $effectiveCoreFields,
                    self::availableVariantFields()
                )));
            }

            if (in_array(self::SYNC_SCOPE_PRODUCT, $effectiveScopes, true) && empty($effectiveCoreFields)) {
                $skippedNotApproved++;
                logger()->warning('Shopify product sync skipped: empty effective core fields', [
                    'product_id' => $product->id,
                    'handle' => $product->handle,
                    'effective_scopes' => $effectiveScopes,
                    'effective_core_fields' => $effectiveCoreFields,
                ]);

                continue;
            }

            logger()->info('Shopify product sync plan resolved', [
                'origin' => 'products',
                'user_id' => $userId,
                'product_id' => $product->id,
                'handle' => $product->handle,
                'desired_handle' => $product->desiredHandle(),
                'approval_mode' => $approvalMode,
                'scope_source' => $scopeSource,
                'requested_scopes' => $scopes,
                'requested_core_fields' => $coreFields,
                'effective_scopes' => $effectiveScopes,
                'effective_core_fields' => $effectiveCoreFields,
                'handle_only_sync' => $effectiveScopes === [self::SYNC_SCOPE_PRODUCT]
                    && $effectiveCoreFields === [self::CORE_FIELD_HANDLE],
            ]);

            try {
                $this->imageOutcomes[$product->id] = [
                    'photographs' => in_array(self::SYNC_SCOPE_IMAGES, $effectiveScopes, true) ? 'not_completed' : 'not_requested',
                    'alt_text' => in_array(self::SYNC_SCOPE_IMAGES, $effectiveScopes, true) ? 'not_completed' : 'not_requested',
                ];
                $warnings = array_merge($warnings, $this->updateProduct(
                    $product, $effectiveScopes, $effectiveCoreFields, $userId, $syncBatchId,
                ));
                if (($this->imageOutcomes[$product->id]['photographs'] ?? null) === 'processing') {
                    continue;
                }
                $this->markProductAsSynced($product, $syncBatchId);
                $updated++;
                $updatedProductIds[] = $product->id;
            } catch (\Throwable $e) {
                $failed++;
                $failures[] = [
                    'product_id' => $product->id,
                    'reason' => 'exception',
                    'details' => $e->getMessage(),
                ];
                logger()->error('Shopify product sync failed.', [
                    'product_id' => $product->id,
                    'handle' => $product->handle,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return [
            'updated' => $updated,
            'updated_product_ids' => $updatedProductIds,
            'skipped_not_approved' => $skippedNotApproved,
            'skipped_missing_handle' => $skippedMissingHandle,
            'skipped_blocked' => $skippedBlocked,
            'failed' => $failed,
            'warnings' => $warnings,
            'failures' => $failures,
            'image_outcomes' => $this->imageOutcomes,
        ];
    }

    private function markProductAsSynced(Product $product, ?string $syncBatchId): void
    {
        Product::withoutTimestamps(function () use ($product, $syncBatchId): void {
            $product->forceFill([
                'sync_batch_id' => $syncBatchId,
                'last_synced_at' => now(),
                'approval_version' => ((int) ($product->approval_version ?? 1)) + 1,
            ])->saveQuietly();
        });
    }

    /**
     * @return array<int, string>
     */
    public static function availableSyncScopes(): array
    {
        return [
            self::SYNC_SCOPE_PRODUCT,
            self::SYNC_SCOPE_SEO,
            self::SYNC_SCOPE_METAFIELDS,
            self::SYNC_SCOPE_VARIANTS,
            self::SYNC_SCOPE_PRICE,
            self::SYNC_SCOPE_COMPARE_AT,
            self::SYNC_SCOPE_IMAGES,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function syncScopeLabels(): array
    {
        return [
            self::SYNC_SCOPE_PRODUCT => 'Product core fields',
            self::SYNC_SCOPE_SEO => 'SEO title and description',
            self::SYNC_SCOPE_METAFIELDS => 'Metafields',
            self::SYNC_SCOPE_VARIANTS => 'Variants',
            self::SYNC_SCOPE_PRICE => 'Price',
            self::SYNC_SCOPE_COMPARE_AT => 'Compare-at price',
            self::SYNC_SCOPE_IMAGES => 'Photographs and alt text',
            self::SYNC_SCOPE_IMAGE_ALT => 'Image Alt Text',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function availableCoreFields(): array
    {
        return [
            self::CORE_FIELD_TITLE,
            self::CORE_FIELD_VENDOR,
            self::CORE_FIELD_PRODUCT_TYPE,
            self::CORE_FIELD_BODY_HTML,
            self::CORE_FIELD_TAGS,
            self::CORE_FIELD_STATUS,
            self::CORE_FIELD_HANDLE,
            self::CORE_FIELD_CATEGORY,
            self::CORE_FIELD_COLOR,
            self::CORE_FIELD_MATERIALS_AND_DIMENSIONS,
            self::CORE_FIELD_JEWELRY_MATERIAL,
            self::CORE_FIELD_JEWELRY_TYPE,
            self::CORE_FIELD_TARGET_GENDER,
            self::CORE_FIELD_AGE_GROUP,
            self::CORE_FIELD_BRACELET_DESIGN,
            self::CORE_FIELD_PATTERN_CATEGORY,
            self::CORE_FIELD_PRODUCT_METALS,
            self::CORE_FIELD_UVP_SHORT_PARAGRAPH,
            self::CORE_FIELD_STACK_COMPONENTS,
            self::CORE_FIELD_SIBLING_OPTION_NAME,
            self::CORE_FIELD_SIBLING_COLLECTION,
            self::CORE_FIELD_BEAD_COLOUR_FINISH,
            self::CORE_FIELD_SEO_DEINDEX,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function availableProductCoreFields(): array
    {
        return [
            self::CORE_FIELD_TITLE,
            self::CORE_FIELD_VENDOR,
            self::CORE_FIELD_PRODUCT_TYPE,
            self::CORE_FIELD_BODY_HTML,
            self::CORE_FIELD_TAGS,
            self::CORE_FIELD_STATUS,
            self::CORE_FIELD_HANDLE,
            self::CORE_FIELD_CATEGORY,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function availableMetafieldFields(): array
    {
        return [
            self::CORE_FIELD_COLOR,
            self::CORE_FIELD_MATERIALS_AND_DIMENSIONS,
            self::CORE_FIELD_JEWELRY_MATERIAL,
            self::CORE_FIELD_JEWELRY_TYPE,
            self::CORE_FIELD_TARGET_GENDER,
            self::CORE_FIELD_AGE_GROUP,
            self::CORE_FIELD_BRACELET_DESIGN,
            self::CORE_FIELD_PATTERN_CATEGORY,
            self::CORE_FIELD_PRODUCT_METALS,
            self::CORE_FIELD_SIBLINGS,
            self::CORE_FIELD_SIBLING_OPTION_NAME,
            self::CORE_FIELD_SIBLING_COLLECTION,
            self::CORE_FIELD_COMPLEMENTARY_PRODUCTS,
            self::CORE_FIELD_UVP_SHORT_PARAGRAPH,
            self::CORE_FIELD_STACK_COMPONENTS,
            self::CORE_FIELD_BEAD_COLOUR_FINISH,
            self::CORE_FIELD_SEO_DEINDEX,
        ];
    }

    /**
     * Default product-field sync excludes handle changes.
     *
     * @return array<int, string>
     */
    public static function defaultCoreFields(): array
    {
        return array_values(array_filter(
            self::availableCoreFields(),
            fn (string $field): bool => $field !== self::CORE_FIELD_HANDLE
        ));
    }

    /**
     * @return array<string, string>
     */
    public static function coreFieldLabels(): array
    {
        return [
            self::CORE_FIELD_TITLE => 'Title',
            self::CORE_FIELD_VENDOR => 'Vendor',
            self::CORE_FIELD_PRODUCT_TYPE => 'Type',
            self::CORE_FIELD_BODY_HTML => 'Body HTML',
            self::CORE_FIELD_TAGS => 'Tags',
            self::CORE_FIELD_STATUS => 'Status',
            self::CORE_FIELD_HANDLE => 'Handle',
            self::CORE_FIELD_CATEGORY => 'Category',
            self::CORE_FIELD_COLOR => 'Colors',
            self::CORE_FIELD_MATERIALS_AND_DIMENSIONS => 'Materials and dimensions',
            self::CORE_FIELD_JEWELRY_MATERIAL => 'Jewelry material',
            self::CORE_FIELD_JEWELRY_TYPE => 'Jewelry type',
            self::CORE_FIELD_TARGET_GENDER => 'Target gender',
            self::CORE_FIELD_AGE_GROUP => 'Age group',
            self::CORE_FIELD_BRACELET_DESIGN => 'Bracelet design',
            self::CORE_FIELD_PATTERN_CATEGORY => 'Color Style',
            self::CORE_FIELD_PRODUCT_METALS => 'Product metals',
            self::CORE_FIELD_SIBLINGS => 'Siblings',
            self::CORE_FIELD_SIBLING_OPTION_NAME => 'Sibling option name',
            self::CORE_FIELD_SIBLING_COLLECTION => 'Sibling collection',
            self::CORE_FIELD_COMPLEMENTARY_PRODUCTS => 'Complementary products',
            self::CORE_FIELD_UVP_SHORT_PARAGRAPH => 'UVP short paragraph',
            self::CORE_FIELD_STACK_COMPONENTS => 'Stack components',
            self::CORE_FIELD_BEAD_COLOUR_FINISH => 'Bead Colour Finish',
            self::CORE_FIELD_SEO_DEINDEX => 'SEO: Deindex products',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function availableVariantFields(): array
    {
        return [
            self::VARIANT_FIELD_SKU,
            self::VARIANT_FIELD_BARCODE,
            self::VARIANT_FIELD_OPTIONS,
            self::VARIANT_FIELD_WEIGHT,
            self::VARIANT_FIELD_COST,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function variantFieldLabels(): array
    {
        return [
            self::VARIANT_FIELD_SKU => 'SKU',
            self::VARIANT_FIELD_BARCODE => 'Barcode',
            self::VARIANT_FIELD_OPTIONS => 'Options',
            self::VARIANT_FIELD_WEIGHT => 'Weight',
            self::VARIANT_FIELD_COST => 'Cost',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function productCoreFieldLabels(): array
    {
        $labels = self::coreFieldLabels();

        return array_intersect_key($labels, array_flip(self::availableProductCoreFields()));
    }

    /**
     * @return array<string, string>
     */
    public static function metafieldFieldLabels(): array
    {
        $labels = self::coreFieldLabels();

        return array_intersect_key($labels, array_flip(self::availableMetafieldFields()));
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array{
     *   synced:int,
     *   synced_product_ids:array<int, int>,
     *   skipped_not_approved:int,
     *   skipped_missing_handle:int,
     *   skipped_blocked:int,
     *   failed:int,
     *   warnings:array<int, array{product_id:int, warning:string}>,
     *   failures:array<int, array{product_id:int, reason:string, details:string|null}>
     * }
     */
    public function syncProductImages(Collection $products): array
    {
        $synced = 0;
        $syncedProductIds = [];
        $skippedNotApproved = 0;
        $skippedMissingHandle = 0;
        $failed = 0;
        $skippedBlocked = 0;
        $warnings = [];
        $failures = [];

        foreach ($products as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            if (! $product->handle) {
                $skippedMissingHandle++;

                continue;
            }

            if ($this->isBlockedByShopifyMissingDraft($product)) {
                $skippedBlocked++;

                continue;
            }

            if (! $product->isApprovedByTwo()) {
                $skippedNotApproved++;

                continue;
            }

            try {
                $productId = $this->resolveProductId($product);
                if (! $productId) {
                    throw new \RuntimeException('Unable to resolve Shopify product ID for handle.');
                }

                $details = $this->productDetails($product, null, $productId);
                $imageWarnings = $this->updateImages($product, $productId, [], $details);
                $warnings = array_merge($warnings, $imageWarnings);
                if ($imageWarnings === []) {
                    $synced++;
                    $syncedProductIds[] = $product->id;
                } else {
                    $failed++;
                    $failures[] = [
                        'product_id' => $product->id,
                        'reason' => 'unconfirmed',
                        'details' => collect($imageWarnings)->pluck('warning')->implode(' '),
                    ];
                }
            } catch (\Throwable $e) {
                $failed++;
                $failures[] = [
                    'product_id' => $product->id,
                    'reason' => 'exception',
                    'details' => $e->getMessage(),
                ];
                logger()->error('Shopify product image sync failed.', [
                    'product_id' => $product->id,
                    'handle' => $product->handle,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return [
            'synced' => $synced,
            'synced_product_ids' => $syncedProductIds,
            'skipped_not_approved' => $skippedNotApproved,
            'skipped_missing_handle' => $skippedMissingHandle,
            'skipped_blocked' => $skippedBlocked,
            'failed' => $failed,
            'warnings' => $warnings,
            'failures' => $failures,
        ];
    }

    /**
     * Inherited stack photographs are published from a confirmed component generation.
     * They do not wait for a separate stack approval.
     *
     * @return array{confirmed:bool, warnings:array<int, array{product_id:int, warning:string}>}
     */
    public function synchronizeInheritedStackImage(Product $product, int $imageId): array
    {
        $productId = $this->resolveProductId($product);
        if (! $productId) {
            throw new \RuntimeException('Unable to resolve Shopify product ID for handle.');
        }
        $warnings = $this->updateImages($product, $productId, [], [], [$imageId]);
        $image = Image::query()->useWritePdo()->find($imageId);
        $confirmed = $warnings === []
            && $image instanceof Image
            && filled(trim((string) $image->shopify_id))
            && ! $image->shopify_media_create_uncertain
            && ! $image->shopify_identity_unresolved
            && ! $image->needs_shopify_image_sync;

        return ['confirmed' => $confirmed, 'warnings' => $warnings];
    }

    /**
     * Reorder this product's existing media to the local gallery order.
     * It does not upload or delete photographs.
     *
     * @return array<int, array{product_id:int, warning:string}>
     */
    public function reorderStackMedia(Product $product): array
    {
        $productId = $this->resolveProductId($product);
        if (! $productId) {
            return [['product_id' => $product->id, 'warning' => 'Unable to resolve Shopify product ID for handle.']];
        }
        $desired = $product->allImages()->active()->orderByRaw('CASE WHEN position IS NULL THEN 1 ELSE 0 END')->orderBy('position')->orderBy('id')->get()
            ->filter(fn (Image $image): bool => trim((string) $image->shopify_id) !== '')
            ->values()
            ->map(fn (Image $image): array => ['image' => $image, 'matched_media_id' => trim((string) $image->shopify_id)]);
        if (! $this->imageSyncLockHeld) {
            $lock = new ImageSyncMutex;
            if (! $lock->acquire((int) $product->id)) {
                return [['product_id' => $product->id, 'warning' => 'Another image operation is running.']];
            }
            $this->imageSyncLockHeld = true;
            $this->imageSyncMutex = $lock;
            try {
                return $this->reorderProductImages($product, $productId, $desired);
            } finally {
                $this->imageSyncLockHeld = false;
                $this->imageSyncMutex = null;
                $lock->release();
            }
        }

        return $this->reorderProductImages($product, $productId, $desired);
    }

    /** Removes one superseded media attachment from this stack product. It does not delete a file globally. */
    public function retireStackProductMedia(Product $stack, string $mediaId, string $replacementMediaId, ?callable $assertCurrent = null, int $retiringImageId = 0, bool $recordedSlotReplacement = false): void
    {
        if ($mediaId === '' || ($replacementMediaId !== '' && $mediaId === $replacementMediaId)) {
            return;
        }
        $productId = $this->resolveProductId($stack);
        if (! $productId) {
            throw new \RuntimeException('Unable to resolve Shopify product ID for handle.');
        }
        $this->assertAutomaticRetirementAllowed($stack);
        $lock = new ImageSyncMutex;
        $acquired = false;
        if ($this->imageSyncLockHeld && $this->imageSyncMutex instanceof ImageSyncMutex) {
            $this->imageSyncMutex->assertOwned();
        } elseif (! $lock->acquire((int) $stack->id)) {
            throw new \RuntimeException('Another image operation is running.');
        } else {
            $acquired = true;
            $this->imageSyncLockHeld = true;
            $this->imageSyncMutex = $lock;
        }
        try {
            $this->imageSyncMutex->assertOwned();
            $nodes = (new ShopifyProductMediaReader($this->client))->media($productId, 'StackRetirementMedia');
            $this->guardRetirementCurrent($assertCurrent);
            $present = collect($nodes)->contains(fn (array $node): bool => ($node['id'] ?? null) === $mediaId);
            if (! $present) {
                foreach ($this->stackVariantMedia($productId) as $variant) {
                    if (in_array($mediaId, $variant['media_ids'], true)) {
                        throw new \RuntimeException('A variant still references absent media; retirement is not confirmed.');
                    }
                }

                return;
            }
            if (! collect($nodes)->contains(fn (array $node): bool => ($node['id'] ?? null) === $mediaId && ShopifyProductMediaReader::ready($node))) {
                throw new \RuntimeException('The obsolete file is not READY for association removal.');
            }
            $this->refuseSharedMedia($stack, $mediaId, $retiringImageId);
            $retiring = Image::query()->with('imageAsset')->where('product_id', $stack->id)->find($retiringImageId);
            $deferredRetirement = $retiring instanceof Image
                && ($retiring->sync_state === Image::SYNC_STATE_LOCAL_DELETED
                    || ($retiring->is_duplicate_hidden
                        && $retiring->duplicate_hidden_reason === ComponentStackPropagation::OUTSIDE_PRIMARY_GALLERY))
                && DB::table('inherited_media_retirements')
                    ->where('image_id', $retiring->id)
                    ->where('old_media_id', $mediaId)
                    ->whereIn('status', ['pending', 'mutating'])
                    ->exists();
            $oldNode = collect($nodes)->first(fn (array $node): bool => ($node['id'] ?? null) === $mediaId);
            if (! $recordedSlotReplacement && (! $retiring || ! ImageOwnership::isInherited($retiring) || $retiring->shopify_id !== $mediaId
                || $retiring->shopify_identity_unresolved
                || (! Image::query()->active()->whereKey($retiring->id)->exists() && ! $deferredRetirement)
                || ! app(ImagePhotographEvidence::class)->matchesMedia($retiring, $oldNode))) {
                throw new \RuntimeException('Retirement requires a verified obsolete inherited photograph; no association was changed.');
            }
            if ($replacementMediaId !== '') {
                $replacementReady = collect($nodes)->contains(fn (array $node): bool => ($node['id'] ?? null) === $replacementMediaId
                    && ShopifyProductMediaReader::ready($node));
                if (! $replacementReady) {
                    throw new \RuntimeException('The replacement photograph is not READY. The superseded attachment was kept.');
                }
            }
            $affected = [];
            foreach ($this->stackVariantMedia($productId) as $variant) {
                if (in_array($mediaId, $variant['media_ids'], true)) {
                    $affected[] = $variant['id'];
                }
            }
            foreach ($affected as $variantId) {
                $this->guardRetirementCurrent($assertCurrent);
                $this->refuseSharedMedia($stack, $mediaId, $retiringImageId);
                if ($replacementMediaId !== '') {
                    $this->ensureVariantReplacement($productId, $variantId, $replacementMediaId, $retiringImageId, $mediaId, $assertCurrent);
                }
                $current = $this->variantMediaIds($variantId);
                if (! in_array($mediaId, $current, true)) {
                    continue;
                }
                if ($replacementMediaId !== '' && ! in_array($replacementMediaId, $current, true)) {
                    throw new \RuntimeException('The replacement is not attached to the variant. The previous photograph was kept.');
                }
                $this->guardRetirementCurrent($assertCurrent);
                $this->assertAutomaticRetirementAllowed($stack);
                $this->noteRetirement($retiringImageId, $mediaId, 'detach', $variantId);
                $this->requireMutationPayload($this->graphql($this->productVariantDetachMediaMutation(), [
                    'productId' => $productId,
                    'variantMedia' => [['variantId' => $variantId, 'mediaIds' => [$mediaId]]],
                ]), 'productVariantDetachMedia');
                $afterDetach = $this->variantMediaIds($variantId);
                if (in_array($mediaId, $afterDetach, true) || ($replacementMediaId !== '' && ! in_array($replacementMediaId, $afterDetach, true))) {
                    throw new \RuntimeException('Variant media was not reconciled. The previous photograph was kept.');
                }
            }
            $variants = $this->stackVariantMedia($productId);
            foreach ($variants as $variant) {
                if (in_array($mediaId, $variant['media_ids'], true)) {
                    throw new \RuntimeException('A variant still references the superseded photograph. It was not removed.');
                }
            }
            $this->guardRetirementCurrent($assertCurrent);
            $this->refuseSharedMedia($stack, $mediaId, $retiringImageId);
            $this->assertAutomaticRetirementAllowed($stack);
            $this->noteRetirement($retiringImageId, $mediaId, 'delete', $productId);
            $this->guardRetirementCurrent($assertCurrent);
            $this->assertAutomaticRetirementAllowed($stack);
            $this->requireMutationPayload($this->graphql($this->detachProductMediaMutation(), [
                'files' => [['id' => $mediaId, 'referencesToRemove' => [$productId]]],
            ]), 'fileUpdate');
            $after = (new ShopifyProductMediaReader($this->client))->media($productId, 'StackRetirementConfirmed');
            if (collect($after)->contains(fn (array $node): bool => ($node['id'] ?? null) === $mediaId)) {
                throw new \RuntimeException('Shopify still has the superseded stack photograph. The CMS image was not deleted.');
            }
            foreach ($this->stackVariantMedia($productId) as $variant) {
                if (in_array($mediaId, $variant['media_ids'], true)
                    || ($replacementMediaId !== '' && in_array($variant['id'], $affected, true) && ! in_array($replacementMediaId, $variant['media_ids'], true))) {
                    throw new \RuntimeException('Variant references are not confirmed after association removal.');
                }
            }
        } finally {
            if ($acquired) {
                $this->imageSyncLockHeld = false;
                $this->imageSyncMutex = null;
                $lock->release();
            }
        }
    }

    private function guardRetirementCurrent(?callable $assertCurrent): void
    {
        $this->imageSyncMutex?->assertOwned();
        if ($assertCurrent !== null) {
            $assertCurrent();
        }
    }

    private function assertAutomaticRetirementAllowed(Product $stack): void
    {
        $fresh = Product::query()->useWritePdo()->find($stack->id);
        if (! $fresh instanceof Product || strtolower(trim((string) $fresh->status)) !== 'active') {
            throw new \RuntimeException('Stack is not active. Shopify media was not removed.');
        }
    }

    private function assertAutomaticRetirementAllowedForShopifyProduct(string $productId): void
    {
        $stack = Product::query()->useWritePdo()->where('shopify_id', $productId)->first();
        if (! $stack instanceof Product) {
            throw new \RuntimeException('Stack is not active. Shopify media was not removed.');
        }
        $this->assertAutomaticRetirementAllowed($stack);
    }

    /** Read-only confirmation used by operator recovery; API failures propagate. */
    public function stackMediaAbsent(Product $stack, string $mediaId): bool
    {
        $nodes = (new ShopifyProductMediaReader($this->client))->media((string) $stack->shopify_id, 'RecoverStackRetirementMedia');
        if (collect($nodes)->contains(fn (array $node): bool => ($node['id'] ?? null) === $mediaId)) {
            return false;
        }
        foreach ($this->stackVariantMedia((string) $stack->shopify_id) as $variant) {
            if (in_array($mediaId, $variant['media_ids'], true)) {
                return false;
            }
        }

        return true;
    }

    private function ensureVariantReplacement(string $productId, string $variantId, string $replacementMediaId, int $imageId, string $oldMediaId, ?callable $assertCurrent = null): void
    {
        if (in_array($replacementMediaId, $this->variantMediaIds($variantId), true)) {
            return;
        }
        $this->guardRetirementCurrent($assertCurrent);
        $this->assertAutomaticRetirementAllowedForShopifyProduct($productId);
        $this->noteRetirement($imageId, $oldMediaId, 'append', $variantId);
        try {
            $this->requireMutationPayload($this->graphql($this->productVariantAppendMediaMutation(), [
                'productId' => $productId,
                'variantMedia' => [['variantId' => $variantId, 'mediaIds' => [$replacementMediaId]]],
            ]), 'productVariantAppendMedia');
        } catch (\Throwable $exception) {
            if (! in_array($replacementMediaId, $this->variantMediaIds($variantId), true)) {
                throw $exception;
            }
        }
        if (! in_array($replacementMediaId, $this->variantMediaIds($variantId), true)) {
            throw new \RuntimeException('The replacement is not attached to the variant. The previous photograph was kept.');
        }
    }

    private function refuseSharedMedia(Product $stack, string $mediaId, int $retiringImageId): void
    {
        $referenced = Image::query()->active()
            ->where('product_id', $stack->id)
            ->where('shopify_id', $mediaId)
            ->when($retiringImageId > 0, fn ($query) => $query->where('id', '!=', $retiringImageId))
            ->exists();
        if ($referenced) {
            throw new \RuntimeException('Another active stack image still uses this photograph. It was not removed.');
        }
    }

    private function noteRetirement(int $imageId, string $mediaId, string $operation, string $target = ''): void
    {
        if ($imageId < 1 || $mediaId === '') {
            return;
        }
        if (DB::transactionLevel() > 0 && ! app()->environment('testing')) {
            throw new \RuntimeException('Retirement intent must be durable outside an enclosing database transaction.');
        }
        $intent = DB::table('inherited_media_retirements')->where('image_id', $imageId)->where('old_media_id', $mediaId)
            ->whereIn('status', ['pending', 'mutating'])->first();
        if (! $intent) {
            throw new \RuntimeException('Retirement requires a persisted pending operation before any Shopify mutation.');
        }
        if ($intent && $intent->status === 'mutating' && $intent->last_operation === $operation
            && (string) $intent->last_operation_target === $target) {
            throw new \RuntimeException('Uncertain retirement mutation still requires confirmation. It will not be replayed; use images:resolve-media-retirement.');
        }
        DB::table('inherited_media_retirements')
            ->where('image_id', $imageId)
            ->where('old_media_id', $mediaId)
            ->whereIn('status', ['pending', 'mutating'])
            ->update(['status' => 'mutating', 'last_operation' => $operation, 'last_operation_target' => $target, 'updated_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function requireMutationPayload(array $data, string $field): void
    {
        $payload = $data[$field] ?? null;
        if (! is_array($payload)) {
            throw new \RuntimeException('Shopify '.$field.' returned no payload. The mutation was not treated as successful.');
        }
        $errors = $payload['userErrors'] ?? $payload['mediaUserErrors'] ?? null;
        if (! is_array($errors) || $errors !== []) {
            $message = is_array($errors) ? collect($errors)->pluck('message')->implode(' ') : 'Shopify did not return mutation errors.';

            throw new \RuntimeException($message !== '' ? $message : 'Shopify rejected the stack media change.');
        }
    }

    /**
     * @return array<int, array{id: string, media_ids: array<int, string>}>
     */
    private function stackVariantMedia(string $productId): array
    {
        $variants = [];
        $cursor = null;
        $seen = [];
        do {
            $data = $this->graphql(<<<'GQL'
query StackRetirementVariants($id: ID!, $after: String) {
  product(id: $id) {
    variants(first: 50, after: $after) {
      nodes { id }
      pageInfo { hasNextPage endCursor }
    }
  }
}
GQL, ['id' => $productId, 'after' => $cursor]);
            $connection = $data['product']['variants'] ?? null;
            if (! is_array($connection) || ! is_array($connection['nodes'] ?? null) || ! is_bool($connection['pageInfo']['hasNextPage'] ?? null)) {
                throw new \RuntimeException('Shopify returned an incomplete variant connection. Retirement was not attempted.');
            }
            foreach ($connection['nodes'] as $node) {
                if (is_array($node) && filled($node['id'] ?? null)) {
                    $variants[] = ['id' => (string) $node['id'], 'media_ids' => $this->variantMediaIds((string) $node['id'])];
                }
            }
            if (! $connection['pageInfo']['hasNextPage']) {
                break;
            }
            $cursor = $connection['pageInfo']['endCursor'] ?? null;
            if (! is_string($cursor) || $cursor === '' || isset($seen[$cursor])) {
                throw new \RuntimeException('Shopify variant pagination did not advance. Retirement was not attempted.');
            }
            $seen[$cursor] = true;
        } while (true);

        return $variants;
    }

    /**
     * @return array<int, string>
     */
    private function variantMediaIds(string $variantId): array
    {
        $ids = [];
        $cursor = null;
        $seen = [];
        do {
            $data = $this->graphql(<<<'GQL'
query StackRetirementVariantMedia($id: ID!, $after: String) {
  productVariant(id: $id) {
    media(first: 250, after: $after) {
      nodes { id }
      pageInfo { hasNextPage endCursor }
    }
  }
}
GQL, ['id' => $variantId, 'after' => $cursor]);
            $connection = $data['productVariant']['media'] ?? null;
            if (! is_array($connection) || ! is_array($connection['nodes'] ?? null) || ! is_bool($connection['pageInfo']['hasNextPage'] ?? null)) {
                throw new \RuntimeException('Shopify returned incomplete variant media. Retirement was not attempted.');
            }
            foreach ($connection['nodes'] as $node) {
                if (is_array($node) && filled($node['id'] ?? null)) {
                    $ids[] = (string) $node['id'];
                }
            }
            if (! $connection['pageInfo']['hasNextPage']) {
                break;
            }
            $cursor = $connection['pageInfo']['endCursor'] ?? null;
            if (! is_string($cursor) || $cursor === '' || isset($seen[$cursor])) {
                throw new \RuntimeException('Shopify variant media pagination did not advance. Retirement was not attempted.');
            }
            $seen[$cursor] = true;
        } while (true);

        return $ids;
    }

    /**
     * @param  array{synced:int, failed:int, warnings:array<int, array{product_id:int, warning:string}>, failures:array<int, array{product_id:int, reason:string, details:string|null}>}  $result
     */
    private function applyImageSyncConfirmation(array &$result): void
    {
        if ($result['warnings'] === []) {
            $result['synced'] = 1;

            return;
        }
        $result['synced'] = 0;
        $result['failed'] = 1;
        $result['failures'][] = [
            'product_id' => (int) ($result['warnings'][0]['product_id'] ?? 0),
            'reason' => 'unconfirmed',
            'details' => collect($result['warnings'])->pluck('warning')->implode(' '),
        ];
    }

    public static function imageSyncWarningIsRetryable(string $warning): bool
    {
        $warning = strtolower($warning);

        return str_contains($warning, 'another sync is already running')
            || str_contains($warning, 'another image operation is running')
            || str_contains($warning, 'awaiting upload')
            || str_contains($warning, 'uncertain')
            || str_contains($warning, 'processing')
            || str_contains($warning, 'not ready')
            || str_contains($warning, 'incomplete');
    }

    /**
     * @param  array<int, int>  $selectedImageIds
     * @return array{
     *   synced:int,
     *   processed_images:int,
     *   skipped_not_approved:int,
     *   skipped_missing_handle:int,
     *   skipped_blocked:int,
     *   failed:int,
     *   warnings:array<int, array{product_id:int, warning:string}>,
     *   failures:array<int, array{product_id:int, reason:string, details:string|null}>
     * }
     */
    public function syncSelectedProductImages(Product $product, array $selectedImageIds, bool $allowRemoteDeletedRestore = false): array
    {
        $selectedImageIds = array_values(array_unique(array_map('intval', $selectedImageIds)));

        $result = [
            'synced' => 0,
            'processed_images' => count($selectedImageIds),
            'skipped_not_approved' => 0,
            'skipped_missing_handle' => 0,
            'skipped_blocked' => 0,
            'failed' => 0,
            'warnings' => [],
            'failures' => [],
        ];

        if (empty($selectedImageIds)) {
            $result['failed'] = 1;
            $result['failures'][] = [
                'product_id' => $product->id,
                'reason' => 'no_selection',
                'details' => 'No image IDs were provided for selected image sync.',
            ];

            return $result;
        }

        if (! $product->handle) {
            $result['skipped_missing_handle'] = 1;

            return $result;
        }

        if ($this->isBlockedByShopifyMissingDraft($product)) {
            $result['skipped_blocked'] = 1;

            return $result;
        }

        if (! $allowRemoteDeletedRestore && ! $product->isApprovedByTwo()) {
            $result['skipped_not_approved'] = 1;

            return $result;
        }

        try {
            $productId = $this->resolveProductId($product);
            if (! $productId) {
                throw new \RuntimeException('Unable to resolve Shopify product ID for handle.');
            }

            $details = $this->productDetails($product, null, $productId);
            $result['warnings'] = $this->updateImages($product, $productId, [], $details, $selectedImageIds, $allowRemoteDeletedRestore);
            $result['warnings'] = array_merge($result['warnings'], $this->syncVariantMediaAssignments($product, $productId, [], $selectedImageIds));
            if ($result['warnings'] === []) {
                foreach ($this->publishApprovedImageAlt($product, [], selectedImageIds: $selectedImageIds) as $message) {
                    $result['warnings'][] = ['product_id' => $product->id, 'warning' => $message];
                }
            }
            $this->applyImageSyncConfirmation($result);
        } catch (\Throwable $e) {
            $result['failed'] = 1;
            $result['failures'][] = [
                'product_id' => $product->id,
                'reason' => 'exception',
                'details' => $e->getMessage(),
            ];

            logger()->error('Selected Shopify product image sync failed.', [
                'product_id' => $product->id,
                'handle' => $product->handle,
                'image_ids' => $selectedImageIds,
                'message' => $e->getMessage(),
            ]);
        }

        return $result;
    }

    /**
     * @return array{
     *   synced:int,
     *   skipped_missing_handle:int,
     *   skipped_blocked:int,
     *   failed:int,
     *   warnings:array<int, array{product_id:int, warning:string}>,
     *   failures:array<int, array{product_id:int, reason:string, details:string|null}>
     * }
     */
    public function syncProductImagesForImport(Product $product): array
    {
        $result = [
            'synced' => 0,
            'skipped_missing_handle' => 0,
            'skipped_blocked' => 0,
            'failed' => 0,
            'warnings' => [],
            'failures' => [],
        ];

        if (! $product->handle) {
            $result['skipped_missing_handle'] = 1;

            return $result;
        }

        if ($this->isBlockedByShopifyMissingDraft($product)) {
            $result['skipped_blocked'] = 1;

            return $result;
        }

        try {
            $productId = $this->resolveProductId($product);
            if (! $productId) {
                throw new \RuntimeException('Unable to resolve Shopify product ID for handle.');
            }

            $details = $this->productDetails($product, null, $productId);
            $result['warnings'] = $this->updateImages($product, $productId, [], $details);
            $this->applyImageSyncConfirmation($result);
        } catch (\Throwable $e) {
            $result['failed'] = 1;
            $result['failures'][] = [
                'product_id' => $product->id,
                'reason' => 'exception',
                'details' => $e->getMessage(),
            ];

            logger()->error('Shopify import image sync failed.', [
                'product_id' => $product->id,
                'handle' => $product->handle,
                'message' => $e->getMessage(),
            ]);
        }

        return $result;
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array{
     *   updated:int,
     *   updated_product_ids:array<int, int>,
     *   skipped_missing_handle:int,
     *   skipped_blocked:int,
     *   failed:int,
     *   warnings:array<int, array{product_id:int, warning:string}>,
     *   failures:array<int, array{product_id:int, reason:string, details:string|null}>
     * }
     */
    public function syncComplementaryProducts(Collection $products, ?int $userId = null): array
    {
        $updated = 0;
        $updatedProductIds = [];
        $skippedMissingHandle = 0;
        $skippedBlocked = 0;
        $failed = 0;
        $warnings = [];
        $failures = [];

        foreach ($products as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            if (! $product->handle) {
                $skippedMissingHandle++;

                continue;
            }

            if ($this->isBlockedByShopifyMissingDraft($product)) {
                $skippedBlocked++;

                continue;
            }

            try {
                $warnings = array_merge(
                    $warnings,
                    $this->updateProduct(
                        $product,
                        [self::SYNC_SCOPE_METAFIELDS],
                        [self::CORE_FIELD_COMPLEMENTARY_PRODUCTS]
                    )
                );
                $updated++;
                $updatedProductIds[] = $product->id;
            } catch (\Throwable $e) {
                $failed++;
                $failures[] = [
                    'product_id' => $product->id,
                    'reason' => 'exception',
                    'details' => $e->getMessage(),
                ];
                logger()->error('Shopify complementary sync failed.', [
                    'product_id' => $product->id,
                    'handle' => $product->handle,
                    'message' => $e->getMessage(),
                    'user_id' => $userId,
                ]);
            }
        }

        return [
            'updated' => $updated,
            'updated_product_ids' => $updatedProductIds,
            'skipped_missing_handle' => $skippedMissingHandle,
            'skipped_blocked' => $skippedBlocked,
            'failed' => $failed,
            'warnings' => $warnings,
            'failures' => $failures,
        ];
    }

    /**
     * @return array<int, array{product_id:int, warning:string}>
     */
    // private function updateProduct(Product $product): array
    // {
    //     $warnings = [];
    //     $productId = $this->resolveShopifyId($product->handle);
    //     if (!$productId) {
    //         throw new \RuntimeException('Unable to resolve Shopify product ID for handle.');
    //     }

    //     [$primaryRow, $variantRows, $imageRows] = $this->loadRows($product);
    //     $primaryData = $primaryRow?->data ?? [];

    //     $title = $this->valueFromRow($primaryData, HeaderStore::TITLE, $product->title);
    //     $vendor = $this->valueFromRow($primaryData, HeaderStore::VENDOR, $product->vendor);
    //     $productType = $this->valueFromRow($primaryData, HeaderStore::TYPE, $product->type);
    //     $bodyHtml = $this->valueFromRow($primaryData, HeaderStore::BODY_HTML, $product->body_html);
    //     $statusRaw = $this->valueFromRow($primaryData, HeaderStore::STATUS, $product->status ?? 'draft');
    //     $tagsRaw = $this->valueFromRow($primaryData, HeaderStore::TAGS, $product->tags);

    //     // IMPORTANT: Product Category from CSV can be name OR GID.
    //     $productCategory = $this->valueFromRow($primaryData, HeaderStore::PRODUCT_CATEGORY, null);
    //     if ($productCategory !== null) {
    //         $productCategory = $this->normalizeSingleAcceptedValue(HeaderStore::PRODUCT_CATEGORY, $productCategory) ?? $productCategory;
    //     }

    //     $input = [
    //         'id' => $productId,
    //     ];

    //     if ($title !== null) {
    //         $input['title'] = $title;
    //     }
    //     if ($vendor !== null) {
    //         $input['vendor'] = $vendor;
    //     }
    //     if ($productType !== null) {
    //         $input['productType'] = $productType;
    //     }
    //     if ($bodyHtml !== null) {
    //         $input['descriptionHtml'] = $bodyHtml;
    //     }
    //     if ($tagsRaw !== null) {
    //         $input['tags'] = TagNormalizer::parseTokens((string) $tagsRaw);
    //     }
    //     if ($statusRaw !== null) {
    //         $input['status'] = $this->mapStatus((string) $statusRaw);
    //     }

    //     // SEO
    //     if ($primaryRow) {
    //         $seoTitle = $this->nullIfEmpty($primaryRow->get(HeaderStore::SEO_TITLE, ''));
    //         $seoDescription = $this->nullIfEmpty($primaryRow->get(HeaderStore::SEO_DESCRIPTION, ''));
    //         if ($seoTitle !== null || $seoDescription !== null) {
    //             $input['seo'] = [
    //                 'title' => $seoTitle,
    //                 'description' => $seoDescription,
    //             ];
    //         }
    //     }

    //     /**
    //      * ✅ KEY FIX #1:
    //      * Resolve and set taxonomy category in the SAME productUpdate call,
    //      * so that by the time we update metafields we already have category context.
    //      */
    //     $resolvedCategoryGid = $this->resolveProductCategoryGid($product, $productCategory, $productType);
    //     if ($resolvedCategoryGid !== null) {
    //         $candidates = $this->taxonomyIdCandidates($resolvedCategoryGid);
    //         if (!empty($candidates)) {
    //             // Modern Shopify expects ProductInput.category to be an ID STRING
    //             $input['category'] = $candidates[0];
    //         }
    //     }

    //     // Product update (with category included when possible)
    //     $data = $this->graphql($this->productUpdateMutation(), [
    //         'input' => $input,
    //     ]);

    //     $errors = data_get($data, 'productUpdate.userErrors', []);
    //     if (is_array($errors) && !empty($errors)) {
    //         $messages = $this->formatUserErrors($errors);

    //         // If category input is not supported / rejected, fallback to attemptCategoryUpdate
    //         if (
    //             $resolvedCategoryGid !== null
    //             && $this->isUnsupportedCategoryInputMessage($messages)
    //         ) {
    //             $this->categoryGraphqlSupported = false;
    //             $warnings = array_merge(
    //                 $warnings,
    //                 $this->attemptCategoryUpdate($product, $productId, $resolvedCategoryGid, $productType)
    //             );

    //             // Retry productUpdate WITHOUT category
    //             unset($input['category']);
    //             $data = $this->graphql($this->productUpdateMutation(), [
    //                 'input' => $input,
    //             ]);

    //             $errors = data_get($data, 'productUpdate.userErrors', []);
    //             if (is_array($errors) && !empty($errors)) {
    //                 $messages = $this->formatUserErrors($errors);
    //                 throw new \RuntimeException($messages !== '' ? $messages : 'Shopify rejected the update.');
    //             }
    //         } else {
    //             throw new \RuntimeException($messages !== '' ? $messages : 'Shopify rejected the update.');
    //         }
    //     }

    //     // Fetch latest details after update
    //     $details = $this->productByHandleDetails($product->handle);
    //     $currentCategoryId = trim((string) data_get($details, 'category.id', ''));
    //     if ($currentCategoryId === '') {
    //         $currentCategoryId = trim((string) data_get($details, 'productCategory.productTaxonomyNode.id', ''));
    //     }
    //     $currentCategoryName = trim((string) data_get($details, 'category.name', ''));
    //     if ($currentCategoryName === '') {
    //         $currentCategoryName = trim((string) data_get($details, 'productCategory.productTaxonomyNode.fullName', ''));
    //     }

    //     // Collect existing metafields directly from Shopify to help with reference fallback
    //     $shopifyRawMetafields = $this->productMetafieldRawValuesByHandle($product->handle);

    //     // Update metafields
    //     if ($primaryRow) {
    //         $warnings = array_merge(
    //             $warnings,
    //             $this->updateMetafields(
    //                 $product,
    //                 $productId,
    //                 $primaryData,
    //                 $shopifyRawMetafields,
    //                 $currentCategoryId !== '' ? $currentCategoryId : null,
    //                 $currentCategoryName !== '' ? $currentCategoryName : null
    //             )
    //         );
    //     }

    //     // Variants + inventory
    //     $warnings = array_merge(
    //         $warnings,
    //         $this->updateVariantAndInventory($product, $productId, $variantRows, $details)
    //     );

    //     // Images
    //     $warnings = array_merge(
    //         $warnings,
    //         $this->updateImages($product, $productId, $imageRows, $details)
    //     );

    //     // Coverage warnings (kept as-is)
    //     $warnings = array_merge(
    //         $warnings,
    //         $this->buildSyncCoverageWarnings($product, $primaryData, $variantRows, $imageRows)
    //     );

    //     return $warnings;
    // }

    /**
     * @param  array<int, string>  $coreFields
     * @return array<int, array{product_id:int, warning:string}>
     */
    private function updateProduct(
        Product $product, array $scopes, array $coreFields, ?int $userId = null, ?string $syncBatchId = null,
    ): array {
        $warnings = [];
        $syncSeo = $this->scopeEnabled($scopes, self::SYNC_SCOPE_SEO);
        $syncProduct = $this->scopeEnabled($scopes, self::SYNC_SCOPE_PRODUCT) && ! empty($coreFields);
        $syncVariants = $this->scopeEnabled($scopes, self::SYNC_SCOPE_VARIANTS);
        $syncPrice = $this->scopeEnabled($scopes, self::SYNC_SCOPE_PRICE);
        $syncCompareAt = $this->scopeEnabled($scopes, self::SYNC_SCOPE_COMPARE_AT);
        $syncImages = $this->scopeEnabled($scopes, self::SYNC_SCOPE_IMAGES);
        $selectedMetafieldHeaders = $this->selectedCoreMetafieldHeaders($coreFields);

        $currentHandle = trim((string) ($product->handle ?? ''));
        $targetHandle = trim((string) ($product->desiredHandle() ?? ''));
        $productId = $this->resolveProductId($product);
        if (! $productId) {
            throw new \RuntimeException('Unable to resolve Shopify product ID for handle.');
        }

        [$primaryRow, $variantRows, $imageRows] = $this->loadRows($product);
        $primaryData = $primaryRow?->data ?? [];

        // Prefer current Product model values from the tool; row data is fallback only.
        $title = $this->nullIfEmpty($product->title)
            ?? $this->valueFromRow($primaryData, HeaderStore::TITLE, null);
        // Prefer model value for vendor so UI edits are not overridden by stale imported row data.
        $vendor = $this->nullIfEmpty($product->vendor)
            ?? $this->valueFromRow($primaryData, HeaderStore::VENDOR, null);
        $productType = $this->nullIfEmpty($product->type)
            ?? $this->valueFromRow($primaryData, HeaderStore::TYPE, null);
        $bodyHtml = $this->nullIfEmpty($product->body_html)
            ?? $this->valueFromRow($primaryData, HeaderStore::BODY_HTML, null);
        $statusRaw = $this->nullIfEmpty($product->status)
            ?? $this->valueFromRow($primaryData, HeaderStore::STATUS, 'draft');
        $tagsRaw = $this->nullIfEmpty($product->tags)
            ?? $this->valueFromRow($primaryData, HeaderStore::TAGS, null);
        if ($tagsRaw !== null) {
            $tagsRaw = TagNormalizer::normalizeFromArray(
                app(\App\Services\PersistentProductTags::class)->tagsForProduct($product)
            ) ?? $tagsRaw;
        }

        $productCategory = $this->nullIfEmpty($product->product_category)
            ?? $this->valueFromRow($primaryData, HeaderStore::PRODUCT_CATEGORY, null);
        if ($productCategory !== null) {
            $productCategory = $this->normalizeSingleAcceptedValue(HeaderStore::PRODUCT_CATEGORY, $productCategory) ?? $productCategory;
        }

        // ✅ Resolve category to a Shopify taxonomy GID if possible
        $resolvedCategoryGid = $this->resolveProductCategoryGid($productCategory, $productType);

        // ✅ IMPORTANT FIX:
        // If we resolved a taxonomy GID, inject it into row data BEFORE metafields.
        // This guarantees "hasCategoryContext" becomes true for subtype-constrained metafields
        // even if Shopify details query returns "uncategorized" or lags.
        if ($resolvedCategoryGid !== null) {
            $primaryData[HeaderStore::PRODUCT_CATEGORY] = $resolvedCategoryGid;
        }

        $input = [
            'id' => $productId,
        ];

        if ($syncProduct && $this->coreFieldEnabled($coreFields, self::CORE_FIELD_TITLE) && $title !== null) {
            $input['title'] = $title;
        }
        if ($syncProduct && $this->coreFieldEnabled($coreFields, self::CORE_FIELD_VENDOR) && $vendor !== null) {
            $input['vendor'] = $vendor;
        }
        if ($syncProduct && $this->coreFieldEnabled($coreFields, self::CORE_FIELD_PRODUCT_TYPE) && $productType !== null) {
            $input['productType'] = $productType;
        }
        if ($syncProduct && $this->coreFieldEnabled($coreFields, self::CORE_FIELD_BODY_HTML) && $bodyHtml !== null) {
            $input['descriptionHtml'] = $bodyHtml;
        }
        $pendingTags = null;
        $styleEditDraft = null;
        if (StyleEditSelection::enabled() && $syncProduct && $this->coreFieldEnabled($coreFields, self::CORE_FIELD_TAGS)) {
            $styleEditDraft = NewProductDraft::query()->where('shopify_id', $productId)
                ->whereNotNull('payload->'.StyleEditSelection::KEY)->latest('id')->first();
        }
        if (! $styleEditDraft && $syncProduct && $this->coreFieldEnabled($coreFields, self::CORE_FIELD_TAGS) && $tagsRaw !== null) {
            // Defer age filtering until the mutation-target lock is held with $productId.
            $pendingTags = $this->concurrentShopifyTags($product, $productId, TagNormalizer::parseTokens((string) $tagsRaw));
            $input['tags'] = $pendingTags;
        }
        if ($syncProduct && $this->coreFieldEnabled($coreFields, self::CORE_FIELD_STATUS) && $statusRaw !== null) {
            $mappedStatus = $this->mapStatusForSync((string) $statusRaw);
            if ($mappedStatus === 'ACTIVE' && EngravedBeadConfiguration::fromProduct($product)->participating()) {
                // Engraved publication goes through launch, including shared-source checks.
                $mappedStatus = null;
            }
            if ($mappedStatus !== null) {
                $input['status'] = $mappedStatus;
            }
        }
        $handleChangeRequested = $syncProduct
            && $this->coreFieldEnabled($coreFields, self::CORE_FIELD_HANDLE)
            && $targetHandle !== ''
            && $targetHandle !== $currentHandle;

        logger()->info('Shopify product update prepared', [
            'product_id' => $product->id,
            'current_handle' => $currentHandle,
            'target_handle' => $targetHandle,
            'scopes' => $scopes,
            'core_fields' => $coreFields,
            'handle_change_requested' => $handleChangeRequested,
        ]);

        if ($handleChangeRequested) {
            $input['handle'] = $targetHandle;
        }

        if ($syncSeo) {
            $seoProfiles = $product->styleProfiles()
                ->whereIn('seo_sync_status', ['approved', 'synced'])
                ->latest('seo_updated_at')
                ->latest('id')
                ->get();
            $seoProfile = $seoProfiles->first(fn ($profile) => $this->nullIfEmpty($profile->draft_seo_title) !== null
                || $this->nullIfEmpty($profile->draft_seo_description) !== null
            );
            $seo = $seoProfile ? [
                'title' => $this->nullIfEmpty($seoProfile->draft_seo_title),
                'description' => $this->nullIfEmpty($seoProfile->draft_seo_description),
            ] : [
                'title' => $this->nullIfEmpty($product->seo_title)
                    ?? $this->nullIfEmpty($primaryRow?->get(HeaderStore::SEO_TITLE, '')),
                'description' => $this->nullIfEmpty($product->seo_description)
                    ?? $this->nullIfEmpty($primaryRow?->get(HeaderStore::SEO_DESCRIPTION, '')),
            ];
            $seo = array_filter($seo, fn ($value) => $value !== null);
            if ($seo !== []) {
                $input['seo'] = $seo;
            } elseif ($scopes === [self::SYNC_SCOPE_SEO]) {
                throw new \RuntimeException('No SEO title or description is available to send to Shopify.');
            }
        }

        // ✅ Modern Shopify expects ProductInput.category to be a STRING ID (GID)
        if ($syncProduct && $this->coreFieldEnabled($coreFields, self::CORE_FIELD_CATEGORY) && $resolvedCategoryGid !== null) {
            $candidates = $this->taxonomyIdCandidates($resolvedCategoryGid);
            if (! empty($candidates)) {
                $input['category'] = $candidates[0];
            }
        }

        if ($styleEditDraft) {
            if (StyleEditSelection::looks($product->tags) !== StyleEditSelection::looks($styleEditDraft->tags)) {
                throw new \RuntimeException('Style Edit tags differ between the approved product and its draft. Review the draft before publishing.');
            }
            app(StyleEditPublisher::class)->publish($styleEditDraft, $productId);
            $persistent = app(\App\Services\PersistentProductTags::class);
            $persistentTags = TagNormalizer::normalizeFromArray([
                ...$persistent->additionalTokens($product),
                ...$persistent->engravedTokens($product),
                ...$persistent->additionalTokens($styleEditDraft),
                ...$persistent->engravedTokens($styleEditDraft),
            ]);
            if ($persistentTags !== null) {
                app(AdditionalProductTags::class)->appendToExistingProduct(
                    $productId,
                    $persistentTags,
                    $product,
                );
            }
            $product->tags = $persistent->mergeIntoTags($product->tags, $product);
            $product->saveQuietly();
            $styleEditDraft->tags = $persistent->mergeIntoTags($styleEditDraft->tags, $styleEditDraft);
            NewProductDraft::withoutEvents(fn () => $styleEditDraft->save());
        }

        if (count($input) > 1) {
            $sendProductUpdate = function (array $mutationInput, ?callable $beforeRequest) use ($product): array {
                logger()->info('Shopify mutation executed', [
                    'origin' => 'products',
                    'product_id' => $product->id,
                    'mutation' => 'productUpdate',
                    'fields' => array_values(array_diff(array_keys($mutationInput), ['id'])),
                ], $beforeRequest);

                return $this->graphql($this->productUpdateMutation(), [
                    'input' => $mutationInput,
                    'includeSeo' => isset($mutationInput['seo']),
                ]);
            };

            $runMutations = function (array $mutationInput, ?callable $beforeRequest = null) use (
                $sendProductUpdate,
                &$warnings,
                $syncProduct,
                $coreFields,
                $resolvedCategoryGid,
                $product,
                $productId,
                $productType,
            ): array {
                $data = $sendProductUpdate($mutationInput, $beforeRequest);
                $errors = data_get($data, 'productUpdate.userErrors', []);
                if (is_array($errors) && ! empty($errors)) {
                    $messages = $this->formatUserErrors($errors);

                    if ($syncProduct && $this->coreFieldEnabled($coreFields, self::CORE_FIELD_CATEGORY) && $resolvedCategoryGid !== null && $this->isUnsupportedCategoryInputMessage($messages)) {
                        $this->categoryGraphqlSupported = false;

                        $warnings = array_merge(
                            $warnings,
                            $this->attemptCategoryUpdate($product, $productId, $resolvedCategoryGid, $productType)
                        );

                        unset($mutationInput['category']);
                        if (isset($mutationInput['tags'])) {
                            $mutationInput['tags'] = app(NewInTagExpirationService::class)->filterOutboundTags(
                                $product,
                                $mutationInput['tags'],
                                resolvedProductGid: $productId,
                            );
                        }
                        $data = $sendProductUpdate($mutationInput, $beforeRequest);
                        $errors = data_get($data, 'productUpdate.userErrors', []);
                        if (is_array($errors) && ! empty($errors)) {
                            $messages = $this->formatUserErrors($errors);
                            throw new \RuntimeException($messages !== '' ? $messages : 'Shopify rejected the update.');
                        }
                    } else {
                        throw new \RuntimeException($messages !== '' ? $messages : 'Shopify rejected the update.');
                    }
                }

                return [$data, $mutationInput];
            };

            if (array_key_exists('tags', $input)) {
                [$data, $input] = app(NewInTagExpirationService::class)->withGuardedTagMutation(
                    $productId,
                    array_values((array) $input['tags']),
                    function (array $filteredTags, ?callable $beforeRequest) use ($runMutations, $input): array {
                        $input['tags'] = array_values($filteredTags);

                        return $runMutations($input, $beforeRequest);
                    },
                    $product,
                );
            } else {
                [$data, $input] = $runMutations($input);
            }

            if (isset($input['seo'])) {
                foreach ($input['seo'] as $field => $value) {
                    if (data_get($data, 'productUpdate.product.id') !== $productId
                        || data_get($data, "productUpdate.product.seo.{$field}") !== $value) {
                        throw new \RuntimeException("Shopify did not confirm the requested SEO {$field}.");
                    }
                }

                foreach ($seoProfiles as $profile) {
                    $draftSeo = array_filter([
                        'title' => $this->nullIfEmpty($profile->draft_seo_title),
                        'description' => $this->nullIfEmpty($profile->draft_seo_description),
                    ], fn ($value) => $value !== null);
                    if ($draftSeo === $input['seo']) {
                        app(StyleProfileSeoTimelineService::class)->markSynced($profile, $userId, $syncBatchId);
                    }
                }
            }

            if ($handleChangeRequested) {
                $remoteHandle = trim((string) data_get($data, 'productUpdate.product.handle', ''));

                logger()->info('Shopify handle update response', [
                    'product_id' => $product->id,
                    'current_handle' => $currentHandle,
                    'target_handle' => $targetHandle,
                    'remote_handle' => $remoteHandle,
                ]);

                if ($remoteHandle === '' || $remoteHandle !== $targetHandle) {
                    throw new \RuntimeException(
                        "Shopify did not confirm the requested handle change. Expected '{$targetHandle}', got '".($remoteHandle !== '' ? $remoteHandle : 'empty')."'."
                    );
                }
            }

            if (isset($input['tags']) && is_array($input['tags'])) {
                $beforeTags = TagNormalizer::parseTokens((string) ($product->getOriginal('tags') ?? $product->tags ?? ''));
                if ($beforeTags !== array_values($input['tags'])) {
                    app(ShopYourVibeSorting::class)->reconcileMembershipTags(
                        $productId,
                        $beforeTags,
                        array_values($input['tags']),
                    );
                }
            }
        }

        if ($scopes === [self::SYNC_SCOPE_SEO]) {
            return $warnings;
        }

        // 2) Fetch latest details
        $detailsHandle = $handleChangeRequested ? $targetHandle : $currentHandle;
        $details = $this->productDetails($product, $detailsHandle, $productId);

        $currentCategoryId = trim((string) data_get($details, 'category.id', ''));
        if ($currentCategoryId === '') {
            $currentCategoryId = trim((string) data_get($details, 'productCategory.productTaxonomyNode.id', ''));
        }

        $currentCategoryName = trim((string) data_get($details, 'category.name', ''));
        if ($currentCategoryName === '') {
            $currentCategoryName = trim((string) data_get($details, 'productCategory.productTaxonomyNode.fullName', ''));
        }

        // 3) Pull current metafields from Shopify for fallback reference support
        $shopifyRawMetafields = $this->productMetafieldRawValues($product, $detailsHandle, $productId);

        if ($handleChangeRequested) {
            $this->handleService->promoteApprovedHandle($product);
            logger()->info('Shopify handle update promoted locally', [
                'product_id' => $product->id,
                'old_handle' => $currentHandle,
                'new_handle' => $targetHandle,
            ]);
        }

        // Metafields are sent only for headers named in the approved field list.
        if ($selectedMetafieldHeaders !== [] && $primaryRow) {
            $metafieldRowData = [];
            foreach ($selectedMetafieldHeaders as $header) {
                $metafieldValue = $this->selectedCoreMetafieldValue($product, $primaryData, $header);
                if ($metafieldValue === null) {
                    continue;
                }

                $metafieldRowData[$header] = $metafieldValue;
            }

            if (array_key_exists(HeaderStore::PRODUCT_CATEGORY, $primaryData)) {
                $metafieldRowData[HeaderStore::PRODUCT_CATEGORY] = $primaryData[HeaderStore::PRODUCT_CATEGORY];
            }

            $warnings = array_merge(
                $warnings,
                $this->updateMetafields(
                    $product,
                    $productId,
                    $metafieldRowData,
                    $shopifyRawMetafields,
                    $currentCategoryId !== '' ? $currentCategoryId : null,
                    $currentCategoryName !== '' ? $currentCategoryName : null
                )
            );
        }

        // 5) Variant fields are approved one by one. Price and compare-at stay separate scopes.
        // Inventory quantities, tracking, and policy are never written from this path.
        $variantFields = array_values(array_intersect($coreFields, self::availableVariantFields()));
        if ($syncVariants && $variantFields !== []) {
            $warnings = array_merge(
                $warnings,
                $this->updateVariantAndInventory($product, $productId, $variantRows, $details, $syncPrice, $syncCompareAt, $variantFields)
            );
        } elseif ($syncPrice || $syncCompareAt) {
            $warnings = array_merge(
                $warnings,
                $this->updateVariantPrices($product, $productId, $syncPrice, $syncCompareAt)
            );
        }

        // 6) Images
        if ($syncImages) {
            $imageWarnings = $this->updateImages($product, $productId, $imageRows, $details);
            $this->imageOutcomes[$product->id]['photographs'] = $imageWarnings === [] ? 'verified' : 'incomplete';
            $this->imageOutcomes[$product->id]['photograph_warnings'] = $imageWarnings;
            if (collect($imageWarnings)->contains(fn (array $warning): bool => $warning['processing'] ?? false)) {
                $this->imageOutcomes[$product->id]['photographs'] = 'processing';

                return array_merge($warnings, array_values(array_filter($imageWarnings, fn (array $warning): bool => ! ($warning['processing'] ?? false))));
            }
            $warnings = array_merge(
                $warnings,
                $imageWarnings
            );
            $altMessages = $this->publishApprovedImageAlt(
                $product->fresh() ?? $product, $imageWarnings,
                onlyAltApprovedWithPhotograph: ! $product->isApprovedByTwo(),
            );
            $parts = [];
            if ($imageWarnings !== []) {
                $parts[] = 'Photograph synchronization incomplete: '.collect($imageWarnings)->pluck('warning')->implode(' ');
            }
            if ($altMessages !== []) {
                $parts[] = 'Image Alt Text: '.implode(' ', $altMessages);
            }
            if ($parts !== []) {
                throw new \RuntimeException(implode(' ', $parts));
            }
        }

        if ($syncImages) {
            $variantWarnings = $this->syncVariantMediaAssignments($product, $productId, $variantRows);
            $this->imageOutcomes[$product->id]['variant_associations'] = $variantWarnings === [] ? 'verified_or_unmapped_preserved' : 'needs_review';
            $warnings = array_merge(
                $warnings,
                $variantWarnings
            );
            if ($variantWarnings !== []) {
                throw new \RuntimeException('Variant image synchronization incomplete: '.collect($variantWarnings)->pluck('warning')->implode(' '));
            }
        }

        // 7) Coverage warnings
        if ($syncProduct) {
            $warnings = array_merge(
                $warnings,
                $this->buildSyncCoverageWarnings($product, $primaryData, $variantRows, $imageRows)
            );
        }

        return $warnings;
    }

    /**
     * @return array<int, array{product_id:int, warning:string}>
     */
    private function updateMetafields(
        Product $product,
        string $productId,
        array $rowData,
        array $shopifyRawValues = [],
        ?string $currentCategoryId = null,
        ?string $currentCategoryName = null
    ): array {
        $warnings = [];
        $payload = $this->metafieldsFromRow(
            $product,
            $productId,
            $rowData,
            $warnings,
            $shopifyRawValues,
            $currentCategoryId,
            $currentCategoryName
        );
        $metafields = $payload['inputs'];
        $indexMap = $payload['indexMap'];
        if (empty($metafields)) {
            return $warnings;
        }

        $data = $this->graphql($this->metafieldsSetMutation(), [
            'metafields' => $metafields,
        ]);

        $errors = data_get($data, 'metafieldsSet.userErrors', []);
        if (is_array($errors) && ! empty($errors)) {
            foreach ($errors as $error) {
                $field = $error['field'] ?? null;
                $index = null;
                if (is_array($field) && isset($field[1]) && is_numeric($field[1])) {
                    $index = (int) $field[1];
                }
                $meta = $index !== null ? ($indexMap[$index] ?? null) : null;
                $label = $meta
                    ? "{$meta['header']} ({$meta['namespace']}.{$meta['key']})"
                    : 'metafield';

                $message = $error['message'] ?? 'Unknown error';
                $warnings[] = [
                    'product_id' => $product->id,
                    'warning' => "{$label}: {$message}",
                ];
            }
        }

        return $warnings;
    }

    private function metafieldsFromRow(
        Product $product,
        string $productId,
        array $rowData,
        array &$warnings,
        array $shopifyRawValues = [],
        ?string $currentCategoryId = null,
        ?string $currentCategoryName = null
    ): array {
        $definitions = ShopifyMetafield::query()
            ->where('import_id', $product->import_id)
            ->get()
            ->groupBy(fn (ShopifyMetafield $field) => "{$field->namespace}.{$field->key}");

        $existingRawValues = ShopifyMetafield::query()
            ->where('import_id', $product->import_id)
            ->where('handle', $product->handle)
            ->get()
            ->mapWithKeys(fn (ShopifyMetafield $field): array => [
                "{$field->namespace}.{$field->key}" => (string) ($field->value ?? ''),
            ]);

        $existingRawValues = $existingRawValues->merge($shopifyRawValues);

        $hasShopifyCategoryContext = $this->hasCategoryContext($currentCategoryId, $currentCategoryName);

        $inputs = [];
        $indexMap = [];

        foreach ($rowData as $header => $value) {
            if ($header === HeaderStore::SIBLINGS) {
                continue;
            }

            $identifier = $this->metafieldIdentifierFromHeader((string) $header);
            if (! $identifier) {
                continue;
            }

            $lookup = $identifier['namespace'].'.'.$identifier['key'];

            $stringValue = is_scalar($value) ? trim((string) $value) : '';
            if ($stringValue === '') {
                continue;
            }

            $type = $definitions->get($lookup)?->first()?->type;
            if (! $type) {
                $type = $this->fallbackMetafieldType($header, $stringValue);
            }
            if (! $type) {
                continue;
            }

            if ($this->isSubtypeConstrainedShopifyMetafield($identifier['namespace'], $identifier['key'])) {
                // For constrained Shopify taxonomy metafields, trust the actual current Shopify category.
                if (! $hasShopifyCategoryContext) {
                    $warnings[] = [
                        'product_id' => $product->id,
                        'warning' => "Skipped metafield {$lookup}: missing Shopify taxonomy category on the product.",
                    ];

                    continue;
                }

                if (! $this->categorySupportsSubtypeConstrainedMetafield($identifier['namespace'], $identifier['key'], $currentCategoryId, $currentCategoryName)) {
                    // Gift Cards products should sync without noise even if jewelry-only CSV fields are present.
                    if (
                        $this->isGiftCardsCategoryContext($currentCategoryId, $currentCategoryName)
                        && $this->isJewelryOnlyShopifyMetafield($identifier['namespace'], $identifier['key'])
                    ) {
                        continue;
                    }

                    $categoryLabel = $this->categoryContextLabel($currentCategoryId, $currentCategoryName);
                    $warnings[] = [
                        'product_id' => $product->id,
                        'warning' => "Skipped metafield {$lookup}: product category '{$categoryLabel}' is not compatible with this Shopify taxonomy metafield.",
                    ];

                    continue;
                }
            }

            $stringValue = $this->normalizeMetafieldInputFromAccepted((string) $header, $stringValue, $type);

            $formatted = $this->formatMetafieldValue(
                $type,
                $stringValue,
                is_string($existingRawValues->get($lookup)) ? $existingRawValues->get($lookup) : null,
                $lookup,
                (string) $header
            );

            if ($formatted === null) {
                if ($this->isReferenceType($type)) {
                    $warnings[] = [
                        'product_id' => $product->id,
                        'warning' => "Skipped metafield {$lookup}: unable to resolve reference value to a Shopify GID.",
                    ];
                }

                continue;
            }

            $inputs[] = [
                'ownerId' => $productId,
                'namespace' => $identifier['namespace'],
                'key' => $identifier['key'],
                'type' => $type,
                'value' => $formatted,
            ];

            $indexMap[count($inputs) - 1] = [
                'header' => (string) $header,
                'namespace' => $identifier['namespace'],
                'key' => $identifier['key'],
            ];
        }

        return [
            'inputs' => $inputs,
            'indexMap' => $indexMap,
        ];
    }

    private function resolveShopifyId(string $handle): ?string
    {
        $data = $this->graphql($this->productByHandleQuery(), [
            'handle' => $handle,
        ]);

        return data_get($data, 'productByHandle.id');
    }

    private function resolveProductId(Product $product): ?string
    {
        $existingId = trim((string) ($product->shopify_id ?? ''));
        if ($existingId !== '') {
            return $existingId;
        }

        $handle = trim((string) ($product->handle ?? ''));
        if ($handle === '') {
            return null;
        }

        return $this->resolveShopifyId($handle);
    }

    private function productByHandleDetails(string $handle): array
    {
        $data = $this->graphql($this->productByHandleDetailsQuery(), [
            'handle' => $handle,
        ]);

        return data_get($data, 'productByHandle', []) ?: [];
    }

    private function productByIdDetails(string $id): array
    {
        $data = $this->graphql($this->productByIdDetailsQuery(), [
            'id' => $id,
        ]);

        return data_get($data, 'product', []) ?: [];
    }

    private function productDetails(Product $product, ?string $handleOverride = null, ?string $productIdOverride = null): array
    {
        $productId = trim((string) ($productIdOverride ?? $product->shopify_id ?? ''));
        if ($productId !== '') {
            return $this->productByIdDetails($productId);
        }

        $handle = trim((string) ($handleOverride ?: $product->handle));

        return $handle !== '' ? $this->productByHandleDetails($handle) : [];
    }

    /**
     * @return array<string, string>
     */
    private function productMetafieldRawValuesByHandle(string $handle): array
    {
        $data = $this->graphql($this->productByHandleMetafieldsQuery(), [
            'handle' => $handle,
        ]);

        $nodes = data_get($data, 'productByHandle.metafields.nodes', []);
        if (! is_array($nodes) || empty($nodes)) {
            return [];
        }

        $map = [];
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $namespace = trim((string) ($node['namespace'] ?? ''));
            $key = trim((string) ($node['key'] ?? ''));
            $value = (string) ($node['value'] ?? '');
            if ($namespace === '' || $key === '' || $value === '') {
                continue;
            }

            $map["{$namespace}.{$key}"] = $value;
        }

        return $map;
    }

    /**
     * @return array<string, string>
     */
    private function productMetafieldRawValuesById(string $id): array
    {
        $data = $this->graphql($this->productByIdMetafieldsQuery(), [
            'id' => $id,
        ]);

        $nodes = data_get($data, 'product.metafields.nodes', []);
        if (! is_array($nodes) || empty($nodes)) {
            return [];
        }

        $map = [];
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $namespace = trim((string) ($node['namespace'] ?? ''));
            $key = trim((string) ($node['key'] ?? ''));
            $value = (string) ($node['value'] ?? '');
            if ($namespace === '' || $key === '' || $value === '') {
                continue;
            }

            $map["{$namespace}.{$key}"] = $value;
        }

        return $map;
    }

    /**
     * @return array<string, string>
     */
    private function productMetafieldRawValues(Product $product, ?string $handleOverride = null, ?string $productIdOverride = null): array
    {
        $productId = trim((string) ($productIdOverride ?? $product->shopify_id ?? ''));
        if ($productId !== '') {
            return $this->productMetafieldRawValuesById($productId);
        }

        $handle = trim((string) ($handleOverride ?: $product->handle));

        return $handle !== '' ? $this->productMetafieldRawValuesByHandle($handle) : [];
    }

    /**
     * @return array<int, array{product_id:int, warning:string}>
     */
    /**
     * Send only the selected commerce fields. Inventory and SKU stay unchanged.
     *
     * @return array<int, array{product_id:int, warning:string}>
     */
    private function updateVariantPrices(Product $product, string $productId, bool $syncPrice = true, bool $syncCompareAt = false): array
    {
        $label = match (true) {
            $syncPrice && $syncCompareAt => 'Price and compare-at price',
            $syncCompareAt => 'Compare-at price',
            default => 'Price',
        };
        $variants = [];
        foreach ($product->variants()->orderBy('id')->get() as $variant) {
            $shopifyVariantId = trim((string) $variant->shopify_id);
            if ($shopifyVariantId === '') {
                continue;
            }

            $payload = ['id' => $shopifyVariantId];
            if ($syncPrice && $variant->price !== null && trim((string) $variant->price) !== '') {
                $payload['price'] = number_format((float) $variant->price, 2, '.', '');
            }
            if ($syncCompareAt && $variant->compare_at_price !== null && trim((string) $variant->compare_at_price) !== '') {
                $payload['compareAtPrice'] = number_format((float) $variant->compare_at_price, 2, '.', '');
            }
            if (count($payload) === 1) {
                continue;
            }

            $variants[] = $payload;
        }

        if ($variants === []) {
            return [[
                'product_id' => $product->id,
                'warning' => $label.': no Shopify variant with a local value was available to update.',
            ]];
        }

        $data = $this->graphql($this->variantsBulkUpdateMutation(), [
            'productId' => $productId,
            'variants' => $variants,
        ]);

        $errors = data_get($data, 'productVariantsBulkUpdate.userErrors', []);
        if (! is_array($errors) || $errors === []) {
            return [];
        }

        $messages = $this->formatUserErrors($errors);

        return [[
            'product_id' => $product->id,
            'warning' => $label.': '.($messages !== '' ? $messages : 'Shopify rejected the update.'),
        ]];
    }

    private function updateVariantAndInventory(
        Product $product,
        string $productId,
        array $rowDataList,
        array $details,
        bool $syncPrice = false,
        bool $syncCompareAt = false,
        array $variantFields = []
    ): array {
        $warnings = [];
        $primaryRow = ShopifyRow::query()
            ->where('import_id', $product->import_id)
            ->where('handle', $product->handle)
            ->where('row_type', 'product_primary')
            ->first();
        $primaryRowData = is_array($primaryRow?->data) ? $primaryRow->data : [];
        $primaryCostPerItem = $this->valueFromRow($primaryRowData, HeaderStore::COST_PER_ITEM, null);
        $primaryWeightUnit = $this->valueFromRow($primaryRowData, HeaderStore::VARIANT_WEIGHT_UNIT, null);
        $primaryGrams = $this->valueFromRow($primaryRowData, HeaderStore::VARIANT_GRAMS, null);
        logger()->info('Shopify variant/inventory update entry', [
            'product_id' => $product->id,
            'handle' => $product->handle,
            'row_data_count' => count($rowDataList),
            'has_primary_cost_per_item' => $primaryCostPerItem !== null,
            'primary_cost_per_item' => $primaryCostPerItem,
            'primary_weight_unit' => $primaryWeightUnit,
            'primary_grams' => $primaryGrams,
        ]);

        $localVariantsOrdered = $product->variants()->orderBy('id')->get()->values();
        $variantSources = $this->buildVariantSources($rowDataList, $localVariantsOrdered);
        if (empty($variantSources)) {
            return $warnings;
        }

        $syncSku = in_array(self::VARIANT_FIELD_SKU, $variantFields, true);
        $syncBarcode = in_array(self::VARIANT_FIELD_BARCODE, $variantFields, true);
        $syncOptions = in_array(self::VARIANT_FIELD_OPTIONS, $variantFields, true);
        $syncWeight = in_array(self::VARIANT_FIELD_WEIGHT, $variantFields, true);
        $syncCost = in_array(self::VARIANT_FIELD_COST, $variantFields, true);

        if ($syncOptions) {
            $details = $this->syncShopifyProductOptionsForVariants($product, $productId, $variantSources, $details, $warnings);
            $details = $this->createMissingShopifyVariants(
                $product,
                $productId,
                $variantSources,
                $details,
                $primaryCostPerItem,
                $primaryWeightUnit,
                $primaryGrams,
                $warnings,
                $syncSku,
                $syncBarcode,
                $syncWeight,
                $syncCost,
                $syncPrice,
                $syncCompareAt
            );
        }

        $variantNodes = data_get($details, 'variants.nodes', []);
        if (! is_array($variantNodes) || empty($variantNodes)) {
            return $warnings;
        }

        $variantNodesOrdered = array_values(array_filter($variantNodes, fn ($node) => is_array($node) && ! empty($node['id'])));
        $shopifyVariantsBySku = [];
        $shopifyVariantsBySignature = [];
        foreach ($variantNodesOrdered as $variantNode) {
            $sku = trim((string) ($variantNode['sku'] ?? ''));
            if ($sku !== '') {
                $shopifyVariantsBySku[$sku] = $variantNode;
            }

            $signature = $this->variantOptionSignatureFromNode($variantNode);
            if ($signature !== '') {
                $shopifyVariantsBySignature[$signature] = $variantNode;
            }
        }

        $variantInputs = [];

        foreach ($variantSources as $rowIndex => $variantSource) {
            $rowData = $variantSource['row'];
            $localVariant = $variantSource['local'];
            logger()->info('Shopify variant row data keys', [
                'product_id' => $product->id,
                'handle' => $product->handle,
                'row_index' => $rowIndex,
                'row_keys' => array_keys($rowData),
                'expected_variant_price_key' => HeaderStore::VARIANT_PRICE,
                'expected_weight_unit_key' => HeaderStore::VARIANT_WEIGHT_UNIT,
                'expected_grams_key' => HeaderStore::VARIANT_GRAMS,
                'expected_cost_key' => HeaderStore::COST_PER_ITEM,
            ]);

            $desiredSku = $this->variantDesiredValue($localVariant, $rowData, 'sku', HeaderStore::VARIANT_SKU);
            $desiredOptionValues = $this->variantOptionValuesFromSource($rowData, $localVariant);
            $desiredSignature = $this->variantOptionSignature($desiredOptionValues);

            $variantNode = $desiredSku !== null
                ? ($shopifyVariantsBySku[$desiredSku] ?? null)
                : null;

            if ($variantNode === null && $desiredSignature !== '') {
                $variantNode = $shopifyVariantsBySignature[$desiredSignature] ?? null;
            }

            if ($variantNode === null) {
                $variantNode = $variantNodesOrdered[$rowIndex] ?? null;
            }

            if (! $variantNode) {
                continue;
            }

            $variantId = $variantNode['id'] ?? null;

            if ($variantId) {
                $input = ['id' => $variantId];
                $inventoryItemInput = [];

                // Variant Price from row data is the source of truth for Shopify variant price.
                $rowVariantPriceRaw = $this->valueFromRow($rowData, HeaderStore::VARIANT_PRICE, null);
                $localVariantPriceRaw = $localVariant?->price;
                // Prefer local variant value from the editor; row value is fallback.
                $priceRaw = $localVariantPriceRaw ?? $rowVariantPriceRaw;
                $price = $this->normalizeNumeric($priceRaw);
                logger()->info('Shopify variant price resolution', [
                    'product_id' => $product->id,
                    'handle' => $product->handle,
                    'row_index' => $rowIndex,
                    'variant_id' => $variantId,
                    'lookup_sku' => $desiredSku,
                    'desired_sku' => $desiredSku,
                    'local_variant_price' => $localVariantPriceRaw,
                    'row_variant_price' => $rowVariantPriceRaw,
                    'price_source' => $localVariantPriceRaw !== null ? 'local.variant.price' : 'row.variant_price',
                    'resolved_price_raw' => $priceRaw,
                    'resolved_price_numeric' => $price,
                ]);

                $compareAtRaw = $localVariant?->compare_at_price;
                if ($compareAtRaw === null) {
                    $compareAtRaw = $this->valueFromRow($rowData, HeaderStore::VARIANT_COMPARE_AT, null);
                }
                $compareAt = $this->normalizeNumeric($compareAtRaw);
                $weightUnit = $this->valueFromRow(
                    $rowData,
                    HeaderStore::VARIANT_WEIGHT_UNIT,
                    $localVariant?->weight_unit ?? $primaryWeightUnit
                );
                $barcode = $this->valueFromRow($rowData, HeaderStore::VARIANT_BARCODE, $localVariant?->barcode);
                $grams = $this->normalizeNumeric(
                    $this->valueFromRow($rowData, HeaderStore::VARIANT_GRAMS, $localVariant?->weight ?? $primaryGrams)
                );
                logger()->info('Shopify variant weight resolution', [
                    'product_id' => $product->id,
                    'handle' => $product->handle,
                    'row_index' => $rowIndex,
                    'variant_id' => $variantId,
                    'row_weight_unit' => $this->valueFromRow($rowData, HeaderStore::VARIANT_WEIGHT_UNIT, null),
                    'local_weight_unit' => $localVariant?->weight_unit,
                    'primary_weight_unit' => $primaryWeightUnit,
                    'resolved_weight_unit' => $weightUnit,
                    'row_grams' => $this->valueFromRow($rowData, HeaderStore::VARIANT_GRAMS, null),
                    'local_grams' => $localVariant?->weight,
                    'primary_grams' => $primaryGrams,
                    'resolved_grams' => $grams,
                ]);

                $optionValues = $this->variantOptionValuesFromSource($rowData, $localVariant, $variantNode);

                if ($syncSku && $desiredSku !== null) {
                    $inventoryItemInput['sku'] = $desiredSku;
                    // Keep Shopify Variant Barcode aligned with Variant SKU.
                    $barcode = $desiredSku;
                }
                if ($syncPrice && $price !== null) {
                    $input['price'] = number_format($price, 2, '.', '');
                }
                if ($syncCompareAt && $compareAt !== null) {
                    $input['compareAtPrice'] = number_format($compareAt, 2, '.', '');
                }
                if (($syncBarcode || $syncSku) && $barcode !== null && trim((string) $barcode) !== '') {
                    $input['barcode'] = (string) $barcode;
                }
                if ($syncOptions && ! empty($optionValues)) {
                    $input['optionValues'] = $optionValues;
                }
                if ($syncWeight && ($grams !== null || $weightUnit !== null)) {
                    $unit = $this->mapWeightUnit($weightUnit);
                    $inventoryItemInput['measurement'] = [
                        'weight' => [
                            'unit' => $unit,
                            'value' => $grams !== null ? $this->weightFromGrams($grams, $unit) : 0.0,
                        ],
                    ];
                } elseif ($syncWeight) {
                    logger()->warning('Shopify variant weight skipped (no grams and no weight unit)', [
                        'product_id' => $product->id,
                        'handle' => $product->handle,
                        'row_index' => $rowIndex,
                        'variant_id' => $variantId,
                    ]);
                }

                // Cost per item now travels via ProductVariantsBulkInput.inventoryItem.cost.
                $costPerItemRaw = $this->valueFromRow($rowData, HeaderStore::COST_PER_ITEM, $primaryCostPerItem);
                $costPerItem = $this->normalizeNumeric($costPerItemRaw);
                logger()->info('Shopify cost per item resolution', [
                    'product_id' => $product->id,
                    'handle' => $product->handle,
                    'row_index' => $rowIndex,
                    'variant_id' => $variantId,
                    'row_cost_per_item' => $rowData[HeaderStore::COST_PER_ITEM] ?? null,
                    'primary_cost_per_item' => $primaryCostPerItem,
                    'resolved_cost_per_item_raw' => $costPerItemRaw,
                    'resolved_cost_per_item_numeric' => $costPerItem,
                ]);
                if ($syncCost && $costPerItem !== null) {
                    $inventoryItemInput['cost'] = (float) number_format($costPerItem, 2, '.', '');
                }

                if (! empty($inventoryItemInput)) {
                    $input['inventoryItem'] = $inventoryItemInput;
                }

                if (count($input) > 1) {
                    logger()->info('Shopify variant payload queued', [
                        'product_id' => $product->id,
                        'handle' => $product->handle,
                        'variant_id' => $variantId,
                        'payload' => $input,
                    ]);
                    $variantInputs[] = $input;
                } else {
                    logger()->warning('Shopify variant payload skipped (no mutable fields)', [
                        'product_id' => $product->id,
                        'handle' => $product->handle,
                        'variant_id' => $variantId,
                        'desired_sku' => $desiredSku,
                    ]);
                }
            }

            $inventoryQty = $this->normalizeNumeric(
                $this->valueFromRow($rowData, HeaderStore::VARIANT_INVENTORY_QTY, $localVariant?->inventory_qty)
            );
            if ($inventoryQty !== null) {
                logger()->info('Shopify inventory write rejected', [
                    'origin' => 'products',
                    'product_id' => $product->id,
                    'handle' => $product->handle,
                    'variant_id' => $variantId,
                    'reason' => 'Product synchronization cannot write inventory. Inventory changes belong to the Inventory section.',
                ]);
            }
        }

        if (! empty($variantInputs)) {
            logger()->info('Shopify mutation executed', [
                'origin' => 'products',
                'product_id' => $product->id,
                'mutation' => 'productVariantsBulkUpdate',
                'fields' => array_values(array_unique(array_merge(...array_map(
                    static fn (array $variantInput): array => array_values(array_diff(array_keys($variantInput), ['id'])),
                    $variantInputs
                )))),
            ]);
            logger()->info('Shopify variant bulk update start', [
                'product_id' => $product->id,
                'handle' => $product->handle,
                'variant_input_count' => count($variantInputs),
                'variant_inputs' => $variantInputs,
            ]);
            $data = $this->graphql($this->variantsBulkUpdateMutation(), [
                'productId' => $productId,
                'variants' => $variantInputs,
            ]);

            $errors = data_get($data, 'productVariantsBulkUpdate.userErrors', []);
            if (is_array($errors) && ! empty($errors)) {
                logger()->error('Shopify variant bulk update errors', [
                    'product_id' => $product->id,
                    'handle' => $product->handle,
                    'errors' => $errors,
                ]);
                $messages = $this->formatUserErrors($errors);
                throw new \RuntimeException($messages !== '' ? $messages : 'Shopify variant update failed.');
            }
            logger()->info('Shopify variant bulk update success', [
                'product_id' => $product->id,
                'handle' => $product->handle,
                'updated_count' => count($variantInputs),
            ]);
        } else {
            logger()->warning('Shopify variant bulk update skipped (no variant inputs)', [
                'product_id' => $product->id,
                'handle' => $product->handle,
            ]);
        }

        return $warnings;
    }

    private function shopifyVariantIdForSaleUpdate(SaleProductUpdate $saleUpdate, array $details): ?string
    {
        $localVariantId = trim((string) ($saleUpdate->variant?->shopify_id ?? ''));
        if ($localVariantId !== '') {
            return $localVariantId;
        }

        $targetSku = strtolower(trim((string) $saleUpdate->sku));
        if ($targetSku === '') {
            return null;
        }

        $nodes = data_get($details, 'variants.nodes', []);
        if (! is_array($nodes)) {
            return null;
        }

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $sku = strtolower(trim((string) ($node['sku'] ?? '')));
            $id = trim((string) ($node['id'] ?? ''));
            if ($sku === $targetSku && $id !== '') {
                return $id;
            }
        }

        return null;
    }

    private function productByHandleQuery(): string
    {
        return <<<'GQL'
query ProductByHandle($handle: String!) {
  productByHandle(handle: $handle) {
    id
  }
}
GQL;
    }

    private function productByHandleDetailsQuery(): string
    {
        return <<<'GQL'
query ProductByHandleDetails($handle: String!) {
  productByHandle(handle: $handle) {
    id
    options {
      id
      name
      position
      values
      optionValues {
        id
        name
        hasVariants
      }
    }
    category {
      id
      name
    }
    productCategory {
      productTaxonomyNode {
        id
        fullName
      }
    }
    variants(first: 250) {
      nodes {
        id
        title
        sku
        selectedOptions {
          name
          value
        }
        media(first: 20) {
          nodes {
            ... on MediaImage {
              id
            }
          }
        }
        inventoryItem {
          id
          unitCost { currencyCode }
        }
      }
    }
    media(first: 250) {
      nodes {
        id
        ... on MediaImage {
          image {
            url
          }
        }
      }
    }
    images(first: 50) {
      nodes { id url }
    }
  }
}
GQL;
    }

    private function productByIdDetailsQuery(): string
    {
        return <<<'GQL'
query ProductByIdDetails($id: ID!) {
  product(id: $id) {
    id
    options {
      id
      name
      position
      values
      optionValues {
        id
        name
        hasVariants
      }
    }
    category {
      id
      name
    }
    productCategory {
      productTaxonomyNode {
        id
        fullName
      }
    }
    variants(first: 250) {
      nodes {
        id
        title
        sku
        selectedOptions {
          name
          value
        }
        media(first: 20) {
          nodes {
            ... on MediaImage {
              id
            }
          }
        }
        inventoryItem {
          id
          unitCost { currencyCode }
        }
      }
    }
    media(first: 250) {
      nodes {
        id
        ... on MediaImage {
          image {
            url
          }
        }
      }
    }
    images(first: 50) {
      nodes { id url }
    }
  }
}
GQL;
    }

    private function productByHandleMetafieldsQuery(): string
    {
        return <<<'GQL'
query ProductByHandleMetafields($handle: String!) {
  productByHandle(handle: $handle) {
    metafields(first: 250) {
      nodes {
        namespace
        key
        value
      }
    }
  }
}
GQL;
    }

    private function productByIdMetafieldsQuery(): string
    {
        return <<<'GQL'
query ProductByIdMetafields($id: ID!) {
  product(id: $id) {
    metafields(first: 250) {
      nodes {
        namespace
        key
        value
      }
    }
  }
}
GQL;
    }

    private function productUpdateMutation(): string
    {
        return <<<'GQL'
mutation ProductUpdate($input: ProductInput!, $includeSeo: Boolean! = false) {
  productUpdate(input: $input) {
    product { id handle seo @include(if: $includeSeo) { title description } }
    userErrors { field message }
  }
}
GQL;
    }

    private function variantsBulkUpdateMutation(): string
    {
        return <<<'GQL'
mutation ProductVariantsBulkUpdate($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
  productVariantsBulkUpdate(productId: $productId, variants: $variants) {
    productVariants { id }
    userErrors { field message }
  }
}
GQL;
    }

    private function variantsBulkCreateMutation(): string
    {
        return <<<'GQL'
mutation ProductVariantsBulkCreate($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
  productVariantsBulkCreate(productId: $productId, variants: $variants) {
    productVariants {
      id
      title
      selectedOptions {
        name
        value
      }
    }
    userErrors { field message }
  }
}
GQL;
    }

    private function productOptionsCreateMutation(): string
    {
        return <<<'GQL'
mutation ProductOptionsCreate($productId: ID!, $options: [OptionCreateInput!]!, $variantStrategy: ProductOptionCreateVariantStrategy) {
  productOptionsCreate(productId: $productId, options: $options, variantStrategy: $variantStrategy) {
    product {
      id
      options {
        id
        name
        position
        values
        optionValues {
          id
          name
          hasVariants
        }
      }
    }
    userErrors { field message code }
  }
}
GQL;
    }

    private function productOptionUpdateMutation(): string
    {
        return <<<'GQL'
mutation ProductOptionUpdate(
  $productId: ID!,
  $option: OptionUpdateInput!,
  $optionValuesToAdd: [OptionValueCreateInput!],
  $optionValuesToUpdate: [OptionValueUpdateInput!],
  $variantStrategy: ProductOptionUpdateVariantStrategy
) {
  productOptionUpdate(
    productId: $productId,
    option: $option,
    optionValuesToAdd: $optionValuesToAdd,
    optionValuesToUpdate: $optionValuesToUpdate,
    variantStrategy: $variantStrategy
  ) {
    product {
      id
      options {
        id
        name
        position
        values
        optionValues {
          id
          name
          hasVariants
        }
      }
    }
    userErrors { field message code }
  }
}
GQL;
    }

    private function productCreateMediaMutation(): string
    {
        return <<<'GQL'
mutation ProductCreateMedia($productId: ID!, $media: [CreateMediaInput!]!) {
  productCreateMedia(productId: $productId, media: $media) {
    media {
      ... on MediaImage {
        id
      }
    }
    mediaUserErrors {
      field
      message
    }
  }
}
GQL;
    }

    private function metafieldsSetMutation(): string
    {
        return <<<'GQL'
mutation MetafieldsSet($metafields: [MetafieldsSetInput!]!) {
  metafieldsSet(metafields: $metafields) {
    metafields { id }
    userErrors { field message }
  }
}
GQL;
    }

    private function metafieldsSetMutationWithValue(): string
    {
        return <<<'GQL'
mutation MetafieldsSet($metafields: [MetafieldsSetInput!]!) {
  metafieldsSet(metafields: $metafields) {
    metafields { id namespace key type value }
    userErrors { field message code }
  }
}
GQL;
    }

    private function metafieldDefinitionQuery(): string
    {
        return <<<'GQL'
query MetafieldDefinition($namespace: String!, $key: String!) {
  metafieldDefinition(identifier: {ownerType: PRODUCT, namespace: $namespace, key: $key}) {
    validations {
      name
      value
    }
  }
}
GQL;
    }

    private function metaobjectDefinitionTypesQuery(): string
    {
        return <<<'GQL'
query MetaobjectDefinitionTypes($ids: [ID!]!) {
  nodes(ids: $ids) {
    ... on MetaobjectDefinition {
      id
      type
    }
  }
}
GQL;
    }

    private function metaobjectsByTypeQuery(): string
    {
        return <<<'GQL'
query MetaobjectsByType($type: String!) {
  metaobjects(type: $type, first: 250) {
    nodes {
      id
      displayName
      handle
      fields {
        key
        value
      }
    }
  }
}
GQL;
    }

    private function productsSearchQuery(): string
    {
        return <<<'GQL'
query ProductsSearch($query: String!) {
  products(first: 1, query: $query) {
    nodes {
      id
    }
  }
}
GQL;
    }

    public function archiveProduct(Product $product): void
    {
        $productId = $this->resolveProductId($product);
        if ($productId === null) {
            throw new \RuntimeException('Product has no Shopify ID.');
        }

        $data = $this->graphql($this->productUpdateMutation(), [
            'input' => [
                'id' => $productId,
                'status' => 'ARCHIVED',
            ],
        ]);

        $errors = data_get($data, 'productUpdate.userErrors', []);
        if (is_array($errors) && $errors !== []) {
            $messages = $this->formatUserErrors($errors);
            throw new \RuntimeException($messages !== '' ? $messages : 'Shopify rejected the archive.');
        }
    }

    private function mapStatus(string $status): string
    {
        $normalized = strtolower(trim($status));

        return match ($normalized) {
            'active' => 'ACTIVE',
            'archived' => 'ARCHIVED',
            'unlisted' => 'UNLISTED',
            default => 'DRAFT',
        };
    }

    private function mapStatusForSync(string $status): ?string
    {
        $normalized = strtolower(trim($status));

        if ($normalized === 'archived') {
            return null;
        }

        return $this->mapStatus($status);
    }

    private function resolveProductCategoryGid(?string $productCategory, ?string $productType): ?string
    {
        $normalizedCategory = CategoryTypeMap::normalizeCategory($productCategory) ?? '';
        if ($normalizedCategory !== '' && str_starts_with($normalizedCategory, 'gid://')) {
            return $normalizedCategory;
        }

        if ($normalizedCategory !== '' && ! $this->looksUncategorizedCategory($normalizedCategory)) {
            $seededCategoryGid = $this->seededCategoryGidByName($normalizedCategory);
            if ($seededCategoryGid !== null) {
                return $seededCategoryGid;
            }

            $mappedCategory = CategoryTypeMap::byCategory($normalizedCategory);
            $mappedCategoryGid = $this->normalizeTaxonomyGid($mappedCategory['shopify_taxonomy_gid'] ?? null);
            if ($mappedCategoryGid !== null) {
                return $mappedCategoryGid;
            }

        }

        $typeCategory = CategoryTypeMap::normalizeType($productType) ?? '';
        if ($typeCategory !== '') {
            if (array_key_exists($typeCategory, $this->categoryIdByTypeCache)) {
                return $this->categoryIdByTypeCache[$typeCategory];
            }

            $mappedType = CategoryTypeMap::byType($typeCategory);
            $mappedTypeGid = $this->normalizeTaxonomyGid($mappedType['shopify_taxonomy_gid'] ?? null);
            if ($mappedTypeGid !== null) {
                $this->categoryIdByTypeCache[$typeCategory] = $mappedTypeGid;

                return $mappedTypeGid;
            }

            $mappedTypeCategory = CategoryTypeMap::normalizeCategory($mappedType['category'] ?? null);
            if ($mappedTypeCategory !== null) {
                $seededByTypeCategory = $this->seededCategoryGidByName($mappedTypeCategory);
                if ($seededByTypeCategory !== null) {
                    $this->categoryIdByTypeCache[$typeCategory] = $seededByTypeCategory;

                    return $seededByTypeCategory;
                }
            }

            $this->categoryIdByTypeCache[$typeCategory] = null;
        }

        return null;
    }

    private function seededCategoryGidByName(string $categoryName): ?string
    {
        $normalized = CategoryTypeMap::normalizeCategory($categoryName);
        if ($normalized === null || $normalized === '') {
            return null;
        }

        $key = strtolower($normalized);
        if (array_key_exists($key, $this->categoryIdByNameCache)) {
            return $this->categoryIdByNameCache[$key];
        }

        $gid = Category::query()
            ->whereRaw('LOWER(name) = ?', [$key])
            ->value('shopify_taxonomy_gid');

        $resolved = $this->normalizeTaxonomyGid($gid);
        $this->categoryIdByNameCache[$key] = $resolved;

        return $resolved;
    }

    private function normalizeTaxonomyGid(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $gid = trim($value);
        if ($gid === '' || ! str_starts_with($gid, 'gid://shopify/')) {
            return null;
        }

        return $gid;
    }

    /**
     * @return array<int, array{product_id:int, warning:string}>
     */
    private function attemptCategoryUpdate(Product $product, string $productId, string $taxonomyGid, ?string $productType): array
    {
        $warnings = [];
        $lastError = null;

        $candidates = $this->taxonomyIdCandidates($taxonomyGid);

        if ($this->categoryGraphqlSupported !== false) {
            foreach ($candidates as $candidate) {
                $input = [
                    'id' => $productId,
                    'category' => $candidate, // ✅ correct: string ID
                ];

                try {
                    $data = $this->graphql($this->productUpdateMutation(), [
                        'input' => $input,
                    ]);
                } catch (\Throwable $e) {
                    $message = $e->getMessage();
                    if ($this->isUnsupportedCategoryInputMessage($message)) {
                        $this->categoryGraphqlSupported = false;
                        break;
                    }
                    $lastError = $message;

                    continue;
                }

                $errors = data_get($data, 'productUpdate.userErrors', []);
                if (! is_array($errors) || empty($errors)) {
                    $this->categoryGraphqlSupported = true;

                    return $warnings; // success
                }

                $messages = $this->formatUserErrors($errors);
                if ($this->isUnsupportedCategoryInputMessage($messages)) {
                    $this->categoryGraphqlSupported = false;
                    break;
                }

                $lastError = $messages;
            }
        }

        // REST fallback (only if GraphQL truly not supported)
        if ($this->categoryGraphqlSupported === false) {
            $restSet = $this->attemptCategoryUpdateViaRest($productId, $taxonomyGid);
            if ($restSet) {
                return $warnings;
            }
        }

        if ($lastError !== null) {
            $warnings[] = [
                'product_id' => $product->id,
                'warning' => "Unable to set Shopify taxonomy category automatically: {$lastError}",
            ];
        }

        return $warnings;
    }

    private function attemptCategoryUpdateViaRest(string $productId, string $taxonomyGid): bool
    {
        $numericProductId = $this->extractNumericId($productId, 'Product');
        $taxonomyNodeId = $this->extractTaxonomyNodeTail($taxonomyGid);
        if ($numericProductId === null || $taxonomyNodeId === null) {
            return false;
        }

        try {
            $this->client->rest('PUT', "products/{$numericProductId}.json", [
                'product' => [
                    'id' => $numericProductId,
                    'product_taxonomy_node_id' => $taxonomyNodeId,
                ],
            ]);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function extractNumericId(string $gid, string $resource): ?string
    {
        if (! preg_match('#gid://shopify/'.preg_quote($resource, '#').'/([0-9]+)$#', trim($gid), $m)) {
            return null;
        }

        return $m[1] ?? null;
    }

    // ✅ KEY FIX: don’t force numeric tail; Shopify can change formats
    private function extractTaxonomyNodeTail(string $gid): ?string
    {
        if (! preg_match('#gid://shopify/(?:TaxonomyCategory|ProductTaxonomyNode)/(.+)$#', trim($gid), $m)) {
            return null;
        }

        $tail = trim((string) ($m[1] ?? ''));

        return $tail === '' ? null : $tail;
    }

    /**
     * @return array<int, string>
     */
    private function taxonomyIdCandidates(string $taxonomyGid): array
    {
        $value = trim($taxonomyGid);
        if ($value === '') {
            return [];
        }

        $candidates = [];

        // Prefer TaxonomyCategory for modern ProductInput.category usage
        if (str_contains($value, 'gid://shopify/TaxonomyCategory/')) {
            $candidates[] = $value;
            $candidates[] = str_replace('gid://shopify/TaxonomyCategory/', 'gid://shopify/ProductTaxonomyNode/', $value);
        } elseif (str_contains($value, 'gid://shopify/ProductTaxonomyNode/')) {
            $candidates[] = str_replace('gid://shopify/ProductTaxonomyNode/', 'gid://shopify/TaxonomyCategory/', $value);
            $candidates[] = $value;
        } else {
            $candidates[] = $value;
        }

        $candidates = array_values(array_unique(array_filter($candidates, fn ($v) => is_string($v) && trim($v) !== '')));

        return $candidates;
    }

    private function isUnsupportedCategoryInputMessage(string $message): bool
    {
        $normalized = strtolower($message);

        return str_contains($normalized, 'field is not defined on productinput')
            || str_contains($normalized, 'unknown argument')
            || str_contains($normalized, 'cannot query field')
            || str_contains($normalized, 'expected type')
            || str_contains($normalized, 'provided invalid value for category')
            || str_contains($normalized, 'provided invalid value for productcategory')
            || str_contains($normalized, 'provided invalid value for producttaxonomynodeid');
    }

    private function looksUncategorizedCategory(string $value): bool
    {
        return str_contains(strtolower(trim($value)), 'uncategorized');
    }

    private function hasCategoryContext(?string $currentCategoryId, ?string $currentCategoryName): bool
    {
        $id = trim((string) ($currentCategoryId ?? ''));
        if ($id === '') {
            return false;
        }

        $name = trim((string) ($currentCategoryName ?? ''));

        return $name === '' || ! $this->looksUncategorizedCategory($name);
    }

    private function metafieldIdentifierFromHeader(string $header): ?array
    {
        if ($header === HeaderStore::UVP_SHORT_PARAGRAPH) {
            return [
                'namespace' => 'custom',
                'key' => 'uvp_short_paragraph',
            ];
        }

        if (! preg_match('/\\(product\\.metafields\\.([^.]+)\\.([^)]+)\\)/', $header, $matches)) {
            return null;
        }

        return [
            'namespace' => $matches[1],
            'key' => $matches[2],
        ];
    }

    private function nullIfEmpty(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function fallbackMetafieldType(string $header, string $value): ?string
    {
        if ($header === HeaderStore::SEO_DEINDEX) {
            return 'boolean';
        }
        if ($header === HeaderStore::UVP_SHORT_PARAGRAPH) {
            return 'rich_text_field';
        }
        if ($header === HeaderStore::STACK_COMPONENTS) {
            return 'list.product_reference';
        }

        return 'single_line_text_field';
    }

    private function formatMetafieldValue(
        string $type,
        string $value,
        ?string $existingRawValue = null,
        ?string $lookup = null,
        ?string $header = null
    ): ?string {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if ($type === 'boolean') {
            $normalized = strtolower($trimmed);

            return in_array($normalized, ['1', 'true', 'yes', 'y'], true) ? 'true' : 'false';
        }

        if ($type === 'number_integer') {
            $number = $this->normalizeNumeric($trimmed);

            return $number === null ? null : (string) (int) $number;
        }

        if ($type === 'number_decimal') {
            $number = $this->normalizeNumeric($trimmed);

            return $number === null ? null : rtrim(rtrim(number_format($number, 6, '.', ''), '0'), '.');
        }

        if ($type === 'rich_text_field') {
            return $this->richTextFieldValueFromInput($trimmed);
        }

        if (str_starts_with($type, 'list.') && str_ends_with($type, 'reference')) {
            if ($header !== null) {
                $trimmed = $this->normalizeListAcceptedValue($header, $trimmed) ?? $trimmed;
            }

            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $items = array_values(array_filter($decoded, fn ($item) => is_string($item) && str_starts_with($item, 'gid://')));
                if (empty($items) && $lookup !== null) {
                    $resolved = [];
                    foreach ($decoded as $item) {
                        if (! is_string($item)) {
                            continue;
                        }
                        $gid = $this->resolveReferenceTokenFromShopify($lookup, trim($item));
                        if ($gid !== null) {
                            $resolved[] = $gid;
                        }
                    }
                    $items = array_values(array_unique($resolved));
                }
                $items = $this->limitReferenceItemsForLookup($lookup, $items);
                if (empty($items)) {
                    return $this->shouldClearEmptyReferenceList($lookup) ? json_encode([]) : null;
                }

                return json_encode($items);
            }

            $parts = $this->referenceTokensFromRaw($trimmed);

            $items = array_values(array_filter($parts, fn ($item) => str_starts_with($item, 'gid://')));
            if (! empty($items)) {
                $items = $this->limitReferenceItemsForLookup($lookup, $items);
                if (empty($items)) {
                    return $this->shouldClearEmptyReferenceList($lookup) ? json_encode([]) : null;
                }

                return json_encode($items);
            }

            if ($lookup !== null) {
                $resolved = $this->resolveReferenceValueFromShopify($lookup, $type, $trimmed);
                if ($resolved !== null) {
                    return $resolved;
                }
            }
            if ($this->shouldClearEmptyReferenceList($lookup)) {
                return json_encode([]);
            }

            return $this->referenceFallbackFromExistingRaw($type, $existingRawValue);
        }

        if (str_ends_with($type, 'reference')) {
            if ($header !== null) {
                $trimmed = $this->normalizeSingleAcceptedValue($header, $trimmed) ?? $trimmed;
            }

            if (str_starts_with($trimmed, 'gid://')) {
                return $trimmed;
            }

            if ($lookup !== null) {
                $resolved = $this->resolveReferenceValueFromShopify($lookup, $type, $trimmed);
                if ($resolved !== null) {
                    return $resolved;
                }
            }

            return $this->referenceFallbackFromExistingRaw($type, $existingRawValue, $lookup);
        }

        if (str_starts_with($type, 'list.')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $items = array_values(array_filter(array_map('trim', $decoded)));

                return empty($items) ? null : json_encode($items);
            }

            $parts = str_contains($trimmed, ';')
                ? array_map('trim', explode(';', $trimmed))
                : array_map('trim', explode(',', $trimmed));
            $items = array_values(array_filter($parts, fn ($item) => $item !== ''));

            return empty($items) ? null : json_encode($items);
        }

        return $trimmed;
    }

    private function richTextFieldValueFromInput(string $input): ?string
    {
        $trimmed = trim($input);
        if ($trimmed === '') {
            return null;
        }

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded) && (($decoded['type'] ?? null) === 'root')) {
            return json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if (preg_match('/<[^>]+>/', $trimmed)) {
            $root = $this->richTextRootFromHtml($trimmed);
            if ($root !== null) {
                return json_encode($root, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        $paragraphs = preg_split('/\R+/', $trimmed) ?: [$trimmed];
        $children = [];
        foreach ($paragraphs as $paragraph) {
            $text = trim((string) $paragraph);
            if ($text === '') {
                continue;
            }

            $children[] = [
                'type' => 'paragraph',
                'children' => [[
                    'type' => 'text',
                    'value' => $text,
                ]],
            ];
        }

        if (empty($children)) {
            $children[] = [
                'type' => 'paragraph',
                'children' => [[
                    'type' => 'text',
                    'value' => $trimmed,
                ]],
            ];
        }

        return json_encode([
            'type' => 'root',
            'children' => $children,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function richTextRootFromHtml(string $html): ?array
    {
        if (! class_exists(\DOMDocument::class)) {
            return null;
        }

        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML('<?xml encoding="utf-8" ?><body>'.$html.'</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (! $loaded) {
            return null;
        }

        $bodyNodes = $dom->getElementsByTagName('body');
        $body = $bodyNodes->length > 0 ? $bodyNodes->item(0) : null;
        if (! $body instanceof \DOMNode) {
            return null;
        }

        $paragraphs = [];
        foreach ($body->childNodes as $node) {
            if ($node instanceof \DOMText && trim((string) $node->textContent) !== '') {
                $inline = $this->richTextInlineNodesFromDom([$node]);
                if (! empty($inline)) {
                    $paragraphs[] = [
                        'type' => 'paragraph',
                        'children' => $inline,
                    ];
                }

                continue;
            }

            if (! $node instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($node->tagName);
            if (in_array($tag, ['p', 'div'], true)) {
                $inline = $this->richTextInlineNodesFromDom(iterator_to_array($node->childNodes));
                if (! empty($inline)) {
                    $paragraphs[] = [
                        'type' => 'paragraph',
                        'children' => $inline,
                    ];
                }

                continue;
            }

            $inline = $this->richTextInlineNodesFromDom([$node]);
            if (! empty($inline)) {
                $paragraphs[] = [
                    'type' => 'paragraph',
                    'children' => $inline,
                ];
            }
        }

        if (empty($paragraphs)) {
            return null;
        }

        return [
            'type' => 'root',
            'children' => $paragraphs,
        ];
    }

    /**
     * @param  array<int, \DOMNode>  $nodes
     * @return array<int, array<string, mixed>>
     */
    private function richTextInlineNodesFromDom(array $nodes): array
    {
        $result = [];
        foreach ($nodes as $node) {
            if ($node instanceof \DOMText) {
                $text = preg_replace('/\s+/u', ' ', (string) $node->textContent) ?? '';
                if (trim($text) === '') {
                    continue;
                }
                $result[] = [
                    'type' => 'text',
                    'value' => $text,
                ];

                continue;
            }

            if (! $node instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($node->tagName);
            if ($tag === 'br') {
                $result[] = [
                    'type' => 'text',
                    'value' => "\n",
                ];

                continue;
            }

            $children = $this->richTextInlineNodesFromDom(iterator_to_array($node->childNodes));
            if (empty($children)) {
                continue;
            }

            if (in_array($tag, ['strong', 'b'], true)) {
                foreach ($children as $child) {
                    if (($child['type'] ?? null) === 'text') {
                        $child['bold'] = true;
                    }
                    $result[] = $child;
                }

                continue;
            }

            foreach ($children as $child) {
                $result[] = $child;
            }
        }

        return $result;
    }

    private function referenceFallbackFromExistingRaw(string $type, ?string $existingRawValue, ?string $lookup = null): ?string
    {
        if ($existingRawValue === null) {
            return null;
        }

        $trimmed = trim($existingRawValue);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($type, 'list.') && str_ends_with($type, 'reference')) {
            $decoded = json_decode($trimmed, true);
            if (! is_array($decoded)) {
                return null;
            }

            $items = array_values(array_filter($decoded, fn ($item) => is_string($item) && str_starts_with($item, 'gid://')));
            $items = $this->limitReferenceItemsForLookup($lookup, $items);

            return empty($items) ? null : json_encode($items);
        }

        if (str_ends_with($type, 'reference') && str_starts_with($trimmed, 'gid://')) {
            return $trimmed;
        }

        return null;
    }

    private function resolveReferenceValueFromShopify(string $lookup, string $type, string $raw): ?string
    {
        $tokens = $this->referenceTokensFromRaw($raw);

        if (empty($tokens)) {
            return $this->shouldClearEmptyReferenceList($lookup) ? json_encode([]) : null;
        }

        if (str_starts_with($type, 'list.') && str_ends_with($type, 'reference')) {
            $resolved = [];
            foreach ($tokens as $token) {
                $gid = $this->resolveReferenceTokenFromShopify($lookup, $token);
                if ($gid !== null) {
                    $resolved[] = $gid;
                }
            }
            $resolved = $this->limitReferenceItemsForLookup($lookup, $resolved);
            if (empty($resolved)) {
                return $this->shouldClearEmptyReferenceList($lookup) ? json_encode([]) : null;
            }

            return json_encode($resolved);
        }

        return $this->resolveReferenceTokenFromShopify($lookup, $tokens[0]);
    }

    private function shouldClearEmptyReferenceList(?string $lookup): bool
    {
        return $lookup === 'shopify--discovery--product_recommendation.complementary_products';
    }

    private function resolveReferenceTokenFromShopify(string $lookup, string $token): ?string
    {
        if (str_starts_with($token, 'gid://')) {
            return $token;
        }

        $productGid = $this->resolveProductReferenceTokenFromShopify($lookup, $token);
        if ($productGid !== null) {
            return $productGid;
        }

        $map = $this->referenceLookupMap($lookup);
        if (empty($map)) {
            return $this->resolveHardcodedReferenceToken($lookup, $token);
        }

        $normalized = $this->normalizeReferenceLabel($token);
        $normalized = $this->applyLookupReferenceAlias($lookup, $normalized);
        $hardcoded = $this->resolveHardcodedReferenceByNormalized($lookup, $normalized);
        if ($hardcoded !== null) {
            return $hardcoded;
        }
        if (isset($map[$normalized])) {
            return $map[$normalized];
        }

        return $this->fuzzyReferenceMatch($map, $normalized);
    }

    private function resolveProductReferenceTokenFromShopify(string $lookup, string $token): ?string
    {
        if (! $this->isProductReferenceLookup($lookup)) {
            return null;
        }

        $trimmed = trim($token);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('#^gid://shopify/Product/[0-9]+$#', $trimmed)) {
            return $trimmed;
        }

        // Accept malformed flattened GIDs like "gidshopifyproduct8835945595016".
        if (preg_match('#^gidshopifyproduct([0-9]+)$#i', $trimmed, $m)) {
            return "gid://shopify/Product/{$m[1]}";
        }

        // Also accept mixed separators, e.g. "gid-shopify-product-8835945595016".
        if (preg_match('#^gid[^0-9]*shopify[^0-9]*product[^0-9]*([0-9]+)$#i', $trimmed, $m)) {
            return "gid://shopify/Product/{$m[1]}";
        }

        if (preg_match('#^/?products/([0-9]+)$#i', $trimmed, $m)) {
            return "gid://shopify/Product/{$m[1]}";
        }

        if (preg_match('#/products/([0-9]+)(?:[/?\\#].*)?$#i', $trimmed, $m)) {
            return "gid://shopify/Product/{$m[1]}";
        }

        if (preg_match('#^[0-9]+$#', $trimmed)) {
            return "gid://shopify/Product/{$trimmed}";
        }

        if (preg_match('#(?:^|/)products/([a-z0-9][a-z0-9\\-]*)(?:[/?\\#].*)?$#i', $trimmed, $m)) {
            $trimmed = $m[1];
        }

        $map = $this->productReferenceLookupMap();

        $normalized = $this->normalizeReferenceLabel($trimmed);
        if ($normalized === '') {
            return null;
        }

        if (isset($map[$normalized])) {
            return $map[$normalized];
        }

        $fuzzy = $this->fuzzyReferenceMatch($map, $normalized);
        if ($fuzzy !== null) {
            return $fuzzy;
        }

        return $this->resolveProductReferenceTokenFromShopifyRemote($trimmed);
    }

    private function isProductReferenceLookup(string $lookup): bool
    {
        return in_array($lookup, [
            'shopify--discovery--product_recommendation.complementary_products',
            'shopify--discovery--product_recommendation.related_products',
        ], true);
    }

    /**
     * @return array<string, string>
     */
    private function productReferenceLookupMap(): array
    {
        if ($this->productReferenceLookupCache !== null) {
            return $this->productReferenceLookupCache;
        }

        $map = [];

        Product::query()
            ->select(['id', 'shopify_id', 'handle', 'title'])
            ->whereNotNull('shopify_id')
            ->where('shopify_id', '!=', '')
            ->chunkById(500, function ($products) use (&$map): void {
                foreach ($products as $product) {
                    $gid = trim((string) ($product->shopify_id ?? ''));
                    if ($gid === '') {
                        continue;
                    }

                    foreach ([
                        trim((string) ($product->handle ?? '')),
                        trim((string) ($product->title ?? '')),
                    ] as $label) {
                        $normalized = $this->normalizeReferenceLabel($label);
                        if ($normalized !== '' && ! isset($map[$normalized])) {
                            $map[$normalized] = $gid;
                        }
                    }
                }
            });

        Variant::query()
            ->join('products', 'products.id', '=', 'variants.product_id')
            ->select(['variants.sku as sku', 'products.shopify_id as shopify_id'])
            ->whereNotNull('sku')
            ->where('sku', '!=', '')
            ->whereNotNull('products.shopify_id')
            ->where('products.shopify_id', '!=', '')
            ->orderBy('variants.id')
            ->chunk(500, function ($variants) use (&$map): void {
                foreach ($variants as $variant) {
                    $sku = trim((string) ($variant->sku ?? ''));
                    $gid = trim((string) ($variant->shopify_id ?? ''));
                    if ($sku === '' || $gid === '') {
                        continue;
                    }

                    $normalized = $this->normalizeReferenceLabel($sku);
                    if ($normalized !== '' && ! isset($map[$normalized])) {
                        $map[$normalized] = $gid;
                    }
                }
            });

        $this->productReferenceLookupCache = $map;

        return $map;
    }

    private function resolveProductReferenceTokenFromShopifyRemote(string $token): ?string
    {
        $normalized = $this->normalizeReferenceLabel($token);
        if ($normalized === '') {
            return null;
        }

        if (array_key_exists($normalized, $this->productReferenceRemoteCache)) {
            return $this->productReferenceRemoteCache[$normalized];
        }

        $gid = $this->resolveShopifyProductGidByHandle($normalized);

        if ($gid === null && str_contains($token, '/')) {
            $segments = array_values(array_filter(explode('/', trim($token, '/'))));
            $last = end($segments);
            if (is_string($last) && $last !== '') {
                $gid = $this->resolveShopifyProductGidByHandle($this->normalizeReferenceLabel($last));
            }
        }

        if ($gid === null && str_contains($token, ' ')) {
            $gid = $this->resolveShopifyProductGidByQuery($token);
        }

        $this->productReferenceRemoteCache[$normalized] = $gid;
        if ($gid !== null) {
            $this->productReferenceLookupCache = null;
        }

        return $gid;
    }

    private function resolveShopifyProductGidByHandle(string $handle): ?string
    {
        $trimmed = trim($handle);
        if ($trimmed === '') {
            return null;
        }

        try {
            $data = $this->graphql($this->productByHandleQuery(), [
                'handle' => $trimmed,
            ]);
        } catch (\Throwable) {
            return null;
        }

        $gid = trim((string) data_get($data, 'productByHandle.id', ''));

        return $gid !== '' ? $gid : null;
    }

    private function resolveShopifyProductGidByQuery(string $token): ?string
    {
        $query = trim($token);
        if ($query === '') {
            return null;
        }

        try {
            $data = $this->graphql($this->productsSearchQuery(), [
                'query' => $query,
            ]);
        } catch (\Throwable) {
            return null;
        }

        $nodes = data_get($data, 'products.nodes', []);
        if (! is_array($nodes) || empty($nodes)) {
            return null;
        }

        $gid = trim((string) data_get($nodes, '0.id', ''));

        return $gid !== '' ? $gid : null;
    }

    /**
     * @return array<string, string>
     */
    private function referenceLookupMap(string $lookup): array
    {
        if (array_key_exists($lookup, $this->referenceLookupCache)) {
            return $this->referenceLookupCache[$lookup];
        }

        [$namespace, $key] = array_pad(explode('.', $lookup, 2), 2, null);
        if ($namespace === null || $key === null) {
            $this->referenceLookupCache[$lookup] = [];

            return [];
        }

        $types = $this->metaobjectTypesForMetafieldLookup($namespace, $key);
        $map = [];

        foreach ($types as $type) {
            foreach ($this->metaobjectsForType($type) as $metaobject) {
                $id = $metaobject['id'];
                $displayName = $metaobject['displayName'];
                $handle = $metaobject['handle'];

                if ($displayName !== '') {
                    $map[$this->normalizeReferenceLabel($displayName)] = $id;
                }
                if ($handle !== '') {
                    $map[$this->normalizeReferenceLabel($handle)] = $id;
                }

                foreach ($metaobject['fields'] as $field) {
                    if ($field['value'] !== '') {
                        $map[$this->normalizeReferenceLabel($field['value'])] = $id;
                    }
                }
            }
        }

        $this->referenceLookupCache[$lookup] = $map;

        return $map;
    }

    /**
     * @return array<int, string>
     */
    private function metaobjectTypesForMetafieldLookup(string $namespace, string $key): array
    {
        $lookup = "{$namespace}.{$key}";
        if (array_key_exists($lookup, $this->metaobjectTypesByLookupCache)) {
            return $this->metaobjectTypesByLookupCache[$lookup];
        }

        $types = [];
        try {
            $data = $this->graphql($this->metafieldDefinitionQuery(), [
                'namespace' => $namespace,
                'key' => $key,
            ]);
        } catch (\Throwable) {
            $data = [];
        }

        $validations = data_get($data, 'metafieldDefinition.validations', []);
        $definitionIds = [];

        if (is_array($validations)) {
            foreach ($validations as $validation) {
                if (! is_array($validation)) {
                    continue;
                }
                $name = strtolower(trim((string) ($validation['name'] ?? '')));
                if (! str_contains($name, 'metaobject')) {
                    continue;
                }
                $value = trim((string) ($validation['value'] ?? ''));
                if ($value === '') {
                    continue;
                }

                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $item) {
                        if (is_string($item) && str_starts_with($item, 'gid://shopify/MetaobjectDefinition/')) {
                            $definitionIds[] = $item;
                        }
                        if (is_array($item)) {
                            foreach ($item as $nested) {
                                if (is_string($nested) && str_starts_with($nested, 'gid://shopify/MetaobjectDefinition/')) {
                                    $definitionIds[] = $nested;
                                }
                            }
                        }
                    }
                }

                if (str_starts_with($value, 'gid://shopify/MetaobjectDefinition/')) {
                    $definitionIds[] = $value;
                }

                if (preg_match_all('#gid://shopify/MetaobjectDefinition/[0-9]+#', $value, $matches)) {
                    foreach (($matches[0] ?? []) as $matched) {
                        $definitionIds[] = $matched;
                    }
                }
            }
        }

        $definitionIds = array_values(array_unique($definitionIds));
        if (! empty($definitionIds)) {
            try {
                $nodeData = $this->graphql($this->metaobjectDefinitionTypesQuery(), [
                    'ids' => $definitionIds,
                ]);
            } catch (\Throwable) {
                $nodeData = [];
            }
            $nodes = data_get($nodeData, 'nodes', []);
            if (is_array($nodes)) {
                foreach ($nodes as $node) {
                    $type = trim((string) data_get($node, 'type', ''));
                    if ($type !== '') {
                        $types[] = $type;
                    }
                }
            }
        }

        if (empty($types)) {
            $types[] = str_replace('-', '_', $key);
            $types[] = str_replace('_', '-', $key);
            $types[] = "shopify--{$key}";
            $types[] = 'shopify--'.str_replace('_', '-', $key);
            $types[] = "{$namespace}--{$key}";
            $types[] = "{$namespace}--".str_replace('_', '-', $key);
        }

        $overrideTypes = self::METAOBJECT_TYPE_OVERRIDES_BY_LOOKUP[$lookup] ?? [];
        if (! empty($overrideTypes)) {
            $types = array_merge($overrideTypes, $types);
        }

        $types = array_values(array_unique(array_filter($types)));
        $this->metaobjectTypesByLookupCache[$lookup] = $types;

        return $types;
    }

    /**
     * @return array<int, array{id:string,displayName:string,handle:string,fields:array<int, array{key:string,value:string}>}>
     */
    private function metaobjectsForType(string $type): array
    {
        if (array_key_exists($type, $this->metaobjectsByTypeCache)) {
            return $this->metaobjectsByTypeCache[$type];
        }

        try {
            $data = $this->graphql($this->metaobjectsByTypeQuery(), [
                'type' => $type,
            ]);
        } catch (\Throwable) {
            $data = [];
        }

        $nodes = data_get($data, 'metaobjects.nodes', []);
        if (! is_array($nodes)) {
            $this->metaobjectsByTypeCache[$type] = [];

            return [];
        }

        $result = [];
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $id = trim((string) ($node['id'] ?? ''));
            if ($id === '') {
                continue;
            }

            $fields = [];
            $fieldNodes = $node['fields'] ?? [];
            if (is_array($fieldNodes)) {
                foreach ($fieldNodes as $fieldNode) {
                    if (! is_array($fieldNode)) {
                        continue;
                    }
                    $fieldValue = trim((string) ($fieldNode['value'] ?? ''));
                    if ($fieldValue === '') {
                        continue;
                    }
                    $fields[] = [
                        'key' => trim((string) ($fieldNode['key'] ?? '')),
                        'value' => $fieldValue,
                    ];
                }
            }

            $result[] = [
                'id' => $id,
                'displayName' => trim((string) ($node['displayName'] ?? '')),
                'handle' => trim((string) ($node['handle'] ?? '')),
                'fields' => $fields,
            ];
        }

        $this->metaobjectsByTypeCache[$type] = $result;

        return $result;
    }

    private function normalizeReferenceLabel(string $value): string
    {
        $normalized = strtolower(trim($value));
        $normalized = str_replace(['_', ' '], '-', $normalized);
        $normalized = preg_replace('/[^a-z0-9-]+/', '', $normalized) ?? '';
        $normalized = preg_replace('/-+/', '-', $normalized) ?? '';

        return trim($normalized, '-');
    }

    private function applyLookupReferenceAlias(string $lookup, string $normalized): string
    {
        if ($lookup !== 'custom.pattern_category' || $normalized === '') {
            return $normalized;
        }

        return match ($normalized) {
            'multicolor', 'multi-color', 'multi-colour', 'multicolot' => 'multicolour',
            'sold' => 'solid',
            default => $normalized,
        };
    }

    private function resolveHardcodedReferenceToken(string $lookup, string $token): ?string
    {
        $normalized = $this->normalizeReferenceLabel($token);
        $normalized = $this->applyLookupReferenceAlias($lookup, $normalized);

        return $this->resolveHardcodedReferenceByNormalized($lookup, $normalized);
    }

    private function resolveHardcodedReferenceByNormalized(string $lookup, string $normalized): ?string
    {
        if ($lookup === 'stiletto.sibling_collection') {
            $map = $this->collectionReferenceLookupMap();

            if (isset($map[$normalized])) {
                return $map[$normalized];
            }

            return $this->fuzzyReferenceMatch($map, $normalized);
        }

        if ($lookup === 'custom.pattern_category') {
            return self::PATTERN_CATEGORY_METAOBJECT_GIDS[$normalized] ?? null;
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function collectionReferenceLookupMap(): array
    {
        if ($this->collectionReferenceLookupCache !== null) {
            return $this->collectionReferenceLookupCache;
        }

        $map = [];

        ShopifyCollection::query()
            ->select(['id', 'shopify_id', 'title', 'handle'])
            ->whereNotNull('shopify_id')
            ->where('shopify_id', '!=', '')
            ->chunkById(500, function ($collections) use (&$map): void {
                foreach ($collections as $collection) {
                    $gid = trim((string) ($collection->shopify_id ?? ''));
                    if ($gid === '') {
                        continue;
                    }

                    foreach ([
                        trim((string) ($collection->title ?? '')),
                        trim((string) ($collection->handle ?? '')),
                    ] as $label) {
                        $normalized = $this->normalizeReferenceLabel($label);
                        if ($normalized !== '' && ! isset($map[$normalized])) {
                            $map[$normalized] = $gid;
                        }
                    }
                }
            });

        $this->collectionReferenceLookupCache = $map;

        return $map;
    }

    /**
     * @return array<int, string>
     */
    private function referenceTokensFromRaw(string $raw): array
    {
        $parts = preg_split('/[,\n\r;]+/', $raw) ?: [];
        $parts = array_map(static fn ($item) => trim((string) $item), $parts);

        return array_values(array_filter($parts, static fn ($item) => $item !== ''));
    }

    /**
     * @param  array<int, string>  $items
     * @return array<int, string>
     */
    private function limitReferenceItemsForLookup(?string $lookup, array $items): array
    {
        $normalized = array_values(array_unique(array_filter(array_map(
            static fn (mixed $item): string => trim((string) $item),
            $items
        ), static fn (string $item): bool => $item !== '')));

        if ($lookup === 'shopify--discovery--product_recommendation.complementary_products') {
            $activeItems = $this->filterSellableProductReferenceGids($normalized);

            return array_slice($activeItems, 0, self::COMPLEMENTARY_PRODUCTS_SYNC_LIMIT);
        }

        return $normalized;
    }

    private function filterSellableProductReferenceGids(array $gids): array
    {
        if (empty($gids)) {
            return [];
        }

        $productsByGid = Product::query()
            ->whereIn('shopify_id', $gids)
            ->with(['variants' => fn ($query) => $query->orderBy('id')])
            ->get()
            ->keyBy('shopify_id');

        $sellability = app(ProductSellabilityService::class);

        return array_values(array_filter(
            $gids,
            fn (string $gid): bool => ($productsByGid->has($gid) && $sellability->isLocallySellable($productsByGid->get($gid)))
        ));
    }

    /**
     * @param  array<string, string>  $map
     */
    private function fuzzyReferenceMatch(array $map, string $normalized): ?string
    {
        if ($normalized === '') {
            return null;
        }

        $bestKey = null;
        foreach ($map as $key => $gid) {
            if (! str_contains($normalized, $key) && ! str_contains($key, $normalized)) {
                continue;
            }

            if ($bestKey === null || strlen($key) > strlen($bestKey)) {
                $bestKey = $key;
            }
        }

        return $bestKey !== null ? ($map[$bestKey] ?? null) : null;
    }

    private function isReferenceType(string $type): bool
    {
        return str_ends_with($type, 'reference');
    }

    private function isSubtypeConstrainedShopifyMetafield(string $namespace, string $key): bool
    {
        if ($namespace !== 'shopify') {
            return false;
        }

        return in_array($key, [
            'age-group',
            'jewelry-type',
            'target-gender',
            'bracelet-design',
            'earring-design',
            'necklace-design',
            'jewelry-material',
            'material',
            'color-pattern',
        ], true);
    }

    private function categorySupportsSubtypeConstrainedMetafield(
        string $namespace,
        string $key,
        ?string $currentCategoryId,
        ?string $currentCategoryName
    ): bool {
        if ($namespace !== 'shopify') {
            return true;
        }

        if (! $this->isJewelryOnlyShopifyMetafield($namespace, $key)) {
            return true;
        }

        $categoryText = $this->categoryContextLabel($currentCategoryId, $currentCategoryName);
        $normalized = strtolower(trim($categoryText));
        if ($normalized === '') {
            return false;
        }

        return str_contains($normalized, 'jewelry')
            || str_contains($normalized, 'bracelet')
            || str_contains($normalized, 'earring')
            || str_contains($normalized, 'necklace')
            || str_contains($normalized, 'charm');
    }

    private function isJewelryOnlyShopifyMetafield(string $namespace, string $key): bool
    {
        if ($namespace !== 'shopify') {
            return false;
        }

        return in_array($key, [
            'age-group',
            'jewelry-type',
            'target-gender',
            'bracelet-design',
            'earring-design',
            'necklace-design',
            'jewelry-material',
        ], true);
    }

    private function isGiftCardsCategoryContext(?string $currentCategoryId, ?string $currentCategoryName): bool
    {
        $id = trim((string) ($currentCategoryId ?? ''));
        if (strcasecmp($id, 'gid://shopify/TaxonomyCategory/gc') === 0) {
            return true;
        }

        $label = strtolower(trim($this->categoryContextLabel($currentCategoryId, $currentCategoryName)));

        return $label === 'gift cards' || str_contains($label, 'gift card');
    }

    private function categoryContextLabel(?string $currentCategoryId, ?string $currentCategoryName): string
    {
        $name = trim((string) ($currentCategoryName ?? ''));
        if ($name !== '') {
            return $name;
        }

        $fromGid = $this->categoryNameFromGid($currentCategoryId);
        if ($fromGid !== null) {
            return $fromGid;
        }

        return trim((string) ($currentCategoryId ?? ''));
    }

    private function categoryNameFromGid(?string $gid): ?string
    {
        $normalizedGid = $this->normalizeTaxonomyGid($gid);
        if ($normalizedGid === null) {
            return null;
        }

        if (array_key_exists($normalizedGid, $this->categoryNameByGidCache)) {
            return $this->categoryNameByGidCache[$normalizedGid];
        }

        $name = Category::query()
            ->where('shopify_taxonomy_gid', $normalizedGid)
            ->value('name');

        $resolved = is_string($name) ? trim($name) : null;
        $this->categoryNameByGidCache[$normalizedGid] = $resolved !== '' ? $resolved : null;

        return $this->categoryNameByGidCache[$normalizedGid];
    }

    private function normalizeMetafieldInputFromAccepted(string $header, string $value, string $type): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        if (str_starts_with($type, 'list.')) {
            return $this->normalizeListAcceptedValue($header, $trimmed) ?? $trimmed;
        }

        if ($this->isReferenceType($type)) {
            return $this->normalizeSingleAcceptedValue($header, $trimmed) ?? $trimmed;
        }

        return $trimmed;
    }

    private function normalizeSingleAcceptedValue(string $header, string $value): ?string
    {
        $map = $this->acceptedValuesByHeader()[$header] ?? [];
        if (empty($map)) {
            return null;
        }

        $normalized = $this->normalizeReferenceLabel($value);
        if ($normalized === '') {
            return null;
        }

        if (isset($map[$normalized])) {
            return $map[$normalized];
        }

        return $this->fuzzyAcceptedToken($map, $normalized);
    }

    private function normalizeListAcceptedValue(string $header, string $value): ?string
    {
        $map = $this->acceptedValuesByHeader()[$header] ?? [];
        if (empty($map)) {
            return null;
        }

        $parts = str_contains($value, ';')
            ? array_map('trim', explode(';', $value))
            : array_map('trim', explode(',', $value));
        $parts = array_values(array_filter($parts, fn ($item) => $item !== ''));
        if (empty($parts)) {
            return null;
        }

        $tokens = [];
        $seen = [];
        foreach ($parts as $part) {
            $normalized = $this->normalizeReferenceLabel($part);
            if ($normalized === '') {
                continue;
            }

            $canonical = $map[$normalized] ?? $this->fuzzyAcceptedToken($map, $normalized);
            if ($canonical === null) {
                $canonical = $normalized;
            }

            $canonicalNorm = $this->normalizeReferenceLabel($canonical);
            if ($canonicalNorm === '' || isset($seen[$canonicalNorm])) {
                continue;
            }

            $seen[$canonicalNorm] = true;
            $tokens[] = $canonical;
        }

        return empty($tokens) ? null : implode('; ', $tokens);
    }

    /**
     * @param  array<string, string>  $map
     */
    private function fuzzyAcceptedToken(array $map, string $normalized): ?string
    {
        if ($normalized === '') {
            return null;
        }

        $best = null;
        foreach ($map as $key => $canonical) {
            if (! str_contains($normalized, $key) && ! str_contains($key, $normalized)) {
                continue;
            }

            if ($best === null || strlen($key) > strlen($best)) {
                $best = $key;
            }
        }

        return $best !== null ? ($map[$best] ?? null) : null;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function acceptedValuesByHeader(): array
    {
        if ($this->acceptedValuesByHeaderCache !== null) {
            return $this->acceptedValuesByHeaderCache;
        }

        $path = $this->acceptedValuesCsvPath();
        if ($path === null || ! is_file($path)) {
            $this->acceptedValuesByHeaderCache = [];

            return [];
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            $this->acceptedValuesByHeaderCache = [];

            return [];
        }

        $headers = fgetcsv($handle);
        if (! is_array($headers) || empty($headers)) {
            fclose($handle);
            $this->acceptedValuesByHeaderCache = [];

            return [];
        }

        $headers = array_map(function ($header): string {
            $value = trim((string) $header);

            return ltrim($value, "\xEF\xBB\xBF");
        }, $headers);

        $map = [];
        while (($row = fgetcsv($handle)) !== false) {
            foreach ($headers as $index => $header) {
                if ($header === '') {
                    continue;
                }

                $raw = trim((string) ($row[$index] ?? ''));
                if ($raw === '') {
                    continue;
                }

                $tokens = $this->tokenizeAcceptedCell($header, $raw);
                foreach ($tokens as $token) {
                    $normalized = $this->normalizeReferenceLabel($token);
                    if ($normalized === '' || isset($map[$header][$normalized])) {
                        continue;
                    }
                    $map[$header][$normalized] = $token;
                }
            }
        }

        fclose($handle);
        $this->acceptedValuesByHeaderCache = $map;

        return $map;
    }

    /**
     * @return array<int, string>
     */
    private function tokenizeAcceptedCell(string $header, string $value): array
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return [];
        }

        if ($header === HeaderStore::TAGS || str_contains($header, '(product.metafields.shopify.')) {
            $parts = str_contains($trimmed, ';')
                ? array_map('trim', explode(';', $trimmed))
                : array_map('trim', explode(',', $trimmed));

            return array_values(array_filter($parts, fn ($item) => $item !== ''));
        }

        return [$trimmed];
    }

    private function acceptedValuesCsvPath(): ?string
    {
        $candidates = [
            storage_path('app/private/templates/shopify-accepted-values.csv'),
            storage_path('app/private/shoppify-acceeped-values.csv'),
            storage_path('app/private/shopify-accepted-values.csv'),
            storage_path('app/private/shopify-acceppted-values.csv'),
            storage_path('app/private/tempates/shopify-acceppted-values.csv'),
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function graphql(string $query, array $variables = [], ?callable $beforeRequest = null): array
    {
        $this->imageSyncMutex?->assertOwned();

        return $this->client->graphql($query, $variables, $beforeRequest);
    }

    private function updateImages(
        Product $product,
        string $productId,
        array $_rowDataList,
        array $details,
        ?array $selectedImageIds = null,
        bool $allowRemoteDeletedRestore = false,
    ): array {
        if (! $this->imageSyncLockHeld) {
            $lock = new ImageSyncMutex;
            if (! $lock->acquire((int) $product->id)) {
                return [[
                    'product_id' => $product->id,
                    'warning' => "Image sync for product {$product->id} skipped because another sync is already running.",
                ]];
            }

            $this->imageSyncLockHeld = true;
            $this->imageSyncMutex = $lock;
            try {
                return $this->updateImages(
                    $product,
                    $productId,
                    $_rowDataList,
                    $details,
                    $selectedImageIds,
                    $allowRemoteDeletedRestore,
                );
            } finally {
                $this->imageSyncLockHeld = false;
                $this->imageSyncMutex = null;
                $lock->release();
            }
        }

        $this->imageSyncMutex->assertOwned();
        $current = (new ShopifyProductMediaReader($this->client))->read($productId, 'ProductImageSyncMedia');
        $this->imageSyncMutex->assertOwned();
        $details = array_replace($details, $current);
        $warnings = [];
        $selectedImageIds = $selectedImageIds !== null
            ? array_values(array_unique(array_map('intval', $selectedImageIds)))
            : null;
        $selectedImageIdMap = $selectedImageIds !== null
            ? array_fill_keys($selectedImageIds, true)
            : null;
        $selectedSync = $selectedImageIdMap !== null;
        $matchedExistingIds = [];

        $imageQuery = $product->allImages()->useWritePdo()
            ->where('sync_state', '!=', Image::SYNC_STATE_LOCAL_DELETED)
            ->where(function ($query): void {
                $query->whereNull('is_duplicate_hidden')
                    ->orWhere('is_duplicate_hidden', false);
            });

        if (! $allowRemoteDeletedRestore) {
            $imageQuery->where('sync_state', '!=', Image::SYNC_STATE_REMOTE_DELETED);
        }

        if ($selectedImageIdMap !== null) {
            $imageQuery->whereIn('id', array_keys($selectedImageIdMap));
        }

        $desiredImages = $imageQuery
            ->with('imageAsset')
            ->orderByRaw('CASE WHEN position IS NULL THEN 1 ELSE 0 END')
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->values()
            ->map(function (Image $image, int $index) use ($allowRemoteDeletedRestore): array {
                return [
                    'image' => $image,
                    'shopify_id' => $this->nullIfEmpty($image->shopify_id),
                    'current_url' => $this->normalizeMediaUrl($image->src),
                    'sync_url' => $this->nullIfEmpty($image->desiredSyncSourceUrl()),
                    'preferred_filename' => $image->preferredFilename(),
                    // Ordinary photograph sync must never publish an unreviewed CMS description.
                    'alt' => app(ImageAltTextBackfillService::class)->approvedUploadAlt($image)
                        ?? $this->nullIfEmpty($image->shopify_alt_text),
                    'position' => $this->normalizeImagePosition($image->position),
                    'index' => $index,
                    'matched_media_id' => null,
                    'requires_republish' => $image->needsShopifyRepublish()
                        || ($allowRemoteDeletedRestore && $image->sync_state === Image::SYNC_STATE_REMOTE_DELETED),
                ];
            })
            ->sortBy(fn (array $row): string => sprintf(
                '%010d-%010d',
                $row['position'] ?? 2147483647,
                $row['index']
            ))
            ->values();
        $occupiedPositions = [];
        $seenPhotographs = [];
        $desiredImages = $desiredImages->map(function (array $row) use (&$occupiedPositions, &$seenPhotographs, &$warnings, $product): array {
            $imageId = (int) $row['image']->id;
            $position = $row['position'];
            if ($position !== null && isset($occupiedPositions[$position])) {
                $warnings[] = [
                    'product_id' => $product->id,
                    'warning' => "Image {$imageId} shares position {$position} with image {$occupiedPositions[$position]}. Both records were kept and no additional Shopify file was created for that collision.",
                ];
                $row['duplicate_position'] = true;
            } elseif ($position !== null) {
                $occupiedPositions[$position] = $imageId;
            }
            $identity = $row['shopify_id'] ?: $row['sync_url'] ?: $row['current_url'];
            if (is_string($identity) && $identity !== '' && isset($seenPhotographs[$identity])) {
                $warnings[] = [
                    'product_id' => $product->id,
                    'warning' => "Image {$imageId} repeats image {$seenPhotographs[$identity]}. It was not uploaded again.",
                ];
                $row['repeat_photograph'] = $seenPhotographs[$identity];
            } elseif (is_string($identity) && $identity !== '') {
                $seenPhotographs[$identity] = $imageId;
            }

            return $row;
        })->values();

        $operations = app(ImageUploadOperations::class);
        $desiredImages = $desiredImages->map(function (array $row) use ($operations, $details, &$matchedExistingIds, &$warnings, $product): array {
            $image = $row['image'];
            if (ImageOwnership::effective($image) === ImageOwnership::UNRESOLVED) {
                $row['blocked'] = true;
                $warnings[] = ['product_id' => $product->id, 'warning' => "Stack image {$image->id} has unresolved ownership. It was preserved and not uploaded."];

                return $row;
            }
            if (ImageOwnership::isInherited($image)) {
                $source = Image::query()->find((int) $image->source_image_id);
                $sync = app(StackImageSync::class);
                if ($source instanceof Image && $sync->photographAuthorized($source)) {
                    $source->loadMissing('imageAsset');
                    if (! $source->imageAsset?->isAvailable() || (int) $source->image_asset_id !== (int) $image->image_asset_id) {
                        $row['blocked'] = true;
                        $existingId = trim((string) $image->shopify_id);
                        $attached = $existingId !== '' && collect($details['media']['nodes'] ?? [])->contains(
                            fn ($node): bool => is_array($node) && ($node['id'] ?? null) === $existingId
                        );
                        if ($attached && ! $row['requires_republish']) {
                            $row['matched_media_id'] = $existingId;
                            $matchedExistingIds[] = $existingId;
                        }
                        $warnings[] = ['product_id' => $product->id, 'warning' => (int) $source->image_asset_id !== (int) $image->image_asset_id
                            ? "Stack image {$image->id} no longer has the authorized photograph. Its current file was not substituted and published Shopify media was left unchanged."
                            : "Stack image {$image->id} has an authorized photograph but the CMS backup is missing. Published Shopify media was left unchanged."];

                        return $row;
                    }
                }
                $cmsAuthorized = $source instanceof Image
                    && $sync->stackIsActive($product)
                    && $sync->photographAuthorized($source)
                    && (int) $source->image_asset_id === (int) $image->image_asset_id;
                $blindAuthorized = (bool) config('images.component_stack_blind_publication', false) && $cmsAuthorized;
                $publishable = $source instanceof Image
                    && (int) $source->image_asset_id === (int) $image->image_asset_id
                    && (app(ComponentPhotographSelector::class)->publicationAllowed($source)
                        || app(ImageAltTextBackfillService::class)->canPublishInheritedPhotograph($image)
                        || $cmsAuthorized
                        || $blindAuthorized
                        || $sync->stackCapturedPhotograph($image))
                    && app(ImageAltTextBackfillService::class)->copyHasCurrentSource($image);
                if (! $publishable) {
                    $existingId = trim((string) $image->shopify_id);
                    $attached = $existingId !== '' && collect($details['media']['nodes'] ?? [])->contains(
                        fn ($node): bool => is_array($node) && ($node['id'] ?? null) === $existingId
                    );
                    $row['blocked'] = true;
                    if ($attached && ! $row['requires_republish']) {
                        $row['matched_media_id'] = $existingId;
                        $matchedExistingIds[] = $existingId;

                        return $row;
                    }
                    $warnings[] = ['product_id' => $product->id, 'warning' => "Stack image {$image->id} is inherited and its current component generation is not approved and confirmed on Shopify. It was not uploaded."];

                    return $row;
                }
            }
            $operation = $operations->active($image);
            if ($operation !== null && (int) $operation->image_asset_id !== (int) $image->image_asset_id) {
                if (! $operations->supersedePreviousUpload($image, $operation, $details['media']['nodes'])) {
                    $pending = $operations->active($image);
                    $warnings[] = ['product_id' => $product->id, 'warning' => "Position {$image->position}: ".$pending?->error, 'processing' => $pending?->status === 'processing'];
                    $row['blocked'] = true;

                    return $row;
                }
                $operation = null;
            }
            if ($operation !== null) {
                $node = $this->confirmRecordedUpload($image, $operation, $details['media']['nodes']);
                if ($node !== null && ! $this->photographReplacementIsUnauthorized($image)) {
                    $this->imageSyncMutex->assertOwned();
                    $this->markImageSynced($image, $node['id'], $row['preferred_filename'], $node['image']['url'], $operation);
                    $row['matched_media_id'] = $node['id'];
                    $matchedExistingIds[] = $node['id'];
                    $row['blocked'] = false;
                } else {
                    if ($node !== null) {
                        $warnings[] = ['product_id' => $product->id, 'warning' => $this->unauthorizedPhotographWarning($image)];
                    } else {
                        $pending = $operations->active($image);
                        $reason = $pending?->error ?? 'The upload still needs confirmation.';
                        $warnings[] = ['product_id' => $product->id, 'warning' => "Position {$image->position}: ".$reason, 'processing' => $pending?->status === 'processing'];
                    }
                    $row['blocked'] = true;
                }

                return $row;
            }
            if ($image->shopify_media_create_uncertain) {
                $row['blocked'] = true;
                $warnings[] = ['product_id' => $product->id, 'warning' => "Image {$image->id} requires manual reconciliation of a legacy uncertain upload."];

                return $row;
            }
            if (! ImageOwnership::isInherited($image) && $this->photographReplacementIsUnauthorized($image)) {
                $row['blocked'] = true;
                $existingId = trim((string) $image->shopify_id);
                $attached = $existingId !== '' && collect($details['media']['nodes'] ?? [])->contains(
                    fn ($node): bool => is_array($node) && ($node['id'] ?? null) === $existingId
                );
                if ($attached) {
                    $row['matched_media_id'] = $existingId;
                    $matchedExistingIds[] = $existingId;
                }
                if ($row['requires_republish'] || ! $attached) {
                    $warnings[] = ['product_id' => $product->id, 'warning' => $this->unauthorizedPhotographWarning($image)];
                }

                return $row;
            }
            $row['blocked'] = false;
            $assetKey = $image->imageAsset ? hash('sha256', $product->shopify_id.':'.$image->imageAsset->sha256) : null;
            $recordedId = $assetKey ? DB::table('image_upload_operations')->useWritePdo()->where('asset_key', $assetKey)->value('media_id') : null;
            $changedPhotograph = $image->shopify_identity_unresolved || $this->imageBytesChangedSinceShopifySync($image);
            $paths = collect([$image->shopify_cdn_url, $image->src, $image->imageAsset?->source_url])
                ->reject(fn ($url) => ShopifyMediaPath::isCmsDeliveryUrl($url))
                ->map(fn ($url) => ShopifyMediaPath::canonical($url))->filter()->unique();
            if ($changedPhotograph) {
                $paths = collect();
            }
            $componentMediaIds = ImageOwnership::isInherited($image)
                ? Image::query()->whereIn('product_id', app(StackComponentCatalog::class)->componentIds($product))->whereNotNull('shopify_id')->pluck('shopify_id')->all()
                : [];
            $candidates = collect($details['media']['nodes'])->filter(fn (array $node): bool => ! in_array($node['id'] ?? '', $componentMediaIds, true) && preg_match('~^gid://shopify/MediaImage/\d+$~', (string) ($node['id'] ?? '')) === 1
                && (($node['id'] ?? '') === $recordedId || (! $changedPhotograph && ($node['id'] ?? '') === $image->shopify_id) || $paths->contains(ShopifyMediaPath::canonical($node['image']['url'] ?? null)))
            )->values();
            if ($candidates->isEmpty() && $image->image_asset_id) {
                $currentImages = collect($details['media']['nodes'])->filter(fn (array $node): bool => ! in_array($node['id'] ?? '', $componentMediaIds, true) && preg_match('~^gid://shopify/MediaImage/\d+$~', (string) ($node['id'] ?? '')) === 1);
                // A renamed file is still the same photograph. Current attachment
                // plus exact original bytes is independent of SKU/position/URL.
                foreach ($currentImages as $node) {
                    if (! ShopifyProductMediaReader::ready($node)) {
                        // Known identity candidates and active upload claims are checked above.
                        // Unrelated processing media is not evidence about this photograph.

                        continue;
                    }
                    if (app(ImagePhotographEvidence::class)->matchesMedia($image, $node)) {
                        $candidates->push($node);
                    }
                }
            }
            if ($candidates->count() > 1) {
                $row['blocked'] = true;
            } elseif ($candidates->count() === 1) {
                $node = $candidates->first();
                $proven = $image->image_asset_id
                    ? ($operations->confirmedAttachment($image, $node['id']) || app(ImagePhotographEvidence::class)->matchesMedia($image, $node))
                    : ($node['id'] === $image->shopify_id && ! $row['requires_republish']);
                if ($proven && ShopifyProductMediaReader::ready($node) && ! $this->photographReplacementIsUnauthorized($image)) {
                    $this->markImageSynced($image, $node['id'], $row['preferred_filename'], $node['image']['url'] ?? null);
                    $row['matched_media_id'] = $node['id'];
                    $row['requires_republish'] = false;
                    $matchedExistingIds[] = $node['id'];
                } elseif ($proven && ShopifyProductMediaReader::ready($node) && $this->photographReplacementIsUnauthorized($image)) {
                    $row['blocked'] = true;
                    $warnings[] = ['product_id' => $product->id, 'warning' => $this->unauthorizedPhotographWarning($image)];
                } elseif (! $proven && $this->recordApprovedPositionReplacement($image, $row, $node, $details['media']['nodes'])) {
                    $row['requires_republish'] = true;
                } else {
                    $row['blocked'] = true;
                }
            }
            if ($row['matched_media_id'] === null && filled($image->shopify_id)) {
                $attached = collect($details['media']['nodes'] ?? [])->contains(
                    fn ($node): bool => is_array($node) && ($node['id'] ?? null) === $image->shopify_id
                );
                // A stale id that is no longer attached, or a photograph whose bytes
                // changed, must be uploaded. An attached file that was not proved is
                // kept and never replaced by a second upload.
                if ($attached && ! $row['requires_republish']) {
                    $row['blocked'] = true;
                }
            }

            return $row;
        });

        // Absence is never an implicit instruction to detach or merge media.
        $desiredImages = $desiredImages->map(function (array $row) use ($productId, $details, $operations, &$warnings, $product): array {
            $image = $row['image'];
            if (($row['repeat_photograph'] ?? null) !== null && $row['matched_media_id'] === null) {
                $row['blocked'] = true;

                return $row;
            }
            if ($row['matched_media_id'] !== null || ($row['blocked'] ?? false)) {
                return $row;
            }
            if ($row['sync_url'] === null) {
                $warnings[] = ['product_id' => $product->id, 'warning' => "Image {$image->id} has no immutable backed-up source."];

                return $row;
            }
            if (! $this->photographReadyToPublish($image)) {
                $row['blocked'] = true;
                $warnings[] = ['product_id' => $product->id, 'warning' => $this->unauthorizedPhotographWarning($image)];

                return $row;
            }
            $this->imageSyncMutex->assertOwned();
            $operation = $operations->claim($image, $productId, $details['media']['nodes']);
            if ($operation === null) {
                $warnings[] = ['product_id' => $product->id, 'warning' => "Image {$image->id} shares a recorded upload or has an unresolved operation. Review without creating another file."];

                return $row;
            }
            try {
                $data = $this->graphql($this->productCreateMediaMutation(), [
                    'productId' => $productId,
                    'media' => [array_filter([
                        'originalSource' => $operation->source_url,
                        'mediaContentType' => 'IMAGE',
                        'alt' => $row['alt'],
                    ], fn ($value) => $value !== null)],
                ]);
                $payload = $data['productCreateMedia'] ?? null;
                $id = is_array($payload) ? data_get($payload, 'media.0.id') : null;
                if (is_string($id) && preg_match('~^gid://shopify/MediaImage/\d+$~', $id)) {
                    $operations->record($operation, 'processing', $id);
                } else {
                    $operations->record($operation, 'needs_review', error: 'No definitive media id was returned. Review before allowing another create.');
                }
                $operation = $operations->active($image);
                $media = (new ShopifyProductMediaReader($this->client))->media($productId, 'ProductImageCreatedMedia');
                $node = $this->confirmRecordedUpload($image, $operation, $media);
                if ($node !== null) {
                    $this->imageSyncMutex->assertOwned();
                    $this->markImageSynced($image, $node['id'], $row['preferred_filename'], $node['image']['url'], $operation);
                    $row['matched_media_id'] = $node['id'];
                } else {
                    $pending = $operations->active($image);
                    $reason = $pending?->error ?? 'The upload still needs confirmation.';
                    $warnings[] = ['product_id' => $product->id, 'warning' => "Position {$image->position}: ".$reason, 'processing' => $pending?->status === 'processing'];
                }
            } catch (\Throwable $exception) {
                $operations->record($operations->active($image) ?? $operation, 'needs_review', error: $exception->getMessage());
                $warnings[] = ['product_id' => $product->id, 'warning' => "Image {$image->id} has an uncertain upload: ".$exception->getMessage()];
            }

            return $row;
        });
        if (collect($warnings)->contains(fn (array $warning): bool => $warning['processing'] ?? false)) {
            $this->rememberPhotographOutcomes($product, $desiredImages, $warnings);

            return $warnings;
        }
        $galleryConfirmed = $desiredImages->every(fn (array $row): bool => filled($row['matched_media_id']) && ! ($row['blocked'] ?? false)
        );
        if (! $selectedSync && $desiredImages->isNotEmpty() && $galleryConfirmed) {
            $remoteImages = array_values(array_filter($details['media']['nodes'], fn (array $node): bool => preg_match('~^gid://shopify/MediaImage/\d+$~', (string) ($node['id'] ?? '')) === 1
            ));
            $retainedIds = $desiredImages->pluck('matched_media_id')->all();
            foreach ($desiredImages as $row) {
                $previous = $row['position'] === null ? null : ($remoteImages[$row['position'] - 1] ?? null);
                if ($previous !== null && ! in_array($previous['id'], $retainedIds, true)) {
                    $this->recordApprovedPositionReplacement($row['image'], $row, $previous, $remoteImages);
                }
            }
        }
        foreach ($desiredImages as $row) {
            if (filled($row['matched_media_id']) && ! ($row['blocked'] ?? false)) {
                $warnings = array_merge($warnings, $this->retireReplacedPosition($product, $row['image'], $row['matched_media_id']));
                if (ImageOwnership::isInherited($row['image'])) {
                    $prior = $product->allImages()->where('ownership', ImageOwnership::COMPONENT_INHERITED)
                        ->where('source_image_id', $row['image']->source_image_id)
                        ->where('image_asset_id', '!=', $row['image']->image_asset_id)
                        ->where('duplicate_hidden_reason', ComponentStackPropagation::OUTSIDE_PRIMARY_GALLERY)
                        ->where('sync_state', '!=', Image::SYNC_STATE_LOCAL_DELETED)
                        ->whereNotNull('shopify_id')->get();
                    foreach ($prior as $old) {
                        $status = app(ComponentStackPropagation::class)->retirePlannedAssociation($product, $old);
                        if ($status !== 'confirmed' && $status !== 'preserved') {
                            $warnings[] = ['product_id' => $product->id, 'warning' => "Image {$row['image']->id} at position {$row['image']->position}: the previous inherited Shopify attachment still needs confirmation of removal."];
                        }
                    }
                }
            }
        }

        if ($selectedSync) {
            $warnings = array_merge($warnings, $this->reorderSelectedProductImages($product, $productId, $desiredImages));
        } elseif ($galleryConfirmed) {
            $warnings = array_merge($warnings, $this->reorderProductImages($product, $productId, $desiredImages, verifyOrder: true));
        }

        $this->rememberPhotographOutcomes($product, $desiredImages, $warnings);

        return $warnings;
    }

    private function confirmRecordedUpload(Image $image, object $operation, array $media): ?array
    {
        $operations = app(ImageUploadOperations::class);
        $node = $operations->reconcile($image, $operation, $media);
        if ($node !== null || $operations->active($image)?->status !== 'processing') {
            return $node;
        }

        // Shopify may acknowledge creation before the attachment becomes readable.
        // Only repeat the read. The durable operation guards the create mutation.
        usleep(500000);
        $this->imageSyncMutex->assertOwned();
        $media = (new ShopifyProductMediaReader($this->client))->media($operation->product_gid, 'ProductImageCreatedMedia');

        return $operations->reconcile($image, $operation, $media);
    }

    /** @return array<int, array{product_id:int, warning:string}> */
    private function recordApprovedPositionReplacement(Image $image, array $row, array $node, array $media): bool
    {
        $position = $row['position'];
        $oldId = $node['id'];
        if ($position === null || $row['sync_url'] === null || ! $image->image_asset_id
            || ImageOwnership::isInherited($image) || ! ShopifyProductMediaReader::ready($node)
            || data_get(array_values($media), ($position - 1).'.id') !== $oldId
            || ! $this->photographReadyToPublish($image)
            || Image::query()->where('product_id', $image->product_id)->where('id', '!=', $image->id)
                ->where('shopify_id', $oldId)->exists()) {
            return false;
        }

        $snapshot = $image->getRawOriginal();
        $snapshot['shopify_id'] = $oldId;
        DB::table('image_revisions')->insert([
            'image_id' => $image->id,
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'reason' => 'Approved Shopify position replacement',
            'created_at' => now(),
        ]);

        return true;
    }

    private function retireReplacedPosition(Product $product, Image $image, string $replacementId): array
    {
        $warnings = [];
        $image->refresh();
        $snapshots = DB::table('image_revisions')->where('image_id', $image->id)
            ->whereIn('reason', [
                'S3 photograph replacement',
                'Agent photograph replacement',
                'Local photograph replacement',
            ])->pluck('snapshot');
        $oldMediaIds = $snapshots->map(fn (string $snapshot): array => json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR))
            ->filter(fn (array $snapshot): bool => (int) ($snapshot['product_id'] ?? 0) === (int) $product->id
                && empty($snapshot['shopify_identity_unresolved'])
                && (($snapshot['sync_state'] ?? null) === Image::SYNC_STATE_SYNCED
                    || (($snapshot['sync_state'] ?? null) === Image::SYNC_STATE_LOCAL_UPDATED
                        && (int) ($snapshot['image_asset_id'] ?? 0) > 0
                        && (int) $snapshot['image_asset_id'] === (int) ($snapshot['last_shopify_synced_image_asset_id'] ?? 0))))
            ->pluck('shopify_id')->filter(fn ($id): bool => is_string($id) && preg_match('~^gid://shopify/MediaImage/\d+$~', $id) === 1)
            ->unique();

        $supersededUploads = DB::table('image_upload_operations')->where('image_id', $image->id)
            ->where('product_gid', $product->shopify_id)->where('status', 'superseded')
            ->where('image_asset_id', '!=', $image->image_asset_id)->pluck('media_id');
        $positionReplacements = DB::table('image_revisions')->where('image_id', $image->id)
            ->where('reason', 'Approved Shopify position replacement')->pluck('snapshot')
            ->map(fn (string $snapshot): array => json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR))
            ->filter(fn (array $snapshot): bool => (int) ($snapshot['product_id'] ?? 0) === (int) $product->id)
            ->pluck('shopify_id');
        foreach ($oldMediaIds->merge($supersededUploads)->merge($positionReplacements)->filter()->unique() as $oldId) {
            if ($oldId === $replacementId) {
                continue;
            }
            $key = ['image_id' => $image->id, 'old_media_id' => $oldId, 'generation_id' => 0];
            DB::table('inherited_media_retirements')->insertOrIgnore($key + [
                'stack_product_id' => $product->id, 'replacement_image_id' => $image->id,
                'replacement_media_id' => $replacementId, 'status' => 'pending',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $intent = DB::table('inherited_media_retirements')->where($key);
            if (in_array($intent->value('status'), ['confirmed', 'retained'], true)) {
                continue;
            }
            try {
                $assertCurrent = function () use ($product, $image, $replacementId): void {
                    $fresh = $image->fresh();
                    if (! $fresh || (int) $fresh->product_id !== (int) $product->id
                        || $fresh->shopify_id !== $replacementId || $fresh->image_asset_id !== $image->image_asset_id
                        || $fresh->sync_state !== Image::SYNC_STATE_SYNCED || $fresh->is_duplicate_hidden) {
                        throw new \RuntimeException('The replacement changed during Shopify synchronization.');
                    }
                };
                $this->retireStackProductMedia($product, $oldId, $replacementId, $assertCurrent, (int) $image->id, true);
                $intent->update(['status' => 'confirmed', 'updated_at' => now()]);
            } catch (\Throwable $exception) {
                $warnings[] = [
                    'product_id' => $product->id,
                    'warning' => "Image {$image->id} at position {$image->position}: the replacement is attached but Shopify cleanup is incomplete. ".$exception->getMessage(),
                ];
            }
        }

        return $warnings;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $desiredImages
     * @param  array<int, array{product_id:int, warning:string}>  $warnings
     */
    private function rememberPhotographOutcomes(Product $product, Collection $desiredImages, array $warnings): void
    {
        foreach ($desiredImages as $row) {
            /** @var Image $image */
            $image = $row['image'];
            $image->refresh();
            $matched = is_string($row['matched_media_id'] ?? null) && $row['matched_media_id'] !== '';
            $blocked = (bool) ($row['blocked'] ?? false);
            $attached = $matched && ! $blocked && ! $image->shopify_media_create_uncertain;
            $warning = $this->photographWarningForImage($warnings, (int) $image->id);
            $this->photographPublication[(int) $product->id][(int) $image->id] = [
                'attached' => $attached,
                'blocker' => $attached ? null : $this->classifyPhotographBlocker($image, $warning),
            ];
        }
    }

    /**
     * @param  array<int, array{product_id:int, warning:string}>  $warnings
     */
    private function photographWarningForImage(array $warnings, int $imageId): ?string
    {
        foreach ($warnings as $warning) {
            $text = (string) ($warning['warning'] ?? '');
            if (preg_match('/\b[Ii]mage '.$imageId.'\b/', $text) === 1) {
                return $text;
            }
        }

        return null;
    }

    private function classifyPhotographBlocker(Image $image, ?string $warning, ?array $decision = null): string
    {
        $warning = trim((string) $warning);
        $classification = (string) ($decision['classification'] ?? '');
        $category = match (true) {
            $image->shopify_media_create_uncertain || str_contains($warning, 'uncertain') => 'Uncertain Shopify mutation awaiting reconciliation.',
            str_contains($warning, 'not an authorized photograph') || str_contains($warning, 'not approved and confirmed') => 'Missing current photograph approval.',
            str_contains($warning, 'awaiting upload') || str_contains($warning, 'not marked synced') => 'Photograph upload pending.',
            $classification === 'processing' || str_contains($warning, 'not ready') => 'Shopify media still processing.',
            $classification === 'unresolved_provenance' || str_contains($warning, 'backed-up source') || str_contains($warning, 'backup is missing') => 'Photograph source unavailable.',
            default => 'No verifiable attached media.',
        };
        $detail = $warning;
        if ($detail === '') {
            $detail = trim((string) ($decision['evidence'] ?? ''));
        }
        if (str_contains($detail, 'no MediaImage id')) {
            $detail = '';
        }
        $lead = 'Photograph publication or reconciliation is required. '.$category;

        return $detail !== '' ? $lead.' '.$detail : $lead;
    }

    /**
     * A one-file gallery cannot prove that every approved image is attached and ordered.
     *
     * @return array<int, array{product_id:int, warning:string}>
     */
    private function unverifiedImageOrderWarnings(Product $product, Collection $desiredImages, string $prefix): array
    {
        $warnings = [];
        foreach ($desiredImages as $desiredImage) {
            if ($desiredImage['matched_media_id'] !== null) {
                continue;
            }
            /** @var Image $image */
            $image = $desiredImage['image'];
            $warnings[] = [
                'product_id' => $product->id,
                'warning' => "{$prefix} for image {$image->id} because the product media ID is not available yet.",
            ];
        }
        $matchedCount = $desiredImages->filter(fn (array $row): bool => $row['matched_media_id'] !== null)->count();
        if ($matchedCount > 1) {
            $warnings[] = [
                'product_id' => $product->id,
                'warning' => 'Image order could not be verified because Shopify returned fewer media records than the approved images.',
            ];
        }

        return $warnings;
    }

    private function reorderSelectedProductImages(Product $product, string $productId, Collection $desiredImages): array
    {
        $warnings = [];

        if ($desiredImages->isEmpty()) {
            return $warnings;
        }

        $details = (new ShopifyProductMediaReader($this->client))->read($productId, 'ProductImageReorderMedia');
        $mediaNodes = collect(data_get($details, 'media.nodes', []))
            ->filter(fn ($node) => is_array($node))
            ->map(function (array $node): array {
                return [
                    'id' => trim((string) ($node['id'] ?? '')),
                    'url' => trim((string) data_get($node, 'image.url', '')),
                ];
            })
            ->filter(fn (array $row) => $row['id'] !== '')
            ->values();

        if ($mediaNodes->count() <= 1) {
            return array_merge($warnings, $this->unverifiedImageOrderWarnings($product, $desiredImages, 'Selected image reorder skipped'));
        }

        $mediaIdByUrl = $mediaNodes
            ->filter(fn (array $row) => $row['url'] !== '')
            ->mapWithKeys(fn (array $row): array => [$row['url'] => $row['id']])
            ->all();
        $currentMediaIds = $mediaNodes
            ->pluck('id')
            ->all();

        $selectedPlacements = [];
        foreach ($desiredImages
            ->sortBy(fn (array $row): string => sprintf('%010d-%010d', $row['position'] ?? 2147483647, $row['index']))
            ->values() as $desiredImage) {
            $mediaId = $desiredImage['matched_media_id'];

            if ($mediaId === null) {
                /** @var Image $image */
                $image = $desiredImage['image'];
                $warnings[] = [
                    'product_id' => $product->id,
                    'warning' => "Selected image reorder skipped for image {$image->id} because the product media ID is not available yet.",
                ];

                continue;
            }

            $selectedPlacements[] = [
                'media_id' => $mediaId,
                'target_position' => $desiredImage['position'] ?? (count($currentMediaIds) + count($selectedPlacements) + 1),
            ];
        }

        if (empty($selectedPlacements)) {
            return $warnings;
        }

        $selectedMediaIds = array_values(array_unique(array_map(
            fn (array $placement): string => $placement['media_id'],
            $selectedPlacements
        )));

        $desiredOrder = array_values(array_filter(
            $currentMediaIds,
            fn (string $id): bool => ! in_array($id, $selectedMediaIds, true)
        ));

        foreach ($selectedPlacements as $placement) {
            $desiredOrder = array_values(array_filter(
                $desiredOrder,
                fn (string $id): bool => $id !== $placement['media_id']
            ));

            $insertAt = max(0, min(count($desiredOrder), ((int) $placement['target_position']) - 1));
            array_splice($desiredOrder, $insertAt, 0, [$placement['media_id']]);
        }

        if ($desiredOrder === $currentMediaIds) {
            return $warnings;
        }

        $moves = [];
        foreach ($desiredOrder as $position => $mediaId) {
            $moves[] = [
                'id' => $mediaId,
                'newPosition' => (string) $position,
            ];
        }

        try {
            $reorderData = $this->graphql($this->productReorderMediaMutation(), [
                'id' => $productId,
                'moves' => $moves,
            ]);

            $reorderErrors = data_get($reorderData, 'productReorderMedia.mediaUserErrors', []);
            if (is_array($reorderErrors) && ! empty($reorderErrors)) {
                $messages = $this->formatUserErrors($reorderErrors, 'media');
                $warnings[] = [
                    'product_id' => $product->id,
                    'warning' => $messages !== '' ? $messages : 'Shopify selected image reorder failed.',
                ];
            }
        } catch (\Throwable $e) {
            $warnings[] = [
                'product_id' => $product->id,
                'warning' => 'Shopify selected image reorder failed: '.$e->getMessage(),
            ];
        }

        return $warnings;
    }

    /**
     * @param  Collection<int, array{image:Image,shopify_id:?string,current_url:?string,sync_url:?string,preferred_filename:string,alt:?string,position:?int,index:int,matched_media_id:?string,requires_republish:bool,previous_media_id:?string,previous_media_mode:?string}>  $desiredImages
     * @return array<int, array{product_id:int, warning:string}>
     */
    private function reorderProductImages(Product $product, string $productId, Collection $desiredImages, bool $verifyOrder = false): array
    {
        $warnings = [];

        if ($desiredImages->isEmpty()) {
            return $warnings;
        }

        $details = (new ShopifyProductMediaReader($this->client))->read($productId, 'ProductImageReorderMedia');
        $mediaNodes = collect(data_get($details, 'media.nodes', []))
            ->filter(fn ($node) => is_array($node))
            ->map(function (array $node): array {
                return [
                    'id' => trim((string) ($node['id'] ?? '')),
                    'url' => trim((string) data_get($node, 'image.url', '')),
                ];
            })
            ->filter(fn (array $row) => $row['id'] !== '')
            ->values();

        if ($mediaNodes->count() <= 1) {
            return array_merge($warnings, $this->unverifiedImageOrderWarnings($product, $desiredImages, 'Shopify image reorder skipped'));
        }

        $mediaIdByUrl = $mediaNodes
            ->filter(fn (array $row) => $row['url'] !== '')
            ->mapWithKeys(fn (array $row): array => [$row['url'] => $row['id']])
            ->all();
        $currentMediaIds = $mediaNodes
            ->pluck('id')
            ->all();

        $desiredMediaIds = [];
        foreach ($desiredImages as $desiredImage) {
            $mediaId = $desiredImage['matched_media_id'];

            if ($mediaId === null) {
                /** @var Image $image */
                $image = $desiredImage['image'];
                $warnings[] = [
                    'product_id' => $product->id,
                    'warning' => "Shopify image reorder skipped for image {$image->id} because the product media ID is not available yet.",
                ];

                continue;
            }

            $desiredMediaIds[] = $mediaId;
        }

        $desiredMediaIds = array_values(array_unique($desiredMediaIds));

        if (empty($desiredMediaIds)) {
            return $warnings;
        }

        $desiredOrder = array_values(array_merge(
            $desiredMediaIds,
            collect($currentMediaIds)
                ->reject(fn (string $id): bool => in_array($id, $desiredMediaIds, true))
                ->sortBy(fn (string $id): int => str_starts_with($id, 'gid://shopify/MediaImage/') ? 0 : 1)
                ->values()
                ->all()
        ));

        if ($desiredOrder === $currentMediaIds) {
            return $warnings;
        }

        $moves = [];
        foreach ($desiredOrder as $position => $mediaId) {
            $moves[] = [
                'id' => $mediaId,
                'newPosition' => (string) $position,
            ];
        }

        try {
            $reorderData = $this->graphql($this->productReorderMediaMutation(), [
                'id' => $productId,
                'moves' => $moves,
            ]);

            $reorderErrors = data_get($reorderData, 'productReorderMedia.mediaUserErrors', []);
            if (is_array($reorderErrors) && ! empty($reorderErrors)) {
                $messages = $this->formatUserErrors($reorderErrors, 'media');
                $warnings[] = [
                    'product_id' => $product->id,
                    'warning' => $messages !== '' ? $messages : 'Shopify image reorder failed.',
                ];
            } elseif ($verifyOrder) {
                $confirmed = (new ShopifyProductMediaReader($this->client))->media($productId, 'ProductImageOrderConfirmation');
                if (array_column($confirmed, 'id') !== $desiredOrder) {
                    Image::query()->whereIn('id', $desiredImages->map(fn (array $row) => $row['image']->id))
                        ->update(['shopify_image_sync_error' => Image::ORDER_CONFIRMATION_PENDING]);
                    $warnings[] = ['product_id' => $product->id, 'warning' => Image::ORDER_CONFIRMATION_PENDING, 'processing' => true];
                }
            }
        } catch (\Throwable $e) {
            $warnings[] = [
                'product_id' => $product->id,
                'warning' => 'Shopify image reorder failed: '.$e->getMessage(),
            ];
        }

        return $warnings;
    }

    /**
     * @param  array<int, array>  $rowDataList
     * @return array<int, array{product_id:int, warning:string}>
     */
    private function syncVariantMediaAssignments(Product $product, string $productId, array $rowDataList, ?array $selectedImageIds = null): array
    {
        $warnings = [];
        $synchronizer = new VariantImageSynchronizer($this->client);
        $variants = $product->variants()->with('image');
        if ($selectedImageIds !== null) {
            $variants->whereIn('image_id', $selectedImageIds);
        }
        foreach ($variants->get() as $variant) {
            // An unmapped legacy variant is not an instruction to erase Shopify associations.
            if ($variant->image_id === null) {
                continue;
            }
            try {
                $variantId = trim((string) $variant->shopify_id);
                if (! preg_match('~^gid://shopify/ProductVariant/\d+$~', $variantId) || ! $variant->image) {
                    throw new \RuntimeException('The variant or linked photograph needs identity review; no position or SKU fallback is allowed.');
                }
                $version = (int) $product->approval_version;
                $imageId = (int) $variant->image_id;
                $synchronizer->synchronize($product, $variantId, $variant->image, function () use ($product, $variant, $version, $imageId, $variantId): void {
                    $live = $variant->fresh();
                    if (! $live || $live->shopify_id !== $variantId || (int) $live->image_id !== $imageId
                        || (int) $product->fresh()->approval_version !== $version) {
                        throw new \RuntimeException('Variant mapping or product approval changed during synchronization. Reconcile before continuing.');
                    }
                });
            } catch (\Throwable $exception) {
                $warnings[] = ['product_id' => $product->id, 'warning' => 'Variant '.$variant->id.': '.$exception->getMessage()];
            }
        }

        return $warnings;
    }

    private function markImageSynced(Image $image, ?string $shopifyId = null, ?string $filename = null, ?string $cdnUrl = null, ?object $operation = null): void
    {
        $this->imageSyncMutex?->assertOwned();
        $boundary = app(StackSynchronizationBoundary::class)->acquireForComponent((int) $image->product_id);
        try {
            $this->markImageSyncedWhileLocked($image, $shopifyId, $filename, $cdnUrl, $operation);
        } finally {
            $boundary->release();
        }
    }

    private function markImageSyncedWhileLocked(Image $image, ?string $shopifyId, ?string $filename, ?string $cdnUrl, ?object $operation = null): void
    {
        DB::transaction(function () use ($image, $shopifyId, $filename, $cdnUrl, $operation): void {
            $current = Image::query()->lockForUpdate()->findOrFail($image->id);
            if ($current->image_asset_id !== $image->image_asset_id
                || in_array($current->sync_state, [Image::SYNC_STATE_LOCAL_DELETED, Image::SYNC_STATE_REMOTE_DELETED], true)) {
                throw new \RuntimeException('The CMS photograph changed during synchronization; the upload remains unresolved.');
            }
            if ($operation !== null) {
                $live = DB::table('image_upload_operations')->where('id', $operation->id)->lockForUpdate()->first();
                $current->load('imageAsset');
                $samePhotograph = $live
                    && (int) $live->image_id === (int) $current->id
                    && (int) $live->image_asset_id === (int) $current->image_asset_id
                    && (string) $live->asset_sha256 === (string) ($current->imageAsset->sha256 ?? '');
                if (! $samePhotograph) {
                    throw new \RuntimeException('The upload operation no longer matches this photograph. Reconciliation was not closed.');
                }
            }
            Image::withoutEvents(function () use ($current, $shopifyId, $filename, $cdnUrl): void {
                $updates = [
                    'sync_state' => Image::SYNC_STATE_SYNCED, 'local_dirty' => false,
                    'last_shopify_seen_at' => now(), 'last_synced_at' => now(),
                    'last_shopify_synced_image_asset_id' => $current->image_asset_id,
                    'last_shopify_synced_filename' => $filename ?: $current->preferredFilename(),
                    'last_shopify_image_synced_at' => now(), 'needs_shopify_image_sync' => false,
                    'shopify_image_sync_error' => null, 'shopify_media_create_uncertain' => false,
                    'shopify_identity_unresolved' => false,
                ];
                if ($shopifyId) {
                    $updates['shopify_id'] = $shopifyId;
                }
                if (($remembered = ShopifyMediaPath::rememberableCdnUrl($cdnUrl)) !== null) {
                    $updates['shopify_cdn_url'] = $remembered;
                }
                $current->forceFill($updates)->save();
                if ($remembered !== null && $current->src !== $remembered) {
                    // Read-back changes the delivery URL, while the locked asset stays the same.
                    Image::query()->whereKey($current->id)->update(['src' => $remembered]);
                }
            });
            if ($operation !== null) {
                $closed = in_array((string) $live->status, ['confirmed', 'resolved_absent', 'resolved_deleted', 'superseded'], true)
                    && $live->active_image_id === null;
                if (! $closed) {
                    DB::table('image_upload_operations')->where('id', $operation->id)->update([
                        'media_id' => $shopifyId ?: $live->media_id,
                        'status' => 'confirmed',
                        'active_image_id' => null,
                        'error' => null,
                        'updated_at' => now(),
                    ]);
                }
            }
            app(ComponentStackPropagation::class)->recordConfirmedPhotograph(
                $current->fresh(['product', 'imageAsset']) ?? $current,
                true,
                (string) ($shopifyId ?: $current->shopify_id)
            );
        });
        $image->refresh();
    }

    /**
     * A recorded photograph authorization names one asset, hash and version.
     * A later replacement still has that record and must not be published in its place.
     * Creating remote media requires photographReadyToPublish even when no record exists.
     * Keeping media already verified on Shopify does not require a new record.
     */
    private function photographReplacementIsUnauthorized(Image $image): bool
    {
        $ids = [(int) $image->id];
        if (ImageOwnership::isInherited($image) && (int) $image->source_image_id > 0) {
            $ids[] = (int) $image->source_image_id;
        }
        $recorded = DB::table('component_image_authorizations')
            ->whereIn('image_id', $ids)
            ->whereIn('scope', ['images', 'full'])
            ->exists();

        return $recorded && ! $this->photographReadyToPublish($image);
    }

    private function photographReadyToPublish(Image $image): bool
    {
        $sync = app(StackImageSync::class);
        if (ImageOwnership::isInherited($image)) {
            $source = Image::query()->find((int) $image->source_image_id);
            $owner = $image->product()->first();
            if (! $source instanceof Image || ! $owner instanceof Product || (int) $source->image_asset_id !== (int) $image->image_asset_id) {
                return false;
            }
            $cmsAuthorized = $sync->stackIsActive($owner)
                && $sync->photographAuthorized($source);
            $blindAuthorized = (bool) config('images.component_stack_blind_publication', false) && $cmsAuthorized;

            return (app(ComponentPhotographSelector::class)->publicationAllowed($source)
                    || app(ImageAltTextBackfillService::class)->canPublishInheritedPhotograph($image)
                    || $cmsAuthorized
                    || $blindAuthorized
                    || $sync->stackCapturedPhotograph($image))
                && app(ImageAltTextBackfillService::class)->copyHasCurrentSource($image);
        }

        return $sync->photographAuthorized($image);
    }

    private function unauthorizedPhotographWarning(Image $image): string
    {
        return "Image {$image->id} is not an authorized photograph. It was not uploaded and published Shopify media was left unchanged.";
    }

    private function imageBytesChangedSinceShopifySync(Image $image): bool
    {
        $last = (int) ($image->last_shopify_synced_image_asset_id ?? 0);
        $current = (int) ($image->image_asset_id ?? 0);

        return $last > 0 && $current > 0 && $last !== $current;
    }

    private function normalizeMediaUrl(?string $value): ?string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, '//')) {
            return 'https:'.$trimmed;
        }

        return $trimmed;
    }

    private function normalizeImagePosition(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);
        if ($trimmed === '' || ! is_numeric($trimmed)) {
            return null;
        }

        $position = (int) $trimmed;

        return $position > 0 ? $position : null;
    }

    private function fileUpdateMutation(): string
    {
        return <<<'GQL'
mutation FileUpdate($files: [FileUpdateInput!]!) {
  fileUpdate(files: $files) {
    files {
      ... on MediaImage {
        id
      }
    }
    userErrors {
      field
      message
    }
  }
}
GQL;
    }

    private function productVariantAppendMediaMutation(): string
    {
        return <<<'GQL'
mutation ProductVariantAppendMedia($productId: ID!, $variantMedia: [ProductVariantAppendMediaInput!]!) {
  productVariantAppendMedia(productId: $productId, variantMedia: $variantMedia) {
    product {
      id
    }
    productVariants {
      id
    }
    userErrors {
      field
      message
    }
  }
}
GQL;
    }

    private function productVariantDetachMediaMutation(): string
    {
        return <<<'GQL'
mutation ProductVariantDetachMedia($productId: ID!, $variantMedia: [ProductVariantDetachMediaInput!]!) {
  productVariantDetachMedia(productId: $productId, variantMedia: $variantMedia) {
    product {
      id
    }
    productVariants {
      id
    }
    userErrors {
      field
      message
    }
  }
}
GQL;
    }

    private function detachProductMediaMutation(): string
    {
        // Remove only the stack reference; retain the file and every other product.
        return <<<'GQL'
mutation DetachInheritedStackMedia($files: [FileUpdateInput!]!) {
  fileUpdate(files: $files) {
    files { id }
    userErrors {
      field
      message
    }
  }
}
GQL;
    }

    private function productReorderMediaMutation(): string
    {
        return <<<'GQL'
mutation ProductReorderMedia($id: ID!, $moves: [MoveInput!]!) {
  productReorderMedia(id: $id, moves: $moves) {
    job {
      id
    }
    mediaUserErrors {
      field
      message
    }
  }
}
GQL;
    }

    /**
     * @return array{0:?ShopifyRow,1:array<int, array>,2:array<int, array>}
     */
    private function loadRows(Product $product): array
    {
        $rows = ShopifyRow::query()
            ->where('import_id', $product->import_id)
            ->where('handle', $product->handle)
            ->whereIn('row_type', ['product_primary', 'variant', 'image'])
            ->orderByDesc('id')
            ->get();

        $primary = $rows->firstWhere('row_type', 'product_primary');
        $variantRows = $rows->where('row_type', 'variant')->values();
        $imageRows = $rows->where('row_type', 'image')->values();

        $variantData = $variantRows->isNotEmpty()
            ? $variantRows->map(fn (ShopifyRow $row) => $row->data ?? [])->all()
            : ($primary ? [$primary->data ?? []] : []);

        $imageData = $imageRows->isNotEmpty()
            ? $imageRows->map(fn (ShopifyRow $row) => $row->data ?? [])->all()
            : ($primary ? [$primary->data ?? []] : []);

        return [$primary, $variantData, $imageData];
    }

    private function valueFromRow(array $rowData, string $header, mixed $fallback = null): ?string
    {
        $hasHeader = array_key_exists($header, $rowData);
        $value = $hasHeader ? $rowData[$header] : $fallback;

        if ($value !== null) {
            $trimmed = trim((string) $value);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        if ($fallback === null) {
            return null;
        }

        $fallbackTrimmed = trim((string) $fallback);

        return $fallbackTrimmed === '' ? null : $fallbackTrimmed;
    }

    private function normalizeNumeric(mixed $value): ?float
    {
        if ($value === null) {
            return null;
        }
        $raw = is_scalar($value) ? (string) $value : null;
        if ($raw === null) {
            return null;
        }
        $normalized = str_replace([' ', ','], ['', '.'], $raw);
        $normalized = preg_replace('/[^0-9.]/', '', $normalized ?? '');
        if ($normalized === null || $normalized === '') {
            return null;
        }
        $parts = explode('.', $normalized);
        if (count($parts) > 2) {
            $normalized = array_shift($parts).'.'.implode('', $parts);
        }

        return (float) $normalized;
    }

    /**
     * @return array<int, array{optionName:string,name:string}>
     */
    private function variantOptionValuesFromSource(array $rowData, ?Variant $localVariant = null, ?array $variantNode = null): array
    {
        $optionValues = [];
        $pairs = [
            [0, 'option1_name', HeaderStore::OPTION1_NAME, 'option1_value', HeaderStore::OPTION1_VALUE],
            [1, 'option2_name', HeaderStore::OPTION2_NAME, 'option2_value', HeaderStore::OPTION2_VALUE],
            [2, 'option3_name', HeaderStore::OPTION3_NAME, 'option3_value', HeaderStore::OPTION3_VALUE],
        ];

        foreach ($pairs as [$index, $nameField, $nameHeader, $valueField, $valueHeader]) {
            $value = $this->variantDesiredValue($localVariant, $rowData, $valueField, $valueHeader);
            if ($value === null) {
                continue;
            }

            $name = $this->variantDesiredValue($localVariant, $rowData, $nameField, $nameHeader)
                ?? $this->nullIfEmpty((string) data_get($variantNode, "selectedOptions.{$index}.name"));
            if ($name === null) {
                continue;
            }

            $optionValues[] = [
                'optionName' => $name,
                'name' => $value,
            ];
        }

        return $optionValues;
    }

    /**
     * @param  Collection<int, Variant>  $localVariantsOrdered
     * @return array<int, array{row:array, local:?Variant}>
     */
    private function buildVariantSources(array $rowDataList, Collection $localVariantsOrdered): array
    {
        $variantSources = [];
        $max = max(count($rowDataList), $localVariantsOrdered->count());

        for ($index = 0; $index < $max; $index++) {
            $rowData = $rowDataList[$index] ?? [];
            if (! is_array($rowData)) {
                $rowData = [];
            }

            $localVariant = $localVariantsOrdered->get($index);
            if ($localVariant === null && $rowData === []) {
                continue;
            }

            $variantSources[] = [
                'row' => $rowData,
                'local' => $localVariant,
            ];
        }

        return $variantSources;
    }

    private function variantDesiredValue(
        ?Variant $localVariant,
        array $rowData,
        string $localField,
        string $header,
        mixed $fallback = null
    ): ?string {
        $localValue = $localVariant?->{$localField};
        if ($localValue !== null) {
            $trimmed = trim((string) $localValue);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return $this->valueFromRow($rowData, $header, $fallback);
    }

    /**
     * @param  array<int, array{row:array, local:?Variant}>  $variantSources
     * @param  array<int, array{product_id:int, warning:string}>  $warnings
     */
    private function syncShopifyProductOptionsForVariants(
        Product $product,
        string $productId,
        array $variantSources,
        array $details,
        array &$warnings
    ): array {
        $desiredOptions = $this->desiredProductOptionsFromVariantSources($variantSources);
        if (empty($desiredOptions)) {
            return $details;
        }

        $currentOptions = data_get($details, 'options', []);
        if (! is_array($currentOptions)) {
            $currentOptions = [];
        }

        $optionsChanged = false;

        foreach ($desiredOptions as $position => $desiredOption) {
            $currentOption = $currentOptions[$position] ?? null;
            if (! is_array($currentOption) || empty($currentOption['id'])) {
                $data = $this->graphql($this->productOptionsCreateMutation(), [
                    'productId' => $productId,
                    'options' => [[
                        'name' => $desiredOption['name'],
                        'position' => $position + 1,
                        'values' => array_map(
                            static fn (string $value): array => ['name' => $value],
                            $desiredOption['values']
                        ),
                    ]],
                    'variantStrategy' => 'LEAVE_AS_IS',
                ]);

                $errors = data_get($data, 'productOptionsCreate.userErrors', []);
                if (is_array($errors) && ! empty($errors)) {
                    $messages = $this->formatUserErrors($errors, 'productOptionsCreate');
                    throw new \RuntimeException($messages !== '' ? $messages : 'Shopify product option creation failed.');
                }

                $optionsChanged = true;
                $details = $this->productByHandleDetails($product->handle);
                $currentOptions = data_get($details, 'options', []);
                if (! is_array($currentOptions)) {
                    $currentOptions = [];
                }

                continue;
            }

            $optionInput = [
                'id' => $currentOption['id'],
                'position' => $position + 1,
            ];

            $currentOptionName = trim((string) ($currentOption['name'] ?? ''));
            if ($currentOptionName !== $desiredOption['name']) {
                $optionInput['name'] = $desiredOption['name'];
            }

            $optionValuesToUpdate = [];
            $optionValuesToAdd = [];
            $currentOptionValues = is_array($currentOption['optionValues'] ?? null) ? $currentOption['optionValues'] : [];
            $currentValueNames = [];

            foreach ($currentOptionValues as $currentValue) {
                if (! is_array($currentValue)) {
                    continue;
                }

                $currentName = trim((string) ($currentValue['name'] ?? ''));
                if ($currentName !== '') {
                    $currentValueNames[] = $currentName;
                }
            }

            if (
                strcasecmp($currentOptionName, 'Title') === 0
                && count($currentOptionValues) === 1
                && ! empty($desiredOption['values'])
            ) {
                $currentValueId = trim((string) ($currentOptionValues[0]['id'] ?? ''));
                $firstDesiredValue = $desiredOption['values'][0];
                if ($currentValueId !== '') {
                    $currentValueName = trim((string) ($currentOptionValues[0]['name'] ?? ''));
                    if ($currentValueName !== $firstDesiredValue) {
                        $optionValuesToUpdate[] = [
                            'id' => $currentValueId,
                            'name' => $firstDesiredValue,
                        ];
                    }
                }

                $currentValueNames = [$firstDesiredValue];
            }

            foreach ($desiredOption['values'] as $desiredValue) {
                if (in_array($desiredValue, $currentValueNames, true)) {
                    continue;
                }

                $optionValuesToAdd[] = ['name' => $desiredValue];
            }

            if (count($optionInput) === 2 && empty($optionValuesToAdd) && empty($optionValuesToUpdate)) {
                continue;
            }

            $variables = [
                'productId' => $productId,
                'option' => $optionInput,
                'variantStrategy' => 'LEAVE_AS_IS',
            ];
            if (! empty($optionValuesToAdd)) {
                $variables['optionValuesToAdd'] = $optionValuesToAdd;
            }
            if (! empty($optionValuesToUpdate)) {
                $variables['optionValuesToUpdate'] = $optionValuesToUpdate;
            }

            $data = $this->graphql($this->productOptionUpdateMutation(), $variables);
            $errors = data_get($data, 'productOptionUpdate.userErrors', []);
            if (is_array($errors) && ! empty($errors)) {
                $messages = $this->formatUserErrors($errors, 'productOptionUpdate');
                throw new \RuntimeException($messages !== '' ? $messages : 'Shopify product option update failed.');
            }

            $optionsChanged = true;
            $details = $this->productByHandleDetails($product->handle);
            $currentOptions = data_get($details, 'options', []);
            if (! is_array($currentOptions)) {
                $currentOptions = [];
            }
        }

        if (! $optionsChanged) {
            return $details;
        }

        return $this->productByHandleDetails($product->handle);
    }

    /**
     * @param  array<int, array{row:array, local:?Variant}>  $variantSources
     * @param  array<int, array{product_id:int, warning:string}>  $warnings
     */
    private function createMissingShopifyVariants(
        Product $product,
        string $productId,
        array $variantSources,
        array $details,
        ?string $primaryCostPerItem,
        ?string $primaryWeightUnit,
        ?string $primaryGrams,
        array &$warnings,
        bool $syncSku = false,
        bool $syncBarcode = false,
        bool $syncWeight = false,
        bool $syncCost = false,
        bool $syncPrice = false,
        bool $syncCompareAt = false
    ): array {
        $variantNodes = data_get($details, 'variants.nodes', []);
        if (! is_array($variantNodes)) {
            $variantNodes = [];
        }

        $shopifyVariantsBySku = [];
        $shopifyVariantsBySignature = [];
        foreach ($variantNodes as $variantNode) {
            if (! is_array($variantNode)) {
                continue;
            }

            $sku = trim((string) ($variantNode['sku'] ?? ''));
            if ($sku !== '') {
                $shopifyVariantsBySku[$sku] = $variantNode;
            }

            $signature = $this->variantOptionSignatureFromNode($variantNode);
            if ($signature !== '') {
                $shopifyVariantsBySignature[$signature] = $variantNode;
            }
        }

        $createInputs = [];

        foreach ($variantSources as $variantSource) {
            $rowData = $variantSource['row'];
            $localVariant = $variantSource['local'];

            $desiredSku = $this->variantDesiredValue($localVariant, $rowData, 'sku', HeaderStore::VARIANT_SKU);
            if ($desiredSku !== null && isset($shopifyVariantsBySku[$desiredSku])) {
                continue;
            }

            $optionValues = $this->variantOptionValuesFromSource($rowData, $localVariant);
            $signature = $this->variantOptionSignature($optionValues);
            if ($signature !== '' && isset($shopifyVariantsBySignature[$signature])) {
                continue;
            }

            if (empty($optionValues)) {
                continue;
            }

            $input = [
                'optionValues' => $optionValues,
            ];

            $priceRaw = $this->variantDesiredValue($localVariant, $rowData, 'price', HeaderStore::VARIANT_PRICE);
            $price = $this->normalizeNumeric($priceRaw);
            if ($syncPrice && $price !== null) {
                $input['price'] = (float) number_format($price, 2, '.', '');
            }

            $compareAtRaw = $this->variantDesiredValue($localVariant, $rowData, 'compare_at_price', HeaderStore::VARIANT_COMPARE_AT);
            $compareAt = $this->normalizeNumeric($compareAtRaw);
            if ($syncCompareAt && $compareAt !== null) {
                $input['compareAtPrice'] = (float) number_format($compareAt, 2, '.', '');
            }

            $barcode = $this->variantDesiredValue($localVariant, $rowData, 'barcode', HeaderStore::VARIANT_BARCODE);
            $inventoryItemInput = [];

            if ($syncSku && $desiredSku !== null) {
                $inventoryItemInput['sku'] = $desiredSku;
                // Keep Shopify Variant Barcode aligned with Variant SKU.
                $barcode = $desiredSku;
            }

            if (($syncBarcode || $syncSku) && $barcode !== null && trim((string) $barcode) !== '') {
                $input['barcode'] = $barcode;
            }

            $weightUnit = $this->variantDesiredValue($localVariant, $rowData, 'weight_unit', HeaderStore::VARIANT_WEIGHT_UNIT, $primaryWeightUnit);
            $grams = $this->normalizeNumeric(
                $this->variantDesiredValue($localVariant, $rowData, 'weight', HeaderStore::VARIANT_GRAMS, $primaryGrams)
            );
            if ($syncWeight && ($grams !== null || $weightUnit !== null)) {
                $unit = $this->mapWeightUnit($weightUnit);
                $inventoryItemInput['measurement'] = [
                    'weight' => [
                        'unit' => $unit,
                        'value' => $grams !== null ? $this->weightFromGrams($grams, $unit) : 0.0,
                    ],
                ];
            }

            $costPerItemRaw = $this->valueFromRow($rowData, HeaderStore::COST_PER_ITEM, $primaryCostPerItem);
            $costPerItem = $this->normalizeNumeric($costPerItemRaw);
            if ($syncCost && $costPerItem !== null) {
                $inventoryItemInput['cost'] = (float) number_format($costPerItem, 2, '.', '');
            }

            if (! empty($inventoryItemInput)) {
                $input['inventoryItem'] = $inventoryItemInput;
            }

            $createInputs[] = $input;
        }

        if (empty($createInputs)) {
            return $details;
        }

        logger()->info('Shopify variant bulk create start', [
            'product_id' => $product->id,
            'handle' => $product->handle,
            'variant_input_count' => count($createInputs),
            'variant_inputs' => $createInputs,
        ]);

        $data = $this->graphql($this->variantsBulkCreateMutation(), [
            'productId' => $productId,
            'variants' => $createInputs,
        ]);

        $errors = data_get($data, 'productVariantsBulkCreate.userErrors', []);
        if (is_array($errors) && ! empty($errors)) {
            logger()->error('Shopify variant bulk create errors', [
                'product_id' => $product->id,
                'handle' => $product->handle,
                'errors' => $errors,
            ]);
            $messages = $this->formatUserErrors($errors, 'productVariantsBulkCreate');
            throw new \RuntimeException($messages !== '' ? $messages : 'Shopify variant creation failed.');
        }

        return $this->productByHandleDetails($product->handle);
    }

    /**
     * @param  array<int, array{row:array, local:?Variant}>  $variantSources
     * @return array<int, array{name:string, values:array<int, string>}>
     */
    private function desiredProductOptionsFromVariantSources(array $variantSources): array
    {
        $slots = [
            ['name' => null, 'values' => []],
            ['name' => null, 'values' => []],
            ['name' => null, 'values' => []],
        ];

        foreach ($variantSources as $variantSource) {
            $rowData = $variantSource['row'];
            $localVariant = $variantSource['local'];

            foreach ([1, 2, 3] as $slotNumber) {
                $slotIndex = $slotNumber - 1;
                $name = $this->variantDesiredValue(
                    $localVariant,
                    $rowData,
                    "option{$slotNumber}_name",
                    constant(HeaderStore::class."::OPTION{$slotNumber}_NAME")
                );
                $value = $this->variantDesiredValue(
                    $localVariant,
                    $rowData,
                    "option{$slotNumber}_value",
                    constant(HeaderStore::class."::OPTION{$slotNumber}_VALUE")
                );

                if ($name === null || $value === null) {
                    continue;
                }

                if ($slots[$slotIndex]['name'] === null) {
                    $slots[$slotIndex]['name'] = $name;
                }

                if (! in_array($value, $slots[$slotIndex]['values'], true)) {
                    $slots[$slotIndex]['values'][] = $value;
                }
            }
        }

        $desiredOptions = [];
        foreach ($slots as $slot) {
            if (! is_string($slot['name']) || $slot['name'] === '' || empty($slot['values'])) {
                continue;
            }

            $desiredOptions[] = [
                'name' => $slot['name'],
                'values' => $slot['values'],
            ];
        }

        return $desiredOptions;
    }

    /**
     * @param  array<int, array{optionName:string,name:string}>  $optionValues
     */
    private function variantOptionSignature(array $optionValues): string
    {
        if (empty($optionValues)) {
            return '';
        }

        $parts = [];
        foreach ($optionValues as $optionValue) {
            $optionName = strtolower(trim((string) ($optionValue['optionName'] ?? '')));
            $name = strtolower(trim((string) ($optionValue['name'] ?? '')));
            if ($optionName === '' || $name === '') {
                continue;
            }

            $parts[] = "{$optionName}:{$name}";
        }

        return implode('|', $parts);
    }

    private function variantOptionSignatureFromNode(array $variantNode): string
    {
        $optionValues = [];
        $selectedOptions = is_array($variantNode['selectedOptions'] ?? null) ? $variantNode['selectedOptions'] : [];
        foreach ($selectedOptions as $selectedOption) {
            if (! is_array($selectedOption)) {
                continue;
            }

            $optionValues[] = [
                'optionName' => (string) ($selectedOption['name'] ?? ''),
                'name' => (string) ($selectedOption['value'] ?? ''),
            ];
        }

        return $this->variantOptionSignature($optionValues);
    }

    private function mapWeightUnit(?string $value): string
    {
        $normalized = strtolower(trim((string) $value));

        return match ($normalized) {
            'kg', 'kilogram', 'kilograms' => 'KILOGRAMS',
            'oz', 'ounce', 'ounces' => 'OUNCES',
            'lb', 'lbs', 'pound', 'pounds' => 'POUNDS',
            default => 'GRAMS',
        };
    }

    private function weightFromGrams(float $grams, string $unit): float
    {
        return match ($unit) {
            'KILOGRAMS' => $grams / 1000,
            'OUNCES' => $grams / 28.3495,
            'POUNDS' => $grams / 453.592,
            default => $grams,
        };
    }

    /**
     * @param  array<int, array{field?:array|string|null,message?:string|null}>  $errors
     */
    private function formatUserErrors(array $errors, string $fallbackField = 'input'): string
    {
        return collect($errors)
            ->map(function (array $error) use ($fallbackField): string {
                $field = $error['field'] ?? null;
                $fieldPath = $fallbackField;
                if (is_array($field)) {
                    $fieldPath = implode('.', $field);
                } elseif (is_string($field) && $field !== '') {
                    $fieldPath = $field;
                }
                $message = $error['message'] ?? 'Unknown error';

                return "{$fieldPath}: {$message}";
            })
            ->filter()
            ->implode('; ');
    }

    /**
     * @param  array<int, array>  $variantRows
     * @param  array<int, array>  $imageRows
     * @return array<int, array{product_id:int, warning:string}>
     */
    private function buildSyncCoverageWarnings(
        Product $product,
        array $primaryData,
        array $variantRows,
        array $imageRows
    ): array {
        // Your existing logic returns [] anyway; kept untouched.
        return [];
    }

    /**
     * @param  array<int, string>|null  $scopes
     * @return array<int, string>
     */
    private function normalizeSyncScopes(?array $scopes): array
    {
        if ($scopes === null) {
            return self::availableSyncScopes();
        }

        $allowed = array_fill_keys(self::availableSyncScopes(), true);
        $normalized = [];

        foreach ($scopes as $scope) {
            $scope = is_string($scope) ? trim($scope) : '';
            if ($scope === '' || ! isset($allowed[$scope])) {
                continue;
            }

            $normalized[$scope] = $scope;
        }

        return array_values($normalized);
    }

    /**
     * Alt text is published only for a photograph that is already verified on Shopify.
     * A blocked photograph keeps its approved sentence pending and does not call fileUpdate.
     *
     * @param  array<int, array{product_id:int, warning:string}>  $photographWarnings
     * @return array<int, string>
     */
    private function publishApprovedImageAlt(
        Product $product, array $photographWarnings, bool $onlyAltApprovedWithPhotograph = false, ?array $selectedImageIds = null,
    ): array {
        $images = $product->allImages()->active()->with('imageAsset')
            ->when($selectedImageIds !== null, fn ($query) => $query->whereKey($selectedImageIds))
            ->get();
        if ($onlyAltApprovedWithPhotograph) {
            $approvals = app(ProductPartialApprovalService::class);
            $images = $images->filter(fn (Image $image): bool => $approvals->altApprovedWithPhotograph($image) !== null);
            if ($images->isEmpty()) {
                return [];
            }
        }
        $backfill = app(ImageAltTextBackfillService::class);
        $eligible = [];
        $deferred = [];
        foreach ($images as $image) {
            $fresh = $image->fresh(['product', 'imageAsset']) ?? $image;
            $approved = $backfill->approvedUploadAlt($fresh);
            $record = $this->photographPublication[(int) $product->id][(int) $fresh->id] ?? null;
            if ($approved !== null && ! (bool) ($record['attached'] ?? false)) {
                $deferred[] = [
                    'image_id' => (int) $fresh->id,
                    'reason' => $record['blocker'] ?? $this->classifyPhotographBlocker($fresh, $this->photographWarningForImage($photographWarnings, (int) $fresh->id)),
                ];

                continue;
            }
            $eligible[] = (int) $fresh->id;
        }
        $published = $backfill->publishIds($eligible);
        $failures = $published['shopify_failed'];
        $reviewIds = $images->whereNotIn('id', $published['verified_unchanged_image_ids'])
            ->filter(fn (Image $image): bool => $backfill->approvedUploadAlt($image->fresh(['product', 'imageAsset'])) === null)
            ->pluck('id')->all();
        $this->imageOutcomes[$product->id]['alt_text'] = ($failures !== [] || $deferred !== []) ? 'needs_review'
            : ($reviewIds !== [] ? 'verified_eligible_with_review_pending' : 'verified_eligible');
        $this->imageOutcomes[$product->id]['alt_review_required_ids'] = $reviewIds;
        $this->imageOutcomes[$product->id]['alt_updates_verified'] = $published['published'];
        $this->imageOutcomes[$product->id]['alt_failures'] = array_merge($failures, $deferred);
        $messages = [];
        foreach ($deferred as $failure) {
            $messages[] = 'Image '.$failure['image_id'].': '.$failure['reason'];
        }
        foreach ($failures as $failure) {
            $messages[] = 'Image '.$failure['image_id'].': '.$failure['reason'];
        }

        return $messages;
    }

    /**
     * @param  array<int, string>|null  $coreFields
     * @return array<int, string>
     */
    private function normalizeCoreFields(?array $coreFields): array
    {
        if ($coreFields === null) {
            return self::defaultCoreFields();
        }

        $allowed = array_fill_keys(array_values(array_unique(array_merge(
            self::availableCoreFields(),
            self::availableMetafieldFields(),
            self::availableVariantFields()
        ))), true);
        $normalized = [];

        foreach ($coreFields as $field) {
            $field = is_string($field) ? trim($field) : '';
            if ($field === '' || ! isset($allowed[$field])) {
                continue;
            }

            $normalized[$field] = $field;
        }

        return array_values($normalized);
    }

    /**
     * @param  array<int, string>  $scopes
     */
    private function scopeEnabled(array $scopes, string $scope): bool
    {
        return in_array($scope, $scopes, true);
    }

    /**
     * @param  array<int, string>  $coreFields
     */
    private function coreFieldEnabled(array $coreFields, string $field): bool
    {
        return in_array($field, $coreFields, true);
    }

    /**
     * @return array<string, string>
     */
    private function coreFieldHeaderMap(): array
    {
        return [
            self::CORE_FIELD_COLOR => HeaderStore::COLOR_METAFIELD,
            self::CORE_FIELD_MATERIALS_AND_DIMENSIONS => HeaderStore::MATERIALS_AND_DIMENSIONS,
            self::CORE_FIELD_JEWELRY_MATERIAL => HeaderStore::JEWELRY_MATERIAL,
            self::CORE_FIELD_JEWELRY_TYPE => HeaderStore::JEWELRY_TYPE,
            self::CORE_FIELD_TARGET_GENDER => HeaderStore::TARGET_GENDER,
            self::CORE_FIELD_AGE_GROUP => HeaderStore::AGE_GROUP,
            self::CORE_FIELD_BRACELET_DESIGN => HeaderStore::BRACELET_DESIGN,
            self::CORE_FIELD_PATTERN_CATEGORY => HeaderStore::PATTERN_CATEGORY,
            self::CORE_FIELD_PRODUCT_METALS => HeaderStore::PRODUCT_METALS,
            self::CORE_FIELD_SIBLINGS => HeaderStore::SIBLINGS,
            self::CORE_FIELD_SIBLING_OPTION_NAME => HeaderStore::SIBLINGS_COLLECTION_NAME,
            self::CORE_FIELD_SIBLING_COLLECTION => HeaderStore::SIBLING_COLLECTION,
            self::CORE_FIELD_COMPLEMENTARY_PRODUCTS => HeaderStore::COMPLEMENTARY_PRODUCTS,
            self::CORE_FIELD_UVP_SHORT_PARAGRAPH => HeaderStore::UVP_SHORT_PARAGRAPH,
            self::CORE_FIELD_STACK_COMPONENTS => HeaderStore::STACK_COMPONENTS,
            self::CORE_FIELD_BEAD_COLOUR_FINISH => HeaderStore::BEAD_COLOUR_FINISH,
            self::CORE_FIELD_SEO_DEINDEX => HeaderStore::SEO_DEINDEX,
        ];
    }

    /**
     * @param  array<int, string>  $coreFields
     * @return array<int, string>
     */
    private function selectedCoreMetafieldHeaders(array $coreFields): array
    {
        $map = $this->coreFieldHeaderMap();
        $headers = [];

        foreach ($coreFields as $field) {
            if (! isset($map[$field])) {
                continue;
            }

            $headers[$map[$field]] = $map[$field];
        }

        return array_values($headers);
    }

    private function selectedCoreMetafieldValue(Product $product, array $primaryData, string $header): ?string
    {
        if ($header === HeaderStore::COMPLEMENTARY_PRODUCTS) {
            $draftValue = $this->linkedDraftMetafieldValue($product, 'complementary_products');
            if ($draftValue !== null) {
                return $draftValue;
            }
        }

        if ($header === HeaderStore::SIBLINGS) {
            $draftValue = $this->linkedDraftMetafieldValue($product, 'siblings');
            if ($draftValue !== null) {
                return $draftValue;
            }
        }

        if ($header === HeaderStore::SIBLINGS_COLLECTION_NAME) {
            $productValue = $this->nullIfEmpty($product->title);
            if ($productValue !== null) {
                return $productValue;
            }
        }

        if ($header === HeaderStore::SIBLING_COLLECTION) {
            $draftValue = $this->linkedDraftMetafieldValue($product, 'sibling_collection');
            if ($draftValue !== null && $draftValue !== NewProductDraft::NO_SIBLING_COLLECTION) {
                return $draftValue;
            }

            $resolved = app(SiblingCollectionResolver::class)->resolveCollectionGidForTags($product->tags);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        if ($header === HeaderStore::BEAD_COLOUR_FINISH) {
            $draftValue = $this->linkedDraftMetafieldValue($product, 'bead_colour_finish');
            if ($draftValue !== null) {
                return $draftValue;
            }
        }

        if ($header === HeaderStore::COLOR_METAFIELD) {
            $productValue = $this->nullIfEmpty($product->color_string);
            if ($productValue !== null) {
                return str_replace(',', ';', $productValue);
            }
        }

        if ($header === HeaderStore::UVP_SHORT_PARAGRAPH) {
            $productValue = $this->nullIfEmpty($product->uvp_short_paragraph);
            if ($productValue !== null) {
                return $productValue;
            }
        }

        if ($header === HeaderStore::STACK_COMPONENTS) {
            $draft = $this->linkedDraft($product);
            if ($draft instanceof NewProductDraft) {
                $gids = $draft->stackComponentShopifyGids();

                return $gids === [] ? null : json_encode($gids, JSON_UNESCAPED_SLASHES);
            }
        }

        $value = $primaryData[$header] ?? null;
        if (! is_scalar($value)) {
            return null;
        }

        $stringValue = trim((string) $value);

        return $stringValue === '' ? null : $stringValue;
    }

    private function linkedDraft(Product $product): ?NewProductDraft
    {
        $draftQuery = NewProductDraft::query();

        $shopifyId = trim((string) ($product->shopify_id ?? ''));
        $handle = trim((string) ($product->handle ?? ''));

        if ($shopifyId !== '' && $handle !== '') {
            $draftQuery->where(function ($query) use ($shopifyId, $handle): void {
                $query->where('shopify_id', $shopifyId)
                    ->orWhere('handle', $handle);
            });
        } elseif ($shopifyId !== '') {
            $draftQuery->where('shopify_id', $shopifyId);
        } elseif ($handle !== '') {
            $draftQuery->where('handle', $handle);
        } else {
            return null;
        }

        $draft = $draftQuery->first();

        return $draft instanceof NewProductDraft ? $draft : null;
    }

    private function linkedDraftMetafieldValue(Product $product, string $attribute): ?string
    {
        $draft = $this->linkedDraft($product);
        if (! $draft instanceof NewProductDraft) {
            return null;
        }

        $value = $draft->getAttribute($attribute);
        if (! is_scalar($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function isMetafieldHeader(string $header): bool
    {
        return (bool) preg_match('/\\(product\\.metafields\\.([^.]+)\\.([^)]+)\\)/', $header);
    }

    private function isEmptyValue(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '';
    }

    private function isUnlistedLaunchProduct(Product $product): bool
    {
        $shopifyId = trim((string) ($product->shopify_id ?? ''));
        $handle = trim((string) ($product->handle ?? ''));
        if ($shopifyId === '' && $handle === '') {
            return false;
        }

        return NewProductDraft::query()
            ->where('unlisted_launch', true)
            ->where(function ($query) use ($shopifyId, $handle): void {
                if ($shopifyId !== '') {
                    $query->orWhere('shopify_id', $shopifyId);
                }
                if ($handle !== '') {
                    $query->orWhere('handle', $handle);
                }
            })
            ->exists();
    }

    /**
     * @param  array<int, string>  $desired
     * @return array<int, string>
     */
    private function concurrentShopifyTags(Product $product, string $productId, array $desired): array
    {
        $persistent = app(\App\Services\PersistentProductTags::class);
        $previous = TagNormalizer::parseTokens((string) ($product->getOriginal('tags') ?? $product->tags ?? ''));

        try {
            $live = app(AdditionalProductTags::class)->currentTags($productId);
        } catch (\Throwable) {
            return $persistent->tagsForProduct($product) ?: $desired;
        }

        return $persistent->concurrentMerge($desired, $live, $previous, $product);
    }

    private function isBlockedByShopifyMissingDraft(Product $product): bool
    {
        return NewProductDraft::query()
            ->where('shopify_missing_sync_blocked', true)
            ->where(function ($query) use ($product): void {
                $shopifyId = trim((string) ($product->shopify_id ?? ''));
                $handle = trim((string) ($product->handle ?? ''));

                if ($shopifyId !== '') {
                    $query->orWhere('shopify_id', $shopifyId);
                }

                if ($handle !== '') {
                    $query->orWhere('handle', $handle);
                }
            })
            ->exists();
    }
}
