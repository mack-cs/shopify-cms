<?php

use App\Contracts\ShopifyGraphqlGateway;
use App\Filament\Resources\NewProductDraftResource;
use App\Models\NewProductDraft;
use App\Models\Tag;
use App\Services\GoogleSheets\GoogleServiceAccountTokenProvider;
use App\Services\GoogleSheets\StyleEditReferenceSync;
use App\Services\NewProductDraftCsvImporter;
use App\Services\NewProductDraftRoundtripCsvService;
use App\Services\StyleEditPublisher;
use App\Services\StyleEditSelection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['google_sheets.style_edit_enabled' => true]);
});

it('imports UVP formatting without reclassifying existing drafts or applying variant defaults', function (): void {
    $draft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'sku' => 'UVP-01', 'handle' => 'test-bracelet', 'title' => 'Test Bracelet', 'tags' => 'custom-tag',
        'variant_inventory_policy' => 'continue', 'variant_fulfillment_service' => 'custom',
    ]));
    $path = tempnam(sys_get_temp_dir(), 'uvp-import-');
    try {
        file_put_contents($path, "SKU,Handle,UVP Short Paragraph\nUVP-01,test-bracelet,<p><strong>Test Bracelet</strong> Text.</p>\nUVP-02,missing,<p>Missing.</p>\n");
        $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);
        expect($result['updated'])->toBe(1)->and($result['created'])->toBe(0)
            ->and($result['failed_skus'])->toBe(['UVP-02']);
        $draft->refresh();
        expect($draft->uvp_short_paragraph)->toBe('<p><strong>Test Bracelet</strong> Text.</p>')
            ->and($draft->tags)->toBe('custom-tag')
            ->and($draft->variant_inventory_policy)->toBe('continue')
            ->and($draft->variant_fulfillment_service)->toBe('custom');
    } finally {
        unlink($path);
    }
});

it('discovers unlimited case-insensitive looks without registering unrelated input', function (): void {
    Tag::create(['name' => 'IN-HISTORICAL-stse', 'active' => true]);
    $selection = app(StyleEditSelection::class);
    $selection->discover(['in-historical-stse', 'one-stse', 'two-stse', 'three-stse', 'ordinary', 'stse-prefix']);
    expect(Tag::query()->whereRaw('LOWER(name) LIKE ?', ['%-stse'])->count())->toBe(4)
        ->and($selection->validate('one-stse, two-stse; THREE-STSE, one-stse'))->toBe(['one-stse', 'three-stse', 'two-stse'])
        ->and($selection->validate(StyleEditSelection::NONE))->toBe([]);

    foreach ([null, '', 'undiscovered-stse', 'legacy-shop-your-vibe', 'ordinary', 'No applicable look, one-stse'] as $invalid) {
        expect(fn () => $selection->validate($invalid))->toThrow(ValidationException::class);
    }
});

it('uses the New Products form mutation for stacks, unlinked drafts and explicit no look', function (): void {
    $selection = app(StyleEditSelection::class);
    $selection->discover(['one-stse', 'two-stse', 'three-stse']);
    expect(NewProductDraftResource::styleEditSelect()->getLabel())->toBe('Shop Your Vibe');

    $data = NewProductDraftResource::mutateDraftFormData([
        'title' => 'Bracelet stack', 'tags' => 'bundles, legacy-shop-your-vibe, forged-stse',
        'style_edit_selection' => ['three-stse', 'one-stse', 'two-stse'],
    ]);
    $draft = NewProductDraft::create($data);
    expect($draft->shopify_id)->toBeNull()
        ->and($selection->selected($draft))->toBe(['one-stse', 'three-stse', 'two-stse'])
        ->and($draft->tags)->toContain('legacy-shop-your-vibe')
        ->not->toContain('forged-stse');

    $draft->update(NewProductDraftResource::mutateDraftFormData([
        'title' => $draft->title, 'tags' => $draft->tags, 'style_edit_selection' => [StyleEditSelection::NONE],
    ], $draft));
    expect($selection->selected($draft->fresh()))->toBe([StyleEditSelection::NONE])
        ->and(StyleEditSelection::looks($draft->tags))->toBe([])
        ->and($draft->tags)->not->toContain('no-applicable-look');
    expect(fn () => NewProductDraftResource::mutateDraftFormData(['title' => 'Incomplete']))
        ->toThrow(ValidationException::class);

    $skuOnly = NewProductDraft::create(NewProductDraftResource::mutateDraftFormData([
        'sku' => 'SKU-ONLY-FORM',
    ]));
    expect($skuOnly->sku)->toBe('SKU-ONLY-FORM')
        ->and($skuOnly->title)->toBeNull()
        ->and($selection->selected($skuOnly))->toBe([])
        ->and(fn () => $selection->assertClassified($skuOnly))->toThrow(ValidationException::class);
});

it('creates a sku-only draft from the quick create form without Shop Your Vibe', function (): void {
    $role = \Spatie\Permission\Models\Role::findOrCreate(\App\Enums\RolesEnum::Admin->value);
    $this->actingAs(\App\Models\User::factory()->create()->assignRole($role));

    \Livewire\Livewire::test(\App\Filament\Resources\NewProductDraftResource\Widgets\QuickCreateNewProductDraft::class)
        ->set('data.sku', 'SKU-ONLY-QUICK')
        ->call('createDraft')
        ->assertHasNoFormErrors();

    $draft = NewProductDraft::query()->where('sku', 'SKU-ONLY-QUICK')->sole();
    expect($draft->title)->toBeNull()
        ->and(app(StyleEditSelection::class)->selected($draft))->toBe([]);
});

it('imports sku-only drafts without a Shop Your Vibe classification', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'sku-only-style-edit-');
    file_put_contents($path, "SKU,Price\nSKU-ONLY-CSV,125\n");
    try {
        $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);
        $draft = NewProductDraft::query()->where('sku', 'SKU-ONLY-CSV')->sole();
        expect($result['created'])->toBe(1)
            ->and($draft->title)->toBeNull()
            ->and(app(StyleEditSelection::class)->selected($draft))->toBe([]);
    } finally {
        unlink($path);
    }

    $titled = tempnam(sys_get_temp_dir(), 'titled-style-edit-');
    file_put_contents($titled, "SKU,Title\nSKU-TITLED,Named Bracelet\n");
    try {
        expect(fn () => app(NewProductDraftCsvImporter::class)->importFromPath($titled))
            ->toThrow(ValidationException::class, 'Shop the Style Edit');
    } finally {
        unlink($titled);
    }
});

it('imports and round trips explicit classifications while rejecting missing and conflicting input', function (): void {
    $selection = app(StyleEditSelection::class);
    $selection->discover(['one-stse', 'two-stse', 'three-stse']);
    $draft = NewProductDraft::create([
        'handle' => 'local-style-edit', 'title' => 'Test stack', 'sku' => 'STSE-01',
        'tags' => 'bundles, legacy-shop-your-vibe',
    ]);
    $csv = function (string $header, string $values) use ($draft): array {
        $path = tempnam(sys_get_temp_dir(), 'style-edit-');
        try {
            file_put_contents($path, "Draft ID,Handle,SKU,{$header}\n{$draft->id},{$draft->handle},{$draft->sku},{$values}\n");

            return app(NewProductDraftCsvImporter::class)->importFromPath($path);
        } finally {
            unlink($path);
        }
    };
    expect($csv('Shop the Style Edit', '"one-stse,two-stse,three-stse,one-stse"')['updated'])->toBe(1)
        ->and($selection->selected($draft->fresh()))->toBe(['one-stse', 'three-stse', 'two-stse']);
    $version = $draft->fresh()->approval_version;
    expect($csv('Shop The Style ', '"three-stse,one-stse,two-stse"')['updated'])->toBe(1);
    expect($draft->fresh()->approval_version)->toBe($version)
        ->and($selection->formSelection($draft->fresh()))->toBe(['one-stse', 'three-stse', 'two-stse']);
    expect($csv('Description,Shop the Style Edit', 'Updated description,')['updated'])->toBe(1)
        ->and($draft->fresh()->body_html)->toBe('Updated description');
    expect($csv('Tags', '"ordinary-tag,forged-stse"')['updated'])->toBe(1)
        ->and($selection->selected($draft->fresh()))->toBe(['one-stse', 'three-stse', 'two-stse'])
        ->and($draft->fresh()->tags)->not->toContain('forged-stse');
    foreach ([
        ['Shop Your Vibe Tag', 'legacy-shop-your-vibe'],
        ['Shop the Style Edit', 'unknown-stse'],
        ['Shop the Style Edit', '"one-stse,No applicable look"'],
        ['Shop the Style Edit,Shop Your Vibe Tag', 'one-stse,two-stse'],
    ] as [$header, $values]) {
        expect(fn () => $csv($header, $values))->toThrow(ValidationException::class, 'STSE-01');
    }
    expect($selection->selected($draft->fresh()))->toHaveCount(3);
    $csv('Shop The Style ', StyleEditSelection::NONE);
    $draft->refresh();
    expect($draft->tags)->toContain('ordinary-tag')
        ->and($selection->formSelection($draft))->toBe([StyleEditSelection::NONE]);

    Storage::fake('public');
    $result = app(NewProductDraftRoundtripCsvService::class)->exportDrafts([$draft], ['sku']);
    $export = Storage::disk('public')->get($result['path']);
    expect($export)->toContain(StyleEditSelection::HEADER, StyleEditSelection::NONE);
    app(NewProductDraftCsvImporter::class)->importFromPath(Storage::disk('public')->path($result['path']));
    expect($selection->selected($draft->fresh()))->toBe([StyleEditSelection::NONE]);
});

it('clears Shopify warnings without requiring a Shop Your Vibe selection', function (bool $bulk): void {
    $draft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'title' => 'Test bracelet',
        'tags' => 'draft-tag',
        'shopify_sync_warnings' => [[
            'field' => 'tags', 'label' => 'Tags', 'draft_value' => 'draft-tag', 'shopify_value' => 'shopify-tag, one-stse',
        ]],
    ]));

    if ($bulk) {
        $action = new ReflectionMethod(NewProductDraftResource::class, 'applyShopifyWarningValuesToDrafts');
        expect($action->invoke(null, [$draft]))->toBe(['updated' => 1, 'skipped' => 0]);
    } else {
        expect(NewProductDraftResource::resolveSingleShopifyWarning($draft, 'tags', 'shopify')['resolved'])->toBeTrue();
    }

    expect($draft->fresh()->shopifySyncWarnings())->toBe([])
        ->and($draft->fresh()->tags)->toBe('shopify-tag, one-stse');
})->with([true, false]);

it('shows saved Shop Your Vibe looks in Tags and mirrors selection changes', function (): void {
    $role = \Spatie\Permission\Models\Role::findOrCreate(\App\Enums\RolesEnum::Admin->value);
    $this->actingAs(\App\Models\User::factory()->create()->assignRole($role));
    app(StyleEditSelection::class)->discover(['one-stse', 'two-stse']);
    $draft = NewProductDraft::create(['title' => 'Test bracelet', 'tags' => 'custom-gift, one-stse']);

    \Livewire\Livewire::test(\App\Filament\Resources\NewProductDraftResource\Pages\EditNewProductDraft::class, ['record' => $draft->id])
        ->assertSet('data.style_edit_selection', ['one-stse'])
        ->assertSet('data.tags', fn (array $tags): bool => in_array('custom-gift', $tags, true)
            && StyleEditSelection::looks($tags) === ['one-stse'])
        ->set('data.style_edit_selection', ['two-stse'])
        ->assertSet('data.tags', fn (array $tags): bool => in_array('custom-gift', $tags, true)
            && StyleEditSelection::looks($tags) === ['two-stse'])
        ->set('data.style_edit_selection', [StyleEditSelection::NONE])
        ->assertSet('data.tags', fn (array $tags): bool => in_array('custom-gift', $tags, true)
            && ! in_array('no-applicable-look', $tags, true) && StyleEditSelection::looks($tags) === []);
});

it('reconciles only Sheets column I and retries from the catalogue after a temporary failure', function (): void {
    $selection = app(StyleEditSelection::class);
    $selection->discover(['new-stse', 'other-stse']);
    $this->mock(GoogleServiceAccountTokenProvider::class)->shouldReceive('token')->andReturn('fake-token');
    $id = '1uJd1ohHPu3oJ51HlLnxy6agZrnikeB-qcXOedpgPVaY';
    $values = [['STSE'], ['historical-stse'], ['HISTORICAL-stse']];
    $writes = 0;
    Http::fake(function (Request $request) use ($id, &$writes, &$values) {
        expect(rawurldecode($request->url()))->toContain("/spreadsheets/{$id}/values");
        if ($request->method() === 'GET') {
            expect(rawurldecode($request->url()))->toContain("'LA Dropdowns'!I1:I");

            return Http::response(['values' => $values]);
        }
        expect($request['data'])->toHaveCount(1)
            ->and($request['data'][0]['range'])->toBe("'LA Dropdowns'!I1:I5");
        $lock = Cache::store('database')->lock('style-edit-reference:'.$id, 300);
        expect($lock->get())->toBeFalse();
        if (++$writes === 1) {
            return Http::response(['error' => 'temporary'], 503);
        }
        $values = $request['data'][0]['values'];

        return Http::response([]);
    });

    $sync = app(StyleEditReferenceSync::class);
    expect(fn () => $sync->sync())->toThrow(RuntimeException::class);
    $this->artisan('stse:sync-reference')->assertSuccessful();
    $sync->sync();
    expect($writes)->toBe(2)
        ->and($values)->toBe([['STSE'], ['No applicable look'], ['historical-stse'], ['new-stse'], ['other-stse']]);
});

it('preserves external tags, resumes a partial Shopify write and blocks conflicting looks', function (): void {
    $selection = app(StyleEditSelection::class);
    $selection->discover(['old-stse', 'new-stse']);
    $gid = 'gid://shopify/Product/12340';
    $draft = NewProductDraft::create([
        'title' => 'Style Edit retry', 'shopify_id' => $gid,
        'tags' => 'new-stse, legacy-shop-your-vibe',
        'payload' => [StyleEditSelection::KEY => ['none' => false, 'baseline' => ['old-stse'], 'pending' => true]],
    ]);
    $tags = ['OLD-stse', 'legacy-shop-your-vibe', 'externally-added'];
    $operations = [];
    $this->mock(ShopifyGraphqlGateway::class)->shouldReceive('graphql')->andReturnUsing(
        function (string $query, array $variables) use ($gid, &$tags, &$operations): array {
            if (str_contains($query, 'query VibeProductTags')) {
                return ['product' => ['id' => $gid, 'tags' => $tags]];
            }
            if (str_contains($query, 'tagsAdd')) {
                $operations[] = 'add';
                $tags = [...$tags, ...$variables['tags']];
                throw new RuntimeException('Uncertain Shopify write');
            }
            if (str_contains($query, 'tagsRemove')) {
                $operations[] = 'remove';
                $tags = array_values(array_diff($tags, $variables['tags']));

                return ['tagsRemove' => ['node' => ['id' => $gid], 'userErrors' => []]];
            }

            throw new RuntimeException('Unexpected Shopify request');
        }
    );

    $writer = app(StyleEditPublisher::class);
    expect(fn () => $writer->publish($draft, $gid))->toThrow(RuntimeException::class, 'Uncertain Shopify write');
    $writer->publish($draft, $gid);
    expect($operations)->toBe(['add', 'remove'])
        ->and($tags)->toBe(['legacy-shop-your-vibe', 'externally-added', 'new-stse'])
        ->and($draft->fresh()->tags)->toContain('externally-added');

    $draft->refresh();
    $draft->update([
        'tags' => $selection->apply($draft->tags, []),
        'payload' => [StyleEditSelection::KEY => $selection->decision([], $draft)],
    ]);
    $tags[] = 'external-stse';
    expect(fn () => $writer->publish($draft, $gid))->toThrow(RuntimeException::class, 'Shopify Style Edit tags changed')
        ->and($operations)->toHaveCount(2)
        ->and($selection->catalogue())->toContain('external-stse');
});

it('discovers Style Edit tags through the Shopify product importer without Shopify writes', function (): void {
    config(['services.shopify.shop' => 'test-shop.myshopify.com', 'services.shopify.admin_access_token' => 'test-token']);
    $looks = ['freshly-observed-stse', 'historical-case-STSE', 'rose-colour-stse', 'extra-stse'];
    $reads = 0;
    Http::fake(function (Request $request) use ($looks, &$reads) {
        $query = $request['query'];
        expect($query)->not->toMatch('/^\s*mutation/i');
        if (str_contains($query, 'products(first:')) {
            $reads++;

            return Http::response(['data' => ['products' => ['nodes' => [[
                'id' => 'gid://shopify/Product/91', 'handle' => 'style-edit-api-import',
                'title' => 'Imported Style Edit', 'status' => 'ACTIVE', 'tags' => [...$looks, 'bracelets'],
                'variants' => ['nodes' => []], 'media' => ['nodes' => []], 'images' => ['nodes' => []],
                'metafields' => ['nodes' => []],
            ]], 'pageInfo' => ['hasNextPage' => false]]]]);
        }

        return Http::response(['data' => ['collections' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => false]]]]);
    });

    $importer = app(\App\Services\ShopifyApiImporter::class);
    $user = \App\Models\User::factory()->create();
    $importer->importIntoExistingImport($importer->createOrReuseCurrentImport($user->id));
    expect($reads)->toBe(1)
        ->and(app(StyleEditSelection::class)->catalogue())->toBe(['extra-stse', 'freshly-observed-stse', 'historical-case-stse', 'rose-colour-stse']);
});

it('updates a classified existing unlisted product using tag deltas and verifies it before publishing', function (): void {
    config(['services.shopify.shop' => 'test-shop.myshopify.com', 'services.shopify.admin_access_token' => 'test-token']);
    app(StyleEditSelection::class)->discover(['old-stse']);
    $gid = 'gid://shopify/Product/505';
    $draft = NewProductDraft::create([
        'sku' => 'STSE-UNLISTED', 'title' => 'Style Edit Unlisted', 'handle' => 'style-edit-unlisted',
        'shopify_id' => $gid, 'tags' => 'legacy-shop-your-vibe', 'status' => 'unlisted',
        'variant_price' => 0, 'unlisted_launch' => true,
        'payload' => [StyleEditSelection::KEY => ['none' => true, 'baseline' => ['old-stse'], 'pending' => true]],
    ]);
    $tags = ['old-stse', 'external-tag', 'legacy-shop-your-vibe'];
    $removals = 0;
    Http::fake(function (Request $request) use ($gid, &$tags, &$removals) {
        $query = $request['query'];
        $input = $request['variables']['input'] ?? [];
        $product = ['id' => $gid, 'handle' => 'style-edit-unlisted', 'status' => 'ACTIVE', 'variants' => ['nodes' => [[
            'id' => 'gid://shopify/ProductVariant/505', 'sku' => 'STSE-UNLISTED',
        ]]]];
        if (str_contains($query, 'query ProductForUnlistedUpdate')) {
            return Http::response(['data' => ['product' => $product]]);
        }
        if (str_contains($query, 'mutation ProductSetCreate')) {
            expect($input)->not->toHaveKey('tags');

            return Http::response(['data' => ['productSet' => ['product' => $product, 'userErrors' => []]]]);
        }
        if (str_contains($query, 'query VibeProductTags')) {
            return Http::response(['data' => ['product' => ['id' => $gid, 'tags' => $tags]]]);
        }
        if (str_contains($query, 'tagsRemove')) {
            $removals++;
            expect($request['variables']['tags'])->toBe(['old-stse']);
            $tags = array_values(array_diff($tags, ['old-stse']));

            return Http::response(['data' => ['tagsRemove' => ['node' => ['id' => $gid], 'userErrors' => []]]]);
        }
        if (str_contains($query, 'query UnlistedProductPublications')) {
            expect($removals)->toBe(0);

            return Http::response(['data' => ['product' => ['resourcePublicationsV2' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => false]]]]]);
        }
        throw new RuntimeException($query);
    });
    $result = app(\App\Services\NewProductDraftShopifyCreator::class)->updateUnlistedDrafts(collect([$draft->fresh()]));
    expect($result['failures'])->toBe([])
        ->and($result['updated'])->toBe(1)
        ->and($tags)->toBe(['external-tag', 'legacy-shop-your-vibe'])
        ->and(app(StyleEditSelection::class)->selected($draft->fresh()))->toBe([StyleEditSelection::NONE]);
});

it('retains a pending local selection and its baseline when the inbound draft seeder sees different Shopify tags', function (): void {
    $selection = app(StyleEditSelection::class);
    $selection->discover(['remote-stse', 'planned-stse']);
    $user = \App\Models\User::factory()->create();
    $import = \App\Models\Import::create([
        'filename' => 'shopify-api', 'mode' => 'overwrite', 'status' => 'ready',
        'created_by' => $user->id, 'is_current' => true, 'is_valid' => true,
    ]);
    $gid = 'gid://shopify/Product/2006';
    $product = \App\Models\Product::withoutEvents(fn () => \App\Models\Product::create([
        'import_id' => $import->id, 'handle' => 'pending-look', 'shopify_id' => $gid,
        'title' => 'Pending Style Edit', 'tags' => 'remote-stse, external-tag',
    ]));
    $draft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'handle' => $product->handle, 'shopify_id' => $gid, 'title' => $product->title,
        'tags' => 'planned-stse, legacy-tag',
        'payload' => [StyleEditSelection::KEY => ['none' => false, 'pending' => true, 'baseline' => []]],
    ]));
    app(\App\Services\NewProductDraftSeeder::class)->seedMissingFromProducts($import->id);
    expect($selection->selected($draft->fresh()))->toBe(['planned-stse'])
        ->and(data_get($draft->fresh()->payload, StyleEditSelection::KEY.'.baseline'))->toBe([]);
});

it('rejects approval for an incomplete draft and accepts approval after a no-look decision', function (): void {
    $draft = NewProductDraft::create(['title' => 'Pending classification']);
    $user = \App\Models\User::factory()->create();
    $approve = fn () => \App\Models\NewProductDraftApproval::create([
        'new_product_draft_id' => $draft->id, 'user_id' => $user->id,
        'approval_version' => $draft->fresh()->approval_version,
    ]);
    expect($approve)->toThrow(ValidationException::class);
    $draft->update(NewProductDraftResource::mutateDraftFormData([
        'title' => $draft->title, 'style_edit_selection' => [StyleEditSelection::NONE],
    ], $draft));
    expect($approve()->exists)->toBeTrue();
});

it('publishes a linked draft through the approved Products Tags scope without replacing the remote list', function (): void {
    config(['services.shopify.shop' => 'test-shop.myshopify.com', 'services.shopify.admin_access_token' => 'test-token']);
    $selection = app(StyleEditSelection::class);
    $selection->discover(['planned-stse']);
    $user = \App\Models\User::factory()->create();
    $import = \App\Models\Import::create([
        'filename' => 'shopify-api', 'mode' => 'overwrite', 'status' => 'ready',
        'created_by' => $user->id, 'is_current' => true, 'is_valid' => true,
    ]);
    $gid = 'gid://shopify/Product/2010';
    $product = \App\Models\Product::withoutEvents(fn () => \App\Models\Product::create([
        'import_id' => $import->id, 'handle' => 'approved-look', 'shopify_id' => $gid,
        'title' => 'Approved Style Edit', 'tags' => 'planned-stse, stale-tag', 'status' => 'active',
    ]))->fresh();
    $draft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'handle' => $product->handle, 'shopify_id' => $gid, 'title' => $product->title,
        'tags' => $product->tags,
        'payload' => [StyleEditSelection::KEY => ['none' => false, 'pending' => true, 'baseline' => []]],
    ]));
    foreach ([$user, \App\Models\User::factory()->create()] as $reviewer) {
        $product->approvals()->create(['user_id' => $reviewer->id, 'approval_version' => $product->approval_version]);
    }

    $tags = ['external-tag', 'legacy-shop-your-vibe'];
    $this->mock(ShopifyGraphqlGateway::class)->shouldReceive('graphql')->andReturnUsing(
        function (string $query, array $variables) use ($gid, &$tags): array {
            if (str_contains($query, 'query VibeProductTags')) {
                return ['product' => ['id' => $gid, 'tags' => $tags]];
            }
            expect($query)->toContain('tagsAdd');
            expect($variables['tags'])->toBe(['planned-stse']);
            $tags = [...$tags, ...$variables['tags']];

            return ['tagsAdd' => ['node' => ['id' => $gid], 'userErrors' => []]];
        }
    );

    Http::fake(function (Request $request) use ($gid) {
        expect($request['query'])->toMatch('/^\s*query\b/');

        return Http::response(['data' => ['product' => ['id' => $gid, 'handle' => 'approved-look']]]);
    });
    $result = app(\App\Services\ProductShopifyUpdater::class)->updateApprovedProducts(
        collect([$product]),
        [\App\Services\ProductShopifyUpdater::SYNC_SCOPE_PRODUCT],
        [\App\Services\ProductShopifyUpdater::CORE_FIELD_TAGS],
    );
    expect($result['failures'])->toBe([])
        ->and($result['updated'])->toBe(1)
        ->and($tags)->toBe(['external-tag', 'legacy-shop-your-vibe', 'planned-stse'])
        ->and($product->fresh()->tags)->toBe($draft->fresh()->tags);
});
