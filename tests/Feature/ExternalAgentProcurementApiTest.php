<?php

use App\Models\Import;
use App\Models\ProcurementSupplierOrder;
use App\Models\ProcurementSupplierOrderLine;
use App\Models\ProcurementSupplierReceipt;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $db = DB::connection();
    if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
        throw new RuntimeException('External agent API tests require in-memory SQLite.');
    }
    config([
        'external_agent.token_hashes' => [
            'test-agent' => hash('sha256', 'fixture-agent-token'),
            'other-agent' => hash('sha256', 'other-agent-token'),
        ],
        'external_agent.procurement_readers' => ['test-agent'],
        'procurement.next_eta_sync_enabled' => false,
    ]);
    Http::fake();
    Bus::fake();
    $this->procLogs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event): void {
        $this->procLogs[] = $event;
    });
    $this->travelTo('2026-12-18 09:00:00');
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $this->withToken('fixture-agent-token');
    $this->procImport = Import::create([
        'created_by' => User::factory()->create()->id,
        'filename' => 'procurement-api.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
    ]);
});

it('requires the external agent credential and the procurement read permission', function (): void {
    $this->flushHeaders()->getJson('/api/v1/purchase-orders')->assertUnauthorized();
    $this->withToken('other-agent-token')->getJson('/api/v1/purchase-orders')->assertForbidden()
        ->assertJsonPath('message', 'This external agent cannot read procurement.');
    config(['external_agent.procurement_readers' => []]);
    $this->withToken('fixture-agent-token')->getJson('/api/v1/purchase-orders')->assertForbidden();
    config(['external_agent.procurement_readers' => ['test-agent']]);
    $this->getJson('/api/v1/purchase-orders')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect(collect($this->procLogs)->contains(fn (MessageLogged $event): bool => $event->message === 'External agent procurement read.'
        && ($event->context['agent'] ?? null) === 'other-agent'
        && ($event->context['status'] ?? null) === 403))->toBeTrue();
});

it('lists open and closed purchase orders with received, cancelled and outstanding quantities', function (): void {
    $open = procApiProduct($this->procImport, 11, 'active', 'Gold Bracelet', 'Leigh Avenue');
    $openVariant = procApiVariant($open, 'LRB0015', 8);
    $archived = procApiProduct($this->procImport, 12, 'archived', 'Old Bracelet', 'Leigh Avenue');
    $archivedVariant = procApiVariant($archived, 'OLD001', 3);
    $openLine = procApiLine($openVariant, 'LA2601', 10, '2026-08-28');
    procApiReceipt($openLine, 4);
    $archivedLine = procApiLine($archivedVariant, 'LA2601', 5, '2026-09-04');
    $closed = procApiProduct($this->procImport, 13, 'draft', 'Finished Bracelet', 'Other Supplier');
    $closedVariant = procApiVariant($closed, 'DONE1', 1);
    $closedLine = procApiLine($closedVariant, 'LA2501', 6, '2026-01-01');
    procApiReceipt($closedLine, 6);
    $cancelled = procApiProduct($this->procImport, 14, 'active', 'Cancelled Bracelet', 'Leigh Avenue');
    $cancelledVariant = procApiVariant($cancelled, 'CAN1', 2);
    $cancelledLine = procApiLine($cancelledVariant, 'LA2401', 9, '2026-03-01');
    procApiReceipt($cancelledLine, 2);
    $cancelledLine->forceFill(['status' => 'cancelled'])->save();

    $listed = $this->getJson('/api/v1/purchase-orders?per_page=2')->assertOk()
        ->assertJsonPath('per_page', 2)
        ->assertJsonPath('current_page', 1)
        ->assertJsonCount(2, 'data');
    expect($listed->json('next_page_url'))->not->toBeNull();

    $page = $this->getJson('/api/v1/purchase-orders?order_number=la2601')->assertOk()->json('data.0');
    expect($page['supplier_name'])->toBe('Leigh Avenue')
        ->and($page['status'])->toBe('Partially received')
        ->and(collect($page['lines'])->firstWhere('sku', 'LRB0015'))->toMatchArray([
            'quantity_ordered' => 10,
            'quantity_received' => 4,
            'quantity_cancelled' => 0,
            'quantity_outstanding' => 6,
            'product_status' => 'active',
            'status' => 'open',
        ])
        ->and(collect($page['lines'])->firstWhere('sku', 'OLD001')['product_status'])->toBe('archived');

    $this->getJson('/api/v1/purchase-orders/'.$openLine->supplier_order_id)->assertOk()
        ->assertJsonPath('data.order_number', 'LA2601')
        ->assertJsonPath('data.lines.0.sku', 'LRB0015');
    $this->getJson('/api/v1/purchase-orders?status=received')->assertOk()->assertJsonPath('data.0.order_number', 'LA2501');
    $this->getJson('/api/v1/purchase-orders?status=cancelled')->assertOk()->assertJsonPath('data.0.order_number', 'LA2401')
        ->assertJsonPath('data.0.lines.0.quantity_cancelled', 7)
        ->assertJsonPath('data.0.lines.0.quantity_outstanding', 0);
    $this->getJson('/api/v1/purchase-orders?status=open')->assertOk()->assertJsonCount(0, 'data');
    $filtered = $this->getJson('/api/v1/purchase-orders?status=partially_received&sku=lrb0015&product_status=active&outstanding_only=1&overdue=1')
        ->assertOk()->assertJsonPath('data.0.order_number', 'LA2601')->json('data.0.lines');
    expect(collect($filtered)->pluck('sku')->all())->toContain('LRB0015');
    $september = $this->getJson('/api/v1/purchase-orders?eta_from=2026-09-01&eta_to=2026-09-30')->assertOk()->json('data.0.lines');
    expect(collect($september)->pluck('sku')->all())->toContain('OLD001');
    $this->getJson('/api/v1/purchase-orders?line_status=cancelled')->assertOk()->assertJsonPath('data.0.order_number', 'LA2401');
    $this->getJson('/api/v1/purchase-orders?updated_from=2026-12-18&updated_to=2026-12-18')->assertOk()->assertJsonCount(3, 'data');
    $this->getJson('/api/v1/purchase-orders?status=shipped')->assertUnprocessable();
    $this->getJson('/api/v1/purchase-orders/999999')->assertNotFound();
});

it('traces a sku to the purchase order line that sets the next eta', function (): void {
    $product = procApiProduct($this->procImport, 21, 'active', 'Indigo Coast Bracelet', 'Leigh Avenue');
    $product->forceFill([
        'next_eta_date' => '2026-12-31',
        'next_eta_date_sync_status' => 'synced',
        'next_eta_date_synced_value' => '2026-12-31',
        'next_eta_date_synced_at' => '2026-12-01 08:00:00',
    ])->save();
    $first = procApiVariant($product, 'LRM0119', 4);
    $second = procApiVariant($product, 'LRM0119B', 1);
    $later = procApiLine($first, 'LA2602', 20, '2026-12-31');
    $earlier = procApiLine($second, 'LA2603', 7, '2026-11-01');
    $closed = procApiLine($first, 'LA2502', 3, '2026-02-01');
    procApiReceipt($closed, 3);

    $match = $this->getJson('/api/v1/procurement/skus/lrm0119')->assertOk()->json('data.0');
    expect($match['product_name'])->toBe('Indigo Coast Bracelet')
        ->and($match['product_status'])->toBe('active')
        ->and($match['next_eta_date'])->toBe('2026-11-01')
        ->and($match['next_eta_order_line_id'])->toBe($earlier->id)
        ->and($match['next_eta_sku'])->toBe('LRM0119B')
        ->and($match['next_eta_purchase_order_number'])->toBe('LA2603')
        ->and($match['total_outstanding_quantity'])->toBe(20)
        ->and($match['shopify_eta']['status'])->toBe('synced')
        ->and($match['shopify_eta']['synced_value'])->toBe('2026-12-31')
        ->and($match['shopify_eta']['enabled'])->toBeFalse()
        ->and(collect($match['lines'])->pluck('purchase_order_number')->all())->toBe(['LA2602', 'LA2502'])
        ->and(collect($match['lines'])->firstWhere('id', $later->id)['determines_next_eta'])->toBeFalse()
        ->and(collect($match['lines'])->firstWhere('id', $closed->id)['quantity_outstanding'])->toBe(0);

    $this->getJson('/api/v1/procurement/skus/LRM0119B?outstanding_only=1')->assertOk()
        ->assertJsonPath('data.0.lines.0.id', $earlier->id)
        ->assertJsonPath('data.0.lines.0.determines_next_eta', true)
        ->assertJsonPath('data.0.total_outstanding_quantity', 7);
    $this->getJson('/api/v1/procurement/skus/missing')->assertNotFound();
    expect(collect($this->procLogs)->contains(fn (MessageLogged $event): bool => $event->message === 'External agent procurement read.'
        && ($event->context['agent'] ?? null) === 'test-agent'
        && ($event->context['status'] ?? null) === 200))->toBeTrue();
});

it('does not change procurement, inventory or shopify data', function (): void {
    $product = procApiProduct($this->procImport, 31, 'draft', 'Read Only Bracelet', 'Leigh Avenue');
    $variant = procApiVariant($product, 'READ1', 15);
    $line = procApiLine($variant, 'LA2604', 4, '2026-10-01');
    $before = [$line->fresh()->eta_date->toDateString(), $variant->fresh()->current_available_quantity, ProcurementSupplierOrder::query()->count()];

    $this->getJson('/api/v1/purchase-orders/'.$line->supplier_order_id)->assertOk();
    $this->getJson('/api/v1/procurement/skus/READ1')->assertOk();
    $this->postJson('/api/v1/purchase-orders', ['order_number' => 'NOPE'])->assertStatus(405);
    $this->patchJson('/api/v1/purchase-orders/'.$line->supplier_order_id, ['eta_date' => '2027-01-01'])->assertStatus(405);
    $this->deleteJson('/api/v1/purchase-orders/'.$line->supplier_order_id)->assertStatus(405);

    expect($line->fresh()->eta_date->toDateString())->toBe($before[0])
        ->and($variant->fresh()->current_available_quantity)->toBe($before[1])
        ->and(ProcurementSupplierOrder::query()->count())->toBe($before[2])
        ->and(ProcurementSupplierOrderLine::query()->count())->toBe(1);
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
});

function procApiProduct(Import $import, int $shopifyId, string $status, string $title, string $vendor): Product
{
    return Product::withoutEvents(fn () => Product::create([
        'import_id' => $import->id,
        'shopify_id' => "gid://shopify/Product/{$shopifyId}",
        'status' => $status,
        'title' => $title,
        'handle' => 'proc-api-'.$shopifyId,
        'vendor' => $vendor,
    ]));
}

function procApiVariant(Product $product, string $sku, int $stock): Variant
{
    return Variant::withoutEvents(fn () => Variant::create([
        'product_id' => $product->id,
        'sku' => $sku,
        'current_available_quantity' => $stock,
    ]));
}

function procApiLine(Variant $variant, string $orderNumber, int $quantity, string $eta): ProcurementSupplierOrderLine
{
    $order = ProcurementSupplierOrder::query()->firstOrCreate(
        ['order_number' => $orderNumber],
        ['uuid' => (string) Str::uuid(), 'source' => 'cms'],
    );

    return ProcurementSupplierOrderLine::query()->create([
        'supplier_order_id' => $order->id,
        'variant_id' => $variant->id,
        'sku' => strtoupper($variant->sku),
        'quantity_ordered' => $quantity,
        'eta_date' => $eta,
        'status' => 'open',
        'source' => 'cms',
    ]);
}

function procApiReceipt(ProcurementSupplierOrderLine $line, int $quantity): void
{
    ProcurementSupplierReceipt::query()->create([
        'uuid' => (string) Str::uuid(),
        'supplier_order_line_id' => $line->id,
        'quantity_received' => $quantity,
        'idempotency_key' => (string) Str::uuid(),
        'shopify_reference_uri' => 'logistics://shopify-editor/procurement-receipt/'.Str::uuid(),
        'status' => 'succeeded',
    ]);
}
