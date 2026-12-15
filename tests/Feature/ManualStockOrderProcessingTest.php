<?php

use App\Filament\Resources\ManualStockTransactionResource\Pages\CreateManualStockTransaction;
use App\Filament\Resources\ManualStockTransactionResource\Pages\ListManualStockTransactions;
use App\Jobs\ProcessManualStockTransactionJob;
use App\Models\ManualStockTransaction;
use App\Models\NewProductDraft;
use App\Services\ManualStockTransactionService;
use App\Services\Shopify\ShopifyInventoryAdjustmentService;
use Filament\Forms\Components\Radio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);
require_once __DIR__.'/../Support/InventoryAuthorizationFixture.php';
require_once __DIR__.'/../Support/ManualStockFixture.php';

beforeEach(function () {
    $this->actingAs(inventoryAuthorizedUser());
});

function processingOrderLines(int $productId, ?int $variantId, string $sku, string $title, int $quantity): array
{
    return [[
        'product_id' => $productId,
        'variant_id' => $variantId,
        'sku' => $sku,
        'product_title' => $title,
        'quantity' => $quantity,
        'last_valid_quantity' => $quantity,
    ]];
}

it('starts with no processing option and rejects a missing or invalid choice', function (): void {
    $product = manualStockProduct(manualStockImport('processing-required'), 'Required Product', 'REQ1', 1301);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(4, 4));
    $shopify->shouldNotReceive('decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    $component = Livewire::test(CreateManualStockTransaction::class);
    $radio = $component->instance()->form->getComponent('data.processing_mode')
        ?? $component->instance()->form->getComponent('processing_mode');

    expect($component->get('data.processing_mode'))->toBeNull()
        ->and($radio)->toBeInstanceOf(Radio::class)
        ->and($radio->getOptions())->toBe(ManualStockTransaction::PROCESSING_OPTIONS);

    $component->assertSee('Update CMS and deduct Shopify inventory')
        ->assertSee('Update CMS only – deduct Shopify inventory later')
        ->assertSee('Create order')
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('orderLines', processingOrderLines($product->id, $product->variants()->value('id'), 'REQ1', 'Required Product', 1))
        ->call('create')
        ->assertHasErrors(['data.processing_mode'])
        ->assertSee('Please select an order processing option.');

    expect(ManualStockTransaction::query()->count())->toBe(0);

    $component->set('data.processing_mode', ManualStockTransaction::MODE_PROCESS)
        ->assertSet('data.processing_mode', ManualStockTransaction::MODE_PROCESS)
        ->set('data.processing_mode', ManualStockTransaction::MODE_DEFERRED)
        ->assertSet('data.processing_mode', ManualStockTransaction::MODE_DEFERRED)
        ->assertSee('Create order')
        ->set('data.processing_mode', ManualStockTransaction::MODE_HISTORICAL)
        ->assertSee('Create historical order')
        ->set('data.processing_mode', ManualStockTransaction::MODE_PROCESS)
        ->assertSee('Create & deduct inventory')
        ->set('data.processing_mode', 'not-a-real-mode')
        ->call('create')
        ->assertHasErrors(['data.processing_mode']);

    expect(ManualStockTransaction::query()->count())->toBe(0);

    $exception = null;
    try {
        app(ManualStockTransactionService::class)->assertProcessingMode(null);
    } catch (ValidationException $caught) {
        $exception = $caught;
    }
    expect($exception)->toBeInstanceOf(ValidationException::class)
        ->and($exception->errors()['processing_mode'][0])->toBe('Please select an order processing option.');
});

it('creates an order and deducts Shopify inventory in one submission when stock is sufficient', function (): void {
    $product = manualStockProduct(manualStockImport('processing-now'), 'Immediate Product', 'NOW1', 1302);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(6, 6));
    $shopify->shouldReceive('decreaseOnHand')->once()->withArgs(fn ($variant, $qty): bool => $variant->sku === 'NOW1' && $qty === 2)->andReturn(['createdAt' => 'now']);
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_PROCESS)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('orderLines', processingOrderLines($product->id, $product->variants()->value('id'), 'NOW1', 'Immediate Product', 2))
        ->call('create')
        ->assertHasNoErrors();

    $saved = ManualStockTransaction::query()->first();
    expect($saved->status)->toBe('completed')
        ->and($saved->inventory_update_status)->toBe('completed')
        ->and($saved->is_historical)->toBeFalse()
        ->and($saved->workflowLabel())->toBe('Successfully completed Shopify deduction');
});

it('blocks immediate processing when Shopify inventory cannot be read', function (): void {
    $product = manualStockProduct(manualStockImport('processing-lookup'), 'Lookup Product', 'LOOK1', 1303);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andThrow(new RuntimeException('lookup failed'));
    $shopify->shouldNotReceive('decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_PROCESS)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('orderLines', processingOrderLines($product->id, $product->variants()->value('id'), 'LOOK1', 'Lookup Product', 1))
        ->call('create')
        ->assertHasErrors();

    expect(ManualStockTransaction::query()->count())->toBe(0);
});

it('keeps the order and does not open another form when deduction fails after the order is saved', function (): void {
    $product = manualStockProduct(manualStockImport('processing-after-save'), 'After Save', 'AFTER1', 1304);
    $reads = 0;
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturnUsing(function () use (&$reads) {
        $reads++;
        if ($reads >= 3) {
            throw new RuntimeException('lookup failed');
        }

        return manualStockLevels(8, 8);
    });
    $shopify->shouldNotReceive('decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    $component = Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_PROCESS)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('orderLines', processingOrderLines($product->id, $product->variants()->value('id'), 'AFTER1', 'After Save', 1))
        ->call('createAnother');

    $saved = ManualStockTransaction::query()->first();
    expect(ManualStockTransaction::query()->count())->toBe(1)
        ->and($saved->status)->not->toBe('completed')
        ->and($saved->inventory_update_status)->toBe('unverified')
        ->and($saved->workflowLabel())->not->toBe('Successfully completed Shopify deduction')
        ->and($component->get('data.processing_mode'))->toBe(ManualStockTransaction::MODE_PROCESS);
});

it('saves a deferred order without deducting Shopify inventory or reusing confirmation', function (): void {
    $product = manualStockProduct(manualStockImport('processing-defer'), 'Deferred Product', 'DEFER1', 1305);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(1, 1));
    $shopify->shouldNotReceive('decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_DEFERRED)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('overrideConfirmed', true)
        ->set('confirmedFingerprint', 'stale-confirmation')
        ->set('orderLines', processingOrderLines($product->id, $product->variants()->value('id'), 'DEFER1', 'Deferred Product', 4))
        ->call('refreshOrderInventory')
        ->assertSee(ManualStockTransaction::ON_HAND_BLOCKED)
        ->assertSee('This order can still be saved without deducting Shopify inventory.')
        ->assertDontSee('Do you want to continue with negative inventory?')
        ->assertDontSee(ManualStockTransaction::OVERRIDE_CONFIRMATION)
        ->call('create')
        ->assertHasNoErrors();

    $saved = ManualStockTransaction::query()->first();
    expect($saved->status)->toBe('ready')
        ->and($saved->inventory_update_status)->toBe('pending')
        ->and($saved->is_historical)->toBeFalse()
        ->and($saved->inventory_override_authorised)->toBeFalse()
        ->and($saved->workflowLabel())->toBe('Pending Shopify deduction');
});

it('saves a deferred order when Shopify cannot be read', function (): void {
    $product = manualStockProduct(manualStockImport('processing-defer-down'), 'Deferred Down', 'DEFERDOWN', 1306);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andThrow(new RuntimeException('shopify down'));
    $shopify->shouldNotReceive('decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_DEFERRED)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('orderLines', processingOrderLines($product->id, $product->variants()->value('id'), 'DEFERDOWN', 'Deferred Down', 2))
        ->call('create')
        ->assertHasNoErrors();

    $saved = ManualStockTransaction::query()->first();
    expect($saved->inventory_update_status)->toBe('pending')
        ->and($saved->is_historical)->toBeFalse()
        ->and($saved->status)->toBe('ready');
});

it('resets the processing choice and confirmation when creating another order', function (): void {
    $product = manualStockProduct(manualStockImport('processing-another'), 'Another Product', 'AGAIN1', 1307);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(5, 5));
    $shopify->shouldNotReceive('decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    $component = Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_DEFERRED)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('overrideConfirmed', true)
        ->set('confirmedFingerprint', 'carry-over')
        ->set('orderLines', processingOrderLines($product->id, $product->variants()->value('id'), 'AGAIN1', 'Another Product', 1))
        ->call('createAnother')
        ->assertSet('overrideConfirmed', false)
        ->assertSet('confirmedFingerprint', null);

    expect($component->get('data.processing_mode'))->toBeNull()
        ->and(ManualStockTransaction::query()->count())->toBe(1)
        ->and(ManualStockTransaction::query()->first()->inventory_override_authorised)->toBeFalse();
});

it('records a historical order without a Shopify deduction or a pending status', function (): void {
    $product = manualStockProduct(manualStockImport('processing-historical'), 'Historical Product', 'HIST1', 1308);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldNotReceive('currentQuantities', 'decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_HISTORICAL)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('orderLines', processingOrderLines($product->id, $product->variants()->value('id'), 'HIST1', 'Historical Product', 3))
        ->call('refreshOrderInventory')
        ->assertDontSee('Insufficient Shopify inventory')
        ->assertDontSee('Do you want to continue with negative inventory?')
        ->assertDontSee(ManualStockTransaction::OVERRIDE_CONFIRMATION)
        ->call('create')
        ->assertHasNoErrors();

    $saved = ManualStockTransaction::query()->first();
    expect($saved->status)->toBe('completed')
        ->and($saved->is_historical)->toBeTrue()
        ->and($saved->inventory_update_status)->toBe('historical_no_adjustment')
        ->and($saved->workflowLabel())->toBe('Historical transaction')
        ->and($saved->inventory_override_authorised)->toBeFalse();

    $service = app(ManualStockTransactionService::class);
    expect(fn () => $service->markPendingDeduction($saved))->toThrow(RuntimeException::class)
        ->and(fn () => $service->deductOutstanding($saved->fresh(), inventoryAuthorizedUser()->id, true, 'fingerprint'))->toThrow(RuntimeException::class);
});

it('deducts a pending order later from a fresh on-hand read and blocks it when on-hand would become negative', function (): void {
    $user = inventoryAuthorizedUser();
    $product = manualStockProduct(manualStockImport('processing-later'), 'Later Product', 'LATER1', 1309);
    $blocked = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $blocked->shouldReceive('currentQuantities')->andReturn(manualStockLevels(1, 1));
    $blocked->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($blocked);
    $transaction = manualStockLive($product, 4);
    $transaction->update(['processing_mode' => ManualStockTransaction::MODE_DEFERRED]);
    $pending = $service->markPendingDeduction($service->prepare($transaction));
    $pending->update([
        'inventory_override_authorised' => true,
        'inventory_override_fingerprint' => 'old-confirmation',
        'inventory_override_snapshot' => [['variant_id' => 1, 'sku' => 'LATER1', 'quantity' => 4, 'available' => 1, 'on_hand' => 1, 'location_id' => 'gid://shopify/Location/1']],
    ]);

    expect(fn () => $service->deductOutstanding($pending->fresh(), $user->id, true, 'old-confirmation'))
        ->toThrow(ValidationException::class, ManualStockTransaction::ON_HAND_BLOCKED);
    expect($pending->fresh()->status)->toBe('needs_attention')
        ->and($pending->fresh()->impacts->where('status', 'completed'))->toHaveCount(0);

    $readyReads = 0;
    $ready = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $ready->shouldReceive('currentQuantities')->andReturnUsing(function () use (&$readyReads) {
        $readyReads++;

        return $readyReads < 3 ? manualStockLevels(8, 10) : manualStockLevels(4, 6);
    });
    $ready->shouldReceive('decreaseOnHand')->once()->withArgs(function ($variant, $qty, $uri, $key, $location, $expected): bool {
        return $variant->sku === 'LATER1' && $qty === 4 && $expected === 10;
    })->andReturn(['changes' => [['name' => 'on_hand', 'quantityAfterChange' => 6]]]);
    $result = (new ManualStockTransactionService($ready))->deductOutstanding($pending->fresh(), $user->id, false, null);

    expect($result->status)->toBe('completed')
        ->and($result->impacts->first()->quantity_required)->toBe(4)
        ->and($result->impacts->first()->on_hand_after)->toBe(6)
        ->and($result->workflowLabel())->toBe('Successfully completed Shopify deduction');
});

it('asks for a new confirmation when Shopify inventory changes before a deferred deduction', function (): void {
    $user = inventoryAuthorizedUser();
    $product = manualStockProduct(manualStockImport('processing-stale'), 'Stale Product', 'STALE1', 1310);
    $reads = 0;
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturnUsing(function () use (&$reads) {
        $reads++;

        return manualStockLevels($reads === 1 ? 2 : 0, $reads === 1 ? 2 : 0);
    });
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);
    $prepared = $service->prepare(manualStockLive($product, 4));
    $prepared->update(['processing_mode' => ManualStockTransaction::MODE_DEFERRED]);
    $fingerprint = $service->fingerprint($service->overrideSnapshot($prepared));

    expect(fn () => $service->deductOutstanding($prepared->fresh(), $user->id, true, $fingerprint))
        ->toThrow(ValidationException::class, ManualStockTransaction::ON_HAND_BLOCKED);
    expect($prepared->fresh()->status)->toBe('needs_attention');
});

it('retries only the outstanding row after a partial Shopify failure', function (): void {
    $user = inventoryAuthorizedUser();
    $import = manualStockImport('processing-partial');
    $first = manualStockProduct($import, 'Partial First', 'PART1', 1311);
    $second = manualStockProduct($import, 'Partial Second', 'PART2', 1312);
    $transaction = manualStockLive($first, 1);
    $transaction->items()->create(['product_id' => $second->id, 'product_title' => $second->title, 'sku' => 'PART2', 'quantity' => 1]);
    $secondAttempts = 0;
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(10, 10));
    $shopify->shouldReceive('decreaseOnHand')->withArgs(fn ($variant) => $variant->sku === 'PART1')->once()->andReturn(['createdAt' => 'now']);
    $shopify->shouldReceive('decreaseOnHand')->withArgs(fn ($variant) => $variant->sku === 'PART2')->twice()->andReturnUsing(function () use (&$secondAttempts) {
        $secondAttempts++;
        if ($secondAttempts === 1) {
            throw new RuntimeException('Shopify unavailable');
        }

        return ['createdAt' => 'now'];
    });
    $service = new ManualStockTransactionService($shopify);
    $partial = $service->process($service->prepare($transaction));

    expect($partial->status)->toBe('partially_failed');

    $retried = $service->deductOutstanding($partial->fresh(), $user->id, false, null);
    $again = $service->deductOutstanding($retried->fresh(), $user->id, false, null);

    expect($retried->status)->toBe('completed')
        ->and($again->status)->toBe('completed')
        ->and($again->impacts->where('status', 'completed'))->toHaveCount(2)
        ->and($again->impacts->firstWhere('sku', 'PART1')->attempts)->toBe(1);
});

it('deducts combined stack component demand when a deferred order is processed later', function (): void {
    $user = inventoryAuthorizedUser();
    $import = manualStockImport('processing-stack');
    $component = manualStockProduct($import, 'Processing Component', 'PCOMP', 1313);
    $stack = manualStockProduct($import, 'Processing Stack', 'PSTACK', 1314);
    NewProductDraft::create(['title' => $stack->title, 'handle' => $stack->handle, 'shopify_id' => $stack->shopify_id, 'sku' => 'PSTACK',
        'bundle_product_ids' => [$component->id], 'bundle_component_quantities' => [['product_id' => $component->id, 'quantity' => 2]]]);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(10, 10));
    $shopify->shouldReceive('decreaseOnHand')->once()->withArgs(fn ($variant, $qty): bool => $variant->sku === 'PCOMP' && $qty === 4)->andReturn(['createdAt' => 'now']);
    $service = new ManualStockTransactionService($shopify);
    $transaction = manualStockLive($stack, 2);
    $transaction->update(['processing_mode' => ManualStockTransaction::MODE_DEFERRED]);
    $pending = $service->markPendingDeduction($transaction->fresh());
    $result = $service->deductOutstanding($pending, $user->id, false, null);

    expect($result->status)->toBe('completed')
        ->and($result->impacts)->toHaveCount(1)
        ->and($result->impacts->first()->sku)->toBe('PCOMP')
        ->and($result->impacts->first()->quantity_required)->toBe(4);
});

it('shows insufficient products on the later deduction action and deducts only after confirmation', function (): void {
    $product = manualStockProduct(manualStockImport('processing-action'), 'Action Product', 'ACTION1', 1315);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(1, 1));
    $shopify->shouldNotReceive('decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);
    $service = app(ManualStockTransactionService::class);
    $transaction = manualStockLive($product, 3);
    $transaction->update(['processing_mode' => ManualStockTransaction::MODE_DEFERRED]);
    $pending = $service->markPendingDeduction($service->prepare($transaction->fresh()));

    Livewire::test(ListManualStockTransactions::class)
        ->mountTableAction('process', $pending)
        ->assertSee(ManualStockTransaction::ON_HAND_BLOCKED)
        ->assertSee('ACTION1')
        ->assertSee('shortfall')
        ->callMountedTableAction(['on_hand_blocked' => '1'])
        ->assertHasNoTableActionErrors();

    expect($pending->fresh()->status)->not->toBe('completed')
        ->and($pending->fresh()->impacts->where('status', 'completed'))->toHaveCount(0);
});

it('queues a confirmed order when submission rechecks the same Shopify inventory', function (): void {
    Queue::fake();
    $product = manualStockProduct(manualStockImport('processing-same-stock'), 'Same Stock', 'SAME1', 1316);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(8, 10));
    $shopify->shouldNotReceive('decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_PROCESS)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('orderLines', processingOrderLines($product->id, $product->variants()->value('id'), 'SAME1', 'Same Stock', 4))
        ->call('refreshOrderInventory')
        ->set('orderLines.0.quantity', '4')
        ->set('data.processing_mode', ManualStockTransaction::MODE_PROCESS)
        ->call('refreshOrderInventory')
        ->call('create')
        ->assertHasNoErrors();

    $saved = ManualStockTransaction::query()->with('impacts')->first();
    expect(ManualStockTransaction::query()->count())->toBe(1)
        ->and($saved->status)->toBe('queued')
        ->and($saved->inventory_update_status)->toBe('queued')
        ->and($saved->inventory_override_authorised)->toBeFalse()
        ->and($saved->items)->toHaveCount(1)
        ->and($saved->impacts->first()->quantity_required)->toBe(4)
        ->and($saved->impacts->first()->status)->toBe('pending');

    Queue::assertPushed(ProcessManualStockTransactionJob::class, 1);
});

it('blocks an immediate order while on-hand inventory is short and allows it after a refresh', function (): void {
    $product = manualStockProduct(manualStockImport('processing-changed-stock'), 'Changed Stock', 'CHANGE1', 1317);
    $available = 1;
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturnUsing(function () use (&$available): array {
        return manualStockLevels($available, $available);
    });
    $shopify->shouldReceive('decreaseOnHand')->once()->andReturn(['createdAt' => 'now']);
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    $component = Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_PROCESS)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('orderLines', processingOrderLines($product->id, $product->variants()->value('id'), 'CHANGE1', 'Changed Stock', 4))
        ->call('refreshOrderInventory')
        ->assertSee(ManualStockTransaction::ON_HAND_BLOCKED)
        ->assertSee('Shortfall');

    $available = 0;
    $component->call('create')
        ->assertHasErrors(['inventory' => ManualStockTransaction::ON_HAND_BLOCKED]);

    expect(ManualStockTransaction::query()->count())->toBe(0);

    $available = 10;
    $component->call('refreshOrderInventory')
        ->assertDontSee(ManualStockTransaction::ON_HAND_BLOCKED)
        ->call('create')
        ->assertHasNoErrors();

    expect(ManualStockTransaction::query()->count())->toBe(1)
        ->and(ManualStockTransaction::query()->first()->status)->toBe('completed');
});
