<?php

use App\Filament\Resources\StackInventoryResource\Pages\ListStackInventories;
use App\Jobs\CheckShopifyStackInventory;
use App\Models\Import;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\StackInventoryAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('defaults to active stacks and uses Shopify product status for the archived tab', function (): void {
    Queue::fake();
    $this->actingAs(User::factory()->create());
    [$active, $draft, $archived] = NewProductDraft::withoutEvents(fn () => collect([
        ['title' => 'Active stack example', 'status' => 'ACTIVE'],
        ['title' => 'Draft stack example', 'status' => 'draft'],
        ['title' => 'Archived stack example', 'status' => 'active'],
    ])->map(fn (array $attributes) => NewProductDraft::create($attributes + ['bundle_product_ids' => [1]])));

    Cache::put(CheckShopifyStackInventory::RESULT_KEY, [
        'checked_at' => now()->toIso8601String(),
        'rows' => [$archived->id => [
            'status' => 'Ready · Shopify unavailable',
            'reason' => 'Previous audit summary.',
            'parent' => [
                'product_status' => 'ARCHIVED',
                'available_for_sale' => true,
                'observed_at' => now()->toIso8601String(),
                'tracked' => false,
            ],
        ]],
    ]);

    Livewire::test(ListStackInventories::class)
        ->assertSet('activeTab', 'active')
        ->assertCanSeeTableRecords([$active])
        ->assertCanNotSeeTableRecords([$draft, $archived])
        ->set('activeTab', 'draft')
        ->assertCanSeeTableRecords([$draft])
        ->assertCanNotSeeTableRecords([$active, $archived])
        ->set('activeTab', 'archived')
        ->assertCanSeeTableRecords([$archived])
        ->assertCanNotSeeTableRecords([$active, $draft])
        ->assertDontSee('Available for sale');

    $report = Cache::get(CheckShopifyStackInventory::RESULT_KEY);
    $report['rows'][$archived->id]['last_product_status'] = 'ARCHIVED';
    $report['rows'][$archived->id]['parent'] = ['error' => 'Shopify check failed'];
    Cache::put(CheckShopifyStackInventory::RESULT_KEY, $report);
    \Illuminate\Support\Once::flush();

    Livewire::test(ListStackInventories::class)
        ->assertCanNotSeeTableRecords([$archived])
        ->set('activeTab', 'archived')
        ->assertCanSeeTableRecords([$archived]);
});

it('shows stack component available and on hand inventory', function (): void {
    $user = User::factory()->create();
    $import = Import::query()->create([
        'filename' => 'stack-inventory-page.csv',
        'mode' => 'append',
        'status' => 'ready',
        'created_by' => $user->id,
    ]);

    $component = Product::withoutEvents(fn (): Product => Product::query()->create([
        'import_id' => $import->id,
        'title' => 'Gold Bracelet',
        'handle' => 'gold-bracelet',
        'status' => 'active',
    ]));
    Variant::withoutEvents(fn (): Variant => Variant::query()->create([
        'product_id' => $component->id,
        'sku' => 'BRACELET-001',
        'inventory_tracked' => true,
        'inventory_qty' => 8,
        'current_available_quantity' => 8,
        'current_on_hand_quantity' => 11,
    ]));
    $stack = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::query()->create([
        'title' => 'Golden Stack',
        'sku' => 'STACK-001',
        'status' => 'active',
        'bundle_product_ids' => [$component->id],
        'bundle_component_quantities' => [['product_id' => $component->id, 'quantity' => 2]],
    ]));

    $this->actingAs($user);
    Queue::fake();

    Livewire::test(ListStackInventories::class)
        ->assertCanSeeTableRecords([$stack])
        ->assertSee('Golden Stack')
        ->assertSee('STACK-001')
        ->assertSee('Gold Bracelet')
        ->assertSee('BRACELET-001')
        ->assertSee('Ready')
        ->assertSee('Checking Shopify')
        ->assertSee('11');
    Queue::assertPushed(CheckShopifyStackInventory::class, 1);

    Cache::forget(CheckShopifyStackInventory::PENDING_KEY);
    (new \Illuminate\Bus\UniqueLock(Cache::store()))->release(new CheckShopifyStackInventory);
    Cache::put(CheckShopifyStackInventory::RESULT_KEY, [
        'checked_at' => now()->subMinutes(16)->toIso8601String(),
        'rows' => [$stack->id => [
            'status' => 'Ready Â· Shopify unavailable',
            'reason' => 'Shopify reports the stack unavailable.',
            'parent' => [
                'observed_at' => now()->subMinutes(16)->toIso8601String(),
                'available_for_sale' => false,
                'tracked' => true,
                'available_quantity' => 0,
                'inventory_policy' => 'deny',
            ],
        ]],
    ]);
    \Illuminate\Support\Once::flush();
    Livewire::test(ListStackInventories::class)->assertSee('Stale · was unavailable');
    Queue::assertPushed(CheckShopifyStackInventory::class, 2);
    $report = Cache::get(CheckShopifyStackInventory::RESULT_KEY);
    $report['checked_at'] = now()->toIso8601String();
    $report['rows'][$stack->id]['parent']['observed_at'] = $report['checked_at'];
    Cache::put(CheckShopifyStackInventory::RESULT_KEY, $report);
    Cache::forget(CheckShopifyStackInventory::PENDING_KEY);
    \Illuminate\Support\Once::flush();
    Livewire::test(ListStackInventories::class)
        ->assertSee('Unavailable for sale')
        ->assertSee('Ready');
    Queue::assertPushed(CheckShopifyStackInventory::class, 2);

    $page = Livewire::test(ListStackInventories::class)
        ->assertActionExists('exportCsv')
        ->searchTable('Golden Stack');
    $response = $page->instance()->exportCsv();
    ob_start();
    $response->sendContent();
    $content = ob_get_clean();
    $csv = \League\Csv\Reader::createFromString($content);
    $csv->setHeaderOffset(0);
    $rows = iterator_to_array($csv->getRecords());

    expect($rows)->toHaveCount(1);
    $row = array_values($rows)[0];
    expect($row['Stack SKU'])->toBe('STACK-001')
        ->and($row['Stack Status'])->toBe('Ready')
        ->and($row['Component SKU'])->toBe('BRACELET-001')
        ->and($row['Quantity Per Stack'])->toBe('2')
        ->and($row['Available'])->toBe('8')
        ->and($row['On Hand'])->toBe('11');

    $page->searchTable('No matching stack');
    ob_start();
    $page->instance()->exportCsv()->sendContent();
    $emptyCsv = \League\Csv\Reader::createFromString(ob_get_clean());
    $emptyCsv->setHeaderOffset(0);
    expect(iterator_to_array($emptyCsv->getRecords()))->toBe([]);
});

it('explains which component makes a stack out of stock', function (): void {
    $user = User::factory()->create();
    $import = Import::query()->create([
        'filename' => 'stack-inventory-warning.csv',
        'mode' => 'append',
        'status' => 'ready',
        'created_by' => $user->id,
    ]);
    $component = Product::withoutEvents(fn (): Product => Product::query()->create([
        'import_id' => $import->id,
        'title' => 'Low Stock Bracelet',
        'handle' => 'low-stock-bracelet',
        'status' => 'active',
    ]));
    Variant::withoutEvents(fn (): Variant => Variant::query()->create([
        'product_id' => $component->id,
        'sku' => 'LOW-001',
        'inventory_tracked' => true,
        'inventory_qty' => 1,
        'current_available_quantity' => 1,
        'current_on_hand_quantity' => 4,
    ]));
    $stack = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::query()->create([
        'title' => 'Two Bracelet Stack',
        'sku' => 'STACK-LOW',
        'bundle_product_ids' => [$component->id],
        'bundle_component_quantities' => [['product_id' => $component->id, 'quantity' => 2]],
    ]));

    $health = app(StackInventoryAuditService::class)->health($stack);

    expect($health['status'])->toBe('Out of stock')
        ->and($health['reason'])->toContain('Component 1: Low Stock Bracelet')
        ->and($health['reason'])->toContain('Needs 2 per stack; 1 available.');
});
