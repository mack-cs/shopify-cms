<?php

use App\Filament\Resources\ManualStockTransactionResource;
use App\Filament\Resources\ManualStockTransactionResource\Pages\CreateManualStockTransaction;
use App\Jobs\ProcessManualStockTransactionJob;
use App\Mail\ManualStockOrderAttentionMail;
use App\Mail\ManualStockOrderCompletedMail;
use App\Models\ManualStockTransaction;
use App\Models\NewProductDraft;
use App\Services\ManualStockTransactionService;
use App\Services\Shopify\ShopifyInventoryAdjustmentService;
use App\Services\Shopify\ShopifyRateLimitException;
use App\Services\Shopify\ShopifyUncertainMutationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(RefreshDatabase::class);
require_once __DIR__.'/../Support/InventoryAuthorizationFixture.php';
require_once __DIR__.'/../Support/ManualStockFixture.php';

beforeEach(function (): void {
    $this->user = inventoryAuthorizedUser();
    $this->actingAs($this->user);
    config(['manual_stock.throttle_jitter_seconds' => 0, 'manual_stock.batch_seconds' => 60]);
    ProcessManualStockTransactionJob::$executed = 0;
});

it('dispatches a background deduction when an immediate order is created and does not dispatch one for a deferred order', function (): void {
    Bus::fake();
    $product = manualStockProduct(manualStockImport('queue-create'), 'Queued Product', 'QUEUE1', 2101);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(6, 6));
    $shopify->shouldNotReceive('decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_PROCESS)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('orderLines', [[
            'product_id' => $product->id,
            'variant_id' => $product->variants()->value('id'),
            'sku' => 'QUEUE1',
            'product_title' => 'Queued Product',
            'quantity' => 2,
            'last_valid_quantity' => 2,
        ]])
        ->call('create')
        ->assertHasNoErrors();

    $saved = ManualStockTransaction::query()->first();
    expect($saved->status)->toBe('queued')
        ->and($saved->workflowLabel())->toBe('Queued for Shopify deduction');
    Bus::assertDispatched(ProcessManualStockTransactionJob::class, 1);

    Bus::fake();
    $deferred = manualStockProduct(manualStockImport('queue-defer'), 'Deferred Queue', 'QUEUEDEF', 2102);
    Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_DEFERRED)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('orderLines', [[
            'product_id' => $deferred->id,
            'variant_id' => $deferred->variants()->value('id'),
            'sku' => 'QUEUEDEF',
            'product_title' => 'Deferred Queue',
            'quantity' => 1,
            'last_valid_quantity' => 1,
        ]])
        ->call('create')
        ->assertHasNoErrors();

    Bus::assertNotDispatched(ProcessManualStockTransactionJob::class);
    expect(ManualStockTransaction::query()->where('processing_mode', ManualStockTransaction::MODE_DEFERRED)->first()->status)->toBe('ready');
});

it('dispatches the background job when a deferred order is deducted later', function (): void {
    Bus::fake();
    $product = manualStockProduct(manualStockImport('queue-later'), 'Later Queue', 'QUEUELATER', 2103);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(4, 4));
    $shopify->shouldNotReceive('decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);
    $service = app(ManualStockTransactionService::class);
    $transaction = manualStockLive($product, 1);
    $transaction->update(['processing_mode' => ManualStockTransaction::MODE_DEFERRED]);
    $pending = $service->markPendingDeduction($service->prepare($transaction->fresh()));

    $service->queueOutstanding($pending->fresh(), $this->user->id, false, null);

    Bus::assertDispatched(ProcessManualStockTransactionJob::class, 1);
    expect($pending->fresh()->status)->toBe('queued');
});

it('reports progress from inventory lines, including stack components, and polls only while processing', function (): void {
    $import = manualStockImport('queue-progress');
    $componentA = manualStockProduct($import, 'Queue Component A', 'QCOMPA', 2104);
    $componentB = manualStockProduct($import, 'Queue Component B', 'QCOMPB', 2105);
    $stack = manualStockProduct($import, 'Queue Stack', 'QSTACK', 2106);
    NewProductDraft::create([
        'title' => $stack->title, 'handle' => $stack->handle, 'shopify_id' => $stack->shopify_id, 'sku' => 'QSTACK',
        'bundle_product_ids' => [$componentA->id, $componentB->id],
        'bundle_component_quantities' => [
            ['product_id' => $componentA->id, 'quantity' => 2],
            ['product_id' => $componentB->id, 'quantity' => 1],
        ],
    ]);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(8, 8));
    $shopify->shouldReceive('decreaseOnHand')->once()->andReturn(['createdAt' => 'now']);
    $service = new ManualStockTransactionService($shopify);
    $transaction = manualStockLive($stack, 2);
    $prepared = $service->prepare($transaction);
    $prepared->impacts()->first()->update(['status' => 'completed']);
    $prepared->update(['status' => 'processing', 'inventory_update_status' => 'processing', 'deduction_heartbeat_at' => now()]);
    $progress = $prepared->fresh()->deductionProgress();

    expect($prepared->impacts)->toHaveCount(2)
        ->and($progress['total'])->toBe(2)
        ->and($progress['completed'])->toBe(1)
        ->and($progress['pending'])->toBe(1)
        ->and($progress['percent'])->toBe(50);

    $this->withoutMiddleware()->get(ManualStockTransactionResource::getUrl('view', ['record' => $prepared]))
        ->assertOk()
        ->assertSee('Your order has been created successfully. Shopify inventory deductions are being processed in the background.')
        ->assertSee('wire:poll.4s');

    $service->process($prepared->fresh());
    $completed = $prepared->fresh();
    expect($completed->status)->toBe('completed')
        ->and($completed->deductionProgress()['percent'])->toBe(100)
        ->and($completed->deductionIsActive())->toBeFalse();

    $this->withoutMiddleware()->get(ManualStockTransactionResource::getUrl('view', ['record' => $completed]))
        ->assertOk()
        ->assertDontSee('wire:poll.4s');
});

it('processes a large order in batches and continues until every line is deducted once', function (): void {
    config(['manual_stock.batch_limit' => 2]);
    $import = manualStockImport('queue-large');
    $transaction = ManualStockTransaction::create([
        'transaction_type' => 'direct_order',
        'processing_mode' => ManualStockTransaction::MODE_PROCESS,
        'recipient_name' => 'Recipient',
        'transaction_date' => now(),
    ]);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(20, 20));
    $shopify->shouldReceive('decreaseOnHand')->times(5)->andReturn(['createdAt' => 'now']);
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);
    foreach (range(1, 5) as $index) {
        $product = manualStockProduct($import, "Large {$index}", "LARGE{$index}", 2200 + $index);
        $transaction->items()->create(['product_id' => $product->id, 'product_title' => $product->title, 'sku' => "LARGE{$index}", 'quantity' => 1]);
    }
    $service = app(ManualStockTransactionService::class);
    $service->queueOutstanding($transaction->fresh(), $this->user->id, false, null);

    $saved = $transaction->fresh();
    expect(ProcessManualStockTransactionJob::$executed)->toBe(3)
        ->and($saved->status)->toBe('completed')
        ->and($saved->impacts)->toHaveCount(5)
        ->and($saved->impacts->where('status', 'completed'))->toHaveCount(5)
        ->and($saved->deductionProgress()['percent'])->toBe(100);
});

it('pauses on Shopify rate limits, keeps completed lines, and emails once after recovery', function (): void {
    Mail::fake();
    config(['manual_stock.batch_limit' => 1]);
    $import = manualStockImport('queue-throttle');
    $first = manualStockProduct($import, 'Throttle First', 'THROTTLE1', 2301);
    $second = manualStockProduct($import, 'Throttle Second', 'THROTTLE2', 2302);
    $transaction = manualStockLive($first, 1);
    $transaction->items()->create(['product_id' => $second->id, 'product_title' => $second->title, 'sku' => 'THROTTLE2', 'quantity' => 1]);
    $calls = 0;
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(10, 10));
    $shopify->shouldReceive('decreaseOnHand')->times(3)->andReturnUsing(function () use (&$calls) {
        $calls++;
        if ($calls === 2) {
            throw new ShopifyRateLimitException(7);
        }

        return ['changes' => [['name' => 'on_hand', 'quantityAfterChange' => 9]]];
    });
    $service = new ManualStockTransactionService($shopify);
    $prepared = $service->prepare($transaction);
    $firstBatch = $service->processQueuedBatch($prepared->id, $this->user->id);

    expect($firstBatch['continue'])->toBeTrue()
        ->and($firstBatch['delay'])->toBe(0)
        ->and($prepared->fresh()->impacts()->where('status', 'completed')->count())->toBe(1);
    Mail::assertNothingSent();

    $throttled = $service->processQueuedBatch($prepared->id, $this->user->id);
    expect($throttled['continue'])->toBeTrue()
        ->and($throttled['delay'])->toBe(7)
        ->and($prepared->fresh()->inventory_update_status)->toBe('throttled')
        ->and($prepared->fresh()->workflowLabel())->toBe('Waiting for Shopify API capacity')
        ->and($prepared->fresh()->impacts()->where('status', 'completed')->count())->toBe(1);

    $finished = $service->processQueuedBatch($prepared->id, $this->user->id);
    expect($finished['continue'])->toBeFalse()
        ->and($prepared->fresh()->status)->toBe('completed');
    Mail::assertSent(ManualStockOrderCompletedMail::class, 1);

    $service->processQueuedBatch($prepared->id, $this->user->id);
    Mail::assertSent(ManualStockOrderCompletedMail::class, 1);
    Mail::assertNotSent(ManualStockOrderAttentionMail::class);
});

it('replays an uncertain adjustment with the same idempotency key and does not trust a quantity match alone', function (): void {
    Mail::fake();
    $product = manualStockProduct(manualStockImport('queue-uncertain'), 'Uncertain Product', 'UNSURE1', 2303);
    $keys = [];
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(6, 6));
    $shopify->shouldReceive('decreaseOnHand')->twice()->andReturnUsing(function ($variant, $qty, $uri, $key) use (&$keys) {
        $keys[] = $key;
        if (count($keys) === 1) {
            throw new ShopifyUncertainMutationException;
        }

        return ['changes' => [['name' => 'on_hand', 'quantityAfterChange' => 5]]];
    });
    $service = new ManualStockTransactionService($shopify);
    $prepared = $service->prepare(manualStockLive($product, 1));
    $prepared->update(['reference_number' => 'UNSURE-1', 'created_by' => $this->user->id]);
    $outcome = $service->processQueuedBatch($prepared->id, $this->user->id);

    expect($keys)->toHaveCount(2)
        ->and($keys[0])->toBe($keys[1])
        ->and($outcome['continue'])->toBeFalse()
        ->and($prepared->fresh()->status)->toBe('completed')
        ->and($prepared->fresh()->impacts->first()->on_hand_after)->toBe(5);
    Mail::assertNotSent(ManualStockOrderAttentionMail::class);
});

it('pauses an uncertain adjustment when the idempotent replay is also uncertain', function (): void {
    Mail::fake();
    config(['inventory_monitor.notification_cc' => ['team@example.com']]);
    $product = manualStockProduct(manualStockImport('queue-uncertain-pause'), 'Uncertain Pause', 'UNSURE2', 2313);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(4, 4));
    $shopify->shouldReceive('decreaseOnHand')->twice()->andThrow(new ShopifyUncertainMutationException);
    $service = new ManualStockTransactionService($shopify);
    $prepared = $service->prepare(manualStockLive($product, 1));
    $prepared->update(['reference_number' => 'UNSURE-2', 'created_by' => $this->user->id]);

    $service->processQueuedBatch($prepared->id, $this->user->id);
    $service->processQueuedBatch($prepared->id, $this->user->id);

    expect($prepared->fresh()->status)->toBe('needs_attention')
        ->and($prepared->fresh()->impacts->first()->status)->toBe('uncertain');
    Mail::assertSent(ManualStockOrderAttentionMail::class, 1);
    Mail::assertSent(ManualStockOrderAttentionMail::class, function (ManualStockOrderAttentionMail $mail): bool {
        return $mail->hasTo($this->user->email) && ! $mail->hasCc('team@example.com');
    });
});

it('does not replay an uncertain adjustment after Shopify idempotency retention can expire', function (): void {
    $product = manualStockProduct(manualStockImport('queue-retention'), 'Retention Product', 'RETAIN1', 2314);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(9, 9));
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);
    $prepared = $service->prepare(manualStockLive($product, 1));
    $impact = $prepared->impacts->first();
    $impact->update([
        'status' => 'uncertain',
        'on_hand_before' => 9,
        'expected_on_hand_after' => 8,
        'mutation_attempted_at' => now()->subHours(24),
        'error_message' => 'uncertain',
    ]);
    $prepared->update(['status' => 'processing', 'inventory_update_status' => 'processing']);

    $outcome = $service->processQueuedBatch($prepared->id, $this->user->id);

    expect($outcome['continue'])->toBeFalse()
        ->and($prepared->fresh()->status)->toBe('needs_attention')
        ->and($prepared->fresh()->last_error)->toContain('idempotency retention');
});

it('pauses a background deduction when on-hand inventory would become negative', function (): void {
    Mail::fake();
    $product = manualStockProduct(manualStockImport('queue-auth'), 'Auth Product', 'AUTHQ1', 2304);
    $reads = 0;
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturnUsing(function () use (&$reads) {
        $reads++;

        return $reads === 1 ? manualStockLevels(5, 5) : manualStockLevels(0, 0);
    });
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);
    $prepared = $service->prepare(manualStockLive($product, 2));
    $outcome = $service->processQueuedBatch($prepared->id, $this->user->id);

    expect($outcome['continue'])->toBeFalse()
        ->and($prepared->fresh()->status)->toBe('needs_attention')
        ->and($prepared->fresh()->last_error)->toContain(ManualStockTransaction::ON_HAND_BLOCKED)
        ->and($prepared->fresh()->workflowLabel())->toBe('Shopify on-hand inventory is insufficient');
    Mail::assertSent(ManualStockOrderAttentionMail::class, 1);
    Mail::assertNotSent(ManualStockOrderCompletedMail::class);
});

it('does not run a second order while the shared Shopify lock is held', function (): void {
    $first = manualStockProduct(manualStockImport('queue-lock-a'), 'Lock A', 'LOCKA', 2305);
    $second = manualStockProduct(manualStockImport('queue-lock-b'), 'Lock B', 'LOCKB', 2306);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(4, 4));
    $shopify->shouldReceive('decreaseOnHand')->twice()->andReturn(['createdAt' => 'now']);
    $service = new ManualStockTransactionService($shopify);
    $orderA = $service->prepare(manualStockLive($first, 1));
    $orderB = $service->prepare(manualStockLive($second, 1));
    $lock = Cache::lock('manual-stock-shopify', 30);
    expect($lock->get())->toBeTrue();

    $blocked = $service->processQueuedBatch($orderB->id, $this->user->id);
    expect($blocked['continue'])->toBeTrue()
        ->and($blocked['delay'])->toBe(15)
        ->and($blocked['owner'])->toBeTrue()
        ->and($orderB->fresh()->impacts->first()->status)->not->toBe('completed');

    $lock->release();
    expect($service->processQueuedBatch($orderA->id, $this->user->id)['continue'])->toBeFalse()
        ->and($service->processQueuedBatch($orderB->id, $this->user->id)['continue'])->toBeFalse()
        ->and($orderA->fresh()->status)->toBe('completed')
        ->and($orderB->fresh()->status)->toBe('completed');
});

it('resumes a stale processing order without waiting for a manual retry', function (): void {
    $product = manualStockProduct(manualStockImport('queue-stale'), 'Stale Queue', 'STALEQ', 2307);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(3, 3));
    $shopify->shouldReceive('decreaseOnHand')->once()->andReturn(['createdAt' => 'now']);
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);
    $service = app(ManualStockTransactionService::class);
    $prepared = $service->prepare(manualStockLive($product, 1));
    $prepared->update([
        'status' => 'processing',
        'inventory_update_status' => 'processing',
        'deduction_heartbeat_at' => now()->subMinutes(10),
    ]);

    expect($service->recoverStaleTransactions())->toBe(1)
        ->and($prepared->fresh()->status)->toBe('completed');
});

it('stops automatic interruption recovery after repeated worker failures', function (): void {
    Bus::fake();
    $product = manualStockProduct(manualStockImport('queue-interrupt'), 'Interrupt Product', 'INTERRUPT1', 2308);
    $transaction = manualStockLive($product, 1);
    $transaction->update(['status' => 'processing', 'inventory_update_status' => 'processing']);
    $service = app(ManualStockTransactionService::class);

    foreach (range(1, 9) as $attempt) {
        $service->recoverInterrupted($transaction->id, $this->user->id);
    }

    expect($transaction->fresh()->status)->toBe('needs_attention')
        ->and($transaction->fresh()->last_error)->toContain('interrupted repeatedly');
    Bus::assertDispatched(ProcessManualStockTransactionJob::class, 1);
});

it('does not dispatch a recovery job while the order lock is still held', function (): void {
    Bus::fake();
    $product = manualStockProduct(manualStockImport('queue-lock-stale'), 'Locked Stale', 'LOCKSTALE', 2315);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(3, 3));
    $shopify->shouldNotReceive('decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);
    $service = app(ManualStockTransactionService::class);
    $prepared = $service->prepare(manualStockLive($product, 1));
    $prepared->update([
        'status' => 'processing',
        'inventory_update_status' => 'processing',
        'deduction_heartbeat_at' => now()->subMinutes(10),
    ]);
    $lock = Cache::lock('manual-stock-tx-'.$prepared->id, 210);
    expect($lock->get())->toBeTrue();

    expect($service->recoverStaleTransactions())->toBe(0);
    Bus::assertNotDispatched(ProcessManualStockTransactionJob::class);
    $lock->release();
});

it('processes one hundred deduction lines, including shared stack components, once each', function (): void {
    Mail::fake();
    config(['manual_stock.batch_limit' => 20]);
    $import = manualStockImport('queue-hundred');
    $transaction = ManualStockTransaction::create([
        'transaction_type' => 'direct_order',
        'processing_mode' => ManualStockTransaction::MODE_PROCESS,
        'recipient_name' => 'Recipient',
        'reference_number' => 'HUNDRED-1',
        'transaction_date' => now(),
        'created_by' => $this->user->id,
    ]);
    $shared = manualStockProduct($import, 'Shared Hundred', 'HSHARED', 3000);
    $onlyA = manualStockProduct($import, 'Only A', 'HONLYA', 3001);
    $onlyB = manualStockProduct($import, 'Only B', 'HONLYB', 3002);
    $stackA = manualStockProduct($import, 'Hundred Stack A', 'HSTACKA', 3003);
    $stackB = manualStockProduct($import, 'Hundred Stack B', 'HSTACKB', 3004);
    NewProductDraft::create([
        'title' => $stackA->title, 'handle' => $stackA->handle, 'shopify_id' => $stackA->shopify_id, 'sku' => 'HSTACKA',
        'bundle_product_ids' => [$shared->id, $onlyA->id],
        'bundle_component_quantities' => [
            ['product_id' => $shared->id, 'quantity' => 1],
            ['product_id' => $onlyA->id, 'quantity' => 1],
        ],
    ]);
    NewProductDraft::create([
        'title' => $stackB->title, 'handle' => $stackB->handle, 'shopify_id' => $stackB->shopify_id, 'sku' => 'HSTACKB',
        'bundle_product_ids' => [$shared->id, $onlyB->id],
        'bundle_component_quantities' => [
            ['product_id' => $shared->id, 'quantity' => 2],
            ['product_id' => $onlyB->id, 'quantity' => 1],
        ],
    ]);
    foreach (range(1, 97) as $index) {
        $product = manualStockProduct($import, "Hundred {$index}", "HUND{$index}", 3100 + $index);
        $transaction->items()->create(['product_id' => $product->id, 'product_title' => $product->title, 'sku' => "HUND{$index}", 'quantity' => 1]);
    }
    $transaction->items()->create(['product_id' => $stackA->id, 'product_title' => $stackA->title, 'sku' => 'HSTACKA', 'quantity' => 1]);
    $transaction->items()->create(['product_id' => $stackB->id, 'product_title' => $stackB->title, 'sku' => 'HSTACKB', 'quantity' => 1]);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(50, 50));
    $shopify->shouldReceive('decreaseOnHand')->times(100)->andReturn(['changes' => [['name' => 'on_hand', 'quantityAfterChange' => 49]]]);
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    app(ManualStockTransactionService::class)->queueOutstanding($transaction->fresh(), $this->user->id, false, null);

    $saved = $transaction->fresh();
    $sharedImpact = $saved->impacts->firstWhere('sku', 'HSHARED');
    expect($saved->impacts)->toHaveCount(100)
        ->and($saved->impacts->where('status', 'completed'))->toHaveCount(100)
        ->and($saved->status)->toBe('completed')
        ->and($sharedImpact->quantity_required)->toBe(3);
    Mail::assertSent(ManualStockOrderCompletedMail::class, 1);
    Mail::assertNotSent(ManualStockOrderAttentionMail::class);
});

it('ignores a second dispatch for the same order while one deduction job is already queued', function (): void {
    Bus::fake();
    $service = app(ManualStockTransactionService::class);

    expect($service->dispatchDeduction(44, 1))->toBeTrue()
        ->and($service->dispatchDeduction(44, 1))->toBeFalse();
    Bus::assertDispatched(ProcessManualStockTransactionJob::class, 1);
});
