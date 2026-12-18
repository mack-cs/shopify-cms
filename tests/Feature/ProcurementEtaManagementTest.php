<?php

use App\Enums\PermissionEnum;
use App\Enums\RolesEnum;
use App\Filament\Pages\ProcurementEtaManagement;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Jobs\PublishOperationalProcurementRowsJob;
use App\Jobs\SyncNextEtaDateMetafieldJob;
use App\Mail\ProcurementEtaReportMail;
use App\Models\ChangeLog;
use App\Models\Import;
use App\Models\ProcurementEtaReportDelivery;
use App\Models\ProcurementSupplierOrder;
use App\Models\ProcurementSupplierOrderLine;
use App\Models\ProcurementSupplierReceipt;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\Procurement\NextEtaDateSyncService;
use App\Services\Procurement\ProcurementEtaAttentionService;
use App\Services\Procurement\ProcurementEtaManagementService;
use App\Services\Procurement\ProcurementEtaPermission;
use App\Services\Procurement\ProcurementEtaReportService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Africa/Johannesburg'));
    config([
        'procurement.timezone' => 'Africa/Johannesburg',
        'procurement.eta_attention_days' => 7,
        'procurement.next_eta_sync_enabled' => false,
        'procurement.queue_connection' => 'sync',
        'procurement.queue' => 'procurement',
        'procurement.eta_report_enabled' => false,
        'google_sheets.enabled' => false,
        'google_sheets.incoming_stock_tracker_enabled' => false,
        'services.shopify.shop' => 'example.myshopify.com',
        'services.shopify.admin_access_token' => 'fake-shopify-token',
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('classifies overdue, due today and the next seven days in Johannesburg', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-17 01:00:00', 'Africa/Johannesburg'));
    $overdue = etaDeskLine('ETA-OVER', 'PO-OVER', '2026-12-16');
    $today = etaDeskLine('ETA-TODAY', 'PO-TODAY', '2026-12-17');
    $upcoming = etaDeskLine('ETA-SOON', 'PO-SOON', '2026-12-24');
    etaDeskLine('ETA-LATER', 'PO-LATER', '2026-12-25');

    $rows = app(ProcurementEtaAttentionService::class)->rows();

    expect($rows->pluck('sku')->all())->toBe(['ETA-OVER', 'ETA-TODAY', 'ETA-SOON'])
        ->and($rows->firstWhere('sku', 'ETA-OVER')['category'])->toBe('overdue')
        ->and($rows->firstWhere('sku', 'ETA-TODAY')['category'])->toBe('due_today')
        ->and($rows->firstWhere('sku', 'ETA-SOON')['category'])->toBe('upcoming')
        ->and(app(ProcurementEtaAttentionService::class)->report()['summary'])->toMatchArray([
            'overdue' => ['products' => 1, 'lines' => 1],
            'due_today' => ['products' => 1, 'lines' => 1],
            'upcoming' => ['products' => 1, 'lines' => 1],
            'total' => ['products' => 3, 'lines' => 3],
        ])
        ->and($overdue->sku)->toBe('ETA-OVER')
        ->and($today->sku)->toBe('ETA-TODAY')
        ->and($upcoming->sku)->toBe('ETA-SOON');
});

it('includes active and draft products, excludes archived products, and filters the summary', function (): void {
    etaDeskLine('ETA-ACTIVE', 'PO-ACTIVE', '2026-12-16', ['status' => 'active'], ['current_available_quantity' => 4]);
    etaDeskLine('ETA-DRAFT', 'PO-DRAFT', '2026-12-16', ['status' => 'draft'], ['current_available_quantity' => 0]);
    etaDeskLine('ETA-ARCHIVED', 'PO-ARCHIVED', '2026-12-16', ['status' => 'archived'], ['current_available_quantity' => 0]);
    etaDeskLine('ETA-GONE', 'PO-GONE', '2026-12-16', [], ['sync_state' => Variant::SYNC_STATE_REMOTE_DELETED]);
    $partial = etaDeskLine('ETA-PART', 'PO-PART', '2026-12-18', [], ['current_available_quantity' => 2]);
    etaDeskReceipt($partial, 3);

    $attention = app(ProcurementEtaAttentionService::class);
    $rows = $attention->rows();
    $partialRow = $rows->firstWhere('sku', 'ETA-PART');

    expect($rows->pluck('sku')->all())->toContain('ETA-ACTIVE', 'ETA-DRAFT', 'ETA-PART')
        ->and($rows->pluck('sku')->all())->not->toContain('ETA-ARCHIVED', 'ETA-GONE')
        ->and($rows->firstWhere('sku', 'ETA-ACTIVE')['product_status_label'])->toBe('Active')
        ->and($rows->firstWhere('sku', 'ETA-ACTIVE')['in_stock'])->toBeTrue()
        ->and($rows->firstWhere('sku', 'ETA-DRAFT')['product_status_label'])->toBe('Draft')
        ->and($rows->firstWhere('sku', 'ETA-DRAFT')['in_stock'])->toBeFalse()
        ->and($attention->summarize($rows)['total'])->toBe(['products' => 3, 'lines' => 3])
        ->and($partialRow['quantity_ordered'])->toBe(10)
        ->and($partialRow['quantity_received'])->toBe(3)
        ->and($partialRow['outstanding'])->toBe(7);

    $activeRows = $attention->rows(['product_status' => ProcurementEtaAttentionService::STATUS_ACTIVE]);
    $draftRows = $attention->rows(['product_status' => ProcurementEtaAttentionService::STATUS_DRAFT]);
    expect($activeRows->pluck('sku')->all())->toContain('ETA-ACTIVE', 'ETA-PART')
        ->and($activeRows->pluck('sku')->all())->not->toContain('ETA-DRAFT', 'ETA-ARCHIVED')
        ->and($attention->summarize($activeRows)['total'])->toBe(['products' => 2, 'lines' => 2])
        ->and($draftRows->pluck('sku')->all())->toBe(['ETA-DRAFT'])
        ->and($attention->summarize($draftRows)['overdue'])->toBe(['products' => 1, 'lines' => 1]);

    $this->actingAs(etaDeskManager());
    $page = Livewire::test(ProcurementEtaManagement::class)
        ->assertSet('productStatus', ProcurementEtaAttentionService::STATUS_ACTIVE_DRAFT)
        ->assertSee('ETA-DRAFT')
        ->assertDontSee('ETA-ARCHIVED');
    expect($page->instance()->summary()['total'])->toBe(['products' => 3, 'lines' => 3]);
    $page->set('productStatus', ProcurementEtaAttentionService::STATUS_ACTIVE)
        ->assertDontSee('ETA-DRAFT')
        ->assertSee('Active');
    expect($page->instance()->summary()['total'])->toBe(['products' => 2, 'lines' => 2]);

    Livewire::withQueryParams(['product_status' => 'active'])
        ->test(ProcurementEtaManagement::class)
        ->assertSet('productStatus', ProcurementEtaAttentionService::STATUS_ACTIVE);
});

it('leaves test products off the list and finds a line by sku', function (): void {
    config(['procurement.include_test_products' => true]);
    etaDeskLine('ETA-KEEP', 'PO-KEEP', '2026-12-10');
    etaDeskLine('SAMPLE-ACTIVE', 'PO-TEST-A', '2026-12-10', [
        'title' => 'Test product 27 May 2026',
        'handle' => 'test-product-27-may-2026',
        'status' => 'active',
    ]);
    etaDeskLine('SAMPLE-DRAFT', 'PO-TEST-D', '2026-12-10', [
        'title' => 'Draft test bracelet',
        'handle' => 'draft-test-bracelet',
        'status' => 'draft',
    ]);
    etaDeskLine('SAMPLE-TEST', 'PO-SKU', '2026-12-10', [
        'title' => 'Gold bracelet',
        'handle' => 'gold-bracelet',
        'status' => 'active',
    ]);

    $attention = app(ProcurementEtaAttentionService::class);

    expect($attention->rows()->pluck('sku')->all())->toBe(['ETA-KEEP'])
        ->and($attention->rows(['search' => 'eta-keep'])->pluck('sku')->all())->toBe(['ETA-KEEP'])
        ->and($attention->rows(['search' => 'PO-KEEP'])->pluck('sku')->all())->toBe(['ETA-KEEP'])
        ->and($attention->rows(['search' => 'missing'])->pluck('sku')->all())->toBe([]);
});

it('leaves purchase order lines without an eta off the attention list', function (): void {
    $line = etaDeskLine('ETA-NONE', 'PO-NONE', '2026-12-10');
    $line->forceFill(['eta_date' => null])->save();

    expect(app(ProcurementEtaAttentionService::class)->rows()->pluck('sku')->all())->not->toContain('ETA-NONE');
});

it('applies one eta to selected lines on different purchase orders and leaves the sibling unchanged', function (): void {
    $manager = etaDeskManager();
    $first = etaDeskLine('ETA-BULK-A', 'PO-BULK-A', '2026-12-10');
    $sibling = etaDeskOrderLine(etaDeskVariant('ETA-BULK-SIB'), 'PO-BULK-A', '2026-12-11');
    $second = etaDeskLine('ETA-BULK-B', 'PO-BULK-B', '2026-12-12');
    $service = app(ProcurementEtaManagementService::class);
    $tokens = [
        $first->id => etaDeskToken($first),
        $second->id => etaDeskToken($second),
    ];

    $preview = $service->updateEta($manager, [$first->id, $second->id], '2027-08-01', $tokens, false, false);

    expect($preview['requires_confirmation'])->toBeTrue()
        ->and($preview['pending']['rows'])->toHaveCount(2)
        ->and($preview['message'])->toContain('2 selected order line')
        ->and(collect($preview['pending']['rows'])->pluck('sku')->all())->not->toContain('ETA-BULK-SIB')
        ->and($sibling->fresh()->eta_date->toDateString())->toBe('2026-12-11');

    $saved = $service->updateEta($manager, [$first->id, $second->id], '2027-08-01', $tokens, true, false);

    expect($saved['saved'])->toBeTrue()
        ->and($first->fresh()->eta_date->toDateString())->toBe('2027-08-01')
        ->and($second->fresh()->eta_date->toDateString())->toBe('2027-08-01')
        ->and($sibling->fresh()->eta_date->toDateString())->toBe('2026-12-11')
        ->and($first->variant->product->fresh()->next_eta_date?->toDateString())->toBe('2027-08-01')
        ->and($second->variant->product->fresh()->next_eta_date?->toDateString())->toBe('2027-08-01')
        ->and(ChangeLog::query()->where('source', 'eta_management')->where('field', 'eta_date')->count())->toBe(2);
});

it('shows every open purchase order for one sku and sorts the oldest eta first', function (): void {
    $variant = etaDeskVariant('ETA-MULTI');
    $later = etaDeskOrderLine($variant, 'PO-LATER', '2026-12-20');
    $earlier = etaDeskOrderLine($variant, 'PO-EARLIER', '2026-12-10');

    $rows = app(ProcurementEtaAttentionService::class)->rows();

    expect($rows->pluck('order_number')->all())->toBe(['PO-EARLIER', 'PO-LATER'])
        ->and($rows->pluck('sku')->unique()->all())->toBe(['ETA-MULTI'])
        ->and(app(ProcurementEtaAttentionService::class)->report()['summary']['total'])->toBe(['products' => 1, 'lines' => 2])
        ->and($earlier->order->order_number)->toBe('PO-EARLIER')
        ->and($later->order->order_number)->toBe('PO-LATER');
});

it('updates one line without changing another product on the same purchase order', function (): void {
    $manager = etaDeskManager();
    $first = etaDeskLine('ETA-ONE', 'PO-SHARED', '2026-12-10');
    $second = etaDeskOrderLine(etaDeskVariant('ETA-TWO'), 'PO-SHARED', '2026-12-11');
    $archived = etaDeskOrderLine(etaDeskVariant('ETA-ARCH-SIB', ['status' => 'archived']), 'PO-SHARED', '2026-12-09');
    $stock = (int) $first->variant->current_available_quantity;

    $preview = app(ProcurementEtaManagementService::class)->updateEta(
        $manager,
        [$first->id],
        '2027-03-01',
        [$first->id => etaDeskToken($first)],
        confirmed: false,
        expandToOrder: true,
    );
    expect($preview['requires_confirmation'])->toBeTrue()
        ->and(collect($preview['pending']['rows'])->pluck('sku')->all())->toEqualCanonicalizing(['ETA-ONE', 'ETA-TWO'])
        ->and(collect($preview['pending']['rows'])->pluck('sku')->all())->not->toContain('ETA-ARCH-SIB')
        ->and($second->fresh()->eta_date->toDateString())->toBe('2026-12-11')
        ->and($archived->fresh()->eta_date->toDateString())->toBe('2026-12-09');

    $saved = app(ProcurementEtaManagementService::class)->updateEta(
        $manager,
        [$first->id],
        '2027-03-01',
        [$first->id => etaDeskToken($first)],
        confirmed: true,
        expandToOrder: false,
    );

    expect($saved['saved'])->toBeTrue()
        ->and($saved['shopify_confirmed'])->toBeFalse()
        ->and($saved['message'])->toContain('turned off')
        ->and($first->fresh()->eta_date->toDateString())->toBe('2027-03-01')
        ->and($second->fresh()->eta_date->toDateString())->toBe('2026-12-11')
        ->and((int) $first->variant->fresh()->current_available_quantity)->toBe($stock)
        ->and(ChangeLog::query()->where('source', 'eta_management')->where('field', 'eta_date')->where('model_id', $first->id)->value('old_value'))->toBe('2026-12-10')
        ->and(ChangeLog::query()->where('source', 'eta_management')->where('field', 'eta_date')->where('model_id', $first->id)->value('new_value'))->toBe('2027-03-01')
        ->and(ChangeLog::query()->where('source', 'eta_management')->where('field', 'shopify_next_eta_sync')->value('new_value'))->toBe('disabled');
});

it('queues the operational sheet update after an eta is saved', function (): void {
    Queue::fake();
    config(['google_sheets.enabled' => true]);
    $manager = etaDeskManager();
    $line = etaDeskLine('ETA-SHEET', 'PO-SHEET', '2026-12-10');

    $saved = app(ProcurementEtaManagementService::class)->updateEta(
        $manager,
        [$line->id],
        '2027-06-01',
        [$line->id => etaDeskToken($line)],
        true,
        false,
    );

    expect($saved['saved'])->toBeTrue()
        ->and($line->fresh()->eta_date->toDateString())->toBe('2027-06-01');
    Queue::assertPushed(PublishOperationalProcurementRowsJob::class, function (PublishOperationalProcurementRowsJob $job) use ($line): bool {
        return $job->variantIds === [(int) $line->variant_id] && $job->queue === 'procurement';
    });
});

it('requires confirmation before a purchase order eta changes every outstanding product', function (): void {
    $manager = etaDeskManager();
    $first = etaDeskLine('ETA-PO-A', 'PO-ALL', '2026-12-10');
    $second = etaDeskOrderLine(etaDeskVariant('ETA-PO-B'), 'PO-ALL', '2026-12-12');
    $tokens = [
        $first->id => etaDeskToken($first),
        $second->id => etaDeskToken($second),
    ];

    $saved = app(ProcurementEtaManagementService::class)->updateEta($manager, [$first->id, $second->id], '2027-04-02', $tokens, true, false);

    expect($saved['saved'])->toBeTrue()
        ->and($first->fresh()->eta_date->toDateString())->toBe('2027-04-02')
        ->and($second->fresh()->eta_date->toDateString())->toBe('2027-04-02')
        ->and(ChangeLog::query()->where('source', 'eta_management')->where('field', 'eta_date')->count())->toBe(2);
});

it('rejects a past or blank eta and a stale line', function (): void {
    $manager = etaDeskManager();
    $line = etaDeskLine('ETA-STALE', 'PO-STALE', '2026-12-10');
    $token = etaDeskToken($line);
    $service = app(ProcurementEtaManagementService::class);

    expect($service->updateEta($manager, [$line->id], '2026-12-16', [$line->id => $token], true, false)['saved'])->toBeFalse()
        ->and($service->updateEta($manager, [$line->id], '', [$line->id => $token], true, false)['message'])->toContain('valid ETA')
        ->and($line->fresh()->eta_date->toDateString())->toBe('2026-12-10');

    DB::table('procurement_supplier_order_lines')->where('id', $line->id)->update(['updated_at' => '2026-12-17 09:00:00']);
    $stale = $service->updateEta($manager, [$line->id], '2027-05-01', [$line->id => $token], true, false);

    expect($stale['saved'])->toBeFalse()
        ->and($stale['message'])->toContain('someone else')
        ->and($line->fresh()->eta_date->toDateString())->toBe('2026-12-10');
});

it('copies an overdue saved eta across the purchase order and still rejects a new past date', function (): void {
    $manager = etaDeskManager();
    $first = etaDeskLine('ETA-OVERDUE-A', 'PO-OVERDUE', '2026-08-28');
    $second = etaDeskOrderLine(etaDeskVariant('ETA-OVERDUE-B'), 'PO-OVERDUE', '2026-09-04');
    $this->actingAs($manager);

    Livewire::test(ProcurementEtaManagement::class)
        ->call('requestWholeOrder', $first->id, '2026-08-28', etaDeskToken($first))
        ->assertSet('pending.action', 'eta')
        ->assertSet('pending.date', '2026-08-28')
        ->assertSee('28/08/2026')
        ->call('confirmPending');

    expect($first->fresh()->eta_date->toDateString())->toBe('2026-08-28')
        ->and($second->fresh()->eta_date->toDateString())->toBe('2026-08-28');

    $rejected = app(ProcurementEtaManagementService::class)->updateEta(
        $manager,
        [$first->id],
        '2026-08-01',
        [$first->id => etaDeskToken($first->fresh())],
        confirmed: true,
        expandToOrder: true,
    );

    expect($rejected['saved'])->toBeFalse()
        ->and($rejected['message'])->toContain('cannot be in the past')
        ->and($second->fresh()->eta_date->toDateString())->toBe('2026-08-28');
});

it('cancels outstanding quantity without stock, receipt or sibling changes', function (): void {
    $manager = etaDeskManager();
    $line = etaDeskLine('ETA-CANCEL', 'PO-CANCEL', '2026-12-10', [], ['current_available_quantity' => 6, 'inventory_qty' => 6]);
    etaDeskReceipt($line, 4);
    $sibling = etaDeskOrderLine(etaDeskVariant('ETA-KEEP'), 'PO-CANCEL', '2026-12-18');
    $receipts = ProcurementSupplierReceipt::query()->count();

    $preview = app(ProcurementEtaManagementService::class)->cancelOutstanding($manager, $line->id, '', etaDeskToken($line), false);
    expect($preview['saved'])->toBeFalse()->and($line->fresh()->status)->toBe('open');

    $saved = app(ProcurementEtaManagementService::class)->cancelOutstanding(
        $manager,
        $line->id,
        'Supplier will not ship the balance',
        etaDeskToken($line),
        true,
    );

    expect($saved['saved'])->toBeTrue()
        ->and($line->fresh()->status)->toBe('cancelled')
        ->and($line->fresh()->quantity_ordered)->toBe(10)
        ->and($sibling->fresh()->status)->toBe('open')
        ->and((int) $line->variant->fresh()->current_available_quantity)->toBe(6)
        ->and((int) $line->variant->fresh()->inventory_qty)->toBe(6)
        ->and(ProcurementSupplierReceipt::query()->count())->toBe($receipts)
        ->and(ChangeLog::query()->where('field', 'quantity_outstanding')->where('model_id', $line->id)->value('old_value'))->toBe('6')
        ->and(ChangeLog::query()->where('field', 'quantity_outstanding')->where('model_id', $line->id)->value('new_value'))->toBe('0')
        ->and(ChangeLog::query()->where('field', 'cancellation_reason')->value('new_value'))->toBe('Supplier will not ship the balance')
        ->and(app(ProcurementEtaAttentionService::class)->rows()->pluck('sku')->all())->not->toContain('ETA-CANCEL')
        ->and(app(ProcurementEtaAttentionService::class)->rows()->pluck('sku')->all())->toContain('ETA-KEEP');
});

it('closes only the reviewed purchase order and keeps received history', function (): void {
    $manager = etaDeskManager();
    $open = etaDeskLine('ETA-CLOSE', 'PO-CLOSE', '2026-12-09', [], ['current_available_quantity' => 1]);
    etaDeskReceipt($open, 2);
    $archived = etaDeskOrderLine(etaDeskVariant('ETA-CLOSE-ARCH', ['status' => 'archived']), 'PO-CLOSE', '2026-12-08');
    $done = etaDeskOrderLine(etaDeskVariant('ETA-DONE'), 'PO-CLOSE', '2026-12-01');
    etaDeskReceipt($done, 10);
    $done->update(['status' => 'completed', 'completed_at' => now()]);
    $other = etaDeskLine('ETA-OTHER', 'PO-OTHER', '2026-12-12');
    $service = app(ProcurementEtaManagementService::class);

    $preview = $service->closeOrder($manager, $open->supplier_order_id, 'No further cartons', [], false);
    expect($preview['requires_confirmation'])->toBeTrue()
        ->and(collect($preview['pending']['rows'])->pluck('sku')->all())->toEqualCanonicalizing(['ETA-CLOSE', 'ETA-CLOSE-ARCH'])
        ->and(collect($preview['pending']['rows'])->firstWhere('sku', 'ETA-CLOSE-ARCH')['product_status_label'])->toBe('Archived')
        ->and(collect($preview['pending']['rows'])->firstWhere('sku', 'ETA-CLOSE-ARCH')['outstanding'])->toBe(10)
        ->and($preview['message'])->toContain('not listed will not be cancelled')
        ->and($open->fresh()->status)->toBe('open')
        ->and($archived->fresh()->status)->toBe('open');

    $blocked = $service->closeOrder($manager, $open->supplier_order_id, 'No further cartons', [
        $open->id => etaDeskToken($open),
    ], true);
    expect($blocked['saved'])->toBeFalse()
        ->and($archived->fresh()->status)->toBe('open');

    $saved = $service->closeOrder($manager, $open->supplier_order_id, 'No further cartons', [
        $open->id => etaDeskToken($open),
        $archived->id => etaDeskToken($archived),
    ], true);

    expect($saved['saved'])->toBeTrue()
        ->and($open->fresh()->status)->toBe('cancelled')
        ->and($archived->fresh()->status)->toBe('cancelled')
        ->and($done->fresh()->status)->toBe('completed')
        ->and($done->receipts()->count())->toBe(1)
        ->and($other->fresh()->status)->toBe('open')
        ->and((int) $open->variant->fresh()->current_available_quantity)->toBe(1)
        ->and(ChangeLog::query()->where('field', 'closure_reason')->value('new_value'))->toBe('No further cartons')
        ->and(ChangeLog::query()->where('model_type', ProcurementSupplierOrder::class)->where('field', 'purchase_order_status')->value('old_value'))->toBe('Partially received');
});

it('drops a resolved eta from the attention list and keeps the earliest remaining date', function (): void {
    $manager = etaDeskManager();
    $variant = etaDeskVariant('ETA-EARLY');
    $first = etaDeskOrderLine($variant, 'PO-EARLY-1', '2026-12-10');
    $second = etaDeskOrderLine($variant, 'PO-EARLY-2', '2026-12-20');

    app(ProcurementEtaManagementService::class)->updateEta(
        $manager,
        [$first->id],
        '2027-06-01',
        [$first->id => etaDeskToken($first)],
        true,
        false,
    );

    $rows = app(ProcurementEtaAttentionService::class)->rows();
    expect($rows->pluck('order_number')->all())->toBe(['PO-EARLY-2'])
        ->and($variant->product->fresh()->next_eta_date?->toDateString())->toBe('2026-12-20')
        ->and($second->fresh()->eta_date->toDateString())->toBe('2026-12-20');
});

it('clears the shopify next eta metafield only after shopify confirms it', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $mutations = [];
    etaDeskFakeShopify($mutations);
    $manager = etaDeskManager();
    $line = etaDeskLine('ETA-CLEAR', 'PO-CLEAR', '2026-12-10');

    $moved = app(ProcurementEtaManagementService::class)->updateEta(
        $manager,
        [$line->id],
        '2026-12-18',
        [$line->id => etaDeskToken($line->fresh())],
        true,
        false,
    );
    expect($moved['shopify_confirmed'])->toBeTrue()
        ->and($mutations[0]['op'])->toBe('set')
        ->and($line->variant->product->fresh()->next_eta_date?->toDateString())->toBe('2026-12-18');

    $cleared = app(ProcurementEtaManagementService::class)->cancelOutstanding(
        $manager,
        $line->id,
        'Nothing left to arrive',
        etaDeskToken($line->fresh()),
        true,
    );

    expect($cleared['shopify_confirmed'])->toBeTrue()
        ->and($mutations[1]['op'])->toBe('delete')
        ->and($line->variant->product->fresh()->next_eta_date)->toBeNull()
        ->and(ChangeLog::query()->where('field', 'shopify_next_eta_sync')->latest('id')->value('new_value'))->toBe('synced');
});

it('keeps a saved eta when shopify fails and retries through the existing sync', function (): void {
    config(['procurement.next_eta_sync_enabled' => true]);
    $manager = etaDeskManager();
    $line = etaDeskLine('ETA-FAIL', 'PO-FAIL', '2026-12-10');
    $failShopify = true;
    $mutations = [];
    Http::fake(function (Request $request) use (&$failShopify, &$mutations) {
        $query = (string) ($request->data()['query'] ?? '');
        $variables = (array) ($request->data()['variables'] ?? []);
        if ($failShopify && str_contains($query, 'mutation MetafieldsSet')) {
            return Http::response(['data' => ['metafieldsSet' => [
                'metafields' => [],
                'userErrors' => [['message' => 'Definition missing']],
            ]]]);
        }
        if (str_contains($query, 'mutation MetafieldsSet')) {
            $metafield = $variables['metafields'][0] ?? [];
            $mutations[] = $metafield;

            return Http::response(['data' => ['metafieldsSet' => [
                'metafields' => [[
                    'id' => 'gid://shopify/Metafield/1',
                    'namespace' => 'custom',
                    'key' => 'next_eta_date',
                    'type' => 'date',
                    'value' => $metafield['value'] ?? null,
                ]],
                'userErrors' => [],
            ]]]);
        }
        if (str_contains($query, 'ReadNextEtaDate')) {
            $value = $mutations[0]['value'] ?? null;

            return Http::response(['data' => ['product' => [
                'id' => $variables['id'] ?? 'gid://shopify/Product/1',
                'nextEtaDate' => $value === null ? null : ['value' => $value, 'type' => 'date'],
            ]]]);
        }

        return Http::response(['data' => ['product' => ['id' => 'gid://shopify/Product/1']]]);
    });

    $saved = app(ProcurementEtaManagementService::class)->updateEta(
        $manager,
        [$line->id],
        '2027-01-20',
        [$line->id => etaDeskToken($line)],
        true,
        false,
    );
    $product = $line->variant->product->fresh();

    expect($saved['saved'])->toBeTrue()
        ->and($saved['shopify_confirmed'])->toBeFalse()
        ->and($saved['message'])->toContain('has not been confirmed')
        ->and($line->fresh()->eta_date->toDateString())->toBe('2027-01-20')
        ->and($product->next_eta_date?->toDateString())->toBe('2027-01-20')
        ->and($product->next_eta_date_sync_status)->toBe('failed')
        ->and(ChangeLog::query()->where('field', 'shopify_next_eta_sync')->value('new_value'))->toStartWith('failed');

    $failShopify = false;
    $result = app(NextEtaDateSyncService::class)->syncProduct($product->fresh(), (int) $product->next_eta_date_desired_version);

    expect($result['status'])->toBe('synced')
        ->and($product->fresh()->next_eta_date_sync_status)->toBe('synced')
        ->and($mutations[0]['value'])->toBe('2027-01-20');
    expect(fn () => (new SyncNextEtaDateMetafieldJob((int) $product->id, (int) $product->next_eta_date_desired_version - 1))
        ->handle(app(NextEtaDateSyncService::class)))->not->toThrow(Exception::class);
});

it('queues shopify sync without reporting it confirmed', function (): void {
    config([
        'procurement.next_eta_sync_enabled' => true,
        'procurement.queue_connection' => 'database',
    ]);
    $manager = etaDeskManager();
    $line = etaDeskLine('ETA-QUEUE', 'PO-QUEUE', '2026-12-10');

    $saved = app(ProcurementEtaManagementService::class)->updateEta(
        $manager,
        [$line->id],
        '2027-02-02',
        [$line->id => etaDeskToken($line)],
        true,
        false,
    );

    expect($saved['shopify_confirmed'])->toBeFalse()
        ->and($saved['message'])->toContain('queued')
        ->and($line->variant->product->fresh()->next_eta_date_sync_status)->toBe('pending');
});

it('blocks the eta page and direct updates without the permission', function (): void {
    $manager = etaDeskManager();
    $outsider = etaDeskUser('Outsider', 'outsider@leighavenue.co.za');
    $line = etaDeskLine('ETA-PERM', 'PO-PERM', '2026-12-10');
    $this->actingAs($outsider);

    $this->get(route('filament.admin.pages.eta-management'))->assertForbidden();
    expect(fn () => app(ProcurementEtaManagementService::class)->updateEta(
        $outsider,
        [$line->id],
        '2027-03-03',
        [$line->id => etaDeskToken($line)],
        true,
        false,
    ))->toThrow(HttpException::class);
    Livewire::test(ProcurementEtaManagement::class)->assertForbidden();

    $this->actingAs($manager);
    $this->get(route('filament.admin.pages.eta-management'))->assertOk();
    $component = Livewire::test(ProcurementEtaManagement::class);
    $manager->revokePermissionTo(PermissionEnum::ProcurementEtaManage->value);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $manager->unsetRelation('permissions');
    $component->call('saveLineDate', $line->id, '2027-03-03', etaDeskToken($line))->assertForbidden();
    expect($line->fresh()->eta_date->toDateString())->toBe('2026-12-10');
});

it('lets a super admin manage etas without a separate grant', function (): void {
    $super = etaDeskUser('Super Admin', 'super.eta@leighavenue.co.za');
    $role = Role::findOrCreate(RolesEnum::SuperAdmin->value);
    $super->assignRole($role);
    $permission = Permission::findOrCreate(PermissionEnum::ProcurementEtaManage->value);
    $role->revokePermissionTo($permission);
    $super->revokePermissionTo($permission);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $super = $super->fresh();
    $super->unsetRelation('roles');
    $super->unsetRelation('permissions');
    $line = etaDeskLine('ETA-SUPER', 'PO-SUPER', '2026-12-10');

    expect($super->can(PermissionEnum::ProcurementEtaManage->value))->toBeFalse()
        ->and(ProcurementEtaPermission::allows($super))->toBeTrue();

    $this->actingAs($super);
    $this->get(route('filament.admin.pages.eta-management'))->assertOk();
    $saved = app(ProcurementEtaManagementService::class)->updateEta(
        $super,
        [$line->id],
        '2027-05-05',
        [$line->id => etaDeskToken($line)],
        true,
        false,
    );

    expect($saved['saved'])->toBeTrue()
        ->and($line->fresh()->eta_date->toDateString())->toBe('2027-05-05');
});

it('assigns procurement eta management to the existing leanne account and lets a super admin grant or revoke it', function (): void {
    $other = etaDeskUser('Other Person', 'other.person@leighavenue.co.za');
    $leanne = etaDeskUser('Leanne', 'leanne.desk@example.net');

    expect(ProcurementEtaPermission::grantInitial())->toBeTrue()
        ->and($leanne->fresh()->can(PermissionEnum::ProcurementEtaManage->value))->toBeTrue()
        ->and($other->fresh()->can(PermissionEnum::ProcurementEtaManage->value))->toBeFalse()
        ->and($leanne->id)->not->toBe($other->id);

    $leanne->revokePermissionTo(PermissionEnum::ProcurementEtaManage->value);
    $leanne->forceFill(['is_active' => false])->save();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    expect(ProcurementEtaPermission::grantInitial())->toBeFalse()
        ->and($leanne->fresh()->can(PermissionEnum::ProcurementEtaManage->value))->toBeFalse();

    $permission = Permission::findByName(PermissionEnum::ProcurementEtaManage->value);
    $super = etaDeskUser('Super Admin', 'super.admin@leighavenue.co.za');
    $super->assignRole(Role::findOrCreate(RolesEnum::SuperAdmin->value));
    $super->givePermissionTo(Permission::findOrCreate(PermissionEnum::UserManage->value));
    $target = etaDeskUser('Target Editor', 'target.editor@leighavenue.co.za');
    $target->assignRole(Role::findOrCreate(RolesEnum::User->value));
    $this->actingAs($super);

    Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
        ->fillForm([
            'name' => $target->name,
            'email' => $target->email,
            'roles' => [$target->roles()->first()->id],
            'is_active' => true,
            'permissions' => [$permission->id],
        ])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($target->fresh()->can(PermissionEnum::ProcurementEtaManage->value))->toBeTrue();

    Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
        ->fillForm([
            'name' => $target->name,
            'email' => $target->email,
            'roles' => [$target->roles()->first()->id],
            'is_active' => true,
            'permissions' => [],
        ])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($target->fresh()->can(PermissionEnum::ProcurementEtaManage->value))->toBeFalse();
});

it('sends one weekly email to leanne and the other active users', function (): void {
    Mail::fake();
    etaDeskUser('Leanne', 'leanne.desk@example.net');
    etaDeskUser('Nicky', 'nicky@leighavenue.co.za');
    etaDeskUser('Mack', 'mack@mackscs.com');
    etaDeskUser('Old Nicky', 'old.nicky@leighavenue.co.za', ['is_active' => false]);
    etaDeskUser('Claude', 'claude@leighavenue.co.za');
    etaDeskUser('Outside', 'outside@example.com');
    etaDeskUser('SYV Drag Check', 'syv-drag-check@leighavenue.co.za');
    etaDeskLine('ETA-MAIL', 'PO-MAIL', '2026-12-10', [], ['current_available_quantity' => 8]);
    etaDeskLine('ETA-MAIL-DRAFT', 'PO-MAIL-DRAFT', '2026-12-10', ['status' => 'draft']);
    etaDeskLine('ETA-MAIL-ARCH', 'PO-MAIL-ARCH', '2026-12-10', ['status' => 'archived']);

    $this->artisan('procurement:report-eta-attention', ['--dry-run' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('leanne.desk@example.net');
    Mail::assertNothingSent();

    $this->artisan('procurement:report-eta-attention')->assertSuccessful();
    $this->artisan('procurement:report-eta-attention')->assertSuccessful()->expectsOutputToContain('already completed');

    Mail::assertSent(ProcurementEtaReportMail::class, function (ProcurementEtaReportMail $mail): bool {
        $html = $mail->render();

        return $mail->hasTo('leanne.desk@example.net')
            && $mail->hasCc('nicky@leighavenue.co.za')
            && $mail->hasCc('mack@mackscs.com')
            && $mail->hasCc('outside@example.com')
            && $mail->hasCc('claude@leighavenue.co.za')
            && ! $mail->hasCc('leanne.desk@example.net')
            && ! $mail->hasCc('old.nicky@leighavenue.co.za')
            && ! $mail->hasCc('syv-drag-check@leighavenue.co.za')
            && str_contains($html, 'Hi Leanne')
            && str_contains($html, 'Review and Update ETAs')
            && str_contains($html, 'product_status=active')
            && str_contains($html, 'PO-MAIL')
            && ! str_contains($html, 'PO-MAIL-DRAFT')
            && ! str_contains($html, 'PO-MAIL-ARCH')
            && ! str_contains($html, 'ETA-MAIL-DRAFT')
            && ! str_contains($html, 'ETA-MAIL-ARCH')
            && str_contains($html, 'In stock with an overdue outstanding order');
    });
    Mail::assertSentCount(1);
    expect(ProcurementEtaReportDelivery::query()->first()->cc_recipients)->toEqualCanonicalizing([
        'claude@leighavenue.co.za',
        'mack@mackscs.com',
        'nicky@leighavenue.co.za',
        'outside@example.com',
    ]);

    $this->artisan('procurement:report-eta-attention', ['--force' => true])->assertSuccessful();
    Mail::assertSentCount(2);
});

it('skips the weekly email when nothing needs attention and logs an inactive primary recipient', function (): void {
    Mail::fake();
    $this->artisan('procurement:report-eta-attention')->assertSuccessful()->expectsOutputToContain('No email was sent');
    Mail::assertNothingSent();
    expect(ProcurementEtaReportDelivery::query()->value('status'))->toBe('skipped_empty');
    $this->artisan('procurement:report-eta-attention')->expectsOutputToContain('already completed');

    ProcurementEtaReportDelivery::query()->delete();
    etaDeskLine('ETA-INACTIVE-TO', 'PO-INACTIVE-TO', '2026-12-10');
    etaDeskUser('Leanne', 'leanne.desk@example.net', ['is_active' => false]);

    $this->artisan('procurement:report-eta-attention')->assertFailed()->expectsOutputToContain('could not be found');
    Mail::assertNothingSent();
});

it('does not email when only draft or archived products need attention', function (): void {
    Mail::fake();
    etaDeskUser('Leanne', 'leanne@leighavenue.co.za');
    etaDeskLine('ETA-DRAFT-ONLY', 'PO-DRAFT-ONLY', '2026-12-10', ['status' => 'draft']);
    etaDeskLine('ETA-ARCH-ONLY', 'PO-ARCH-ONLY', '2026-12-10', ['status' => 'archived']);

    $this->artisan('procurement:report-eta-attention')->assertSuccessful()->expectsOutputToContain('No email was sent');
    Mail::assertNothingSent();
    expect(ProcurementEtaReportDelivery::query()->value('status'))->toBe('skipped_empty');
});

it('does not send a second report while one execution holds the lock', function (): void {
    Mail::fake();
    etaDeskUser('Leanne', 'leanne@leighavenue.co.za');
    etaDeskLine('ETA-LOCK', 'PO-LOCK', '2026-12-10');
    $lock = Cache::lock(ProcurementEtaReportService::LOCK, 30);
    expect($lock->get())->toBeTrue();

    $this->artisan('procurement:report-eta-attention')->assertSuccessful()->expectsOutputToContain('already running');
    Mail::assertNothingSent();
    $lock->release();

    $this->artisan('procurement:report-eta-attention')->assertSuccessful();
    Mail::assertSentCount(1);
});

it('schedules the eta report for monday at 08:00 in Johannesburg and keeps it configurable', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'procurement:report-eta-attention'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 8 * * 1')
        ->and($event->timezone)->toBe('Africa/Johannesburg')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->filtersPass(app()))->toBeFalse();

    config(['procurement.eta_report_enabled' => true]);
    expect($event->filtersPass(app()))->toBeTrue();
});

it('returns an unauthenticated visitor to eta management after login', function (): void {
    $user = User::factory()->withoutTwoFactor()->create([
        'name' => 'Leanne',
        'email' => 'eta-login@leighavenue.co.za',
        'is_active' => true,
    ]);
    $user->givePermissionTo(Permission::findOrCreate(PermissionEnum::ProcurementEtaManage->value));

    $this->get(route('filament.admin.pages.eta-management'))
        ->assertRedirect(route('filament.admin.auth.login'));
    $this->get(route('filament.admin.auth.login'))->assertRedirect(route('login'));
    expect(session('url.intended'))->toContain('eta-management');

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('filament.admin.pages.eta-management'));
});

it('returns an email visitor to the active product filter after login', function (): void {
    $user = User::factory()->withoutTwoFactor()->create([
        'name' => 'Leanne',
        'email' => 'eta-active-link@leighavenue.co.za',
        'is_active' => true,
    ]);
    $user->givePermissionTo(Permission::findOrCreate(PermissionEnum::ProcurementEtaManage->value));

    $this->get(route('filament.admin.pages.eta-management').'?product_status=active')
        ->assertRedirect(route('filament.admin.auth.login'));
    $this->get(route('filament.admin.auth.login'))->assertRedirect(route('login'));
    expect(session('url.intended'))->toContain('product_status=active');

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('filament.admin.pages.eta-management').'?product_status=active');
});

it('saves a complete eta from the page and leaves an incomplete date unchanged', function (): void {
    $manager = etaDeskManager();
    $line = etaDeskLine('ETA-AUTO', 'PO-AUTO', '2026-12-10');
    $this->actingAs($manager);

    Livewire::test(ProcurementEtaManagement::class)
        ->assertSee('10/12/2026')
        ->assertSee('Update whole PO')
        ->assertDontSee('New ETA')
        ->call('saveLineDate', $line->id, '12/1', etaDeskToken($line))
        ->assertReturned(false);

    expect($line->fresh()->eta_date->toDateString())->toBe('2026-12-10');

    Livewire::test(ProcurementEtaManagement::class)
        ->call('saveLineDate', $line->id, '15/01/2027', etaDeskToken($line))
        ->assertReturned(true);

    expect($line->fresh()->eta_date->toDateString())->toBe('2027-01-15')
        ->and(app(ProcurementEtaAttentionService::class)->rows()->pluck('sku')->all())->not->toContain('ETA-AUTO')
        ->and(ChangeLog::query()->where('source', 'eta_management')->where('field', 'eta_date')->where('model_id', $line->id)->value('new_value'))->toBe('2027-01-15');
});

it('confirms a multi-product eta from the page before saving', function (): void {
    $manager = etaDeskManager();
    $first = etaDeskLine('ETA-UI-A', 'PO-UI', '2026-12-10');
    $second = etaDeskOrderLine(etaDeskVariant('ETA-UI-B'), 'PO-UI', '2026-12-11');
    $this->actingAs($manager);

    Livewire::test(ProcurementEtaManagement::class)
        ->call('requestWholeOrder', $first->id, '2027-07-01', etaDeskToken($first))
        ->assertSet('pending.action', 'eta')
        ->call('confirmPending');

    expect($first->fresh()->eta_date->toDateString())->toBe('2027-07-01')
        ->and($second->fresh()->eta_date->toDateString())->toBe('2027-07-01')
        ->and(app(ProcurementEtaAttentionService::class)->rows()->pluck('sku')->all())->toBe([]);
});

function etaDeskManager(): User
{
    $user = etaDeskUser('ETA Manager', 'eta.manager.'.Str::uuid().'@leighavenue.co.za');
    $user->givePermissionTo(Permission::findOrCreate(PermissionEnum::ProcurementEtaManage->value));

    return $user;
}

function etaDeskUser(string $name, string $email, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'name' => $name,
        'email' => $email,
        'is_active' => true,
    ], $overrides));
}

function etaDeskVariant(string $sku, array $productOverrides = [], array $variantOverrides = []): Variant
{
    $owner = User::factory()->create([
        'email' => Str::uuid().'@example.com',
        'is_active' => false,
    ]);
    $import = Import::query()->create([
        'filename' => $sku.'.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
        'created_by' => $owner->id,
    ]);
    $product = Product::withoutEvents(fn (): Product => Product::query()->create(array_merge([
        'import_id' => $import->id,
        'shopify_id' => 'gid://shopify/Product/'.$sku,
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

    return Variant::withoutEvents(fn (): Variant => Variant::query()->create(array_merge([
        'product_id' => $product->id,
        'shopify_id' => 'gid://shopify/ProductVariant/'.$sku,
        'shopify_inventory_item_id' => 'gid://shopify/InventoryItem/'.$sku,
        'sku' => $sku,
        'sync_state' => Variant::SYNC_STATE_SYNCED,
        'inventory_tracked' => true,
        'current_available_quantity' => 0,
        'inventory_qty' => 0,
        'price' => 100,
    ], $variantOverrides)));
}

function etaDeskLine(string $sku, string $orderNumber, string $eta, array $productOverrides = [], array $variantOverrides = []): ProcurementSupplierOrderLine
{
    return etaDeskOrderLine(etaDeskVariant($sku, $productOverrides, $variantOverrides), $orderNumber, $eta);
}

function etaDeskOrderLine(Variant $variant, string $orderNumber, string $eta): ProcurementSupplierOrderLine
{
    $order = ProcurementSupplierOrder::query()->firstOrCreate(
        ['order_number' => $orderNumber],
        ['uuid' => (string) Str::uuid(), 'source' => 'cms'],
    );

    return ProcurementSupplierOrderLine::query()->create([
        'supplier_order_id' => $order->id,
        'variant_id' => $variant->id,
        'sku' => strtoupper((string) $variant->sku),
        'quantity_ordered' => 10,
        'eta_date' => $eta,
        'status' => 'open',
        'source' => 'cms',
    ]);
}

function etaDeskReceipt(ProcurementSupplierOrderLine $line, int $quantity): void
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

function etaDeskToken(ProcurementSupplierOrderLine $line): string
{
    return app(ProcurementEtaAttentionService::class)->present($line->fresh())['updated_at'];
}

function etaDeskFakeShopify(array &$mutations): void
{
    $remote = null;
    Http::fake(function (Request $request) use (&$mutations, &$remote) {
        $body = $request->data();
        $query = (string) ($body['query'] ?? '');
        $variables = (array) ($body['variables'] ?? []);
        if (str_contains($query, 'mutation MetafieldsSet')) {
            $metafield = $variables['metafields'][0] ?? [];
            $mutations[] = ['op' => 'set', ...$metafield];
            $remote = $metafield['value'] ?? null;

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
            $mutations[] = ['op' => 'delete', ...($variables['metafields'][0] ?? [])];
            $remote = null;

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
                'id' => $variables['id'] ?? 'gid://shopify/Product/1',
                'nextEtaDate' => $remote === null ? null : ['value' => $remote, 'type' => 'date'],
            ]]]);
        }

        return Http::response(['data' => ['product' => ['id' => 'gid://shopify/Product/1', 'nextEtaDate' => null]]]);
    });
}
