<?php

use App\Filament\Resources\ManualStockTransactionResource;
use App\Filament\Resources\ManualStockTransactionResource\Pages\CreateManualStockTransaction;
use App\Models\ManualStockTransaction;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Services\ManualStock\ManualStockOrderImporter;
use App\Services\ManualStockTransactionService;
use App\Services\Shopify\ShopifyInventoryAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

uses(RefreshDatabase::class);
require_once __DIR__.'/../Support/InventoryAuthorizationFixture.php';
require_once __DIR__.'/../Support/ManualStockFixture.php';
beforeEach(function () {
    $this->actingAs(inventoryAuthorizedUser());
});

function orderImportCsv(string $contents, string $name = 'order.csv'): string
{
    $path = tempnam(sys_get_temp_dir(), 'order').'.csv';
    file_put_contents($path, $contents);

    return $path;
}

function orderImportXlsx(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'order').'.xlsx';
    $sheet = '<?xml version="1.0" encoding="UTF-8"?>'
        .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    foreach (array_values($rows) as $index => $row) {
        $number = $index + 1;
        $sheet .= '<row r="'.$number.'">';
        foreach (array_values($row) as $column => $value) {
            $letter = chr(65 + $column);
            $sheet .= '<c r="'.$letter.$number.'" t="inlineStr"><is><t>'.htmlspecialchars((string) $value, ENT_XML1).'</t></is></c>';
        }
        $sheet .= '</row>';
    }
    $sheet .= '</sheetData></worksheet>';
    if (is_file($path)) {
        unlink($path);
    }
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $zip->close();

    return $path;
}

it('imports a csv, consolidates duplicate skus, and does not create an order', function (): void {
    $import = manualStockImport('order-csv');
    $first = manualStockProduct($import, 'First', 'LRB0004', 1101);
    manualStockProduct($import, 'Second', 'LRB0150', 1102);
    $path = orderImportCsv("SKU,Quantity\n\nLRB0004,2\nLRB0150,3\nLRB0004,3\n, \n");
    $result = app(ManualStockOrderImporter::class)->import($path, 'order.csv');

    expect(ManualStockTransaction::query()->count())->toBe(0)
        ->and($result['errors'])->toBe([])
        ->and($result['lines'])->toHaveCount(2)
        ->and(collect($result['lines'])->firstWhere('sku', 'LRB0004')['quantity'])->toBe(5)
        ->and(collect($result['lines'])->firstWhere('product_id', $first->id)['product_title'])->toBe('First');
});

it('imports an excel workbook with the same columns', function (): void {
    $import = manualStockImport('order-xlsx');
    manualStockProduct($import, 'Sheet Product', 'LRB0132', 1103);
    $path = orderImportXlsx([['SKU', 'Quantity'], ['LRB0132', '2']]);
    $result = app(ManualStockOrderImporter::class)->import($path, 'order.xlsx');

    expect($result['errors'])->toBe([])
        ->and($result['lines'][0]['sku'])->toBe('LRB0132')
        ->and($result['lines'][0]['quantity'])->toBe(2);
});

it('reports unknown skus, invalid quantities, inactive products and ambiguous matches', function (): void {
    $import = manualStockImport('order-errors');
    manualStockProduct($import, 'Known', 'LRB0004', 1104);
    $inactive = Product::create(['import_id' => $import->id, 'shopify_id' => 'gid://shopify/Product/1105', 'handle' => 'inactive-sku', 'title' => 'Inactive', 'status' => 'draft']);
    $inactive->variants()->create(['sku' => 'INACTIVE', 'shopify_inventory_item_id' => 'gid://shopify/InventoryItem/1105', 'sync_state' => 'synced', 'inventory_tracked' => true]);
    $left = manualStockProduct($import, 'Left', 'AMBIG', 1106);
    $right = manualStockProduct($import, 'Right', 'AMBIG', 1107);
    expect($left->id)->not->toBe($right->id);

    $importer = app(ManualStockOrderImporter::class);
    expect($importer->import(orderImportCsv("SKU,Quantity\nMISSING,1\nLRB0004,0\nLRB0004,-2\nLRB0004,1.5\nLRB0004,abc\n"), 'bad.csv')['lines'])->toBe([])
        ->and(collect($importer->import(orderImportCsv("SKU,Quantity\nMISSING,1\n"), 'missing.csv')['errors'])->pluck('message')->implode(' '))->toContain('Unknown SKU MISSING')
        ->and(collect($importer->import(orderImportCsv("SKU,Quantity\nINACTIVE,2\n"), 'inactive.csv')['errors'])->pluck('message')->implode(' '))->toContain('not on an active product')
        ->and(collect($importer->import(orderImportCsv("SKU,Quantity\nAMBIG,2\n"), 'ambig.csv')['errors'])->pluck('message')->implode(' '))->toContain('matches more than one product')
        ->and(collect($importer->import(orderImportCsv("Code,Qty\nLRB0004,1\n"), 'headers.csv')['errors'])->pluck('message')->implode(' '))->toContain('SKU and Quantity');
});

it('appends or replaces imported lines without dropping products silently', function (): void {
    $importer = app(ManualStockOrderImporter::class);
    $existing = [['product_id' => 1, 'sku' => 'LRB0004', 'product_title' => 'Keep', 'quantity' => 2, 'last_valid_quantity' => 2]];
    $incoming = [['product_id' => 1, 'sku' => 'LRB0004', 'product_title' => 'Keep', 'quantity' => 3, 'last_valid_quantity' => 3], ['product_id' => 2, 'sku' => 'LRB0150', 'product_title' => 'Add', 'quantity' => 1, 'last_valid_quantity' => 1]];

    $appended = $importer->merge($existing, $incoming, 'append');
    $replaced = $importer->merge($existing, $incoming, 'replace');

    expect(collect($appended)->firstWhere('sku', 'LRB0004')['quantity'])->toBe(5)
        ->and($appended)->toHaveCount(2)
        ->and($replaced)->toHaveCount(2)
        ->and(collect($replaced)->firstWhere('sku', 'LRB0004')['quantity'])->toBe(3);
});

it('offers the downloadable order template', function (): void {
    $this->withoutMiddleware()
        ->get(route('filament.admin.manual-orders.product-template'))
        ->assertOk()
        ->assertHeader('content-disposition')
        ->assertSee('SKU,Quantity', false)
        ->assertSee('LRB0004,5', false);
});

it('shows the bulk product section on the manual order form', function (): void {
    $this->withoutMiddleware()
        ->get(ManualStockTransactionResource::getUrl('create'))
        ->assertOk()
        ->assertSee('Upload order products')
        ->assertSee('Drag and drop a CSV or Excel file here.')
        ->assertSee('Browse files')
        ->assertSee('Download template')
        ->assertSee('Transaction details')
        ->assertSee('Order processing')
        ->assertDontSee('Copy template')
        ->assertSee('Supported formats: CSV, XLSX · Required columns: SKU, Quantity')
        ->assertDontSee('Uploading a file does not create the order')
        ->assertSee('Add product');
});

it('fills the order form from a csv and asks before replacing products already there', function (): void {
    $product = manualStockProduct(manualStockImport('order-livewire'), 'Livewire Product', 'LIVECSV', 1201);
    $other = manualStockProduct(manualStockImport('order-livewire-2'), 'Other Product', 'OTHERCSV', 1202);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(['location_id' => 'gid://shopify/Location/1', 'available' => 4, 'on_hand' => 4, 'committed' => 0]);
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    $component = Livewire::test(CreateManualStockTransaction::class)
        ->set('orderFile', UploadedFile::fake()->createWithContent('order.csv', "SKU,Quantity\nLIVECSV,2\nLIVECSV,1\n"))
        ->assertSet('importErrors', [])
        ->assertCount('orderLines', 1);

    expect($component->get('orderLines')[0]['quantity'])->toBe(3)
        ->and($component->get('orderLines')[0]['product_id'])->toBe($product->id)
        ->and($component->get('inventoryPreview')['lines'][0]['shopify_available'])->toBe(4)
        ->and($component->get('inventoryPreview')['lines'][0]['projected_remaining'])->toBe(1);

    $component->set('orderFile', UploadedFile::fake()->createWithContent('more.csv', "SKU,Quantity\nOTHERCSV,2\n"))
        ->assertSet('importChoiceRequired', true)
        ->call('applyPendingImport', 'append')
        ->assertCount('orderLines', 2);

    $component->set('orderLines.0.quantity', 9)
        ->assertSet('overrideConfirmed', false);

    expect(ManualStockTransaction::query()->count())->toBe(0)
        ->and($other->variants()->value('sku'))->toBe('OTHERCSV');
});

it('blocks an immediate order that would make on-hand inventory negative and still allows a deferred save', function (): void {
    $product = manualStockProduct(manualStockImport('order-short-ui'), 'Short UI', 'SHORTUI', 1203);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(['location_id' => 'gid://shopify/Location/1', 'available' => 4, 'on_hand' => 1, 'committed' => 2, 'reserved' => 1]);
    $shopify->shouldNotReceive('decreaseOnHand');
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);

    $lines = [[
        'product_id' => $product->id,
        'variant_id' => $product->variants()->value('id'),
        'sku' => 'SHORTUI',
        'product_title' => 'Short UI',
        'quantity' => 4,
        'last_valid_quantity' => 4,
    ]];

    Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_PROCESS)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('orderLines', $lines)
        ->call('refreshOrderInventory')
        ->assertSee(ManualStockTransaction::ON_HAND_BLOCKED)
        ->assertSee('On-hand inventory')
        ->assertSee('Requested deduction')
        ->assertSee('Shortfall')
        ->assertSee('Refresh Shopify inventory')
        ->assertSee('Available')
        ->assertSee('Committed')
        ->assertSee('Reserved')
        ->assertSee('SHORTUI')
        ->assertDontSee('Do you want to continue with negative inventory?')
        ->assertDontSee(ManualStockTransaction::OVERRIDE_CONFIRMATION)
        ->assertSeeInOrder([
            'Transaction details',
            'Products',
            'Order processing',
            ManualStockTransaction::ON_HAND_BLOCKED,
            'Create & deduct inventory',
        ])
        ->call('create')
        ->assertHasErrors(['inventory' => ManualStockTransaction::ON_HAND_BLOCKED]);

    expect(ManualStockTransaction::query()->count())->toBe(0);

    Livewire::test(CreateManualStockTransaction::class)
        ->set('data.processing_mode', ManualStockTransaction::MODE_DEFERRED)
        ->set('data.recipient_name', 'Recipient')
        ->set('data.transaction_date', now()->toDateString())
        ->set('orderLines', $lines)
        ->call('create')
        ->assertHasNoErrors();

    $saved = ManualStockTransaction::query()->with('items', 'impacts')->first();
    expect($saved)->not->toBeNull()
        ->and($saved->items)->toHaveCount(1)
        ->and($saved->inventory_override_authorised)->toBeFalse()
        ->and($saved->inventory_update_status)->toBe('pending')
        ->and($saved->impacts->where('status', 'completed'))->toHaveCount(0);
});

it('keeps a stack import on the ordered sku and previews combined component demand', function (): void {
    $import = manualStockImport('order-stack-preview');
    $component = manualStockProduct($import, 'Preview Component', 'PRECOMP', 1204);
    $stack = manualStockProduct($import, 'Preview Stack', 'PRESTACK', 1205);
    NewProductDraft::create(['title' => $stack->title, 'handle' => $stack->handle, 'shopify_id' => $stack->shopify_id, 'sku' => 'PRESTACK',
        'bundle_product_ids' => [$component->id], 'bundle_component_quantities' => [['product_id' => $component->id, 'quantity' => 2]]]);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->once()->andReturn(['location_id' => 'loc-1', 'available' => 3, 'on_hand' => 3, 'committed' => 0]);
    $preview = (new ManualStockTransactionService($shopify))->previewLines([[
        'product_id' => $stack->id, 'sku' => 'PRESTACK', 'product_title' => $stack->title, 'quantity' => 2,
    ]], false);

    expect($preview['warnings'])->toHaveCount(1)
        ->and($preview['warnings'][0]['sku'])->toBe('PRECOMP')
        ->and($preview['warnings'][0]['quantity'])->toBe(4)
        ->and($preview['warnings'][0]['projected_remaining'])->toBe(-1)
        ->and($preview['lines'][0]['status'])->toBe('insufficient');
});
