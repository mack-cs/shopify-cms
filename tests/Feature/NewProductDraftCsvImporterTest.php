<?php

use App\Models\Import;
use App\Models\NewProductDraft;
use App\Models\PrepopulationRule;
use App\Models\Product;
use App\Models\StyleProfile;
use App\Models\User;
use App\Models\Variant;
use App\Filament\Resources\NewProductDraftResource;
use App\Services\HeaderStore;
use App\Services\NewProductDraftCsvImporter;
use App\Services\NewProductDraftRoundtripCsvService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['google_sheets.style_edit_enabled' => false]);
    $user = User::factory()->create();
    $this->draftCsvImport = Import::create([
        'filename' => 'new-product-draft-import.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
        'created_by' => $user->id,
        'is_current' => true,
        'is_valid' => true,
    ]);
});

it('allows a roundtrip update when the sku belongs to the linked product variant', function (): void {
    $product = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Festival Lights Bracelet',
        'handle' => 'festival-lights-bracelet',
        'shopify_id' => 'gid://shopify/Product/8996433625224',
        'status' => 'active',
    ]);

    Variant::create([
        'product_id' => $product->id,
        'sku' => 'LAP041',
    ]);

    $draft = NewProductDraft::create([
        'title' => 'Festival Lights Bracelet',
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'sku' => 'LAP041',
        'status' => 'active',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-import-');
    $seoTitle = str_repeat('T', StyleProfile::SEO_TITLE_RECOMMENDED_MIN);
    $seoDescription = str_repeat('D', StyleProfile::SEO_DESCRIPTION_RECOMMENDED_MIN);
    file_put_contents(
        $path,
        "Draft ID,Handle,Shopify ID,SKU,SEO Title,SEO Description\n"
        ."{$draft->id},{$draft->handle},{$draft->shopify_id},LAP041,{$seoTitle},{$seoDescription}\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    expect($result['updated'])->toBe(1)
        ->and($result['skipped_duplicate_sku'])->toBe(0);

    $profile = StyleProfile::query()->where('handle', $draft->handle)->first();

    expect($profile)->not->toBeNull()
        ->and($profile->draft_seo_title)->toBe($seoTitle)
        ->and($profile->draft_seo_description)->toBe($seoDescription);

    @unlink($path);
});

it('filters explicit CSV tags without prepopulation using the Shopify product resolved by SKU', function (): void {
    config([
        'new_in_expiration.enforcement_enabled' => true,
        'services.shopify.shop' => 'example.myshopify.com',
        'services.shopify.admin_access_token' => 'fake-token',
    ]);
    $gid = 'gid://shopify/Product/701';
    $product = Product::create([
        'import_id' => $this->draftCsvImport->id, 'title' => 'Existing product',
        'handle' => 'existing-product', 'shopify_id' => $gid, 'status' => 'active',
    ]);
    Variant::create(['product_id' => $product->id, 'sku' => 'OLD-701']);
    NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['title' => 'Draft', 'sku' => 'OLD-701']));
    Http::preventStrayRequests();
    Http::fake(function ($request) use ($gid) {
        expect($request['variables']['id'])->toBe($gid);

        return Http::response(['data' => ['product' => ['id' => $gid, 'createdAt' => '2020-01-01T00:00:00Z']]]);
    });

    $path = tempnam(sys_get_temp_dir(), 'draft-expiration-csv-');
    try {
        file_put_contents($path, "SKU,Tags\nOLD-701,\"new-in, sale\"\n");
        $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);
    } finally {
        unlink($path);
    }

    $draft = NewProductDraft::where('sku', 'OLD-701')->sole();
    expect($result['updated'])->toBe(1)
        ->and($draft->shopify_id)->toBe($gid)
        ->and($draft->tags)->toBe('all-products-collections, all-products, sale');
    Http::assertSentCount(1);
});

it('creates a sku-only draft from csv and reuses the sku for later details', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'draft-sku-only-import-');
    file_put_contents(
        $path,
        "SKU,Price\n"
        ."SKU-ONLY-001,125\n"
        ."SKU-ONLY-001,130\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $draft = NewProductDraft::query()->where('sku', 'SKU-ONLY-001')->first();

    expect($result['created'])->toBe(1)
        ->and($result['updated'])->toBe(1)
        ->and($result['skipped_duplicate_sku'])->toBe(0)
        ->and($draft)->not->toBeNull()
        ->and($draft->title)->toBeNull()
        ->and($draft->variant_price)->toBe('130.00');

    @unlink($path);
});

it('prepopulates draft fields from an imported collection tag', function (): void {
    PrepopulationRule::query()->create([
        'behavior' => PrepopulationRule::BEHAVIOR_AUTO_ON_COLLECTION_SELECTION,
        'handle' => 'livi-road-bracelets',
        'collection_name' => 'Livi Road Bracelets',
        'add_tags' => [
            'all-products',
            'all-products-collections',
            'livi-road',
            'bracelets',
            'bracelet',
            'livi-road-bracelets',
        ],
        'remove_tags' => ['exclude-from-the-sale'],
        'auto_vendor' => 'Livi Road',
        'auto_type' => 'Bracelets',
        'auto_product_category' => 'gid://shopify/TaxonomyCategory/aa-6-3',
        'auto_google_product_category' => '191',
        'auto_status' => 'draft',
        'auto_design' => 'beaded',
        'auto_colour_style' => 'solid',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-collection-tag-import-');
    file_put_contents(
        $path,
        "SKU,Title,Collection Tag,Tags,Price\n"
        ."COLL-001,Livi Road Test Bracelet,livi-road-bracelets,\"manual-tag, exclude-from-the-sale\",125\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $draft = NewProductDraft::query()->where('sku', 'COLL-001')->first();

    expect($result['created'])->toBe(1)
        ->and($result['prepopulation_applied'])->toBe(1)
        ->and($result['prepopulation_unmatched'])->toBe(0)
        ->and($draft)->not->toBeNull()
        ->and($draft->vendor)->toBe('Livi Road')
        ->and($draft->type)->toBe('Bracelets')
        ->and($draft->product_category)->toBe('gid://shopify/TaxonomyCategory/aa-6-3')
        ->and($draft->google_product_category)->toBe('191')
        ->and($draft->status)->toBe('draft')
        ->and($draft->product_design)->toBe('beaded')
        ->and($draft->colour_style)->toBe('solid')
        ->and($draft->variant_price)->toBe('125.00')
        ->and(App\Services\TagNormalizer::parseTokens($draft->tags))->toContain(
            'manual-tag',
            'livi-road',
            'bracelets',
            'bracelet',
            'livi-road-bracelets',
            'new-arrivals',
            'new-in',
            'newbies',
            'livi-road-new-in'
        );

    // Importing the same SKU must restore New In tags even on an existing draft.
    $draft->updateQuietly(['tags' => 'livi-road, livi-road-bracelets']);
    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    expect($result['updated'])->toBe(1)
        ->and($result['created'])->toBe(0)
        ->and(App\Services\TagNormalizer::parseTokens($draft->fresh()->tags))->toContain(
            'manual-tag', 'livi-road', 'bracelet', 'livi-road-bracelets',
            'new-arrivals', 'new-in', 'newbies', 'livi-road-new-in'
        );

    @unlink($path);
});

it('prepopulates stack fields when the imported collection tag is a bundle tag added by a stack rule', function (): void {
    PrepopulationRule::query()->create([
        'behavior' => PrepopulationRule::BEHAVIOR_AUTO_ON_COLLECTION_SELECTION,
        'handle' => 'elevated-basics-stacks',
        'collection_name' => 'Elevated Basics Stacks',
        'add_tags' => [
            'all-products',
            'all-products-collections',
            'bundles',
            'elevated-basics-bundles',
            'elevated-basics',
            'bracelets',
            'bracelet',
        ],
        'auto_vendor' => 'Elevated Basics Bundles',
        'auto_type' => 'Bracelets',
        'auto_product_category' => 'gid://shopify/TaxonomyCategory/aa-6-3',
        'auto_google_product_category' => '191',
        'auto_status' => 'draft',
        'auto_design' => 'beaded',
        'auto_colour_style' => 'solid',
    ]);

    $component = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Pearls and Palms Bracelet',
        'handle' => 'pearls-and-palms-bracelet',
        'shopify_id' => 'gid://shopify/Product/720001',
        'status' => 'active',
    ]);
    Variant::create([
        'product_id' => $component->id,
        'sku' => 'LAB-COMP-001',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-bundle-tag-import-');
    file_put_contents(
        $path,
        "SKU,Collection Tag,Title,Bead Colour Finish,Associated Product SKUs\n"
        ."LAB0182TestStack,elevated-basics-bundles,Sunday in Bali Bracelet Test Stack,pearlised,LAB-COMP-001\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $draft = NewProductDraft::query()->where('sku', 'LAB0182TestStack')->first();
    $tags = App\Services\TagNormalizer::parseTokens($draft?->tags);

    expect($result['created'])->toBe(1)
        ->and($result['prepopulation_applied'])->toBe(1)
        ->and($result['prepopulation_unmatched'])->toBe(0)
        ->and($draft)->not->toBeNull()
        ->and($draft->vendor)->toBe('Elevated Basics Stacks')
        ->and($draft->type)->toBe('Bracelets')
        ->and($draft->product_category)->toBe('gid://shopify/TaxonomyCategory/aa-6-3')
        ->and($draft->google_product_category)->toBe('191')
        ->and($draft->bead_colour_finish)->toBe('pearlised')
        ->and($tags)->toContain('bundles', 'elevated-basics-bundles')
        ->and($tags)->not->toContain('bracelet', 'bracelets', 'necklace', 'necklaces', 'bracelet-stack', 'necklace-stack')
        ->and($draft->bundle_product_ids)->toBe([$component->id])
        ->and($draft->payload[HeaderStore::JEWELRY_TYPE] ?? null)->toBe('handcrafted-jewellery')
        ->and($draft->payload[HeaderStore::TARGET_GENDER] ?? null)->toBe('Unisex')
        ->and($draft->payload[HeaderStore::AGE_GROUP] ?? null)->toBe('Universal')
        ->and($draft->payload[HeaderStore::GOOGLE_SHOPPING_AGE_GROUP] ?? null)->toBe('adult');

    @unlink($path);
});

it('matches elevated basics bracelet and necklace stack collection tags to stack prepopulation', function (): void {
    PrepopulationRule::query()->create([
        'behavior' => PrepopulationRule::BEHAVIOR_AUTO_ON_COLLECTION_SELECTION,
        'handle' => 'elevated-basics-stacks',
        'collection_name' => 'Elevated Basics Stacks',
        'add_tags' => [
            'all-products',
            'all-products-collections',
            'bundles',
            'elevated-basics-bundles',
            'elevated-basics',
            'bracelets',
            'bracelet',
            'exclude-from-the-sale',
        ],
        'auto_vendor' => 'Elevated Basics',
        'auto_type' => 'Bracelets',
        'auto_product_category' => 'gid://shopify/TaxonomyCategory/aa-6-3',
        'auto_google_product_category' => '191',
        'auto_status' => 'draft',
        'auto_design' => 'beaded',
        'auto_colour_style' => 'solid',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'eb-stack-tags-');
    file_put_contents(
        $path,
        "SKU,Collection Tag,Title,Shop Your Vibe Tag\n"
        ."EBBM01TEST01,elevated-basics-necklace-stacks,EB Necklace Stack Test,eb-necklaces-gold-silver\n"
        ."EBBM02TEST01,elevated-basics-bracelet-stacks,EB Bracelet Stack Test,elevated-basics-bracelets-silver\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);
    $necklace = NewProductDraft::query()->where('sku', 'EBBM01TEST01')->first();
    $bracelet = NewProductDraft::query()->where('sku', 'EBBM02TEST01')->first();
    $necklaceTags = App\Services\TagNormalizer::parseTokens($necklace?->tags);
    $braceletTags = App\Services\TagNormalizer::parseTokens($bracelet?->tags);

    expect($result['created'])->toBe(2)
        ->and($result['prepopulation_applied'])->toBe(2)
        ->and($result['prepopulation_unmatched'])->toBe(0)
        ->and($necklace->vendor)->toBe('Elevated Basics Stacks')
        ->and($necklace->type)->toBe('Necklaces')
        ->and($necklace->product_category)->toBe('gid://shopify/TaxonomyCategory/aa-6-8')
        ->and($necklace->google_product_category)->toBe('189')
        ->and($necklaceTags)->toContain('bundles', 'elevated-basics-bundles', 'elevated-basics-necklace-stacks', 'eb-necklaces-gold-silver')
        ->and($necklaceTags)->not->toContain('bracelet', 'bracelets', 'necklace', 'necklaces', 'elevated-basics-bracelet-stacks')
        ->and($bracelet->type)->toBe('Bracelets')
        ->and($bracelet->product_category)->toBe('gid://shopify/TaxonomyCategory/aa-6-3')
        ->and($braceletTags)->toContain('bundles', 'elevated-basics-bundles', 'elevated-basics-bracelet-stacks', 'elevated-basics-bracelets-silver')
        ->and($braceletTags)->not->toContain('necklace', 'necklaces', 'elevated-basics-necklace-stacks');

    @unlink($path);
});

it('upserts seo draft data for new product csv rows without a handle', function (): void {
    PrepopulationRule::query()->create([
        'behavior' => PrepopulationRule::BEHAVIOR_AUTO_ON_COLLECTION_SELECTION,
        'handle' => 'elevated-basics-bracelets',
        'collection_name' => 'Elevated Basics Bracelets',
        'add_tags' => [
            'elevated-basics',
            'elevated-basics-bracelets',
            'bracelet',
        ],
        'auto_vendor' => 'Elevated Basics',
        'auto_type' => 'Bracelets',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-no-handle-seo-import-');
    $seoTitle = 'Sunday in Bali Bracelet | Gold Silver Beaded Jewelry';
    $seoDescription = "The Sunday in Bali Bracelet combines delicate gold and silver beading with a relaxed holiday feel. A versatile women's bracelet for everyday layering.";
    file_put_contents(
        $path,
        "SKU,Collection Tag,Title,Price,SEO Title,SEO Description\n"
        ."LAB0182TestF,elevated-basics-bracelets,Test ProductDF 28 Sept,640,{$seoTitle},{$seoDescription}\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $draft = NewProductDraft::query()->where('sku', 'LAB0182TestF')->first();
    $profile = StyleProfile::query()->where('sku', 'LAB0182TestF')->first();

    expect($result['created'])->toBe(1)
        ->and($result['seo_drafts_upserted'])->toBe(1)
        ->and($draft)->not->toBeNull()
        ->and($draft->handle)->toBeNull()
        ->and($profile)->not->toBeNull()
        ->and($profile->handle)->toBe('test-productdf-28-sept')
        ->and($profile->draft_seo_title)->toBe($seoTitle)
        ->and($profile->draft_seo_description)->toBe($seoDescription);

    @unlink($path);
});

it('saves and reads seo drafts for sku only drafts without writing a draft handle', function (): void {
    $draft = NewProductDraft::create([
        'sku' => 'SKU-SEO-ONLY',
        'title' => 'SKU SEO Only Product',
    ]);

    $seoTitle = 'SKU SEO Only Product | Gold Beaded Bracelet Gift';
    $seoDescription = 'SKU SEO Only Product is a polished gold beaded bracelet with everyday styling appeal, made for gifting, stacking, and adding a refined finish.';

    $profile = NewProductDraftResource::saveSeoDraft($draft, [
        'draft_seo_title' => $seoTitle,
        'draft_seo_description' => $seoDescription,
    ]);

    $draft->refresh();
    $formData = NewProductDraftResource::seoDraftFormData($draft);

    expect($draft->handle)->toBeNull()
        ->and($profile->sku)->toBe('SKU-SEO-ONLY')
        ->and($profile->handle)->toBe('sku-seo-only-product')
        ->and($formData['draft_seo_title'])->toBe($seoTitle)
        ->and($formData['draft_seo_description'])->toBe($seoDescription);
});

it('uses the current draft sku for seo draft display when a handle profile has a stale sku', function (): void {
    $draft = NewProductDraft::create([
        'sku' => 'TEST1P324',
        'handle' => 'magic-drum-bracelet-copy',
        'title' => 'Siblings Template Test',
    ]);
    StyleProfile::withoutEvents(fn () => StyleProfile::create([
        'handle' => $draft->handle,
        'sku' => 'magic-drum-bracelet-copy',
        'draft_seo_title' => 'Magic Drum Bracelet | Livi Road Collection',
        'draft_seo_description' => 'In the bracelet colourful earth inspired beads collide with blue, ivory and gold accents.',
    ]));

    $formData = NewProductDraftResource::seoDraftFormData($draft);
    $profile = NewProductDraftResource::saveSeoDraft($draft, [
        'draft_seo_title' => $formData['draft_seo_title'],
        'draft_seo_description' => $formData['draft_seo_description'],
    ]);

    expect($formData['sku'])->toBe('TEST1P324')
        ->and($profile->fresh()->sku)->toBe('TEST1P324');
});

it('resolves complementary product skus to existing product references', function (): void {
    $product = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Complementary Existing Necklace',
        'handle' => 'complementary-existing-necklace',
        'shopify_id' => 'gid://shopify/Product/555001',
        'status' => 'active',
    ]);
    Variant::create([
        'product_id' => $product->id,
        'sku' => 'COMP-EXISTING-001',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-complementary-sku-import-');
    file_put_contents(
        $path,
        "SKU,Title,Complementary Product SKUs\n"
        ."MAIN-001,Main Bracelet,COMP-EXISTING-001\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $draft = NewProductDraft::query()->where('sku', 'MAIN-001')->first();

    expect($result['created'])->toBe(1)
        ->and($result['resolved_product_references'])->toBe(1)
        ->and($result['unresolved_product_references'])->toBe(0)
        ->and($draft)->not->toBeNull()
        ->and($draft->complementary_products)->toBe('gid://shopify/Product/555001');

    @unlink($path);
});

it('resolves complementary product skus to handles from the same csv import', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'draft-complementary-same-file-import-');
    file_put_contents(
        $path,
        "Handle,SKU,Title,Complementary Product SKUs\n"
        ."new-main-bracelet,NEW-MAIN-001,New Main Bracelet,NEW-COMP-001\n"
        ."new-comp-necklace,NEW-COMP-001,New Complementary Necklace,\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $draft = NewProductDraft::query()->where('sku', 'NEW-MAIN-001')->first();

    expect($result['created'])->toBe(2)
        ->and($result['resolved_product_references'])->toBe(1)
        ->and($result['unresolved_product_references'])->toBe(0)
        ->and($draft)->not->toBeNull()
        ->and($draft->complementary_products)->toBe('new-comp-necklace');

    @unlink($path);
});

it('resolves associated product references from the product template into local product links', function (): void {
    $first = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Associated First Bracelet',
        'handle' => 'associated-first-bracelet',
        'shopify_id' => 'gid://shopify/Product/700001',
        'status' => 'active',
    ]);
    Variant::create([
        'product_id' => $first->id,
        'sku' => 'ASSOC-FIRST-001',
    ]);

    $second = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Associated Second Bracelet',
        'handle' => 'associated-second-bracelet',
        'shopify_id' => 'gid://shopify/Product/700002',
        'status' => 'active',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-associated-import-');
    file_put_contents(
        $path,
        "SKU,Title,Tags,Color Style,Associated Product SKUs,Associated Products\n"
        ."STACK-001,Main Bracelet Stack,bundles,solid,ASSOC-FIRST-001,associated-second-bracelet\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $draft = NewProductDraft::query()->where('sku', 'STACK-001')->first();

    expect($result['created'])->toBe(1)
        ->and($result['resolved_product_references'])->toBe(2)
        ->and($result['unresolved_product_references'])->toBe(0)
        ->and($draft)->not->toBeNull()
        ->and($draft->colour_style)->toBe('solid')
        ->and($draft->bundle_product_ids)->toBe([$second->id, $first->id]);

    @unlink($path);
});

it('exports associated products as a populateable product template column', function (): void {
    $first = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Export First Bracelet',
        'handle' => 'export-first-bracelet',
        'shopify_id' => 'gid://shopify/Product/710001',
        'status' => 'active',
    ]);
    $second = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Export Second Bracelet',
        'handle' => 'export-second-bracelet',
        'shopify_id' => 'gid://shopify/Product/710002',
        'status' => 'active',
    ]);

    $draft = NewProductDraft::create([
        'handle' => 'export-stack',
        'sku' => 'EXPORT-STACK',
        'title' => 'Export Stack',
        'tags' => 'bundles',
        'bundle_product_ids' => [$first->id, $second->id],
    ]);

    $result = app(NewProductDraftRoundtripCsvService::class)->exportDrafts([$draft], ['associated_products']);

    $csv = Storage::disk($result['disk'])->get($result['path']);

    expect($csv)
        ->toContain('Associated Products')
        ->toContain('export-first-bracelet; export-second-bracelet');
});

it('still rejects an update when another product owns the same sku', function (): void {
    $product = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Festival Lights Bracelet',
        'handle' => 'festival-lights-bracelet',
        'shopify_id' => 'gid://shopify/Product/8996433625224',
        'status' => 'active',
    ]);

    $otherProduct = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Other Bracelet',
        'handle' => 'other-bracelet',
        'shopify_id' => 'gid://shopify/Product/999',
        'status' => 'active',
    ]);

    Variant::create([
        'product_id' => $product->id,
        'sku' => 'LAP041',
    ]);

    Variant::create([
        'product_id' => $otherProduct->id,
        'sku' => 'LAP041',
    ]);

    $draft = NewProductDraft::create([
        'title' => 'Festival Lights Bracelet',
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'sku' => 'LAP041',
        'status' => 'active',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-import-');
    file_put_contents(
        $path,
        "Draft ID,Handle,Shopify ID,SKU,SEO Title\n"
        ."{$draft->id},{$draft->handle},{$draft->shopify_id},LAP041,Bold Acrylic Bracelet\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    expect($result['updated'])->toBe(0)
        ->and($result['skipped_duplicate_sku'])->toBe(1)
        ->and($result['failed_skus'])->toBe(['LAP041'])
        ->and(StyleProfile::query()->where('handle', $draft->handle)->exists())->toBeFalse();

    @unlink($path);
});

it('updates an existing product from its sku when no draft exists yet', function (): void {
    $product = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Old Shopify Title',
        'handle' => 'old-shopify-title',
        'shopify_id' => 'gid://shopify/Product/3003',
        'status' => 'active',
        'tags' => 'old-tag',
    ]);

    Variant::create([
        'product_id' => $product->id,
        'sku' => 'LRB0151',
        'price' => '100.00',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-sku-owner-import-');
    file_put_contents(
        $path,
        "Title,SKU,Tags,Price\n"
        ."Matobo Sculpt Bracelet,LRB0151,livi-road; bracelets,790.00\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $product->refresh();
    $draft = NewProductDraft::query()->where('sku', 'LRB0151')->first();

    expect($result['created'])->toBe(1)
        ->and($result['skipped_duplicate_sku'])->toBe(0)
        ->and($draft)->not->toBeNull()
        ->and($draft->title)->toBe('Matobo Sculpt Bracelet')
        ->and($draft->handle)->toBe('old-shopify-title')
        ->and($draft->shopify_id)->toBe('gid://shopify/Product/3003')
        ->and($product->title)->toBe('Matobo Sculpt Bracelet')
        ->and($product->handle)->toBe('old-shopify-title')
        ->and($product->tags)->toContain('livi-road', 'bracelets')
        ->and($product->variants()->first()->price)->toBe('790.00');

    @unlink($path);
});

it('adds shop your vibe and sibling collection values to the product tags', function (): void {
    $product = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Matobo Sculpt Bracelet',
        'handle' => 'matobo-sculpt-bracelet',
        'shopify_id' => 'gid://shopify/Product/4010',
        'status' => 'active',
        'tags' => 'old-tag',
    ]);

    Variant::create([
        'product_id' => $product->id,
        'sku' => 'LRB0151',
        'price' => '100.00',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-vibe-tags-');
    file_put_contents(
        $path,
        "SKU,Tags,Sibling Collection,Shop Your Vibe,Type,Jewelry material\n"
        ."LRB0151,livi-road; bracelets,livi-road-uneven-sibling,golds; solids,Bracelets,gold\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $product->refresh();
    $draft = NewProductDraft::query()->where('sku', 'LRB0151')->first();
    $tags = \App\Services\TagNormalizer::parseTokens($product->tags);

    expect($result['skipped_duplicate_sku'])->toBe(0)
        ->and($draft)->not->toBeNull()
        ->and($draft->title)->toBe('Matobo Sculpt Bracelet')
        ->and($draft->sibling_collection)->toBe('livi-road-uneven-sibling')
        ->and($draft->jewelry_material)->toBe('gold')
        ->and($tags)->toContain('livi-road', 'bracelets', 'livi-road-uneven-sibling', 'golds', 'solids')
        ->and($product->title)->toBe('Matobo Sculpt Bracelet');

    @unlink($path);
});

it('matches pricing updates by sku first and protects the handle while replacing the title', function (): void {
    $product = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Protected Bracelet',
        'handle' => 'protected-bracelet',
        'shopify_id' => 'gid://shopify/Product/1001',
        'status' => 'active',
        'batch' => 'import_original',
    ]);

    $variant = Variant::create([
        'product_id' => $product->id,
        'sku' => 'PRICE-001',
        'price' => '300.00',
        'compare_at_price' => '350.00',
    ]);

    $draft = NewProductDraft::create([
        'title' => $product->title,
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'sku' => 'PRICE-001',
        'status' => 'active',
        'batch' => 'import_original',
        'variant_price' => '300.00',
        'variant_compare_at_price' => '350.00',
        'material_cost' => '50.00',
    ]);

    $otherDraft = NewProductDraft::create([
        'title' => 'Other Product',
        'handle' => 'other-product',
        'shopify_id' => 'gid://shopify/Product/2002',
        'sku' => 'OTHER-002',
        'status' => 'active',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-pricing-import-');
    file_put_contents(
        $path,
        "Draft ID,Handle,Shopify ID,Batch,SKU,Product Name,Price,Compare-at Price,Material Cost\n"
        ."{$otherDraft->id},changed-handle,{$draft->shopify_id},import_original,price-001,Changed Product Name,450,,71.7\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $draft->refresh();
    $product->refresh();
    $variant->refresh();

    expect($result['updated'])->toBe(1)
        ->and($result['created'])->toBe(0)
        ->and($result['protected_conflict_count'])->toBe(1)
        ->and($result['protected_conflicts'][0])->toContain('Handle protected')
        ->and($result['pricing_batch'])->toStartWith('import_batch_')
        ->and($draft->title)->toBe('Changed Product Name')
        ->and($draft->handle)->toBe('protected-bracelet')
        ->and($draft->variant_price)->toBe('450.00')
        ->and($draft->variant_compare_at_price)->toBeNull()
        ->and($draft->material_cost)->toBe('71.70')
        ->and($draft->batch)->toBe($result['pricing_batch'])
        ->and($product->title)->toBe('Changed Product Name')
        ->and($product->handle)->toBe('protected-bracelet')
        ->and($product->batch)->toBe($result['pricing_batch'])
        ->and($variant->price)->toBe('450.00')
        ->and($variant->compare_at_price)->toBeNull()
        ->and($otherDraft->fresh()->sku)->toBe('OTHER-002');

    @unlink($path);
});

it('overwrites the variant price and drops the shopify price clash', function (): void {
    $product = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Clash Bracelet',
        'handle' => 'clash-bracelet',
        'shopify_id' => 'gid://shopify/Product/4500',
        'status' => 'active',
    ]);

    $variant = Variant::create([
        'product_id' => $product->id,
        'sku' => 'CLASH-001',
        'price' => '300.00',
        'shopify_id' => 'gid://shopify/ProductVariant/4501',
        'sync_state' => Variant::SYNC_STATE_CONFLICT,
        'local_dirty' => true,
    ]);

    $draft = NewProductDraft::create([
        'title' => 'Clash Bracelet',
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'sku' => 'CLASH-001',
        'status' => 'active',
        'variant_price' => '300.00',
        'shopify_sync_warnings' => [
            [
                'field' => 'variant_price',
                'label' => 'Price',
                'draft_value' => '300.00',
                'shopify_value' => '250.00',
            ],
            [
                'field' => 'title',
                'label' => 'Title',
                'draft_value' => 'Clash Bracelet',
                'shopify_value' => 'Old Shopify Title',
            ],
        ],
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-price-clash-');
    file_put_contents(
        $path,
        "SKU,Price\n"
        ."CLASH-001,450.00\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $draft->refresh();
    $variant->refresh();

    expect($result['updated'])->toBe(1)
        ->and($draft->variant_price)->toBe('450.00')
        ->and($variant->price)->toBe('450.00')
        ->and($variant->sync_state)->toBe(Variant::SYNC_STATE_LOCAL_UPDATED)
        ->and($draft->shopifySyncWarnings())->toHaveCount(1)
        ->and($draft->shopifySyncWarnings()[0]['field'])->toBe('title');

    @unlink($path);
});

it('keeps uploaded stack prices above calculations and subsequent Shopify reconciliation', function (): void {
    $component = Product::create(['import_id' => $this->draftCsvImport->id, 'handle' => 'csv-component', 'title' => 'Component', 'status' => 'active']);
    Variant::create(['product_id' => $component->id, 'sku' => 'CSV-COMP', 'price' => '100.00']);
    $product = Product::create(['import_id' => $this->draftCsvImport->id, 'handle' => 'csv-stack', 'title' => 'Stack', 'status' => 'active']);
    $variant = Variant::create(['product_id' => $product->id, 'sku' => 'CSV-STACK', 'price' => '80.00', 'shopify_id' => 'gid://shopify/ProductVariant/9000']);
    $draft = NewProductDraft::create([
        'handle' => 'csv-stack', 'sku' => 'CSV-STACK', 'title' => 'Stack',
        'variant_price' => '80.00', 'bundle_product_ids' => [$component->id],
    ]);
    $path = tempnam(sys_get_temp_dir(), 'csv-stack-');
    try {
        file_put_contents($path, "SKU,Price,Compare-at Price\nCSV-STACK,70,150\n");
        app(NewProductDraftCsvImporter::class)->importFromPath($path);
        $draft->refresh();
        $draft->update(['title' => 'Renamed stack']);
        app(\App\Services\StackCompareAtPriceService::class)->applyToDraft($draft);
        expect($draft->fresh()->variant_price)->toBe('70.00')
            ->and($draft->fresh()->variant_compare_at_price)->toBe('150.00')
            ->and($variant->fresh()->price)->toBe('70.00')
            ->and($variant->fresh()->compare_at_price)->toBe('150.00');

        $variant->refresh();
        $payload = ['product_id' => $product->id, 'price' => '80.00', 'compare_at_price' => '100.00'];
        $normalizer = app(\App\Services\Normalizer::class);
        (new ReflectionMethod($normalizer, 'syncInboundVariant'))->invoke($normalizer, $variant, $payload, now());
        expect($variant->fresh()->sync_state)->toBe(Variant::SYNC_STATE_LOCAL_UPDATED)
            ->and($variant->fresh()->price)->toBe('70.00')
            ->and($variant->fresh()->compare_at_price)->toBe('150.00');
        $seeder = app(\App\Services\NewProductDraftSeeder::class);
        $changes = (new ReflectionMethod($seeder, 'reconcileDraftWithImportedData'))->invoke(
            $seeder, $draft->fresh(), ['variant_price' => '80.00', 'variant_compare_at_price' => '100.00']
        );
        expect($changes)->not->toHaveKey('variant_price')
            ->not->toHaveKey('variant_compare_at_price')
            ->not->toHaveKey('shopify_sync_warnings');
    } finally {
        @unlink($path);
    }
});

it('falls back from sku to shopify gid and then handle when matching drafts', function (): void {
    $gidProduct = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'GID Product',
        'handle' => 'gid-product',
        'shopify_id' => 'gid://shopify/Product/3003',
        'status' => 'active',
    ]);
    Variant::create(['product_id' => $gidProduct->id, 'sku' => 'OLD-GID-SKU', 'price' => '100.00']);
    $gidDraft = NewProductDraft::create([
        'title' => $gidProduct->title,
        'handle' => $gidProduct->handle,
        'shopify_id' => $gidProduct->shopify_id,
        'sku' => 'OLD-GID-SKU',
        'status' => 'active',
    ]);

    $handleProduct = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Handle Product',
        'handle' => 'handle-product',
        'status' => 'active',
    ]);
    Variant::create(['product_id' => $handleProduct->id, 'sku' => 'HANDLE-SKU', 'price' => '100.00']);
    $handleDraft = NewProductDraft::create([
        'title' => $handleProduct->title,
        'handle' => $handleProduct->handle,
        'sku' => 'HANDLE-SKU',
        'status' => 'active',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-match-import-');
    file_put_contents(
        $path,
        "Handle,Shopify ID,SKU,Price\n"
        ."gid-product,{$gidDraft->shopify_id},NEW-GID-SKU,210\n"
        ."handle-product,,,220\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    expect($result['updated'])->toBe(2)
        ->and($gidDraft->fresh()->sku)->toBe('NEW-GID-SKU')
        ->and($gidDraft->fresh()->variant_price)->toBe('210.00')
        ->and($handleDraft->fresh()->variant_price)->toBe('220.00');

    @unlink($path);
});

it('applies the cms category selections when product type comes from the csv', function (): void {
    $product = Product::create([
        'import_id' => $this->draftCsvImport->id,
        'title' => 'Mapped Bracelet',
        'handle' => 'mapped-bracelet',
        'shopify_id' => 'gid://shopify/Product/4004',
        'type' => 'Necklaces',
        'product_category' => 'gid://shopify/TaxonomyCategory/aa-6-8',
        'google_product_category' => '189',
        'status' => 'active',
    ]);
    Variant::create([
        'product_id' => $product->id,
        'sku' => 'MAP-001',
    ]);
    $draft = NewProductDraft::create([
        'title' => $product->title,
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'sku' => 'MAP-001',
        'type' => 'Necklaces',
        'product_category' => 'gid://shopify/TaxonomyCategory/aa-6-8',
        'google_product_category' => '189',
        'status' => 'active',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-category-import-');
    file_put_contents(
        $path,
        "SKU,Product Type,Product Category,Google Product Category\n"
        ."MAP-001,bracelet,Incorrect Category,999\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $draft->refresh();
    $product->refresh();

    expect($result['updated'])->toBe(1)
        ->and($draft->type)->toBe('Bracelets')
        ->and($draft->product_category)->toBe('gid://shopify/TaxonomyCategory/aa-6-3')
        ->and($draft->google_product_category)->toBe('191')
        ->and($product->type)->toBe('Bracelets')
        ->and($product->product_category)->toBe('gid://shopify/TaxonomyCategory/aa-6-3')
        ->and($product->google_product_category)->toBe('191');

    @unlink($path);
});

it('keeps an existing material cost when the csv material cost is blank', function (): void {
    $draft = NewProductDraft::create([
        'title' => 'Cost Protected Draft',
        'handle' => 'cost-protected-draft',
        'sku' => 'COST-001',
        'material_cost' => '81.25',
        'status' => 'draft',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-blank-cost-import-');
    file_put_contents(
        $path,
        "SKU,Material Cost\n"
        ."COST-001,\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    expect($result['updated'])->toBe(1)
        ->and($draft->fresh()->material_cost)->toBe('81.25');

    @unlink($path);
});

it('imports other fields while rejecting incorrectly sized seo values', function (): void {
    $draft = NewProductDraft::create([
        'title' => 'SEO Validation Draft',
        'handle' => 'seo-validation-draft',
        'sku' => 'SEO-001',
        'variant_price' => '100.00',
        'status' => 'draft',
    ]);
    $existingTitle = str_repeat('T', StyleProfile::SEO_TITLE_RECOMMENDED_MIN);
    $existingDescription = str_repeat('D', StyleProfile::SEO_DESCRIPTION_RECOMMENDED_MIN);
    StyleProfile::create([
        'handle' => $draft->handle,
        'sku' => $draft->sku,
        'draft_seo_title' => $existingTitle,
        'draft_seo_description' => $existingDescription,
    ]);

    $path = tempnam(sys_get_temp_dir(), 'draft-invalid-seo-import-');
    file_put_contents(
        $path,
        "SKU,Price,SEO Title,SEO Description\n"
        .'SEO-001,175.00,'.str_repeat('T', 19).','.str_repeat('X', StyleProfile::SEO_DESCRIPTION_RECOMMENDED_MAX + 1)."\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    $profile = StyleProfile::query()->where('handle', $draft->handle)->firstOrFail();

    expect($result['updated'])->toBe(1)
        ->and($result['invalid_seo_count'])->toBe(2)
        ->and($result['invalid_seo_rows'])->toBe(1)
        ->and($result['seo_corrections'])->toHaveCount(2)
        ->and($result['seo_corrections'][0])->toContain('Row 2 (SEO-001)', 'SEO title is 19 characters', 'required 20-60')
        ->and($result['seo_corrections'][1])->toContain('SEO description is 161 characters', 'required 120-160')
        ->and($draft->fresh()->variant_price)->toBe('175.00')
        ->and($profile->draft_seo_title)->toBe($existingTitle)
        ->and($profile->draft_seo_description)->toBe($existingDescription);

    $minimumTitle = str_repeat('T', 20);
    file_put_contents($path, "SKU,SEO Title\nSEO-001,{$minimumTitle}\n");

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);

    expect($result['invalid_seo_count'])->toBe(0)
        ->and($profile->fresh()->draft_seo_title)->toBe($minimumTitle);

    @unlink($path);
});

it('exports complementary references as SKUs for handles Shopify IDs and unsynced drafts', function (): void {
    Storage::fake('public');
    $product = Product::create(['import_id' => $this->draftCsvImport->id, 'title' => 'Complement',
        'handle' => 'complement-handle', 'shopify_id' => 'gid://shopify/Product/710090', 'status' => 'active']);
    Variant::withoutEvents(fn () => Variant::create(['product_id' => $product->id, 'sku' => 'COMP-001']));
    NewProductDraft::create(['handle' => 'draft-complement', 'sku' => 'COMP-002', 'title' => 'Draft complement']);
    $draft = NewProductDraft::create(['handle' => 'export-parent', 'sku' => 'PARENT', 'title' => 'Parent',
        'complementary_products' => '["complement-handle","gid://shopify/Product/710090","710090","draft-complement"]']);
    $result = app(NewProductDraftRoundtripCsvService::class)->exportDrafts([$draft], ['complementary_products']);
    $csv = Storage::disk($result['disk'])->get($result['path']);
    expect($csv)->toContain('COMP-001; COMP-002')->not->toContain('complement-handle')->not->toContain('gid://shopify/Product/710090');
});

it('exports product names when complementary SKUs are missing and preserves unresolved references', function (): void {
    Storage::fake('public');
    Product::create(['import_id' => $this->draftCsvImport->id, 'title' => 'Indigo Baobab Bracelet',
        'handle' => 'indigo-baobab', 'shopify_id' => 'gid://shopify/Product/710091', 'status' => 'active']);
    NewProductDraft::create(['handle' => 'draft-no-sku', 'title' => 'Draft Without SKU']);
    $draft = NewProductDraft::create(['handle' => 'export-parent', 'sku' => 'PARENT', 'title' => 'Parent',
        'complementary_products' => 'gid://shopify/Product/710091; draft-no-sku; Unmatched Product Name']);
    $result = app(NewProductDraftRoundtripCsvService::class)->exportDrafts([$draft], ['complementary_products']);
    expect(Storage::disk($result['disk'])->get($result['path']))
        ->toContain('Indigo Baobab Bracelet; Draft Without SKU; Unmatched Product Name');
});

it('names the unresolved complementary link and why the import kept it', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'draft-unresolved-complementary-import-');
    file_put_contents(
        $path,
        "SKU,Title,Complementary Product SKUs\n"
        ."MAIN-UNRESOLVED,Main Bracelet,MISSING-COMP-001\n"
    );

    $result = app(NewProductDraftCsvImporter::class)->importFromPath($path);
    $summary = NewProductDraftCsvImporter::resultNotification($result);

    expect($result['created'])->toBe(1)
        ->and($result['unresolved_product_references'])->toBe(1)
        ->and($result['import_issues'][0])->toContain('Row 2 (MAIN-UNRESOLVED)')
        ->and($result['import_issues'][0])->toContain('MISSING-COMP-001')
        ->and($result['import_issues'][0])->toContain('could not be matched to a product, draft, or SKU')
        ->and($summary['title'])->toBe('Import finished with problems')
        ->and($summary['body'])->toContain('MISSING-COMP-001')
        ->and($summary['status'])->toBe('warning');

    @unlink($path);
});

it('resolves a complementary product name to its SKU when available', function (): void {
    Storage::fake('public');
    $product = Product::create(['import_id' => $this->draftCsvImport->id, 'title' => 'Indigo Baobab Bracelet',
        'handle' => 'indigo-baobab', 'status' => 'active']);
    Variant::withoutEvents(fn () => Variant::create(['product_id' => $product->id, 'sku' => 'INDIGO-001']));
    $draft = NewProductDraft::create(['handle' => 'export-parent', 'sku' => 'PARENT', 'title' => 'Parent',
        'complementary_products' => 'Indigo Baobab Bracelet']);
    $result = app(NewProductDraftRoundtripCsvService::class)->exportDrafts([$draft], ['complementary_products']);
    expect(Storage::disk($result['disk'])->get($result['path']))->toContain('INDIGO-001')->not->toContain('Indigo Baobab Bracelet');
});
