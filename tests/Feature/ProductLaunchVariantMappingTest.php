<?php

use App\Contracts\ShopifyGraphqlGateway;
use App\Models\Approval;
use App\Models\Import;
use App\Models\NewProductDraft;
use App\Models\NewProductDraftApproval;
use App\Models\Product;
use App\Models\ProductLaunchItem;
use App\Models\ProductLaunchRun;
use App\Models\User;
use App\Models\Variant;
use App\Services\NewProductDraftProductSync;
use App\Services\NewProductDraftShopifyCreator;
use App\Services\Shopify\ProductLaunchService;
use App\Services\Shopify\ShopifyInventoryAdjustmentService;
use App\Services\Shopify\ShopifyProductVariantMapping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'product_launch.enabled' => true,
        'queue.connections.product-launch.driver' => 'sync',
        'queue.connections.product-launch.after_commit' => false,
        'product_launch.publications' => ['gid://shopify/Publication/1'],
        'google_sheets.style_edit_enabled' => false,
        'new_in_expiration.enforcement_enabled' => false,
        'services.shopify.shop' => 'test-shop.myshopify.com',
        'services.shopify.admin_access_token' => 'test-token',
        'services.shopify.api_version' => '2026-01',
        'services.shopify.inventory_location_id' => 'gid://shopify/Location/7',
    ]);
});

it('persists Shopify variant mapping after a product is created', function (): void {
    $user = User::factory()->create();
    Import::query()->create([
        'filename' => 'shopify-api',
        'mode' => 'overwrite',
        'status' => 'processing',
        'created_by' => $user->id,
        'is_current' => true,
        'is_valid' => true,
    ]);
    $draft = mappingApprovedDraft();

    Http::fake(function ($request) use ($draft) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        $variables = (array) ($payload['variables'] ?? []);

        if ($lookup = mappingCreateLookupResponse($query, $variables, $draft)) {
            return $lookup;
        }
        if (str_contains($query, 'mutation ProductSetCreate')) {
            return Http::response(['data' => ['productSet' => [
                'product' => mappingCreatedShopifyProduct($draft),
                'userErrors' => [],
            ]]]);
        }
        if (str_contains($query, 'query AdditionalProductTags')) {
            return Http::response(['data' => ['product' => ['id' => 'gid://shopify/Product/8801', 'tags' => []]]]);
        }
        if (str_contains($query, 'tagsAdd')) {
            return Http::response(['data' => ['tagsAdd' => ['node' => ['id' => 'gid://shopify/Product/8801'], 'userErrors' => []]]]);
        }
        if (str_contains($query, 'ProductVariantMapping')) {
            $product = mappingRemoteProduct(tracked: true, onHand: 0, sku: 'MAP-CREATE-1');
            $product['id'] = 'gid://shopify/Product/8801';
            $product['variants']['nodes'][0]['id'] = 'gid://shopify/ProductVariant/8801';
            $product['variants']['nodes'][0]['inventoryItem']['id'] = 'gid://shopify/InventoryItem/8801';

            return Http::response(['data' => ['product' => $product]]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call while creating a mapped product: '.$query);
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft->fresh()]));
    app(NewProductDraftProductSync::class)->syncApprovedDrafts(collect([$draft->fresh()]));
    app(ShopifyProductVariantMapping::class)->refreshCreatedProducts(collect([$draft->fresh()]));

    $variant = Variant::query()->where('sku', 'MAP-CREATE-1')->first();

    expect($result['created'])->toBe(1)
        ->and($variant)->not->toBeNull()
        ->and($variant->shopify_id)->toBe('gid://shopify/ProductVariant/8801')
        ->and($variant->shopify_inventory_item_id)->toBe('gid://shopify/InventoryItem/8801')
        ->and($variant->inventory_tracked)->toBeTrue()
        ->and($variant->current_on_hand_quantity)->toBe(0)
        ->and($variant->sync_state)->toBe(Variant::SYNC_STATE_SYNCED);
});

it('launches a newly created product after retrieving missing Shopify variant data', function (): void {
    $product = mappingLaunchProduct(tracked: null, quantity: 5, onHand: null, mapped: false);
    mappingApprove($product);
    $writes = 0;
    $activated = false;
    bindMappingLaunchClients($writes, $activated, tracked: true, liveOnHand: 5);

    $run = app(ProductLaunchService::class)->queue(
        collect([$product]),
        ['gid://shopify/Publication/1'],
        mappingLaunchActor()->id,
    );
    $variant = $product->variants()->first();

    expect($run->fresh()->status)->toBe(ProductLaunchRun::STATUS_COMPLETED)
        ->and($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_LAUNCHED)
        ->and($variant->fresh()->shopify_id)->toBe('gid://shopify/ProductVariant/mapped')
        ->and($variant->fresh()->shopify_inventory_item_id)->toBe('gid://shopify/InventoryItem/mapped')
        ->and($variant->fresh()->inventory_tracked)->toBeTrue()
        ->and($product->fresh()->status)->toBe('active')
        ->and($writes)->toBe(0);
});

it('continues the untracked launch workflow when Shopify confirms tracking is disabled', function (): void {
    $product = mappingLaunchProduct(tracked: null, quantity: 5, onHand: null, mapped: false, handle: 'untracked-mapped');
    mappingApprove($product);
    $writes = 0;
    $activated = false;
    bindMappingLaunchClients($writes, $activated, tracked: false, liveOnHand: 0);

    $run = app(ProductLaunchService::class)->queue(
        collect([$product]),
        ['gid://shopify/Publication/1'],
        mappingLaunchActor()->id,
    );

    expect($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_LAUNCHED)
        ->and($run->items()->first()->inventory_tracking)->toBe('untracked')
        ->and($product->variants()->first()->inventory_tracked)->toBeFalse()
        ->and($writes)->toBe(0)
        ->and($product->fresh()->status)->toBe('active');
});

it('retrieves a missing inventory item id before launch', function (): void {
    $product = mappingLaunchProduct(tracked: true, quantity: 4, onHand: 4, mapped: false, handle: 'missing-item');
    Variant::withoutEvents(function () use ($product): void {
        $product->variants()->first()->forceFill([
            'shopify_id' => 'gid://shopify/ProductVariant/mapped',
            'shopify_inventory_item_id' => null,
            'inventory_tracked' => true,
        ])->save();
    });
    $product->forceFill(['has_errors' => false, 'error_fields' => []])->saveQuietly();
    mappingApprove($product->fresh());
    $writes = 0;
    $activated = false;
    bindMappingLaunchClients($writes, $activated, tracked: true, liveOnHand: 4);

    $run = app(ProductLaunchService::class)->queue(
        collect([$product->fresh()]),
        ['gid://shopify/Publication/1'],
        mappingLaunchActor()->id,
    );

    expect($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_LAUNCHED)
        ->and($product->variants()->first()->shopify_inventory_item_id)->toBe('gid://shopify/InventoryItem/mapped');
});

it('launches while a full catalogue import is processing', function (): void {
    Import::query()->create([
        'filename' => 'shopify-api',
        'mode' => 'overwrite',
        'status' => 'processing',
        'created_by' => User::factory()->create()->id,
        'is_current' => true,
        'is_valid' => true,
    ]);
    $product = mappingLaunchProduct(tracked: null, quantity: 3, onHand: null, mapped: false, handle: 'during-import');
    mappingApprove($product);
    $writes = 0;
    $activated = false;
    bindMappingLaunchClients($writes, $activated, tracked: true, liveOnHand: 3);

    $run = app(ProductLaunchService::class)->queue(
        collect([$product]),
        ['gid://shopify/Publication/1'],
        mappingLaunchActor()->id,
    );

    expect($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_LAUNCHED)
        ->and(Import::query()->where('is_current', true)->value('status'))->toBe('processing')
        ->and($product->fresh()->status)->toBe('active');
});

it('blocks launch when Shopify cannot be reached to verify the variant', function (): void {
    $product = mappingLaunchProduct(tracked: null, quantity: 5, onHand: null, mapped: false, handle: 'shopify-down');
    mappingApprove($product);
    $writes = 0;
    $activated = false;
    bindMappingLaunchClients($writes, $activated, tracked: true, liveOnHand: 5, mappingFailure: 'unreachable');

    $run = app(ProductLaunchService::class)->queue(
        collect([$product]),
        ['gid://shopify/Publication/1'],
        mappingLaunchActor()->id,
    );

    expect($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_BLOCKED)
        ->and($run->items()->first()->detail)->toContain('Shopify could not be reached')
        ->and($product->fresh()->status)->toBe('draft')
        ->and($activated)->toBeFalse();
});

it('blocks launch when the Shopify variant mapping is ambiguous', function (): void {
    $product = mappingLaunchProduct(tracked: null, quantity: 5, onHand: null, mapped: false, handle: 'ambiguous-map');
    mappingApprove($product);
    $writes = 0;
    $activated = false;
    bindMappingLaunchClients($writes, $activated, tracked: true, liveOnHand: 5, mappingFailure: 'ambiguous');

    $run = app(ProductLaunchService::class)->queue(
        collect([$product]),
        ['gid://shopify/Publication/1'],
        mappingLaunchActor()->id,
    );

    expect($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_BLOCKED)
        ->and($run->items()->first()->detail)->toContain('ambiguous')
        ->and($product->fresh()->status)->toBe('draft');
});

it('blocks launch when the Shopify variant SKU does not match', function (): void {
    $product = mappingLaunchProduct(tracked: null, quantity: 5, onHand: null, mapped: false, handle: 'wrong-sku');
    mappingApprove($product);
    $writes = 0;
    $activated = false;
    bindMappingLaunchClients($writes, $activated, tracked: true, liveOnHand: 5, mappingFailure: 'sku');

    $run = app(ProductLaunchService::class)->queue(
        collect([$product]),
        ['gid://shopify/Publication/1'],
        mappingLaunchActor()->id,
    );

    expect($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_BLOCKED)
        ->and($run->items()->first()->detail)->toContain('could not be identified')
        ->and($product->variants()->first()->inventory_tracked)->toBeNull()
        ->and($product->fresh()->status)->toBe('draft');
});

it('still blocks launch when CMS inventory does not match Shopify after mapping recovery', function (): void {
    $product = mappingLaunchProduct(tracked: null, quantity: 10, onHand: null, mapped: false, handle: 'stale-stock');
    mappingApprove($product);
    $writes = 0;
    $activated = false;
    bindMappingLaunchClients($writes, $activated, tracked: true, liveOnHand: 7, mappedOnHand: 10);

    $run = app(ProductLaunchService::class)->queue(
        collect([$product]),
        ['gid://shopify/Publication/1'],
        mappingLaunchActor()->id,
    );

    expect($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_BLOCKED)
        ->and($run->items()->first()->detail)->toContain('does not match Shopify')
        ->and($product->variants()->first()->inventory_tracked)->toBeTrue()
        ->and($writes)->toBe(0)
        ->and($product->fresh()->status)->toBe('draft');
});

function mappingApprovedDraft(): NewProductDraft
{
    $draft = NewProductDraft::create([
        'title' => 'Mapped Create Bracelet',
        'type' => 'Bracelets',
        'tags' => 'bracelet, all-products-collections, all-products, new-arrivals, new-in, newbies, exclude-from-the-sale',
        'status' => 'draft',
        'sku' => 'MAP-CREATE-1',
        'variant_price' => '180.00',
        'variant_compare_at_price' => '210.00',
        'variant_inventory_qty' => 15,
        'complementary_products' => 'gid://shopify/Product/301; gid://shopify/Product/302; gid://shopify/Product/303',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]);

    foreach ([User::factory()->create(), User::factory()->create()] as $user) {
        NewProductDraftApproval::create([
            'new_product_draft_id' => $draft->id,
            'user_id' => $user->id,
            'approval_version' => $draft->approval_version,
        ]);
    }

    return $draft;
}

function mappingCreatedShopifyProduct(NewProductDraft $draft): array
{
    return [
        'id' => 'gid://shopify/Product/8801',
        'handle' => 'mapped-create-bracelet',
        'status' => 'DRAFT',
        'metafield' => ['value' => (string) $draft->id],
        'creationKey' => ['value' => (string) $draft->shopify_creation_key],
        'variants' => [
            'nodes' => [[
                'id' => 'gid://shopify/ProductVariant/8801',
                'sku' => 'MAP-CREATE-1',
                'barcode' => 'MAP-CREATE-1',
                'price' => '180.00',
                'compareAtPrice' => '210.00',
                'inventoryItem' => [
                    'id' => 'gid://shopify/InventoryItem/8801',
                    'tracked' => true,
                    'sku' => 'MAP-CREATE-1',
                    'inventoryLevel' => [
                        'quantities' => [['name' => 'on_hand', 'quantity' => 0]],
                    ],
                ],
            ]],
        ],
    ];
}

function mappingCreateLookupResponse(string $query, array $variables, NewProductDraft $draft): mixed
{
    if (str_contains($query, 'metafieldDefinitions')) {
        return Http::response(['data' => ['metafieldDefinitions' => ['nodes' => [[
            'id' => 'gid://shopify/MetafieldDefinition/1',
            'type' => ['name' => 'id'],
        ]]]]]);
    }
    if (str_contains($query, 'productByIdentifier')) {
        return Http::response(['data' => ['productByIdentifier' => null]]);
    }
    if (str_contains($query, 'query VariantsBySku')) {
        return Http::response(['data' => ['productVariants' => ['nodes' => []]]]);
    }

    return null;
}

function mappingRemoteProduct(bool $tracked, int $onHand, string $sku = 'MAPPED'): array
{
    return [
        'id' => 'gid://shopify/Product/mapped-product',
        'variants' => [
            'nodes' => [[
                'id' => 'gid://shopify/ProductVariant/mapped',
                'sku' => $sku,
                'barcode' => $sku,
                'inventoryItem' => [
                    'id' => 'gid://shopify/InventoryItem/mapped',
                    'tracked' => $tracked,
                    'sku' => $sku,
                    'inventoryLevel' => [
                        'quantities' => [
                            ['name' => 'available', 'quantity' => $onHand],
                            ['name' => 'on_hand', 'quantity' => $onHand],
                            ['name' => 'committed', 'quantity' => 0],
                        ],
                    ],
                ],
            ]],
        ],
    ];
}

function mappingLaunchProduct(
    ?bool $tracked,
    int $quantity,
    ?int $onHand,
    bool $mapped,
    string $handle = 'mapped-product',
): Product {
    $user = User::factory()->create();
    $import = Import::query()->create([
        'filename' => $handle.'.csv',
        'mode' => 'append',
        'status' => 'ready',
        'created_by' => $user->id,
    ]);
    $product = Product::query()->create([
        'import_id' => $import->id,
        'shopify_id' => 'gid://shopify/Product/'.$handle,
        'handle' => $handle,
        'title' => 'Launch '.$handle,
        'status' => 'draft',
    ]);
    Variant::query()->create([
        'product_id' => $product->id,
        'shopify_id' => $mapped ? 'gid://shopify/ProductVariant/'.$handle : null,
        'shopify_inventory_item_id' => $mapped ? 'gid://shopify/InventoryItem/'.$handle : null,
        'sku' => strtoupper($handle),
        'inventory_tracked' => $tracked,
        'inventory_qty' => $quantity,
        'current_on_hand_quantity' => $onHand,
        'sync_state' => $mapped ? Variant::SYNC_STATE_SYNCED : Variant::SYNC_STATE_LOCAL_NEW,
    ]);
    $product->forceFill(['has_errors' => false, 'error_fields' => []])->saveQuietly();

    return $product->fresh() ?? $product;
}

function mappingApprove(Product $product): void
{
    foreach ([User::factory()->create(), User::factory()->create()] as $user) {
        Approval::query()->create([
            'product_id' => $product->id,
            'user_id' => $user->id,
            'approval_version' => $product->approval_version,
        ]);
    }
}

function mappingLaunchActor(): User
{
    Permission::findOrCreate('shopify.push_products', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('shopify.push_products');

    return $user;
}

function bindMappingLaunchClients(
    int &$writes,
    bool &$activated,
    bool $tracked,
    int $liveOnHand,
    ?int $mappedOnHand = null,
    ?string $mappingFailure = null,
): void {
    $inventory = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $inventory->shouldReceive('currentQuantities')->zeroOrMoreTimes()->andReturnUsing(
        function () use (&$writes, $liveOnHand): array {
            $onHand = $writes > 0 ? $liveOnHand : $liveOnHand;

            return ['location_id' => 'gid://shopify/Location/7', 'available' => $onHand, 'on_hand' => $onHand, 'committed' => 0];
        }
    );
    $inventory->shouldReceive('setOnHand')->zeroOrMoreTimes()->andReturnUsing(function () use (&$writes): array {
        $writes++;

        return ['createdAt' => now()->toIso8601String()];
    });

    $gateway = Mockery::mock(ShopifyGraphqlGateway::class);
    $gateway->shouldReceive('graphql')->zeroOrMoreTimes()->andReturnUsing(
        function (string $query, array $variables = []) use (&$activated, $tracked, $liveOnHand, $mappedOnHand, $mappingFailure): array {
            if (str_contains($query, 'ProductVariantMapping')) {
                if ($mappingFailure === 'unreachable') {
                    throw new RuntimeException('connection failed');
                }
                $productId = (string) ($variables['id'] ?? 'gid://shopify/Product/mapped-product');
                $sku = strtoupper(basename(str_replace('gid://shopify/Product/', '', $productId)));
                if ($mappingFailure === 'ambiguous') {
                    $product = mappingRemoteProduct($tracked, $mappedOnHand ?? $liveOnHand, $sku);
                    $product['id'] = $productId;
                    $product['variants']['nodes'][] = $product['variants']['nodes'][0];
                    $product['variants']['nodes'][1]['id'] = 'gid://shopify/ProductVariant/other';

                    return ['product' => $product];
                }
                if ($mappingFailure === 'sku') {
                    $product = mappingRemoteProduct($tracked, $mappedOnHand ?? $liveOnHand, 'OTHER-SKU');
                    $product['id'] = $productId;

                    return ['product' => $product];
                }
                $product = mappingRemoteProduct($tracked, $mappedOnHand ?? $liveOnHand, $sku);
                $product['id'] = $productId;

                return ['product' => $product];
            }
            if (str_contains($query, 'LaunchSalesChannels')) {
                return ['publications' => ['nodes' => [
                    ['id' => 'gid://shopify/Publication/1', 'name' => 'Online Store', 'catalog' => ['apps' => ['nodes' => [['title' => 'Online Store']]]]],
                ], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]];
            }
            if (str_contains($query, 'LaunchProductState')) {
                return ['product' => [
                    'status' => $activated ? 'ACTIVE' : 'DRAFT',
                    'resourcePublications' => ['nodes' => $activated ? [[
                        'isPublished' => true,
                        'publication' => ['id' => 'gid://shopify/Publication/1'],
                    ]] : []],
                ]];
            }
            if (str_contains($query, 'LaunchActivateProduct')) {
                $activated = true;

                return ['productUpdate' => ['product' => ['status' => 'ACTIVE'], 'userErrors' => []]];
            }
            if (str_contains($query, 'LaunchPublishProduct')) {
                return ['publishablePublish' => ['userErrors' => []]];
            }
            if (str_contains($query, 'LaunchConfirmPublication')) {
                return ['product' => ['status' => 'ACTIVE', 'publishedOnPublication' => true]];
            }

            throw new RuntimeException('Unexpected Shopify launch query.');
        }
    );

    app()->instance(ShopifyInventoryAdjustmentService::class, $inventory);
    app()->instance(ShopifyGraphqlGateway::class, $gateway);
}
