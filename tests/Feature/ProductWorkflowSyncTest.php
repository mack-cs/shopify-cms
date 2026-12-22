<?php

use App\Filament\Resources\NewProductDraftResource;
use App\Filament\Resources\ProductResource;
use App\Models\Approval;
use App\Models\Image;
use App\Models\Import;
use App\Models\NewProductDraft;
use App\Models\NewProductDraftApproval;
use App\Models\Product;
use App\Models\ProductPartialApprovalRequest;
use App\Models\RequiredField;
use App\Models\ShopifyCollection;
use App\Models\ShopifyMetafield;
use App\Models\ShopifyRow;
use App\Models\StyleProfile;
use App\Models\User;
use App\Models\Variant;
use App\Services\HeaderStore;
use App\Services\NewProductDraftProductSync;
use App\Services\NewProductDraftSeeder;
use App\Services\NewProductDraftShopifyCreator;
use App\Services\Normalizer;
use App\Services\ProductShopifyUpdater;
use App\Services\TagNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('filters for products with a filled SEO draft and no confirmed Shopify push', function (): void {
    $now = now();
    $states = [
        'awaiting-push' => ['draft_seo_title' => 'Draft title'],
        'old-push-timestamp' => ['draft_seo_description' => 'Draft description', 'seo_synced_at' => $now],
        'verified' => ['draft_seo_title' => 'Published title', 'seo_synced_at' => $now, 'seo_shopify_verified_at' => $now],
        'blank' => ['draft_seo_title' => '   '],
    ];
    foreach ($states as $handle => $attributes) {
        $product = createWorkflowTestProduct(['handle' => $handle]);
        StyleProfile::withoutEvents(fn () => $product->styleProfiles()
            ->make(['handle' => $handle, 'sku' => $handle, 'seo_sync_status' => 'draft'])
            ->forceFill($attributes)->save());
    }

    expect(ProductResource::applyUnconfirmedSeoPushFilter(Product::query())->orderBy('handle')->pluck('handle')->all())
        ->toBe(['awaiting-push', 'old-push-timestamp']);
});

it('marks a partially approved SEO draft synced only when Shopify confirms its values', function (bool $confirmed): void {
    $product = createWorkflowTestProduct([
        'status' => 'active',
        'seo_title' => 'Old SEO Title',
        'seo_description' => 'Old SEO description.',
    ]);
    $requester = User::factory()->create();
    $reviewer = User::factory()->create();
    ProductPartialApprovalRequest::create([
        'product_id' => $product->id,
        'approval_version' => $product->approval_version,
        'requested_by' => $requester->id,
        'approved_by' => $reviewer->id,
        'request_batch_id' => 'older-title-approval',
        'status' => ProductPartialApprovalRequest::STATUS_APPROVED,
        'scopes' => ['product'],
        'core_fields' => ['title'],
        'approved_at' => now()->subMinute(),
    ]);
    $request = ProductPartialApprovalRequest::create([
        'product_id' => $product->id,
        'approval_version' => $product->approval_version,
        'requested_by' => $requester->id,
        'approved_by' => $reviewer->id,
        'request_batch_id' => 'seo-approval-test',
        'status' => ProductPartialApprovalRequest::STATUS_APPROVED,
        'scopes' => ['seo'],
        'core_fields' => [],
        'approved_at' => now(),
    ]);
    $profile = StyleProfile::withoutEvents(fn () => $product->styleProfiles()->create([
        'handle' => $product->handle,
        'sku' => 'APPROVED-SEO',
        'draft_seo_title' => 'Approved SEO Title',
        'draft_seo_description' => 'Approved SEO description.',
        'seo_sync_status' => 'approved',
        'seo_approved_at' => now(),
        'seo_approval_request_id' => $request->id,
    ]));
    $submittedSeo = null;
    fakeWorkflowShopifyGraphql(function (string $query, array $variables) use ($product, $confirmed, &$submittedSeo): array {
        if (str_contains($query, 'mutation ProductUpdate')) {
            expect(array_keys($variables['input']))->toBe(['id', 'seo']);
            $submittedSeo = $variables['input']['seo'];

            return ['productUpdate' => [
                'product' => [
                    'id' => $product->shopify_id,
                    'seo' => [
                        'title' => $submittedSeo['title'],
                        'description' => $confirmed ? $submittedSeo['description'] : $product->seo_description,
                    ],
                ],
                'userErrors' => [],
            ]];
        }

        throw new RuntimeException('An SEO-only sync attempted another Shopify operation.');
    });

    $result = app(ProductShopifyUpdater::class)->updateApprovedProducts(
        collect([$product->fresh()]), null, null, 'seo-sync-test', $reviewer->id,
    );
    $profile->refresh();

    expect($submittedSeo)->toBe(['title' => 'Approved SEO Title', 'description' => 'Approved SEO description.'])
        ->and($result['updated'])->toBe($confirmed ? 1 : 0)
        ->and($result['failed'])->toBe($confirmed ? 0 : 1)
        ->and($profile->seo_sync_status)->toBe($confirmed ? 'synced' : 'approved')
        ->and($profile->seo_sync_batch_id)->toBe($confirmed ? 'seo-sync-test' : null)
        ->and($profile->seo_shopify_verified_at?->toDateTimeString())->toBe($profile->seo_synced_at?->toDateTimeString())
        ->and($profile->hasUnverifiedSeoPush())->toBeFalse();
})->with([true, false]);

it('flags an existing SEO push timestamp without Shopify verification', function (): void {
    $profile = new StyleProfile(['seo_synced_at' => now()]);

    expect($profile->hasUnverifiedSeoPush())->toBeTrue();
});

it('resets product approvals when a style profile seo draft updates product seo fields', function (): void {
    $product = createWorkflowTestProduct([
        'seo_title' => null,
        'seo_description' => null,
        'approval_version' => 1,
    ]);

    $profile = StyleProfile::create([
        'product_id' => $product->id,
        'handle' => $product->handle,
        'sku' => $product->handle,
        'draft_seo_title' => null,
        'draft_seo_description' => null,
        'seo_sync_status' => 'draft',
    ]);

    $profile->update([
        'draft_seo_title' => 'Fresh SEO Title',
        'draft_seo_description' => 'Fresh SEO description.',
    ]);

    $product->refresh();

    expect($product->seo_title)->toBe('Fresh SEO Title');
    expect($product->seo_description)->toBe('Fresh SEO description.');
    expect($product->approval_version)->toBe(2);
});

it('mirrors sku linked seo drafts into the product when the style profile has no product id', function (): void {
    $product = createWorkflowTestProduct([
        'seo_title' => null,
        'seo_description' => null,
        'approval_version' => 1,
    ]);
    createWorkflowTestVariant($product, [
        'sku' => 'LAB0183TestStack',
    ]);

    $row = ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::SEO_TITLE => '',
            HeaderStore::SEO_DESCRIPTION => '',
        ],
    ]);

    $profile = StyleProfile::create([
        'product_id' => null,
        'handle' => null,
        'sku' => 'LAB0183TestStack',
        'draft_seo_title' => null,
        'draft_seo_description' => null,
        'seo_sync_status' => 'draft',
    ]);

    $profile->update([
        'draft_seo_title' => 'Pearls & Palms Bracelet | Freshwater Pearl Jewellery',
        'draft_seo_description' => 'The Pearls & Palms Bracelet combines freshwater pearls and delicate metallic beads for a polished everyday stack with tropical ease.',
    ]);

    $product->refresh();
    $row->refresh();
    $profile->refresh();

    expect($profile->product_id)->toBe($product->id)
        ->and($profile->handle)->toBe($product->handle)
        ->and($product->seo_title)->toBe('Pearls & Palms Bracelet | Freshwater Pearl Jewellery')
        ->and($product->seo_description)->toBe('The Pearls & Palms Bracelet combines freshwater pearls and delicate metallic beads for a polished everyday stack with tropical ease.')
        ->and($row->get(HeaderStore::SEO_TITLE))->toBe('Pearls & Palms Bracelet | Freshwater Pearl Jewellery')
        ->and($row->get(HeaderStore::SEO_DESCRIPTION))->toBe('The Pearls & Palms Bracelet combines freshwater pearls and delicate metallic beads for a polished everyday stack with tropical ease.');
});

it('can mirror an existing sku linked seo draft into the product without editing the seo row again', function (): void {
    $product = createWorkflowTestProduct([
        'seo_title' => null,
        'seo_description' => null,
        'approval_version' => 1,
    ]);
    createWorkflowTestVariant($product, [
        'sku' => 'LAB0183TestStack',
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => null,
        'shopify_id' => null,
        'sku' => 'LAB0183TestStack',
        'title' => 'Pearls & Palms Bracelet Test Stack',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $row = ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::SEO_TITLE => '',
            HeaderStore::SEO_DESCRIPTION => '',
        ],
    ]);

    $profile = StyleProfile::withoutEvents(fn (): StyleProfile => StyleProfile::create([
        'product_id' => null,
        'handle' => null,
        'sku' => 'LAB0183TestStack',
        'draft_seo_title' => 'Pearls & Palms Bracelet | Freshwater Pearl Jewellery',
        'draft_seo_description' => 'The Pearls & Palms Bracelet combines freshwater pearls and delicate metallic beads for a polished everyday stack with tropical ease.',
        'seo_sync_status' => 'draft',
    ]));

    expect(NewProductDraftResource::mirrorSeoDraftToProduct($draft))->toBeTrue();

    $product->refresh();
    $row->refresh();
    $profile->refresh();

    expect($profile->product_id)->toBe($product->id)
        ->and($product->seo_title)->toBe('Pearls & Palms Bracelet | Freshwater Pearl Jewellery')
        ->and($product->seo_description)->toBe('The Pearls & Palms Bracelet combines freshwater pearls and delicate metallic beads for a polished everyday stack with tropical ease.')
        ->and($row->get(HeaderStore::SEO_TITLE))->toBe('Pearls & Palms Bracelet | Freshwater Pearl Jewellery')
        ->and($row->get(HeaderStore::SEO_DESCRIPTION))->toBe('The Pearls & Palms Bracelet combines freshwater pearls and delicate metallic beads for a polished everyday stack with tropical ease.');
});

it('pushes changed draft fields into the linked product on save, including clears', function (): void {
    $product = createWorkflowTestProduct([
        'vendor' => 'Original Vendor',
        'title' => 'Original Title',
        'approval_version' => 1,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'vendor' => 'Original Vendor',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $draft->update([
        'vendor' => null,
    ]);

    $product->refresh();

    expect($product->vendor)->toBeNull();
    expect($product->title)->toBe('Original Title');
    expect($product->approval_version)->toBe(2);
});

it('pushes changed draft fields into an existing product by sku when the draft handle is blank', function (): void {
    $product = createWorkflowTestProduct([
        'handle' => 'the-riviera-escape-necklace-stack',
        'shopify_id' => null,
        'vendor' => 'Original Vendor',
        'published' => null,
        'approval_version' => 1,
    ]);

    $variant = createWorkflowTestVariant($product, [
        'sku' => 'EBB19',
        'price' => null,
        'barcode' => null,
    ]);

    $row = ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::JEWELRY_MATERIAL => '',
            HeaderStore::MATERIALS_AND_DIMENSIONS => '',
            HeaderStore::VARIANT_SKU => '',
            HeaderStore::VARIANT_PRICE => '',
            HeaderStore::VARIANT_BARCODE => '',
        ],
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => null,
        'shopify_id' => null,
        'sku' => 'EBB19',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $draft->update([
        'title' => 'The Riviera Escape Necklace Stack',
        'vendor' => 'Elevated Basics Bundles',
        'published' => true,
        'jewelry_material' => 'gold; silver',
        'materials_and_dimensions' => "Japanese Miyuki beads\nWax coated cord",
        'variant_price' => '1160.00',
        'material_cost' => '63.00',
    ]);

    $product->refresh();
    $variant->refresh();
    $row->refresh();

    expect($product->vendor)->toBe('Elevated Basics Bundles')
        ->and((bool) $product->published)->toBeTrue()
        ->and($product->approval_version)->toBeGreaterThan(1)
        ->and($variant->sku)->toBe('EBB19')
        ->and($variant->barcode)->toBe('EBB19')
        ->and($variant->price)->toBe('1160.00')
        ->and($row->get(HeaderStore::JEWELRY_MATERIAL))->toBe('gold; silver')
        ->and($row->get(HeaderStore::MATERIALS_AND_DIMENSIONS))->toBe("Japanese Miyuki beads\nWax coated cord")
        ->and($row->get(HeaderStore::VARIANT_SKU))->toBe('EBB19')
        ->and($row->get(HeaderStore::VARIANT_PRICE))->toBe('1160.00')
        ->and($row->get(HeaderStore::VARIANT_BARCODE))->toBe('EBB19');
});

it('creates a missing primary shopify row when mirroring draft fields by sku', function (): void {
    $product = createWorkflowTestProduct([
        'handle' => 'wanderlust-wine-necklace-stack',
        'shopify_id' => null,
        'approval_version' => 1,
    ]);

    createWorkflowTestVariant($product, [
        'sku' => 'EBBN17',
        'price' => null,
        'barcode' => null,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => null,
        'shopify_id' => null,
        'sku' => 'EBBN17',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $draft->update([
        'title' => 'Wanderlust & Wine Necklace Stack',
        'jewelry_material' => 'gold; silver',
        'materials_and_dimensions' => "Freshwater pearls\nStainless steel",
        'uvp_short_paragraph' => 'A layered necklace stack with luminous pearl details and everyday polish.',
        'variant_price' => '540.00',
        'variant_inventory_qty' => 13,
        'variant_weight' => '46.000',
        'variant_weight_unit' => 'g',
    ]);

    $row = ShopifyRow::query()
        ->where('import_id', $product->import_id)
        ->where('handle', $product->handle)
        ->where('row_type', 'product_primary')
        ->firstOrFail();

    expect($row->get(HeaderStore::VARIANT_SKU))->toBe('EBBN17')
        ->and($row->get(HeaderStore::VARIANT_BARCODE))->toBe('EBBN17')
        ->and($row->get(HeaderStore::VARIANT_PRICE))->toBe('540.00')
        ->and($row->get(HeaderStore::VARIANT_INVENTORY_QTY))->toBe('13')
        ->and($row->get(HeaderStore::VARIANT_GRAMS))->toBe('46.000')
        ->and($row->get(HeaderStore::VARIANT_WEIGHT_UNIT))->toBe('g')
        ->and($row->get(HeaderStore::JEWELRY_MATERIAL))->toBe('gold; silver')
        ->and($row->get(HeaderStore::MATERIALS_AND_DIMENSIONS))->toBe("Freshwater pearls\nStainless steel")
        ->and($row->get(HeaderStore::UVP_SHORT_PARAGRAPH))->toBe('A layered necklace stack with luminous pearl details and everyday polish.')
        ->and($row->get(HeaderStore::JEWELRY_TYPE))->toBe('handcrafted-jewellery')
        ->and($row->get(HeaderStore::TARGET_GENDER))->toBe('Unisex')
        ->and($row->get(HeaderStore::AGE_GROUP))->toBe('Universal')
        ->and($row->get(HeaderStore::GOOGLE_SHOPPING_AGE_GROUP))->toBe('adult');
});

it('creates a missing product variant from draft variant fields', function (): void {
    $product = createWorkflowTestProduct([
        'handle' => 'missing-variant-stack',
        'shopify_id' => null,
        'approval_version' => 1,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => null,
        'sku' => 'MISSING-VARIANT-001',
        'title' => 'Missing Variant Stack',
        'variant_price' => '540.00',
        'variant_compare_at_price' => '600.00',
        'variant_inventory_qty' => 13,
        'variant_weight' => '46.000',
        'variant_weight_unit' => 'g',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    app(NewProductDraftProductSync::class)->syncToExistingProduct(
        $draft,
        attributes: ['sku', 'variant_price', 'variant_compare_at_price', 'variant_inventory_qty', 'variant_weight', 'variant_weight_unit']
    );

    $variant = $product->variants()->firstOrFail();

    expect($variant->sync_state)->toBe(Variant::SYNC_STATE_LOCAL_NEW)
        ->and($variant->local_dirty)->toBeTrue()
        ->and($variant->inventory_local_dirty)->toBeTrue()
        ->and($variant->sku)->toBe('MISSING-VARIANT-001')
        ->and($variant->barcode)->toBe('MISSING-VARIANT-001')
        ->and($variant->price)->toBe('540.00')
        ->and($variant->compare_at_price)->toBe('600.00')
        ->and($variant->inventory_qty)->toBe(13)
        ->and($variant->weight)->toBe('46.000')
        ->and($variant->weight_unit)->toBe('g');
});

it('copies a draft image onto the linked product when the product has no images', function (): void {
    Storage::fake('public');
    Storage::disk('public')->put('new-product-images/draft-image.jpg', 'image-body');

    $product = createWorkflowTestProduct([
        'handle' => 'draft-image-stack',
        'shopify_id' => null,
        'approval_version' => 1,
    ]);
    createWorkflowTestVariant($product, ['sku' => 'DRAFT-IMAGE-001']);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => null,
        'sku' => 'DRAFT-IMAGE-001',
        'title' => 'Draft Image Stack',
        'image_path' => 'new-product-images/draft-image.jpg',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    app(NewProductDraftProductSync::class)->syncToExistingProduct(
        $draft,
        attributes: ['image_path']
    );

    $image = $product->images()->firstOrFail();

    expect($image->sync_state)->toBe(Image::SYNC_STATE_LOCAL_NEW)
        ->and($image->local_dirty)->toBeTrue()
        ->and($image->needs_shopify_image_sync)->toBeTrue()
        ->and($image->image_path)->toBe('new-product-images/draft-image.jpg')
        ->and($image->src)->toContain('new-product-images/draft-image.jpg')
        ->and($image->alt_text)->toBe('Draft Image Stack');
});

it('backfills blank product variant fields from existing draft values on any later draft save', function (): void {
    $product = createWorkflowTestProduct([
        'handle' => 'variant-backfill-stack',
        'shopify_id' => null,
        'approval_version' => 1,
    ]);

    $variant = createWorkflowTestVariant($product, [
        'sku' => null,
        'price' => null,
        'barcode' => null,
    ]);

    $row = ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::VARIANT_SKU => '',
            HeaderStore::VARIANT_PRICE => '',
            HeaderStore::VARIANT_BARCODE => '',
        ],
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => null,
        'sku' => 'EBBN17',
        'title' => 'Variant Backfill Stack',
        'variant_price' => '540.00',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $draft->update([
        'uvp_short_paragraph' => 'A later save should backfill the missing variant values.',
    ]);

    $variant->refresh();
    $row->refresh();

    expect($variant->sku)->toBe('EBBN17')
        ->and($variant->barcode)->toBe('EBBN17')
        ->and($variant->price)->toBe('540.00')
        ->and($row->get(HeaderStore::VARIANT_SKU))->toBe('EBBN17')
        ->and($row->get(HeaderStore::VARIANT_BARCODE))->toBe('EBBN17')
        ->and($row->get(HeaderStore::VARIANT_PRICE))->toBe('540.00');
});

it('keeps removed complementary products removed after draft sync and reseed', function (): void {
    $product = createWorkflowTestProduct([
        'approval_version' => 1,
    ]);

    $originalComplementary = implode('; ', [
        'gid://shopify/Product/2001',
        'gid://shopify/Product/2002',
        'gid://shopify/Product/2003',
        'gid://shopify/Product/2004',
    ]);
    $updatedComplementary = implode('; ', [
        'gid://shopify/Product/2001',
        'gid://shopify/Product/2002',
        'gid://shopify/Product/2003',
    ]);

    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::COMPLEMENTARY_PRODUCTS => $originalComplementary,
        ],
    ]);

    ShopifyMetafield::create([
        'import_id' => $product->import_id,
        'handle' => $product->handle,
        'namespace' => 'shopify--discovery--product_recommendation',
        'key' => 'complementary_products',
        'type' => 'list.product_reference',
        'value' => $originalComplementary,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'complementary_products' => $updatedComplementary,
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    app(NewProductDraftProductSync::class)->syncToExistingProduct(
        $draft,
        ensureApprovalReset: false,
        attributes: ['complementary_products']
    );

    $metafield = ShopifyMetafield::query()
        ->where('import_id', $product->import_id)
        ->where('handle', $product->handle)
        ->where('namespace', 'shopify--discovery--product_recommendation')
        ->where('key', 'complementary_products')
        ->firstOrFail();

    expect($metafield->value)->toBe($updatedComplementary);

    $row = ShopifyRow::query()
        ->where('import_id', $product->import_id)
        ->where('handle', $product->handle)
        ->where('row_type', 'product_primary')
        ->firstOrFail();

    $row->set(HeaderStore::COMPLEMENTARY_PRODUCTS, $originalComplementary);
    $row->save();

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);

    expect($seeded->complementary_products)->toBe($updatedComplementary);
});

it('backfills empty draft fields from shopify sync and records warnings for conflicting draft edits', function (): void {
    $product = createWorkflowTestProduct([
        'vendor' => 'Shopify Vendor',
        'type' => 'Bracelets',
        'approval_version' => 1,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => 'Draft Title',
        'vendor' => 'Draft Vendor',
        'type' => null,
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);
    $warnings = collect($seeded->shopifySyncWarnings())->keyBy('field');

    expect($seeded->vendor)->toBe('Draft Vendor');
    expect($seeded->type)->toBe('Bracelets');
    expect($warnings->keys()->all())->toContain('title', 'vendor', 'siblings_collection_name');
    expect($warnings->get('vendor')['draft_value'])->toBe('Draft Vendor');
    expect($warnings->get('vendor')['shopify_value'])->toBe('Shopify Vendor');
});

it('copies populated draft fields into blank product sources without creating conflicts', function (): void {
    $draftUvp = '<p>A clear promise from the draft.</p>';

    $product = createWorkflowTestProduct([
        'vendor' => null,
        'uvp_short_paragraph' => null,
        'approval_version' => 1,
    ]);

    $row = ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            // The row fallback is populated while the Product model column is blank.
            HeaderStore::UVP_SHORT_PARAGRAPH => $draftUvp,
            HeaderStore::PRODUCT_MATERIALS => '',
        ],
    ]);

    NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'vendor' => 'Draft Vendor',
        'uvp_short_paragraph' => $draftUvp,
        'product_materials' => 'Sterling silver; glass beads',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);

    expect($product->fresh()->vendor)->toBe('Draft Vendor')
        ->and($product->fresh()->uvp_short_paragraph)->toBe($draftUvp)
        ->and($row->fresh()->get(HeaderStore::UVP_SHORT_PARAGRAPH))->toBe($draftUvp)
        ->and($row->fresh()->get(HeaderStore::PRODUCT_MATERIALS))->toBe('Sterling silver; glass beads')
        ->and($seeded->shopifySyncWarnings())->toBe([]);
});

it('does not overwrite populated product sources with differing draft values', function (): void {
    $product = createWorkflowTestProduct([
        'vendor' => 'Shopify Vendor',
        'uvp_short_paragraph' => '<p>Shopify promise.</p>',
        'approval_version' => 1,
    ]);

    NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'vendor' => 'Draft Vendor',
        'uvp_short_paragraph' => '<p>Draft promise.</p>',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);
    $warningFields = collect($seeded->shopifySyncWarnings())->pluck('field')->all();

    expect($product->fresh()->vendor)->toBe('Shopify Vendor')
        ->and($product->fresh()->uvp_short_paragraph)->toBe('<p>Shopify promise.</p>')
        ->and($warningFields)->toContain('vendor')
        ->and($warningFields)->toContain('uvp_short_paragraph');
});

it('records warnings for conflicting draft variant defaults when seeding from the linked product', function (): void {
    $product = createWorkflowTestProduct();
    createWorkflowTestVariant($product, [
        'sku' => 'SHOPIFY-SKU',
        'price' => '200.00',
        'compare_at_price' => '250.00',
        'inventory_qty' => 8,
    ]);

    NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'sku' => 'DRAFT-SKU',
        'title' => $product->title,
        'variant_price' => '199.00',
        'variant_compare_at_price' => '249.00',
        'variant_inventory_qty' => 5,
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);
    $warningFields = collect($seeded->shopifySyncWarnings())->pluck('field')->all();

    expect($warningFields)->toContain('sku');
    expect($warningFields)->toContain('variant_price');
    expect($warningFields)->toContain('variant_compare_at_price');
    expect($warningFields)->toContain('variant_inventory_qty');
    expect($seeded->variant_price)->toBe('199.00');
});

it('does not record variant default warnings when only decimal formatting differs', function (): void {
    $product = createWorkflowTestProduct();
    createWorkflowTestVariant($product, [
        'price' => '200.00',
        'compare_at_price' => '250.00',
        'inventory_qty' => 8,
    ]);

    NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'variant_price' => '200',
        'variant_compare_at_price' => '250.0',
        'variant_inventory_qty' => '8',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);
    $warningFields = collect($seeded->shopifySyncWarnings())->pluck('field')->all();

    expect($warningFields)->not->toContain('variant_price');
    expect($warningFields)->not->toContain('variant_compare_at_price');
    expect($warningFields)->not->toContain('variant_inventory_qty');
});

it('does not treat blank or zero imported variant placeholders as new product draft conflicts', function (): void {
    $product = createWorkflowTestProduct();
    createWorkflowTestVariant($product, [
        'sku' => null,
        'price' => '0.00',
        'compare_at_price' => null,
        'inventory_tracked' => true,
        'inventory_qty' => null,
        'weight' => null,
        'weight_unit' => null,
    ]);

    NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'sku' => 'NEW-PRODUCT-SKU',
        'title' => $product->title,
        'variant_price' => '600.00',
        'variant_inventory_qty' => 15,
        'variant_weight' => '46.000',
        'variant_weight_unit' => 'g',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);
    $warningFields = collect($seeded->shopifySyncWarnings())->pluck('field')->all();

    expect($warningFields)
        ->not->toContain('sku')
        ->not->toContain('variant_price')
        ->not->toContain('variant_inventory_qty')
        ->not->toContain('variant_weight')
        ->not->toContain('variant_weight_unit');
});

it('treats non-draft shopify status as authoritative for the draft without a warning', function (): void {
    $product = createWorkflowTestProduct([
        'status' => 'active',
        'approval_version' => 1,
    ]);

    NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'status' => 'draft',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);

    expect($seeded->status)->toBe('active');
    expect(collect($seeded->shopifySyncWarnings())->pluck('field')->all())->not->toContain('status');
});

it('does not record sync warnings when published or status only differ by casing', function (): void {
    $product = createWorkflowTestProduct([
        'published' => 'false',
        'status' => 'ACTIVE',
        'approval_version' => 1,
    ]);

    NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'published' => 'FALSE',
        'status' => 'active',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);
    $warningFields = collect($seeded->shopifySyncWarnings())->pluck('field')->all();

    expect($seeded->published)->toBe('false')
        ->and($seeded->status)->toBe('active')
        ->and($warningFields)->not->toContain('published')
        ->and($warningFields)->not->toContain('status');
});

it('hides existing boolean casing sync warnings', function (): void {
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => 'boolean-warning-product',
        'shopify_id' => 'gid://shopify/Product/9001',
        'title' => 'Boolean Warning Product',
        'published' => 'FALSE',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'shopify_sync_warnings' => [[
            'field' => 'published',
            'label' => 'Published',
            'draft_value' => 'FALSE',
            'shopify_value' => 'false',
        ]],
    ]));

    expect($draft->shopifySyncWarnings())->toBe([])
        ->and($draft->shopifySyncWarningCount())->toBe(0);
});

it('does not flag a tag conflict when shopify returns the same tags in a different order', function (): void {
    $product = createWorkflowTestProduct([
        'tags' => 'all-products, all-products-collections, bundles, exclude-from-the-sale, new-arrivals, new-in, newbies, pata-pata-bracelet-stacks-new-in, pata-pata-bundles',
        'approval_version' => 1,
    ]);

    $draftTags = TagNormalizer::normalizeFromArray(array_reverse(TagNormalizer::parseTokens($product->fresh()->tags)));
    NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'tags' => $draftTags,
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);

    expect(TagNormalizer::normalizeForComparison($seeded->tags))
        ->toBe(TagNormalizer::normalizeForComparison($draftTags))
        ->and(collect($seeded->shopifySyncWarnings())->pluck('field')->all())->not->toContain('tags');
});

it('hides an already stored tag warning when only tag order differs', function (): void {
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => 'reordered-tag-warning',
        'title' => 'Reordered Tag Warning',
        'tags' => 'new-in, all-products, bundles',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'shopify_sync_warnings' => [[
            'field' => 'tags',
            'label' => 'Tags',
            'draft_value' => 'new-in, all-products, bundles',
            'shopify_value' => 'all-products, bundles, new-in',
        ]],
    ]));

    expect($draft->shopifySyncWarnings())->toBe([])
        ->and($draft->shopifySyncWarningCount())->toBe(0);
});

it('does not flag uvp short paragraph conflicts when only rich text formatting and punctuation differ', function (): void {
    $product = createWorkflowTestProduct([
        'uvp_short_paragraph' => '<p><strong>A Night in Barcelona</strong> is vibrant playful sophistication. For women who embody <strong>passion</strong>, <strong>confidence</strong>, and radiant <strong>allure</strong>.</p>',
        'approval_version' => 1,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'uvp_short_paragraph' => '<p><strong>A Night in Barcelona</strong> is vibrant playful sophistication. For women who embody <strong>passion</strong>/<strong>confidence</strong>, and radiant <strong>allure</strong>. </p>',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);

    expect($seeded->uvp_short_paragraph)->toBe($draft->uvp_short_paragraph);
    expect($seeded->shopifySyncWarnings())->toBe([]);
    expect($seeded->shopifySyncWarningCount())->toBe(0);
});

it('does not flag uvp short paragraph conflicts when equivalent html differs only by spacing and line breaks', function (): void {
    $product = createWorkflowTestProduct([
        'uvp_short_paragraph' => '<p>The Emberwing Bracelet is radiant freedom and endless elegance. For women who embody <strong>grace</strong>, <strong>light</strong>, <strong>power</strong>.</p>',
        'approval_version' => 1,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'uvp_short_paragraph' => "<p>\n  The Emberwing Bracelet is radiant freedom and endless elegance.\n  For women who embody <strong>grace</strong>, <strong>light</strong>, <strong>power</strong>.\n</p>",
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);

    expect($seeded->uvp_short_paragraph)->toBe($draft->uvp_short_paragraph);
    expect($seeded->shopifySyncWarnings())->toBe([]);
    expect($seeded->shopifySyncWarningCount())->toBe(0);
});

it('does not flag complementary product warnings when the draft contains the shopify refs plus local backups', function (): void {
    $product = createWorkflowTestProduct([
        'approval_version' => 1,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'complementary_products' => implode('; ', [
            'gid://shopify/Product/8516761714824',
            'gid://shopify/Product/8516761518216',
            'gid://shopify/Product/8516761780360',
            'gid://shopify/Product/8835930783880',
        ]),
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::COMPLEMENTARY_PRODUCTS => implode('; ', [
                'gid://shopify/Product/8516761518216',
                'gid://shopify/Product/8516761780360',
                'gid://shopify/Product/8516761714824',
            ]),
        ],
    ]);

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);

    expect($seeded->complementary_products)->toBe($draft->complementary_products);
    expect(collect($seeded->shopifySyncWarnings())->pluck('field')->all())->not->toContain('complementary_products');
});

it('uses the imported complementary metafield before the row so local 4-vs-shopify-3 does not warn', function (): void {
    $product = createWorkflowTestProduct([
        'approval_version' => 1,
    ]);

    Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/8745850798216',
        'handle' => 'comp-a',
        'title' => 'Comp A',
        'status' => 'active',
        'approval_version' => 1,
    ]);
    Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/8816597336200',
        'handle' => 'comp-b',
        'title' => 'Comp B',
        'status' => 'active',
        'approval_version' => 1,
    ]);
    Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/8816597467272',
        'handle' => 'comp-c',
        'title' => 'Comp C',
        'status' => 'active',
        'approval_version' => 1,
    ]);
    Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/8745860989064',
        'handle' => 'comp-d',
        'title' => 'Comp D',
        'status' => 'active',
        'approval_version' => 1,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'complementary_products' => implode('; ', [
            'gid://shopify/Product/8745850798216',
            'gid://shopify/Product/8816597336200',
            'gid://shopify/Product/8816597467272',
            'gid://shopify/Product/8745860989064',
        ]),
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::COMPLEMENTARY_PRODUCTS => implode('; ', [
                'gid://shopify/Product/8745850798216',
                'gid://shopify/Product/8816597336200',
                'gid://shopify/Product/8816597467272',
                'gid://shopify/Product/8745860989064',
            ]),
        ],
    ]);

    ShopifyMetafield::create([
        'import_id' => $product->import_id,
        'handle' => $product->handle,
        'namespace' => 'shopify--discovery--product_recommendation',
        'key' => 'complementary_products',
        'type' => 'list.product_reference',
        'value' => implode('; ', [
            'gid://shopify/Product/8745850798216',
            'gid://shopify/Product/8816597336200',
            'gid://shopify/Product/8816597467272',
        ]),
    ]);

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);

    expect($seeded->complementary_products)->toBe($draft->complementary_products);
    expect(collect($seeded->shopifySyncWarnings())->pluck('field')->all())->not->toContain('complementary_products');
});

it('ignores imported shopify complementary refs beyond the first three when checking draft conflicts', function (): void {
    $product = createWorkflowTestProduct([
        'approval_version' => 1,
    ]);

    Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/9745850798216',
        'handle' => 'shopify-first-a',
        'title' => 'Shopify First A',
        'status' => 'active',
        'approval_version' => 1,
    ]);
    Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/9816597336200',
        'handle' => 'shopify-first-b',
        'title' => 'Shopify First B',
        'status' => 'active',
        'approval_version' => 1,
    ]);
    Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/9816597467272',
        'handle' => 'shopify-first-c',
        'title' => 'Shopify First C',
        'status' => 'active',
        'approval_version' => 1,
    ]);
    Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/9745860989064',
        'handle' => 'shopify-extra-d',
        'title' => 'Shopify Extra D',
        'status' => 'active',
        'approval_version' => 1,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'complementary_products' => implode('; ', [
            'gid://shopify/Product/9745850798216',
            'gid://shopify/Product/9816597336200',
            'gid://shopify/Product/9816597467272',
        ]),
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    ShopifyMetafield::create([
        'import_id' => $product->import_id,
        'handle' => $product->handle,
        'namespace' => 'shopify--discovery--product_recommendation',
        'key' => 'complementary_products',
        'type' => 'list.product_reference',
        'value' => implode('; ', [
            'gid://shopify/Product/9745850798216',
            'gid://shopify/Product/9816597336200',
            'gid://shopify/Product/9816597467272',
            'gid://shopify/Product/9745860989064',
        ]),
    ]);

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);

    expect($seeded->complementary_products)->toBe($draft->complementary_products);
    expect(collect($seeded->shopifySyncWarnings())->pluck('field')->all())->not->toContain('complementary_products');
});

it('flags complementary product warnings when any compared complementary product is no longer active', function (): void {
    $product = createWorkflowTestProduct([
        'approval_version' => 1,
    ]);

    Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/9745850798216',
        'handle' => 'inactive-comp-a',
        'title' => 'Inactive Comp A',
        'status' => 'active',
        'approval_version' => 1,
    ]);
    Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/9816597336200',
        'handle' => 'inactive-comp-b',
        'title' => 'Inactive Comp B',
        'status' => 'draft',
        'approval_version' => 1,
    ]);
    Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/9816597467272',
        'handle' => 'inactive-comp-c',
        'title' => 'Inactive Comp C',
        'status' => 'active',
        'approval_version' => 1,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'complementary_products' => implode('; ', [
            'gid://shopify/Product/9745850798216',
            'gid://shopify/Product/9816597336200',
            'gid://shopify/Product/9816597467272',
        ]),
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    ShopifyMetafield::create([
        'import_id' => $product->import_id,
        'handle' => $product->handle,
        'namespace' => 'shopify--discovery--product_recommendation',
        'key' => 'complementary_products',
        'type' => 'list.product_reference',
        'value' => implode('; ', [
            'gid://shopify/Product/9745850798216',
            'gid://shopify/Product/9816597336200',
            'gid://shopify/Product/9816597467272',
        ]),
    ]);

    $seeded = app(NewProductDraftSeeder::class)->upsertFromProduct($product);

    expect(collect($seeded->shopifySyncWarnings())->pluck('field')->all())->toContain('complementary_products');
    expect($draft->refresh()->shopifySyncWarnings()[0]['field'])->toBe('complementary_products');
    expect($draft->refresh()->shopifySyncWarnings()[0]['draft_value'])->toContain('Inactive Comp A');
    expect($draft->refresh()->shopifySyncWarnings()[0]['draft_value'])->toContain('Inactive Comp B');
    expect($draft->refresh()->shopifySyncWarnings()[0]['shopify_value'])->toContain('Inactive Comp B');
    expect($draft->refresh()->shopifySyncWarnings()[0]['draft_value'])->not->toContain('gid://shopify/Product/');
});

it('allows resolving shopify warnings one field at a time with different decisions', function (): void {
    $product = createWorkflowTestProduct([
        'vendor' => 'Shopify Vendor',
        'type' => 'Bracelets',
        'approval_version' => 1,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'vendor' => 'Draft Vendor',
        'type' => 'Draft Type',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'shopify_sync_warnings' => [
            [
                'field' => 'vendor',
                'label' => 'Vendor',
                'draft_value' => 'Draft Vendor',
                'shopify_value' => 'Shopify Vendor',
            ],
            [
                'field' => 'type',
                'label' => 'Type',
                'draft_value' => 'Draft Type',
                'shopify_value' => 'Bracelets',
            ],
        ],
    ]));

    $keepResult = NewProductDraftResource::resolveSingleShopifyWarning($draft->fresh(), 'vendor', 'draft');

    $draft->refresh();
    $product->refresh();

    expect($keepResult['resolved'])->toBeTrue();
    expect($keepResult['synced'])->toBeTrue();
    expect($draft->vendor)->toBe('Draft Vendor');
    expect($product->vendor)->toBe('Draft Vendor');
    expect($draft->shopifySyncWarningCount())->toBe(1);
    expect($draft->shopifySyncWarnings()[0]['field'])->toBe('type');

    $shopifyResult = NewProductDraftResource::resolveSingleShopifyWarning($draft->fresh(), 'type', 'shopify');

    $draft->refresh();

    expect($shopifyResult['resolved'])->toBeTrue();
    expect($shopifyResult['synced'])->toBeFalse();
    expect($draft->type)->toBe('Bracelets');
    expect($draft->shopifySyncWarningCount())->toBe(0);
});

it('stores is on sale shopify warning values as booleans when applying shopify values', function (): void {
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => 'sale-warning-product',
        'shopify_id' => 'gid://shopify/Product/9201',
        'title' => 'Sale Warning Product',
        'is_on_sale' => false,
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'shopify_sync_warnings' => [[
            'field' => 'is_on_sale',
            'label' => 'Is on sale',
            'draft_value' => 'false',
            'shopify_value' => 'true',
        ]],
    ]));

    $result = NewProductDraftResource::resolveSingleShopifyWarning($draft->fresh(), 'is_on_sale', 'shopify');

    $draft->refresh();

    expect($result['resolved'])->toBeTrue();
    expect($draft->is_on_sale)->toBeTrue();
    expect((int) $draft->getRawOriginal('is_on_sale'))->toBe(1);
    expect($draft->shopifySyncWarningCount())->toBe(0);
});

it('does not treat the string false as an on sale draft value', function (): void {
    $draft = NewProductDraft::create([
        'handle' => 'string-false-sale-product',
        'title' => 'String False Sale Product',
        'is_on_sale' => 'false',
        'tags' => 'bracelets',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'approval_version' => 1,
    ]);

    $tags = TagNormalizer::parseTokens((string) $draft->tags);

    expect($draft->is_on_sale)->toBeFalse();
    expect((int) $draft->getRawOriginal('is_on_sale'))->toBe(0);
    expect($tags)->toContain('exclude-from-the-sale');
    expect($tags)->not->toContain('sale');
});

it('filters on sale drafts by the sale tag', function (): void {
    $directSaleDraft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::query()->create([
        'handle' => 'direct-sale-draft',
        'title' => 'Direct Sale Draft',
        'tags' => 'bracelets, sale',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'approval_version' => 1,
    ]));

    NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::query()->create([
        'handle' => 'not-sale-token-draft',
        'title' => 'Not Sale Token Draft',
        'tags' => 'bracelets, not-sale',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'approval_version' => 1,
    ]));

    $linkedProduct = createWorkflowTestProduct([
        'handle' => 'linked-product-sale-draft',
        'title' => 'Linked Product Sale Draft',
        'tags' => 'necklaces, sale',
    ]);

    $linkedSaleDraft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::query()->create([
        'handle' => $linkedProduct->handle,
        'title' => $linkedProduct->title,
        'tags' => 'necklaces',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'approval_version' => 1,
    ]));

    $handles = NewProductDraftResource::applyOnSaleTagFilter(NewProductDraft::query())
        ->pluck('handle')
        ->all();

    expect($handles)->toContain($directSaleDraft->handle, $linkedSaleDraft->handle)
        ->and($handles)->not->toContain('not-sale-token-draft');
});

it('adds sale by type and collection tags to on sale drafts', function (): void {
    $draft = NewProductDraft::create([
        'handle' => 'untamed-charm-sale-draft',
        'title' => 'Untamed Charm Sale Draft',
        'type' => 'Charms',
        'is_on_sale' => true,
        'tags' => 'charms, untamed',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'approval_version' => 1,
    ]);

    $tags = TagNormalizer::parseTokens((string) $draft->tags);

    expect($tags)->toContain('sale');
    expect($tags)->toContain('charms-sale');
    expect($tags)->toContain('untamed-sale');
    expect($tags)->not->toContain('exclude-from-the-sale');
});

it('keeps sibling option name exactly in sync with the draft title', function (): void {
    $draft = NewProductDraft::create([
        'handle' => 'workflow-test-product',
        'title' => 'Initial Draft Title',
        'siblings_collection_name' => 'Different Value',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'approval_version' => 1,
    ]);

    expect($draft->siblings_collection_name)->toBe('Initial Draft Title');

    $draft->update([
        'title' => 'Updated Draft Title',
        'siblings_collection_name' => 'Another Different Value',
    ]);

    expect($draft->fresh()->siblings_collection_name)->toBe('Updated Draft Title');
});

it('syncs sibling option name to the title when pushing a draft into the linked product row', function (): void {
    $product = createWorkflowTestProduct([
        'title' => 'Original Product Title',
        'approval_version' => 1,
    ]);

    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::SIBLINGS_COLLECTION_NAME => 'Old Sibling Option Name',
        ],
    ]);

    $draft = NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => 'Synced Draft Title',
        'siblings_collection_name' => 'Should Be Ignored',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'approval_version' => 1,
    ]);

    app(NewProductDraftProductSync::class)->syncToExistingProduct(
        $draft,
        ensureApprovalReset: false,
        attributes: ['title']
    );

    $row = ShopifyRow::query()
        ->where('import_id', $product->import_id)
        ->where('handle', $product->handle)
        ->where('row_type', 'product_primary')
        ->firstOrFail();

    expect($row->get(HeaderStore::SIBLINGS_COLLECTION_NAME))->toBe('Synced Draft Title');
});

it('writes a blank sibling collection value for an explicit no sibling collection choice', function (): void {
    $product = createWorkflowTestProduct();

    $row = ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::SIBLING_COLLECTION => 'gid://shopify/Collection/9999',
        ],
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'sibling_collection' => NewProductDraft::NO_SIBLING_COLLECTION,
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    app(NewProductDraftProductSync::class)->syncToExistingProduct(
        $draft,
        ensureApprovalReset: false,
        attributes: ['sibling_collection']
    );

    expect($row->fresh()->get(HeaderStore::SIBLING_COLLECTION))->toBe('');
});

it('syncs only the first three complementary products to Shopify while keeping extra local selections', function (): void {
    $product = createWorkflowTestProduct([
        'shopify_id' => 'gid://shopify/Product/1001',
        'approval_version' => 1,
    ]);

    approveWorkflowTestProduct($product);

    $selectedComplementary = [
        'gid://shopify/Product/2001',
        'gid://shopify/Product/2002',
        'gid://shopify/Product/2003',
        'gid://shopify/Product/2004',
        'gid://shopify/Product/2005',
    ];

    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::COMPLEMENTARY_PRODUCTS => implode('; ', $selectedComplementary),
        ],
    ]);

    foreach (array_slice($selectedComplementary, 0, 3) as $index => $gid) {
        $related = Product::withoutEvents(fn (): Product => Product::create([
            'import_id' => $product->import_id,
            'shopify_id' => $gid,
            'handle' => 'comp-'.$index,
            'title' => 'Comp '.$index,
            'status' => 'active',
            'approval_version' => 1,
        ]));
        Variant::withoutEvents(fn (): Variant => Variant::create([
            'product_id' => $related->id,
            'sku' => 'COMP-'.$index,
            'inventory_tracked' => false,
            'sync_state' => Variant::SYNC_STATE_SYNCED,
            'position' => 1,
        ]));
    }

    ShopifyMetafield::create([
        'import_id' => $product->import_id,
        'handle' => '',
        'namespace' => 'shopify--discovery--product_recommendation',
        'key' => 'complementary_products',
        'type' => 'list.product_reference',
        'value' => '',
    ]);

    $capturedMetafields = null;

    fakeWorkflowShopifyGraphql(function (string $query, array $variables = []) use (&$capturedMetafields): array {
        if (str_contains($query, 'query ProductByIdDetails')) {
            return [
                'product' => [
                    'id' => 'gid://shopify/Product/1001',
                    'options' => [],
                    'category' => [
                        'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
                        'name' => 'Jewelry',
                    ],
                    'productCategory' => [
                        'productTaxonomyNode' => [
                            'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
                            'fullName' => 'Apparel & Accessories > Jewelry',
                        ],
                    ],
                    'variants' => ['nodes' => []],
                    'media' => ['nodes' => []],
                ],
            ];
        }

        if (str_contains($query, 'query ProductByIdMetafields')) {
            return [
                'product' => [
                    'metafields' => [
                        'nodes' => [],
                    ],
                ],
            ];
        }

        if (str_contains($query, 'mutation MetafieldsSet')) {
            $capturedMetafields = $variables['metafields'] ?? null;

            return [
                'metafieldsSet' => [
                    'metafields' => [['id' => 'gid://shopify/Metafield/1']],
                    'userErrors' => [],
                ],
            ];
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in test.');
    });

    $result = app(ProductShopifyUpdater::class)->updateApprovedProducts(
        collect([$product]),
        [ProductShopifyUpdater::SYNC_SCOPE_METAFIELDS],
        [ProductShopifyUpdater::CORE_FIELD_COMPLEMENTARY_PRODUCTS]
    );

    expect($result['updated'])->toBe(1);
    expect($result['failed'])->toBe(0);
    expect($capturedMetafields)->toHaveCount(1);
    expect($capturedMetafields[0]['namespace'])->toBe('shopify--discovery--product_recommendation');
    expect($capturedMetafields[0]['key'])->toBe('complementary_products');
    expect(json_decode($capturedMetafields[0]['value'], true))->toBe(array_slice($selectedComplementary, 0, 3));

    $row = ShopifyRow::query()
        ->where('import_id', $product->import_id)
        ->where('handle', $product->handle)
        ->where('row_type', 'product_primary')
        ->firstOrFail();

    expect($row->get(HeaderStore::COMPLEMENTARY_PRODUCTS))->toBe(implode('; ', $selectedComplementary));
});

it('sends the draft stack components when that metafield is included in an approval sync', function (): void {
    $product = createWorkflowTestProduct([
        'shopify_id' => 'gid://shopify/Product/1601',
        'handle' => 'stack-component-sync',
        'approval_version' => 1,
    ]);
    approveWorkflowTestProduct($product);

    $first = Product::withoutEvents(fn (): Product => Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/1602',
        'handle' => 'stack-component-a',
        'title' => 'Component A',
        'status' => 'active',
        'approval_version' => 1,
    ]));
    $second = Product::withoutEvents(fn (): Product => Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Product/1603',
        'handle' => 'stack-component-b',
        'title' => 'Component B',
        'status' => 'active',
        'approval_version' => 1,
    ]));
    $unlinked = Product::withoutEvents(fn (): Product => Product::create([
        'import_id' => $product->import_id,
        'shopify_id' => null,
        'handle' => 'stack-component-missing',
        'title' => 'Component Missing',
        'status' => 'active',
        'approval_version' => 1,
    ]));

    NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'tags' => 'bundles',
        'bundle_product_ids' => [$second->id, $unlinked->id, $first->id],
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::STACK_COMPONENTS => '["gid://shopify/Product/9999"]',
        ],
    ]);

    $capturedMetafields = null;
    fakeWorkflowShopifyGraphql(function (string $query, array $variables = []) use (&$capturedMetafields): array {
        if (str_contains($query, 'query ProductByIdDetails')) {
            return [
                'product' => [
                    'id' => 'gid://shopify/Product/1601',
                    'options' => [],
                    'category' => null,
                    'productCategory' => null,
                    'variants' => ['nodes' => []],
                    'media' => ['nodes' => []],
                ],
            ];
        }
        if (str_contains($query, 'query ProductByIdMetafields')) {
            return ['product' => ['metafields' => ['nodes' => []]]];
        }
        if (str_contains($query, 'mutation MetafieldsSet')) {
            $capturedMetafields = $variables['metafields'] ?? null;

            return [
                'metafieldsSet' => [
                    'metafields' => [['id' => 'gid://shopify/Metafield/1601']],
                    'userErrors' => [],
                ],
            ];
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in stack component sync test.');
    });

    $result = app(ProductShopifyUpdater::class)->updateApprovedProducts(
        collect([$product]),
        [ProductShopifyUpdater::SYNC_SCOPE_METAFIELDS],
        [ProductShopifyUpdater::CORE_FIELD_STACK_COMPONENTS]
    );

    expect(ProductShopifyUpdater::metafieldFieldLabels())
        ->toHaveKey(ProductShopifyUpdater::CORE_FIELD_STACK_COMPONENTS)
        ->and($result['updated'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($capturedMetafields)->toHaveCount(1)
        ->and($capturedMetafields[0]['namespace'])->toBe('custom')
        ->and($capturedMetafields[0]['key'])->toBe('stack_components')
        ->and($capturedMetafields[0]['type'])->toBe('list.product_reference')
        ->and(json_decode($capturedMetafields[0]['value'], true))->toBe([
            'gid://shopify/Product/1603',
            'gid://shopify/Product/1602',
        ]);
});

it('includes the draft-owned stiletto metafields in an automatic full sync for a fully approved product', function (): void {
    $product = createWorkflowTestProduct([
        'shopify_id' => 'gid://shopify/Product/1051',
        'title' => 'Published Product Title',
        'uvp_short_paragraph' => '<p>A clear product promise.</p>',
        'approval_version' => 1,
    ]);

    approveWorkflowTestProduct($product);

    ShopifyCollection::create([
        'import_id' => $product->import_id,
        'shopify_id' => 'gid://shopify/Collection/2051',
        'title' => 'Matching Sibling Collection',
        'handle' => 'matching-sibling-collection',
    ]);

    ShopifyMetafield::create([
        'import_id' => $product->import_id,
        'handle' => $product->handle,
        'namespace' => 'stiletto',
        'key' => 'sibling_collection',
        'type' => 'collection_reference',
        'value' => '',
    ]);

    NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => 'Published Product Title',
        'sibling_collection' => 'Matching Sibling Collection',
        'bead_colour_finish' => 'pearlised',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::UVP_SHORT_PARAGRAPH => '<p>Stale UVP.</p>',
            HeaderStore::SIBLINGS_COLLECTION_NAME => 'Stale Sibling Option Name',
            HeaderStore::SIBLING_COLLECTION => '',
            HeaderStore::BEAD_COLOUR_FINISH => '',
            HeaderStore::SIBLINGS => 'gid://shopify/Product/9999',
        ],
    ]);

    $capturedMetafields = [];

    fakeWorkflowShopifyGraphql(function (string $query, array $variables = []) use (&$capturedMetafields): array {
        if (str_contains($query, 'mutation ProductUpdate')) {
            return [
                'productUpdate' => [
                    'product' => ['id' => 'gid://shopify/Product/1051', 'handle' => 'workflow-test-product'],
                    'userErrors' => [],
                ],
            ];
        }

        if (str_contains($query, 'query ProductByIdDetails')) {
            return [
                'product' => [
                    'id' => 'gid://shopify/Product/1051',
                    'options' => [],
                    'category' => null,
                    'productCategory' => null,
                    'variants' => ['nodes' => []],
                    'media' => ['nodes' => []],
                    'images' => ['nodes' => []],
                ],
            ];
        }

        if (str_contains($query, 'query ProductByHandleDetails')) {
            return [
                'productByHandle' => [
                    'id' => 'gid://shopify/Product/1051',
                    'options' => [],
                    'category' => null,
                    'productCategory' => null,
                    'variants' => ['nodes' => []],
                    'media' => ['nodes' => []],
                    'images' => ['nodes' => []],
                ],
            ];
        }

        if (str_contains($query, 'query ProductByIdMetafields')) {
            return ['product' => ['metafields' => ['nodes' => []]]];
        }

        if (str_contains($query, 'mutation MetafieldsSet')) {
            $capturedMetafields = $variables['metafields'] ?? [];

            return [
                'metafieldsSet' => [
                    'metafields' => [['id' => 'gid://shopify/Metafield/1051']],
                    'userErrors' => [],
                ],
            ];
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in full UVP sync test.');
    });

    $result = app(ProductShopifyUpdater::class)->updateApprovedProducts(collect([$product]));

    $uvp = collect($capturedMetafields)->firstWhere('key', 'uvp_short_paragraph');
    $siblingOptionName = collect($capturedMetafields)->firstWhere('key', 'sibling_option_name');
    $siblingCollection = collect($capturedMetafields)->firstWhere('key', 'sibling_collection');
    $beadColourFinish = collect($capturedMetafields)->firstWhere('key', 'bead_colour_finish');

    expect($result['updated'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and(ProductShopifyUpdater::defaultCoreFields())->toContain(ProductShopifyUpdater::CORE_FIELD_UVP_SHORT_PARAGRAPH)
        ->and(ProductShopifyUpdater::defaultCoreFields())->toContain(ProductShopifyUpdater::CORE_FIELD_SIBLING_OPTION_NAME)
        ->and(ProductShopifyUpdater::defaultCoreFields())->toContain(ProductShopifyUpdater::CORE_FIELD_SIBLING_COLLECTION)
        ->and(ProductShopifyUpdater::defaultCoreFields())->toContain(ProductShopifyUpdater::CORE_FIELD_BEAD_COLOUR_FINISH)
        ->and($uvp)->not->toBeNull()
        ->and($uvp['namespace'])->toBe('custom')
        ->and($siblingOptionName)->not->toBeNull()
        ->and($siblingOptionName['namespace'])->toBe('stiletto')
        ->and($siblingOptionName['value'])->toBe('Published Product Title')
        ->and($siblingCollection)->not->toBeNull()
        ->and($siblingCollection['namespace'])->toBe('stiletto')
        ->and($siblingCollection['value'])->toBe('gid://shopify/Collection/2051')
        ->and($beadColourFinish)->not->toBeNull()
        ->and($beadColourFinish['namespace'])->toBe('stiletto')
        ->and($beadColourFinish['value'])->toBe('pearlised')
        ->and(collect($capturedMetafields)->pluck('key')->all())->not->toContain('related_products')
        ->and($uvp['value'])->toBe(json_encode(['type' => 'root', 'children' => [[
            'type' => 'paragraph',
            'children' => [['type' => 'text', 'value' => 'A clear product promise.']],
        ]]], JSON_UNESCAPED_SLASHES));
});

it('prefers linked draft complementary products over stale row data during approved shopify sync', function (): void {
    $product = createWorkflowTestProduct([
        'shopify_id' => 'gid://shopify/Product/1101',
        'approval_version' => 1,
    ]);

    approveWorkflowTestProduct($product);

    foreach (['4001', '4002', '4003'] as $index => $id) {
        $related = Product::withoutEvents(fn (): Product => Product::create([
            'import_id' => $product->import_id,
            'shopify_id' => 'gid://shopify/Product/'.$id,
            'handle' => 'draft-comp-'.$index,
            'title' => 'Draft Comp '.$index,
            'status' => 'active',
            'approval_version' => 1,
        ]));
        Variant::withoutEvents(fn (): Variant => Variant::create([
            'product_id' => $related->id,
            'sku' => 'DRAFT-COMP-'.$index,
            'inventory_tracked' => false,
            'sync_state' => Variant::SYNC_STATE_SYNCED,
            'position' => 1,
        ]));
    }

    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::COMPLEMENTARY_PRODUCTS => implode('; ', [
                'gid://shopify/Product/3001',
                'gid://shopify/Product/3002',
                'gid://shopify/Product/3003',
            ]),
        ],
    ]);

    NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'complementary_products' => implode('; ', [
            'gid://shopify/Product/4001',
            'gid://shopify/Product/4002',
            'gid://shopify/Product/4003',
            'gid://shopify/Product/4004',
        ]),
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    ShopifyMetafield::create([
        'import_id' => $product->import_id,
        'handle' => '',
        'namespace' => 'shopify--discovery--product_recommendation',
        'key' => 'complementary_products',
        'type' => 'list.product_reference',
        'value' => '',
    ]);

    $capturedMetafields = null;

    fakeWorkflowShopifyGraphql(function (string $query, array $variables = []) use (&$capturedMetafields): array {
        if (str_contains($query, 'query ProductByIdDetails')) {
            return [
                'product' => [
                    'id' => 'gid://shopify/Product/1101',
                    'options' => [],
                    'category' => [
                        'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
                        'name' => 'Jewelry',
                    ],
                    'productCategory' => [
                        'productTaxonomyNode' => [
                            'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
                            'fullName' => 'Apparel & Accessories > Jewelry',
                        ],
                    ],
                    'variants' => ['nodes' => []],
                    'media' => ['nodes' => []],
                ],
            ];
        }

        if (str_contains($query, 'query ProductByIdMetafields')) {
            return [
                'product' => [
                    'metafields' => [
                        'nodes' => [],
                    ],
                ],
            ];
        }

        if (str_contains($query, 'mutation MetafieldsSet')) {
            $capturedMetafields = $variables['metafields'] ?? null;

            return [
                'metafieldsSet' => [
                    'metafields' => [['id' => 'gid://shopify/Metafield/1']],
                    'userErrors' => [],
                ],
            ];
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in test.');
    });

    $result = app(ProductShopifyUpdater::class)->updateApprovedProducts(
        collect([$product]),
        [ProductShopifyUpdater::SYNC_SCOPE_METAFIELDS],
        [ProductShopifyUpdater::CORE_FIELD_COMPLEMENTARY_PRODUCTS]
    );

    expect($result['updated'])->toBe(1);
    expect($result['failed'])->toBe(0);
    expect(json_decode($capturedMetafields[0]['value'], true))->toBe([
        'gid://shopify/Product/4001',
        'gid://shopify/Product/4002',
        'gid://shopify/Product/4003',
    ]);
});

it('does not send archived product status to shopify during sync', function (): void {
    $product = createWorkflowTestProduct([
        'shopify_id' => 'gid://shopify/Product/1201',
        'status' => 'archived',
        'approval_version' => 1,
    ]);

    approveWorkflowTestProduct($product);

    fakeWorkflowShopifyGraphql(function (string $query): array {
        if (str_contains($query, 'mutation ProductUpdate')) {
            throw new RuntimeException('Archived status should not trigger a Shopify product status update.');
        }

        if (str_contains($query, 'query ProductByIdDetails')) {
            return [
                'product' => [
                    'id' => 'gid://shopify/Product/1201',
                    'options' => [],
                    'category' => [
                        'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
                        'name' => 'Jewelry',
                    ],
                    'productCategory' => [
                        'productTaxonomyNode' => [
                            'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
                            'fullName' => 'Apparel & Accessories > Jewelry',
                        ],
                    ],
                    'variants' => ['nodes' => []],
                    'media' => ['nodes' => []],
                    'images' => ['nodes' => []],
                ],
            ];
        }

        if (str_contains($query, 'query ProductByIdMetafields')) {
            return [
                'product' => [
                    'metafields' => [
                        'nodes' => [],
                    ],
                ],
            ];
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in archived status sync test.');
    });

    $result = app(ProductShopifyUpdater::class)->updateApprovedProducts(
        collect([$product]),
        [ProductShopifyUpdater::SYNC_SCOPE_PRODUCT],
        [ProductShopifyUpdater::CORE_FIELD_STATUS]
    );

    expect($result['updated'])->toBe(1);
    expect($result['failed'])->toBe(0);
});

it('reuses the existing Shopify media when only an image filename changes', function (): void {
    Storage::fake('public');
    Storage::disk('public')->put('product-images/test/rename-only.png', 'rename-only-image');

    $product = createWorkflowTestProduct([
        'shopify_id' => 'gid://shopify/Product/1001',
        'approval_version' => 1,
    ]);

    approveWorkflowTestProduct($product);

    $image = Image::withoutEvents(fn () => Image::create([
        'product_id' => $product->id,
        'shopify_id' => 'gid://shopify/MediaImage/9001',
        'sync_state' => Image::SYNC_STATE_LOCAL_UPDATED,
        'local_dirty' => true,
        'src' => 'https://cdn.shopify.com/s/files/1/test/existing-image.png',
        'image_path' => 'product-images/test/rename-only.png',
        'backup_status' => Image::BACKUP_STATUS_PENDING,
        'position' => 1,
        'approved_filename' => 'renamed-product-01.png',
        'last_shopify_synced_filename' => 'old-product-01.png',
        'needs_shopify_image_sync' => false,
    ]));

    $createMediaCalls = 0;

    fakeWorkflowShopifyGraphql(function (string $query) use (&$createMediaCalls): array {
        if (str_contains($query, 'query ProductByIdDetails')) {
            return [
                'product' => [
                    'id' => 'gid://shopify/Product/1001',
                    'options' => [],
                    'category' => [
                        'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
                        'name' => 'Jewelry',
                    ],
                    'productCategory' => [
                        'productTaxonomyNode' => [
                            'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
                            'fullName' => 'Apparel & Accessories > Jewelry',
                        ],
                    ],
                    'variants' => ['nodes' => []],
                    'media' => [
                        'nodes' => [[
                            'id' => 'gid://shopify/MediaImage/9001',
                            'image' => [
                                'url' => 'https://cdn.shopify.com/s/files/1/test/existing-image.png',
                            ],
                        ]],
                    ],
                    'images' => [
                        'nodes' => [],
                    ],
                ],
            ];
        }

        if (str_contains($query, 'query ProductByHandleDetails')) {
            return [
                'productByHandle' => [
                    'id' => 'gid://shopify/Product/1001',
                    'options' => [],
                    'category' => [
                        'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
                        'name' => 'Jewelry',
                    ],
                    'productCategory' => [
                        'productTaxonomyNode' => [
                            'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
                            'fullName' => 'Apparel & Accessories > Jewelry',
                        ],
                    ],
                    'variants' => ['nodes' => []],
                    'media' => [
                        'nodes' => [[
                            'id' => 'gid://shopify/MediaImage/9001',
                            'image' => [
                                'url' => 'https://cdn.shopify.com/s/files/1/test/existing-image.png',
                            ],
                        ]],
                    ],
                    'images' => [
                        'nodes' => [],
                    ],
                ],
            ];
        }

        if (str_contains($query, 'mutation ProductCreateMedia')) {
            $createMediaCalls++;

            return [
                'productCreateMedia' => [
                    'media' => [['id' => 'gid://shopify/MediaImage/9999']],
                    'mediaUserErrors' => [],
                ],
            ];
        }

        if (str_contains($query, 'mutation ProductReorderMedia')) {
            return [
                'productReorderMedia' => [
                    'job' => ['id' => 'gid://shopify/Job/1'],
                    'mediaUserErrors' => [],
                ],
            ];
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in image rename test.');
    });

    $result = app(ProductShopifyUpdater::class)->syncProductImages(collect([$product]));

    expect($result['synced'])->toBe(1);
    expect($result['failed'])->toBe(0);
    expect($createMediaCalls)->toBe(0);

    $image->refresh();

    expect($image->shopify_id)->toBe('gid://shopify/MediaImage/9001');
    expect($image->last_shopify_synced_filename)->toBe('renamed-product-01.png');
    expect($image->needs_shopify_image_sync)->toBeFalse();
});

it('creates a stack in Shopify without sending its images', function (): void {
    $firstImage = 'https://cdn.shopify.com/s/files/1/test/stack-01.jpg';
    $secondImage = 'https://cdn.shopify.com/s/files/1/test/stack-02.jpg';

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'title' => 'Test Bracelet Stack',
        'type' => 'Bracelets',
        'tags' => 'bundles',
        'status' => 'draft',
        'variant_price' => '250.00',
        'variant_inventory_qty' => 15,
        'image_url' => $firstImage,
        'bundle_image_urls' => [$firstImage, $secondImage],
        'complementary_products' => 'gid://shopify/Product/201; gid://shopify/Product/202; gid://shopify/Product/203',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    NewProductDraftApproval::create([
        'new_product_draft_id' => $draft->id,
        'user_id' => User::factory()->create()->id,
        'approval_version' => 1,
    ]);
    NewProductDraftApproval::create([
        'new_product_draft_id' => $draft->id,
        'user_id' => User::factory()->create()->id,
        'approval_version' => 1,
    ]);

    $productSetInput = null;
    $queries = [];

    config()->set('services.shopify.shop', 'test-shop.myshopify.com');
    config()->set('services.shopify.admin_access_token', 'test-token');
    config()->set('services.shopify.api_version', '2026-01');

    Http::fake(function ($request) use (&$productSetInput, &$queries, $draft) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        $variables = (array) ($payload['variables'] ?? []);
        $queries[] = $query;

        if ($lookup = draftCreationLookupResponse($query)) {
            return $lookup;
        }

        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetInput = $variables['input'] ?? null;
            expect($query)->not->toContain('identifier:');

            return Http::response(['data' => ['productSet' => [
                'product' => createdDraftProduct($draft, 'gid://shopify/Product/1401', 'test-bracelet-stack', 'gid://shopify/ProductVariant/1401', 'gid://shopify/InventoryItem/1401'),
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in stack image create test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(1);
    expect($result['failed'])->toBe(0);
    expect($productSetInput['status'])->toBe('DRAFT');
    expect($productSetInput['variants'][0]['price'])->toBe('250.00');
    expect($productSetInput['variants'][0])->not->toHaveKey('inventoryQuantities');
    expect(json_encode($productSetInput['variants'][0]))->not->toContain('tracked');
    expect(json_encode($productSetInput))->not->toContain('15');
    expect(collect($queries)->contains(fn (string $query): bool => str_contains($query, 'inventorySetQuantities') || str_contains($query, 'inventoryItemUpdate')))->toBeFalse();
    expect($productSetInput)->not->toHaveKey('files');
    expect(json_encode($productSetInput))->not->toContain($firstImage);
    expect(json_encode($productSetInput))->not->toContain($secondImage);
    expect($draft->fresh()->handle)->toBe('test-bracelet-stack');
});

it('sends stack component product references when a new stack is created in Shopify', function (): void {
    $user = User::factory()->create();
    $import = Import::create([
        'filename' => 'stack-components.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
        'created_by' => $user->id,
        'is_current' => true,
    ]);
    $first = Product::withoutEvents(fn (): Product => Product::create([
        'import_id' => $import->id,
        'shopify_id' => 'gid://shopify/Product/1701',
        'handle' => 'created-component-a',
        'title' => 'Created Component A',
        'status' => 'active',
        'approval_version' => 1,
    ]));
    $second = Product::withoutEvents(fn (): Product => Product::create([
        'import_id' => $import->id,
        'shopify_id' => 'gid://shopify/Product/1702',
        'handle' => 'created-component-b',
        'title' => 'Created Component B',
        'status' => 'active',
        'approval_version' => 1,
    ]));

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'title' => 'Created Bracelet Stack',
        'type' => 'Bracelets',
        'tags' => 'bundles',
        'status' => 'draft',
        'variant_price' => '250.00',
        'uvp_short_paragraph' => '<p>A stack promise.</p>',
        'bundle_product_ids' => [$second->id, $first->id],
        'complementary_products' => 'gid://shopify/Product/201; gid://shopify/Product/202; gid://shopify/Product/203',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));
    NewProductDraftApproval::create([
        'new_product_draft_id' => $draft->id,
        'user_id' => User::factory()->create()->id,
        'approval_version' => 1,
    ]);
    NewProductDraftApproval::create([
        'new_product_draft_id' => $draft->id,
        'user_id' => User::factory()->create()->id,
        'approval_version' => 1,
    ]);

    $productSetInput = null;
    config()->set('services.shopify.shop', 'test-shop.myshopify.com');
    config()->set('services.shopify.admin_access_token', 'test-token');
    config()->set('services.shopify.api_version', '2026-01');

    Http::fake(function ($request) use (&$productSetInput, $draft) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        $variables = (array) ($payload['variables'] ?? []);

        if ($lookup = draftCreationLookupResponse($query)) {
            return $lookup;
        }

        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetInput = $variables['input'] ?? null;

            return Http::response(['data' => ['productSet' => [
                'product' => createdDraftProduct($draft, 'gid://shopify/Product/1700', 'created-bracelet-stack', 'gid://shopify/ProductVariant/1700', 'gid://shopify/InventoryItem/1700'),
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in stack component create test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));
    $stack = collect($productSetInput['metafields'] ?? [])->firstWhere('key', 'stack_components');
    $uvp = collect($productSetInput['metafields'] ?? [])->firstWhere('key', 'uvp_short_paragraph');

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($uvp)->not->toBeNull()
        ->and($stack)->not->toBeNull()
        ->and($stack['namespace'])->toBe('custom')
        ->and($stack['type'])->toBe('list.product_reference')
        ->and(json_decode($stack['value'], true))->toBe([
            'gid://shopify/Product/1702',
            'gid://shopify/Product/1701',
        ]);
});

it('prices a new normal product and initializes tracked inventory to zero when the handle is created', function (): void {
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'title' => 'Test Bracelet',
        'type' => 'Bracelets',
        'tags' => 'bracelet, livi-road',
        'status' => 'draft',
        'sku' => 'BRACELET-1402',
        'variant_price' => '189.50',
        'variant_compare_at_price' => '220.00',
        'variant_inventory_qty' => 15,
        'complementary_products' => 'gid://shopify/Product/301; gid://shopify/Product/302; gid://shopify/Product/303',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    foreach ([User::factory()->create(), User::factory()->create()] as $user) {
        NewProductDraftApproval::create([
            'new_product_draft_id' => $draft->id,
            'user_id' => $user->id,
            'approval_version' => 1,
        ]);
    }

    $queries = [];
    $productSetCalls = 0;
    $variantPayload = null;

    config()->set('services.shopify.shop', 'test-shop.myshopify.com');
    config()->set('services.shopify.admin_access_token', 'test-token');
    config()->set('services.shopify.api_version', '2026-01');
    config()->set('services.shopify.inventory_location_id', 'gid://shopify/Location/7');

    Http::fake(function ($request) use (&$queries, &$productSetCalls, &$variantPayload, $draft) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        $variables = (array) ($payload['variables'] ?? []);
        $queries[] = $query;

        if ($lookup = draftCreationLookupResponse($query)) {
            return $lookup;
        }

        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetCalls++;
            $variantPayload = $variables['input']['variants'][0] ?? null;
            expect($query)->not->toContain('identifier:');

            return Http::response(['data' => ['productSet' => [
                'product' => createdDraftProduct(
                    $draft,
                    'gid://shopify/Product/1402',
                    'test-bracelet',
                    'gid://shopify/ProductVariant/1402',
                    'gid://shopify/InventoryItem/1402',
                    tracked: true,
                    onHand: 0,
                    compareAt: '220.00',
                ),
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in inventory tracking create test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($result['warnings'])->toBe([])
        ->and($productSetCalls)->toBe(1)
        ->and($variantPayload['price'])->toBe('189.50')
        ->and($variantPayload['compareAtPrice'])->toBe('220.00')
        ->and($variantPayload['sku'])->toBe('BRACELET-1402')
        ->and($variantPayload['barcode'])->toBe('BRACELET-1402')
        ->and($variantPayload['inventoryItem'])->toMatchArray(['sku' => 'BRACELET-1402', 'tracked' => true])
        ->and($variantPayload['inventoryQuantities'][0])->toMatchArray([
            'locationId' => 'gid://shopify/Location/7',
            'name' => 'on_hand',
            'quantity' => 0,
        ])
        ->and(json_encode($variantPayload))->not->toContain('15')
        ->and(collect($queries)->contains(fn (string $query): bool => str_contains($query, 'inventorySetQuantities') || str_contains($query, 'inventoryItemUpdate')))->toBeFalse()
        ->and($draft->fresh()->status)->toBe('draft')
        ->and($draft->fresh()->handle)->toBe('test-bracelet');
});

it('does not create an approved draft in Shopify when the title is missing', function (): void {
    Http::fake(function () {
        throw new RuntimeException('Shopify should not be called for a title-less draft.');
    });

    $users = User::factory()->count(2)->create();
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'sku' => 'TITLELESS-001',
        'status' => 'draft',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'approval_version' => 1,
    ]));

    foreach ($users as $user) {
        NewProductDraftApproval::create([
            'new_product_draft_id' => $draft->id,
            'user_id' => $user->id,
            'approval_version' => $draft->approval_version,
        ]);
    }

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(0)
        ->and($result['skipped_has_errors'])->toBe(1)
        ->and($result['failures'][0]['reason'])->toBe('missing_title')
        ->and($draft->fresh()->handle)->toBeNull();
});

it('does not change inventory tracking during approved product sync', function (): void {
    $product = createWorkflowTestProduct([
        'shopify_id' => 'gid://shopify/Product/1451',
        'handle' => 'tracked-existing-bracelet',
        'title' => 'Tracked Existing Bracelet',
        'tags' => 'bracelets, livi-road',
        'status' => 'active',
    ]);
    createWorkflowTestVariant($product, [
        'shopify_id' => 'gid://shopify/ProductVariant/1451',
        'shopify_inventory_item_id' => 'gid://shopify/InventoryItem/1451',
        'inventory_tracked' => false,
        'inventory_qty' => 12,
        'sku' => 'TRACKED-SKU',
    ]);
    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::VARIANT_INVENTORY_QTY => '12',
            HeaderStore::TAGS => 'bracelets, livi-road',
        ],
    ]);
    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 2,
        'handle' => $product->handle,
        'row_type' => 'variant',
        'data' => [
            HeaderStore::VARIANT_SKU => 'TRACKED-SKU',
            HeaderStore::VARIANT_INVENTORY_QTY => '12',
            HeaderStore::VARIANT_PRICE => '10.00',
        ],
    ]);
    approveWorkflowTestProduct($product);

    $queries = [];
    fakeWorkflowShopifyGraphql(function (string $query, array $variables = []) use (&$queries): array {
        $queries[] = $query;

        if (str_contains($query, 'inventorySetQuantities') || str_contains($query, 'inventoryItemUpdate') || str_contains($query, 'InventoryTrackingUpdate')) {
            throw new RuntimeException('Product sync attempted an inventory write.');
        }

        if (str_contains($query, 'mutation ProductUpdate')) {
            return ['productUpdate' => ['product' => ['id' => 'gid://shopify/Product/1451', 'handle' => 'tracked-existing-bracelet'], 'userErrors' => []]];
        }

        if (str_contains($query, 'query ProductByIdDetails') || str_contains($query, 'query ProductByHandleDetails')) {
            $productPayload = [
                'id' => 'gid://shopify/Product/1451',
                'options' => [],
                'category' => ['id' => 'gid://shopify/TaxonomyCategory/aa-6-3', 'name' => 'Jewelry'],
                'productCategory' => null,
                'variants' => ['nodes' => [[
                    'id' => 'gid://shopify/ProductVariant/1451',
                    'sku' => 'TRACKED-SKU',
                    'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/1451'],
                    'selectedOptions' => [],
                ]]],
                'media' => ['nodes' => []],
                'images' => ['nodes' => []],
            ];

            return str_contains($query, 'productByHandle')
                ? ['productByHandle' => $productPayload]
                : ['product' => $productPayload];
        }

        if (str_contains($query, 'Metafields')) {
            return ['product' => ['metafields' => ['nodes' => []]], 'metafieldsSet' => ['metafields' => [], 'userErrors' => []]];
        }

        if (str_contains($query, 'productVariantsBulkUpdate')) {
            expect($variables['variants'][0])->not->toHaveKey('inventoryQuantities')
                ->and($variables['variants'][0]['barcode'])->toBe('TRACKED-SKU')
                ->and($variables['variants'][0]['inventoryItem'])->toBe(['sku' => 'TRACKED-SKU'])
                ->and(json_encode($variables['variants']))->not->toContain('tracked');

            return ['productVariantsBulkUpdate' => ['productVariants' => [['id' => 'gid://shopify/ProductVariant/1451']], 'userErrors' => []]];
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call: '.$query);
    });

    $result = app(ProductShopifyUpdater::class)->updateApprovedProducts(collect([$product->fresh()]), [
        ProductShopifyUpdater::SYNC_SCOPE_VARIANTS,
    ], [
        ProductShopifyUpdater::VARIANT_FIELD_SKU,
    ]);

    expect($result['failures'])->toBe([])
        ->and($result['skipped_not_approved'])->toBe(0)
        ->and($result['skipped_blocked'])->toBe(0)
        ->and($result['updated'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and(collect($queries)->contains(fn (string $query): bool => str_contains($query, 'inventorySetQuantities') || str_contains($query, 'inventoryItemUpdate')))->toBeFalse();
});

it('does not create a fully approved product in shopify without three complementary products', function (): void {
    RequiredField::create([
        'scope' => 'extra',
        'source' => 'row',
        'attribute' => HeaderStore::COMPLEMENTARY_PRODUCTS,
        'label' => 'Complementary products',
        'required' => true,
    ]);

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'title' => 'Incomplete Complementary Bracelet',
        'type' => 'Bracelets',
        'status' => 'draft',
        'complementary_products' => 'gid://shopify/Product/401; gid://shopify/Product/402',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    foreach ([User::factory()->create(), User::factory()->create()] as $user) {
        NewProductDraftApproval::create([
            'new_product_draft_id' => $draft->id,
            'user_id' => $user->id,
            'approval_version' => 1,
        ]);
    }

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(0)
        ->and($result['skipped_missing_complementary'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($draft->fresh()->handle)->toBeNull();
});

it('marks fewer than three complementary products as a required field error and blocks approved sync', function (): void {
    RequiredField::create([
        'scope' => 'extra',
        'source' => 'row',
        'attribute' => HeaderStore::COMPLEMENTARY_PRODUCTS,
        'label' => 'Complementary products',
        'required' => true,
    ]);

    $product = createWorkflowTestProduct([
        'status' => 'active',
        'approval_version' => 1,
    ]);
    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::COMPLEMENTARY_PRODUCTS => 'gid://shopify/Product/501; gid://shopify/Product/502',
        ],
    ]);
    approveWorkflowTestProduct($product);

    app(Normalizer::class)->recalculateErrorsForProduct($product->fresh());
    $product->refresh();

    $result = app(ProductShopifyUpdater::class)->updateApprovedProducts(collect([$product]));

    expect($product->has_errors)->toBeTrue()
        ->and($product->error_fields)->toContain('missing:Complementary products (minimum 3)')
        ->and($result['updated'])->toBe(0)
        ->and($result['skipped_blocked'])->toBe(1);
});

it('uses variant sku as the barcode when the stored barcode is blank', function (): void {
    RequiredField::create([
        'scope' => 'variant',
        'source' => 'variant',
        'attribute' => 'barcode',
        'label' => HeaderStore::VARIANT_BARCODE,
        'required' => true,
    ]);

    $product = createWorkflowTestProduct();
    createWorkflowTestVariant($product, [
        'sku' => 'LRB0152',
        'barcode' => null,
    ]);

    app(Normalizer::class)->recalculateErrorsForProduct($product->fresh());

    expect($product->fresh()->error_fields)
        ->not->toContain('missing:'.HeaderStore::VARIANT_BARCODE)
        ->not->toContain('mismatch:variant_barcode');
});

it('copies a draft sku to the local variant barcode and Shopify row', function (): void {
    $product = createWorkflowTestProduct();
    $variant = createWorkflowTestVariant($product, [
        'sku' => 'OLD-SKU',
        'barcode' => null,
    ]);
    $row = ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [],
    ]);
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'title' => $product->title,
        'sku' => 'LRB0152',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    app(NewProductDraftProductSync::class)->syncToExistingProduct(
        $draft,
        ensureApprovalReset: false,
        attributes: ['sku']
    );

    expect($variant->fresh()->sku)->toBe('LRB0152')
        ->and($variant->fresh()->barcode)->toBe('LRB0152')
        ->and($row->fresh()->get(HeaderStore::VARIANT_SKU))->toBe('LRB0152')
        ->and($row->fresh()->get(HeaderStore::VARIANT_BARCODE))->toBe('LRB0152');
});

it('moves videos behind the approved image order during Shopify image sync', function (): void {
    Storage::fake('public');
    Storage::disk('public')->put('product-images/test/media-order-01.png', 'first-image');
    Storage::disk('public')->put('product-images/test/media-order-02.png', 'second-image');

    $product = createWorkflowTestProduct([
        'shopify_id' => 'gid://shopify/Product/1301',
        'approval_version' => 1,
    ]);

    approveWorkflowTestProduct($product);

    Image::withoutEvents(fn () => Image::create([
        'product_id' => $product->id,
        'shopify_id' => 'gid://shopify/MediaImage/9101',
        'sync_state' => Image::SYNC_STATE_SYNCED,
        'local_dirty' => false,
        'src' => 'https://cdn.shopify.com/s/files/1/test/media-order-01.png',
        'image_path' => 'product-images/test/media-order-01.png',
        'backup_status' => Image::BACKUP_STATUS_PENDING,
        'position' => 1,
        'approved_filename' => 'media-order-01.png',
        'last_shopify_synced_filename' => 'media-order-01.png',
        'needs_shopify_image_sync' => false,
    ]));

    Image::withoutEvents(fn () => Image::create([
        'product_id' => $product->id,
        'shopify_id' => 'gid://shopify/MediaImage/9102',
        'sync_state' => Image::SYNC_STATE_SYNCED,
        'local_dirty' => false,
        'src' => 'https://cdn.shopify.com/s/files/1/test/media-order-02.png',
        'image_path' => 'product-images/test/media-order-02.png',
        'backup_status' => Image::BACKUP_STATUS_PENDING,
        'position' => 2,
        'approved_filename' => 'media-order-02.png',
        'last_shopify_synced_filename' => 'media-order-02.png',
        'needs_shopify_image_sync' => false,
    ]));

    $reorderMoves = null;
    $shopifyProduct = [
        'id' => 'gid://shopify/Product/1301',
        'options' => [],
        'category' => [
            'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
            'name' => 'Jewelry',
        ],
        'productCategory' => [
            'productTaxonomyNode' => [
                'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
                'fullName' => 'Apparel & Accessories > Jewelry',
            ],
        ],
        'variants' => ['nodes' => []],
        'media' => [
            'nodes' => [
                [
                    'id' => 'gid://shopify/Video/7001',
                    'mediaContentType' => 'VIDEO',
                ],
                [
                    'id' => 'gid://shopify/MediaImage/9101',
                    'mediaContentType' => 'IMAGE',
                    'image' => [
                        'url' => 'https://cdn.shopify.com/s/files/1/test/media-order-01.png',
                    ],
                ],
                [
                    'id' => 'gid://shopify/MediaImage/9102',
                    'mediaContentType' => 'IMAGE',
                    'image' => [
                        'url' => 'https://cdn.shopify.com/s/files/1/test/media-order-02.png',
                    ],
                ],
            ],
        ],
        'images' => ['nodes' => []],
    ];

    config()->set('services.shopify.shop', 'test-shop.myshopify.com');
    config()->set('services.shopify.admin_access_token', 'test-token');
    config()->set('services.shopify.api_version', '2026-01');

    Http::fake(function ($request) use ($shopifyProduct, &$reorderMoves) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        $variables = (array) ($payload['variables'] ?? []);

        if (str_contains($query, 'ProductImageSyncMedia') || str_contains($query, 'ProductImageReorderMedia')) {
            $complete = workflowCompleteMediaProduct($shopifyProduct);

            return Http::response(['data' => ['product' => $complete]]);
        }
        if (str_contains($query, 'query ProductByIdDetails')) {
            return Http::response(['data' => ['product' => $shopifyProduct]]);
        }

        if (str_contains($query, 'query ProductByHandleDetails')) {
            return Http::response(['data' => ['productByHandle' => $shopifyProduct]]);
        }

        if (str_contains($query, 'mutation ProductCreateMedia')) {
            throw new RuntimeException('Existing media should be reused.');
        }

        if (str_contains($query, 'mutation ProductReorderMedia')) {
            $reorderMoves = $variables['moves'] ?? null;

            return Http::response([
                'data' => [
                    'productReorderMedia' => [
                        'job' => ['id' => 'gid://shopify/Job/1'],
                        'mediaUserErrors' => [],
                    ],
                ],
            ]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in media order test.');
    });

    $result = app(ProductShopifyUpdater::class)->syncProductImages(collect([$product]));

    expect($result['synced'])->toBe(1);
    expect($result['failed'])->toBe(0);
    expect($reorderMoves)->toBe([
        ['id' => 'gid://shopify/MediaImage/9101', 'newPosition' => '0'],
        ['id' => 'gid://shopify/MediaImage/9102', 'newPosition' => '1'],
        ['id' => 'gid://shopify/Video/7001', 'newPosition' => '2'],
    ]);
});

it('preserves legacy media without reordering when photograph evidence is unavailable', function (): void {
    $product = createWorkflowTestProduct([
        'shopify_id' => 'gid://shopify/Product/1302',
        'approval_version' => 1,
    ]);

    approveWorkflowTestProduct($product);

    $image = Image::withoutEvents(fn () => Image::create([
        'product_id' => $product->id,
        'shopify_id' => 'gid://shopify/ProductImage/9201',
        'sync_state' => Image::SYNC_STATE_LOCAL_UPDATED,
        'local_dirty' => true,
        'src' => 'https://cdn.shopify.com/s/files/1/test/legacy-stack-01.png',
        'image_path' => null,
        'backup_status' => Image::BACKUP_STATUS_PENDING,
        'position' => 1,
        'approved_filename' => 'legacy-stack-01.png',
        'needs_shopify_image_sync' => true,
    ]));

    $reorderMoves = null;
    $shopifyProduct = [
        'id' => 'gid://shopify/Product/1302',
        'options' => [],
        'category' => [
            'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
            'name' => 'Jewelry',
        ],
        'productCategory' => [
            'productTaxonomyNode' => [
                'id' => 'gid://shopify/TaxonomyCategory/aa-6-6',
                'fullName' => 'Apparel & Accessories > Jewelry',
            ],
        ],
        'variants' => ['nodes' => []],
        'media' => [
            'nodes' => [
                [
                    'id' => 'gid://shopify/Video/8001',
                    'mediaContentType' => 'VIDEO',
                ],
                [
                    'id' => 'gid://shopify/MediaImage/9201',
                    'mediaContentType' => 'IMAGE',
                    'image' => [
                        'url' => 'https://cdn.shopify.com/s/files/1/test/legacy-stack-01.png',
                    ],
                ],
            ],
        ],
        'images' => [
            'nodes' => [
                [
                    'id' => 'gid://shopify/ProductImage/9201',
                    'url' => 'https://cdn.shopify.com/s/files/1/test/legacy-stack-01.png',
                ],
            ],
        ],
    ];

    config()->set('services.shopify.shop', 'test-shop.myshopify.com');
    config()->set('services.shopify.admin_access_token', 'test-token');
    config()->set('services.shopify.api_version', '2026-01');

    Http::fake(function ($request) use ($shopifyProduct, &$reorderMoves) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        $variables = (array) ($payload['variables'] ?? []);

        if (str_contains($query, 'ProductImageSyncMedia') || str_contains($query, 'ProductImageReorderMedia')) {
            $complete = workflowCompleteMediaProduct($shopifyProduct);

            return Http::response(['data' => ['product' => $complete]]);
        }
        if (str_contains($query, 'query ProductByIdDetails')) {
            return Http::response(['data' => ['product' => $shopifyProduct]]);
        }

        if (str_contains($query, 'query ProductByHandleDetails')) {
            return Http::response(['data' => ['productByHandle' => $shopifyProduct]]);
        }

        if (str_contains($query, 'mutation ProductCreateMedia')) {
            throw new RuntimeException('Image without a backup should not be republished.');
        }

        if (str_contains($query, 'mutation ProductReorderMedia')) {
            $reorderMoves = $variables['moves'] ?? null;

            return Http::response([
                'data' => [
                    'productReorderMedia' => [
                        'job' => ['id' => 'gid://shopify/Job/2'],
                        'mediaUserErrors' => [],
                    ],
                ],
            ]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in legacy image media order test.');
    });

    $result = app(ProductShopifyUpdater::class)->syncProductImages(collect([$product]));

    expect($result['synced'])->toBe(0);
    expect($result['failed'])->toBe(1);
    expect($reorderMoves)->toBeNull();
    expect(collect($result['warnings'])->pluck('warning')->implode(' '))
        ->toContain('media ID is not available');
    expect($image->fresh()->needs_shopify_image_sync)->toBeTrue();
});

function fakeWorkflowShopifyGraphql(callable $handler): void
{
    config()->set('services.shopify.shop', 'test-shop.myshopify.com');
    config()->set('services.shopify.admin_access_token', 'test-token');
    config()->set('services.shopify.api_version', '2026-01');

    Http::fake(function ($request) use ($handler) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        if (str_contains($query, 'ProductImageSyncMedia') || str_contains($query, 'ProductImageReorderMedia')) {
            $response = $handler('query ProductByIdDetails', $payload['variables'] ?? []);

            return Http::response(['data' => ['product' => workflowCompleteMediaProduct($response['product'])]]);
        }        $variables = (array) ($payload['variables'] ?? []);

        return Http::response([
            'data' => $handler($query, $variables),
        ]);
    });
}

it('treats the product UVP column as present when the Shopify row cell is blank', function (): void {
    RequiredField::create([
        'scope' => 'extra',
        'source' => 'row',
        'attribute' => HeaderStore::UVP_SHORT_PARAGRAPH,
        'label' => HeaderStore::UVP_SHORT_PARAGRAPH,
        'required' => true,
    ]);

    $product = createWorkflowTestProduct([
        'uvp_short_paragraph' => '<p>Sunshine, Sangria and Secrets.</p>',
    ]);
    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::UVP_SHORT_PARAGRAPH => '',
        ],
    ]);

    app(Normalizer::class)->recalculateErrorsForProduct($product->fresh());

    expect($product->fresh()->error_fields)
        ->not->toContain('missing:'.HeaderStore::UVP_SHORT_PARAGRAPH);
});

it('copies a draft UVP and SKU onto a product matched by title', function (): void {
    RequiredField::create([
        'scope' => 'extra',
        'source' => 'row',
        'attribute' => HeaderStore::UVP_SHORT_PARAGRAPH,
        'label' => HeaderStore::UVP_SHORT_PARAGRAPH,
        'required' => true,
    ]);
    RequiredField::create([
        'scope' => 'variant',
        'source' => 'variant',
        'attribute' => 'barcode',
        'label' => HeaderStore::VARIANT_BARCODE,
        'required' => true,
    ]);

    $product = createWorkflowTestProduct([
        'handle' => 'eb-bracelet-stack-test',
        'title' => 'EB Bracelet Stack Test',
        'uvp_short_paragraph' => null,
    ]);
    $variant = createWorkflowTestVariant($product, [
        'sku' => null,
        'barcode' => null,
    ]);
    $row = ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::UVP_SHORT_PARAGRAPH => '',
            HeaderStore::VARIANT_BARCODE => '',
        ],
    ]);
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'handle' => null,
        'shopify_id' => null,
        'title' => 'EB Bracelet Stack Test',
        'sku' => 'EBBM02TEST01',
        'uvp_short_paragraph' => '<p>Sunshine, Sangria &amp; Secrets Stack.</p>',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    $synced = app(NewProductDraftProductSync::class)->syncToExistingProduct(
        $draft,
        ensureApprovalReset: false,
        attributes: ['uvp_short_paragraph', 'sku']
    );

    expect($synced)->toBeTrue()
        ->and($draft->fresh()->handle)->toBe('eb-bracelet-stack-test')
        ->and($product->fresh()->uvp_short_paragraph)->toBe('<p>Sunshine, Sangria &amp; Secrets Stack.</p>')
        ->and($row->fresh()->get(HeaderStore::UVP_SHORT_PARAGRAPH))->toBe('<p>Sunshine, Sangria &amp; Secrets Stack.</p>')
        ->and($variant->fresh()->sku)->toBe('EBBM02TEST01')
        ->and($variant->fresh()->barcode)->toBe('EBBM02TEST01')
        ->and($row->fresh()->get(HeaderStore::VARIANT_BARCODE))->toBe('EBBM02TEST01')
        ->and($product->fresh()->error_fields)
        ->not->toContain('missing:'.HeaderStore::UVP_SHORT_PARAGRAPH)
        ->not->toContain('missing:'.HeaderStore::VARIANT_BARCODE);
});

it('sends the draft UVP and SKU when creating the Shopify product', function (): void {
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'title' => 'EB Bracelet Stack Test',
        'sku' => 'EBBM02TEST01',
        'tags' => 'bundles',
        'variant_price' => '310.00',
        'uvp_short_paragraph' => '<p>Sunshine, Sangria &amp; Secrets Stack.</p>',
        'status' => 'draft',
        'complementary_products' => 'gid://shopify/Product/301; gid://shopify/Product/302; gid://shopify/Product/303',
        'approval_version' => 1,
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
    ]));

    foreach ([User::factory()->create(), User::factory()->create()] as $user) {
        NewProductDraftApproval::create([
            'new_product_draft_id' => $draft->id,
            'user_id' => $user->id,
            'approval_version' => 1,
        ]);
    }

    $metafields = null;
    $variant = null;

    config()->set('services.shopify.shop', 'test-shop.myshopify.com');
    config()->set('services.shopify.admin_access_token', 'test-token');
    config()->set('services.shopify.api_version', '2026-01');

    Http::fake(function ($request) use (&$metafields, &$variant, $draft) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');

        if ($lookup = draftCreationLookupResponse($query)) {
            return $lookup;
        }

        if (str_contains($query, 'mutation ProductSetCreate')) {
            $metafields = $payload['variables']['input']['metafields'] ?? null;
            $variant = $payload['variables']['input']['variants'][0] ?? null;

            return Http::response(['data' => ['productSet' => [
                'product' => createdDraftProduct($draft, 'gid://shopify/Product/1403', 'eb-bracelet-stack-test', 'gid://shopify/ProductVariant/1403', 'gid://shopify/InventoryItem/1403'),
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in draft copy create test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));
    $uvp = collect($metafields)->firstWhere('key', 'uvp_short_paragraph');
    $draftMarker = collect($metafields)->firstWhere('key', 'draft_id');

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($result['warnings'])->toBe([])
        ->and($uvp['namespace'])->toBe('custom')
        ->and($uvp['value'])->toContain('Sunshine, Sangria & Secrets Stack.')
        ->and($draftMarker)->toMatchArray(['namespace' => 'cms', 'key' => 'draft_id', 'value' => (string) $draft->id])
        ->and($variant['price'])->toBe('310.00')
        ->and($variant['sku'])->toBe('EBBM02TEST01')
        ->and($variant['barcode'])->toBe('EBBM02TEST01')
        ->and($variant['inventoryItem']['sku'])->toBe('EBBM02TEST01')
        ->and($variant)->not->toHaveKey('inventoryQuantities')
        ->and($draft->fresh()->handle)->toBe('eb-bracelet-stack-test');
});

it('rejects Shopify creation when the approved price is missing or zero', function (): void {
    Http::fake(function () {
        throw new RuntimeException('Shopify should not be called without a valid price.');
    });

    $users = User::factory()->count(2)->create();
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'title' => 'Unpriced Bracelet',
        'sku' => 'UNPRICED-1',
        'variant_price' => '0.00',
        'variant_inventory_qty' => 15,
        'status' => 'draft',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'approval_version' => 1,
        'complementary_products' => 'gid://shopify/Product/301; gid://shopify/Product/302; gid://shopify/Product/303',
    ]));

    foreach ($users as $user) {
        NewProductDraftApproval::create([
            'new_product_draft_id' => $draft->id,
            'user_id' => $user->id,
            'approval_version' => 1,
        ]);
    }

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(0)
        ->and($result['failed'])->toBe(0)
        ->and($result['skipped_has_errors'])->toBe(1)
        ->and($result['failures'][0]['reason'])->toBe('invalid_price')
        ->and($draft->fresh()->handle)->toBeNull()
        ->and($draft->fresh()->shopify_id)->toBeNull();
});

it('does not reset inventory when handle creation is retried after the handle exists', function (): void {
    Http::fake(function () {
        throw new RuntimeException('A draft that already has a handle must not be sent to Shopify again.');
    });

    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create([
        'title' => 'Already Created Bracelet',
        'handle' => 'already-created-bracelet',
        'shopify_id' => 'gid://shopify/Product/1500',
        'sku' => 'CREATED-1',
        'variant_price' => '150.00',
        'variant_inventory_qty' => 15,
        'status' => 'draft',
        'origin' => NewProductDraft::ORIGIN_DRAFT_TOOL,
        'approval_version' => 1,
    ]));

    foreach ([User::factory()->create(), User::factory()->create()] as $user) {
        NewProductDraftApproval::create([
            'new_product_draft_id' => $draft->id,
            'user_id' => $user->id,
            'approval_version' => 1,
        ]);
    }

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(0)
        ->and($result['skipped_has_handle'])->toBe(1)
        ->and($draft->fresh()->handle)->toBe('already-created-bracelet');
});

it('does not send inventory when a partial price approval updates an existing product', function (): void {
    $product = createWorkflowTestProduct([
        'shopify_id' => 'gid://shopify/Product/1551',
        'handle' => 'partial-price-bracelet',
        'title' => 'Partial Price Bracelet',
        'status' => 'active',
    ]);
    $variant = createWorkflowTestVariant($product, [
        'shopify_id' => 'gid://shopify/ProductVariant/1551',
        'shopify_inventory_item_id' => 'gid://shopify/InventoryItem/1551',
        'inventory_tracked' => true,
        'inventory_qty' => 9,
        'current_on_hand_quantity' => 9,
        'sku' => 'PARTIAL-PRICE',
        'price' => '210.00',
    ]);
    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 1,
        'handle' => $product->handle,
        'row_type' => 'product_primary',
        'data' => [
            HeaderStore::VARIANT_INVENTORY_QTY => '15',
            HeaderStore::VARIANT_PRICE => '210.00',
        ],
    ]);
    ShopifyRow::create([
        'import_id' => $product->import_id,
        'row_index' => 2,
        'handle' => $product->handle,
        'row_type' => 'variant',
        'data' => [
            HeaderStore::VARIANT_SKU => 'PARTIAL-PRICE',
            HeaderStore::VARIANT_INVENTORY_QTY => '15',
            HeaderStore::VARIANT_PRICE => '210.00',
        ],
    ]);
    approveWorkflowTestProduct($product);

    $queries = [];
    fakeWorkflowShopifyGraphql(function (string $query, array $variables = []) use (&$queries): array {
        $queries[] = $query;

        if (str_contains($query, 'inventorySetQuantities') || str_contains($query, 'inventoryItemUpdate') || str_contains($query, 'InventoryTrackingUpdate')) {
            throw new RuntimeException('Partial approval attempted an inventory write.');
        }

        if (str_contains($query, 'mutation ProductUpdate')) {
            return ['productUpdate' => ['product' => ['id' => 'gid://shopify/Product/1551', 'handle' => 'partial-price-bracelet'], 'userErrors' => []]];
        }

        if (str_contains($query, 'query ProductByIdDetails') || str_contains($query, 'query ProductByHandleDetails')) {
            $productPayload = [
                'id' => 'gid://shopify/Product/1551',
                'options' => [],
                'category' => ['id' => 'gid://shopify/TaxonomyCategory/aa-6-3', 'name' => 'Jewelry'],
                'productCategory' => null,
                'variants' => ['nodes' => [[
                    'id' => 'gid://shopify/ProductVariant/1551',
                    'sku' => 'PARTIAL-PRICE',
                    'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/1551'],
                    'selectedOptions' => [],
                ]]],
                'media' => ['nodes' => []],
                'images' => ['nodes' => []],
            ];

            return str_contains($query, 'productByHandle')
                ? ['productByHandle' => $productPayload]
                : ['product' => $productPayload];
        }

        if (str_contains($query, 'Metafields')) {
            return ['product' => ['metafields' => ['nodes' => []]], 'metafieldsSet' => ['metafields' => [], 'userErrors' => []]];
        }

        if (str_contains($query, 'productVariantsBulkUpdate')) {
            expect(json_encode($variables['variants']))->not->toContain('tracked')
                ->and(json_encode($variables['variants']))->not->toContain('inventoryQuantities')
                ->and($variables['variants'][0]['price'])->toBe('210.00');

            return ['productVariantsBulkUpdate' => ['productVariants' => [['id' => 'gid://shopify/ProductVariant/1551']], 'userErrors' => []]];
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call: '.$query);
    });

    $result = app(ProductShopifyUpdater::class)->updateApprovedProducts(collect([$product->fresh()]), [
        ProductShopifyUpdater::SYNC_SCOPE_PRICE,
    ]);

    expect($result['updated'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($variant->fresh()->current_on_hand_quantity)->toBe(9)
        ->and(collect($queries)->contains(fn (string $query): bool => str_contains($query, 'inventorySetQuantities') || str_contains($query, 'inventoryItemUpdate')))->toBeFalse();
});

it('replaces a plain-text draft id definition before creating the product', function (): void {
    $draft = createApprovedShopifyDraft([
        'title' => 'Definition Bracelet',
        'sku' => 'DEF-1',
        'variant_price' => '150.00',
        'variant_compare_at_price' => null,
    ]);
    configureDraftShopify();

    $deletedId = null;
    $createdType = null;
    Http::fake(function ($request) use (&$deletedId, &$createdType, $draft) {
        $payload = $request->data();
        $query = (string) ($payload['query'] ?? '');
        $variables = (array) ($payload['variables'] ?? []);

        if (str_contains($query, 'metafieldDefinitions')) {
            return Http::response(['data' => ['metafieldDefinitions' => ['nodes' => [[
                'id' => 'gid://shopify/MetafieldDefinition/44',
                'type' => ['name' => 'single_line_text_field'],
            ]]]]]);
        }

        if (str_contains($query, 'metafieldDefinitionDelete')) {
            $deletedId = $variables['id'] ?? null;

            return Http::response(['data' => ['metafieldDefinitionDelete' => [
                'deletedDefinitionId' => $deletedId,
                'userErrors' => [],
            ]]]);
        }

        if (str_contains($query, 'metafieldDefinitionCreate')) {
            $createdType = $variables['definition']['type'] ?? null;

            return Http::response(['data' => ['metafieldDefinitionCreate' => [
                'createdDefinition' => ['id' => 'gid://shopify/MetafieldDefinition/45'],
                'userErrors' => [],
            ]]]);
        }

        if ($lookup = draftCreationLookupResponse($query)) {
            return $lookup;
        }

        if (str_contains($query, 'mutation ProductSetCreate')) {
            expect(collect($variables['input']['metafields'])->firstWhere('key', 'creation_key')['type'] ?? null)->toBe('id');

            return Http::response(['data' => ['productSet' => [
                'product' => createdDraftProduct(
                    $draft,
                    'gid://shopify/Product/1901',
                    'definition-bracelet',
                    'gid://shopify/ProductVariant/1901',
                    'gid://shopify/InventoryItem/1901',
                    tracked: true,
                    onHand: 0,
                ),
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in definition replacement test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(1)
        ->and($deletedId)->toBe('gid://shopify/MetafieldDefinition/44')
        ->and($createdType)->toBe('id')
        ->and($draft->fresh()->handle)->toBe('definition-bracelet');
});

it('does not create a product when the SKU already belongs to another Shopify product', function (): void {
    $draft = createApprovedShopifyDraft([
        'title' => 'Duplicate SKU Bracelet',
        'sku' => 'DUP-SKU',
    ]);
    configureDraftShopify();

    $productSetCalls = 0;
    Http::fake(function ($request) use (&$productSetCalls) {
        $query = (string) ($request->data()['query'] ?? '');
        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetCalls++;
        }

        return draftCreationLookupResponse($query, variantNodes: [[
            'id' => 'gid://shopify/ProductVariant/900',
            'sku' => 'DUP-SKU',
            'product' => [
                'id' => 'gid://shopify/Product/900',
                'handle' => 'existing-bracelet',
                'status' => 'ACTIVE',
                'metafield' => null,
                'variants' => ['nodes' => []],
            ],
        ]]) ?? throw new RuntimeException('Unexpected Shopify GraphQL call in duplicate SKU test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));
    $warning = collect($draft->fresh()->shopifySyncWarnings())->firstWhere('field', 'shopify_creation_review');

    expect($result['created'])->toBe(0)
        ->and($result['failed'])->toBe(1)
        ->and($result['failures'][0]['reason'])->toBe('duplicate_sku')
        ->and($productSetCalls)->toBe(0)
        ->and($draft->fresh()->handle)->toBeNull()
        ->and($warning['draft_value'])->toBe('duplicate_sku');
});

it('recovers a lost productSet response without creating the product again', function (): void {
    $draft = createApprovedShopifyDraft([
        'title' => 'Lost Response Bracelet',
        'sku' => 'LOST-1',
        'variant_price' => '175.00',
        'variant_compare_at_price' => null,
    ]);
    configureDraftShopify();

    $identifierCalls = 0;
    $productSetCalls = 0;
    Http::fake(function ($request) use (&$identifierCalls, &$productSetCalls, $draft) {
        $query = (string) ($request->data()['query'] ?? '');

        if (str_contains($query, 'metafieldDefinitions')) {
            return Http::response(['data' => ['metafieldDefinitions' => ['nodes' => [['id' => 'gid://shopify/MetafieldDefinition/1', 'type' => ['name' => 'id']]]]]]);
        }

        if (str_contains($query, 'productByIdentifier')) {
            $identifierCalls++;

            return Http::response(['data' => ['productByIdentifier' => $productSetCalls === 0 ? null : createdDraftProduct(
                $draft,
                'gid://shopify/Product/1601',
                'lost-response-bracelet',
                'gid://shopify/ProductVariant/1601',
                'gid://shopify/InventoryItem/1601',
                tracked: true,
                onHand: 6,
            )]]);
        }

        if (str_contains($query, 'query VariantsBySku')) {
            return Http::response(['data' => ['productVariants' => ['nodes' => []]]]);
        }

        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetCalls++;

            return Http::response(['errors' => [['message' => 'response lost']]], 500);
        }

        if (str_contains($query, 'query AdditionalProductTags')) {
            return Http::response(['data' => ['product' => [
                'id' => 'gid://shopify/Product/1601',
                'tags' => [],
            ]]]);
        }

        if (str_contains($query, 'tagsAdd')) {
            return Http::response(['data' => ['tagsAdd' => [
                'node' => ['id' => 'gid://shopify/Product/1601'],
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in lost response test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($productSetCalls)->toBe(1)
        ->and($draft->fresh()->handle)->toBe('lost-response-bracelet')
        ->and($draft->fresh()->shopify_id)->toBe('gid://shopify/Product/1601');
});

it('saves the handle for a previously created product without sending inventory', function (): void {
    $draft = createApprovedShopifyDraft([
        'title' => 'Retry Bracelet',
        'sku' => 'RETRY-1',
        'variant_price' => '160.00',
        'variant_compare_at_price' => null,
    ]);
    configureDraftShopify();

    $productSetCalls = 0;
    $queries = [];
    Http::fake(function ($request) use (&$productSetCalls, &$queries, $draft) {
        $query = (string) ($request->data()['query'] ?? '');
        $queries[] = $query;

        if (str_contains($query, 'mutation ProductSetCreate') || str_contains($query, 'inventorySetQuantities') || str_contains($query, 'inventoryItemUpdate')) {
            $productSetCalls++;
        }

        return draftCreationLookupResponse($query, createdDraftProduct(
            $draft,
            'gid://shopify/Product/1602',
            'retry-bracelet',
            'gid://shopify/ProductVariant/1602',
            'gid://shopify/InventoryItem/1602',
            tracked: true,
            onHand: 6,
        )) ?? throw new RuntimeException('Unexpected Shopify GraphQL call in creation retry test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(1)
        ->and($productSetCalls)->toBe(0)
        ->and($draft->fresh()->handle)->toBe('retry-bracelet')
        ->and(collect($queries)->contains(fn (string $query): bool => str_contains($query, 'inventorySetQuantities') || str_contains($query, 'inventoryItemUpdate')))->toBeFalse();
});

it('flags an incomplete Shopify product for review and does not update it', function (): void {
    $draft = createApprovedShopifyDraft([
        'title' => 'Incomplete Bracelet',
        'sku' => 'INCOMPLETE-1',
        'variant_price' => '140.00',
        'variant_compare_at_price' => null,
    ]);
    configureDraftShopify();

    $product = createdDraftProduct(
        $draft,
        'gid://shopify/Product/1603',
        'incomplete-bracelet',
        'gid://shopify/ProductVariant/1603',
        'gid://shopify/InventoryItem/1603',
        tracked: false,
        onHand: 4,
    );
    $product['variants']['nodes'][0]['price'] = '1.00';

    $productSetCalls = 0;
    Http::fake(function ($request) use (&$productSetCalls, $product) {
        $query = (string) ($request->data()['query'] ?? '');
        if (str_contains($query, 'mutation ProductSetCreate') || str_contains($query, 'inventorySetQuantities') || str_contains($query, 'inventoryItemUpdate')) {
            $productSetCalls++;
        }

        return draftCreationLookupResponse($query, $product)
            ?? throw new RuntimeException('Unexpected Shopify GraphQL call in incomplete creation test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));
    $warning = collect($draft->fresh()->shopifySyncWarnings())->firstWhere('field', 'shopify_creation_review');

    expect($result['created'])->toBe(0)
        ->and($result['failed'])->toBe(1)
        ->and($result['failures'][0]['reason'])->toBe('manual_review')
        ->and($productSetCalls)->toBe(0)
        ->and($draft->fresh()->handle)->toBeNull()
        ->and($warning['label'])->toBe('Shopify creation needs review');
});

it('does not send a second productSet when Shopify returns no product', function (): void {
    $draft = createApprovedShopifyDraft([
        'title' => 'Missing Product Bracelet',
        'sku' => 'MISSING-SET',
        'variant_price' => '155.00',
        'variant_compare_at_price' => null,
    ]);
    configureDraftShopify();

    $productSetCalls = 0;
    Http::fake(function ($request) use (&$productSetCalls) {
        $query = (string) ($request->data()['query'] ?? '');

        if ($lookup = draftCreationLookupResponse($query)) {
            return $lookup;
        }

        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetCalls++;

            return Http::response(['data' => ['productSet' => [
                'product' => null,
                'userErrors' => [[
                    'field' => ['input'],
                    'message' => 'Product could not be created.',
                    'code' => 'INVALID',
                ]],
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in missing productSet response test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(0)
        ->and($result['failed'])->toBe(1)
        ->and($result['failures'][0]['reason'])->toBe('shopify_user_error')
        ->and($productSetCalls)->toBe(1)
        ->and($draft->fresh()->handle)->toBeNull();
});

it('omits inventory quantities when creating a stack or bundle', function (string $type): void {
    $draft = createApprovedShopifyDraft([
        'title' => $type.' Create',
        'type' => $type,
        'tags' => 'gift',
        'sku' => null,
        'variant_price' => '240.00',
        'variant_compare_at_price' => null,
        'variant_inventory_qty' => 15,
    ]);
    configureDraftShopify();

    $variant = null;
    Http::fake(function ($request) use (&$variant, $draft) {
        $query = (string) ($request->data()['query'] ?? '');
        $variables = (array) ($request->data()['variables'] ?? []);

        if ($lookup = draftCreationLookupResponse($query)) {
            return $lookup;
        }

        if (str_contains($query, 'mutation ProductSetCreate')) {
            $variant = $variables['input']['variants'][0] ?? null;
            expect($variables)->not->toHaveKey('identifier')
                ->and($query)->not->toContain('identifier:');

            return Http::response(['data' => ['productSet' => [
                'product' => createdDraftProduct($draft, 'gid://shopify/Product/1701', 'stack-or-bundle', 'gid://shopify/ProductVariant/1701', 'gid://shopify/InventoryItem/1701'),
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in stack or bundle create test.');
    });

    $result = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft]));

    expect($result['created'])->toBe(1)
        ->and($variant)->not->toHaveKey('inventoryQuantities')
        ->and($variant)->not->toHaveKey('inventoryItem')
        ->and(json_encode($variant))->not->toContain('15')
        ->and($draft->fresh()->handle)->toBe('stack-or-bundle');
})->with(['Stacks', 'Bundles']);

it('does not overwrite inventory when the created product does not start at zero', function (): void {
    $draft = createApprovedShopifyDraft([
        'title' => 'Stocked Bracelet',
        'sku' => 'STOCKED-1',
        'variant_price' => '190.00',
        'variant_compare_at_price' => null,
    ]);
    configureDraftShopify();

    $created = false;
    $productSetCalls = 0;
    Http::fake(function ($request) use (&$created, &$productSetCalls, $draft) {
        $query = (string) ($request->data()['query'] ?? '');

        if (str_contains($query, 'metafieldDefinitions')) {
            return Http::response(['data' => ['metafieldDefinitions' => ['nodes' => [['id' => 'gid://shopify/MetafieldDefinition/1', 'type' => ['name' => 'id']]]]]]);
        }

        if (str_contains($query, 'productByIdentifier')) {
            return Http::response(['data' => ['productByIdentifier' => $created ? createdDraftProduct(
                $draft,
                'gid://shopify/Product/1801',
                'stocked-bracelet',
                'gid://shopify/ProductVariant/1801',
                'gid://shopify/InventoryItem/1801',
                tracked: true,
                onHand: 5,
            ) : null]]);
        }

        if (str_contains($query, 'query VariantsBySku')) {
            return Http::response(['data' => ['productVariants' => ['nodes' => []]]]);
        }

        if (str_contains($query, 'mutation ProductSetCreate')) {
            $productSetCalls++;
            $created = true;

            return Http::response(['data' => ['productSet' => [
                'product' => createdDraftProduct(
                    $draft,
                    'gid://shopify/Product/1801',
                    'stocked-bracelet',
                    'gid://shopify/ProductVariant/1801',
                    'gid://shopify/InventoryItem/1801',
                    tracked: true,
                    onHand: 5,
                ),
                'userErrors' => [],
            ]]]);
        }

        if (str_contains($query, 'inventorySetQuantities') || str_contains($query, 'inventoryItemUpdate')) {
            throw new RuntimeException('Creation attempted to overwrite inventory.');
        }

        if (str_contains($query, 'query AdditionalProductTags')) {
            return Http::response(['data' => ['product' => [
                'id' => 'gid://shopify/Product/1801',
                'tags' => [],
            ]]]);
        }

        if (str_contains($query, 'tagsAdd')) {
            return Http::response(['data' => ['tagsAdd' => [
                'node' => ['id' => 'gid://shopify/Product/1801'],
                'userErrors' => [],
            ]]]);
        }

        throw new RuntimeException('Unexpected Shopify GraphQL call in existing inventory protection test.');
    });

    $first = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft->fresh()]));

    expect($first['created'])->toBe(0)
        ->and($first['failed'])->toBe(1)
        ->and($first['failures'][0]['reason'])->toBe('manual_review')
        ->and($productSetCalls)->toBe(1)
        ->and($draft->fresh()->handle)->toBeNull();

    $second = app(NewProductDraftShopifyCreator::class)->createApprovedDrafts(collect([$draft->fresh()]));

    expect($second['created'])->toBe(1)
        ->and($productSetCalls)->toBe(1)
        ->and($draft->fresh()->handle)->toBe('stocked-bracelet');
});

function createWorkflowTestProduct(array $overrides = []): Product
{
    $user = User::factory()->create();

    $import = Import::create([
        'filename' => 'workflow-test.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
        'created_by' => $user->id,
        'is_current' => true,
    ]);

    return Product::withoutEvents(fn (): Product => Product::create(array_merge([
        'import_id' => $import->id,
        'shopify_id' => 'gid://shopify/Product/1001',
        'handle' => 'workflow-test-product',
        'title' => 'Workflow Test Product',
        'product_category' => 'Apparel & Accessories > Jewelry > Bracelets',
        'type' => 'Bracelets',
        'status' => 'draft',
        'approval_version' => 1,
    ], $overrides)));
}

function approveWorkflowTestProduct(Product $product): void
{
    $firstApprover = User::factory()->create();
    $secondApprover = User::factory()->create();

    Approval::create([
        'product_id' => $product->id,
        'user_id' => $firstApprover->id,
        'approval_version' => $product->approval_version,
    ]);

    Approval::create([
        'product_id' => $product->id,
        'user_id' => $secondApprover->id,
        'approval_version' => $product->approval_version,
    ]);
}

function createWorkflowTestVariant(Product $product, array $overrides = []): Variant
{
    return Variant::withoutEvents(fn (): Variant => Variant::create(array_merge([
        'product_id' => $product->id,
        'shopify_id' => 'gid://shopify/ProductVariant/1001',
        'sync_state' => Variant::SYNC_STATE_SYNCED,
        'local_dirty' => false,
        'sku' => 'WORKFLOW-SKU',
        'barcode' => 'WORKFLOW-SKU',
        'price' => '200.00',
        'compare_at_price' => '250.00',
        'inventory_tracked' => true,
        'inventory_qty' => 8,
        'weight' => '1.000',
        'weight_unit' => 'g',
        'position' => 1,
    ], $overrides)));
}

function createApprovedShopifyDraft(array $overrides = []): NewProductDraft
{
    $draft = NewProductDraft::withoutEvents(fn (): NewProductDraft => NewProductDraft::create(array_merge([
        'title' => 'Created Bracelet',
        'type' => 'Bracelets',
        'tags' => 'bracelet',
        'status' => 'draft',
        'sku' => 'CREATE-1',
        'variant_price' => '180.00',
        'variant_compare_at_price' => '210.00',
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

function configureDraftShopify(): void
{
    config()->set('services.shopify.shop', 'test-shop.myshopify.com');
    config()->set('services.shopify.admin_access_token', 'test-token');
    config()->set('services.shopify.api_version', '2026-01');
    config()->set('services.shopify.inventory_location_id', 'gid://shopify/Location/7');
}

function draftCreationLookupResponse(string $query, mixed $productByIdentifier = null, array $variantNodes = []): mixed
{
    if (str_contains($query, 'metafieldDefinitions')) {
        return Http::response([
            'data' => [
                'metafieldDefinitions' => [
                    'nodes' => [['id' => 'gid://shopify/MetafieldDefinition/1', 'type' => ['name' => 'id']]],
                ],
            ],
        ]);
    }

    if (str_contains($query, 'productByIdentifier')) {
        return Http::response([
            'data' => [
                'productByIdentifier' => $productByIdentifier,
            ],
        ]);
    }

    if (str_contains($query, 'query VariantsBySku')) {
        return Http::response([
            'data' => [
                'productVariants' => [
                    'nodes' => $variantNodes,
                ],
            ],
        ]);
    }

    if (str_contains($query, 'query AdditionalProductTags')) {
        $id = is_array($productByIdentifier) ? (string) ($productByIdentifier['id'] ?? '') : '';

        return Http::response([
            'data' => [
                'product' => [
                    'id' => $id !== '' ? $id : 'gid://shopify/Product/0',
                    'tags' => [],
                ],
            ],
        ]);
    }

    if (str_contains($query, 'tagsAdd')) {
        $id = is_array($productByIdentifier) ? (string) ($productByIdentifier['id'] ?? '') : '';

        return Http::response([
            'data' => [
                'tagsAdd' => [
                    'node' => ['id' => $id !== '' ? $id : 'gid://shopify/Product/0'],
                    'userErrors' => [],
                ],
            ],
        ]);
    }

    return null;
}

/**
 * @return array<string, mixed>
 */
function createdDraftProduct(
    NewProductDraft $draft,
    string $productId,
    string $handle,
    string $variantId,
    string $inventoryItemId,
    bool $tracked = false,
    ?int $onHand = null,
    ?string $price = null,
    ?string $compareAt = null,
): array {
    $sku = trim((string) ($draft->sku ?? ''));
    $inventoryItem = [
        'id' => $inventoryItemId,
        'tracked' => $tracked,
        'sku' => $sku,
    ];
    if ($onHand !== null) {
        $inventoryItem['inventoryLevel'] = [
            'quantities' => [[
                'name' => 'on_hand',
                'quantity' => $onHand,
            ]],
        ];
    }

    return [
        'id' => $productId,
        'handle' => $handle,
        'status' => 'DRAFT',
        'metafield' => ['value' => (string) $draft->id],
        'creationKey' => filled($draft->shopify_creation_key) ? ['value' => (string) $draft->shopify_creation_key] : null,
        'variants' => [
            'nodes' => [[
                'id' => $variantId,
                'sku' => $sku,
                'barcode' => $sku,
                'price' => $price ?? number_format((float) $draft->variant_price, 2, '.', ''),
                'compareAtPrice' => $compareAt,
                'inventoryItem' => $inventoryItem,
            ]],
        ],
    ];
}

function workflowCompleteMediaProduct(array $product): array
{
    foreach (['media', 'images'] as $field) {
        $product[$field]['nodes'] ??= [];
        $product[$field]['pageInfo'] = ['hasNextPage' => false, 'endCursor' => null];
    }
    $product['media']['nodes'] = array_map(fn (array $node): array => array_merge(['status' => 'READY', 'fileStatus' => 'READY'], $node), $product['media']['nodes']);

    return $product;
}
