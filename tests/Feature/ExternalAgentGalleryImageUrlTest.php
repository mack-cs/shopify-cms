<?php

use App\Models\Image;
use App\Models\ImageAsset;
use App\Models\Import;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $db = DB::connection();
    if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
        throw new RuntimeException('External agent API tests require in-memory SQLite.');
    }
    Storage::fake('public');
    Http::fake();
    config([
        'external_agent.token_hashes' => ['test-agent' => hash('sha256', 'fixture-agent-token')],
        'external_agent.read_statuses' => ['draft'],
        'external_agent.write_statuses' => [],
        'app.url' => 'http://localhost',
    ]);
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $this->withToken('fixture-agent-token');
    $this->import = Import::create([
        'created_by' => User::factory()->create()->id,
        'filename' => 'gallery-urls.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
    ]);
});

it('returns a signed full image for a cms-only upload and the shopify url only when it is current', function (): void {
    $local = galleryProduct($this->import, 20);
    galleryVariant($local);
    galleryDraft($local);
    $asset = galleryAsset('current-local-bytes');
    $image = galleryImage($local, $asset, [
        'sync_state' => Image::SYNC_STATE_LOCAL_NEW,
        'src' => 'https://cms.example.test/product-image-backups/'.$local->id.'/thumb.jpg',
    ]);

    $updated = galleryProduct($this->import, 21);
    galleryVariant($updated);
    galleryDraft($updated);
    $updatedAsset = galleryAsset('newer-local-bytes');
    galleryImage($updated, $updatedAsset, [
        'sync_state' => Image::SYNC_STATE_LOCAL_UPDATED,
        'needs_shopify_image_sync' => true,
        'src' => 'https://cdn.shopify.com/old-updated.jpg',
        'shopify_cdn_url' => 'https://cdn.shopify.com/old-updated.jpg',
        'last_shopify_synced_image_asset_id' => null,
    ]);

    $synced = galleryProduct($this->import, 22);
    galleryVariant($synced);
    galleryDraft($synced);
    $syncedAsset = galleryAsset('already-on-shopify');
    galleryImage($synced, $syncedAsset, [
        'sync_state' => Image::SYNC_STATE_SYNCED,
        'needs_shopify_image_sync' => false,
        'src' => 'https://cdn.shopify.com/current-synced.jpg',
        'shopify_cdn_url' => 'https://cdn.shopify.com/current-synced.jpg',
        'last_shopify_synced_image_asset_id' => $syncedAsset->id,
    ]);

    $missing = galleryProduct($this->import, 23);
    galleryVariant($missing);
    galleryDraft($missing);
    $missingAsset = galleryAsset('gone');
    Storage::disk('public')->delete($missingAsset->storage_path);
    galleryImage($missing, $missingAsset, ['sync_state' => Image::SYNC_STATE_LOCAL_NEW]);

    $localResponse = $this->getJson('/api/v1/products?sku=SKU-20&include=details')->assertOk()
        ->assertJsonPath('data.0.images.0.id', $image->id)
        ->assertJsonPath('data.0.images.0.role', 'unclassified')
        ->assertJsonPath('data.0.generation_readiness', 'ready');
    $localUrl = $localResponse->json('data.0.images.0.url');
    $updatedUrl = $this->getJson('/api/v1/products?sku=SKU-21&include=details')->assertOk()
        ->assertJsonPath('data.0.generation_readiness', 'ready')
        ->json('data.0.images.0.url');
    $this->getJson('/api/v1/products?sku=SKU-22&include=details')->assertOk()
        ->assertJsonPath('data.0.images.0.url', 'https://cdn.shopify.com/current-synced.jpg')
        ->assertJsonPath('data.0.generation_readiness', 'ready');
    $this->getJson('/api/v1/products?sku=SKU-23&include=details')->assertOk()
        ->assertJsonPath('data.0.images.0.url', null)
        ->assertJsonPath('data.0.generation_readiness', 'blocked')
        ->assertJsonFragment(['code' => 'source_image_unavailable']);

    expect($localUrl)->toBeString()->not->toContain('cdn.shopify.com')->toContain('/gallery-images/'.$image->id);
    expect($updatedUrl)->not->toContain('cdn.shopify.com');
    $this->flushHeaders();
    $this->get($localUrl)->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertStreamedContent('current-local-bytes');
    $this->get($updatedUrl)->assertOk()->assertStreamedContent('newer-local-bytes');

    Product::query()->whereKey($local->id)->update(['status' => 'archived']);
    $this->get($localUrl)->assertNotFound();
});

it('delivers stack-owned, inherited and component images from managed storage', function (): void {
    $stack = galleryProduct($this->import, 30, overrides: ['is_bundle' => true, 'title' => 'Stack']);
    galleryVariant($stack, 'STACK-30');
    $component = galleryProduct($this->import, 31, 'active', ['title' => 'Component']);
    galleryVariant($component, 'SKU-31');
    $ownedAsset = galleryAsset('stack-owned-bytes');
    $owned = galleryImage($stack, $ownedAsset, [
        'ownership' => 'stack_owned',
        'sync_state' => Image::SYNC_STATE_LOCAL_NEW,
        'position' => 1,
    ]);
    $componentAsset = galleryAsset('component-bytes');
    $componentImage = galleryImage($component, $componentAsset, [
        'sync_state' => Image::SYNC_STATE_LOCAL_NEW,
        'position' => 1,
        'alt_text' => 'Component front',
    ]);
    $inheritedAsset = galleryAsset('inherited-bytes');
    $inherited = galleryImage($stack, $inheritedAsset, [
        'ownership' => 'component_inherited',
        'source_image_id' => $componentImage->id,
        'sync_state' => Image::SYNC_STATE_LOCAL_NEW,
        'position' => 2,
        'alt_text' => 'Inherited',
    ]);
    galleryDraft($stack, [
        'bundle_product_ids' => [$component->id],
        'bundle_component_quantities' => [['product_id' => $component->id, 'quantity' => 1]],
    ]);

    $detail = $this->getJson('/api/v1/products?sku=STACK-30&include=details')->assertOk()
        ->assertJsonPath('data.0.images.0.id', $owned->id)
        ->assertJsonPath('data.0.images.0.ownership', 'stack_owned')
        ->assertJsonPath('data.0.images.1.id', $inherited->id)
        ->assertJsonPath('data.0.images.1.ownership', 'component_inherited')
        ->assertJsonPath('data.0.stack_components.0.images.0.id', $componentImage->id)
        ->assertJsonPath('data.0.stack_components.0.images.0.role', 'unclassified');

    $ownedUrl = $detail->json('data.0.images.0.url');
    $inheritedUrl = $detail->json('data.0.images.1.url');
    $componentUrl = $detail->json('data.0.stack_components.0.images.0.url');
    $this->flushHeaders();
    $this->get($ownedUrl)->assertOk()->assertStreamedContent('stack-owned-bytes');
    $this->get($inheritedUrl)->assertOk()->assertStreamedContent('inherited-bytes');
    $this->get($componentUrl)->assertOk()->assertStreamedContent('component-bytes');
    $this->withToken('fixture-agent-token')->getJson("/api/v1/products/{$component->id}")->assertNotFound();
});

function galleryProduct(Import $import, int $number, string $status = 'draft', array $overrides = []): Product
{
    return Product::withoutEvents(fn () => Product::create($overrides + [
        'import_id' => $import->id,
        'shopify_id' => "gid://shopify/Product/{$number}",
        'handle' => "gallery-{$number}",
        'status' => $status,
        'title' => "Gallery {$number}",
    ]));
}

function galleryVariant(Product $product, ?string $sku = null): void
{
    Variant::withoutEvents(fn () => Variant::create([
        'product_id' => $product->id,
        'sku' => $sku ?? 'SKU-'.str($product->shopify_id)->afterLast('/'),
        'shopify_id' => 'gid://shopify/ProductVariant/'.$product->id,
        'last_shopify_seen_at' => now(),
    ]));
}

function galleryDraft(Product $product, array $extra = []): void
{
    NewProductDraft::withoutEvents(fn () => NewProductDraft::create($extra + [
        'shopify_id' => $product->shopify_id,
        'handle' => $product->handle,
        'lifestyle_image_position' => 1,
    ]));
}

function galleryAsset(string $bytes): ImageAsset
{
    $sha = hash('sha256', $bytes);
    $path = 'product-image-assets/'.substr($sha, 0, 2).'/'.substr($sha, 2, 2)."/{$sha}.jpg";
    Storage::disk('public')->put($path, $bytes);

    return ImageAsset::create([
        'sha256' => $sha,
        'storage_disk' => 'public',
        'storage_path' => $path,
        'mime_type' => 'image/jpeg',
        'extension' => 'jpg',
        'file_size' => strlen($bytes),
        'status' => ImageAsset::STATUS_AVAILABLE,
    ]);
}

function galleryImage(Product $product, ImageAsset $asset, array $extra = []): Image
{
    return Image::withoutEvents(fn () => Image::create($extra + [
        'product_id' => $product->id,
        'position' => 1,
        'alt_text' => 'Gallery',
        'image_asset_id' => $asset->id,
        'image_path' => $asset->storage_path,
        'photograph_version' => 1,
    ]));
}
