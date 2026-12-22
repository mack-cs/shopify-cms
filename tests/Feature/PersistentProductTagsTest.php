<?php

use App\Models\Import;
use App\Models\NewProductDraft;
use App\Models\NewProductDraftApproval;
use App\Models\PrepopulationRule;
use App\Models\Product;
use App\Models\Tag;
use App\Models\User;
use App\Models\Variant;
use App\Services\EngravedOptionSelection;
use App\Services\GoogleSheets\EngravedOptionReferenceSync;
use App\Services\GoogleSheets\GoogleServiceAccountTokenProvider;
use App\Services\NewProductDraftCsvImporter;
use App\Services\NewProductDraftProductSync;
use App\Services\NewProductDraftSeeder;
use App\Services\NewProductDraftShopifyCreator;
use App\Services\PersistentProductTags;
use App\Services\StyleEditSelection;
use App\Services\TagNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'google_sheets.style_edit_enabled' => true,
        'new_in_expiration.enforcement_enabled' => false,
        'services.shopify.shop' => 'test-shop.myshopify.com',
        'services.shopify.admin_access_token' => 'test-token',
        'services.shopify.api_version' => '2026-01',
        'services.shopify.inventory_location_id' => 'gid://shopify/Location/7',
    ]);
    app(StyleEditSelection::class)->discover(['gold-stse']);
    app(EngravedOptionSelection::class)->discover(EngravedOptionSelection::KNOWN);
    PrepopulationRule::query()->create([
        'collection_name' => 'Livi Road',
        'handle' => 'livi-road',
        'behavior' => PrepopulationRule::BEHAVIOR_AUTO_ON_COLLECTION_SELECTION,
        'add_tags' => ['livi-road'],
        'remove_tags' => [],
        'auto_type' => 'Bracelets',
    ]);
});

it('discovers engraving tags, ignores unrelated tags, and keeps exact shopify values', function (): void {
    $selection = app(EngravedOptionSelection::class);
    $selection->discover(['Chevron-Engrave', 'future-engrave', 'bracelet', 'engrave-prefix', 'large-facets-engrave']);

    expect($selection->catalogue())->toContain('chevron-engrave')
        ->and($selection->catalogue())->toContain('future-engrave')
        ->and($selection->catalogue())->toContain('large-facets-engrave')
        ->and($selection->catalogue())->not->toContain('bracelet')
        ->and(Tag::query()->where('name', 'future-engrave')->exists())->toBeTrue()
        ->and($selection->validate('rectangle-engrave, rounded-engrave, rectangle-engrave'))->toBe(['rectangle-engrave', 'rounded-engrave']);

    expect(fn () => $selection->validate('not-an-engraving'))->toThrow(ValidationException::class);
});

it('writes discovered engraving tags to LA Dropdowns column T and keeps the list if discovery is empty', function (): void {
    $this->mock(GoogleServiceAccountTokenProvider::class)->shouldReceive('token')->andReturn('fake-token');
    $id = '1uJd1ohHPu3oJ51HlLnxy6agZrnikeB-qcXOedpgPVaY';
    $values = [['LR Engraved Options'], ['chevron-engrave']];
    Http::fake(function (Request $request) use ($id, &$values) {
        expect(rawurldecode($request->url()))->toContain("/spreadsheets/{$id}/values");
        if ($request->method() === 'GET') {
            expect(rawurldecode($request->url()))->toContain("'LA Dropdowns'!T1:T");

            return Http::response(['values' => $values]);
        }
        expect($request['data'][0]['range'])->toStartWith("'LA Dropdowns'!T1:T");
        $values = $request['data'][0]['values'];

        return Http::response([]);
    });

    app(EngravedOptionReferenceSync::class)->sync();

    expect($values[0])->toBe(['LR Engraved Options'])
        ->and(collect($values)->flatten()->all())->toContain('chevron-engrave')
        ->and(collect($values)->flatten()->all())->toContain('large-facets-engrave')
        ->and(collect($values)->flatten()->all())->toContain('square-medium-engrave');
});

it('creates a new product with multiple engraving tags and additional tags', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'lr-engrave-new-');
    file_put_contents($path, "SKU,Title,Collection Tag,Additional Tags,LR Engraved Options,Shop the Style Edit\nLR-NEW,Engraved Bracelet,Livi Road,\"deep-water-days, wildflower-coast\",\"chevron-engrave, rounded-engrave\",gold-stse\n");
    try {
        expect(app(NewProductDraftCsvImporter::class)->importFromPath($path)['created'])->toBe(1);
    } finally {
        unlink($path);
    }

    $draft = NewProductDraft::query()->where('sku', 'LR-NEW')->sole();
    $tags = TagNormalizer::parseTokens($draft->tags);

    expect($draft->additional_tags)->toContain('deep-water-days')
        ->and($draft->engraved_options)->toContain('chevron-engrave')
        ->and($tags)->toContain('chevron-engrave')
        ->and($tags)->toContain('rounded-engrave')
        ->and($tags)->toContain('deep-water-days')
        ->and($tags)->toContain('wildflower-coast')
        ->and($tags)->toContain('gold-stse');
});

it('allows products without engraving options and older templates without the new column', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'lr-engrave-old-');
    file_put_contents($path, "SKU,Title,Collection Tag,Shop the Style Edit\nLR-PLAIN,Plain Bracelet,Livi Road,gold-stse\n");
    try {
        expect(app(NewProductDraftCsvImporter::class)->importFromPath($path)['created'])->toBe(1);
    } finally {
        unlink($path);
    }

    $draft = NewProductDraft::query()->where('sku', 'LR-PLAIN')->sole();
    expect(EngravedOptionSelection::tags($draft->tags))->toBe([])
        ->and($draft->engraved_options)->toBeNull();
});

it('keeps additional and engraving tags after a later collection import with blank persistent columns', function (): void {
    $first = tempnam(sys_get_temp_dir(), 'lr-keep-1-');
    file_put_contents($first, "SKU,Title,Collection Tag,Additional Tags,LR Engraved Options,Shop the Style Edit\nLR-KEEP,Keep Bracelet,Livi Road,deep-water-days,chevron-engrave,gold-stse\n");
    try {
        app(NewProductDraftCsvImporter::class)->importFromPath($first);
    } finally {
        unlink($first);
    }

    $second = tempnam(sys_get_temp_dir(), 'lr-keep-2-');
    file_put_contents($second, "SKU,Title,Collection Tag,Additional Tags,LR Engraved Options\nLR-KEEP,Renamed Bracelet,Livi Road,,\n");
    try {
        expect(app(NewProductDraftCsvImporter::class)->importFromPath($second)['updated'])->toBe(1);
    } finally {
        unlink($second);
    }

    $draft = NewProductDraft::query()->where('sku', 'LR-KEEP')->sole();
    $tags = TagNormalizer::parseTokens($draft->tags);
    expect($draft->title)->toBe('Renamed Bracelet')
        ->and($tags)->toContain('deep-water-days')
        ->and($tags)->toContain('chevron-engrave')
        ->and($tags)->toContain('gold-stse')
        ->and(array_count_values($tags)['deep-water-days'])->toBe(1);
});

it('updates an existing product draft with engraving tags and preserves unrelated tags', function (): void {
    $draft = NewProductDraft::create([
        'sku' => 'LR-EXIST',
        'title' => 'Existing Bracelet',
        'type' => 'Bracelets',
        'tags' => 'livi-road, bracelet, enamel, gold-stse',
        'payload' => [StyleEditSelection::KEY => ['none' => false, 'baseline' => ['gold-stse']]],
    ]);

    $path = tempnam(sys_get_temp_dir(), 'lr-exist-');
    file_put_contents($path, "SKU,LR Engraved Options\nLR-EXIST,\"slims-engrave, square-medium-engrave\"\n");
    try {
        expect(app(NewProductDraftCsvImporter::class)->importFromPath($path)['updated'])->toBe(1);
    } finally {
        unlink($path);
    }

    $tags = TagNormalizer::parseTokens($draft->refresh()->tags);
    expect($tags)->toContain('enamel')
        ->and($tags)->toContain('gold-stse')
        ->and($tags)->toContain('slims-engrave')
        ->and($tags)->toContain('square-medium-engrave');
});

it('rejects unknown engraving tags on import', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'lr-bad-');
    file_put_contents($path, "SKU,Title,LR Engraved Options,Shop the Style Edit\nLR-BAD,Bad Bracelet,mystery-engrave,gold-stse\n");
    try {
        expect(fn () => app(NewProductDraftCsvImporter::class)->importFromPath($path))
            ->toThrow(ValidationException::class);
    } finally {
        unlink($path);
    }
});

it('sends merged engraving and additional tags when creating a shopify product', function (): void {
    $draft = approvedPersistentTagsDraft([
        'tags' => 'bracelet, livi-road, gold-stse, deep-water-days, chevron-engrave',
        'additional_tags' => 'deep-water-days',
        'engraved_options' => 'chevron-engrave',
    ]);
    $productSetTags = null;

    Http::fake(function ($request) use (&$productSetTags, $draft) {
        $query = (string) ($request->data()['query'] ?? '');
        if ($lookup = persistentTagsDraftLookup($query)) {
            return $lookup;
        }
        if (str_contains($query, 'query VibeProductTags')) {
            return Http::response(['data' => ['product' => [
                'id' => 'gid://shopify/Product/1402',
                'tags' => TagNormalizer::parseTokens($draft->tags),
            ]]]);
        }
        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetTags = $request->data()['variables']['input']['tags'] ?? null;

            return Http::response(['data' => ['productSet' => [
                'product' => persistentTagsCreatedProduct($draft),
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify call: '.$query);
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['failures'] ?? [])->toBe([])
        ->and($result['created'])->toBe(1)
        ->and($productSetTags)->toContain('deep-water-days')
        ->and($productSetTags)->toContain('chevron-engrave')
        ->and($productSetTags)->toContain('bracelet');
});

it('restores persistent tags after inbound shopify sync and approved draft sync', function (): void {
    $user = User::factory()->create();
    $import = Import::create([
        'filename' => 'shopify-api',
        'mode' => 'overwrite',
        'status' => 'ready',
        'created_by' => $user->id,
        'is_current' => true,
        'is_valid' => true,
    ]);
    $product = Product::create([
        'import_id' => $import->id,
        'handle' => 'keep-bracelet',
        'shopify_id' => 'gid://shopify/Product/77',
        'title' => 'Keep Bracelet',
        'tags' => 'livi-road, bracelet, gold-stse',
        'additional_tags' => 'deep-water-days',
        'engraved_options' => 'chevron-engrave',
        'type' => 'Bracelets',
        'status' => 'draft',
    ]);
    Variant::create(['product_id' => $product->id, 'sku' => 'LR-SYNC', 'price' => '10.00']);
    $draft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'sku' => 'LR-SYNC',
        'handle' => 'keep-bracelet',
        'shopify_id' => 'gid://shopify/Product/77',
        'title' => 'Keep Bracelet',
        'tags' => 'livi-road, bracelet, gold-stse, deep-water-days, chevron-engrave',
        'additional_tags' => 'deep-water-days',
        'engraved_options' => 'chevron-engrave',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'payload' => [StyleEditSelection::KEY => ['none' => false, 'baseline' => ['gold-stse']]],
    ]));

    app(PersistentProductTags::class)->restoreAfterInbound($product);
    $product->saveQuietly();
    app(NewProductDraftSeeder::class)->seedMissingFromProducts($import->id);
    app(NewProductDraftProductSync::class)->syncApprovedDrafts();

    expect(TagNormalizer::parseTokens($product->fresh()->tags))->toContain('deep-water-days')
        ->and(TagNormalizer::parseTokens($product->fresh()->tags))->toContain('chevron-engrave')
        ->and(TagNormalizer::parseTokens($draft->fresh()->tags))->toContain('deep-water-days')
        ->and(TagNormalizer::parseTokens($draft->fresh()->tags))->toContain('chevron-engrave');
});

it('removes an engraving tag only when the engraved options field is explicitly cleared', function (): void {
    app(EngravedOptionSelection::class)->discover(['chevron-engrave']);
    $draft = NewProductDraft::create([
        'title' => 'Explicit Bracelet',
        'sku' => 'LR-EXPLICIT',
        'tags' => 'livi-road, bracelet, chevron-engrave, deep-water-days',
        'additional_tags' => 'deep-water-days',
        'engraved_options' => 'chevron-engrave',
    ]);

    $data = \App\Filament\Resources\NewProductDraftResource::mutateDraftFormData([
        'title' => $draft->title,
        'type' => 'Bracelets',
        'tags' => 'livi-road, bracelet, chevron-engrave, deep-water-days',
        'engraved_options' => [],
        'style_edit_selection' => ['gold-stse'],
        'is_on_sale' => false,
    ], $draft);

    expect(TagNormalizer::parseTokens($data['tags']))->not->toContain('chevron-engrave')
        ->and(TagNormalizer::parseTokens($data['tags']))->toContain('deep-water-days')
        ->and($data['engraved_options'])->toBe('');
});

it('keeps engraving tags from an older template that only has a Tags column', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'lr-old-tags-');
    file_put_contents($path, "SKU,Title,Tags,Shop the Style Edit\nLR-OLD,Old Bracelet,\"bracelet, chevron-engrave\",gold-stse\n");
    try {
        expect(app(NewProductDraftCsvImporter::class)->importFromPath($path)['created'])->toBe(1);
    } finally {
        unlink($path);
    }

    $draft = NewProductDraft::query()->where('sku', 'LR-OLD')->sole();
    expect(TagNormalizer::parseTokens($draft->tags))->toContain('chevron-engrave')
        ->and($draft->engraved_options)->toContain('chevron-engrave');
});

it('does not clear LA Dropdowns column T when engraving discovery fails', function (): void {
    $this->mock(GoogleServiceAccountTokenProvider::class)->shouldReceive('token')->andReturn('fake-token');
    Schema::drop('tags');
    $writes = 0;
    Http::fake(function (Request $request) use (&$writes) {
        if ($request->method() === 'GET') {
            return Http::response(['values' => [['LR Engraved Options'], ['chevron-engrave']]]);
        }
        $writes++;

        return Http::response([]);
    });

    expect(fn () => app(EngravedOptionReferenceSync::class)->sync())->toThrow(RuntimeException::class);
    expect($writes)->toBe(0);
});

it('adds a newly discovered engraving tag to the dropdown catalogue', function (): void {
    app(EngravedOptionSelection::class)->discover(['future-engrave']);

    expect(app(EngravedOptionSelection::class)->catalogue())->toContain('future-engrave')
        ->and(app(EngravedOptionSelection::class)->options())->toHaveKey('future-engrave');
});

it('preserves concurrent Shopify tags that the CMS did not previously own', function (): void {
    $merged = app(PersistentProductTags::class)->concurrentMerge(
        ['bracelet', 'deep-water-days', 'chevron-engrave'],
        ['bracelet', 'shopify-only-tag'],
        ['bracelet'],
        new NewProductDraft([
            'additional_tags' => 'deep-water-days',
            'engraved_options' => 'chevron-engrave',
        ]),
    );

    expect($merged)->toContain('shopify-only-tag')
        ->and($merged)->toContain('deep-water-days')
        ->and($merged)->toContain('chevron-engrave')
        ->and($merged)->toContain('bracelet');
});

it('removes an additional tag only when it is omitted from the submitted Tags field', function (): void {
    $draft = NewProductDraft::create([
        'title' => 'Additional Bracelet',
        'sku' => 'LR-ADD-REMOVE',
        'tags' => 'livi-road, bracelet, deep-water-days, wildflower-coast',
        'additional_tags' => 'deep-water-days, wildflower-coast',
    ]);

    $data = \App\Filament\Resources\NewProductDraftResource::mutateDraftFormData([
        'title' => $draft->title,
        'type' => 'Bracelets',
        'tags' => 'livi-road, bracelet, wildflower-coast',
        'engraved_options' => [],
        'style_edit_selection' => ['gold-stse'],
        'is_on_sale' => false,
    ], $draft);

    expect(TagNormalizer::parseTokens($data['tags']))->not->toContain('deep-water-days')
        ->and(TagNormalizer::parseTokens($data['tags']))->toContain('wildflower-coast')
        ->and($data['additional_tags'])->toBe('wildflower-coast');
});

it('keeps persistent tags after an unrelated title update', function (): void {
    $draft = NewProductDraft::create([
        'sku' => 'LR-TITLE',
        'title' => 'Original Title',
        'type' => 'Bracelets',
        'tags' => 'livi-road, bracelet, deep-water-days, chevron-engrave, gold-stse',
        'additional_tags' => 'deep-water-days',
        'engraved_options' => 'chevron-engrave',
        'payload' => [StyleEditSelection::KEY => ['none' => false, 'baseline' => ['gold-stse']]],
    ]);

    $draft->update(['title' => 'Updated Title']);

    $tags = TagNormalizer::parseTokens($draft->fresh()->tags);
    expect($draft->fresh()->title)->toBe('Updated Title')
        ->and($tags)->toContain('deep-water-days')
        ->and($tags)->toContain('chevron-engrave')
        ->and($tags)->toContain('gold-stse');
});

it('shows engraved options on the new product form and hydrates saved values', function (): void {
    \Spatie\Permission\Models\Role::findOrCreate(\App\Enums\RolesEnum::Admin->value);
    $user = User::factory()->create();
    $user->assignRole(\App\Enums\RolesEnum::Admin->value);
    $this->actingAs($user);

    $draft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'title' => 'Engraved Form Bracelet',
        'sku' => 'LR-FORM',
        'type' => 'Bracelets',
        'tags' => 'livi-road, bracelet, chevron-engrave, rounded-engrave, gold-stse',
        'engraved_options' => 'chevron-engrave, rounded-engrave',
        'status' => 'draft',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'sibling_collection' => NewProductDraft::NO_SIBLING_COLLECTION,
        'payload' => [StyleEditSelection::KEY => ['none' => false, 'baseline' => ['gold-stse']]],
    ]));

    \Livewire\Livewire::test(\App\Filament\Resources\NewProductDraftResource\Pages\CreateNewProductDraft::class)
        ->assertFormFieldExists('engraved_options');

    \Livewire\Livewire::test(\App\Filament\Resources\NewProductDraftResource\Pages\EditNewProductDraft::class, ['record' => $draft->id])
        ->assertFormFieldExists('engraved_options')
        ->assertSet('data.engraved_options', fn ($value): bool => is_array($value)
            && in_array('chevron-engrave', $value, true)
            && in_array('rounded-engrave', $value, true));
});

it('does not duplicate persistent tags on repeated imports', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'lr-dup-');
    file_put_contents($path, "SKU,Title,Additional Tags,LR Engraved Options,Shop the Style Edit\nLR-DUP,Dup Bracelet,deep-water-days,chevron-engrave,gold-stse\n");
    try {
        $importer = app(NewProductDraftCsvImporter::class);
        expect($importer->importFromPath($path)['created'])->toBe(1);
        expect($importer->importFromPath($path)['updated'])->toBe(1);
    } finally {
        unlink($path);
    }

    $tags = TagNormalizer::parseTokens(NewProductDraft::query()->where('sku', 'LR-DUP')->sole()->tags);
    expect(array_count_values($tags)['deep-water-days'])->toBe(1)
        ->and(array_count_values($tags)['chevron-engrave'])->toBe(1);
});

function approvedPersistentTagsDraft(array $overrides = []): NewProductDraft
{
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create(array_merge([
        'title' => 'Engraved Bracelet',
        'type' => 'Bracelets',
        'tags' => 'bracelet',
        'status' => 'draft',
        'sku' => 'LR-CREATE',
        'variant_price' => '180.00',
        'variant_inventory_qty' => 15,
        'complementary_products' => 'gid://shopify/Product/301; gid://shopify/Product/302; gid://shopify/Product/303',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'payload' => [StyleEditSelection::KEY => ['none' => false, 'baseline' => ['gold-stse']]],
    ], $overrides)));

    foreach ([User::factory()->create(), User::factory()->create()] as $user) {
        NewProductDraftApproval::create([
            'new_product_draft_id' => $draft->id,
            'user_id' => $user->id,
            'approval_version' => 1,
        ]);
    }

    return $draft;
}

function persistentTagsDraftLookup(string $query): mixed
{
    if (str_contains($query, 'metafieldDefinitionCreate')) {
        return Http::response(['data' => ['metafieldDefinitionCreate' => [
            'createdDefinition' => ['id' => 'gid://shopify/MetafieldDefinition/1'],
            'userErrors' => [],
        ]]]);
    }
    if (str_contains($query, 'metafieldDefinitions')) {
        return Http::response(['data' => ['metafieldDefinitions' => ['nodes' => [[
            'id' => 'gid://shopify/MetafieldDefinition/1',
            'type' => ['name' => 'id'],
        ]]]]]);
    }
    if (str_contains($query, 'productByIdentifier')) {
        return Http::response(['data' => ['productByIdentifier' => null]]);
    }
    if (str_contains($query, 'query VariantsBySku')) {
        return Http::response(['data' => ['productVariants' => ['nodes' => []]]]);
    }

    return null;
}

function persistentTagsCreatedProduct(NewProductDraft $draft): array
{
    $sku = trim((string) ($draft->sku ?? ''));

    return [
        'id' => 'gid://shopify/Product/1402',
        'handle' => 'engraved-bracelet',
        'status' => 'DRAFT',
        'metafield' => ['value' => (string) $draft->id],
        'creationKey' => filled($draft->fresh()->shopify_creation_key) ? ['value' => (string) $draft->fresh()->shopify_creation_key] : null,
        'variants' => ['nodes' => [[
            'id' => 'gid://shopify/ProductVariant/1402',
            'sku' => $sku,
            'barcode' => $sku,
            'price' => '180.00',
            'compareAtPrice' => null,
            'inventoryItem' => [
                'id' => 'gid://shopify/InventoryItem/1402',
                'tracked' => true,
                'sku' => $sku,
                'inventoryLevel' => ['quantities' => [[
                    'name' => 'on_hand',
                    'quantity' => 0,
                ]]],
            ],
        ]]],
    ];
}
