<?php

use App\Models\Image;
use App\Models\Import;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $db = DB::connection();
    if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
        throw new RuntimeException('External agent API tests require in-memory SQLite.');
    }
    config([
        'external_agent.token_hashes' => ['test-agent' => hash('sha256', 'fixture-agent-token')],
        'external_agent.read_statuses' => ['draft'],
        'external_agent.write_statuses' => [],
        'shopify_sync.analytics_export_token' => 'fixture-analytics-token',
    ]);
    Http::fake();
    Bus::fake();
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $this->withToken('fixture-agent-token');
    $this->apiImport = Import::create([
        'created_by' => User::factory()->create()->id,
        'filename' => 'agent-test.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
    ]);
});

function agentApiProduct(Import $import, int $shopifyId, string $status): Product
{
    return Product::withoutEvents(fn () => Product::create([
        'import_id' => $import->id,
        'shopify_id' => "gid://shopify/Product/{$shopifyId}",
        'status' => $status,
        'title' => "Product {$shopifyId}",
        'handle' => "api-product-{$shopifyId}",
    ]));
}

function agentApiVariant(Product $product, string $sku, array $extra = []): Variant
{
    return Variant::withoutEvents(fn () => Variant::create($extra + [
        'product_id' => $product->id,
        'sku' => $sku,
    ]));
}

it('requires a dedicated credential and fails closed without configured agents', function (): void {
    $this->flushHeaders()->get('/api/v1/products')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
    $this->withToken('fixture-analytics-token')->getJson('/api/v1/product-drafts')->assertUnauthorized();
    $this->withToken('fixture-agent-token')->getJson('/api/v1/products')
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    config(['external_agent.token_hashes' => []]);
    $this->getJson('/api/v1/products')->assertUnauthorized();
});

it('uses the linked Shopify status and fails closed on unresolved draft identity', function (): void {
    $draftProduct = agentApiProduct($this->apiImport, 1, ' Draft ');
    $active = agentApiProduct($this->apiImport, 2, 'active');
    $archived = agentApiProduct($this->apiImport, 3, 'archived');
    $localDraft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['title' => 'Local', 'sku' => 'LOCAL', 'status' => 'active', 'lifestyle_image_position' => 2]));
    $linkedDraft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['shopify_id' => $draftProduct->shopify_id, 'status' => 'draft', 'lifestyle_image_position' => 4]));
    $activeDraft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['shopify_id' => $active->shopify_id, 'status' => 'draft']));
    $unverified = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['shopify_id' => 'gid://shopify/Product/404', 'status' => 'draft']));
    $handleMatch = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['handle' => $active->handle, 'status' => 'draft']));
    Variant::withoutEvents(fn () => Variant::create(['product_id' => $active->id, 'sku' => 'ACTIVE-SKU']));
    $skuMatch = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['sku' => ' active-sku ', 'status' => 'draft']));

    $this->getJson('/api/v1/products')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $draftProduct->id)->assertJsonPath('data.0.lifestyle_image_position', 4);
    $this->getJson('/api/v1/product-drafts')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $localDraft->id)->assertJsonPath('data.0.status', 'draft')
        ->assertJsonPath('data.0.draft_status', 'active')->assertJsonPath('data.0.shopify_product_id', null)
        ->assertJsonPath('data.1.id', $linkedDraft->id)->assertJsonPath('data.1.product_id', $draftProduct->id);
    foreach ([$active, $archived] as $product) {
        $this->getJson("/api/v1/products/{$product->id}")->assertNotFound();
    }
    foreach ([$activeDraft, $unverified, $handleMatch, $skuMatch] as $draft) {
        $this->getJson("/api/v1/product-drafts/{$draft->id}")->assertNotFound();
    }
});

it('expands readable statuses independently of the configured future write scope', function (): void {
    $active = agentApiProduct($this->apiImport, 10, 'active');
    $archived = agentApiProduct($this->apiImport, 11, 'archived');
    $unlisted = agentApiProduct($this->apiImport, 12, 'unlisted');
    $draft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['shopify_id' => $active->shopify_id, 'status' => 'draft']));

    config(['external_agent.write_statuses' => ['active', 'archived', 'unlisted']]);
    $this->getJson("/api/v1/products/{$active->id}")->assertNotFound();
    config(['external_agent.read_statuses' => [' ACTIVE ', 'archived', 'unlisted'], 'external_agent.write_statuses' => []]);
    $this->getJson('/api/v1/products?per_page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $active->id);
    $this->getJson('/api/v1/products?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $archived->id);
    $this->getJson("/api/v1/products/{$unlisted->id}")->assertOk()->assertJsonPath('data.status', 'unlisted');
    $this->getJson("/api/v1/product-drafts/{$draft->id}")->assertOk()->assertJsonPath('data.status', 'active');
    $this->getJson('/api/v1/products?per_page=101')->assertUnprocessable();
    $this->postJson('/api/v1/products', ['title' => 'Changed'])->assertMethodNotAllowed();
    $this->patchJson("/api/v1/products/{$active->id}", ['tags' => ['changed']])->assertMethodNotAllowed();
    config(['external_agent.read_statuses' => []]);
    $this->getJson('/api/v1/products')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/product-drafts')->assertOk()->assertJsonCount(0, 'data');
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('withholds an ambiguous Shopify identity across product statuses', function (): void {
    $product = agentApiProduct($this->apiImport, 31, 'draft');
    Product::withoutEvents(fn () => Product::create([
        'import_id' => $this->apiImport->id,
        'shopify_id' => $product->shopify_id,
        'status' => 'active',
        'title' => 'Conflicting product',
        'handle' => 'api-conflicting-handle',
    ]));
    $draft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['shopify_id' => $product->shopify_id]));

    $this->getJson('/api/v1/products')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/products/{$product->id}")->assertNotFound();
    $this->getJson("/api/v1/product-drafts/{$draft->id}")->assertNotFound();
});

it('returns permitted product details and hides raw internal fields and out-of-scope components', function (): void {
    $product = agentApiProduct($this->apiImport, 21, 'draft');
    $component = agentApiProduct($this->apiImport, 22, 'draft');
    $active = agentApiProduct($this->apiImport, 23, 'active');
    $draft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'shopify_id' => $product->shopify_id,
        'bundle_product_ids' => [$component->id, $active->id],
        'lifestyle_image_position' => 3,
        'payload' => ['internal' => 'hidden'],
    ]));
    Variant::withoutEvents(fn () => Variant::create(['product_id' => $product->id, 'sku' => 'API-21', 'price' => 12.50]));
    Image::withoutEvents(fn () => Image::create([
        'product_id' => $product->id, 'position' => 1, 'alt_text' => 'Blue bracelet',
        'src' => 'https://cdn.shopify.com/example.jpg', 'image_path' => 'private-path.jpg',
    ]));
    $activeImage = Image::withoutEvents(fn () => Image::create(['product_id' => $active->id]));
    Image::withoutEvents(fn () => Image::create([
        'product_id' => $product->id, 'position' => 2, 'source_image_id' => $activeImage->id,
        'ownership' => 'component_inherited', 'src' => 'https://cdn.shopify.com/component.jpg',
    ]));

    $this->getJson("/api/v1/products/{$product->id}")->assertOk()
        ->assertJsonPath('data.sku', 'API-21')
        ->assertJsonPath('data.variants.0.price', '12.50')
        ->assertJsonCount(1, 'data.images')
        ->assertJsonPath('data.images.0.alt_text', 'Blue bracelet')
        ->assertJsonPath('data.images.0.url', 'https://cdn.shopify.com/example.jpg')
        ->assertJsonMissingPath('data.images.0.image_path');
    $this->getJson("/api/v1/product-drafts/{$draft->id}")->assertOk()
        ->assertJsonPath('data.lifestyle_image_position', 3)->assertJsonMissingPath('data.payload')
        ->assertJsonCount(1, 'data.stack_components')
        ->assertJsonPath('data.stack_components.0.product_id', $component->id);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('filters products by exact case-insensitive variant sku before pagination', function (): void {
    $other = agentApiProduct($this->apiImport, 401, 'draft');
    agentApiVariant($other, 'OTHER');
    $match = agentApiProduct($this->apiImport, 402, 'draft');
    agentApiVariant($match, ' LRB0015 ');
    $prefix = agentApiProduct($this->apiImport, 403, 'draft');
    agentApiVariant($prefix, 'LRB00150');
    $multi = agentApiProduct($this->apiImport, 404, 'draft');
    agentApiVariant($multi, 'PRIMARY', ['position' => 1]);
    agentApiVariant($multi, 'SECOND', ['position' => 2]);
    $sharedFirst = agentApiProduct($this->apiImport, 405, 'draft');
    agentApiVariant($sharedFirst, 'SHARED');
    $sharedSecond = agentApiProduct($this->apiImport, 406, 'draft');
    agentApiVariant($sharedSecond, 'shared');
    $retired = agentApiProduct($this->apiImport, 407, 'draft');
    agentApiVariant($retired, 'GONE', ['sync_state' => Variant::SYNC_STATE_LOCAL_DELETED]);
    agentApiVariant($retired, 'KEEP', ['position' => 1]);
    $hidden = agentApiProduct($this->apiImport, 408, 'active');
    agentApiVariant($hidden, 'HIDDEN');
    $ambiguous = agentApiProduct($this->apiImport, 409, 'draft');
    agentApiVariant($ambiguous, 'AMBIG');
    Product::withoutEvents(fn () => Product::create([
        'import_id' => $this->apiImport->id,
        'shopify_id' => $ambiguous->shopify_id,
        'status' => 'draft',
        'title' => 'Ambiguous twin',
        'handle' => 'api-ambiguous-twin',
    ]));

    $unfiltered = collect($this->getJson('/api/v1/products')->assertOk()->json('data'))->pluck('id');
    expect($unfiltered)->toContain($other->id, $match->id, $prefix->id, $multi->id, $sharedFirst->id, $sharedSecond->id, $retired->id)
        ->not->toContain($hidden->id, $ambiguous->id);

    $this->getJson('/api/v1/products?sku=LRB0015&per_page=1')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $match->id)
        ->assertJsonPath('data.0.sku', ' LRB0015 ')
        ->assertJsonPath('next_page_url', null);
    $this->getJson('/api/v1/products?sku=lrb0015')->assertOk()->assertJsonPath('data.0.id', $match->id);
    $this->getJson('/api/v1/products?sku=LRB001')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/products?sku=LRB00150')->assertOk()->assertJsonPath('data.0.id', $prefix->id);
    $this->getJson('/api/v1/products?sku='.rawurlencode('%'))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/products?sku='.rawurlencode('LRB%'))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/products?sku='.rawurlencode("' OR 1=1 --"))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/products?sku=SECOND')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $multi->id)
        ->assertJsonPath('data.0.sku', 'PRIMARY');
    $this->getJson('/api/v1/products?skus=PRIMARY,SECOND')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $multi->id);
    $listed = $this->getJson('/api/v1/products?skus=LRB0015,KEEP')->assertOk()->assertJsonCount(2, 'data');
    expect(collect($listed->json('data'))->pluck('id')->all())->toBe([$match->id, $retired->id]);
    $shared = $this->getJson('/api/v1/products?sku=SHARED')->assertOk()->assertJsonCount(2, 'data');
    expect(collect($shared->json('data'))->pluck('id')->all())->toBe([$sharedFirst->id, $sharedSecond->id]);
    $firstPage = $this->getJson('/api/v1/products?sku=SHARED&per_page=1')->assertOk()
        ->assertJsonPath('data.0.id', $sharedFirst->id);
    expect(urldecode((string) $firstPage->json('next_page_url')))->toContain('sku=SHARED')->toContain('per_page=1')->toContain('page=2');
    $this->getJson($firstPage->json('next_page_url'))->assertOk()
        ->assertJsonPath('data.0.id', $sharedSecond->id)->assertJsonPath('next_page_url', null);
    $this->getJson('/api/v1/products?sku=GONE')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/products?sku=HIDDEN')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/products?sku=AMBIG')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/products/{$ambiguous->id}")->assertNotFound();
    $this->getJson('/api/v1/products?sku=LRB0015&per_page=101')->assertUnprocessable()->assertJsonValidationErrors(['per_page']);
    $this->flushHeaders()->getJson('/api/v1/products?sku=LRB0015')->assertUnauthorized();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('filters drafts by draft sku and linked variant sku without exposing withheld records', function (): void {
    $other = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['title' => 'Other', 'sku' => 'OTHER-1', 'status' => 'active']));
    $twinFirst = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['title' => 'Twin one', 'sku' => 'Twin', 'status' => 'draft']));
    $twinSecond = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['title' => 'Twin two', 'sku' => ' twin ', 'status' => 'draft']));
    $linkedProduct = agentApiProduct($this->apiImport, 501, 'draft');
    agentApiVariant($linkedProduct, ' VAR-9 ', ['position' => 1]);
    agentApiVariant($linkedProduct, 'VAR-9B', ['position' => 2]);
    $linkedDraft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'shopify_id' => $linkedProduct->shopify_id, 'sku' => 'DRAFT-ONLY', 'status' => 'draft',
    ]));
    $collision = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['title' => 'Collision', 'sku' => 'var-9', 'status' => 'draft']));
    $active = agentApiProduct($this->apiImport, 502, 'active');
    agentApiVariant($active, 'ACT-1');
    $activeDraft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'shopify_id' => $active->shopify_id, 'sku' => 'ACT-1', 'status' => 'draft',
    ]));
    $retired = agentApiProduct($this->apiImport, 503, 'draft');
    agentApiVariant($retired, 'OLD', ['sync_state' => Variant::SYNC_STATE_REMOTE_DELETED]);
    agentApiVariant($retired, 'KEEP');
    $retiredDraft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['shopify_id' => $retired->shopify_id, 'status' => 'draft']));
    $ambiguous = agentApiProduct($this->apiImport, 504, 'draft');
    Product::withoutEvents(fn () => Product::create([
        'import_id' => $this->apiImport->id, 'shopify_id' => $ambiguous->shopify_id,
        'status' => 'draft', 'title' => 'Ambiguous', 'handle' => 'api-draft-ambiguous',
    ]));
    $ambiguousDraft = NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'shopify_id' => $ambiguous->shopify_id, 'sku' => 'AMBIG-D', 'status' => 'draft',
    ]));

    $visible = collect($this->getJson('/api/v1/product-drafts')->assertOk()->json('data'))->pluck('id');
    expect($visible)->toContain($other->id, $twinFirst->id, $twinSecond->id, $linkedDraft->id, $retiredDraft->id)
        ->not->toContain($collision->id, $activeDraft->id, $ambiguousDraft->id);

    $this->getJson('/api/v1/product-drafts?sku=other-1&per_page=1')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $other->id)->assertJsonPath('next_page_url', null);
    $twins = $this->getJson('/api/v1/product-drafts?sku=TWIN')->assertOk()->assertJsonCount(2, 'data');
    expect(collect($twins->json('data'))->pluck('id')->all())->toBe([$twinFirst->id, $twinSecond->id]);
    $firstPage = $this->getJson('/api/v1/product-drafts?sku=Twin&per_page=1')->assertOk()->assertJsonPath('data.0.id', $twinFirst->id);
    expect(urldecode((string) $firstPage->json('next_page_url')))->toContain('sku=Twin')->toContain('page=2');
    $this->getJson($firstPage->json('next_page_url'))->assertOk()
        ->assertJsonPath('data.0.id', $twinSecond->id)->assertJsonPath('next_page_url', null);
    $this->getJson('/api/v1/product-drafts?sku=var-9')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $linkedDraft->id)
        ->assertJsonPath('data.0.product_id', $linkedProduct->id)
        ->assertJsonPath('data.0.sku', 'DRAFT-ONLY');
    $this->getJson('/api/v1/product-drafts?skus=DRAFT-ONLY,VAR-9,VAR-9B')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $linkedDraft->id);
    $this->getJson('/api/v1/product-drafts?sku=OLD')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/product-drafts?sku=KEEP')->assertOk()->assertJsonPath('data.0.id', $retiredDraft->id);
    $this->getJson('/api/v1/product-drafts?sku=ACT-1')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/products?sku=ACT-1')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/product-drafts?sku=AMBIG-D')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/product-drafts/{$collision->id}")->assertNotFound();
    $this->getJson("/api/v1/product-drafts/{$activeDraft->id}")->assertNotFound();

    config(['external_agent.read_statuses' => ['active']]);
    $this->getJson('/api/v1/products?sku=ACT-1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $active->id);
    $this->getJson('/api/v1/product-drafts?sku=ACT-1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $activeDraft->id);
    $this->getJson('/api/v1/product-drafts?sku=OTHER-1')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/products?sku=VAR-9')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/product-drafts?sku=var-9')->assertOk()->assertJsonCount(0, 'data');
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('rejects empty or malformed sku filters on every list endpoint', function (): void {
    $match = agentApiProduct($this->apiImport, 601, 'draft');
    agentApiVariant($match, 'LRB0015');
    $second = agentApiProduct($this->apiImport, 602, 'draft');
    agentApiVariant($second, 'LRB0046');
    NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['title' => 'Listed', 'sku' => 'LRB0015', 'status' => 'draft']));

    $tooMany = implode(',', array_map(fn (int $i): string => 'SKU'.$i, range(1, 101)));
    foreach (['/api/v1/products', '/api/v1/product-drafts', '/api/v1/lifestyle-candidates'] as $path) {
        $this->getJson($path.'?sku=')->assertUnprocessable()->assertJsonMissingPath('data')->assertJsonValidationErrors(['sku']);
        $this->getJson($path.'?sku='.rawurlencode('   '))->assertUnprocessable()->assertJsonValidationErrors(['sku']);
        $this->getJson($path.'?skus=')->assertUnprocessable()->assertJsonValidationErrors(['skus']);
        $this->getJson($path.'?skus=,')->assertUnprocessable()->assertJsonValidationErrors(['skus']);
        $this->getJson($path.'?skus=LRB0015,')->assertUnprocessable()->assertJsonValidationErrors(['skus']);
        $this->getJson($path.'?skus=,LRB0015')->assertUnprocessable()->assertJsonValidationErrors(['skus']);
        $this->getJson($path.'?skus=LRB0015,,LRB0046')->assertUnprocessable()->assertJsonValidationErrors(['skus']);
        $this->getJson($path.'?sku=LRB0015&skus=LRB0046')->assertUnprocessable()->assertJsonValidationErrors(['sku']);
        $this->getJson($path.'?sku=LRB0015&skus=')->assertUnprocessable()->assertJsonValidationErrors(['sku']);
        $this->getJson($path.'?sku[]=LRB0015')->assertUnprocessable()->assertJsonValidationErrors(['sku']);
        $this->getJson($path.'?sku='.rawurlencode('LRB0015,LRB0046'))->assertUnprocessable()->assertJsonValidationErrors(['sku']);
        $this->getJson($path.'?sku='.rawurlencode("LRB\n0015"))->assertUnprocessable()->assertJsonValidationErrors(['sku']);
        $this->getJson($path.'?skus='.$tooMany)->assertUnprocessable()->assertJsonValidationErrors(['skus']);
    }

    $this->getJson('/api/v1/products?sku=')->assertJsonPath('errors.sku.0', 'The sku filter must be one non-empty SKU.');
    $this->getJson('/api/v1/products?skus=')->assertJsonPath('errors.skus.0', 'The skus filter must contain at least one SKU.');
    $this->getJson('/api/v1/products?sku=LRB0015,LRB0046')->assertJsonPath('errors.sku.0', 'Use the skus parameter to filter by more than one SKU.');
    $this->getJson('/api/v1/products?sku=LRB0015&skus=LRB0046')->assertJsonPath('errors.sku.0', 'Provide either sku or skus, not both.');
    $this->getJson('/api/v1/products?skus=LRB0015,')->assertJsonPath('errors.skus.0', 'The skus filter contains an empty SKU.');
    $this->getJson('/api/v1/products?skus='.$tooMany)->assertJsonPath('errors.skus.0', 'The skus filter cannot contain more than 100 SKUs.');
    $this->getJson('/api/v1/products?sku='.str_repeat('A', 256))->assertUnprocessable()->assertJsonValidationErrors(['sku']);
    $this->getJson('/api/v1/products?skus=LRB0015,'.str_repeat('B', 256))->assertUnprocessable()->assertJsonMissingPath('data');
    $found = $this->getJson('/api/v1/products?skus=LRB0015,LRB0046')->assertOk()->assertJsonCount(2, 'data');
    expect(collect($found->json('data'))->pluck('id')->all())->toBe([$match->id, $second->id]);
});

it('returns the same detailed product for an id and for one or more skus', function (): void {
    $first = agentApiProduct($this->apiImport, 701, 'draft');
    $first->forceFill([
        'tags' => 'Blue, Bracelet', 'body_html' => '<p>Blue bracelet</p>', 'seo_title' => 'Blue bracelet',
        'seo_description' => 'A blue bracelet', 'vendor' => 'Example', 'type' => 'Bracelet',
    ])->saveQuietly();
    agentApiVariant($first, 'LRB0015', [
        'shopify_id' => 'gid://shopify/ProductVariant/701', 'last_shopify_seen_at' => now(), 'position' => 1, 'price' => 18,
    ]);
    NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'shopify_id' => $first->shopify_id, 'lifestyle_image_position' => 2, 'status' => 'draft',
    ]));
    $later = Image::withoutEvents(fn () => Image::create([
        'product_id' => $first->id, 'position' => 2, 'alt_text' => 'Side', 'src' => 'https://cdn.shopify.com/lrb0015-side.jpg',
    ]));
    $front = Image::withoutEvents(fn () => Image::create([
        'product_id' => $first->id, 'position' => 1, 'alt_text' => 'Front', 'src' => 'https://cdn.shopify.com/lrb0015-front.jpg',
    ]));
    $second = agentApiProduct($this->apiImport, 702, 'draft');
    agentApiVariant($second, 'LRB0046', [
        'shopify_id' => 'gid://shopify/ProductVariant/702', 'last_shopify_seen_at' => now(), 'position' => 1,
    ]);
    NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'shopify_id' => $second->shopify_id, 'lifestyle_image_position' => 1, 'status' => 'draft',
    ]));
    Image::withoutEvents(fn () => Image::create([
        'product_id' => $second->id, 'position' => 1, 'alt_text' => 'Green', 'src' => 'https://cdn.shopify.com/lrb0046.jpg',
    ]));
    $hidden = agentApiProduct($this->apiImport, 703, 'active');
    agentApiVariant($hidden, 'HIDDEN-15');
    $noLip = agentApiProduct($this->apiImport, 704, 'draft');
    agentApiVariant($noLip, 'NOLIP', [
        'shopify_id' => 'gid://shopify/ProductVariant/704', 'last_shopify_seen_at' => now(),
    ]);
    NewProductDraft::withoutEvents(fn () => NewProductDraft::create(['shopify_id' => $noLip->shopify_id, 'status' => 'draft']));
    Image::withoutEvents(fn () => Image::create([
        'product_id' => $noLip->id, 'position' => 1, 'alt_text' => 'No lip', 'src' => 'https://cdn.shopify.com/nolip.jpg',
    ]));
    $noImages = agentApiProduct($this->apiImport, 705, 'draft');
    agentApiVariant($noImages, 'NOIMG', [
        'shopify_id' => 'gid://shopify/ProductVariant/705', 'last_shopify_seen_at' => now(),
    ]);
    NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'shopify_id' => $noImages->shopify_id, 'lifestyle_image_position' => 1, 'status' => 'draft',
    ]));

    $this->getJson('/api/v1/products?sku=LRB0015')->assertOk()
        ->assertJsonPath('data.0.id', $first->id)
        ->assertJsonPath('data.0.sku', 'LRB0015')
        ->assertJsonMissingPath('data.0.variants')
        ->assertJsonMissingPath('data.0.images')
        ->assertJsonMissingPath('data.0.generation_readiness');
    $listed = $this->getJson('/api/v1/products?sku=LRB0015&include=details')->assertOk()->assertJsonCount(1, 'data');
    $shown = $this->getJson("/api/v1/products/{$first->id}")->assertOk();
    expect($listed->json('data.0'))->toBe($shown->json('data'))
        ->and($shown->json('data.images.0.id'))->toBe($front->id)
        ->and($shown->json('data.images.1.id'))->toBe($later->id)
        ->and($shown->json('data.images.0.url'))->toBe('https://cdn.shopify.com/lrb0015-front.jpg')
        ->and($shown->json('data.images.0.alt_text'))->toBe('Front')
        ->and($shown->json('data.images.0.role'))->toBe('unclassified')
        ->and($shown->json('data.images.0.source_basis'))->toBeNull()
        ->and($shown->json('data.tags'))->toBe(['blue', 'bracelet'])
        ->and($shown->json('data.seo_title'))->toBe('Blue bracelet')
        ->and($shown->json('data.description_html'))->toBe('<p>Blue bracelet</p>')
        ->and($shown->json('data.variants.0.sku'))->toBe('LRB0015')
        ->and($shown->json('data.lifestyle_image_position'))->toBe(2)
        ->and($shown->json('data.generation_readiness'))->toBe('ready')
        ->and($shown->json('data.blockers'))->toBe([])
        ->and($shown->json('data.original_source_images'))->toBe([])
        ->and($shown->json('data.stack_components'))->toBe([])
        ->and($shown->json('data.is_stack'))->toBeFalse();
    $both = $this->getJson('/api/v1/products?skus=LRB0015,LRB0046&include=details')->assertOk()->assertJsonCount(2, 'data');
    expect(collect($both->json('data'))->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and(collect($both->json('data'))->pluck('generation_readiness')->all())->toBe(['ready', 'ready']);
    $page = $this->getJson('/api/v1/products?skus=LRB0015,LRB0046&include=details&per_page=1')->assertOk()
        ->assertJsonPath('data.0.id', $first->id);
    expect(urldecode((string) $page->json('next_page_url')))->toContain('include=details')->toContain('skus=LRB0015,LRB0046');
    $this->getJson('/api/v1/products?sku=HIDDEN-15&include=details')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/products/{$hidden->id}")->assertNotFound();
    $this->getJson('/api/v1/products?sku=NOLIP&include=details')->assertOk()
        ->assertJsonPath('data.0.generation_readiness', 'not_required');
    $this->getJson('/api/v1/lifestyle-candidates?sku=NOLIP')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/products?sku=NOIMG&include=details')->assertOk()
        ->assertJsonPath('data.0.generation_readiness', 'blocked')
        ->assertJsonFragment(['code' => 'original_image_missing']);
    $this->getJson('/api/v1/products?include=gallery')->assertUnprocessable()->assertJsonValidationErrors(['include']);
    $this->getJson('/api/v1/products?include=&sku=LRB0015')->assertUnprocessable()->assertJsonMissingPath('data');
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});
