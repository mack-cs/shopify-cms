<?php

use App\Enums\RolesEnum;
use App\Filament\Resources\NewProductDraftResource\Pages\EditNewProductDraft;
use App\Models\Image;
use App\Models\Import;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\NewProductDraftCsvImporter;
use App\Services\NewProductDraftRoundtripCsvService;
use App\Services\NewProductDraftShopifyCreator;
use App\Services\StyleEditSelection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

function importLipCsv(string $contents): array
{
    $path = tempnam(sys_get_temp_dir(), 'draft-lip-');
    try {
        file_put_contents($path, $contents);

        return app(NewProductDraftCsvImporter::class)->importFromPath($path);
    } finally {
        unlink($path);
    }
}

beforeEach(function (): void {
    $connection = DB::connection();
    if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
        throw new RuntimeException('LIP tests require a private in-memory SQLite database.');
    }
    Http::fake();
    Bus::fake();
    Storage::fake('shopify_product_images');
    Storage::fake('public');
    config([
        'google_sheets.style_edit_enabled' => false,
        'services.shopify.admin_access_token' => 'isolated-test',
    ]);
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
});

it('imports positive positions by normalized header regardless of column order', function (string $csv, int $position): void {
    expect(importLipCsv($csv)['created'])->toBe(1);
    $draft = NewProductDraft::query()->where('sku', 'LIP-NEW')->sole();
    expect($draft->lifestyle_image_position)->toBe($position)
        ->and($draft->payload ?? [])->not->toHaveKey('LIP');
})->with([
    ["SKU,Title,LIP\nLIP-NEW,New Necklace,1\n", 1],
    [" LIP ,SKU,Title\n  0009  ,LIP-NEW,New Necklace\n", 9],
    ["SKU,LIP ,Title\nLIP-NEW,4294967295,New Necklace\n", 4294967295],
]);

it('defaults new drafts to null with older or blank templates', function (string $csv): void {
    expect(importLipCsv($csv)['created'])->toBe(1)
        ->and(NewProductDraft::query()->sole()->lifestyle_image_position)->toBeNull();
})->with([
    "SKU,Title\nLIP-NEW,New Necklace\n",
    "SKU,LIP,Title\nLIP-NEW,  ,New Necklace\n",
]);

it('updates by existing SKU and preserves the position on blank and missing cells', function (): void {
    $draft = NewProductDraft::create(['sku' => 'LIP-EXISTING', 'title' => 'Existing necklace', 'lifestyle_image_position' => 2]);

    expect(importLipCsv("SKU,LIP\nlip-existing,12\n")['updated'])->toBe(1)
        ->and($draft->refresh()->lifestyle_image_position)->toBe(12);
    expect(importLipCsv("SKU,LIP\nLIP-EXISTING, \n")['updated'])->toBe(1)
        ->and($draft->refresh()->lifestyle_image_position)->toBe(12);
    expect(importLipCsv("SKU,Name\nLIP-EXISTING,Updated necklace\n")['updated'])->toBe(1)
        ->and($draft->refresh()->lifestyle_image_position)->toBe(12)
        ->and($draft->title)->toBe('Updated necklace');
});

it('rejects duplicate normalized LIP headers before writing drafts', function (string $headers): void {
    expect(fn () => importLipCsv("{$headers}\nLIP-NEW,New Necklace,2,3\n"))
        ->toThrow(ValidationException::class, 'more than one LIP column');
    expect(NewProductDraft::count())->toBe(0);
})->with(['SKU,Title,LIP,LIP', 'SKU,Title,LIP, lip ']);

it('rejects invalid LIP values and rolls back the import', function (string $position): void {
    expect(fn () => importLipCsv("SKU,Title,LIP\nLIP-OK,Valid,1\nLIP-BAD,Invalid,{$position}\n"))
        ->toThrow(ValidationException::class, 'Row 3: LIP must be a whole number');
    expect(NewProductDraft::count())->toBe(0);
})->with(['0', '-1', '2.5', 'two', '4294967296', '99999999999999999999999999999999', '1e2']);

it('retains existing aliases and preserves unrecognized columns in the extra payload', function (): void {
    expect(importLipCsv("SKU,Product Name,Inventory Available in Stock,notes,co,Lifestyle Image Position,LIP\nLIP-NEW,New Necklace,9,note,code,unmapped,7\n")['created'])->toBe(1);
    $draft = NewProductDraft::query()->sole();
    expect($draft->title)->toBe('New Necklace')
        ->and($draft->variant_inventory_qty)->toBe(9)
        ->and($draft->lifestyle_image_position)->toBe(7)
        ->and($draft->payload)->toMatchArray(['notes' => 'note', 'co' => 'code', 'Lifestyle Image Position' => 'unmapped'])
        ->not->toHaveKey('LIP');
});

it('honors pending approval and active editor locks', function (): void {
    $approver = User::factory()->create();
    $draft = NewProductDraft::create(['sku' => 'LIP-LOCKED', 'title' => 'Locked draft', 'lifestyle_image_position' => 3]);
    $approval = $draft->approvals()->create(['user_id' => $approver->id, 'approval_version' => $draft->refresh()->approval_version]);
    $csv = "SKU,LIP\nLIP-LOCKED,4\n";

    expect(importLipCsv($csv)['skipped_pending_approval'])->toBe(1)
        ->and($draft->refresh()->lifestyle_image_position)->toBe(3);
    $approval->delete();
    $this->actingAs(User::factory()->create());
    expect($draft->acquireEditLock($approver->id))->toBeTrue();
    expect(fn () => importLipCsv($csv))->toThrow(ValidationException::class, 'another user is editing');
    expect($draft->refresh()->lifestyle_image_position)->toBe(3);
});

it('retains the UVP-only import workflow when LIP is present', function (): void {
    $draft = NewProductDraft::create(['sku' => 'LIP-UVP', 'title' => 'Existing draft', 'lifestyle_image_position' => 2]);
    $result = importLipCsv("SKU,UVP,LIP\nLIP-UVP,Updated UVP,4\nMISSING,No draft,1\n");

    expect($result['updated'])->toBe(1)
        ->and($result['skipped_reference_validation'])->toBe(1)
        ->and($draft->refresh()->uvp_short_paragraph)->toBe('Updated UVP')
        ->and($draft->lifestyle_image_position)->toBe(4)
        ->and(NewProductDraft::count())->toBe(1);
});

it('retains Style Edit validation when LIP is present', function (): void {
    config(['google_sheets.style_edit_enabled' => true]);
    expect(fn () => importLipCsv("SKU,Title,LIP\nLIP-STSE,New Necklace,1\n"))
        ->toThrow(ValidationException::class, 'Row 2 (LIP-STSE). Add the "Shop the Style Edit" column');
    expect(fn () => importLipCsv("LIP,SKU,Title,Shop The Style\n1,LIP-STSE,New Necklace,\n"))
        ->toThrow(ValidationException::class, 'Row 2 (LIP-STSE). Fill in the blank "Shop The Style" cell. Enter a valid Shop Your Vibe look or "No applicable look" if none applies.');

    $csv = "SKU,Title,Shop the Style Edit,LIP\nLIP-STSE,New Necklace,No applicable look,1\n";
    expect(importLipCsv($csv)['created'])->toBe(1)
        ->and(NewProductDraft::query()->where('sku', 'LIP-STSE')->sole()->lifestyle_image_position)->toBe(1);
});

it('imports a stack and keeps its gallery, approvals and external jobs unchanged on a LIP-only update', function (): void {
    $owner = User::factory()->create();
    $import = Import::create(['filename' => 'lip.csv', 'mode' => 'overwrite', 'status' => 'ready', 'created_by' => $owner->id]);
    $component = Product::create(['import_id' => $import->id, 'handle' => 'lip-component', 'title' => 'Component']);
    expect(importLipCsv("SKU,Title,Type,Component Product Handles,LIP\nLIP-STACK,New Stack,Stack,lip-component,2\n")['created'])->toBe(1);
    $draft = NewProductDraft::query()->where('sku', 'LIP-STACK')->sole();
    expect($draft->bundle_product_ids)->toBe([$component->id])
        ->and($draft->lifestyle_image_position)->toBe(2);

    $product = Product::create([
        'import_id' => $import->id, 'handle' => 'lip-stack', 'title' => 'New Stack',
        'type' => 'Stack', 'shopify_id' => 'gid://shopify/Product/7001', 'status' => 'draft',
    ]);
    Variant::create(['product_id' => $product->id, 'sku' => 'LIP-STACK']);
    NewProductDraft::withoutEvents(fn () => $draft->update(['handle' => $product->handle, 'shopify_id' => $product->shopify_id]));
    $image = Image::withoutEvents(fn () => Image::create(['product_id' => $product->id, 'position' => 1]));
    $draftVersion = $draft->refresh()->approval_version;
    $productVersion = $product->refresh()->approval_version;
    Bus::fake();

    expect(importLipCsv("SKU,LIP\nLIP-STACK,10\n")['updated'])->toBe(1)
        ->and($draft->refresh()->lifestyle_image_position)->toBe(10)
        ->and($draft->approval_version)->toBe($draftVersion)
        ->and($product->refresh()->approval_version)->toBe($productVersion)
        ->and($image->refresh()->position)->toBe(1)
        ->and($product->allImages()->count())->toBe(1);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();

    $method = new ReflectionMethod(NewProductDraftShopifyCreator::class, 'productSetInput');
    $creator = app(NewProductDraftShopifyCreator::class);
    $withLip = $method->invoke($creator, $draft, false);
    $draft->lifestyle_image_position = null;
    expect($withLip)->toBe($method->invoke($creator, $draft, false));
});

it('includes LIP only when selected for a round-trip export and imports it again', function (): void {
    $draft = NewProductDraft::create([
        'title' => 'Exportable', 'handle' => 'lip-export', 'sku' => 'LIP-EXPORT', 'lifestyle_image_position' => 17,
    ]);
    $exports = app(NewProductDraftRoundtripCsvService::class);
    $selection = ['sku', 'lifestyle_image_position'];
    $export = $exports->exportDrafts([$draft], $selection);
    $csv = Storage::disk($export['disk'])->get($export['path']);
    $header = str_getcsv(strtok($csv, "\n"));
    $expectedHeader = ['Draft ID', 'Handle', 'Shopify ID', 'SKU', 'LIP'];
    if (StyleEditSelection::enabled()) {
        $expectedHeader[] = StyleEditSelection::HEADER;
    }
    expect($header)->toBe($expectedHeader);
    $draft->update(['lifestyle_image_position' => 4]);
    expect(importLipCsv($csv)['updated'])->toBe(1)
        ->and($draft->refresh()->lifestyle_image_position)->toBe(17);

    $export = $exports->exportDrafts([$draft], ['sku']);
    $csv = Storage::disk($export['disk'])->get($export['path']);
    expect(str_getcsv(strtok($csv, "\n")))->not->toContain('LIP');
});

it('displays the position on the draft page and lets an authorized editor correct and clear it', function (): void {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate(RolesEnum::Admin->value));
    $this->actingAs($user);
    $draft = NewProductDraft::create(['sku' => 'LIP-EDIT', 'title' => 'Edit position', 'lifestyle_image_position' => 7]);
    $version = $draft->refresh()->approval_version;

    $page = Livewire::test(EditNewProductDraft::class, ['record' => $draft->id])
        ->assertSee('Lifestyle Image Position (LIP)')
        ->assertSee('Edit LIP')
        ->callFormComponentAction('lifestyle_image_position_display', 'editLifestyleImagePosition', ['position' => '0'])
        ->assertHasFormComponentActionErrors(['position'])
        ->setFormComponentActionData(['position' => '11'])
        ->callMountedFormComponentAction()
        ->assertHasNoFormComponentActionErrors();
    expect($draft->refresh()->lifestyle_image_position)->toBe(11);
    $page->callFormComponentAction('lifestyle_image_position_display', 'editLifestyleImagePosition', ['position' => ''])
        ->assertHasNoFormComponentActionErrors()->assertSee('Not set');
    expect($draft->refresh()->lifestyle_image_position)->toBeNull()
        ->and($draft->approval_version)->toBe($version);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('sets an unspecified LIP and exposes it through both scoped API representations', function (): void {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate(RolesEnum::Admin->value));
    $this->actingAs($user);
    config([
        'external_agent.token_hashes' => ['lip-editor-test' => hash('sha256', 'fixture-token')],
        'external_agent.read_statuses' => ['draft'],
    ]);
    $import = Import::create(['filename' => 'lip-linked.csv', 'mode' => 'overwrite', 'status' => 'ready', 'created_by' => $user->id]);
    $product = Product::withoutEvents(fn () => Product::create([
        'import_id' => $import->id, 'handle' => 'lip-linked', 'title' => 'Linked stack',
        'shopify_id' => 'gid://shopify/Product/7100', 'status' => 'draft', 'is_bundle' => true,
    ]));
    $draft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'sku' => 'LIP-LINKED', 'handle' => $product->handle, 'shopify_id' => $product->shopify_id, 'title' => $product->title,
    ]));
    $image = Image::withoutEvents(fn () => Image::create(['product_id' => $product->id, 'position' => 1]));
    $productBefore = $product->refresh()->getRawOriginal();
    $imageBefore = $image->refresh()->getRawOriginal();

    Livewire::test(EditNewProductDraft::class, ['record' => $draft->id])
        ->assertSee('Not set')
        ->callFormComponentAction('lifestyle_image_position_display', 'editLifestyleImagePosition', ['position' => '9'])
        ->assertHasNoFormComponentActionErrors();

    $this->withToken('fixture-token')->getJson("/api/v1/product-drafts/{$draft->id}")->assertOk()
        ->assertJsonPath('data.lifestyle_image_position', 9);
    $this->getJson("/api/v1/products/{$product->id}")->assertOk()->assertJsonPath('data.lifestyle_image_position', 9);
    expect($product->refresh()->getRawOriginal())->toBe($productBefore)
        ->and($image->refresh()->getRawOriginal())->toBe($imageBefore);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('disables the inline LIP action during pending approval or another editor session', function (): void {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate(RolesEnum::Admin->value));
    $other = User::factory()->create();
    $this->actingAs($user);
    $draft = NewProductDraft::create(['sku' => 'LIP-FORM-LOCK', 'title' => 'Locked draft', 'lifestyle_image_position' => 4])->refresh();
    $approval = $draft->approvals()->create(['user_id' => $other->id, 'approval_version' => $draft->approval_version]);

    Livewire::test(EditNewProductDraft::class, ['record' => $draft->id])
        ->assertFormComponentActionDisabled('lifestyle_image_position_display', 'editLifestyleImagePosition');
    $approval->delete();
    $draft->releaseEditLock($user->id);
    expect($draft->acquireEditLock($other->id))->toBeTrue();
    Livewire::test(EditNewProductDraft::class, ['record' => $draft->id])
        ->assertFormComponentActionDisabled('lifestyle_image_position_display', 'editLifestyleImagePosition');
    expect($draft->refresh()->lifestyle_image_position)->toBe(4);
});
