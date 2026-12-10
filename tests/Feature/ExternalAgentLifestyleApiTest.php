<?php

use App\Models\Image;
use App\Models\ImageAsset;
use App\Models\Import;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\ShopifyImageImportBatch;
use App\Models\ShopifyImageImportItem;
use App\Models\User;
use App\Models\Variant;
use App\Jobs\ImportShopifyProductImagesJob;
use App\Enums\PermissionEnum;
use App\Filament\Pages\ImportShopifyProductImages;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\RelationManagers\ImagesRelationManager;
use App\Services\ImageGenerationEvidence;
use App\Services\ShopifyImageImportService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    $db = DB::connection();
    if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
        throw new RuntimeException('Lifestyle API tests require in-memory SQLite.');
    }
    Http::fake();
    Bus::fake();
    Storage::fake('public');
    Storage::fake('shopify_product_images');
    config([
        'external_agent.token_hashes' => ['fixture' => hash('sha256', 'fixture-token')],
        'external_agent.read_statuses' => ['draft'],
        'external_agent.write_statuses' => ['draft', 'active'],
        'external_agent.original_sources' => [],
        'app.url' => 'http://localhost',
    ]);
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $this->withToken('fixture-token');
    $this->import = Import::create([
        'filename' => 'lifestyle.csv', 'mode' => 'overwrite', 'status' => 'ready',
        'created_by' => User::factory()->create()->id,
    ]);
});

function lifestyleProduct(Import $import, int $number, string $status = 'draft', array $overrides = []): Product
{
    $product = Product::withoutEvents(fn () => Product::create($overrides + [
        'import_id' => $import->id, 'shopify_id' => "gid://shopify/Product/{$number}",
        'handle' => "lifestyle-{$number}", 'status' => $status, 'title' => "Product {$number}",
    ]));
    Variant::withoutEvents(fn () => Variant::create([
        'product_id' => $product->id, 'sku' => "SKU-{$number}",
        'shopify_id' => "gid://shopify/ProductVariant/{$number}", 'last_shopify_seen_at' => now(),
    ]));

    return $product;
}

function lifestyleDraft(Product $product, ?int $lip, array $extra = []): NewProductDraft
{
    return NewProductDraft::withoutEvents(fn () => NewProductDraft::create($extra + [
        'shopify_id' => $product->shopify_id, 'handle' => $product->handle, 'lifestyle_image_position' => $lip,
    ]));
}

function lifestyleOriginal(Product $product, int $position, ?ShopifyImageImportBatch $batch = null): Image
{
    $bytes = "fixture original {$product->id}:{$position}";
    $sha = hash('sha256', $bytes);
    $path = 'product-image-assets/'.substr($sha, 0, 2).'/'.substr($sha, 2, 2)."/{$sha}.jpg";
    Storage::disk('public')->put($path, $bytes);
    $asset = ImageAsset::create([
        'sha256' => $sha, 'storage_disk' => 'public', 'storage_path' => $path,
        'mime_type' => 'image/jpeg', 'status' => ImageAsset::STATUS_AVAILABLE,
    ]);
    $image = Image::withoutEvents(fn () => Image::create([
        'product_id' => $product->id, 'position' => $position, 'image_asset_id' => $asset->id,
        's3_filename' => $batch ? "{$product->id}-{$position}.jpg" : null,
    ]));
    if ($batch) {
        ShopifyImageImportItem::create([
            'batch_id' => $batch->id, 's3_key' => "incoming/{$image->s3_filename}",
            'product_id' => $product->id, 'shopify_product_id' => $product->shopify_id, 'status' => 'updated',
        ]);
    }
    $evidence = config('external_agent.original_sources');
    $evidence[$product->id]['shopify_product_id'] = $product->shopify_id;
    $evidence[$product->id]['images'][$image->id] = $sha;
    config(['external_agent.original_sources' => $evidence]);

    return $image->refresh();
}

function lifestyleBatch(string $status = 'completed'): ShopifyImageImportBatch
{
    return ShopifyImageImportBatch::create(['s3_prefix' => 'incoming/test', 'status' => $status]);
}

it('returns one canonical candidate with multiple originals and a feasible occupied LIP', function (): void {
    $product = lifestyleProduct($this->import, 1);
    $draft = lifestyleDraft($product, 2, ['image_url' => 'https://example.test/draft.jpg']);
    $batch = lifestyleBatch();
    $first = lifestyleOriginal($product, 1, $batch);
    $second = lifestyleOriginal($product, 2, lifestyleBatch());
    $productBefore = $product->fresh()->getRawOriginal();
    $draftBefore = $draft->fresh()->getRawOriginal();
    $imageBefore = $first->fresh()->getRawOriginal();
    $outside = lifestyleProduct($this->import, 2, 'active');
    lifestyleDraft($outside, 1);
    ShopifyImageImportItem::create([
        'batch_id' => $batch->id, 's3_key' => 'incoming/other.jpg', 'product_id' => $outside->id, 'status' => 'failed',
    ]);
    $batch->update(['failed_count' => 1]);

    $this->getJson('/api/v1/lifestyle-candidates?per_page=1')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product_id', $product->id)->assertJsonPath('data.0.draft_id', $draft->id)
        ->assertJsonPath('data.0.lifestyle_image_position', 2)->assertJsonPath('data.0.generation_readiness', 'ready')
        ->assertJsonPath('data.0.original_source_images.0.image_id', $first->id)
        ->assertJsonPath('data.0.original_source_images.1.image_id', $second->id)
        ->assertJsonPath('data.0.image_acceptance.requirements.mime_types', ['image/jpeg', 'image/png'])
        ->assertJsonMissingPath('data.0.original_source_images.0.storage_path');
    $this->getJson("/api/v1/product-drafts/{$draft->id}")->assertOk()->assertJsonMissingPath('data.generation_readiness');
    expect($product->fresh()->getRawOriginal())->toBe($productBefore)
        ->and($draft->fresh()->getRawOriginal())->toBe($draftBefore)
        ->and($first->fresh()->getRawOriginal())->toBe($imageBefore);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('reports blockers for missing identity, handle, original and ambiguous LIP', function (): void {
    $unlinked = NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'title' => 'Draft only', 'lifestyle_image_position' => 1, 'image_url' => 'https://example.test/draft.jpg',
    ]));
    $blocked = lifestyleProduct($this->import, 3, overrides: ['handle' => '']);
    lifestyleDraft($blocked, 5);
    $readiness = $this->getJson("/api/v1/products/{$blocked->id}/lifestyle-readiness")->assertOk()
        ->assertJsonPath('data.generation_readiness', 'blocked')
        ->assertJsonPath('data.lifestyle_image_position', 5)
        ->assertJsonPath('data.effective_lifestyle_image_position', 1)
        ->assertJsonFragment(['code' => 'shopify_handle_missing'])
        ->assertJsonFragment(['code' => 'original_image_missing']);
    expect(collect($readiness->json('data.blockers'))->pluck('code'))->not->toContain('lip_infeasible');
    lifestyleDraft($blocked, 1, ['handle' => 'conflicting-lifestyle-draft']);
    $this->getJson("/api/v1/products/{$blocked->id}/lifestyle-readiness")
        ->assertJsonFragment(['code' => 'draft_association_unresolved'])->assertJsonFragment(['code' => 'lip_conflicting']);
    $this->getJson("/api/v1/product-drafts/{$unlinked->id}")->assertOk()->assertJsonPath('data.shopify_product_id', null);
    $this->getJson('/api/v1/lifestyle-candidates')->assertJsonCount(0, 'data');
});

it('distinguishes no LIP from unverified Shopify creation', function (): void {
    $noLip = lifestyleProduct($this->import, 4);
    lifestyleDraft($noLip, null);
    $this->getJson("/api/v1/products/{$noLip->id}/lifestyle-readiness")->assertJsonPath('data.generation_readiness', 'not_required');

    $product = lifestyleProduct($this->import, 5);
    Variant::query()->where('product_id', $product->id)->update([
        'shopify_id' => null,
        'last_shopify_seen_at' => null,
    ]);
    lifestyleDraft($product, 2, ['handle' => 'typed-handle-does-not-match']);
    lifestyleOriginal($product, 1, lifestyleBatch());
    config(['external_agent.original_sources' => []]);
    $response = $this->getJson("/api/v1/products/{$product->id}/lifestyle-readiness")
        ->assertJsonPath('data.generation_readiness', 'blocked')
        ->assertJsonFragment(['code' => 'shopify_creation_unverified'])
        ->assertJsonCount(0, 'data.original_source_images');
    expect(collect($response->json('data.blockers'))->pluck('code'))->not->toContain('original_identity_unresolved');

    $created = lifestyleProduct($this->import, 53);
    Variant::query()->where('product_id', $created->id)->update([
        'shopify_id' => null,
        'last_shopify_seen_at' => null,
    ]);
    lifestyleDraft($created, 1);
    lifestyleOriginal($created, 1, lifestyleBatch());
    $confirmed = $this->getJson("/api/v1/products/{$created->id}/lifestyle-readiness")->assertOk()
        ->assertJsonPath('data.generation_readiness', 'ready');
    expect(collect($confirmed->json('data.blockers'))->pluck('code'))->not->toContain('shopify_creation_unverified');
});

it('continues through a filtered page and blocks unresolved image processing per photograph', function (): void {
    $blocked = lifestyleProduct($this->import, 51);
    lifestyleDraft($blocked, 1);
    $image = lifestyleOriginal($blocked, 1, lifestyleBatch());
    DB::table('image_upload_operations')->insert([
        'id' => '00000000-0000-4000-8000-000000000001',
        'image_id' => $image->id,
        'active_image_id' => $image->id,
        'asset_key' => 'fixture-key',
        'image_asset_id' => $image->image_asset_id,
        'asset_sha256' => $image->imageAsset->sha256,
        'product_gid' => $blocked->shopify_id,
        'source_url' => 'https://example.test/source',
        'before_media_ids' => '[]',
        'status' => 'unknown',
    ]);
    $ready = lifestyleProduct($this->import, 52);
    lifestyleDraft($ready, 1);
    lifestyleOriginal($ready, 1, lifestyleBatch());

    $this->getJson("/api/v1/products/{$blocked->id}/lifestyle-readiness")
        ->assertJsonFragment(['code' => 'image_processing_pending']);
    $first = $this->getJson('/api/v1/lifestyle-candidates?per_page=1')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($first->json('next_page_url'))->assertOk()
        ->assertJsonPath('data.0.product_id', $ready->id)->assertJsonPath('next_page_url', null);
});

it('blocks relevant failed imports, partial sets and missing stored assets', function (): void {
    $product = lifestyleProduct($this->import, 6);
    lifestyleDraft($product, 1);
    $batch = lifestyleBatch();
    $image = lifestyleOriginal($product, 1, $batch);
    $item = ShopifyImageImportItem::query()->sole();
    $readiness = "/api/v1/products/{$product->id}/lifestyle-readiness";
    $item->update(['status' => 'failed']);
    $this->getJson($readiness)->assertJsonFragment(['code' => 'image_upload_incomplete']);
    $item->update(['status' => 'updated']);
    $batch->update(['status' => 'running']);
    $this->getJson($readiness)->assertJsonFragment(['code' => 'image_upload_incomplete']);
    $batch->update(['status' => 'completed']);
    $evidence = config('external_agent.original_sources');
    $evidence[$product->id]['images'][999] = str_repeat('a', 64);
    config(['external_agent.original_sources' => $evidence]);
    Storage::disk('public')->delete($image->imageAsset->storage_path);
    $this->getJson($readiness)->assertJsonFragment(['code' => 'source_image_unavailable'])
        ->assertJsonFragment(['code' => 'original_image_missing'])->assertJsonCount(0, 'data.original_source_images');
});

it('scopes signed original bytes to the parent and invalidates altered or stale links', function (): void {
    $product = lifestyleProduct($this->import, 7);
    lifestyleDraft($product, 1);
    $image = lifestyleOriginal($product, 1, lifestyleBatch());
    $url = $this->getJson("/api/v1/products/{$product->id}/lifestyle-readiness")->assertOk()
        ->json('data.original_source_images.0.url');
    $this->flushHeaders()->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
        ->assertStreamedContent("fixture original {$product->id}:1");
    $this->get(str_replace("/lifestyle-sources/{$image->id}", '/lifestyle-sources/999', $url))->assertForbidden();
    $this->get("/api/v1/products/{$product->id}/lifestyle-sources/{$image->id}")->assertForbidden();
    Product::query()->whereKey($product->id)->update(['status' => 'active']);
    $this->get($url)->assertNotFound();
    Product::query()->whereKey($product->id)->update(['status' => 'draft']);
    Image::query()->whereKey($image->id)->update(['photograph_version' => $image->photograph_version + 1]);
    $this->get($url)->assertNotFound();
    $this->travel(16)->minutes();
    $this->get($url)->assertForbidden();
    $this->getJson('/api/v1/lifestyle-candidates')->assertUnauthorized();
    $this->postJson('/api/v1/lifestyle-candidates')->assertMethodNotAllowed();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('selects component-owned originals in stack order for variable membership and keeps active details private', function (int $count): void {
    $stack = lifestyleProduct($this->import, 20, overrides: ['is_bundle' => true]);
    $ids = [];
    $originals = [];
    for ($index = 0; $index < $count; $index++) {
        $component = lifestyleProduct($this->import, 30 + $index, 'active');
        $ids[] = $component->id;
        $originals[] = lifestyleOriginal($component, 1);
    }
    $ids = array_reverse($ids);
    $originals = array_reverse($originals);
    lifestyleDraft($stack, 2, ['bundle_product_ids' => $ids, 'bundle_component_quantities' => [['product_id' => $ids[0], 'quantity' => 2]]]);
    Image::withoutEvents(fn () => Image::create(['product_id' => $stack->id, 'position' => 1, 'ownership' => 'stack_owned']));
    Image::withoutEvents(fn () => Image::create([
        'product_id' => $stack->id, 'position' => 2, 'ownership' => 'component_inherited', 'source_image_id' => $originals[0]->id,
    ]));
    $path = "/api/v1/products/{$stack->id}/lifestyle-readiness";
    $response = $this->getJson($path)->assertJsonPath('data.generation_readiness', 'ready')
        ->assertJsonCount($count, 'data.original_source_images')
        ->assertJsonPath('data.stack_components.0.quantity', 2);
    expect(array_column($response->json('data.original_source_images'), 'image_id'))->toBe(array_column($originals, 'id'));
    $this->getJson("/api/v1/products/{$ids[0]}")->assertNotFound();
    $this->get($response->json('data.original_source_images.0.url'))->assertOk();
    Product::query()->whereKey($stack->id)->update(['image_rebuild_status' => 'pending']);
    $this->getJson($path)->assertJsonFragment(['code' => 'stack_rebuild_pending']);
    Storage::disk('public')->delete($originals[0]->imageAsset->storage_path);
    $this->getJson($path)->assertJsonFragment(['code' => 'component_image_missing']);
    expect(Image::query()->where('product_id', $stack->id)->orderBy('position')->pluck('position')->all())->toBe([1, 2]);
})->with([2, 3]);

it('stays ready for generation when the stack has no lifestyle image and the component photograph is not at position 1', function (): void {
    $stack = lifestyleProduct($this->import, 21, overrides: ['is_bundle' => true]);
    $component = lifestyleProduct($this->import, 31, 'active');
    lifestyleOriginal($component, 3);
    lifestyleDraft($stack, 4, ['bundle_product_ids' => [$component->id]]);

    $this->getJson("/api/v1/products/{$stack->id}/lifestyle-readiness")
        ->assertOk()
        ->assertJsonPath('data.generation_readiness', 'ready')
        ->assertJsonPath('data.lifestyle_image_position', 4)
        ->assertJsonPath('data.effective_lifestyle_image_position', 1)
        ->assertJsonMissing(['code' => 'component_image_missing']);
    $this->getJson("/api/v1/products/{$stack->id}")
        ->assertOk()
        ->assertJsonPath('data.generation_readiness', 'ready')
        ->assertJsonCount(0, 'data.images')
        ->assertJsonPath('data.stack_components.0.images.0.position', 3);
});

function importLifestyleFiles(string $folder, array $files, bool $designated = false): ShopifyImageImportBatch
{
    foreach ($files as $name => $bytes) {
        Storage::disk('shopify_product_images')->put("incoming/{$folder}/{$name}", $bytes);
    }
    $batch = ShopifyImageImportBatch::create(['s3_prefix' => "incoming/{$folder}"]
        + ($designated ? ['originals_for_generation' => true] : []));
    (new ImportShopifyProductImagesJob($batch->id))->handle(app(ShopifyImageImportService::class));

    return $batch->refresh();
}

it('records the declared files for each product and leaves standard imports unclassified', function (): void {
    $first = lifestyleProduct($this->import, 61);
    $second = lifestyleProduct($this->import, 62);
    lifestyleDraft($first, 2);
    lifestyleDraft($second, 2);
    $standard = importLifestyleFiles('standard', ['SKU-61.jpg' => 'old original', 'SKU-61-2.jpg' => 'existing lifestyle']);
    expect($standard->originals_for_generation)->toBeFalse()
        ->and($standard->items()->whereNotNull('original_image_id')->count())->toBe(0)
        ->and($first->images()->orderBy('position')->pluck('position')->map(fn ($position) => (int) $position)->all())->toBe([1, 3]);

    $initial = importLifestyleFiles('originals', [
        'SKU-61.jpg' => 'declared original front',
        'SKU-61-1.jpg' => 'declared original back',
        'SKU-62.jpg' => '',
    ], true);
    expect($initial->items()->where('status', 'failed')->count())->toBe(1);
    $this->getJson('/api/v1/lifestyle-candidates')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product_id', $first->id)->assertJsonCount(2, 'data.0.original_source_images')
        ->assertJsonPath('data.0.original_source_images.0.source_basis', 'designated_upload');
    $this->getJson("/api/v1/products/{$second->id}/lifestyle-readiness")->assertJsonFragment(['code' => 'image_upload_incomplete']);
    $existing = $first->images()->where('position', 3)->firstOrFail();
    expect(app(ImageGenerationEvidence::class)->label($existing))->toBe('Unclassified');
    foreach ($initial->items()->where('status', 'updated')->get() as $item) {
        $image = Image::with('imageAsset')->findOrFail($item->original_image_id);
        expect($item->original_evidence)->toBe(ImageGenerationEvidence::pin($image, $image->imageAsset));
    }

    importLifestyleFiles('retry', ['SKU-62.jpg' => 'recovered original'], true);
    importLifestyleFiles('repeat', ['SKU-61.jpg' => 'declared original front'], true);
    $this->getJson('/api/v1/lifestyle-candidates')->assertJsonCount(2, 'data')
        ->assertJsonCount(2, 'data.0.original_source_images')->assertJsonCount(1, 'data.1.original_source_images');

    $pending = ShopifyImageImportBatch::create(['s3_prefix' => 'incoming/pending', 'status' => 'running', 'originals_for_generation' => true]);
    $pending->items()->create(['s3_key' => 'incoming/pending/SKU-62.jpg', 'product_id' => $second->id, 'sku' => 'SKU-62']);
    $this->getJson('/api/v1/lifestyle-candidates')->assertJsonCount(1, 'data')->assertJsonPath('data.0.product_id', $first->id);
    Http::assertNothingSent();
});

it('preserves selected photograph identity through reordering and rejects standard replacements and deletions', function (): void {
    $product = lifestyleProduct($this->import, 63);
    lifestyleDraft($product, 2);
    importLifestyleFiles('originals', ['SKU-63.jpg' => 'front', 'SKU-63-1.jpg' => 'back'], true);
    $images = $product->images()->with('imageAsset')->orderBy('position')->get();
    $evidence = app(ImageGenerationEvidence::class);
    Bus::fake();
    foreach ($images as $image) {
        $evidence->designate($image, 'original', true, $this->import->created_by, ImageGenerationEvidence::pin($image, $image->imageAsset));
    }
    Bus::assertNothingDispatched();
    $path = "/api/v1/products/{$product->id}/lifestyle-readiness";
    $response = $this->getJson($path)->assertJsonCount(2, 'data.original_source_images')
        ->assertJsonPath('data.original_source_images.0.source_basis', 'explicit_selection');
    $url = $response->json('data.original_source_images.0.url');

    Image::query()->whereKey($images[0]->id)->update(['position' => 3]);
    $this->getJson($path)->assertJsonPath('data.original_source_images.0.image_id', $images[0]->id);
    $this->get($url)->assertOk();
    importLifestyleFiles('ordinary', ['SKU-63-2.jpg' => 'unreviewed replacement']);
    $this->get($url)->assertNotFound();
    $this->getJson($path)->assertJsonFragment(['code' => 'original_image_missing'])->assertJsonCount(0, 'data.original_source_images');
    Image::query()->whereKey($images[1]->id)->update(['sync_state' => Image::SYNC_STATE_LOCAL_DELETED]);
    $this->getJson($path)->assertJsonFragment(['code' => 'original_image_missing']);
    $evidence->clearUnavailableSelections($product, $this->import->created_by);
    expect(DB::table('image_generation_designations')->where('product_id', $product->id)->where('selected', true)->count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps explicit source selection and does not treat unclassified component images as verified originals', function (): void {
    $stack = lifestyleProduct($this->import, 64, overrides: ['is_bundle' => true]);
    $component = lifestyleProduct($this->import, 65, 'active');
    $first = lifestyleOriginal($component, 1);
    $second = lifestyleOriginal($component, 2);
    config(['external_agent.original_sources' => []]);
    lifestyleDraft($stack, 1, ['bundle_product_ids' => [$component->id]]);
    $path = "/api/v1/products/{$stack->id}/lifestyle-readiness";
    $this->getJson($path)->assertJsonPath('data.generation_readiness', 'ready')
        ->assertJsonCount(0, 'data.original_source_images');

    $service = app(ImageGenerationEvidence::class);
    $service->designate($first, 'lifestyle', false, $this->import->created_by, ImageGenerationEvidence::pin($first, $first->imageAsset));
    $this->getJson($path)->assertJsonPath('data.generation_readiness', 'ready')
        ->assertJsonCount(0, 'data.original_source_images');
    $service->designate($second, 'original', true, $this->import->created_by, ImageGenerationEvidence::pin($second, $second->imageAsset));
    $this->getJson($path)->assertJsonPath('data.original_source_images.0.image_id', $second->id)
        ->assertJsonPath('data.original_source_images.0.source_basis', 'explicit_selection');
    $this->getJson("/api/v1/products/{$component->id}")->assertNotFound();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('lets an authorized product editor select a source through the existing images panel', function (): void {
    $user = User::findOrFail($this->import->created_by);
    $user->givePermissionTo(Permission::findOrCreate(PermissionEnum::ProductEdit->value));
    $user->givePermissionTo(Permission::findOrCreate(PermissionEnum::ShopifyImageImportAccess->value));
    $this->actingAs($user);
    $product = lifestyleProduct($this->import, 66);
    $image = lifestyleOriginal($product, 1);
    config(['external_agent.original_sources' => []]);

    Livewire::test(ImportShopifyProductImages::class)
        ->assertFormSet(['originals_for_generation' => false]);
    Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
        ->assertCanSeeTableRecords([$image])
        ->mountTableAction('editGenerationSource', $image)
        ->setTableActionData(['role' => 'original', 'selected' => true])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertSee('Selected generation source');

    expect((bool) DB::table('image_generation_designations')->where('image_id', $image->id)->value('selected'))->toBeTrue();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('binds a designated upload to managed storage when the existing local photo already has identical bytes', function (): void {
    $product = lifestyleProduct($this->import, 67);
    lifestyleDraft($product, 2);
    Storage::disk('public')->put('products/existing.jpg', 'unchanged photo');
    $image = Image::withoutEvents(fn () => Image::create([
        'product_id' => $product->id, 'position' => 1, 'image_path' => 'products/existing.jpg',
    ]));

    $batch = importLifestyleFiles('same-original', ['SKU-67.jpg' => 'unchanged photo'], true);
    expect($batch->items()->sole()->original_image_id)->toBe($image->id)
        ->and($image->refresh()->image_asset_id)->not->toBeNull();
    $this->getJson("/api/v1/products/{$product->id}/lifestyle-readiness")
        ->assertJsonPath('data.generation_readiness', 'ready')
        ->assertJsonPath('data.original_source_images.0.image_id', $image->id);
});

it('filters lifestyle candidates by sku before pagination without bypassing readiness', function (): void {
    $blocked = lifestyleProduct($this->import, 81);
    lifestyleDraft($blocked, 1);
    $early = lifestyleProduct($this->import, 71);
    lifestyleDraft($early, 1);
    lifestyleOriginal($early, 1, lifestyleBatch());
    $later = lifestyleProduct($this->import, 72);
    lifestyleDraft($later, 1);
    lifestyleOriginal($later, 1, lifestyleBatch());
    Variant::withoutEvents(fn () => Variant::create([
        'product_id' => $later->id, 'sku' => 'SKU-72-ALT',
        'shopify_id' => 'gid://shopify/ProductVariant/7201', 'last_shopify_seen_at' => now(),
    ]));
    $active = lifestyleProduct($this->import, 74, 'active');
    lifestyleDraft($active, 1);
    lifestyleOriginal($active, 1, lifestyleBatch());
    $sharedFirst = lifestyleProduct($this->import, 75);
    lifestyleDraft($sharedFirst, 1);
    lifestyleOriginal($sharedFirst, 1, lifestyleBatch());
    $sharedSecond = lifestyleProduct($this->import, 76);
    lifestyleDraft($sharedSecond, 1);
    lifestyleOriginal($sharedSecond, 1, lifestyleBatch());
    Variant::query()->where('product_id', $sharedSecond->id)->update(['sku' => 'SKU-75']);
    $noLip = lifestyleProduct($this->import, 79);
    lifestyleDraft($noLip, null);
    lifestyleOriginal($noLip, 1, lifestyleBatch());
    $ambiguous = lifestyleProduct($this->import, 77);
    lifestyleDraft($ambiguous, 1);
    lifestyleOriginal($ambiguous, 1, lifestyleBatch());
    Product::withoutEvents(fn () => Product::create([
        'import_id' => $this->import->id, 'shopify_id' => $ambiguous->shopify_id,
        'handle' => 'lifestyle-ambiguous', 'status' => 'draft', 'title' => 'Ambiguous',
    ]));

    $visible = collect($this->getJson('/api/v1/lifestyle-candidates?per_page=100')->assertOk()->json('data'))->pluck('product_id');
    expect($visible)->toContain($early->id, $later->id, $sharedFirst->id, $sharedSecond->id)
        ->not->toContain($blocked->id, $active->id, $noLip->id, $ambiguous->id);

    $this->getJson('/api/v1/lifestyle-candidates?sku=SKU-72&per_page=1')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product_id', $later->id)
        ->assertJsonPath('data.0.generation_readiness', 'ready')
        ->assertJsonPath('next_page_url', null);
    $this->getJson('/api/v1/lifestyle-candidates?sku=sku-71')->assertOk()->assertJsonPath('data.0.product_id', $early->id);
    $this->getJson('/api/v1/lifestyle-candidates?skus=SKU-72,SKU-72-ALT')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.product_id', $later->id);
    $shared = $this->getJson('/api/v1/lifestyle-candidates?sku=SKU-75')->assertOk()->assertJsonCount(2, 'data');
    expect(collect($shared->json('data'))->pluck('product_id')->all())->toBe([$sharedFirst->id, $sharedSecond->id]);
    $this->getJson('/api/v1/lifestyle-candidates?sku=SKU-81')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/products/{$blocked->id}/lifestyle-readiness")->assertOk()
        ->assertJsonPath('data.generation_readiness', 'blocked');
    $this->getJson('/api/v1/lifestyle-candidates?sku=SKU-74')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/lifestyle-candidates?sku=SKU-79')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/products/{$noLip->id}/lifestyle-readiness")->assertJsonPath('data.generation_readiness', 'not_required');
    $this->getJson('/api/v1/lifestyle-candidates?sku=SKU-77')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/lifestyle-candidates?sku='.rawurlencode('SKU%'))->assertOk()->assertJsonCount(0, 'data');

    $filtered = $this->getJson('/api/v1/lifestyle-candidates?skus=SKU-81,SKU-72&per_page=1')->assertOk()->assertJsonCount(0, 'data');
    expect(urldecode((string) $filtered->json('next_page_url')))->toContain('skus=SKU-81,SKU-72')->toContain('per_page=1');
    $this->getJson($filtered->json('next_page_url'))->assertOk()
        ->assertJsonPath('data.0.product_id', $later->id)
        ->assertJsonPath('data.0.generation_readiness', 'ready')
        ->assertJsonPath('next_page_url', null);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

function lifestyleCdnImage(Product $product, int $position, string $alt, array $extra = []): Image
{
    return Image::withoutEvents(fn () => Image::create($extra + [
        'product_id' => $product->id,
        'position' => $position,
        'alt_text' => $alt,
        'src' => "https://cdn.shopify.com/lifestyle-{$product->id}-{$position}.jpg",
    ]));
}

it('returns stack galleries and component images without exposing restricted products', function (): void {
    $stack = lifestyleProduct($this->import, 90, overrides: ['is_bundle' => true, 'title' => 'Three piece stack']);
    $third = lifestyleProduct($this->import, 93, 'active', ['title' => 'Component three']);
    $first = lifestyleProduct($this->import, 91, 'active', ['title' => 'Component one']);
    $second = lifestyleProduct($this->import, 92, 'active', ['title' => 'Component two']);
    $single = lifestyleProduct($this->import, 94, 'active', ['title' => 'Only component']);
    $singleStack = lifestyleProduct($this->import, 95, overrides: ['is_bundle' => true, 'title' => 'One piece stack']);
    $bare = lifestyleProduct($this->import, 96, 'active', ['title' => 'No photographs']);
    $incomplete = lifestyleProduct($this->import, 97, overrides: ['is_bundle' => true, 'title' => 'Incomplete stack']);
    $owned = lifestyleCdnImage($stack, 1, 'Stack front', ['ownership' => 'stack_owned']);
    $componentFront = lifestyleCdnImage($third, 1, 'Third front');
    lifestyleCdnImage($third, 2, 'Third back');
    lifestyleCdnImage($first, 1, 'First front');
    lifestyleCdnImage($second, 1, 'Second front');
    $inherited = lifestyleCdnImage($stack, 2, 'Inherited third', [
        'ownership' => 'component_inherited', 'source_image_id' => $componentFront->id,
    ]);
    lifestyleCdnImage($single, 1, 'Single front');
    lifestyleCdnImage($singleStack, 1, 'Single stack', ['ownership' => 'stack_owned']);
    lifestyleDraft($stack, 1, [
        'bundle_product_ids' => [$third->id, $first->id, $second->id],
        'bundle_component_quantities' => [['product_id' => $third->id, 'quantity' => 2]],
    ]);
    lifestyleDraft($singleStack, 1, ['bundle_product_ids' => [$single->id]]);
    lifestyleDraft($incomplete, 1, ['bundle_product_ids' => [$bare->id, 999999]]);

    $detail = $this->getJson('/api/v1/products?sku=SKU-90&include=details')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product_id', $stack->id)
        ->assertJsonPath('data.0.is_stack', true)
        ->assertJsonPath('data.0.generation_readiness', 'ready')
        ->assertJsonPath('data.0.lifestyle_image_position', 1)
        ->assertJsonPath('data.0.original_source_images', [])
        ->assertJsonPath('data.0.images.0.id', $owned->id)
        ->assertJsonPath('data.0.images.0.ownership', 'stack_owned')
        ->assertJsonPath('data.0.images.0.role', 'unclassified')
        ->assertJsonPath('data.0.images.0.source_basis', null)
        ->assertJsonPath('data.0.images.1.id', $inherited->id)
        ->assertJsonPath('data.0.images.1.ownership', 'component_inherited')
        ->assertJsonPath('data.0.images.1.source_image_id', $componentFront->id)
        ->assertJsonCount(3, 'data.0.stack_components')
        ->assertJsonPath('data.0.stack_components.0.product_id', $third->id)
        ->assertJsonPath('data.0.stack_components.0.sku', 'SKU-93')
        ->assertJsonPath('data.0.stack_components.0.title', 'Component three')
        ->assertJsonPath('data.0.stack_components.0.quantity', 2)
        ->assertJsonCount(2, 'data.0.stack_components.0.images')
        ->assertJsonPath('data.0.stack_components.0.images.0.alt_text', 'Third front')
        ->assertJsonPath('data.0.stack_components.0.images.0.url', "https://cdn.shopify.com/lifestyle-{$third->id}-1.jpg")
        ->assertJsonPath('data.0.stack_components.1.product_id', $first->id)
        ->assertJsonPath('data.0.stack_components.2.product_id', $second->id);
    expect($detail->json('data.0'))->toBe($this->getJson("/api/v1/products/{$stack->id}")->json('data'));
    $this->getJson('/api/v1/products?sku=SKU-95&include=details')->assertOk()
        ->assertJsonCount(1, 'data.0.stack_components')
        ->assertJsonPath('data.0.stack_components.0.product_id', $single->id)
        ->assertJsonPath('data.0.generation_readiness', 'ready');
    foreach ([$third, $first, $second, $single, $bare] as $component) {
        $this->getJson("/api/v1/products/{$component->id}")->assertNotFound();
        $this->getJson('/api/v1/products?sku='.$component->variants()->value('sku').'&include=details')
            ->assertOk()->assertJsonCount(0, 'data');
    }
    $blocked = $this->getJson('/api/v1/products?sku=SKU-97&include=details')->assertOk()
        ->assertJsonPath('data.0.generation_readiness', 'blocked')
        ->assertJsonFragment(['code' => 'component_image_missing'])
        ->assertJsonFragment(['code' => 'stack_membership_unresolved'])
        ->assertJsonCount(1, 'data.0.stack_components')
        ->assertJsonPath('data.0.stack_components.0.product_id', $bare->id)
        ->assertJsonPath('data.0.stack_components.0.images', []);
    expect($blocked->json('data.0.generation_readiness'))->toBe(
        $this->getJson("/api/v1/products/{$incomplete->id}/lifestyle-readiness")->json('data.generation_readiness')
    );
    expect(Image::query()->where('product_id', $stack->id)->orderBy('position')->pluck('position')->all())->toBe([1, 2]);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});
