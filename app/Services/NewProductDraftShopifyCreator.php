<?php

namespace App\Services;

use App\Models\NewProductDraft;
use App\Models\StyleProfile;
use App\Services\EngravedBeads\EngravedBeadConfiguration;
use App\Services\Inventory\InventoryAuditContext;
use App\Services\Inventory\InventoryAuditRecorder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class NewProductDraftShopifyCreator
{
    private bool $draftIdentifierReady = false;

    private bool $creationIdentifierReady = false;

    private ?string $resolvedLocationId = null;

    public function __construct(
        private readonly ShopifyApiClient $client,
        private readonly ComplementaryProductAuditService $complementaryProducts,
    ) {}

    /**
     * @return array{
     *   created:int,
     *   skipped_not_approved:int,
     *   skipped_has_errors:int,
     *   skipped_missing_complementary:int,
     *   skipped_has_handle:int,
     *   failed:int,
     *   failures: array<int, array{
     *     id:int|null,
     *     title:string|null,
     *     reason:string,
     *     details:string|null
     *   }>
     *   ,warnings: array<int, array{
     *     id:int|null,
     *     title:string|null,
     *     reason:string,
     *     details:string|null
     *   }>
     * }
     */
    public function createApprovedDrafts(Collection $drafts): array
    {
        $created = 0;
        $skippedNotApproved = 0;
        $skippedHasErrors = 0;
        $skippedMissingComplementary = 0;
        $skippedHasHandle = 0;
        $failed = 0;
        $failures = [];
        $warnings = [];

        foreach ($drafts as $draft) {
            if (! $draft instanceof NewProductDraft) {
                continue;
            }

            if ($draft->handle) {
                $skippedHasHandle++;

                continue;
            }

            $unlistedLaunch = $draft->isUnlistedLaunch();

            if (! $unlistedLaunch && ! $draft->isApprovedByTwo()) {
                $skippedNotApproved++;

                continue;
            }

            if (trim((string) ($draft->title ?? '')) === '') {
                $skippedHasErrors++;
                $failures[] = [
                    'id' => $draft->id,
                    'title' => $draft->title,
                    'reason' => 'missing_title',
                    'details' => 'A title is required before a draft can be sent to Shopify.',
                ];

                continue;
            }

            if (! $unlistedLaunch && ($draft->product?->has_errors ?? false) === true) {
                $skippedHasErrors++;

                continue;
            }

            if (! $unlistedLaunch && ! $this->complementaryProducts->hasRequiredMinimumForDraft($draft)) {
                $skippedMissingComplementary++;

                continue;
            }

            if ($this->priceForShopify($draft) === null) {
                $skippedHasErrors++;
                $failures[] = [
                    'id' => $draft->id,
                    'title' => $draft->title,
                    'reason' => 'invalid_price',
                    'details' => $unlistedLaunch
                        ? 'A price of zero or more is required before an unlisted launch can be sent to Shopify.'
                        : 'A valid price greater than zero is required before a draft can be sent to Shopify.',
                ];

                continue;
            }

            try {
                $result = $this->createProduct($draft);
                if (! $result['handle'] || ! $result['id'] || $result['error']) {
                    $failed++;
                    $failures[] = [
                        'id' => $draft->id,
                        'title' => $draft->title,
                        'reason' => $result['failure_reason'] ?? 'shopify_user_error',
                        'details' => $result['error'],
                    ];

                    continue;
                }

                if ($result['media_error']) {
                    $warnings[] = [
                        'id' => $draft->id,
                        'title' => $draft->title,
                        'reason' => 'media_failed',
                        'details' => $result['media_error'],
                    ];
                }

                if ($result['copy_error']) {
                    $warnings[] = [
                        'id' => $draft->id,
                        'title' => $draft->title,
                        'reason' => 'draft_fields_not_copied',
                        'details' => $result['copy_error'],
                    ];
                }

                if (($result['publication_error'] ?? null) !== null) {
                    $warnings[] = [
                        'id' => $draft->id,
                        'title' => $draft->title,
                        'reason' => 'channel_removal_failed',
                        'details' => $result['publication_error'],
                    ];
                }

                $updates = [
                    'handle' => $result['handle'],
                    'shopify_id' => $result['id'],
                ];
                if ($unlistedLaunch && ($result['publication_error'] ?? null) === null) {
                    $updates['published'] = 'false';
                }
                $draft->update($updates);
                $created++;
            } catch (\Throwable $e) {
                $failed++;
                $failures[] = [
                    'id' => $draft->id,
                    'title' => $draft->title,
                    'reason' => 'exception',
                    'details' => $e->getMessage(),
                ];
            }
        }

        return [
            'created' => $created,
            'skipped_not_approved' => $skippedNotApproved,
            'skipped_has_errors' => $skippedHasErrors,
            'skipped_missing_complementary' => $skippedMissingComplementary,
            'skipped_has_handle' => $skippedHasHandle,
            'failed' => $failed,
            'failures' => $failures,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  Collection<int, NewProductDraft>  $drafts
     * @return array{
     *   updated:int,
     *   skipped_not_unlisted:int,
     *   skipped_not_in_shopify:int,
     *   failed:int,
     *   failures: array<int, array{id:int|null, title:string|null, reason:string, details:string|null}>,
     *   warnings: array<int, array{id:int|null, title:string|null, reason:string, details:string|null}>
     * }
     */
    public function updateUnlistedDrafts(Collection $drafts): array
    {
        $updated = 0;
        $skippedNotUnlisted = 0;
        $skippedNotInShopify = 0;
        $failed = 0;
        $failures = [];
        $warnings = [];

        foreach ($drafts as $draft) {
            if (! $draft instanceof NewProductDraft) {
                continue;
            }

            if (! $draft->isUnlistedLaunch()) {
                $skippedNotUnlisted++;
                continue;
            }

            if (trim((string) ($draft->handle ?? '')) === '' && trim((string) ($draft->shopify_id ?? '')) === '') {
                $skippedNotInShopify++;
                continue;
            }

            try {
                $result = $this->updateUnlistedProduct($draft);
                if ($result['error'] !== null) {
                    $failed++;
                    $failures[] = [
                        'id' => $draft->id,
                        'title' => $draft->title,
                        'reason' => $result['reason'] ?? 'shopify_user_error',
                        'details' => $result['error'],
                    ];
                    continue;
                }

                $draft->update(['published' => 'false']);

                if ($result['image_missing']) {
                    $warnings[] = [
                        'id' => $draft->id,
                        'title' => $draft->title,
                        'reason' => 'image_missing',
                        'details' => 'No image was on the draft, so no image was sent.',
                    ];
                }

                $updated++;
            } catch (\Throwable $e) {
                $failed++;
                $failures[] = [
                    'id' => $draft->id,
                    'title' => $draft->title,
                    'reason' => 'exception',
                    'details' => $e->getMessage(),
                ];
            }
        }

        return [
            'updated' => $updated,
            'skipped_not_unlisted' => $skippedNotUnlisted,
            'skipped_not_in_shopify' => $skippedNotInShopify,
            'failed' => $failed,
            'failures' => $failures,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array{error:?string, reason:?string, image_missing:bool}
     */
    private function updateUnlistedProduct(NewProductDraft $draft): array
    {
        app(StyleEditSelection::class)->assertClassified($draft);
        $remote = $this->existingProductForUpdate($draft);
        if ($remote === null) {
            return [
                'error' => 'The Shopify product for this draft could not be found.',
                'reason' => 'missing_shopify_product',
                'image_missing' => false,
            ];
        }

        $originalHandle = trim((string) ($draft->handle ?? ''));
        $remoteId = trim((string) ($remote['id'] ?? ''));
        $publicationError = $this->removeSalesChannelPublications($remoteId, $this->styleEditVersionGuard($draft));
        if ($publicationError !== null) {
            return [
                'error' => $publicationError,
                'reason' => 'channel_removal_failed',
                'image_missing' => false,
            ];
        }
        $tags = TagNormalizer::parseTokens((string) (app(\App\Services\PersistentProductTags::class)->mergeIntoTags($draft->tags, $draft) ?? ''));

        $input = $this->unlistedUpdateInput($draft, $remote);
        if (StyleEditSelection::enabled()) {
            unset($input['tags']);
            $tags = [];
        }
        $send = fn (array $variables, ?callable $beforeRequest = null): array =>
            $this->client->graphql($this->productSetMutation(false), ['input' => $variables], $this->styleEditVersionGuard($draft) ?? $beforeRequest);
        $data = $tags === [] ? $send($input) : app(NewInTagExpirationService::class)->withGuardedTagMutation(
            $remoteId,
            $tags,
            fn (array $filteredTags, ?callable $beforeRequest): array =>
                $send(array_replace($input, ['tags' => $filteredTags]), $beforeRequest),
        );
        $payload = is_array($data['productSet'] ?? null) ? $data['productSet'] : null;
        $error = $payload === null
            ? 'Missing productSet payload.'
            : $this->userErrorMessage((array) ($payload['userErrors'] ?? []), 'Missing productSet payload.');
        if ($error !== null) {
            return [
                'error' => $error,
                'reason' => 'shopify_user_error',
                'image_missing' => false,
            ];
        }

        if (data_get($payload, 'product.status') !== 'ACTIVE') {
            return [
                'error' => 'Shopify did not confirm Active status.',
                'reason' => 'status_not_confirmed',
                'image_missing' => false,
            ];
        }

        $returnedHandle = trim((string) data_get($payload, 'product.handle', ''));
        if ($originalHandle !== '' && $returnedHandle !== '' && $returnedHandle !== $originalHandle) {
            return [
                'error' => "Shopify handle is {$returnedHandle}; the existing handle was not changed.",
                'reason' => 'handle_changed',
                'image_missing' => false,
            ];
        }

        $productId = trim((string) data_get($payload, 'product.id', $remoteId));

        if (StyleEditSelection::enabled()) {
            app(StyleEditPublisher::class)->publish($draft, $productId);
        }

        return [
            'error' => null,
            'reason' => null,
            'image_missing' => $this->unlistedImageFile($draft) === null,
        ];
    }

    /**
     * @param  array{id:string, variants:array<int, array{id:string, sku:string}>}  $remote
     * @return array<string, mixed>
     */
    private function unlistedUpdateInput(NewProductDraft $draft, array $remote): array
    {
        $input = $this->productSetInput($draft, false, false);
        unset($input['handle']);
        $input['id'] = $remote['id'];
        $input['status'] = 'ACTIVE';

        $variantId = $this->matchingRemoteVariantId($draft, $remote['variants']);
        if ($variantId !== null && isset($input['variants'][0]) && is_array($input['variants'][0])) {
            $input['variants'][0]['id'] = $variantId;
            unset($input['variants'][0]['inventoryQuantities']);
        } else {
            unset($input['variants']);
        }

        return $input;
    }

    /**
     * @param  array<int, array{id:string, sku:string}>  $variants
     */
    private function matchingRemoteVariantId(NewProductDraft $draft, array $variants): ?string
    {
        $sku = trim((string) ($draft->sku ?? ''));
        foreach ($variants as $variant) {
            if ($sku !== '' && $this->sameSku((string) ($variant['sku'] ?? ''), $sku)) {
                $id = trim((string) ($variant['id'] ?? ''));

                return $id !== '' ? $id : null;
            }
        }

        if (count($variants) === 1) {
            $id = trim((string) ($variants[0]['id'] ?? ''));

            return $id !== '' ? $id : null;
        }

        return null;
    }

    /**
     * @return array{id:string, variants:array<int, array{id:string, sku:string}>}|null
     */
    private function existingProductForUpdate(NewProductDraft $draft): ?array
    {
        $productId = $this->shopifyProductGid($draft);
        if ($productId !== null) {
            $data = $this->client->graphql($this->productForUpdateQuery(), ['id' => $productId]);
            $product = $data['product'] ?? null;
            if (is_array($product)) {
                return $this->remoteProduct($product);
            }
        }

        $handle = trim((string) ($draft->handle ?? ''));
        if ($handle === '') {
            return null;
        }

        $data = $this->client->graphql($this->productForUpdateByHandleQuery(), ['handle' => $handle]);
        $product = $data['productByHandle'] ?? null;

        return is_array($product) ? $this->remoteProduct($product) : null;
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array{id:string, variants:array<int, array{id:string, sku:string}>}|null
     */
    private function remoteProduct(array $product): ?array
    {
        $id = trim((string) ($product['id'] ?? ''));
        if ($id === '') {
            return null;
        }

        $variants = [];
        foreach ((array) data_get($product, 'variants.nodes', []) as $node) {
            if (! is_array($node)) {
                continue;
            }
            $variantId = trim((string) ($node['id'] ?? ''));
            if ($variantId === '') {
                continue;
            }
            $variants[] = [
                'id' => $variantId,
                'sku' => trim((string) ($node['sku'] ?? '')),
            ];
        }

        return ['id' => $id, 'variants' => $variants];
    }

    private function shopifyProductGid(NewProductDraft $draft): ?string
    {
        $id = trim((string) ($draft->shopify_id ?? ''));
        if ($id === '') {
            return null;
        }
        if (str_starts_with($id, 'gid://')) {
            return $id;
        }
        if (ctype_digit($id)) {
            return 'gid://shopify/Product/'.$id;
        }

        return $id;
    }

    private function productForUpdateQuery(): string
    {
        return <<<'GQL'
query ProductForUnlistedUpdate($id: ID!) {
  product(id: $id) {
    id
    handle
    variants(first: 10) { nodes { id sku } }
  }
}
GQL;
    }

    private function productForUpdateByHandleQuery(): string
    {
        return <<<'GQL'
query ProductForUnlistedUpdateByHandle($handle: String!) {
  productByHandle(handle: $handle) {
    id
    handle
    variants(first: 10) { nodes { id sku } }
  }
}
GQL;
    }

    /**
     * @return array{id:?string, handle:?string, error:?string, media_error:?string, copy_error:?string, failure_reason:?string}
     */
    private function createProduct(NewProductDraft $draft): array
    {
        app(StyleEditSelection::class)->assertClassified($draft);
        $this->ensureDraftIdentifierDefinition();
        $this->ensureCreationIdentifierDefinition();
        $this->ensureCreationKey($draft);

        $existing = $this->findProductForDraft($draft);
        if (is_array($existing)) {
            return $this->adoptExistingProduct($draft, $existing);
        }

        $duplicateSku = $this->conflictingSku($draft);
        if ($duplicateSku !== null) {
            return $this->manualReview(
                $draft,
                'duplicate_sku',
                "SKU {$duplicateSku} already belongs to another Shopify product. Creation was not sent."
            );
        }

        if (! $draft->isBundleOrStack() && $this->inventoryLocationId() === null) {
            return $this->failure('No Shopify location is configured, so the product was not created.');
        }

        try {
            $variables = ['input' => $this->productSetInput($draft)];
            if ($this->sendsInventory($draft)) {
                $variables['locationId'] = $this->inventoryLocationId();
            }
            $data = $this->client->graphql($this->productSetMutation($this->sendsInventory($draft)), $variables, $this->styleEditVersionGuard($draft));
        } catch (\Throwable $e) {
            $recovered = $this->findProductForDraft($draft);
            if (is_array($recovered)) {
                return $this->adoptExistingProduct($draft, $recovered);
            }

            throw $e;
        }

        $payload = $data['productSet'] ?? null;
        $product = is_array($payload) ? ($payload['product'] ?? null) : null;
        $error = $this->userErrorMessage(
            is_array($payload) ? ($payload['userErrors'] ?? []) : [],
            'Missing productSet payload.'
        );
        if (! is_array($payload)) {
            $error = 'Missing productSet payload.';
        }

        if ($error !== null || ! is_array($product)) {
            $recovered = $this->findProductForDraft($draft);
            if (is_array($recovered)) {
                return $this->adoptExistingProduct($draft, $recovered);
            }

            return $this->failure($error ?? 'Shopify did not return the created product.');
        }

        $mismatch = $this->verificationFailure($draft, $product, checkQuantity: $this->sendsInventory($draft));
        if ($mismatch !== null) {
            return $this->manualReview($draft, 'manual_review', $mismatch);
        }

        $this->clearManualReview($draft);
        $this->recordInitialInventory($draft);
        if (StyleEditSelection::enabled()) {
            app(StyleEditPublisher::class)->confirmCreation($draft, (string) $product['id']);
        }

        return $this->finishUnlistedLaunch($draft, $product);
    }

    private function recordInitialInventory(NewProductDraft $draft): void
    {
        if (! $this->sendsInventory($draft)) {
            return;
        }

        app(InventoryAuditRecorder::class)->succeeded(new InventoryAuditContext(
            correlationKey: 'product-initialization:'.$draft->id,
            workflow: 'product_initialization',
            action: 'inventory_initialized',
            actorType: $draft->created_by ? 'user' : 'system',
            execution: app()->runningInConsole() ? 'queue' : 'web',
            userId: $draft->created_by ? (int) $draft->created_by : null,
            processName: 'Product creation',
            explanation: $this->initialOnHandQuantity($draft) === 0
                ? 'New product inventory was initialized while the Shopify product was created. The on-hand quantity sent with creation is zero. Shopify does not return an adjustment id for this call.'
                : 'New product inventory was initialized while the Shopify product was created. The on-hand quantity sent with creation is '.$this->initialOnHandQuantity($draft).'. Shopify does not return an adjustment id for this call.',
            inventoryState: 'on_hand',
            quantityAfter: $this->initialOnHandQuantity($draft),
            sku: trim((string) ($draft->sku ?? '')) ?: null,
            locationId: $this->inventoryLocationId(),
            relatedType: NewProductDraft::class,
            relatedId: (int) $draft->id,
        ));
    }

    private function styleEditVersionGuard(NewProductDraft $draft): ?callable
    {
        if (! StyleEditSelection::enabled()) {
            return null;
        }

        $version = (int) ($draft->approval_version ?? 1);

        return function () use ($draft, $version): void {
            if ((int) NewProductDraft::query()->whereKey($draft->id)->value('approval_version') !== $version) {
                throw new \RuntimeException('The draft changed before the Shopify write. Review the current draft before publishing.');
            }
        };
    }

    private function availablePrice(NewProductDraft $draft): ?string
    {
        $raw = $draft->variant_price;
        if ($raw === null || ! is_numeric((string) $raw)) {
            return null;
        }

        $amount = (float) $raw;
        if ($amount <= 0) {
            return null;
        }

        return number_format($amount, 2, '.', '');
    }

    private function priceForShopify(NewProductDraft $draft): ?string
    {
        if ($draft->isUnlistedLaunch()) {
            return $this->optionalMoney($draft->variant_price);
        }

        return $this->availablePrice($draft);
    }

    private function initialOnHandQuantity(NewProductDraft $draft): int
    {
        if (! $draft->isUnlistedLaunch()) {
            return 0;
        }

        return max(0, (int) ($draft->variant_inventory_qty ?? 0));
    }

    private function optionalMoney(mixed $raw): ?string
    {
        if ($raw === null || ! is_numeric((string) $raw)) {
            return null;
        }

        $amount = (float) $raw;
        if ($amount < 0) {
            return null;
        }

        return number_format($amount, 2, '.', '');
    }

    private function sendsInventory(NewProductDraft $draft): bool
    {
        return ! $draft->isBundleOrStack();
    }

    /**
     * @return array<string, mixed>
     */
    private function productSetInput(NewProductDraft $draft, bool $includeInventory = true, bool $includeIdentity = true): array
    {
        $price = $this->priceForShopify($draft);
        $input = [
            'title' => $draft->title,
            'status' => $draft->isUnlistedLaunch() ? 'ACTIVE' : (
                EngravedBeadConfiguration::fromTags($draft->tags)->participating()
                    ? 'DRAFT' : $this->mapStatus($draft->status ?? 'draft')
            ),
            'productOptions' => [[
                'name' => 'Title',
                'values' => [['name' => 'Default Title']],
            ]],
            'variants' => [$this->variantSetInput($draft, (string) $price, $includeInventory)],
        ];
        $metafields = $this->metafields($draft, $includeIdentity);
        if ($metafields !== []) {
            $input['metafields'] = $metafields;
        }

        $description = trim((string) ($draft->body_html ?? ''));
        if ($description !== '') {
            $input['descriptionHtml'] = $description;
        }
        $vendor = trim((string) ($draft->vendor ?? ''));
        if ($vendor !== '') {
            $input['vendor'] = $vendor;
        }
        $type = trim((string) ($draft->type ?? ''));
        if ($type !== '') {
            $input['productType'] = $type;
        }

        $tags = TagNormalizer::parseTokens((string) (app(\App\Services\PersistentProductTags::class)->mergeIntoTags($draft->tags, $draft) ?? ''));
        if (StyleEditSelection::enabled()) {
            $tags = array_values(array_diff($tags, ['no-applicable-look']));
        }
        if ($tags !== []) {
            $input['tags'] = $tags;
        }

        if ($draft->isUnlistedLaunch()) {
            $seo = $this->unlistedSeoInput($draft);
            if ($seo !== []) {
                $input['seo'] = $seo;
            }
            $file = $this->unlistedImageFile($draft);
            if ($file !== null) {
                $input['files'] = [$file];
            }
        }

        return $input;
    }

    /**
     * @return array<string, mixed>
     */
    private function variantSetInput(NewProductDraft $draft, string $price, bool $includeInventory = true): array
    {
        $variant = [
            'optionValues' => [[
                'optionName' => 'Title',
                'name' => 'Default Title',
            ]],
            'price' => $price,
        ];
        $compareAt = $this->optionalMoney($draft->variant_compare_at_price);
        if ($compareAt !== null) {
            $variant['compareAtPrice'] = $compareAt;
        }

        $sku = trim((string) ($draft->sku ?? ''));
        $inventoryItem = [];
        if ($sku !== '') {
            $variant['sku'] = $sku;
            $variant['barcode'] = $sku;
            $inventoryItem['sku'] = $sku;
        }
        if ($includeInventory && $this->sendsInventory($draft)) {
            $inventoryItem['tracked'] = true;
            $variant['inventoryQuantities'] = [[
                'locationId' => $this->inventoryLocationId(),
                'name' => 'on_hand',
                'quantity' => $this->initialOnHandQuantity($draft),
            ]];
        }
        if ($inventoryItem !== []) {
            $variant['inventoryItem'] = $inventoryItem;
        }

        return $variant;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function metafields(NewProductDraft $draft, bool $includeIdentity = true): array
    {
        $metafields = [];
        if ($includeIdentity) {
            $metafields[] = [
                'namespace' => 'cms',
                'key' => 'creation_key',
                'type' => 'id',
                'value' => $this->ensureCreationKey($draft),
            ];
            if ($this->legacyDraftIdAvailable($draft)) {
                $metafields[] = [
                    'namespace' => 'cms',
                    'key' => 'draft_id',
                    'type' => 'id',
                    'value' => (string) $draft->id,
                ];
            }
        }
        $uvp = $this->richTextMetafieldValue((string) ($draft->uvp_short_paragraph ?? ''));
        if ($uvp !== null) {
            $metafields[] = [
                'namespace' => 'custom',
                'key' => 'uvp_short_paragraph',
                'type' => 'rich_text_field',
                'value' => $uvp,
            ];
        }
        $stackComponents = $draft->stackComponentShopifyGids();
        if ($stackComponents !== []) {
            $metafields[] = [
                'namespace' => 'custom',
                'key' => 'stack_components',
                'type' => 'list.product_reference',
                'value' => json_encode($stackComponents, JSON_UNESCAPED_SLASHES),
            ];
        }

        return $metafields;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findProductForDraft(NewProductDraft $draft): ?array
    {
        $creationKey = $this->ensureCreationKey($draft);
        $byCreationKey = $this->productByCustomId('creation_key', $creationKey);
        if (is_array($byCreationKey) && $this->productBelongsToDraft($draft, $byCreationKey)) {
            return $byCreationKey;
        }

        $byDraftId = $this->productByCustomId('draft_id', (string) $draft->id);
        if (is_array($byDraftId) && $this->productBelongsToDraft($draft, $byDraftId)) {
            return $byDraftId;
        }

        $sku = trim((string) ($draft->sku ?? ''));
        if ($sku === '') {
            return null;
        }

        $matches = $this->client->graphql($this->variantsBySkuQuery(), [
            'query' => $this->skuSearch($sku),
        ]);
        foreach ((array) data_get($matches, 'productVariants.nodes', []) as $node) {
            if (! is_array($node) || ! $this->sameSku((string) ($node['sku'] ?? ''), $sku)) {
                continue;
            }
            $candidate = $node['product'] ?? null;
            if (is_array($candidate) && $this->productBelongsToDraft($draft, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function productByCustomId(string $key, string $value): ?array
    {
        if ($value === '') {
            return null;
        }

        $identified = $this->client->graphql($this->productByIdentifierQuery(), [
            'identifier' => [
                'customId' => [
                    'namespace' => 'cms',
                    'key' => $key,
                    'value' => $value,
                ],
            ],
        ]);
        $product = $identified['productByIdentifier'] ?? null;

        return is_array($product) && trim((string) ($product['id'] ?? '')) !== '' ? $product : null;
    }

    private function conflictingSku(NewProductDraft $draft): ?string
    {
        $sku = trim((string) ($draft->sku ?? ''));
        if ($sku === '') {
            return null;
        }

        $matches = $this->client->graphql($this->variantsBySkuQuery(), [
            'query' => $this->skuSearch($sku),
        ]);
        foreach ((array) data_get($matches, 'productVariants.nodes', []) as $node) {
            if (! is_array($node) || ! $this->sameSku((string) ($node['sku'] ?? ''), $sku)) {
                continue;
            }
            $candidate = $node['product'] ?? null;
            if (is_array($candidate) && $this->productBelongsToDraft($draft, $candidate)) {
                continue;
            }

            return $sku;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array{id:?string, handle:?string, error:?string, media_error:?string, copy_error:?string, failure_reason:?string}
     */
    private function adoptExistingProduct(NewProductDraft $draft, array $product): array
    {
        $mismatch = $this->verificationFailure($draft, $product, checkQuantity: false);
        if ($mismatch !== null) {
            return $this->manualReview($draft, 'manual_review', $mismatch);
        }

        $this->clearManualReview($draft);
        if (StyleEditSelection::enabled()) {
            app(StyleEditPublisher::class)->publish($draft, (string) $product['id']);
        }

        app(AdditionalProductTags::class)->appendToExistingProduct(
            (string) $product['id'],
            app(\App\Services\PersistentProductTags::class)->mergeIntoTags($draft->tags, $draft)
        );

        return $this->finishUnlistedLaunch($draft, $product);
    }

    /**
     * @param  array<string, mixed>  $product
     */
    private function verificationFailure(NewProductDraft $draft, array $product, bool $checkQuantity): ?string
    {
        $productId = trim((string) ($product['id'] ?? ''));
        $handle = trim((string) ($product['handle'] ?? ''));
        if ($productId === '' || $handle === '') {
            return 'Shopify did not return a product id and handle.';
        }

        $status = strtoupper(trim((string) ($product['status'] ?? '')));
        $expectedStatus = $draft->isUnlistedLaunch() ? 'ACTIVE' : $this->mapStatus($draft->status ?? 'draft');
        if ($status !== $expectedStatus) {
            return "Shopify status is {$status}; the draft status was not changed.";
        }

        if (! $this->productBelongsToDraft($draft, $product)) {
            return 'The Shopify product is not marked with this CMS draft identity.';
        }

        $variant = $this->matchingVariant($draft, $product);
        if ($variant === null) {
            return 'The Shopify product does not have the expected variant.';
        }

        $variantId = trim((string) ($variant['id'] ?? ''));
        $inventoryItemId = trim((string) data_get($variant, 'inventoryItem.id', ''));
        if ($variantId === '' || $inventoryItemId === '') {
            return 'Shopify did not return the variant and inventory item ids.';
        }

        $price = $this->priceForShopify($draft);
        if ($price === null || $this->money($variant['price'] ?? null) !== $price) {
            return 'The Shopify variant price does not match the approved price.';
        }

        $compareAt = $this->optionalMoney($draft->variant_compare_at_price);
        if ($compareAt !== null && $this->money($variant['compareAtPrice'] ?? null) !== $compareAt) {
            return 'The Shopify compare-at price does not match the approved compare-at price.';
        }

        $sku = trim((string) ($draft->sku ?? ''));
        if ($sku !== '') {
            $variantSku = trim((string) ($variant['sku'] ?? ''));
            $inventorySku = trim((string) data_get($variant, 'inventoryItem.sku', ''));
            if (! $this->sameSku($variantSku, $sku) && ! $this->sameSku($inventorySku, $sku)) {
                return 'The Shopify SKU does not match the approved SKU.';
            }
            if (trim((string) ($variant['barcode'] ?? '')) !== $sku) {
                return 'The Shopify barcode does not match the approved SKU.';
            }
        }

        if ($this->sendsInventory($draft) && data_get($variant, 'inventoryItem.tracked') !== true) {
            return 'Inventory tracking is not enabled on the Shopify variant.';
        }

        if ($checkQuantity) {
            $onHand = $this->onHandQuantity($variant);
            $expectedOnHand = $this->initialOnHandQuantity($draft);
            if ($onHand !== $expectedOnHand) {
                return $expectedOnHand === 0
                    ? 'The initial on-hand quantity is not zero.'
                    : "The initial on-hand quantity is not {$expectedOnHand}.";
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>|null
     */
    private function matchingVariant(NewProductDraft $draft, array $product): ?array
    {
        $variants = collect((array) data_get($product, 'variants.nodes', []))
            ->filter(fn (mixed $node): bool => is_array($node))
            ->values();
        $sku = trim((string) ($draft->sku ?? ''));
        if ($sku !== '') {
            $matched = $variants->first(function (array $node) use ($sku): bool {
                return $this->sameSku((string) ($node['sku'] ?? ''), $sku)
                    || $this->sameSku((string) data_get($node, 'inventoryItem.sku', ''), $sku);
            });

            return is_array($matched) ? $matched : null;
        }

        return $variants->count() === 1 && is_array($variants->first()) ? $variants->first() : null;
    }

    /**
     * @param  array<string, mixed>  $variant
     */
    private function onHandQuantity(array $variant): ?int
    {
        foreach ((array) data_get($variant, 'inventoryItem.inventoryLevel.quantities', []) as $quantity) {
            if (! is_array($quantity) || ($quantity['name'] ?? null) !== 'on_hand') {
                continue;
            }
            if (! is_numeric($quantity['quantity'] ?? null)) {
                return null;
            }

            return (int) $quantity['quantity'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array{id:?string, handle:?string, error:?string, media_error:?string, copy_error:?string, failure_reason:?string, publication_error:?string}
     */
    private function finishUnlistedLaunch(NewProductDraft $draft, array $product): array
    {
        $publicationError = null;
        $productId = trim((string) ($product['id'] ?? ''));
        if ($draft->isUnlistedLaunch() && $productId !== '') {
            $publicationError = $this->removeSalesChannelPublications($productId, $this->styleEditVersionGuard($draft));
        }

        $result = $this->success($product);
        $result['publication_error'] = $publicationError;

        return $result;
    }

    private function removeSalesChannelPublications(string $productId, ?callable $beforeRequest): ?string
    {
        try {
            $ids = [];
            $after = null;
            do {
                $data = $this->client->graphql(<<<'GQL'
query UnlistedProductPublications($id: ID!, $after: String) {
  product(id: $id) {
    resourcePublicationsV2(first: 100, after: $after, onlyPublished: false) {
      nodes { publication { id } }
      pageInfo { hasNextPage endCursor }
    }
  }
}
GQL, ['id' => $productId, 'after' => $after]);
                $connection = data_get($data, 'product.resourcePublicationsV2');
                if (! is_array($connection['nodes'] ?? null) || ! is_bool(data_get($connection, 'pageInfo.hasNextPage'))) {
                    return 'Shopify did not return the product’s sales channel assignments.';
                }
                foreach ($connection['nodes'] as $node) {
                    $id = trim((string) data_get($node, 'publication.id'));
                    if ($id === '') {
                        return 'Shopify returned a sales channel assignment without a publication ID.';
                    }
                    $ids[$id] = ['publicationId' => $id];
                }
                $after = $connection['pageInfo']['hasNextPage'] ? ($connection['pageInfo']['endCursor'] ?? null) : null;
                if ($connection['pageInfo']['hasNextPage'] && ! $after) {
                    return 'Shopify did not return the next sales channel page.';
                }
            } while ($after !== null);

            foreach (array_chunk(array_values($ids), 100) as $input) {
                $data = $this->client->graphql(<<<'GQL'
mutation UnpublishUnlistedProduct($id: ID!, $input: [PublicationInput!]!) {
  publishableUnpublish(id: $id, input: $input) {
    publishable { ... on Product { id } }
    userErrors { field message }
  }
}
GQL, ['id' => $productId, 'input' => $input], $beforeRequest);
                $result = $data['publishableUnpublish'] ?? null;
                $errors = (array) ($result['userErrors'] ?? []);
                if ($errors !== []) {
                    return $this->userErrorMessage($errors, 'Shopify could not remove all sales channel assignments.');
                }
                if (data_get($result, 'publishable.id') !== $productId) {
                    return 'Shopify did not confirm removal from sales channels.';
                }
            }

            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array{id:?string, handle:?string, error:?string, media_error:?string, copy_error:?string, failure_reason:?string}
     */
    private function success(array $product): array
    {
        return [
            'id' => $product['id'] ?? null,
            'handle' => $product['handle'] ?? null,
            'error' => null,
            'media_error' => null,
            'copy_error' => null,
            'failure_reason' => null,
        ];
    }

    /**
     * @return array{id:?string, handle:?string, error:?string, media_error:?string, copy_error:?string, failure_reason:?string}
     */
    private function failure(string $message, string $reason = 'shopify_user_error'): array
    {
        return [
            'id' => null,
            'handle' => null,
            'error' => $message,
            'media_error' => null,
            'copy_error' => null,
            'failure_reason' => $reason,
        ];
    }

    /**
     * @return array{id:?string, handle:?string, error:?string, media_error:?string, copy_error:?string, failure_reason:?string}
     */
    private function manualReview(NewProductDraft $draft, string $reason, string $details): array
    {
        $this->flagManualReview($draft, $reason, $details);

        return $this->failure($details, $reason);
    }

    private function flagManualReview(NewProductDraft $draft, string $reason, string $details): void
    {
        $warnings = collect(is_array($draft->shopify_sync_warnings) ? $draft->shopify_sync_warnings : [])
            ->reject(fn (mixed $warning): bool => is_array($warning) && ($warning['field'] ?? null) === 'shopify_creation_review')
            ->values()
            ->all();
        $warnings[] = [
            'field' => 'shopify_creation_review',
            'label' => 'Shopify creation needs review',
            'draft_value' => $reason,
            'shopify_value' => $details,
        ];

        NewProductDraft::withoutEvents(function () use ($draft, $warnings): void {
            $draft->forceFill(['shopify_sync_warnings' => $warnings])->save();
        });
    }

    private function clearManualReview(NewProductDraft $draft): void
    {
        $warnings = collect(is_array($draft->shopify_sync_warnings) ? $draft->shopify_sync_warnings : []);
        $remaining = $warnings
            ->reject(fn (mixed $warning): bool => is_array($warning) && ($warning['field'] ?? null) === 'shopify_creation_review')
            ->values()
            ->all();
        if (count($remaining) === $warnings->count()) {
            return;
        }

        NewProductDraft::withoutEvents(function () use ($draft, $remaining): void {
            $draft->forceFill(['shopify_sync_warnings' => $remaining])->save();
        });
    }

    private function ensureCreationKey(NewProductDraft $draft): string
    {
        $existing = trim((string) ($draft->shopify_creation_key ?? ''));
        if ($existing !== '') {
            return $existing;
        }

        if (! Schema::hasColumn('new_product_drafts', 'shopify_creation_key')) {
            throw new \RuntimeException('The CMS draft creation key column is missing, so Shopify creation was not sent.');
        }

        $key = DB::transaction(function () use ($draft): string {
            $locked = NewProductDraft::query()->whereKey($draft->id)->lockForUpdate()->first();
            $current = trim((string) ($locked?->shopify_creation_key ?? ''));
            if ($current !== '') {
                return $current;
            }

            $generated = (string) Str::uuid();
            if ($locked instanceof NewProductDraft) {
                NewProductDraft::withoutEvents(function () use ($locked, $generated): void {
                    $locked->forceFill(['shopify_creation_key' => $generated])->save();
                });
            }

            return $generated;
        });

        $draft->shopify_creation_key = $key;
        $draft->syncOriginalAttribute('shopify_creation_key');

        return $key;
    }

    /**
     * @param  array<string, mixed>  $product
     */
    private function productBelongsToDraft(NewProductDraft $draft, array $product): bool
    {
        $draftKey = trim((string) ($draft->shopify_creation_key ?? ''));
        $productKey = trim((string) data_get($product, 'creationKey.value', ''));
        if ($draftKey !== '' && $productKey !== '') {
            return $productKey === $draftKey && $this->productSkuMatchesDraft($draft, $product);
        }
        if ($productKey !== '' && $productKey !== $draftKey) {
            return false;
        }

        $marker = trim((string) data_get($product, 'metafield.value', ''));

        return $marker === (string) $draft->id && $this->productSkuMatchesDraft($draft, $product);
    }

    /**
     * @param  array<string, mixed>  $product
     */
    private function productSkuMatchesDraft(NewProductDraft $draft, array $product): bool
    {
        $sku = trim((string) ($draft->sku ?? ''));
        if ($sku === '') {
            return true;
        }

        foreach ((array) data_get($product, 'variants.nodes', []) as $variant) {
            if (! is_array($variant)) {
                continue;
            }
            if ($this->sameSku((string) ($variant['sku'] ?? ''), $sku)
                || $this->sameSku((string) data_get($variant, 'inventoryItem.sku', ''), $sku)) {
                return true;
            }
        }

        return false;
    }

    private function legacyDraftIdAvailable(NewProductDraft $draft): bool
    {
        $existing = $this->productByCustomId('draft_id', (string) $draft->id);
        if ($existing === null) {
            return true;
        }

        return $this->productBelongsToDraft($draft, $existing);
    }

    private function ensureDraftIdentifierDefinition(): void
    {
        if ($this->draftIdentifierReady) {
            return;
        }

        $this->ensureIdentifierDefinition(
            'draft_id',
            'CMS draft id',
            'Legacy numeric CMS draft id. Used only when it still identifies the same product.'
        );
        $this->draftIdentifierReady = true;
    }

    private function ensureCreationIdentifierDefinition(): void
    {
        if ($this->creationIdentifierReady) {
            return;
        }

        $this->ensureIdentifierDefinition(
            'creation_key',
            'CMS creation key',
            'Durable CMS identity for Shopify product creation and retry recovery.'
        );
        $this->creationIdentifierReady = true;
    }

    private function ensureIdentifierDefinition(string $key, string $name, string $description): void
    {
        $existing = $this->client->graphql($this->draftIdentifierDefinitionQuery(), ['key' => $key]);
        $definitionId = trim((string) data_get($existing, 'metafieldDefinitions.nodes.0.id', ''));
        $definitionType = strtolower(trim((string) data_get($existing, 'metafieldDefinitions.nodes.0.type.name', '')));
        if ($definitionId !== '' && $definitionType === 'id') {
            return;
        }

        if ($definitionId !== '') {
            $deleted = $this->client->graphql($this->draftIdentifierDefinitionDeleteMutation(), [
                'id' => $definitionId,
                'deleteAllAssociatedMetafields' => true,
            ]);
            $deleteError = $this->userErrorMessage($deleted['metafieldDefinitionDelete']['userErrors'] ?? [], '');
            if ($deleteError !== null) {
                throw new \RuntimeException('The CMS '.$key.' metafield exists as the wrong type and could not be replaced: '.$deleteError);
            }
        }

        $created = $this->client->graphql($this->draftIdentifierDefinitionMutation(), [
            'definition' => [
                'name' => $name,
                'namespace' => 'cms',
                'key' => $key,
                'description' => $description,
                'type' => 'id',
                'ownerType' => 'PRODUCT',
                'capabilities' => [
                    'uniqueValues' => ['enabled' => true],
                ],
            ],
        ]);
        $error = $this->userErrorMessage($created['metafieldDefinitionCreate']['userErrors'] ?? [], '');
        if ($error !== null && ! $this->identifierDefinitionIsReady($key)) {
            throw new \RuntimeException('CMS '.$key.' metafield definition was not created: '.$error);
        }
    }

    private function identifierDefinitionIsReady(string $key): bool
    {
        $existing = $this->client->graphql($this->draftIdentifierDefinitionQuery(), ['key' => $key]);
        $definitionType = strtolower(trim((string) data_get($existing, 'metafieldDefinitions.nodes.0.type.name', '')));

        return $definitionType === 'id';
    }

    private function inventoryLocationId(): ?string
    {
        $configured = trim((string) config('services.shopify.inventory_location_id'));
        if ($configured !== '') {
            return $configured;
        }

        if ($this->resolvedLocationId !== null) {
            return $this->resolvedLocationId;
        }

        $data = $this->client->graphql($this->locationsQuery(), []);
        $id = trim((string) data_get($data, 'locations.nodes.0.id', ''));
        $this->resolvedLocationId = $id !== '' ? $id : '';

        return $this->resolvedLocationId !== '' ? $this->resolvedLocationId : null;
    }

    private function money(mixed $value): ?string
    {
        if ($value === null || ! is_numeric((string) $value)) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }

    private function sameSku(string $left, string $right): bool
    {
        return trim($left) !== '' && trim($left) === trim($right);
    }

    private function skuSearch(string $sku): string
    {
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], trim($sku));

        return 'sku:"'.$escaped.'"';
    }

    /**
     * @param  array<int, mixed>  $errors
     */
    private function userErrorMessage(array $errors, string $fallback): ?string
    {
        if ($errors === []) {
            return null;
        }

        $messages = collect($errors)
            ->map(function (mixed $error): string {
                if (! is_array($error)) {
                    return '';
                }

                $field = isset($error['field']) ? implode('.', (array) $error['field']) : 'input';
                $message = $error['message'] ?? 'Unknown error';

                return "{$field}: {$message}";
            })
            ->filter()
            ->implode('; ');

        return $messages !== '' ? $messages : $fallback;
    }

    private function richTextMetafieldValue(string $value): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded) && (($decoded['type'] ?? null) === 'root')) {
            return json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $text = trim(html_entity_decode(strip_tags($trimmed), ENT_QUOTES | ENT_HTML5));
        if ($text === '') {
            return null;
        }

        return json_encode([
            'type' => 'root',
            'children' => [[
                'type' => 'paragraph',
                'children' => [[
                    'type' => 'text',
                    'value' => $text,
                ]],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function productSetMutation(bool $withInventoryLevel): string
    {
        $signature = $withInventoryLevel
            ? 'mutation ProductSetCreate($input: ProductSetInput!, $locationId: ID!)'
            : 'mutation ProductSetCreate($input: ProductSetInput!)';
        $inventoryLevel = $withInventoryLevel
            ? 'inventoryLevel(locationId: $locationId) { quantities(names: ["on_hand"]) { name quantity } }'
            : '';

        return <<<GQL
{$signature} {
  productSet(synchronous: true, input: \$input) {
    product {
      id
      handle
      status
      metafield(namespace: "cms", key: "draft_id") { value }
      creationKey: metafield(namespace: "cms", key: "creation_key") { value }
      variants(first: 5) {
        nodes {
          id
          sku
          barcode
          price
          compareAtPrice
          inventoryItem {
            id
            tracked
            sku
            {$inventoryLevel}
          }
        }
      }
    }
    userErrors { field message code }
  }
}
GQL;
    }

    private function productByIdentifierQuery(): string
    {
        return <<<'GQL'
query ProductByDraftIdentifier($identifier: ProductIdentifierInput!) {
  productByIdentifier(identifier: $identifier) {
    id
    handle
    status
    metafield(namespace: "cms", key: "draft_id") { value }
    creationKey: metafield(namespace: "cms", key: "creation_key") { value }
    variants(first: 5) {
      nodes {
        id
        sku
        barcode
        price
        compareAtPrice
        inventoryItem { id tracked sku }
      }
    }
  }
}
GQL;
    }

    private function variantsBySkuQuery(): string
    {
        return <<<'GQL'
query VariantsBySku($query: String!) {
  productVariants(first: 10, query: $query) {
    nodes {
      id
      sku
      product {
        id
        handle
        status
        metafield(namespace: "cms", key: "draft_id") { value }
        creationKey: metafield(namespace: "cms", key: "creation_key") { value }
        variants(first: 5) {
          nodes {
            id
            sku
            barcode
            price
            compareAtPrice
            inventoryItem { id tracked sku }
          }
        }
      }
    }
  }
}
GQL;
    }

    private function draftIdentifierDefinitionQuery(): string
    {
        return <<<'GQL'
query DraftIdentifierDefinition($key: String!) {
  metafieldDefinitions(first: 1, ownerType: PRODUCT, namespace: "cms", key: $key) {
    nodes { id type { name } }
  }
}
GQL;
    }

    private function draftIdentifierDefinitionMutation(): string
    {
        return <<<'GQL'
mutation CreateDraftIdentifierDefinition($definition: MetafieldDefinitionInput!) {
  metafieldDefinitionCreate(definition: $definition) {
    createdDefinition { id }
    userErrors { field message code }
  }
}
GQL;
    }

    private function draftIdentifierDefinitionDeleteMutation(): string
    {
        return <<<'GQL'
mutation DeleteDraftIdentifierDefinition($id: ID!, $deleteAllAssociatedMetafields: Boolean!) {
  metafieldDefinitionDelete(id: $id, deleteAllAssociatedMetafields: $deleteAllAssociatedMetafields) {
    deletedDefinitionId
    userErrors { field message code }
  }
}
GQL;
    }

    private function locationsQuery(): string
    {
        return <<<'GQL'
query Locations {
  locations(first: 1) {
    nodes { id }
  }
}
GQL;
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

    /**
     * @return array<string, string>
     */
    private function unlistedSeoInput(NewProductDraft $draft): array
    {
        $sku = strtolower(trim((string) ($draft->sku ?? '')));
        $profile = $sku === ''
            ? null
            : StyleProfile::query()
                ->whereRaw('LOWER(TRIM(sku)) = ?', [$sku])
                ->orderByDesc('id')
                ->first();
        $title = trim((string) ($profile?->draft_seo_title ?? ''));
        $description = trim((string) ($profile?->draft_seo_description ?? ''));
        $seo = [];
        if ($title !== '') {
            $seo['title'] = $title;
        }
        if ($description !== '') {
            $seo['description'] = $description;
        }

        return $seo;
    }

    /**
     * @return array<string, string>|null
     */
    private function unlistedImageFile(NewProductDraft $draft): ?array
    {
        $source = trim((string) ($draft->imageUrl() ?? ''));
        if ($source === '') {
            return null;
        }
        if (! str_starts_with($source, 'http://') && ! str_starts_with($source, 'https://')) {
            $source = url($source);
        }
        $sku = strtolower(trim((string) ($draft->sku ?? '')));
        $alt = $sku === ''
            ? ''
            : trim((string) (StyleProfile::query()
                ->whereRaw('LOWER(TRIM(sku)) = ?', [$sku])
                ->orderByDesc('id')
                ->value('draft_image_alt_text') ?? ''));
        if ($alt === '') {
            $alt = trim((string) ($draft->title ?? ''));
        }

        return [
            'originalSource' => $source,
            'alt' => $alt,
            'contentType' => 'IMAGE',
        ];
    }
}
