<?php

use App\Jobs\ProcessSupplierReceiptJob;
use App\Jobs\SyncNextEtaDateMetafieldJob;
use App\Models\Import;
use App\Models\NewProductDraft;
use App\Models\ProcurementSupplierOrder;
use App\Models\ProcurementSupplierOrderLine;
use App\Models\ProcurementSupplierReceipt;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\GoogleSheets\ProcurementSheetSyncService;
use App\Services\Procurement\NextEtaDateCalculator;
use App\Services\Procurement\NextEtaDateMutationAuthorization;
use App\Services\Procurement\NextEtaDateSyncService;
use App\Services\Procurement\SupplierOrderCsvService;
use App\Services\Procurement\SupplierOrderReportingReconciliationService;
use App\Services\Procurement\SupplierOrderService;
use App\Services\Procurement\SupplierOrderSummaryService;
use App\Services\Procurement\SupplierReceiptService;
use App\Services\ProductInventorySyncService;
use App\Services\ProductShopifyUpdater;
use App\Services\Shopify\ShopifyInventoryAdjustmentService;
use App\Services\ShopifyApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

require_once __DIR__.'/../Support/InventoryAuthorizationFixture.php';

beforeEach(function (): void {
    config([
        'services.shopify.shop' => 'example.myshopify.com',
        'services.shopify.admin_access_token' => 'fake-shopify-token',
        'services.shopify.inventory_location_id' => 'gid://shopify/Location/6001',
        'procurement.next_eta_sync_enabled' => false,
        'procurement.queue_connection' => 'sync',
        'procurement.queue' => 'procurement',
        'google_sheets.enabled' => false,
        'google_sheets.incoming_stock_tracker_enabled' => false,
        'engraved_beads.enabled' => true,
        'engraved_beads.inventory_writes_enabled' => false,
        'engraved_beads.store_contract_verified' => false,
    ]);
});

it('follows the procurement ETA sequence through to Shopify', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $variant = etaProduct('ETA-SEQ');
    $mutations = [];
    fakeNextEtaShopify($mutations);

    $orders = app(SupplierOrderService::class);
    $orders->createForVariant($variant, 'PO-001', 20, '2026-12-16');
    expect(etaDate($variant))->toBe('2026-12-16')
        ->and($mutations)->toHaveCount(1)
        ->and($mutations[0]['op'])->toBe('set')
        ->and($mutations[0]['value'])->toBe('2026-12-16')
        ->and($mutations[0]['namespace'])->toBe('custom')
        ->and($mutations[0]['key'])->toBe('next_eta_date')
        ->and($mutations[0]['type'])->toBe('date');

    $orders->createForVariant($variant, 'PO-002', 30, '2027-01-10');
    expect(etaDate($variant))->toBe('2026-12-16')->and($mutations)->toHaveCount(1);

    etaSucceedReceipt($variant, 'PO-001', 10);
    app(SupplierOrderSummaryService::class)->refreshVariant($variant->fresh(['product']));
    expect(etaDate($variant))->toBe('2026-12-16')->and($mutations)->toHaveCount(1);

    etaSucceedReceipt($variant, 'PO-001', 10);
    ProcurementSupplierOrderLine::query()->where('sku', 'ETA-SEQ')->whereHas('order', fn ($query) => $query->where('order_number', 'PO-001'))
        ->update(['status' => 'completed', 'completed_at' => now()]);
    app(SupplierOrderSummaryService::class)->refreshVariant($variant->fresh(['product']));
    expect(etaDate($variant))->toBe('2027-01-10')
        ->and($mutations)->toHaveCount(2)
        ->and($mutations[1]['value'])->toBe('2027-01-10');

    etaSucceedReceipt($variant, 'PO-002', 30);
    ProcurementSupplierOrderLine::query()->where('sku', 'ETA-SEQ')->whereHas('order', fn ($query) => $query->where('order_number', 'PO-002'))
        ->update(['status' => 'completed', 'completed_at' => now()]);
    app(SupplierOrderSummaryService::class)->refreshVariant($variant->fresh(['product']));
    expect(etaDate($variant))->toBeNull()
        ->and($mutations)->toHaveCount(3)
        ->and($mutations[2]['op'])->toBe('delete')
        ->and($mutations[2])->not->toHaveKey('value');

    $orders->createForVariant($variant, 'PO-003', 15, '2027-02-05');
    expect(etaDate($variant))->toBe('2027-02-05')->and($mutations[3]['value'])->toBe('2027-02-05');

    $february = ProcurementSupplierOrderLine::query()->where('sku', 'ETA-SEQ')->where('status', 'open')->firstOrFail();
    $february->update(['status' => 'cancelled', 'cancelled_at' => now(), 'updated_by' => null]);
    app(SupplierOrderSummaryService::class)->refreshVariant($variant->fresh(['product']));
    expect(etaDate($variant))->toBeNull()
        ->and($mutations)->toHaveCount(5)
        ->and($mutations[4]['op'])->toBe('delete')
        ->and($variant->product->fresh()->approval_version)->toBe(1)
        ->and($variant->fresh()->current_inventory_quantity)->toBe(0);
});

it('keeps an overdue ETA and ignores blank, pending, and manual-review quantities', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $variant = etaProduct('ETA-OVERDUE');
    $mutations = [];
    fakeNextEtaShopify($mutations);
    $orders = app(SupplierOrderService::class);
    $overdue = $orders->createForVariant($variant, 'PO-OLD', 5, '2020-01-01');
    $orders->createForVariant($variant, 'PO-LATER', 5, '2027-06-01');
    $blank = $orders->createForVariant($variant, 'PO-BLANK', 5, '2027-03-01');
    $orders->amendLine($blank, ['eta_date' => null], null, 'Supplier removed the date');
    etaReceipt($overdue, 5, 'pending');
    etaReceipt($overdue->fresh(), 5, 'manual_review');
    app(SupplierOrderSummaryService::class)->refreshVariant($variant->fresh(['product']));

    expect(etaDate($variant))->toBe('2020-01-01')
        ->and(collect($mutations)->where('op', 'set')->pluck('value')->unique()->values()->all())
        ->toBe(['2020-01-01']);
});

it('uses the earliest ETA across active variants and ignores a deleted variant', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $first = etaProduct('ETA-SIZE-A');
    $second = Variant::withoutEvents(fn (): Variant => Variant::query()->create([
        'product_id' => $first->product_id,
        'shopify_id' => 'gid://shopify/ProductVariant/ETA-SIZE-B',
        'sku' => 'ETA-SIZE-B',
        'sync_state' => Variant::SYNC_STATE_SYNCED,
        'inventory_tracked' => true,
        'current_inventory_quantity' => 0,
        'price' => 100,
    ]));
    $deleted = Variant::withoutEvents(fn (): Variant => Variant::query()->create([
        'product_id' => $first->product_id,
        'shopify_id' => 'gid://shopify/ProductVariant/ETA-SIZE-GONE',
        'sku' => 'ETA-SIZE-GONE',
        'sync_state' => Variant::SYNC_STATE_LOCAL_DELETED,
        'inventory_tracked' => true,
        'price' => 100,
    ]));
    $mutations = [];
    fakeNextEtaShopify($mutations);
    $orders = app(SupplierOrderService::class);
    $orders->createForVariant($second, 'PO-B', 4, '2027-04-01');
    $orders->createForVariant($first, 'PO-A', 4, '2027-02-01');
    $line = ProcurementSupplierOrderLine::query()->create([
        'supplier_order_id' => ProcurementSupplierOrder::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_number' => 'PO-GONE',
        ])->id,
        'variant_id' => $deleted->id,
        'sku' => 'ETA-SIZE-GONE',
        'quantity_ordered' => 9,
        'eta_date' => '2026-01-01',
        'status' => 'open',
    ]);
    expect($line->exists)->toBeTrue();
    app(SupplierOrderSummaryService::class)->refreshVariant($first->fresh(['product']));

    expect(app(NextEtaDateCalculator::class)->forProduct($first->product->fresh()))->toBe('2027-02-01')
        ->and(etaDate($first))->toBe('2027-02-01');
});

it('moves the date when the ordered quantity is amended down to the received quantity', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $variant = etaProduct('ETA-AMEND');
    $mutations = [];
    fakeNextEtaShopify($mutations);
    $orders = app(SupplierOrderService::class);
    $first = $orders->createForVariant($variant, 'PO-A', 20, '2026-12-16');
    $orders->createForVariant($variant, 'PO-B', 10, '2027-01-10');
    etaReceipt($first, 10, 'succeeded');
    $orders->amendLine($first->fresh(), ['quantity_ordered' => 10], null, 'Supplier short-shipped the balance');

    expect(etaDate($variant))->toBe('2027-01-10')
        ->and(collect($mutations)->last()['value'])->toBe('2027-01-10');
});

it('updates Shopify when an ETA is amended', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $variant = etaProduct('ETA-DATE');
    $mutations = [];
    fakeNextEtaShopify($mutations);
    $line = app(SupplierOrderService::class)->createForVariant($variant, 'PO-A', 5, '2026-12-16');
    app(SupplierOrderService::class)->amendLine($line, ['eta_date' => '2027-03-01'], null, 'Vessel delayed');

    expect(etaDate($variant))->toBe('2027-03-01')
        ->and(collect($mutations)->pluck('value')->all())->toBe(['2026-12-16', '2027-03-01']);
});

it('does not call Shopify again when the calculated date is unchanged', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $variant = etaProduct('ETA-NOOP');
    $mutations = [];
    fakeNextEtaShopify($mutations);
    app(SupplierOrderService::class)->createForVariant($variant, 'PO-A', 5, '2026-12-16');
    expect($mutations)->toHaveCount(1);

    app(NextEtaDateSyncService::class)->refreshProduct($variant->product->fresh());
    expect($mutations)->toHaveCount(1)
        ->and($variant->product->fresh()->next_eta_date_sync_status)->toBe('synced');
});

it('stores the calculated date locally while Shopify sync is disabled', function (): void {
    Http::fake(fn () => throw new RuntimeException('Shopify must not be called while next ETA sync is disabled.'));
    $variant = etaProduct('ETA-OFF');
    app(SupplierOrderService::class)->createForVariant($variant, 'PO-A', 5, '16/12/2026');

    $product = $variant->product->fresh();
    expect(etaDate($variant))->toBe('2026-12-16')
        ->and($product->next_eta_date_sync_status)->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(0);

    $this->artisan('procurement:reconcile-next-eta-date', ['--execute' => true])
        ->expectsOutputToContain('disabled')
        ->assertFailed();
});

it('does not sync an order that rolls back', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $variant = etaProduct('ETA-ROLLBACK');
    $mutations = [];
    fakeNextEtaShopify($mutations);

    try {
        DB::transaction(function () use ($variant): void {
            app(SupplierOrderService::class)->createForVariant($variant, 'PO-ROLLBACK', 5, '2026-12-16');
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('rollback');
    }

    expect(ProcurementSupplierOrderLine::query()->count())->toBe(0)
        ->and(etaDate($variant))->toBeNull()
        ->and($mutations)->toBe([]);
});

it('syncs a procurement file import and a draft once it is linked to a variant', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    etaProduct('ETA-CSV');
    $mutations = [];
    fakeNextEtaShopify($mutations);
    $path = tempnam(sys_get_temp_dir(), 'eta-csv-');
    file_put_contents($path, "SKU,Order ID,Quantity Ordered,ETA\nETA-CSV,PO-CSV,12,16/12/2026\n");
    $csv = app(SupplierOrderCsvService::class);
    $preview = $csv->preview($path, 'order');
    $csv->confirm($preview->uuid);
    @unlink($path);

    expect($preview->valid_count)->toBe(1)
        ->and(etaDate(Variant::query()->where('sku', 'ETA-CSV')->firstOrFail()))->toBe('2026-12-16')
        ->and($mutations[0]['value'])->toBe('2026-12-16');

    $draft = NewProductDraft::query()->create([
        'title' => 'Coming soon',
        'sku' => 'ETA-DRAFT',
        'handle' => 'eta-draft',
        'status' => 'draft',
    ]);
    app(SupplierOrderService::class)->createForDraft($draft, 'PO-DRAFT', 6, '2027-01-10');
    expect($mutations)->toHaveCount(1);

    $linked = etaProduct('ETA-DRAFT');
    app(SupplierOrderService::class)->linkOpenLinesToMatchingVariant('ETA-DRAFT');
    expect(etaDate($linked))->toBe('2027-01-10')
        ->and(collect($mutations)->last()['value'])->toBe('2027-01-10');
});

it('clears the date when reconciliation marks a fully received line completed', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $variant = etaProduct('ETA-RECON');
    $mutations = [];
    fakeNextEtaShopify($mutations);
    $line = app(SupplierOrderService::class)->createForVariant($variant, 'PO-RECON', 4, '2026-12-16');
    etaReceipt($line, 4, 'succeeded');
    $line->update(['status' => 'open', 'completed_at' => null]);

    app(SupplierOrderReportingReconciliationService::class)->reconcile();

    expect($line->fresh()->status)->toBe('completed')
        ->and(etaDate($variant))->toBeNull()
        ->and(collect($mutations)->last()['op'])->toBe('delete');
});

it('leaves stack and multi-bead products unchanged and still syncs a tracked one-bead source', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $component = etaProduct('ETA-COMPONENT');
    $stack = etaProduct('ETA-STACK', ['is_bundle' => true, 'tags' => 'stack']);
    $multi = etaProduct('ETA-MULTI', ['tags' => '2-engraved-beads']);
    $source = etaProduct('ETA-SOURCE', ['tags' => '1-engraved-beads']);
    $mutations = [];
    fakeNextEtaShopify($mutations);

    app(SupplierOrderService::class)->createForVariant($component, 'PO-COMP', 3, '2026-12-16');
    ProcurementSupplierOrderLine::query()->create([
        'supplier_order_id' => ProcurementSupplierOrder::query()->where('order_number', 'PO-COMP')->value('id'),
        'variant_id' => $multi->id,
        'sku' => 'ETA-MULTI',
        'quantity_ordered' => 2,
        'eta_date' => '2026-01-01',
        'status' => 'open',
    ]);
    ProcurementSupplierOrderLine::query()->create([
        'supplier_order_id' => ProcurementSupplierOrder::query()->where('order_number', 'PO-COMP')->value('id'),
        'variant_id' => $source->id,
        'sku' => 'ETA-SOURCE',
        'quantity_ordered' => 7,
        'eta_date' => '2026-12-20',
        'status' => 'open',
    ]);

    app(NextEtaDateSyncService::class)->refreshFromVariant($stack->fresh(['product']));
    app(NextEtaDateSyncService::class)->refreshFromVariant($multi->fresh(['product']));
    app(NextEtaDateSyncService::class)->refreshFromVariant($source->fresh(['product']));

    expect(etaDate($component))->toBe('2026-12-16')
        ->and($stack->product->fresh()->next_eta_date)->toBeNull()
        ->and($multi->product->fresh()->next_eta_date)->toBeNull()
        ->and(etaDate($source))->toBe('2026-12-20')
        ->and(collect($mutations)->pluck('ownerId')->unique()->all())
        ->toBe([$component->product->shopify_id, $source->product->shopify_id])
        ->and(app(NextEtaDateSyncService::class)->isDeferredDerivedProduct($stack->product))->toBeTrue()
        ->and(app(NextEtaDateSyncService::class)->isDeferredDerivedProduct($multi->product))->toBeTrue()
        ->and(app(NextEtaDateSyncService::class)->isDeferredDerivedProduct($source->product))->toBeFalse();
});

it('permits only the next ETA metafield on a tracked one-bead source', function (): void {
    $variant = etaProduct('ETA-BEAD', [
        'tags' => '1-engraved-beads',
        'shopify_id' => 'gid://shopify/Product/910016',
    ]);
    $mutations = [];
    fakeNextEtaShopify($mutations);

    app(ProductShopifyUpdater::class)->setNextEtaDateMetafield($variant->product, '2026-12-16');
    expect($mutations)->toHaveCount(1)
        ->and($mutations[0]['key'])->toBe('next_eta_date');

    expect(fn () => app(ShopifyApiClient::class)->graphql(
        'mutation MetafieldsSet($metafields: [MetafieldsSetInput!]!) { metafieldsSet(metafields: $metafields) { userErrors { message } } }',
        ['metafields' => [[
            'ownerId' => $variant->product->shopify_id,
            'namespace' => 'custom',
            'key' => 'mark_for_archive',
            'type' => 'boolean',
            'value' => 'true',
        ]]],
    ))->toThrow(RuntimeException::class, 'Engraved bead Shopify mutations are disabled');

    $authorization = app(NextEtaDateMutationAuthorization::class);
    $allowed = $authorization->run($variant->product->shopify_id, fn (): bool => $authorization->permits(
        'mutation MetafieldsDelete($metafields: [MetafieldIdentifierInput!]!) { metafieldsDelete(metafields: $metafields) { userErrors { message } } }',
        ['metafields' => [[
            'ownerId' => $variant->product->shopify_id,
            'namespace' => 'custom',
            'key' => 'next_eta_date',
        ]]],
    ));
    expect($allowed)->toBeTrue()
        ->and($authorization->permits(
            'mutation MetafieldsSet($metafields: [MetafieldsSetInput!]!) { metafieldsSet(metafields: $metafields) { userErrors { message } } }',
            ['metafields' => [[
                'ownerId' => $variant->product->shopify_id,
                'namespace' => 'custom',
                'key' => 'next_eta_date',
                'type' => 'date',
                'value' => '',
            ]]],
        ))->toBeFalse();
});

it('records a failed sync and retries it without changing the receipt', function (): void {
    $variant = etaProduct('ETA-FAIL');
    app(SupplierOrderService::class)->createForVariant($variant, 'PO-FAIL', 4, '2026-12-16');
    config(['procurement.next_eta_sync_enabled' => true]);
    $actor = inventoryAuthorizedUser();
    $line = ProcurementSupplierOrderLine::query()->firstOrFail();
    $receipt = app(SupplierReceiptService::class)->create($line, 4, 'eta-fail-receipt', $actor->id, dispatch: false);
    app(SupplierReceiptService::class)->authorizePush($receipt, $actor->id, dispatch: false);

    $failDelete = true;
    $remote = '2026-12-16';
    Http::fake(function (Request $request) use ($variant, &$failDelete, &$remote) {
        $query = (string) ($request->data()['query'] ?? '');
        $variables = (array) ($request->data()['variables'] ?? []);
        if (str_contains($query, 'inventoryAdjustQuantities')) {
            return Http::response(['data' => ['inventoryAdjustQuantities' => [
                'inventoryAdjustmentGroup' => ['createdAt' => now()->toISOString()],
                'userErrors' => [],
            ]]]);
        }
        if (str_contains($query, 'mutation MetafieldsDelete') || str_contains($query, 'mutation MetafieldsSet')) {
            if ($failDelete) {
                return Http::response(['data' => ['metafieldsDelete' => [
                    'deletedMetafields' => [],
                    'userErrors' => [['field' => ['metafields', '0'], 'message' => 'Definition missing']],
                ]]]);
            }
            $remote = null;

            return Http::response(['data' => ['metafieldsDelete' => [
                'deletedMetafields' => [[
                    'ownerId' => $variables['metafields'][0]['ownerId'] ?? $variant->product->shopify_id,
                    'namespace' => 'custom',
                    'key' => 'next_eta_date',
                ]],
                'userErrors' => [],
            ]]]);
        }
        if (str_contains($query, 'ReadNextEtaDate')) {
            return Http::response(['data' => ['product' => [
                'id' => $variables['id'] ?? $variant->product->shopify_id,
                'nextEtaDate' => $remote === null ? null : ['value' => $remote, 'type' => 'date'],
            ]]]);
        }

        return Http::response(['data' => ['product' => [
            'id' => $variant->product->shopify_id,
            'status' => 'ACTIVE',
            'variants' => ['nodes' => [[
                'id' => $variant->shopify_id,
                'sku' => $variant->sku,
                'inventoryQuantity' => 9,
                'inventoryItem' => [
                    'id' => $variant->shopify_inventory_item_id,
                    'tracked' => true,
                    'inventoryLevels' => ['nodes' => [[
                        'location' => ['id' => 'gid://shopify/Location/6001'],
                        'quantities' => [
                            ['name' => 'available', 'quantity' => 9],
                            ['name' => 'on_hand', 'quantity' => 9],
                        ],
                    ]]],
                ],
            ]]],
        ]]]);
    });

    (new ProcessSupplierReceiptJob($receipt->id))->handle(
        app(ShopifyInventoryAdjustmentService::class),
        app(ProductInventorySyncService::class),
        app(SupplierOrderSummaryService::class),
        app(ProcurementSheetSyncService::class),
    );

    $freshReceipt = $receipt->fresh();
    expect($freshReceipt->status)->toBe('succeeded')
        ->and($freshReceipt->post_process_status)->toBe('completed')
        ->and($line->fresh()->status)->toBe('completed')
        ->and(etaDate($variant))->toBeNull()
        ->and($variant->product->fresh()->next_eta_date_sync_status)->toBe('failed')
        ->and($variant->product->fresh()->next_eta_date_sync_error)->toContain('Definition missing');

    $failDelete = false;
    $retried = app(NextEtaDateSyncService::class)->syncProduct(
        $variant->product->fresh(),
        (int) $variant->product->fresh()->next_eta_date_desired_version,
        force: true,
    );
    expect($retried['error'])->toBeNull()
        ->and($retried['status'])->toBe('synced')
        ->and($retried['operation'])->toBe('delete')
        ->and($freshReceipt->fresh()->status)->toBe('succeeded')
        ->and($variant->product->fresh()->next_eta_date_sync_status)->toBe('synced');
});

it('ignores a stale job after a newer ETA has been calculated', function (): void {
    config(['procurement.next_eta_sync_enabled' => true, 'procurement.queue_connection' => 'database']);
    $variant = etaProduct('ETA-STALE');
    app(SupplierOrderService::class)->createForVariant($variant, 'PO-A', 5, '2026-12-16');
    $oldVersion = (int) $variant->product->fresh()->next_eta_date_desired_version;
    app(SupplierOrderService::class)->amendLine(
        ProcurementSupplierOrderLine::query()->firstOrFail(),
        ['eta_date' => '2027-05-01'],
        null,
        'Delayed',
    );
    $newVersion = (int) $variant->product->fresh()->next_eta_date_desired_version;
    expect($newVersion)->toBeGreaterThan($oldVersion);

    $mutations = [];
    fakeNextEtaShopify($mutations);
    $stale = (new SyncNextEtaDateMetafieldJob((int) $variant->product_id, $oldVersion))
        ->handle(app(NextEtaDateSyncService::class));
    expect($stale)->toBeNull()->and($mutations)->toBe([]);

    (new SyncNextEtaDateMetafieldJob((int) $variant->product_id, $newVersion))
        ->handle(app(NextEtaDateSyncService::class));
    expect($mutations)->toHaveCount(1)
        ->and($mutations[0]['value'])->toBe('2027-05-01')
        ->and($variant->product->fresh()->next_eta_date_sync_status)->toBe('synced');
});

it('does not call Shopify for a product with no Shopify id', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $variant = etaProduct('ETA-LOCAL', ['shopify_id' => null]);
    Http::fake(fn () => throw new RuntimeException('Shopify must not be called for an unmapped product.'));

    $result = app(NextEtaDateSyncService::class)->refreshFromVariant($variant->fresh(['product']));
    ProcurementSupplierOrderLine::query()->create([
        'supplier_order_id' => ProcurementSupplierOrder::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_number' => 'PO-LOCAL',
        ])->id,
        'variant_id' => $variant->id,
        'sku' => 'ETA-LOCAL',
        'quantity_ordered' => 2,
        'eta_date' => '2026-12-16',
        'status' => 'open',
    ]);
    $result = app(NextEtaDateSyncService::class)->refreshFromVariant($variant->fresh(['product']));

    expect($result['queued'])->toBeFalse()
        ->and($result['status'])->toBe('unmapped')
        ->and(etaDate($variant))->toBe('2026-12-16');
});

it('reports Shopify values that differ from procurement and writes them only when executed', function (): void {
    $variant = etaProduct('ETA-BACKFILL');
    app(SupplierOrderService::class)->createForVariant($variant, 'PO-BACKFILL', 6, '2026-12-16');
    $mutations = [];
    fakeNextEtaShopify($mutations, remote: '2024-01-01');

    $dry = app(NextEtaDateSyncService::class)->reconcile(dryRun: true);
    expect($dry['examined'])->toBe(1)
        ->and($dry['would_update'])->toBe(1)
        ->and($dry['updated'])->toBe(0)
        ->and($dry['mismatches'][0]['remote'])->toBe('2024-01-01')
        ->and($dry['mismatches'][0]['calculated'])->toBe('2026-12-16')
        ->and($dry['mismatches'][0]['action'])->toBe('set')
        ->and($mutations)->toBe([]);

    $this->artisan('procurement:reconcile-next-eta-date')
        ->expectsOutputToContain('Dry-run')
        ->expectsOutputToContain('2024-01-01')
        ->assertSuccessful();
    expect($mutations)->toBe([]);

    config(['procurement.next_eta_sync_enabled' => true]);
    $this->artisan('procurement:reconcile-next-eta-date', ['--execute' => true])
        ->expectsConfirmation('Continue reconciling next_eta_date against Shopify?', 'yes')
        ->assertSuccessful();

    expect($variant->product->fresh()->next_eta_date_sync_status)->toBe('synced')
        ->and(collect($mutations)->contains(fn (array $mutation): bool => ($mutation['value'] ?? null) === '2026-12-16'))->toBeTrue();
});

it('clears a Shopify date that has no outstanding procurement ETA', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $variant = etaProduct('ETA-MANUAL');
    ProcurementSupplierOrderLine::query()->create([
        'supplier_order_id' => ProcurementSupplierOrder::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_number' => 'PO-DONE',
        ])->id,
        'variant_id' => $variant->id,
        'sku' => 'ETA-MANUAL',
        'quantity_ordered' => 1,
        'eta_date' => '2025-05-05',
        'status' => 'completed',
        'completed_at' => now(),
    ]);
    $mutations = [];
    fakeNextEtaShopify($mutations, remote: '2025-05-05');

    $dry = app(NextEtaDateSyncService::class)->reconcile(dryRun: true, productId: (int) $variant->product_id);
    expect($dry['would_update'])->toBe(1)
        ->and($dry['mismatches'][0]['action'])->toBe('clear')
        ->and($dry['mismatches'][0]['calculated'])->toBeNull()
        ->and($mutations)->toBe([]);

    $live = app(NextEtaDateSyncService::class)->reconcile(dryRun: false, productId: (int) $variant->product_id);
    expect($live['cleared'])->toBe(1)
        ->and($mutations[0]['op'])->toBe('delete')
        ->and($mutations[0]['ownerId'])->toBe($variant->product->shopify_id)
        ->and(etaDate($variant))->toBeNull()
        ->and($variant->product->fresh()->next_eta_date_sync_status)->toBe('synced');
});

it('catalog reconciliation clears a manual date on a product with no procurement history', function (): void {
    $untouched = etaProduct('ETA-NEVER');
    $ordered = etaProduct('ETA-ORDERED');
    app(SupplierOrderService::class)->createForVariant($ordered, 'PO-CAT', 2, '2026-12-16');
    config(['procurement.next_eta_sync_enabled' => true]);
    $calls = [];
    Http::fake(function (Request $request) use (&$calls, $untouched, $ordered) {
        $query = (string) ($request->data()['query'] ?? '');
        $variables = (array) ($request->data()['variables'] ?? []);
        $calls[] = $query;
        if (str_contains($query, 'ReadNextEtaDates')) {
            return Http::response(['data' => ['nodes' => [
                ['__typename' => 'Product', 'id' => $untouched->product->shopify_id, 'nextEtaDate' => ['value' => '2024-04-04']],
                ['__typename' => 'Product', 'id' => $ordered->product->shopify_id, 'nextEtaDate' => ['value' => '2026-12-16']],
            ]]]);
        }
        if (str_contains($query, 'mutation MetafieldsDelete')) {
            return Http::response(['data' => ['metafieldsDelete' => [
                'deletedMetafields' => [[
                    'ownerId' => $variables['metafields'][0]['ownerId'] ?? null,
                    'namespace' => 'custom',
                    'key' => 'next_eta_date',
                ]],
                'userErrors' => [],
            ]]]);
        }
        if (str_contains($query, 'ReadNextEtaDate')) {
            return Http::response(['data' => ['product' => [
                'id' => $variables['id'] ?? $untouched->product->shopify_id,
                'nextEtaDate' => null,
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call: '.$query);
    });

    $narrow = app(NextEtaDateSyncService::class)->reconcile(dryRun: true);
    expect(collect($narrow['mismatches'])->pluck('sku')->all())->not->toContain('ETA-NEVER');

    $dry = app(NextEtaDateSyncService::class)->reconcile(dryRun: true, includeCatalog: true);
    $manual = collect($dry['mismatches'])->firstWhere('sku', 'ETA-NEVER');
    expect($manual['action'])->toBe('clear')
        ->and($manual['remote'])->toBe('2024-04-04')
        ->and($manual['calculated'])->toBeNull()
        ->and(collect($calls)->every(fn (string $query): bool => ! str_contains($query, 'mutation MetafieldsDelete')))->toBeTrue();

    $live = app(NextEtaDateSyncService::class)->reconcile(dryRun: false, productId: (int) $untouched->product_id, includeCatalog: true);
    expect($live['cleared'])->toBe(1)
        ->and($untouched->product->fresh()->next_eta_date_sync_status)->toBe('synced');
});

it('rejects an empty date before calling Shopify', function (): void {
    $variant = etaProduct('ETA-EMPTY');
    Http::fake(fn () => throw new RuntimeException('Shopify must not be called with an empty date.'));

    expect(fn () => app(ProductShopifyUpdater::class)->setNextEtaDateMetafield($variant->product, ''))
        ->toThrow(RuntimeException::class, 'YYYY-MM-DD');
});

function etaProduct(string $sku, array $productOverrides = []): Variant
{
    $user = User::factory()->create();
    $import = Import::query()->create([
        'filename' => 'eta.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
        'created_by' => $user->id,
    ]);
    $shopifyId = array_key_exists('shopify_id', $productOverrides)
        ? $productOverrides['shopify_id']
        : 'gid://shopify/Product/'.$sku;
    unset($productOverrides['shopify_id']);
    $product = Product::withoutEvents(fn (): Product => Product::query()->create(array_merge([
        'import_id' => $import->id,
        'shopify_id' => $shopifyId,
        'handle' => strtolower($sku),
        'title' => 'Product '.$sku,
        'vendor' => 'Leigh Avenue',
        'type' => 'Jewellery',
        'status' => 'active',
        'published' => 'true',
        'tags' => 'livi-road',
        'approval_version' => 1,
        'is_bundle' => false,
    ], $productOverrides)));

    return Variant::withoutEvents(fn (): Variant => Variant::query()->create([
        'product_id' => $product->id,
        'shopify_id' => 'gid://shopify/ProductVariant/'.$sku,
        'shopify_inventory_item_id' => 'gid://shopify/InventoryItem/'.$sku,
        'sku' => $sku,
        'sync_state' => Variant::SYNC_STATE_SYNCED,
        'inventory_tracked' => true,
        'current_inventory_quantity' => 0,
        'inventory_qty' => 0,
        'price' => 100,
    ]));
}

function etaDate(Variant $variant): ?string
{
    return app(NextEtaDateSyncService::class)->dateString($variant->product->fresh()->next_eta_date);
}

function etaSucceedReceipt(Variant $variant, string $orderNumber, int $quantity): void
{
    $line = ProcurementSupplierOrderLine::query()
        ->where('variant_id', $variant->id)
        ->whereHas('order', fn ($query) => $query->where('order_number', $orderNumber))
        ->firstOrFail();
    etaReceipt($line, $quantity, 'succeeded');
}

function etaReceipt(ProcurementSupplierOrderLine $line, int $quantity, string $status): void
{
    ProcurementSupplierReceipt::query()->create([
        'uuid' => (string) Str::uuid(),
        'supplier_order_line_id' => $line->id,
        'quantity_received' => $quantity,
        'idempotency_key' => (string) Str::uuid(),
        'shopify_reference_uri' => 'logistics://shopify-editor/procurement-receipt/'.Str::uuid(),
        'status' => $status,
    ]);
}

function fakeNextEtaShopify(array &$mutations, ?string $remote = null): void
{
    Http::fake(function (Request $request) use (&$mutations, &$remote) {
        $body = $request->data();
        $query = (string) ($body['query'] ?? '');
        $variables = (array) ($body['variables'] ?? []);
        if (str_contains($query, 'mutation MetafieldsSet')) {
            $metafield = $variables['metafields'][0] ?? [];
            $mutations[] = ['op' => 'set', ...$metafield];
            $remote = (string) ($metafield['value'] ?? '');

            return Http::response(['data' => ['metafieldsSet' => [
                'metafields' => [[
                    'id' => 'gid://shopify/Metafield/1',
                    'namespace' => 'custom',
                    'key' => 'next_eta_date',
                    'type' => 'date',
                    'value' => $remote,
                ]],
                'userErrors' => [],
            ]]]);
        }
        if (str_contains($query, 'mutation MetafieldsDelete')) {
            $identifier = $variables['metafields'][0] ?? [];
            $mutations[] = ['op' => 'delete', ...$identifier];
            $remote = null;

            return Http::response(['data' => ['metafieldsDelete' => [
                'deletedMetafields' => [[
                    'ownerId' => $identifier['ownerId'] ?? null,
                    'namespace' => 'custom',
                    'key' => 'next_eta_date',
                ]],
                'userErrors' => [],
            ]]]);
        }
        if (str_contains($query, 'ReadNextEtaDate')) {
            return Http::response(['data' => ['product' => [
                'id' => $variables['id'] ?? 'gid://shopify/Product/1',
                'nextEtaDate' => $remote === null ? null : ['value' => $remote, 'type' => 'date'],
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call: '.$query);
    });
}
