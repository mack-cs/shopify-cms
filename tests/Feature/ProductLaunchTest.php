<?php

use App\Contracts\ShopifyGraphqlGateway;
use App\Models\Approval;
use App\Models\Import;
use App\Models\ProcurementSupplierOrder;
use App\Models\ProcurementSupplierOrderLine;
use App\Models\ProcurementSupplierReceipt;
use App\Models\Product;
use App\Models\ProductLaunchItem;
use App\Models\ProductLaunchRun;
use App\Models\User;
use App\Models\Variant;
use App\Services\Shopify\ProductLaunchService;
use App\Services\Shopify\ShopifyInventoryAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'product_launch.enabled' => true,
        'queue.connections.product-launch.driver' => 'sync',
        'queue.connections.product-launch.after_commit' => false,
        'product_launch.publications' => ['gid://shopify/Publication/1'],
    ]);
});

it('does not launch a product when it is approved', function (): void {
    $product = launchProduct('draft', tracked: true);
    approveLaunchProduct($product);

    expect($product->fresh()->status)->toBe('draft')
        ->and(ProductLaunchRun::query()->count())->toBe(0)
        ->and($product->fresh()->isApprovedByTwo())->toBeTrue();
});

it('launches an approved tracked product and does not write inventory again on a repeat', function (): void {
    $product = launchProduct('draft', tracked: true, onHand: 5, quantity: 5);
    approveLaunchProduct($product);
    $writes = 0;
    $activated = false;
    bindLaunchClients($writes, $activated, liveOnHand: 5);

    $service = app(ProductLaunchService::class);
    $first = $service->queue(collect([$product]), ['gid://shopify/Publication/1'], launchActor()->id);
    $second = $service->queue(collect([$product->fresh()]), ['gid://shopify/Publication/1'], launchActor()->id);

    expect($first->fresh()->status)->toBe(ProductLaunchRun::STATUS_COMPLETED)
        ->and($first->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_LAUNCHED)
        ->and($first->items()->first()->status_confirmed_at)->not->toBeNull()
        ->and($second->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_SKIPPED)
        ->and($writes)->toBe(0)
        ->and($product->fresh()->status)->toBe('active')
        ->and($product->variants()->first()->current_on_hand_quantity)->toBe(5);
});

it('blocks products that fail validation and still launches the valid ones', function (): void {
    $ready = launchProduct('draft', tracked: true, onHand: 4, quantity: 4);
    $blocked = launchProduct('draft', tracked: true, onHand: 0, quantity: 4, handle: 'blocked-launch');
    approveLaunchProduct($ready);
    $writes = 0;
    $activated = false;
    bindLaunchClients($writes, $activated, liveOnHand: 4);

    $run = app(ProductLaunchService::class)->queue(
        collect([$ready, $blocked]),
        ['gid://shopify/Publication/1'],
        launchActor()->id,
    );

    expect($run->fresh()->status)->toBe(ProductLaunchRun::STATUS_COMPLETED_WITH_FAILURES)
        ->and($run->items()->where('product_id', $ready->id)->value('outcome'))->toBe(ProductLaunchItem::OUTCOME_LAUNCHED)
        ->and($run->items()->where('product_id', $blocked->id)->value('outcome'))->toBe(ProductLaunchItem::OUTCOME_BLOCKED)
        ->and($blocked->fresh()->status)->toBe('draft')
        ->and($writes)->toBe(0);
});

it('does not launch when CMS inventory is stale compared with Shopify', function (): void {
    $product = launchProduct('draft', tracked: true, onHand: 10, quantity: 10);
    approveLaunchProduct($product);
    $writes = 0;
    $activated = false;
    bindLaunchClients($writes, $activated, liveOnHand: 7);

    $run = app(ProductLaunchService::class)->queue(
        collect([$product]),
        ['gid://shopify/Publication/1'],
        launchActor()->id,
    );

    expect($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_BLOCKED)
        ->and($run->items()->first()->detail)->toContain('does not match Shopify')
        ->and($writes)->toBe(0)
        ->and($product->fresh()->status)->toBe('draft');
});

it('launches a stack without enabling inventory tracking or assigning a quantity', function (): void {
    $product = launchProduct('draft', tracked: false, stack: true);
    approveLaunchProduct($product);
    $writes = 0;
    $activated = false;
    bindLaunchClients($writes, $activated);

    $run = app(ProductLaunchService::class)->queue(
        collect([$product]),
        ['gid://shopify/Publication/1'],
        launchActor()->id,
    );

    expect($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_LAUNCHED)
        ->and($run->items()->first()->inventory_tracking)->toBe('untracked')
        ->and($run->items()->first()->proposed_inventory)->toBeNull()
        ->and($writes)->toBe(0)
        ->and($product->fresh()->status)->toBe('active')
        ->and($product->fresh()->is_bundle)->toBeTrue();
});

it('reports a failed launch when Shopify does not confirm publication', function (): void {
    Bus::fake();
    $product = launchProduct('draft', tracked: false);
    approveLaunchProduct($product);
    $writes = 0;
    $activated = false;
    bindLaunchClients($writes, $activated, publicationConfirmed: false);

    $run = app(ProductLaunchService::class)->queue(
        collect([$product]),
        ['gid://shopify/Publication/1'],
        launchActor()->id,
    );

    app(ProductLaunchService::class)->run($run);
    expect($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_FAILED)
        ->and($run->items()->first()->detail)->toContain('did not confirm')
        ->and($product->fresh()->status)->toBe('draft');
});

function launchActor(): User
{
    Permission::findOrCreate('shopify.push_products', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('shopify.push_products');

    return $user;
}

it('sends pending received stock to Shopify while launching a product that is not live yet', function (): void {
    $product = launchProduct('draft', tracked: true, onHand: 0, quantity: 50, handle: 'received-pending');
    approveLaunchProduct($product);
    $variant = $product->variants()->first();
    launchReceipt($variant, 12, 'pending');
    $writes = 0;
    $activated = false;
    $received = 0;
    bindLaunchClients($writes, $activated, liveOnHand: 0, received: $received);
    bindLaunchReceiptRefresh($product, $received);
    Permission::findOrCreate('inventory.update', 'web');
    $actor = launchActor();
    $actor->givePermissionTo('inventory.update');

    $run = app(ProductLaunchService::class)->queue(collect([$product]), ['gid://shopify/Publication/1'], $actor->id);

    expect($writes)->toBe(0)
        ->and($received)->toBe(12)
        ->and($activated)->toBeTrue()
        ->and($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_LAUNCHED)
        ->and($run->items()->first()->current_inventory)->toBe(12)
        ->and($run->items()->first()->detail)->toContain('Received stock was sent to Shopify')
        ->and(ProcurementSupplierReceipt::query()->value('status'))->toBe('succeeded')
        ->and($variant->fresh()->current_on_hand_quantity)->toBe(12)
        ->and($product->fresh()->status)->toBe('active');
});

it('blocks launch when a received Shopify receipt is unfinished', function (string $status): void {
    $product = launchProduct('draft', tracked: true, onHand: 0, quantity: 50, handle: 'received-'.$status);
    approveLaunchProduct($product);
    launchReceipt($product->variants()->first(), 12, $status);
    $writes = 0;
    $activated = false;
    bindLaunchClients($writes, $activated, liveOnHand: 0);

    $run = app(ProductLaunchService::class)->queue(collect([$product]), ['gid://shopify/Publication/1'], launchActor()->id);

    expect($writes)->toBe(0)
        ->and($activated)->toBeFalse()
        ->and($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_BLOCKED)
        ->and($run->items()->first()->detail)->toContain('unfinished Shopify receipt')
        ->and($product->fresh()->status)->toBe('draft');
})->with(['processing', 'manual_review']);

it('launches after received stock is confirmed in Shopify', function (): void {
    $product = launchProduct('draft', tracked: true, onHand: 12, quantity: 50, handle: 'received-confirmed');
    approveLaunchProduct($product);
    launchReceipt($product->variants()->first(), 12, 'succeeded');
    $writes = 0;
    $activated = false;
    bindLaunchClients($writes, $activated, liveOnHand: 12);

    $run = app(ProductLaunchService::class)->queue(collect([$product]), ['gid://shopify/Publication/1'], launchActor()->id);

    expect($writes)->toBe(0)
        ->and($activated)->toBeTrue()
        ->and($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_LAUNCHED)
        ->and($run->items()->first()->current_inventory)->toBe(12)
        ->and($run->items()->first()->proposed_inventory)->toBeNull()
        ->and($product->fresh()->status)->toBe('active');
});

it('does not use the CMS available quantity as launch stock', function () {
    $product = launchProduct('draft', tracked: true, onHand: 0, quantity: 50);
    approveLaunchProduct($product);
    $writes = 0;
    $activated = false;
    bindLaunchClients($writes, $activated, liveOnHand: 0);
    $run = app(ProductLaunchService::class)->queue(collect([$product]), ['gid://shopify/Publication/1'], launchActor()->id);
    expect($writes)->toBe(0)
        ->and($activated)->toBeTrue()
        ->and($run->items()->first()->outcome)->toBe(ProductLaunchItem::OUTCOME_LAUNCHED)
        ->and($run->items()->first()->proposed_inventory)->toBeNull()
        ->and($run->items()->first()->current_inventory)->toBe(0)
        ->and($run->items()->first()->detail)->toContain('procurement')
        ->and($product->fresh()->status)->toBe('active');
});

it('publishes one launch to every selected sales channel', function (): void {
    $product = launchProduct('draft', tracked: true, onHand: 5, quantity: 5, handle: 'all-channels');
    approveLaunchProduct($product);
    $writes = 0;
    $activated = false;
    $published = [];
    bindLaunchClients($writes, $activated, liveOnHand: 5, published: $published);

    $channels = [
        'gid://shopify/Publication/1',
        'gid://shopify/Publication/2',
        'gid://shopify/Publication/3',
        'gid://shopify/Publication/4',
    ];
    $run = app(ProductLaunchService::class)->queue(collect([$product]), $channels, launchActor()->id);

    expect($run->fresh()->status)->toBe(ProductLaunchRun::STATUS_COMPLETED)
        ->and($published)->toBe($channels)
        ->and($run->items()->first()->confirmed_publication_ids)->toBe($channels);
});

it('checks the launch kill switch when queued work executes', function () {
    Bus::fake();
    $product = launchProduct('draft', tracked: false);
    $service = app(ProductLaunchService::class);
    $run = $service->queue(collect([$product]), ['gid://shopify/Publication/1'], launchActor()->id);
    config(['product_launch.enabled' => false]);
    expect(fn () => $service->run($run))->toThrow(RuntimeException::class, 'disabled');
});

function launchProduct(
    string $status,
    bool $tracked,
    int $onHand = 0,
    ?int $quantity = 0,
    string $handle = 'launch-product',
    bool $stack = false,
): Product {
    $user = User::factory()->create();
    $import = Import::query()->create([
        'filename' => $handle.'.csv', 'mode' => 'append', 'status' => 'ready', 'created_by' => $user->id,
    ]);
    $product = Product::query()->create([
        'import_id' => $import->id,
        'shopify_id' => 'gid://shopify/Product/'.$handle,
        'handle' => $handle,
        'title' => 'Launch '.$handle,
        'status' => $status,
        'is_bundle' => $stack,
        'tags' => $stack ? 'bundles' : null,
    ]);
    Variant::query()->create([
        'product_id' => $product->id,
        'shopify_id' => 'gid://shopify/ProductVariant/'.$handle,
        'shopify_inventory_item_id' => 'gid://shopify/InventoryItem/'.$handle,
        'sku' => strtoupper($handle),
        'inventory_tracked' => $tracked,
        'inventory_qty' => $quantity,
        'current_on_hand_quantity' => $onHand,
        'sync_state' => Variant::SYNC_STATE_SYNCED,
    ]);
    $product->forceFill(['has_errors' => false, 'error_fields' => []])->saveQuietly();

    return $product->fresh() ?? $product;
}

function launchReceipt(Variant $variant, int $quantity, string $status): void
{
    $order = ProcurementSupplierOrder::query()->create([
        'uuid' => (string) Str::uuid(),
        'order_number' => 'LA-'.$variant->id.'-'.$status,
        'source' => 'cms',
    ]);
    $line = ProcurementSupplierOrderLine::query()->create([
        'supplier_order_id' => $order->id,
        'variant_id' => $variant->id,
        'sku' => strtoupper((string) $variant->sku),
        'quantity_ordered' => $quantity,
        'status' => 'open',
        'source' => 'cms',
    ]);
    ProcurementSupplierReceipt::query()->create([
        'uuid' => (string) Str::uuid(),
        'supplier_order_line_id' => $line->id,
        'quantity_received' => $quantity,
        'idempotency_key' => (string) Str::uuid(),
        'shopify_reference_uri' => 'logistics://shopify-editor/procurement-receipt/'.Str::uuid(),
        'status' => $status,
    ]);
}

function approveLaunchProduct(Product $product): void
{
    foreach ([User::factory()->create(), User::factory()->create()] as $user) {
        Approval::query()->create([
            'product_id' => $product->id,
            'user_id' => $user->id,
            'approval_version' => $product->approval_version,
        ]);
    }
}

function bindLaunchClients(int &$writes, bool &$activated, int $liveOnHand = 0, bool $publicationConfirmed = true, ?array &$published = null, ?int &$received = null): void
{
    $received ??= 0;
    $inventory = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $inventory->shouldReceive('currentQuantities')->zeroOrMoreTimes()->andReturnUsing(
        function () use (&$writes, &$received, $liveOnHand): array {
            $onHand = $writes > 0 ? 5 : $liveOnHand + $received;

            return ['location_id' => 'gid://shopify/Location/1', 'available' => $onHand, 'on_hand' => $onHand, 'committed' => 0];
        }
    );
    $inventory->shouldReceive('setOnHand')->zeroOrMoreTimes()->andReturnUsing(function () use (&$writes): array {
        $writes++;

        return ['createdAt' => now()->toIso8601String()];
    });
    $inventory->shouldReceive('resolveLocationId')->zeroOrMoreTimes()->andReturn('gid://shopify/Location/1');
    $inventory->shouldReceive('increaseAvailable')->zeroOrMoreTimes()->andReturnUsing(
        function ($variant, int $quantity) use (&$received): void {
            $received += $quantity;
        }
    );
    $gateway = Mockery::mock(ShopifyGraphqlGateway::class);
    $gateway->shouldReceive('graphql')->zeroOrMoreTimes()->andReturnUsing(
        function (string $query, array $variables = []) use (&$activated, $publicationConfirmed, &$published): array {
            if (str_contains($query, 'LaunchSalesChannels')) {
                return ['publications' => ['nodes' => [
                    ['id' => 'gid://shopify/Publication/1', 'name' => 'Online Store', 'catalog' => ['apps' => ['nodes' => [['title' => 'Online Store']]]]],
                    ['id' => 'gid://shopify/Publication/2', 'name' => 'Point of Sale', 'catalog' => ['apps' => ['nodes' => [['title' => 'Point of Sale']]]]],
                    ['id' => 'gid://shopify/Publication/3', 'name' => 'Facebook & Instagram', 'catalog' => ['apps' => ['nodes' => [['title' => 'Facebook & Instagram']]]]],
                    ['id' => 'gid://shopify/Publication/4', 'name' => 'Google & YouTube', 'catalog' => ['apps' => ['nodes' => [['title' => 'Google & YouTube']]]]],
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
                if (is_array($published)) {
                    $published = array_column((array) ($variables['input'] ?? []), 'publicationId');
                }

                return ['publishablePublish' => ['userErrors' => []]];
            }
            if (str_contains($query, 'LaunchConfirmPublication')) {
                return ['product' => ['status' => 'ACTIVE', 'publishedOnPublication' => $publicationConfirmed]];
            }

            throw new RuntimeException('Unexpected Shopify launch query.');
        }
    );
    app()->instance(ShopifyInventoryAdjustmentService::class, $inventory);
    app()->instance(ShopifyGraphqlGateway::class, $gateway);
}

function bindLaunchReceiptRefresh(Product $product, int &$received): void
{
    config([
        'services.shopify.shop' => 'test-shop.myshopify.com',
        'services.shopify.admin_access_token' => 'test-token',
        'services.shopify.api_version' => '2026-01',
        'services.shopify.inventory_location_id' => 'gid://shopify/Location/1',
        'google_sheets.enabled' => false,
        'google_sheets.incoming_stock_tracker_enabled' => false,
    ]);
    $variant = $product->variants()->first();
    Http::fake(function ($request) use ($product, $variant, &$received) {
        $query = (string) ($request->data()['query'] ?? '');
        if (! str_contains($query, 'query ProductInventoryById')) {
            throw new RuntimeException('Unexpected Shopify refresh query.');
        }

        return Http::response(['data' => ['product' => [
            'id' => $product->shopify_id,
            'status' => 'DRAFT',
            'createdAt' => '2026-01-01T00:00:00Z',
            'variants' => ['nodes' => [[
                'id' => $variant->shopify_id,
                'sku' => $variant->sku,
                'availableForSale' => true,
                'price' => '100.00',
                'compareAtPrice' => null,
                'inventoryQuantity' => $received,
                'inventoryPolicy' => 'deny',
                'inventoryItem' => [
                    'id' => $variant->shopify_inventory_item_id,
                    'tracked' => true,
                    'inventoryLevels' => ['nodes' => [[
                        'location' => ['id' => 'gid://shopify/Location/1'],
                        'quantities' => [
                            ['name' => 'available', 'quantity' => $received],
                            ['name' => 'committed', 'quantity' => 0],
                            ['name' => 'on_hand', 'quantity' => $received],
                        ],
                    ]]],
                ],
            ]]],
        ]]]);
    });
}
