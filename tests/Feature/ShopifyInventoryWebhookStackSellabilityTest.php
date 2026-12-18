<?php

use App\Jobs\CheckShopifyStackInventory;
use App\Jobs\CheckShopifyStackSellabilityJob;
use App\Jobs\DailyShopifyInventoryRefreshJob;
use App\Jobs\HandleShopifyInventoryLevelUpdatedJob;
use App\Jobs\HandleShopifyProductUpdatedJob;
use App\Jobs\InventorySyncJob;
use App\Models\ChangeLog;
use App\Models\Import;
use App\Models\InventoryWriteIntent;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\ShopifyInventoryLevelEvent;
use App\Models\User;
use App\Models\Variant;
use App\Notifications\StackSellabilityChangedSlackNotification;
use App\Services\InventoryAdjustmentApprovalService;
use App\Services\InventoryPendingPushCancellation;
use App\Services\InventoryWriteIntents;
use App\Services\ProductInventorySyncService;
use App\Services\StackBundleSellabilityService;
use App\Services\StackInventoryAuditService;
use App\Services\StackSellabilityShopifyPushService;
use App\Services\StackSellabilitySlackNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

it('flags a ready stack with a Shopify or CMS stock mismatch without changing inventory', function (
    bool $availableForSale, string $expectedStatus,
): void {
    config(['services.shopify.shop' => 'test.myshopify.com', 'services.shopify.admin_access_token' => 'test-token']);
    $records = createInventoryWebhookStackRecords(componentQty: 0, stackTracked: true, stackQty: 0);
    Http::fake(function ($request) use ($records, $availableForSale) {
        $isParent = $request['variables']['id'] === $records['stack']->shopify_id;
        $product = $records[$isParent ? 'stack' : 'component'];
        $variant = $records[$isParent ? 'stack_variant' : 'component_variant'];

        return Http::response(['data' => ['product' => [
            'id' => $product->shopify_id,
            'status' => 'ACTIVE',
            'variants' => ['nodes' => [[
                'id' => $variant->shopify_id,
                'sku' => $variant->sku,
                'inventoryQuantity' => $isParent ? 0 : 5,
                'availableForSale' => $isParent ? $availableForSale : true,
                'inventoryItem' => ['id' => $variant->shopify_inventory_item_id, 'tracked' => true],
            ]]],
        ]]]);
    });

    (new CheckShopifyStackInventory)->handle(app(StackInventoryAuditService::class));
    $report = cache(CheckShopifyStackInventory::RESULT_KEY);
    $row = $report['rows'][$records['draft']->id];

    expect($row['status'])->toBe($expectedStatus)
        ->and($row['components'][1]['available_quantity'])->toBe(5)
        ->and($records['component_variant']->fresh()->inventory_qty)->toBe(0)
        ->and($records['stack_variant']->fresh()->inventory_qty)->toBe(0);
    Http::assertSentCount(2);
})->with([
    'unavailable parent' => [false, 'Ready · Shopify unavailable'],
    'available parent with stale CMS zero' => [true, 'Ready · CMS shows zero'],
]);

it('reports the Shopify sale risk when an understocked stack is still purchasable', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 0, stackTracked: false, stackQty: null);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 0, stackTracked: false);
    $shopify->reportAvailableForSale = true;
    Mail::shouldReceive('raw')->never();

    (new CheckShopifyStackInventory)->handle(app(StackInventoryAuditService::class));
    $row = cache(CheckShopifyStackInventory::RESULT_KEY)['rows'][$records['draft']->id];

    expect($row['status'])->toBe('Understocked · Shopify available')
        ->and($row['parent']['available_for_sale'])->toBeTrue()
        ->and($row['components'][1]['ready'])->toBeFalse()
        ->and($shopify->mutations)->toBe([]);
});

it('does not write or email when a ready stack is already untracked', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: false, stackQty: null);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 5, stackTracked: false);
    Mail::shouldReceive('raw')->never();

    $summary = app(StackBundleSellabilityService::class)
        ->enforceForInventoryItem($records['component_variant']->shopify_inventory_item_id);

    expect($summary['already_sellable'])->toBe(1)
        ->and($shopify->mutations)->toBe([])
        ->and($records['stack_variant']->fresh()->inventory_local_dirty)->toBeFalse();
});

it('checks both sellability directions periodically and verifies only necessary corrections', function (
    int $componentQty, bool $tracked, string $policy, array $mutations, ?string $subject,
): void {
    Notification::fake();
    $records = createInventoryWebhookStackRecords($componentQty, $tracked, $tracked ? 0 : null);
    $shopify = fakeStackReconciliationShopify($records, $componentQty, $tracked, policy: $policy);
    $shopify->reportAvailableForSale = true;
    if ($subject === null) {
        Mail::shouldReceive('raw')->never();
    } else {
        Mail::shouldReceive('raw')->once()->withArgs(function (string $body, Closure $configure) use ($subject): bool {
            $message = Mockery::mock(Message::class);
            $message->shouldReceive('to')->once()->andReturnSelf();
            $message->shouldReceive('subject')->once()->with($subject.': TEST-WEBHOOK-STACK');
            $configure($message);

            return str_contains($body, 'Corrected and verified in Shopify');
        });
    }

    app()->call([new CheckShopifyStackSellabilityJob, 'handle']);

    expect($shopify->mutations)->toBe($mutations)
        ->and($shopify->tracked)->toBe($componentQty === 0)
        ->and($shopify->policy)->toBe('DENY')
        ->and($shopify->batchReads)->toBe([
            [$records['stack_variant']->shopify_id],
            [$records['component_variant']->shopify_id],
        ]);
    if ($mutations === []) {
        Http::assertSentCount(2);
    }
})->with([
    'ready stack blocked' => [5, true, 'DENY', ['tracking'], 'Stack availability restored'],
    'understocked stack purchasable' => [0, false, 'DENY', ['tracking'], 'Incorrectly sellable stack blocked'],
    'zero stock with continue policy' => [0, true, 'CONTINUE', ['policy'], 'Incorrectly sellable stack blocked'],
    'correct ready stack' => [5, false, 'DENY', [], null],
    'correct blocked stack' => [0, true, 'DENY', [], null],
]);

it('safely retries a throttled discovery read and skips a missing component observation', function (): void {
    $records = createInventoryWebhookStackRecords(0, false, null);
    $shopify = fakeStackReconciliationShopify($records, 0, false);
    $shopify->throttleBatchAttempts = 1;
    $shopify->missingBatchComponent = true;
    Mail::shouldReceive('raw')->never();

    $summary = app(StackBundleSellabilityService::class)->checkPeriodically();

    expect($summary['active_stacks_observed'])->toBe(1)
        ->and($summary['incomplete_stack_observations'])->toBe(1)
        ->and($shopify->mutations)->toBe([])
        ->and($shopify->batchReads)->toHaveCount(3);
});

it('reschedules a throttled periodic job when Shopify requests a longer delay', function (): void {
    $records = createInventoryWebhookStackRecords(0, false, null);
    $shopify = fakeStackReconciliationShopify($records, 0, false);
    $shopify->throttleBatchAttempts = 1;
    $shopify->batchRetryAfter = '120';
    $job = (new CheckShopifyStackSellabilityJob)->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased(120);
    expect($shopify->batchReads)->toHaveCount(1)->and($shopify->mutations)->toBe([]);
});

it('corrects and verifies a ready stack blocked by Shopify inventory before sending email', function (): void {
    Queue::fake();
    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: false, stackQty: null);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 5, stackTracked: true);
    Mail::shouldReceive('raw')->once()
        ->withArgs(function (string $body, Closure $configure) use ($shopify): bool {
            $message = Mockery::mock(Message::class);
            $message->shouldReceive('to')->once()->with('stack-alert@example.test')->andReturnSelf();
            $message->shouldReceive('subject')->once()->with('Stack availability restored: TEST-WEBHOOK-STACK');
            $configure($message);

            return $shopify->tracked === false
                && str_contains($body, '5 available, 1 required')
                && str_contains($body, 'Previous Shopify inventory tracking: On')
                && str_contains($body, 'Previous Shopify available quantity: 0')
                && str_contains($body, 'Corrected Shopify inventory tracking: Off')
                && str_contains($body, 'Corrected and verified in Shopify');
        });

    $service = app(StackBundleSellabilityService::class);
    $inventoryItemId = $records['component_variant']->shopify_inventory_item_id;
    $summary = $service->enforceForInventoryItem($inventoryItemId);
    app(StackSellabilityShopifyPushService::class)->queuePushForChangedStacks($summary);

    expect($summary['changes'][0]['shopify_verified'])->toBeTrue()
        ->and($shopify->mutations)->toBe(['tracking'])
        ->and($records['stack_variant']->fresh()->inventory_local_dirty)->toBeFalse();
    Queue::assertNotPushed(InventorySyncJob::class);

    $check = ChangeLog::query()->where('product_id', $records['stack']->id)
        ->where('field', 'shopify_stack_inventory_check')->sole();
    $audit = json_decode($check->new_value, true);
    expect($audit)->toMatchArray([
        'product_status' => 'ACTIVE',
        'tracked' => true,
        'available_quantity' => 0,
        'components_ready' => true,
    ]);
    expect($audit['after']['tracked'])->toBeFalse();
    $service->enforceForInventoryItem($inventoryItemId);
});

it('retries rejected corrections without repeating unresolved emails', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: true, stackQty: 0);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 5, stackTracked: true);
    $shopify->rejectTracking = true;
    Mail::shouldReceive('raw')->twice()
        ->withArgs(function (string $body) use ($shopify): bool {
            return str_contains($body, $shopify->rejectTracking
                ? 'Correction could not be verified'
                : 'Corrected and verified in Shopify');
        });

    $service = app(StackBundleSellabilityService::class);
    $inventoryItemId = $records['component_variant']->shopify_inventory_item_id;
    expect($service->enforceForInventoryItem($inventoryItemId)['shopify_stack_verification_failures'])->toBe(1)
        ->and($service->enforceForInventoryItem($inventoryItemId)['shopify_stack_verification_failures'])->toBe(1);
    $shopify->rejectTracking = false;
    expect($service->enforceForInventoryItem($inventoryItemId)['restored_sellable'])->toBe(1);
});

it('defers reconciliation while another worker owns the stack inventory write lock', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: true, stackQty: 0);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 5, stackTracked: true);
    Mail::shouldReceive('raw')->never();
    $lock = Cache::lock(
        InventoryPendingPushCancellation::lockKey($records['stack_variant']->id), 30,
    );
    expect($lock->get())->toBeTrue();
    try {
        $summary = app(StackBundleSellabilityService::class)->checkPeriodically();
        expect($summary['skipped_locked_stacks'])->toBe(1)->and($shopify->mutations)->toBe([]);
    } finally {
        $lock->release();
    }
});

it('confirms a tracking write with a lost response by reading Shopify', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: true, stackQty: 0);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 5, stackTracked: true);
    $shopify->loseTrackingResponse = true;
    Mail::shouldReceive('raw')->once();
    $service = app(StackBundleSellabilityService::class);
    $inventoryItemId = $records['component_variant']->shopify_inventory_item_id;

    expect($service->enforceForInventoryItem($inventoryItemId)['restored_sellable'])->toBe(1)
        ->and($service->enforceForInventoryItem($inventoryItemId)['already_sellable'])->toBe(1)
        ->and($shopify->mutations)->toBe(['tracking'])
        ->and(InventoryWriteIntent::where('variant_id', $records['stack_variant']->id)->sole()->status)
        ->toBe('confirmed');
});

it('recovers a ready stack in a scheduled run after the earlier tracking request did not apply', function (string $job): void {
    Queue::fake();
    Notification::fake();
    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: false, stackQty: null);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 5, stackTracked: true);
    $shopify->timeoutBeforeTracking = true;
    Mail::shouldReceive('raw')->twice();
    $service = app(StackBundleSellabilityService::class);
    $item = $records['component_variant']->shopify_inventory_item_id;
    $service->enforceForInventoryItem($item);
    $service->enforceForInventoryItem($item);
    $variant = $records['stack_variant']->fresh();
    $intent = InventoryWriteIntent::where('variant_id', $variant->id)->sole();
    expect($shopify->mutations)->toBe(['tracking'])
        ->and($variant->inventory_tracked)->toBeTrue()
        ->and($variant->inventory_qty)->toBe(0)
        ->and($variant->inventory_local_dirty)->toBeTrue()
        ->and($intent->status)->toBe('started')
        ->and($intent->payload['last_operation'])->toBe('inventoryItemUpdate')
        ->and($intent->payload['stack_write_version'])->toBe((int) $variant->inventory_write_version);

    $variant->increment('inventory_write_version');
    $this->travel(33)->minutes();
    $shopify->timeoutBeforeTracking = false;
    app()->call([new $job, 'handle']);
    expect($shopify->mutations)->toBe(['tracking', 'tracking'])
        ->and($shopify->tracked)->toBeFalse()
        ->and($intent->fresh()->status)->toBe('superseded')
        ->and($variant->fresh()->inventory_tracked)->toBeFalse()
        ->and($variant->fresh()->inventory_local_dirty)->toBeFalse()
        ->and($variant->fresh()->inventory_sync_error)->toBeNull();
})->with([DailyShopifyInventoryRefreshJob::class, CheckShopifyStackSellabilityJob::class]);

it('blocks an understocked stack after verified legacy writes age out', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 0, stackTracked: false, stackQty: null);
    $variant = $records['stack_variant'];
    $intents = app(InventoryWriteIntents::class);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 0, stackTracked: false);
    $shopify->reportAvailableForSale = true;
    Mail::shouldReceive('raw')->twice();

    $restore = ['tracked' => false, 'target' => null, 'location' => 'gid://shopify/Location/1'];
    $block = ['tracked' => true, 'target' => 0, 'location' => 'gid://shopify/Location/1'];
    $older = InventoryWriteIntent::create([
        'variant_id' => $variant->id,
        'intent_key' => $intents->key($variant, $restore, 'stack_sellability_retry'),
        'payload' => $restore, 'status' => 'started',
    ]);
    $newer = InventoryWriteIntent::create([
        'variant_id' => $variant->id,
        'intent_key' => $intents->key($variant, $block, 'stack_sellability_'.now()->subSeconds(20)->format('YmdHis')),
        'payload' => $block, 'status' => 'started',
    ]);
    $variant->forceFill(['inventory_write_version' => 50])->saveQuietly();
    $service = app(StackBundleSellabilityService::class);
    expect($service->checkPeriodically()['shopify_stack_verification_failures'])->toBe(1)
        ->and($shopify->mutations)->toBe([])
        ->and($older->fresh()->status)->toBe('started');

    $this->travel(33)->minutes();
    expect($service->checkPeriodically()['forced_unsellable'])->toBe(1)
        ->and($shopify->mutations)->toBe(['tracking'])
        ->and($shopify->tracked)->toBeTrue()
        ->and($older->fresh()->status)->toBe('confirmed')
        ->and($newer->fresh()->status)->toBe('superseded');
});

it('queues the same unique periodic job from the operator command', function (): void {
    Queue::fake();
    $this->artisan('shopify:check-stack-sellability')->assertSuccessful();

    Queue::assertPushed(CheckShopifyStackSellabilityJob::class, fn ($job): bool => $job->connection === 'inventory-reconciliation' && $job->queue === 'inventory-reconciliation');
});

it('recalculates the target instead of replaying an unresolved restoration when the component runs out', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: true, stackQty: 0);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 5, stackTracked: true);
    $shopify->timeoutBeforeTracking = true;
    Mail::shouldReceive('raw')->once();
    $service = app(StackBundleSellabilityService::class);
    $item = $records['component_variant']->shopify_inventory_item_id;
    $service->enforceForInventoryItem($item);
    $shopify->componentQty = 0;
    $service->enforceForInventoryItem($item);
    expect($records['stack_variant']->fresh()->inventory_local_dirty)->toBeTrue();

    $this->travel(33)->minutes();
    expect($service->enforceForInventoryItem($item)['already_unsellable'])->toBe(1)
        ->and($shopify->mutations)->toBe(['tracking'])
        ->and($shopify->tracked)->toBeTrue()
        ->and($records['stack_variant']->fresh()->inventory_sync_error)->toBeNull();
});

it('does not resolve an uncertain non-stack inventory intent on the same variant', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: true, stackQty: 0);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 5, stackTracked: true);
    $intent = app(InventoryWriteIntents::class)->claim(
        $records['stack_variant'], ['tracked' => true, 'target' => 0, 'location' => null], 'inventory_approval_test',
    );
    $payload = ['tracked' => false, 'target' => null, 'location' => null];
    $stackIntent = InventoryWriteIntent::create([
        'variant_id' => $records['stack_variant']->id,
        'intent_key' => app(InventoryWriteIntents::class)->key($records['stack_variant'], $payload, 'stack_sellability_live'),
        'payload' => $payload, 'status' => 'started',
    ]);
    Mail::shouldReceive('raw')->once()->withArgs(
        fn (string $body): bool => str_contains($body, 'Manual intervention required')
    );
    $this->travel(33)->minutes();
    $summary = app(StackBundleSellabilityService::class)
        ->enforceForInventoryItem($records['component_variant']->shopify_inventory_item_id);
    expect($summary['shopify_stack_verification_failures'])->toBe(1)
        ->and($shopify->mutations)->toBe([])
        ->and($intent->fresh()->status)->toBe('started')
        ->and($stackIntent->fresh()->status)->toBe('started');
});

it('reports and verifies a stack that was still purchasable with a component shortage', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 0, stackTracked: false, stackQty: null);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 0, stackTracked: false);
    $shopify->reportAvailableForSale = true;
    Mail::shouldReceive('raw')->once()->withArgs(
        fn (string $body): bool => str_contains($body, 'At least one component has insufficient inventory')
            && str_contains($body, 'Corrected and verified in Shopify')
    );
    $service = app(StackBundleSellabilityService::class);
    $item = $records['component_variant']->shopify_inventory_item_id;

    expect($service->enforceForInventoryItem($item)['forced_unsellable'])->toBe(1)
        ->and($service->enforceForInventoryItem($item)['already_unsellable'])->toBe(1)
        ->and($shopify->mutations)->toBe(['tracking']);
});

it('does not replay an older queued push after live reconciliation verifies the stack', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 0, stackTracked: true, stackQty: 0);
    $variant = $records['stack_variant'];
    $variant->forceFill([
        'inventory_local_dirty' => true,
        'inventory_sync_batch_id' => 'stack_sellability_pending',
    ])->saveQuietly();
    $shopify = fakeStackReconciliationShopify($records, componentQty: 0, stackTracked: true);

    $summary = app(StackBundleSellabilityService::class)
        ->enforceForInventoryItem($records['component_variant']->shopify_inventory_item_id);
    app()->call([new InventorySyncJob([$variant->id], 'push', null, 'stack_sellability_retry'), 'handle']);

    expect($summary['already_unsellable'])->toBe(1)
        ->and($variant->fresh()->inventory_local_dirty)->toBeFalse()
        ->and($shopify->mutations)->toBe([]);
});

it('skips a stack when the Shopify component read fails', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: false, stackQty: null);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 5, stackTracked: false);
    $shopify->failComponent = true;
    Mail::shouldReceive('raw')->never();

    $summary = app(StackBundleSellabilityService::class)
        ->enforceForInventoryItem($records['component_variant']->shopify_inventory_item_id);

    expect($summary['shopify_refresh_failed_stacks'])->toBe(1)
        ->and($shopify->mutations)->toBe([])
        ->and($records['component_variant']->fresh()->inventory_qty)->toBe(5)
        ->and($records['stack_variant']->fresh()->inventory_tracked)->toBeFalse();
});

it('uses the daily refresh to recover a missed webhook', function (): void {
    Queue::fake();
    Notification::fake();
    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: false, stackQty: null);
    $shopify = fakeStackReconciliationShopify($records, componentQty: 5, stackTracked: true);
    Mail::shouldReceive('raw')->once();

    app()->call([new DailyShopifyInventoryRefreshJob, 'handle']);

    expect($shopify->mutations)->toBe(['tracking'])
        ->and($records['stack_variant']->fresh()->inventory_tracked)->toBeFalse();
});

it('evaluates all stacks using a changed component, including string associations', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: false, stackQty: null);
    $second = $records['stack']->replicate()->forceFill([
        'shopify_id' => 'gid://shopify/Product/900000003', 'handle' => 'test-webhook-stack-second',
    ]);
    $second->saveQuietly();
    $records['stack_variant']->replicate()->forceFill([
        'product_id' => $second->id, 'sku' => 'TEST-WEBHOOK-STACK-SECOND',
        'shopify_id' => 'gid://shopify/ProductVariant/900000003',
        'shopify_inventory_item_id' => 'gid://shopify/InventoryItem/900000003',
    ])->saveQuietly();
    $records['draft']->replicate()->forceFill([
        'shopify_id' => $second->shopify_id, 'handle' => $second->handle,
        'sku' => 'TEST-WEBHOOK-STACK-SECOND', 'bundle_product_ids' => [(string) $records['component']->id],
    ])->saveQuietly();
    $shopify = fakeStackReconciliationShopify($records, componentQty: 5, stackTracked: false);
    Mail::shouldReceive('raw')->never();

    $summary = app(StackBundleSellabilityService::class)
        ->enforceForInventoryItem($records['component_variant']->shopify_inventory_item_id);

    expect($summary['affected_stacks'])->toBe(2)
        ->and($summary['already_sellable'])->toBe(2)
        ->and($shopify->mutations)->toBe([]);

    $periodic = app(StackBundleSellabilityService::class)->checkPeriodically();
    expect($periodic['active_stacks_observed'])->toBe(2)
        ->and($shopify->batchReads)->toBe([
            [$records['stack_variant']->shopify_id, $second->variants()->sole()->shopify_id],
            [$records['component_variant']->shopify_id],
        ]);
});

it('counts repeated components and leaves a correctly blocked stack alone', function (bool $useQuantityRows): void {
    $records = createInventoryWebhookStackRecords(componentQty: 1, stackTracked: true, stackQty: 0);
    $componentId = $records['component']->id;
    $records['draft']->forceFill([
        'bundle_product_ids' => $useQuantityRows ? [$componentId] : [$componentId, $componentId],
        'bundle_component_quantities' => $useQuantityRows
            ? [['product_id' => $componentId, 'quantity' => 1], ['product_id' => $componentId, 'quantity' => 1]]
            : null,
    ])->saveQuietly();
    $shopify = fakeStackReconciliationShopify($records, componentQty: 1, stackTracked: true);
    Mail::shouldReceive('raw')->never();

    $summary = app(StackBundleSellabilityService::class)
        ->enforceForInventoryItem($records['component_variant']->shopify_inventory_item_id);

    expect($summary['already_unsellable'])->toBe(1)
        ->and($shopify->mutations)->toBe([])
        ->and(app(StackInventoryAuditService::class)->health($records['draft'])['status'])->toBe('Out of stock');
})->with([true, false]);

it('retains a failed stack disable as retryable even when the next event has no local change', function () {
    config(['services.shopify.shop' => 'test.myshopify.com', 'services.shopify.admin_access_token' => 'test-token']);
    $records = createInventoryWebhookStackRecords(0, false, null);
    $summary = app(StackBundleSellabilityService::class)->enforce(null, false);
    expect($summary['forced_unsellable'])->toBe(1);
    $variant = $records['stack_variant']->fresh();
    Http::fake(function ($request) use ($records, $variant) {
        if (str_contains($request['query'], 'mutation')) {
            return Http::response(['data' => ['inventoryItemUpdate' => ['userErrors' => [['message' => 'Shopify disable rejected']]]]]);
        }

        return Http::response(['data' => ['product' => ['id' => $records['stack']->shopify_id, 'status' => 'ACTIVE',
            'variants' => ['nodes' => [['id' => $variant->shopify_id, 'sku' => $variant->sku,
                'inventoryItem' => ['id' => $variant->shopify_inventory_item_id, 'tracked' => false]]]]]]]);
    });
    $job = new InventorySyncJob([$variant->id], 'push', null, 'stack_sellability_retry');
    expect(fn () => $job->handle(app(ProductInventorySyncService::class), app(InventoryAdjustmentApprovalService::class)))
        ->toThrow(RuntimeException::class, 'retry');
    expect($variant->fresh()->inventory_local_dirty)->toBeTrue();
    $again = app(StackBundleSellabilityService::class)->enforce(null, false);
    expect($again['changes'])->toBe([]);
    Queue::fake();
    app(StackSellabilityShopifyPushService::class)->retryPending();
    Queue::assertPushed(InventorySyncJob::class, fn ($retry) => in_array($variant->id, $retry->variantIds));
    $remoteTracked = false;
    $remoteOnHand = 8;
    Http::swap((new Factory)->preventStrayRequests());
    Http::fake(function ($request) use ($records, $variant, &$remoteTracked, &$remoteOnHand) {
        $query = $request['query'];
        if (str_contains($query, 'InventoryItemTrackingUpdate')) {
            $remoteTracked = $request['variables']['tracked'];

            return Http::response(['data' => ['inventoryItemUpdate' => ['inventoryItem' => ['id' => $variant->shopify_inventory_item_id, 'tracked' => $remoteTracked], 'userErrors' => []]]]);
        }
        if (str_contains($query, 'mutation InventorySetQuantities')) {
            $remoteOnHand = $request['variables']['input']['quantities'][0]['quantity'];

            return Http::response(['data' => ['inventorySetQuantities' => ['inventoryAdjustmentGroup' => ['createdAt' => now()->toISOString()], 'userErrors' => []]]]);
        }
        if (str_contains($query, 'query Locations')) {
            return Http::response(['data' => ['locations' => ['nodes' => [['id' => 'gid://shopify/Location/1']]]]]);
        }

        return Http::response(['data' => ['product' => ['id' => $records['stack']->shopify_id, 'status' => 'ACTIVE',
            'variants' => ['nodes' => [['id' => $variant->shopify_id, 'sku' => $variant->sku, 'inventoryQuantity' => $remoteOnHand,
                'inventoryItem' => ['id' => $variant->shopify_inventory_item_id, 'tracked' => $remoteTracked,
                    'inventoryLevels' => ['nodes' => [['location' => ['id' => 'gid://shopify/Location/1'],
                        'quantities' => [['name' => 'on_hand', 'quantity' => $remoteOnHand], ['name' => 'available', 'quantity' => $remoteOnHand]]]]]]]]]]]]);
    });
    $job->handle(app(ProductInventorySyncService::class), app(InventoryAdjustmentApprovalService::class));
    expect($remoteTracked)->toBeTrue()->and($remoteOnHand)->toBe(0)
        ->and($variant->fresh()->inventory_local_dirty)->toBeFalse()
        ->and($variant->fresh()->inventory_sync_error)->toBeNull();
    Queue::fake();
    app(StackSellabilityShopifyPushService::class)->retryPending();
    Queue::assertNothingPushed();
    $variant->refresh()->forceFill(['inventory_local_dirty' => true, 'inventory_sync_batch_id' => 'manual-unapproved-fixture'])->saveQuietly();
    app(StackSellabilityShopifyPushService::class)->retryPending();
    Queue::assertNothingPushed(); // Retry scanning must not publish unrelated/manual dirty edits.
});

it('accepts a verified Shopify inventory webhook and queues the handler', function (): void {
    Queue::fake();
    config([
        'services.shopify.verify_webhooks' => true,
        'services.shopify.webhook_secret' => 'test-webhook-secret',
    ]);

    $payload = json_encode(['inventory_item_id' => 123456789], JSON_THROW_ON_ERROR);
    $hmac = base64_encode(hash_hmac('sha256', $payload, 'test-webhook-secret', true));

    $response = $this->call('POST', '/webhooks/shopify/inventory-levels-update', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SHOPIFY_HMAC_SHA256' => $hmac,
        'HTTP_X_SHOPIFY_TOPIC' => 'inventory_levels/update',
        'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'webhook-1',
    ], $payload);

    $response->assertStatus(202);
    expect(ShopifyInventoryLevelEvent::query()->where('webhook_id', 'webhook-1')->value('inventory_item_id'))->toBe('123456789');

    Queue::assertPushed(
        HandleShopifyInventoryLevelUpdatedJob::class,
        fn (HandleShopifyInventoryLevelUpdatedJob $job): bool => $job->inventoryItemId === '123456789'
            && $job->webhookId === 'webhook-1'
    );
});

it('rejects a Shopify inventory webhook with an invalid signature', function (): void {
    Queue::fake();
    config([
        'services.shopify.verify_webhooks' => true,
        'services.shopify.webhook_secret' => 'test-webhook-secret',
    ]);

    $payload = json_encode(['inventory_item_id' => 123456789], JSON_THROW_ON_ERROR);

    $response = $this->call('POST', '/webhooks/shopify/inventory-levels-update', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SHOPIFY_HMAC_SHA256' => 'bad-signature',
        'HTTP_X_SHOPIFY_TOPIC' => 'inventory_levels/update',
    ], $payload);

    $response->assertStatus(401);
    Queue::assertNothingPushed();
    expect(ShopifyInventoryLevelEvent::query()->count())->toBe(0);
});

it('can skip Shopify webhook signature verification in local testing only', function (): void {
    Queue::fake();
    app()->detectEnvironment(fn (): string => 'local');
    config([
        'services.shopify.verify_webhooks' => false,
        'services.shopify.webhook_secret' => '',
    ]);

    $payload = json_encode(['inventory_item_id' => 123456789], JSON_THROW_ON_ERROR);

    $response = $this->call('POST', '/webhooks/shopify/inventory-levels-update', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SHOPIFY_TOPIC' => 'inventory_levels/update',
    ], $payload);

    $response->assertStatus(202);
    Queue::assertPushed(HandleShopifyInventoryLevelUpdatedJob::class);
});

it('accepts a verified Shopify product update webhook and queues the handler', function (): void {
    Queue::fake();
    config([
        'services.shopify.verify_webhooks' => true,
        'services.shopify.webhook_secret' => 'test-webhook-secret',
    ]);

    $payload = json_encode([
        'id' => 900000002,
        'admin_graphql_api_id' => 'gid://shopify/Product/900000002',
        'handle' => 'test-webhook-component',
        'status' => 'draft',
    ], JSON_THROW_ON_ERROR);
    $hmac = base64_encode(hash_hmac('sha256', $payload, 'test-webhook-secret', true));

    $response = $this->call('POST', '/webhooks/shopify/products-update', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SHOPIFY_HMAC_SHA256' => $hmac,
        'HTTP_X_SHOPIFY_TOPIC' => 'products/update',
        'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'webhook-product-1',
    ], $payload);

    $response->assertStatus(202);

    Queue::assertPushed(
        HandleShopifyProductUpdatedJob::class,
        fn (HandleShopifyProductUpdatedJob $job): bool => $job->shopifyProductId === 'gid://shopify/Product/900000002'
            && $job->handle === 'test-webhook-component'
            && $job->webhookId === 'webhook-product-1'
    );
});

it('uses an inventory item webhook to refresh Shopify truth and force affected stacks unsellable', function (): void {
    config([
        'services.shopify.shop' => 'leigh-avenue-test.myshopify.com',
        'services.shopify.admin_access_token' => 'test-token',
    ]);

    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: false, stackQty: null);
    $records['component_variant']->forceFill([
        'current_inventory_quantity' => -41,
        'current_available_quantity' => -41,
    ])->saveQuietly();

    $shopify = fakeStackReconciliationShopify($records, componentQty: 0, stackTracked: false, stackQty: 4, policy: 'CONTINUE');

    $summary = app(StackBundleSellabilityService::class)
        ->enforceForInventoryItem('123456789');

    $records['draft']->refresh();
    $records['stack_variant']->refresh();
    $records['component_variant']->refresh();

    expect($summary['affected_stacks'])->toBe(1);
    expect($summary['forced_unsellable'])->toBe(1);
    expect($summary['changes'][0]['action'])->toBe('disabled');
    expect($records['draft']->variant_inventory_qty)->toBe(0);
    expect($records['stack_variant']->inventory_tracked)->toBeTrue();
    expect($records['stack_variant']->inventory_qty)->toBe(0);
    expect($records['stack_variant']->inventory_local_dirty)->toBeFalse();
    expect($shopify->mutations)->toBe(['policy', 'tracking', 'quantity']);
    expect($records['component_variant']->inventory_qty)->toBe(0);
    expect($records['component_variant']->current_inventory_quantity)->toBe(0);
    expect($records['component_variant']->current_available_quantity)->toBe(0);
});

it('uses a product update webhook to refresh component status and force affected stacks unsellable', function (): void {
    Queue::fake();
    Notification::fake();
    config([
        'services.shopify.shop' => 'leigh-avenue-test.myshopify.com',
        'services.shopify.admin_access_token' => 'test-token',
        'services.slack.channels.inventory' => '#inventory-alerts',
    ]);

    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: false, stackQty: null);

    $shopify = fakeStackReconciliationShopify($records, componentQty: 5, stackTracked: false);
    $shopify->componentStatus = 'DRAFT';

    $job = new HandleShopifyProductUpdatedJob($records['component']->shopify_id, $records['component']->handle);
    $job->handle(
        app(StackBundleSellabilityService::class),
        app(StackSellabilityShopifyPushService::class),
        app(StackSellabilitySlackNotifier::class),
    );

    $records['component']->refresh();
    $records['draft']->refresh();
    $records['stack_variant']->refresh();

    expect($records['component']->status)->toBe('draft');
    expect($records['draft']->variant_inventory_qty)->toBe(0);
    expect($records['stack_variant']->inventory_tracked)->toBeTrue();
    expect($records['stack_variant']->inventory_qty)->toBe(0);

    Queue::assertNotPushed(InventorySyncJob::class);
    Notification::assertSentOnDemand(StackSellabilityChangedSlackNotification::class);
});

it('restores an affected stack to untracked inventory when all associated products recover', function (): void {
    config([
        'services.shopify.shop' => 'leigh-avenue-test.myshopify.com',
        'services.shopify.admin_access_token' => 'test-token',
    ]);

    $records = createInventoryWebhookStackRecords(componentQty: 0, stackTracked: true, stackQty: 0);

    $shopify = fakeStackReconciliationShopify($records, componentQty: 8, stackTracked: true);

    Mail::shouldReceive('raw')->once();
    $summary = app(StackBundleSellabilityService::class)
        ->enforceForInventoryItem('gid://shopify/InventoryItem/123456789');

    $records['draft']->refresh();
    $records['stack_variant']->refresh();

    expect($summary['affected_stacks'])->toBe(1);
    expect($summary['restored_sellable'])->toBe(1);
    expect($summary['changes'][0]['action'])->toBe('restored');
    expect($records['draft']->variant_inventory_qty)->toBeNull();
    expect($records['stack_variant']->inventory_tracked)->toBeFalse();
    expect($records['stack_variant']->inventory_qty)->toBeNull();
    expect($records['stack_variant']->inventory_local_dirty)->toBeFalse();
});

it('ignores inventory webhooks for stack products themselves', function (): void {
    $records = createInventoryWebhookStackRecords(componentQty: 0, stackTracked: true, stackQty: 0);

    $summary = app(StackBundleSellabilityService::class)
        ->enforceForInventoryItem('gid://shopify/InventoryItem/987654321');

    expect($summary['skipped_stack_product_webhook'])->toBe(1);
    expect($summary['changes'])->toBe([]);

    $records['stack_variant']->refresh();
    expect($records['stack_variant']->inventory_qty)->toBe(0);
});

it('sends the inventory Slack notification only when the webhook changes a stack', function (): void {
    Queue::fake();
    Notification::fake();
    config([
        'services.shopify.shop' => 'leigh-avenue-test.myshopify.com',
        'services.shopify.admin_access_token' => 'test-token',
        'services.slack.channels.inventory' => '#inventory-alerts',
    ]);

    $records = createInventoryWebhookStackRecords(componentQty: 5, stackTracked: false, stackQty: null);

    $shopify = fakeStackReconciliationShopify($records, componentQty: 0, stackTracked: false, stackQty: 4, policy: 'CONTINUE');

    $job = new HandleShopifyInventoryLevelUpdatedJob('123456789');
    $job->handle(
        app(StackBundleSellabilityService::class),
        app(StackSellabilityShopifyPushService::class),
        app(StackSellabilitySlackNotifier::class),
    );

    Queue::assertNotPushed(InventorySyncJob::class);
    Notification::assertSentOnDemand(StackSellabilityChangedSlackNotification::class);
});

it('routes stack sellability Slack notifications to the inventory updates channel', function (): void {
    Notification::fake();
    config(['services.slack.channels.inventory' => '#inventory-updates']);

    $sent = app(StackSellabilitySlackNotifier::class)->notifyIfChanged([
        'changes' => [[
            'action' => 'disabled',
            'stack' => [
                'title' => 'Test Stack',
                'sku' => 'TEST-STACK',
            ],
            'component' => [
                'title' => 'Test Component',
                'sku' => 'TEST-COMPONENT',
                'reason' => 'Local inventory is 0',
                'current_stock' => 0,
            ],
        ]],
    ]);

    expect($sent)->toBeTrue();

    Notification::assertSentOnDemand(
        StackSellabilityChangedSlackNotification::class,
        fn (StackSellabilityChangedSlackNotification $notification, array $channels, object $notifiable): bool => in_array('slack', $channels, true)
            && method_exists($notifiable, 'routeNotificationFor')
            && $notifiable->routeNotificationFor('slack') === '#inventory-updates'
    );
});

it('does not send inventory Slack notifications without a stack sellability change', function (): void {
    Notification::fake();
    config(['services.slack.channels.inventory' => '#inventory-updates']);

    $sent = app(StackSellabilitySlackNotifier::class)->notifyIfChanged([
        'changes' => [[
            'action' => 'refreshed',
            'stack' => ['title' => 'Test Stack'],
        ]],
    ]);

    expect($sent)->toBeFalse();
    Notification::assertNothingSent();
});

it('queues a Shopify push when manual stack enforcement changes a stack', function (): void {
    Queue::fake();
    Notification::fake();

    $records = createInventoryWebhookStackRecords(componentQty: 0, stackTracked: false, stackQty: null);

    $this->artisan('inventory:enforce-stack-sellability')
        ->assertSuccessful()
        ->expectsOutput('Forced unsellable: 1')
        ->expectsOutput('Shopify push queued variants: 1');

    Queue::assertPushed(
        InventorySyncJob::class,
        fn (InventorySyncJob $job): bool => $job->mode === 'push'
            && $job->variantIds === [$records['stack_variant']->id]
    );
});

/**
 * @return array{
 *   import: Import,
 *   draft: NewProductDraft,
 *   stack: Product,
 *   stack_variant: Variant,
 *   component: Product,
 *   component_variant: Variant
 * }
 */
function createInventoryWebhookStackRecords(int $componentQty, bool $stackTracked, ?int $stackQty): array
{
    $user = User::factory()->create();
    $import = Import::create([
        'filename' => 'inventory-webhook-stack.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
        'created_by' => $user->id,
        'is_current' => true,
    ]);

    $stack = Product::withoutEvents(fn (): Product => Product::create([
        'import_id' => $import->id,
        'shopify_id' => 'gid://shopify/Product/900000001',
        'handle' => 'test-webhook-stack',
        'title' => 'Test Webhook Stack',
        'type' => 'Bracelets',
        'tags' => 'bundles',
        'status' => 'active',
        'is_bundle' => true,
        'approval_version' => 1,
    ]));

    $stackVariant = Variant::withoutEvents(fn (): Variant => Variant::create([
        'product_id' => $stack->id,
        'shopify_id' => 'gid://shopify/ProductVariant/900000001',
        'shopify_inventory_item_id' => 'gid://shopify/InventoryItem/987654321',
        'sync_state' => Variant::SYNC_STATE_SYNCED,
        'sku' => 'TEST-WEBHOOK-STACK',
        'inventory_tracked' => $stackTracked,
        'inventory_qty' => $stackQty,
        'inventory_local_dirty' => false,
    ]));

    $component = Product::withoutEvents(fn (): Product => Product::create([
        'import_id' => $import->id,
        'shopify_id' => 'gid://shopify/Product/900000002',
        'handle' => 'test-webhook-component',
        'title' => 'Test Webhook Component',
        'type' => 'Bracelets',
        'status' => 'active',
        'is_bundle' => false,
        'approval_version' => 1,
    ]));

    $componentVariant = Variant::withoutEvents(fn (): Variant => Variant::create([
        'product_id' => $component->id,
        'shopify_id' => 'gid://shopify/ProductVariant/900000002',
        'shopify_inventory_item_id' => 'gid://shopify/InventoryItem/123456789',
        'sync_state' => Variant::SYNC_STATE_SYNCED,
        'sku' => 'TEST-WEBHOOK-COMPONENT',
        'inventory_tracked' => true,
        'inventory_qty' => $componentQty,
        'inventory_local_dirty' => false,
    ]));

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'sku' => 'TEST-WEBHOOK-STACK',
        'shopify_id' => $stack->shopify_id,
        'handle' => $stack->handle,
        'title' => $stack->title,
        'type' => 'Bracelets',
        'tags' => 'bundles',
        'status' => 'active',
        'variant_inventory_qty' => $stackTracked === false ? null : $stackQty,
        'bundle_product_ids' => [$component->id],
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    return [
        'import' => $import,
        'draft' => $draft,
        'stack' => $stack,
        'stack_variant' => $stackVariant,
        'component' => $component,
        'component_variant' => $componentVariant,
    ];
}

function fakeStackReconciliationShopify(
    array $records,
    int $componentQty,
    bool $stackTracked,
    int $stackQty = 0,
    string $policy = 'DENY',
): object {
    config([
        'services.shopify.shop' => 'test.myshopify.com',
        'services.shopify.admin_access_token' => 'test-token',
        'services.shopify.untracked_stack_alert_email' => 'stack-alert@example.test',
    ]);
    $state = (object) [
        'tracked' => $stackTracked,
        'stackQty' => $stackQty,
        'policy' => $policy,
        'mutations' => [],
        'rejectTracking' => false,
        'loseTrackingResponse' => false,
        'timeoutBeforeTracking' => false,
        'componentQty' => $componentQty,
        'reportAvailableForSale' => false,
        'failComponent' => false,
        'componentStatus' => 'ACTIVE',
        'batchReads' => [],
        'missingBatchComponent' => false,
        'throttleBatchAttempts' => 0,
        'batchRetryAfter' => '0',
    ];

    Http::fake(function ($request) use ($records, $state) {
        $query = $request['query'];
        $variables = $request['variables'];
        $itemId = $records['stack_variant']->shopify_inventory_item_id;
        if (str_contains($query, 'query StackSellabilityInventory')) {
            $state->batchReads[] = $variables['ids'];
            if ($state->throttleBatchAttempts > 0) {
                $state->throttleBatchAttempts--;

                return Http::response(['errors' => [['extensions' => ['code' => 'THROTTLED']]]], 429, [
                    'Retry-After' => $state->batchRetryAfter,
                ]);
            }

            $nodes = collect($variables['ids'])->map(function (string $id) use ($records, $state): ?array {
                $variant = Variant::where('shopify_id', $id)->sole();
                $component = $variant->is($records['component_variant']);
                if ($component && $state->missingBatchComponent) {
                    return null;
                }
                $quantity = $component ? $state->componentQty : $state->stackQty;

                return [
                    'id' => $id,
                    'product' => ['id' => $variant->product->shopify_id, 'status' => $component ? $state->componentStatus : 'ACTIVE'],
                    'inventoryQuantity' => $quantity,
                    'inventoryPolicy' => $component ? 'DENY' : $state->policy,
                    'availableForSale' => $component ? $quantity > 0
                        : (! $state->tracked || $quantity > 0 || $state->policy === 'CONTINUE'),
                    'inventoryItem' => [
                        'id' => $variant->shopify_inventory_item_id,
                        'tracked' => $component || $state->tracked,
                        'inventoryLevels' => [
                            'pageInfo' => ['hasNextPage' => false],
                            'nodes' => [[
                                'location' => ['id' => 'gid://shopify/Location/1'],
                                'quantities' => [['name' => 'available', 'quantity' => $quantity]],
                            ]],
                        ],
                    ],
                ];
            });

            return Http::response(['data' => ['nodes' => $nodes->all()]]);
        }
        if (str_contains($query, 'mutation InventoryItemTrackingUpdate')) {
            expect($variables['inventoryItemId'])->toBe($itemId);
            $state->mutations[] = 'tracking';
            if ($state->timeoutBeforeTracking) {
                throw new ConnectionException('Tracking request timed out');
            }
            if ($state->rejectTracking) {
                return Http::response(['data' => ['inventoryItemUpdate' => [
                    'userErrors' => [['field' => ['tracked'], 'message' => 'Tracking update rejected']],
                ]]]);
            }
            $state->tracked = $variables['tracked'];
            if ($state->loseTrackingResponse) {
                return Http::response(['errors' => [['message' => 'Tracking response unavailable']]]);
            }

            return Http::response(['data' => ['inventoryItemUpdate' => [
                'inventoryItem' => ['id' => $itemId, 'tracked' => $state->tracked], 'userErrors' => [],
            ]]]);
        }
        if (str_contains($query, 'mutation VariantInventoryPolicyUpdate')) {
            $variant = $variables['variants'][0];
            expect($variant['id'])->toBe($records['stack_variant']->shopify_id);
            $state->mutations[] = 'policy';
            $state->policy = $variant['inventoryPolicy'];

            return Http::response(['data' => ['productVariantsBulkUpdate' => [
                'productVariants' => [$variant], 'userErrors' => [],
            ]]]);
        }
        if (str_contains($query, 'mutation InventorySetQuantities')) {
            $quantity = $variables['input']['quantities'][0];
            expect($variables['input']['name'])->toBe('available')
                ->and($quantity['inventoryItemId'])->toBe($itemId)
                ->and($quantity['changeFromQuantity'])->toBe($state->stackQty);
            $state->mutations[] = 'quantity';
            $state->stackQty = $quantity['quantity'];

            return Http::response(['data' => ['inventorySetQuantities' => [
                'inventoryAdjustmentGroup' => ['createdAt' => now()->toISOString()], 'userErrors' => [],
            ]]]);
        }

        expect($query)->not->toContain('mutation');
        $isComponent = $variables['id'] === $records['component']->shopify_id;
        if ($isComponent && $state->failComponent) {
            return Http::response(['errors' => [['message' => 'Component inventory unavailable']]], 503);
        }
        $product = Product::query()->where('shopify_id', $variables['id'])->sole();
        $variant = $product->variants()->sole();
        $quantity = $isComponent ? $state->componentQty : $state->stackQty;

        return Http::response(['data' => ['product' => [
            'id' => $product->shopify_id,
            'status' => $isComponent ? $state->componentStatus : 'ACTIVE',
            'variants' => ['nodes' => [[
                'id' => $variant->shopify_id,
                'sku' => $variant->sku,
                'inventoryQuantity' => $quantity,
                'availableForSale' => ! $isComponent && $state->reportAvailableForSale
                    ? ! $state->tracked || $quantity > 0 || $state->policy === 'CONTINUE'
                    : null,
                'inventoryPolicy' => $isComponent ? 'DENY' : $state->policy,
                'inventoryItem' => [
                    'id' => $variant->shopify_inventory_item_id,
                    'tracked' => $isComponent || $state->tracked,
                    'inventoryLevels' => ['nodes' => [[
                        'location' => ['id' => 'gid://shopify/Location/1'],
                        'quantities' => [['name' => 'available', 'quantity' => $quantity]],
                    ]]],
                ],
            ]]],
        ]]]);
    });

    return $state;
}
