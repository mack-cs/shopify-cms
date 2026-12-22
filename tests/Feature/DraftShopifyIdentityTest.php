<?php

use App\Models\NewProductDraft;
use App\Models\NewProductDraftApproval;
use App\Models\User;
use App\Services\NewProductDraftShopifyCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'google_sheets.style_edit_enabled' => false,
        'new_in_expiration.enforcement_enabled' => false,
    ]);
});

function identityApprovedDraft(array $overrides = []): NewProductDraft
{
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create(array_merge([
        'title' => 'Identity Bracelet',
        'type' => 'Bracelets',
        'tags' => 'bracelet',
        'status' => 'draft',
        'sku' => 'IDENTITY-1',
        'variant_price' => '180.00',
        'variant_compare_at_price' => '210.00',
        'variant_inventory_qty' => 15,
        'complementary_products' => 'gid://shopify/Product/301; gid://shopify/Product/302; gid://shopify/Product/303',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ], $overrides)));

    foreach ([User::factory()->create(), User::factory()->create()] as $user) {
        NewProductDraftApproval::create([
            'new_product_draft_id' => $draft->id,
            'user_id' => $user->id,
            'approval_version' => 1,
        ]);
    }

    return $draft;
}

function identityConfigureShopify(): void
{
    config()->set('services.shopify.shop', 'test-shop.myshopify.com');
    config()->set('services.shopify.admin_access_token', 'test-token');
    config()->set('services.shopify.api_version', '2026-01');
    config()->set('services.shopify.inventory_location_id', 'gid://shopify/Location/7');
}

/**
 * @return array<string, mixed>
 */
function identityShopifyProduct(
    string $productId,
    string $handle,
    string $sku,
    string $status = 'DRAFT',
    ?string $draftId = null,
    ?string $creationKey = null,
    string $price = '180.00',
): array {
    return [
        'id' => $productId,
        'handle' => $handle,
        'status' => $status,
        'metafield' => $draftId !== null ? ['value' => $draftId] : null,
        'creationKey' => $creationKey !== null ? ['value' => $creationKey] : null,
        'variants' => [
            'nodes' => [[
                'id' => $productId.'-variant',
                'sku' => $sku,
                'barcode' => $sku,
                'price' => $price,
                'compareAtPrice' => '210.00',
                'inventoryItem' => [
                    'id' => $productId.'-inventory',
                    'tracked' => true,
                    'sku' => $sku,
                    'inventoryLevel' => [
                        'quantities' => [[
                            'name' => 'on_hand',
                            'quantity' => 0,
                        ]],
                    ],
                ],
            ]],
        ],
    ];
}

function identityLookupResponse(string $query, array $variables, array $productsByKey, array $skuNodes = []): mixed
{
    if (str_contains($query, 'metafieldDefinitions')) {
        return Http::response(['data' => ['metafieldDefinitions' => ['nodes' => [[
            'id' => 'gid://shopify/MetafieldDefinition/1',
            'type' => ['name' => 'id'],
        ]]]]]);
    }

    if (str_contains($query, 'productByIdentifier')) {
        $key = (string) data_get($variables, 'identifier.customId.key', '');
        $value = (string) data_get($variables, 'identifier.customId.value', '');

        return Http::response([
            'data' => [
                'productByIdentifier' => $productsByKey[$key][$value] ?? null,
            ],
        ]);
    }

    if (str_contains($query, 'query VariantsBySku')) {
        return Http::response(['data' => ['productVariants' => ['nodes' => $skuNodes]]]);
    }

    if (str_contains($query, 'query AdditionalProductTags')) {
        return Http::response(['data' => ['product' => [
            'id' => 'gid://shopify/Product/0',
            'tags' => [],
        ]]]);
    }

    if (str_contains($query, 'tagsAdd')) {
        return Http::response(['data' => ['tagsAdd' => [
            'node' => ['id' => 'gid://shopify/Product/0'],
            'userErrors' => [],
        ]]]);
    }

    return null;
}

it('adopts a genuine retry when the Shopify product still belongs to the same draft', function (): void {
    $draft = identityApprovedDraft([
        'sku' => 'RETRY-SKU',
        'title' => 'Retry Identity Bracelet',
        'shopify_creation_key' => '11111111-1111-4111-8111-111111111111',
    ]);
    identityConfigureShopify();

    $product = identityShopifyProduct(
        'gid://shopify/Product/501',
        'retry-identity-bracelet',
        'RETRY-SKU',
        creationKey: '11111111-1111-4111-8111-111111111111',
        draftId: (string) $draft->id,
    );
    $productSetCalls = 0;

    Http::fake(function ($request) use (&$productSetCalls, $product) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetCalls++;
        }

        return identityLookupResponse($query, (array) ($payload['variables'] ?? []), [
            'creation_key' => ['11111111-1111-4111-8111-111111111111' => $product],
            'draft_id' => [(string) $product['metafield']['value'] => $product],
        ]) ?? throw new RuntimeException('Unexpected Shopify GraphQL call in genuine retry test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft->fresh()]));

    expect($result['created'])->toBe(1)
        ->and($productSetCalls)->toBe(0)
        ->and($draft->fresh()->handle)->toBe('retry-identity-bracelet')
        ->and($draft->fresh()->shopify_id)->toBe('gid://shopify/Product/501');
});

it('does not attach a new draft to an unrelated product that reused the same draft id', function (): void {
    $draft = identityApprovedDraft([
        'sku' => 'LRB0186T122226',
        'title' => "Test Product Pilgrim's Rest Gold Slim Bracelet",
    ]);
    identityConfigureShopify();

    $unrelated = identityShopifyProduct(
        'gid://shopify/Product/15557619875976',
        'clarens-blush-bracelet',
        'LRB0279',
        status: 'ACTIVE',
        draftId: (string) $draft->id,
        price: '250.00',
    );
    $created = null;
    $productSetCalls = 0;
    $mutations = [];

    Http::fake(function ($request) use (&$created, &$productSetCalls, &$mutations, $draft, $unrelated) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        $variables = (array) ($payload['variables'] ?? []);

        if (str_contains($query, 'mutation')) {
            $mutations[] = $query;
        }

        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetCalls++;
            $created = identityShopifyProduct(
                'gid://shopify/Product/9001',
                'test-product-pilgrims-rest-gold-slim-bracelet',
                'LRB0186T122226',
                creationKey: (string) $draft->fresh()->shopify_creation_key,
            );

            return Http::response(['data' => ['productSet' => [
                'product' => $created,
                'userErrors' => [],
            ]]]);
        }

        return identityLookupResponse($query, $variables, [
            'draft_id' => [(string) $draft->id => $unrelated],
        ]) ?? throw new RuntimeException('Unexpected Shopify GraphQL call in conflicting draft id test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft->fresh()]));
    $fresh = $draft->fresh();

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($productSetCalls)->toBe(1)
        ->and($fresh->handle)->toBe('test-product-pilgrims-rest-gold-slim-bracelet')
        ->and($fresh->shopify_id)->toBe('gid://shopify/Product/9001')
        ->and($fresh->shopify_id)->not->toBe('gid://shopify/Product/15557619875976')
        ->and(collect($mutations)->contains(fn (string $query): bool => str_contains($query, 'productUpdate') || str_contains($query, 'metafieldsSet')))->toBeFalse();
});

it('creates a new product when a restored database reuses a draft id with a different SKU', function (): void {
    $draft = identityApprovedDraft([
        'sku' => 'RESTORED-NEW-SKU',
        'title' => 'Restored Draft Bracelet',
    ]);
    identityConfigureShopify();

    $previousProduct = identityShopifyProduct(
        'gid://shopify/Product/7001',
        'previous-live-bracelet',
        'OLD-LIVE-SKU',
        status: 'ACTIVE',
        draftId: (string) $draft->id,
        price: '199.00',
    );
    $sentMetafields = null;
    $productSetCalls = 0;

    Http::fake(function ($request) use (&$sentMetafields, &$productSetCalls, $draft, $previousProduct) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        $variables = (array) ($payload['variables'] ?? []);

        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetCalls++;
            $sentMetafields = $variables['input']['metafields'] ?? [];
            $created = identityShopifyProduct(
                'gid://shopify/Product/7002',
                'restored-draft-bracelet',
                'RESTORED-NEW-SKU',
                creationKey: (string) $draft->fresh()->shopify_creation_key,
            );

            return Http::response(['data' => ['productSet' => [
                'product' => $created,
                'userErrors' => [],
            ]]]);
        }

        return identityLookupResponse($query, $variables, [
            'draft_id' => [(string) $draft->id => $previousProduct],
        ]) ?? throw new RuntimeException('Unexpected Shopify GraphQL call in database restoration test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft->fresh()]));
    $keys = collect($sentMetafields)->pluck('key')->all();

    expect($result['created'])->toBe(1)
        ->and($productSetCalls)->toBe(1)
        ->and($draft->fresh()->shopify_id)->toBe('gid://shopify/Product/7002')
        ->and($keys)->toContain('creation_key')
        ->and($keys)->not->toContain('draft_id');
});

it('still blocks creation when a different product already owns the draft SKU', function (): void {
    $draft = identityApprovedDraft(['sku' => 'DUP-IDENTITY', 'title' => 'Duplicate Identity Bracelet']);
    identityConfigureShopify();

    $other = identityShopifyProduct(
        'gid://shopify/Product/8001',
        'other-bracelet',
        'DUP-IDENTITY',
        status: 'ACTIVE',
        draftId: '12',
        price: '180.00',
    );
    $productSetCalls = 0;

    Http::fake(function ($request) use (&$productSetCalls, $other) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetCalls++;
        }

        return identityLookupResponse(
            $query,
            (array) ($payload['variables'] ?? []),
            [],
            [[
                'id' => 'gid://shopify/ProductVariant/8001',
                'sku' => 'DUP-IDENTITY',
                'product' => $other,
            ]],
        ) ?? throw new RuntimeException('Unexpected Shopify GraphQL call in duplicate SKU identity test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft->fresh()]));

    expect($result['created'])->toBe(0)
        ->and($result['failed'])->toBe(1)
        ->and($result['failures'][0]['reason'])->toBe('duplicate_sku')
        ->and($productSetCalls)->toBe(0)
        ->and($draft->fresh()->handle)->toBeNull();
});

it('recovers a concurrent create by adopting the product already marked with the same creation key', function (): void {
    $draft = identityApprovedDraft([
        'sku' => 'CONCURRENT-SKU',
        'title' => 'Concurrent Identity Bracelet',
        'shopify_creation_key' => '22222222-2222-4222-8222-222222222222',
    ]);
    identityConfigureShopify();

    $product = identityShopifyProduct(
        'gid://shopify/Product/6001',
        'concurrent-identity-bracelet',
        'CONCURRENT-SKU',
        creationKey: '22222222-2222-4222-8222-222222222222',
        draftId: (string) $draft->id,
    );
    $productSetCalls = 0;
    $created = false;

    Http::fake(function ($request) use (&$productSetCalls, &$created, $product) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        $variables = (array) ($payload['variables'] ?? []);

        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetCalls++;
            $created = true;

            return Http::response(['errors' => [['message' => 'Value has already been taken']]], 422);
        }

        $products = $created ? [
            'creation_key' => ['22222222-2222-4222-8222-222222222222' => $product],
            'draft_id' => [(string) $product['metafield']['value'] => $product],
        ] : [];

        return identityLookupResponse($query, $variables, $products)
            ?? throw new RuntimeException('Unexpected Shopify GraphQL call in concurrent creation test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft->fresh()]));

    expect($result['created'])->toBe(1)
        ->and($productSetCalls)->toBe(1)
        ->and($draft->fresh()->handle)->toBe('concurrent-identity-bracelet')
        ->and($draft->fresh()->shopify_id)->toBe('gid://shopify/Product/6001');
});
