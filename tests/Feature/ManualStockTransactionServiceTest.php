<?php

use App\Contracts\ShopifyGraphqlGateway;
use App\Filament\Resources\ManualStockTransactionResource;
use App\Models\ChangeLog;
use App\Models\ManualStockTransaction;
use App\Models\NewProductDraft;
use App\Services\ManualStockTransactionService;
use App\Services\Shopify\ShopifyInventoryAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);
require_once __DIR__.'/../Support/InventoryAuthorizationFixture.php';
require_once __DIR__.'/../Support/ManualStockFixture.php';
beforeEach(function () {
    $this->actingAs(inventoryAuthorizedUser());
});

it('records historical transactions without calling Shopify', function (): void {
    $import = manualStockImport('manual-stock');
    $product = manualStockProduct($import, 'Direct Bracelet', 'DB1', 101);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldNotReceive('currentQuantities', 'decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);

    $transaction = $service->prepare(historicalTransaction([[$product, 3]]));
    $result = $service->process($transaction);

    expect($result->status)->toBe('completed')
        ->and($result->inventory_update_status)->toBe('historical_no_adjustment')
        ->and($result->impacts)->toHaveCount(1)
        ->and($result->impacts->first()->quantity_required)->toBe(3);
});

it('expands stacks and aggregates shared component quantities', function (): void {
    $import = manualStockImport('manual-stack');
    $component = manualStockProduct($import, 'Shared Component', 'COMP1', 201);
    $stackA = manualStockProduct($import, 'Stack A', 'STACKA', 202);
    $stackB = manualStockProduct($import, 'Stack B', 'STACKB', 203);
    foreach ([[$stackA, 2], [$stackB, 3]] as [$stack, $each]) {
        NewProductDraft::create(['title' => $stack->title, 'handle' => $stack->handle, 'shopify_id' => $stack->shopify_id, 'sku' => $stack->variants()->value('sku'),
            'bundle_product_ids' => [$component->id], 'bundle_component_quantities' => [['product_id' => $component->id, 'quantity' => $each]]]);
    }
    $service = new ManualStockTransactionService(Mockery::mock(ShopifyInventoryAdjustmentService::class));
    $result = $service->prepare(historicalTransaction([[$stackA, 4], [$stackB, 2]]));

    expect($result->impacts)->toHaveCount(1)
        ->and($result->impacts->first()->sku)->toBe('COMP1')
        ->and($result->impacts->first()->quantity_required)->toBe(14)
        ->and($result->impacts->first()->sources)->toHaveCount(2);
});

it('is idempotent when a completed historical transaction is processed twice', function (): void {
    $import = manualStockImport('manual-idempotent');
    $product = manualStockProduct($import, 'Gift', 'GIFT1', 301);
    $service = new ManualStockTransactionService(Mockery::mock(ShopifyInventoryAdjustmentService::class));
    $transaction = $service->process($service->prepare(historicalTransaction([[$product, 1]])));
    $again = $service->process($transaction);
    expect($again->status)->toBe('completed')->and($again->impacts)->toHaveCount(1);
});

it('preflights available stock and deducts Shopify on hand exactly once', function (): void {
    $product = manualStockProduct(manualStockImport('manual-live'), 'Live Gift', 'LIVE1', 401);
    $transaction = ManualStockTransaction::create(['transaction_type' => 'complimentary', 'processing_mode' => ManualStockTransaction::MODE_PROCESS,
        'recipient_name' => 'Recipient', 'transaction_date' => now()]);
    $transaction->items()->create(['product_id' => $product->id, 'product_title' => $product->title, 'quantity' => 2]);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->times(3)->andReturn(
        ['location_id' => 'gid://shopify/Location/1', 'available' => 5, 'on_hand' => 7, 'committed' => 2],
        ['location_id' => 'gid://shopify/Location/1', 'available' => 5, 'on_hand' => 7, 'committed' => 2],
        ['location_id' => 'gid://shopify/Location/1', 'available' => 3, 'on_hand' => 5, 'committed' => 2],
    );
    $shopify->shouldReceive('decreaseOnHand')->once()->withArgs(fn ($variant, $qty) => $variant->sku === 'LIVE1' && $qty === 2)->andReturn(['createdAt' => now()->toIso8601String()]);
    $service = new ManualStockTransactionService($shopify);
    $result = $service->process($service->prepare($transaction));
    $again = $service->process($result);

    expect($result->status)->toBe('completed')->and($again->status)->toBe('completed')
        ->and($result->impacts->first()->on_hand_after)->toBe(5)
        ->and($product->variants()->first()->fresh()->current_on_hand_quantity)->toBe(5);
});

it('blocks the entire transaction when current Shopify available stock is insufficient', function (): void {
    $product = manualStockProduct(manualStockImport('manual-short'), 'Short Product', 'SHORT1', 501);
    $transaction = ManualStockTransaction::create(['transaction_type' => 'other', 'processing_mode' => ManualStockTransaction::MODE_PROCESS,
        'recipient_name' => 'Test', 'transaction_date' => now()]);
    $transaction->items()->create(['product_id' => $product->id, 'product_title' => $product->title, 'quantity' => 4]);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->once()->andReturn(['location_id' => 'loc-1', 'available' => 2, 'on_hand' => 2, 'committed' => 0]);
    $shopify->shouldNotReceive('decreaseOnHand');
    $result = (new ManualStockTransactionService($shopify))->prepare($transaction);
    expect($result->status)->toBe('needs_attention')->and($result->last_error)->toContain(ManualStockTransaction::ON_HAND_BLOCKED)->and($result->last_error)->toContain('SHORT1 on hand 2, requested 4, shortfall 2');
});

it('records a Shopify failure per impact without marking the transaction completed', function (): void {
    $import = manualStockImport('manual-partial');
    $first = manualStockProduct($import, 'First Product', 'FIRST1', 601);
    $second = manualStockProduct($import, 'Second Product', 'SECOND1', 602);
    $transaction = ManualStockTransaction::create(['transaction_type' => 'direct_order', 'processing_mode' => ManualStockTransaction::MODE_PROCESS,
        'recipient_name' => 'Test', 'transaction_date' => now()]);
    foreach ([[$first, 1], [$second, 1]] as [$product, $quantity]) {
        $transaction->items()->create(['product_id' => $product->id, 'product_title' => $product->title, 'quantity' => $quantity]);
    }
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(['location_id' => 'loc-1', 'available' => 10, 'on_hand' => 10, 'committed' => 0]);
    $shopify->shouldReceive('decreaseOnHand')->withArgs(fn ($variant) => $variant->sku === 'FIRST1')->once()->andReturn(['createdAt' => 'now']);
    $shopify->shouldReceive('decreaseOnHand')->withArgs(fn ($variant) => $variant->sku === 'SECOND1')->once()->andThrow(new RuntimeException('Shopify unavailable'));
    $result = (new ManualStockTransactionService($shopify))->process((new ManualStockTransactionService($shopify))->prepare($transaction));
    expect($result->status)->toBe('partially_failed')
        ->and($result->impacts->where('status', 'completed'))->toHaveCount(1)
        ->and($result->impacts->where('status', 'failed'))->toHaveCount(1);
});

it('renders the manual stock transaction detail page with component source arrays', function (): void {
    $user = inventoryAuthorizedUser();
    $product = manualStockProduct(manualStockImport('manual-view'), 'View Product', 'VIEW1', 701);
    $service = new ManualStockTransactionService(Mockery::mock(ShopifyInventoryAdjustmentService::class));
    $transaction = $service->process($service->prepare(historicalTransaction([[$product, 2]])), $user->id);

    $this->withoutMiddleware()->actingAs($user)
        ->get(ManualStockTransactionResource::getUrl('view', ['record' => $transaction]))
        ->assertOk()
        ->assertSee('View Product')
        ->assertSee('component 2');
});

it('deducts physical stock by setting Shopify on hand with compare-and-swap', function (): void {
    $variant = manualStockProduct(manualStockImport('manual-set-on-hand'), 'Physical Product', 'PHYSICAL1', 801)->variants()->first();
    $gateway = Mockery::mock(ShopifyGraphqlGateway::class);
    $gateway->shouldReceive('graphql')->once()->withArgs(function (string $query, array $variables): bool {
        return str_contains($query, 'inventorySetQuantities')
            && ! str_contains($query, 'inventoryAdjustQuantities')
            && data_get($variables, 'input.name') === 'on_hand'
            && data_get($variables, 'input.referenceDocumentUri') === 'gid://la-cms/ManualStockTransaction/1/Impact/1'
            && data_get($variables, 'input.quantities.0.quantity') === 15
            && data_get($variables, 'input.quantities.0.changeFromQuantity') === 20
            && $variables['idempotencyKey'] === 'manual-test-key';
    })->andReturn(['inventorySetQuantities' => ['inventoryAdjustmentGroup' => [
        'createdAt' => now()->toIso8601String(), 'changes' => [['name' => 'on_hand', 'delta' => -5, 'quantityAfterChange' => 15]],
    ], 'userErrors' => []]]);

    $group = (new ShopifyInventoryAdjustmentService($gateway))->decreaseOnHand(
        $variant, 5, 'gid://la-cms/ManualStockTransaction/1/Impact/1', 'manual-test-key', 'gid://shopify/Location/1', 20
    );

    expect(data_get($group, 'changes.0.quantityAfterChange'))->toBe(15);
});

it('keeps manual product entry and deducts a sufficient Shopify balance once', function (): void {
    $product = manualStockProduct(manualStockImport('manual-entry'), 'Entered Product', 'ENTER1', 901);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(8, 8));
    $shopify->shouldReceive('decreaseOnHand')->once()->withArgs(fn ($variant, $qty): bool => $variant->sku === 'ENTER1' && $qty === 2)->andReturn(['createdAt' => 'now']);
    $result = (new ManualStockTransactionService($shopify))->process((new ManualStockTransactionService($shopify))->prepare(manualStockLive($product, 2)));

    expect($result->status)->toBe('completed')->and($result->impacts)->toHaveCount(1);
});

it('does not deduct when Shopify inventory is insufficient and the override is not confirmed', function (): void {
    $product = manualStockProduct(manualStockImport('manual-noconfirm'), 'Unconfirmed', 'UNCONF1', 902);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(2, 2));
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);

    expect(fn () => $service->process($service->prepare(manualStockLive($product, 5))))
        ->toThrow(RuntimeException::class, ManualStockTransaction::ON_HAND_BLOCKED);
});

it('blocks the full deduction when on-hand inventory would become negative', function (): void {
    $user = inventoryAuthorizedUser();
    $product = manualStockProduct(manualStockImport('manual-override'), 'Override Product', 'OVER1', 903);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(2, 2));
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);
    $prepared = $service->prepare(manualStockLive($product, 5));

    expect(fn () => $service->process($prepared, $user->id))
        ->toThrow(RuntimeException::class, ManualStockTransaction::ON_HAND_BLOCKED);
    expect($prepared->fresh()->status)->toBe('needs_attention')
        ->and($prepared->fresh()->impacts->where('status', 'completed'))->toHaveCount(0)
        ->and(ChangeLog::query()->where('field', 'insufficient_stock_override')->exists())->toBeFalse();
});

it('deducts the full quantity when available is short but on hand stays positive', function (): void {
    $user = inventoryAuthorizedUser();
    $product = manualStockProduct(manualStockImport('manual-available-short'), 'Committed Product', 'COMMIT1', 904);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(2, 10, 8), manualStockLevels(2, 10, 8), manualStockLevels(-3, 5, 8));
    $shopify->shouldReceive('decreaseOnHand')->once()->withArgs(fn ($variant, $qty, $uri, $key, $location, $expected, $audit, $allowNegative): bool => $qty === 5 && $allowNegative === false)->andReturn(['createdAt' => 'now']);
    $service = new ManualStockTransactionService($shopify);
    $result = $service->process($service->prepare(manualStockLive($product, 5)), $user->id);

    expect($result->status)->toBe('completed')
        ->and($result->impacts->first()->quantity_required)->toBe(5)
        ->and($result->impacts->first()->available_after)->toBe(-3);
});

it('blocks a deduction from zero or an already negative on-hand balance', function (int $available, int $onHand, int $quantity): void {
    $user = inventoryAuthorizedUser();
    $product = manualStockProduct(manualStockImport('manual-floor-'.$onHand.'-'.$quantity), 'Floor '.$onHand, 'FLOOR'.$onHand.$quantity, 910 + abs($onHand) + $quantity);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels($available, $onHand));
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);

    expect(fn () => $service->process($service->prepare(manualStockLive($product, $quantity)), $user->id))
        ->toThrow(RuntimeException::class, ManualStockTransaction::ON_HAND_BLOCKED);
})->with([
    'zero' => [0, 0, 2],
    'already negative' => [-4, -4, 1],
]);

it('requires a new confirmation when Shopify inventory changes before submission', function (): void {
    $user = inventoryAuthorizedUser();
    $product = manualStockProduct(manualStockImport('manual-changed'), 'Changed Product', 'CHANGE1', 906);
    $reads = 0;
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturnUsing(function () use (&$reads) {
        $reads++;

        return manualStockLevels($reads === 1 ? 2 : 1, $reads === 1 ? 2 : 1);
    });
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);
    $authorised = $service->authoriseOverride($service->prepare(manualStockLive($product, 4)), $user->id);

    expect(fn () => $service->process($authorised, $user->id))->toThrow(RuntimeException::class, ManualStockTransaction::ON_HAND_BLOCKED);
    expect($authorised->fresh()->status)->toBe('needs_attention')
        ->and($authorised->fresh()->impacts->where('status', 'completed'))->toHaveCount(0);
});

it('clears an override when an ordered quantity changes', function (): void {
    $user = inventoryAuthorizedUser();
    $product = manualStockProduct(manualStockImport('manual-edit-qty'), 'Edited Product', 'EDIT1', 907);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(1, 1));
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);
    $authorised = $service->authoriseOverride($service->prepare(manualStockLive($product, 2)), $user->id);
    $authorised->items()->first()->update(['quantity' => 3]);

    expect($authorised->fresh()->inventory_override_authorised)->toBeFalse()
        ->and($authorised->fresh()->impacts)->toHaveCount(0);
});

it('deducts combined stack component demand once and blocks it without confirmation', function (): void {
    $user = inventoryAuthorizedUser();
    $import = manualStockImport('manual-stack-live');
    $component = manualStockProduct($import, 'Shared Component', 'COMPLIVE', 908);
    $stackA = manualStockProduct($import, 'Live Stack A', 'LSTACKA', 909);
    $stackB = manualStockProduct($import, 'Live Stack B', 'LSTACKB', 910);
    foreach ([[$stackA, 2], [$stackB, 3]] as [$stack, $each]) {
        NewProductDraft::create(['title' => $stack->title, 'handle' => $stack->handle, 'shopify_id' => $stack->shopify_id, 'sku' => $stack->variants()->value('sku'),
            'bundle_product_ids' => [$component->id], 'bundle_component_quantities' => [['product_id' => $component->id, 'quantity' => $each]]]);
    }
    $transaction = ManualStockTransaction::create(['transaction_type' => 'direct_order', 'processing_mode' => ManualStockTransaction::MODE_PROCESS, 'recipient_name' => 'Recipient', 'transaction_date' => now()]);
    $transaction->items()->create(['product_id' => $stackA->id, 'product_title' => $stackA->title, 'quantity' => 4]);
    $transaction->items()->create(['product_id' => $stackB->id, 'product_title' => $stackB->title, 'quantity' => 2]);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(10, 10));
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);
    $prepared = $service->prepare($transaction);

    expect($prepared->impacts)->toHaveCount(1)
        ->and($prepared->impacts->first()->quantity_required)->toBe(14);
    expect(fn () => $service->process($prepared, $user->id))->toThrow(RuntimeException::class, ManualStockTransaction::ON_HAND_BLOCKED);
    expect($prepared->fresh()->impacts->where('status', 'completed'))->toHaveCount(0);
});

it('does not deduct Shopify inventory for a historical import of products that are short', function (): void {
    $product = manualStockProduct(manualStockImport('manual-historical-short'), 'Historical Short', 'HSHORT', 911);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldNotReceive('currentQuantities', 'decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);
    $result = $service->process($service->prepare(historicalTransaction([[$product, 50]])));

    expect($result->status)->toBe('completed')->and($result->inventory_update_status)->toBe('historical_no_adjustment');
});

it('treats a Shopify lookup failure as unverified rather than zero stock', function (): void {
    $product = manualStockProduct(manualStockImport('manual-api-fail'), 'API Fail', 'APIFAIL', 912);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->once()->andThrow(new RuntimeException('Shopify unavailable'));
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);

    expect(fn () => $service->prepare(manualStockLive($product, 2)))->toThrow(RuntimeException::class, 'could not be verified');
    expect(ManualStockTransaction::query()->latest('id')->first()->impacts)->toHaveCount(0)
        ->and(ManualStockTransaction::query()->latest('id')->first()->inventory_update_status)->toBe('unverified')
        ->and(ManualStockTransaction::query()->latest('id')->first()->last_error)->not->toContain('0 available');
});

it('retries only the failed deduction and does not repeat a confirmed one', function (): void {
    $import = manualStockImport('manual-retry');
    $first = manualStockProduct($import, 'Retry First', 'RETRY1', 913);
    $second = manualStockProduct($import, 'Retry Second', 'RETRY2', 914);
    $transaction = ManualStockTransaction::create(['transaction_type' => 'direct_order', 'processing_mode' => ManualStockTransaction::MODE_PROCESS, 'recipient_name' => 'Recipient', 'transaction_date' => now()]);
    foreach ([[$first, 1], [$second, 1]] as [$product, $quantity]) {
        $transaction->items()->create(['product_id' => $product->id, 'product_title' => $product->title, 'quantity' => $quantity]);
    }
    $failed = false;
    $counts = [];
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(10, 10));
    $shopify->shouldReceive('decreaseOnHand')->andReturnUsing(function ($variant) use (&$failed, &$counts) {
        $counts[$variant->sku] = ($counts[$variant->sku] ?? 0) + 1;
        if ($variant->sku === 'RETRY2' && ! $failed) {
            $failed = true;
            throw new RuntimeException('Shopify unavailable');
        }

        return ['createdAt' => 'now', 'changes' => [['name' => 'on_hand', 'quantityAfterChange' => 9]]];
    });
    $service = new ManualStockTransactionService($shopify);
    $firstPass = $service->process($service->prepare($transaction));
    $secondPass = $service->process($firstPass);

    expect($firstPass->status)->toBe('partially_failed')
        ->and($secondPass->status)->toBe('completed')
        ->and($counts)->toBe(['RETRY1' => 1, 'RETRY2' => 2]);
});

it('records a confirmed deduction when the follow-up inventory read fails and does not deduct it again', function (): void {
    $product = manualStockProduct(manualStockImport('manual-readback'), 'Readback', 'READ1', 915);
    $reads = 0;
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturnUsing(function () use (&$reads) {
        $reads++;
        if ($reads === 3) {
            throw new RuntimeException('read failed');
        }

        return manualStockLevels(5, 5);
    });
    $shopify->shouldReceive('decreaseOnHand')->once()->andReturn(['changes' => [['name' => 'on_hand', 'quantityAfterChange' => 3]]]);
    $service = new ManualStockTransactionService($shopify);
    $result = $service->process($service->prepare(manualStockLive($product, 2)));
    $again = $service->process($result);

    expect($result->status)->toBe('completed')
        ->and($result->impacts->first()->on_hand_after)->toBe(3)
        ->and($result->impacts->first()->error_message)->toContain('could not be read back')
        ->and($again->status)->toBe('completed');
});

it('aggregates duplicate order lines into one Shopify deduction', function (): void {
    $product = manualStockProduct(manualStockImport('manual-duplicate-lines'), 'Duplicate Line', 'DUP1', 916);
    $transaction = manualStockLive($product, 2);
    $transaction->items()->create(['product_id' => $product->id, 'product_title' => $product->title, 'sku' => 'DUP1', 'quantity' => 3]);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(10, 10));
    $shopify->shouldReceive('decreaseOnHand')->once()->withArgs(fn ($variant, $qty): bool => $qty === 5)->andReturn(['createdAt' => 'now']);
    $result = (new ManualStockTransactionService($shopify))->process((new ManualStockTransactionService($shopify))->prepare($transaction));

    expect($result->impacts)->toHaveCount(1)->and($result->impacts->first()->quantity_required)->toBe(5);
});

it('refuses a deduction that would make on-hand inventory negative and does not adjust available inventory', function (): void {
    $variant = manualStockProduct(manualStockImport('manual-negative-api'), 'Negative API', 'NEGAPI', 917)->variants()->first();
    $gateway = Mockery::mock(ShopifyGraphqlGateway::class);
    $gateway->shouldNotReceive('graphql');
    $service = new ShopifyInventoryAdjustmentService($gateway);

    expect(fn () => $service->decreaseOnHand($variant, 5, 'gid://la-cms/ManualStockTransaction/9/Impact/9', 'negative-key', 'gid://shopify/Location/1', 2))
        ->toThrow(RuntimeException::class, 'Cannot deduct 5');
    expect(fn () => $service->decreaseOnHand($variant, 5, 'gid://la-cms/ManualStockTransaction/9/Impact/9', 'negative-key', 'gid://shopify/Location/1', 2, null, true))
        ->toThrow(RuntimeException::class, 'Cannot deduct 5');
    expect(fn () => $service->setOnHand($variant, -1, 2, 'gid://la-cms/launch', 'launch-key', 'gid://shopify/Location/1'))
        ->toThrow(InvalidArgumentException::class, 'On-hand quantity cannot be negative.');
});

it('blocks every outstanding deduction when one aggregated line would make on-hand inventory negative', function (): void {
    $user = inventoryAuthorizedUser();
    $import = manualStockImport('manual-partial-negative');
    $done = manualStockProduct($import, 'Completed Product', 'DONE1', 918);
    $short = manualStockProduct($import, 'Negative Product', 'SHORTNEG', 919);
    $transaction = ManualStockTransaction::create([
        'transaction_type' => 'direct_order',
        'processing_mode' => ManualStockTransaction::MODE_PROCESS,
        'recipient_name' => 'Recipient',
        'reference_number' => '23134YP',
        'transaction_date' => now(),
    ]);
    $transaction->items()->create(['product_id' => $done->id, 'product_title' => $done->title, 'sku' => 'DONE1', 'quantity' => 2]);
    $transaction->items()->create(['product_id' => $short->id, 'product_title' => $short->title, 'sku' => 'SHORTNEG', 'quantity' => 5]);

    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturnUsing(function ($variant): array {
        return $variant->sku === 'DONE1' ? manualStockLevels(10, 10) : manualStockLevels(2, 2);
    });
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);

    expect(fn () => $service->process($service->prepare($transaction), $user->id))
        ->toThrow(RuntimeException::class, ManualStockTransaction::ON_HAND_BLOCKED);

    $paused = $transaction->fresh(['impacts']);
    expect($paused->status)->toBe('needs_attention')
        ->and($paused->last_error)->toContain('SHORTNEG')
        ->and($paused->last_error)->toContain('on hand 2')
        ->and($paused->last_error)->toContain('requested 5')
        ->and($paused->last_error)->toContain('shortfall 3')
        ->and($paused->impacts->where('status', 'completed'))->toHaveCount(0)
        ->and($paused->impacts->firstWhere('sku', 'DONE1')->status)->not->toBe('completed');
});

it('leaves a completed line unchanged when a later retry is blocked by on-hand inventory', function (): void {
    $user = inventoryAuthorizedUser();
    $import = manualStockImport('manual-preserve-completed');
    $done = manualStockProduct($import, 'Completed Product', 'KEPT1', 920);
    $short = manualStockProduct($import, 'Short Product', 'STILLSHORT', 921);
    $transaction = ManualStockTransaction::create([
        'transaction_type' => 'direct_order',
        'processing_mode' => ManualStockTransaction::MODE_PROCESS,
        'recipient_name' => 'Recipient',
        'reference_number' => '23134YP',
        'transaction_date' => now(),
        'status' => 'partially_failed',
        'inventory_update_status' => 'partial_failure',
    ]);
    $transaction->impacts()->create([
        'variant_id' => $done->variants()->value('id'),
        'sku' => 'KEPT1',
        'product_title' => 'Completed Product',
        'quantity_required' => 5,
        'sources' => [],
        'status' => 'completed',
        'on_hand_before' => 85,
        'on_hand_after' => 80,
        'idempotency_key' => '633e00d2-864f-4148-bc53-937cdb1fdc5c',
        'attempts' => 1,
    ]);
    $transaction->impacts()->create([
        'variant_id' => $short->variants()->value('id'),
        'sku' => 'STILLSHORT',
        'product_title' => 'Short Product',
        'quantity_required' => 105,
        'sources' => [],
        'status' => 'failed',
        'on_hand_before' => 100,
        'available_before' => 100,
        'idempotency_key' => '31d29703-9793-43cd-b1f8-346573bac80e',
        'attempts' => 1,
        'shopify_location_id' => 'gid://shopify/Location/1',
    ]);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(100, 100));
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);

    expect(fn () => $service->process($transaction->fresh(), $user->id))
        ->toThrow(RuntimeException::class, ManualStockTransaction::ON_HAND_BLOCKED);

    $paused = $transaction->fresh(['impacts']);
    expect($paused->status)->toBe('needs_attention')
        ->and($paused->impacts->firstWhere('sku', 'KEPT1')->status)->toBe('completed')
        ->and($paused->impacts->firstWhere('sku', 'KEPT1')->on_hand_after)->toBe(80)
        ->and($paused->impacts->firstWhere('sku', 'KEPT1')->idempotency_key)->toBe('633e00d2-864f-4148-bc53-937cdb1fdc5c')
        ->and($paused->impacts->firstWhere('sku', 'STILLSHORT')->status)->not->toBe('completed');
});
