<?php

use App\Models\NewProductDraft;
use App\Models\NewProductDraftApproval;
use App\Models\User;
use App\Services\AdditionalProductTags;
use App\Services\NewProductDraftCsvImporter;
use App\Services\NewProductDraftRoundtripCsvService;
use App\Services\NewProductDraftShopifyCreator;
use App\Services\TagNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'google_sheets.style_edit_enabled' => false,
        'new_in_expiration.enforcement_enabled' => false,
        'services.shopify.shop' => 'test-shop.myshopify.com',
        'services.shopify.admin_access_token' => 'test-token',
        'services.shopify.api_version' => '2026-01',
        'services.shopify.inventory_location_id' => 'gid://shopify/Location/7',
    ]);
});

it('appends additional tags onto the generated tags', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'additional-tags-');
    file_put_contents($path, "SKU,Title,Additional Tags\nAT-NEW,Deep Water Bracelet,\" deep-water-days,  wildflower-coast ; deep-water-days , Wildflower Coast \"\n");

    try {
        expect(app(NewProductDraftCsvImporter::class)->importFromPath($path)['created'])->toBe(1);
    } finally {
        unlink($path);
    }

    $tags = TagNormalizer::parseTokens(NewProductDraft::query()->where('sku', 'AT-NEW')->sole()->tags);

    expect($tags)->toContain('deep-water-days')
        ->and($tags)->toContain('wildflower-coast')
        ->and($tags)->toContain('all-products')
        ->and(array_count_values($tags)['deep-water-days'])->toBe(1)
        ->and(array_count_values($tags)['wildflower-coast'])->toBe(1)
        ->and(Schema::hasColumn('new_product_drafts', 'additional_tags'))->toBeTrue()
        ->and(NewProductDraft::query()->where('sku', 'AT-NEW')->sole()->additional_tags)->toContain('deep-water-days');
});

it('appends additional tags on top of tags already stored on the draft', function (): void {
    $draft = NewProductDraft::create([
        'sku' => 'AT-EXISTING',
        'title' => 'Existing bracelet',
        'type' => 'Bracelets',
        'tags' => 'enamel, bracelet',
    ]);
    $before = TagNormalizer::parseTokens($draft->tags);
    expect($before)->toContain('enamel')->and($before)->toContain('bracelet');

    $path = tempnam(sys_get_temp_dir(), 'additional-tags-append-');
    file_put_contents($path, "SKU,Additional Tags\nAT-EXISTING,\"deep-water-days, wildflower-coast\"\n");
    try {
        expect(app(NewProductDraftCsvImporter::class)->importFromPath($path)['updated'])->toBe(1);
    } finally {
        unlink($path);
    }

    $tags = TagNormalizer::parseTokens($draft->refresh()->tags);

    expect($tags)->toContain('enamel')
        ->and($tags)->toContain('bracelet')
        ->and($tags)->toContain('deep-water-days')
        ->and($tags)->toContain('wildflower-coast')
        ->and(array_search('enamel', $tags, true))->toBeLessThan(array_search('deep-water-days', $tags, true))
        ->and(array_count_values($tags)['deep-water-days'])->toBe(1);
});

it('leaves existing tags unchanged when the additional tags cell is blank or the column is missing', function (): void {
    $draft = NewProductDraft::create([
        'sku' => 'AT-BLANK',
        'title' => 'Existing bracelet',
        'tags' => 'enamel, deep-water-days, wildflower-coast',
    ]);

    $blank = tempnam(sys_get_temp_dir(), 'additional-tags-blank-');
    $missing = tempnam(sys_get_temp_dir(), 'additional-tags-missing-');
    $separators = tempnam(sys_get_temp_dir(), 'additional-tags-separators-');
    try {
        file_put_contents($blank, "SKU,Title,Additional Tags\nAT-BLANK,Renamed bracelet,   \n");
        expect(app(NewProductDraftCsvImporter::class)->importFromPath($blank)['updated'])->toBe(1);
        $tags = TagNormalizer::parseTokens($draft->refresh()->tags);
        expect($draft->title)->toBe('Renamed bracelet')
            ->and($tags)->toContain('enamel')
            ->and($tags)->toContain('deep-water-days')
            ->and($tags)->toContain('wildflower-coast');

        file_put_contents($missing, "SKU,Title\nAT-BLANK,Renamed again\n");
        expect(app(NewProductDraftCsvImporter::class)->importFromPath($missing)['updated'])->toBe(1);
        $tags = TagNormalizer::parseTokens($draft->refresh()->tags);
        expect($draft->title)->toBe('Renamed again')
            ->and($tags)->toContain('deep-water-days')
            ->and($tags)->toContain('wildflower-coast');

        file_put_contents($separators, "SKU,Additional Tags\nAT-BLANK,\" , ; \"\n");
        expect(app(NewProductDraftCsvImporter::class)->importFromPath($separators)['updated'])->toBe(1);
        $tags = TagNormalizer::parseTokens($draft->refresh()->tags);
        expect($tags)->toContain('deep-water-days')
            ->and($tags)->toContain('wildflower-coast');
    } finally {
        @unlink($blank);
        @unlink($missing);
        @unlink($separators);
    }
});

it('keeps appended tags when the draft is saved again', function (): void {
    $draft = NewProductDraft::create([
        'sku' => 'AT-KEEP',
        'title' => 'Deep Water Bracelet',
        'type' => 'Bracelets',
        'tags' => 'enamel, deep-water-days, wildflower-coast',
    ]);

    $draft->update(['title' => 'Renamed bracelet', 'tags' => $draft->tags]);

    $tags = TagNormalizer::parseTokens($draft->refresh()->tags);
    expect($tags)->toContain('enamel')
        ->and($tags)->toContain('deep-water-days')
        ->and($tags)->toContain('wildflower-coast')
        ->and(array_count_values($tags)['deep-water-days'])->toBe(1);
});

it('does not duplicate additional tags when the same csv is imported again', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'additional-tags-repeat-');
    file_put_contents($path, "SKU,Title,Additional Tags\nAT-REPEAT,Deep Water Bracelet,\"deep-water-days, wildflower-coast\"\n");

    try {
        $importer = app(NewProductDraftCsvImporter::class);
        expect($importer->importFromPath($path)['created'])->toBe(1);
        expect($importer->importFromPath($path)['updated'])->toBe(1);
    } finally {
        unlink($path);
    }

    $tags = TagNormalizer::parseTokens(NewProductDraft::query()->where('sku', 'AT-REPEAT')->sole()->tags);
    expect(array_count_values($tags)['deep-water-days'])->toBe(1)
        ->and(array_count_values($tags)['wildflower-coast'])->toBe(1);
});

it('sends the combined tag list when a new product is created', function (string $tags, array $expectedTags): void {
    $draft = approvedAdditionalTagsDraft(['tags' => $tags]);
    $productSetTags = null;
    $queries = [];

    Http::fake(function ($request) use (&$productSetTags, &$queries, $draft) {
        $query = (string) ($request->data()['query'] ?? '');
        $queries[] = $query;
        if ($lookup = additionalTagsDraftLookup($query)) {
            return $lookup;
        }
        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetTags = $request->data()['variables']['input']['tags'] ?? null;

            return Http::response(['data' => ['productSet' => [
                'product' => additionalTagsCreatedProduct($draft),
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify call during product creation: '.$query);
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($productSetTags)->toBe($expectedTags)
        ->and(collect($queries)->contains(fn (string $query): bool => str_contains($query, 'tagsAdd')))->toBeFalse();
})->with([
    'with additional tags' => ['bracelet, livi-road, deep-water-days, wildflower-coast', ['bracelet', 'livi-road', 'deep-water-days', 'wildflower-coast']],
    'without additional tags' => ['bracelet, livi-road', ['bracelet', 'livi-road']],
]);

it('appends tags to an existing product and preserves current shopify tags including stse', function (): void {
    $current = ['livi-road', 'enamel', 'bracelet', 'gold-stse'];
    $added = [];
    $queries = [];

    Http::fake(function ($request) use (&$added, &$queries, $current) {
        $query = (string) ($request->data()['query'] ?? '');
        $queries[] = $query;
        if (str_contains($query, 'query AdditionalProductTags')) {
            return Http::response(['data' => ['product' => [
                'id' => 'gid://shopify/Product/505',
                'tags' => $current,
            ]]]);
        }
        if (str_contains($query, 'tagsAdd')) {
            $added = $request->data()['variables']['tags'] ?? [];

            return Http::response(['data' => ['tagsAdd' => [
                'node' => ['id' => 'gid://shopify/Product/505'],
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException('Existing product update replaced tags instead of appending them: '.$query);
    });

    $sent = app(AdditionalProductTags::class)->appendToExistingProduct(
        'gid://shopify/Product/505',
        'livi-road, enamel, bracelet, deep-water-days, gold-stse, wildflower-coast, deep-water-days',
    );

    expect($sent)->toBe(['deep-water-days', 'wildflower-coast'])
        ->and($added)->toBe(['deep-water-days', 'wildflower-coast'])
        ->and(collect($queries)->contains(fn (string $query): bool => str_contains($query, 'productSet') || str_contains($query, 'productUpdate')))->toBeFalse()
        ->and([...$current, ...$sent])->toBe([
            'livi-road', 'enamel', 'bracelet', 'gold-stse', 'deep-water-days', 'wildflower-coast',
        ]);
});

it('does not change shopify tags when there are no tags to add', function (mixed $tags): void {
    Http::fake(function () {
        throw new RuntimeException('A blank tag list called Shopify.');
    });

    expect(app(AdditionalProductTags::class)->appendToExistingProduct('gid://shopify/Product/505', $tags))->toBe([]);
})->with([
    'null' => [null],
    'spaces' => ['   '],
    'separators' => [', ;'],
]);

it('does not add duplicate tags when the same product is processed again', function (): void {
    $reads = 0;
    $adds = 0;
    $shopifyTags = ['livi-road', 'enamel', 'bracelet', 'gold-stse'];

    Http::fake(function ($request) use (&$reads, &$adds, &$shopifyTags) {
        $query = (string) ($request->data()['query'] ?? '');
        if (str_contains($query, 'query AdditionalProductTags')) {
            $reads++;

            return Http::response(['data' => ['product' => [
                'id' => 'gid://shopify/Product/505',
                'tags' => $shopifyTags,
            ]]]);
        }
        if (str_contains($query, 'tagsAdd')) {
            $adds++;
            $shopifyTags = array_values(array_unique([
                ...$shopifyTags,
                ...($request->data()['variables']['tags'] ?? []),
            ]));

            return Http::response(['data' => ['tagsAdd' => [
                'node' => ['id' => 'gid://shopify/Product/505'],
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException($query);
    });

    $service = app(AdditionalProductTags::class);
    $tags = 'livi-road, enamel, bracelet, deep-water-days, wildflower-coast';
    $first = $service->appendToExistingProduct('gid://shopify/Product/505', $tags);
    $second = $service->appendToExistingProduct('gid://shopify/Product/505', $tags);

    expect($first)->toBe(['deep-water-days', 'wildflower-coast'])
        ->and($second)->toBe([])
        ->and($adds)->toBe(1)
        ->and($reads)->toBe(2)
        ->and($shopifyTags)->toBe([
            'livi-road', 'enamel', 'bracelet', 'gold-stse', 'deep-water-days', 'wildflower-coast',
        ]);
});

it('uses tagsAdd when creation finds an existing shopify product', function (): void {
    $draft = approvedAdditionalTagsDraft([
        'tags' => 'bracelet, livi-road, deep-water-days, wildflower-coast',
    ]);
    $productSetCalls = 0;
    $added = [];

    Http::fake(function ($request) use (&$productSetCalls, &$added, $draft) {
        $query = (string) ($request->data()['query'] ?? '');
        if ($lookup = additionalTagsDraftLookup($query, additionalTagsCreatedProduct($draft))) {
            return $lookup;
        }
        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetCalls++;

            return Http::response(['data' => ['productSet' => ['product' => null, 'userErrors' => []]]]);
        }
        if (str_contains($query, 'query AdditionalProductTags')) {
            return Http::response(['data' => ['product' => [
                'id' => 'gid://shopify/Product/1402',
                'tags' => ['livi-road', 'enamel', 'bracelet', 'gold-stse'],
            ]]]);
        }
        if (str_contains($query, 'tagsAdd')) {
            $added = $request->data()['variables']['tags'] ?? [];

            return Http::response(['data' => ['tagsAdd' => [
                'node' => ['id' => 'gid://shopify/Product/1402'],
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException($query);
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($productSetCalls)->toBe(0)
        ->and($added)->toBe(['deep-water-days', 'wildflower-coast']);
});

it('sends appended tags with the draft tag list on an unlisted update', function (): void {
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'sku' => 'AT-UNLISTED',
        'title' => 'The Crystal Edition',
        'handle' => 'the-crystal-edition',
        'shopify_id' => 'gid://shopify/Product/505',
        'tags' => 'the-extraordinary-few, deep-water-days, wildflower-coast',
        'status' => 'unlisted',
        'variant_price' => 0,
        'unlisted_launch' => true,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));
    $replacementTags = null;

    Http::fake(function ($request) use (&$replacementTags) {
        $query = (string) ($request->data()['query'] ?? '');
        $variables = (array) ($request->data()['variables'] ?? []);
        if (str_contains($query, 'tagsAdd') || str_contains($query, 'query AdditionalProductTags')) {
            throw new RuntimeException('Unlisted update appended tags apart from the draft tag list.');
        }
        if (str_contains($query, 'query ProductForUnlistedUpdate')) {
            return Http::response(['data' => ['product' => [
                'id' => 'gid://shopify/Product/505',
                'handle' => 'the-crystal-edition',
                'variants' => ['nodes' => [[
                    'id' => 'gid://shopify/ProductVariant/505',
                    'sku' => 'AT-UNLISTED',
                ]]],
            ]]]);
        }
        if (str_contains($query, 'query UnlistedProductPublications')) {
            return Http::response(['data' => ['product' => ['resourcePublicationsV2' => [
                'nodes' => [],
                'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
            ]]]]);
        }
        if (str_contains($query, 'mutation ProductSetCreate')) {
            $replacementTags = $variables['input']['tags'] ?? null;

            return Http::response(['data' => ['productSet' => [
                'product' => [
                    'id' => 'gid://shopify/Product/505',
                    'handle' => 'the-crystal-edition',
                    'status' => 'ACTIVE',
                ],
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException($query);
    });

    $result = app(NewProductDraftShopifyCreator::class)->updateUnlistedDrafts(collect([$draft]));

    expect($result['updated'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($replacementTags)->toBe(['the-extraordinary-few', 'deep-water-days', 'wildflower-coast']);
});

it('does not call tagsAdd when an unlisted product has no extra tags', function (): void {
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'sku' => 'AT-UNLISTED-BLANK',
        'title' => 'The Crystal Edition',
        'handle' => 'the-crystal-edition-blank',
        'shopify_id' => 'gid://shopify/Product/506',
        'tags' => 'the-extraordinary-few',
        'status' => 'unlisted',
        'variant_price' => 0,
        'unlisted_launch' => true,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    Http::fake(function ($request) {
        $query = (string) ($request->data()['query'] ?? '');
        if (str_contains($query, 'tagsAdd') || str_contains($query, 'query AdditionalProductTags')) {
            throw new RuntimeException('Unlisted update called tagsAdd.');
        }
        if (str_contains($query, 'query ProductForUnlistedUpdate')) {
            return Http::response(['data' => ['product' => [
                'id' => 'gid://shopify/Product/506',
                'handle' => 'the-crystal-edition-blank',
                'variants' => ['nodes' => [[
                    'id' => 'gid://shopify/ProductVariant/506',
                    'sku' => 'AT-UNLISTED-BLANK',
                ]]],
            ]]]);
        }
        if (str_contains($query, 'query UnlistedProductPublications')) {
            return Http::response(['data' => ['product' => ['resourcePublicationsV2' => [
                'nodes' => [],
                'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
            ]]]]);
        }
        if (str_contains($query, 'mutation ProductSetCreate')) {
            return Http::response(['data' => ['productSet' => [
                'product' => [
                    'id' => 'gid://shopify/Product/506',
                    'handle' => 'the-crystal-edition-blank',
                    'status' => 'ACTIVE',
                ],
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException($query);
    });

    expect(app(NewProductDraftShopifyCreator::class)->updateUnlistedDrafts(collect([$draft]))['updated'])->toBe(1);
});

it('round-trips appended tags through the tags column', function (): void {
    Storage::fake('public');
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'sku' => 'AT-ROUND',
        'handle' => 'deep-water-roundtrip',
        'title' => 'Deep Water Bracelet',
        'tags' => 'enamel, deep-water-days, wildflower-coast',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $export = app(NewProductDraftRoundtripCsvService::class)->exportDrafts([$draft], ['sku', 'title', 'tags']);
    $csv = Storage::disk('public')->get($export['path']);

    expect($csv)->toContain('Tags')
        ->and($csv)->toContain('deep-water-days')
        ->and($csv)->toContain('wildflower-coast')
        ->and($csv)->not->toContain('Additional Tags');

    $path = tempnam(sys_get_temp_dir(), 'additional-tags-round-');
    file_put_contents($path, $csv);
    try {
        expect(app(NewProductDraftCsvImporter::class)->importFromPath($path)['updated'])->toBe(1);
    } finally {
        unlink($path);
    }

    $tags = TagNormalizer::parseTokens($draft->refresh()->tags);
    expect($tags)->toContain('enamel')
        ->and($tags)->toContain('deep-water-days')
        ->and($tags)->toContain('wildflower-coast')
        ->and(array_count_values($tags)['deep-water-days'])->toBe(1);
});

it('shows appended tags in the tags field and has no separate additional tags field', function (): void {
    \Spatie\Permission\Models\Role::findOrCreate(\App\Enums\RolesEnum::Admin->value);
    $user = User::factory()->create();
    $user->assignRole(\App\Enums\RolesEnum::Admin->value);
    $this->actingAs($user);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'title' => 'Bazaruto Deep Bracelet',
        'sku' => 'AT-FORM',
        'type' => 'Bracelets',
        'tags' => 'livi-road, bracelet, deep-water-days',
        'status' => 'draft',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'sibling_collection' => NewProductDraft::NO_SIBLING_COLLECTION,
    ]));

    \Livewire\Livewire::test(\App\Filament\Resources\NewProductDraftResource\Pages\EditNewProductDraft::class, ['record' => $draft->id])
        ->assertFormFieldExists('tags')
        ->assertFormFieldDoesNotExist('additional_tags')
        ->assertSet('data.tags', fn ($tags): bool => is_array($tags)
            && in_array('livi-road', $tags, true)
            && in_array('bracelet', $tags, true)
            && in_array('deep-water-days', $tags, true));
});

function approvedAdditionalTagsDraft(array $overrides = []): NewProductDraft
{
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create(array_merge([
        'title' => 'Deep Water Bracelet',
        'type' => 'Bracelets',
        'tags' => 'bracelet',
        'status' => 'draft',
        'sku' => 'AT-CREATE',
        'variant_price' => '180.00',
        'variant_inventory_qty' => 15,
        'complementary_products' => 'gid://shopify/Product/301; gid://shopify/Product/302; gid://shopify/Product/303',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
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

function additionalTagsDraftLookup(string $query, mixed $productByIdentifier = null): mixed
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
        return Http::response(['data' => ['productByIdentifier' => $productByIdentifier]]);
    }
    if (str_contains($query, 'query VariantsBySku')) {
        return Http::response(['data' => ['productVariants' => ['nodes' => []]]]);
    }

    return null;
}

function additionalTagsCreatedProduct(NewProductDraft $draft): array
{
    $sku = trim((string) ($draft->sku ?? ''));

    return [
        'id' => 'gid://shopify/Product/1402',
        'handle' => 'deep-water-bracelet',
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
