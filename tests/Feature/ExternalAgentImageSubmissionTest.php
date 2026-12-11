<?php

use App\Jobs\RebuildDependentStackImagesJob;
use App\Jobs\SelectedProductImageShopifySyncJob;
use App\Models\ExternalAgentLifestyleSubmission;
use App\Models\Image;
use App\Models\Import;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\ComponentPhotographSelector;
use App\Services\ComponentStackPropagation;
use App\Services\ExternalAgentLifestyleSubmissionService;
use App\Services\ImageGenerationEvidence;
use App\Services\ImageOwnership;
use App\Services\ImageUploadOperations;
use App\Services\ProductImageBackupService;
use App\Services\ProductImageFilenameService;
use Illuminate\Http\UploadedFile;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $db = DB::connection();
    if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
        throw new RuntimeException('External agent API tests require in-memory SQLite.');
    }
    config([
        'external_agent.token_hashes' => ['test-agent' => hash('sha256', 'fixture-agent-token')],
        'external_agent.read_statuses' => ['draft'],
        'external_agent.write_statuses' => ['draft'],
        'external_agent.submissions_enabled' => true,
        'external_agent.submission_rate_per_minute' => 1000,
        'external_agent.submission_daily_limit' => 1000,
    ]);
    Http::fake();
    Bus::fake();
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $this->withToken('fixture-agent-token');
    $this->import = Import::create([
        'created_by' => User::factory()->create()->id,
        'filename' => 'image-submission.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
    ]);
    $this->reviewer = User::factory()->create();
});

function classifiedJpeg(int $width = 20, int $height = 30): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, 20, 70, 90));
    ob_start();
    imagejpeg($image, null, 80);
    $bytes = ob_get_clean();
    imagedestroy($image);

    return is_string($bytes) ? $bytes : '';
}

function classifiedProduct(Import $import, int $number, array $overrides = []): Product
{
    $product = Product::withoutEvents(fn () => Product::create($overrides + [
        'import_id' => $import->id,
        'shopify_id' => "gid://shopify/Product/{$number}",
        'handle' => $overrides['handle'] ?? "classified-{$number}",
        'status' => 'draft',
        'title' => "Classified {$number}",
        'approval_version' => 1,
        'first_image_auto_rename_completed_at' => now(),
    ]));
    Variant::withoutEvents(fn () => Variant::create([
        'product_id' => $product->id,
        'sku' => "SKU-{$number}",
        'shopify_id' => "gid://shopify/ProductVariant/{$number}",
        'last_shopify_seen_at' => now(),
    ]));

    return $product;
}

function classifiedPhotograph(Product $product, int $position, string $bytes, array $extra = []): Image
{
    $asset = app(ProductImageBackupService::class)->storeManagedUpload($bytes, 'jpg', 'image/jpeg', "photo-{$position}.jpg");

    return Image::withoutEvents(fn () => Image::create($extra + [
        'product_id' => $product->id,
        'position' => $position,
        'alt_text' => "Existing {$position}",
        'image_asset_id' => $asset->id,
        'image_path' => $asset->storage_path,
        'backup_status' => Image::BACKUP_STATUS_BACKED_UP,
        'backup_completed_at' => now(),
        'src' => "https://cdn.shopify.com/existing-{$product->id}-{$position}.jpg",
        'shopify_id' => $extra['shopify_id'] ?? "gid://shopify/MediaImage/{$product->id}{$position}",
        'needs_shopify_image_sync' => false,
        'alt_text_status' => Image::ALT_PUBLISHED,
        'sync_state' => Image::SYNC_STATE_SYNCED,
        'photograph_version' => 1,
    ]));
}

function submitClassified(Product $product, string $type, string $operation, string $key, ?string $bytes = null, ?string $alt = null, ?int $position = null)
{
    $sku = Variant::query()->where('product_id', $product->id)->value('sku');
    $payload = [
        'sku' => $sku,
        'image' => UploadedFile::fake()->createWithContent("{$type}.jpg", $bytes ?? classifiedJpeg()),
        'image_type' => $type,
        'operation' => $operation,
        'alt_text' => $alt ?? ($type === 'flat_lay' ? 'Products arranged on linen.' : 'A bracelet worn beside a window.'),
        'idempotency_key' => $key,
    ];
    if ($position !== null) {
        $payload['position'] = $position;
    }

    return test()->post('/api/v1/image-submissions', $payload);
}

function acceptClassified(string $key, User $reviewer): void
{
    app(ExternalAgentLifestyleSubmissionService::class)->approve(
        ExternalAgentLifestyleSubmission::query()->where('idempotency_key', $key)->firstOrFail(),
        $reviewer->id,
    );
}

function historicalStackPhotograph(Product $product, int $position, string $bytes, array $extra = []): Image
{
    return classifiedPhotograph($product, $position, $bytes, $extra + [
        'shopify_id' => "gid://shopify/ProductImage/{$product->id}{$position}",
        'ownership' => null,
        'source_image_id' => null,
        'approved_filename' => $product->handle."-{$position}-v1.jpg",
        'filename_version' => 1,
    ]);
}

function classifiedRole(Image $image): ?string
{
    $role = DB::table('image_generation_designations')->where('image_id', $image->id)->value('role');

    return is_string($role) ? $role : null;
}

it('places lifestyle and flat lay for an individual product in either acceptance order', function (): void {
    $orders = [
        ['lifestyle', 'flat_lay'],
        ['flat_lay', 'lifestyle'],
    ];
    foreach ($orders as $index => [$first, $second]) {
        $number = 410 + $index;
        $product = classifiedProduct($this->import, $number, ['handle' => "order-bracelet-{$number}"]);
        $original = classifiedPhotograph($product, 1, classifiedJpeg(11, 14));
        $extra = classifiedPhotograph($product, 2, classifiedJpeg(12, 15));
        app(ImageGenerationEvidence::class)->designate(
            $original,
            'original',
            true,
            $this->reviewer->id,
            ImageGenerationEvidence::pin($original->fresh(), $original->imageAsset),
        );

        $firstResponse = submitClassified($product, $first, 'insert', "order-{$number}-a", classifiedJpeg(30 + $index, 40));
        $firstResponse->assertCreated()
            ->assertJsonPath('data.image_type', $first)
            ->assertJsonPath('data.operation', 'insert')
            ->assertJsonPath('data.intended_position', $first === 'lifestyle' ? 2 : 3)
            ->assertJsonPath('data.effective_position', 2)
            ->assertJsonPath('data.awaiting_approval', true);
        $secondResponse = submitClassified($product, $second, 'insert', "order-{$number}-b", classifiedJpeg(32 + $index, 42));
        $secondResponse->assertCreated()
            ->assertJsonPath('data.intended_position', $second === 'lifestyle' ? 2 : 3);

        expect(Image::query()->where('product_id', $product->id)->count())->toBe(2);
        acceptClassified("order-{$number}-a", $this->reviewer);
        acceptClassified("order-{$number}-b", $this->reviewer);

        $gallery = Image::query()->where('product_id', $product->id)->orderBy('position')->get();
        expect($gallery->pluck('position')->all())->toBe([1, 2, 3, 4])
            ->and($gallery[0]->id)->toBe($original->id)
            ->and($gallery[0]->shopify_id)->toBe($original->shopify_id)
            ->and($gallery[0]->image_asset_id)->toBe($original->image_asset_id)
            ->and(classifiedRole($gallery[0]))->toBe('original')
            ->and(classifiedRole($gallery[1]))->toBe('lifestyle')
            ->and(classifiedRole($gallery[2]))->toBe('flat_lay')
            ->and($gallery[3]->id)->toBe($extra->id)
            ->and($gallery[3]->image_asset_id)->toBe($extra->image_asset_id)
            ->and($gallery[3]->shopify_id)->toBe($extra->shopify_id);
    }

    $lifestyleOnly = classifiedProduct($this->import, 412, ['handle' => 'lifestyle-only']);
    classifiedPhotograph($lifestyleOnly, 1, classifiedJpeg(13, 16));
    submitClassified($lifestyleOnly, 'lifestyle', 'insert', 'only-lifestyle', classifiedJpeg(21, 28))->assertCreated();
    acceptClassified('only-lifestyle', $this->reviewer);
    expect(Image::query()->where('product_id', $lifestyleOnly->id)->orderBy('position')->pluck('position')->all())->toBe([1, 2]);

    $flatOnly = classifiedProduct($this->import, 413, ['handle' => 'flat-only']);
    classifiedPhotograph($flatOnly, 1, classifiedJpeg(14, 17));
    submitClassified($flatOnly, 'flat_lay', 'insert', 'only-flat', classifiedJpeg(22, 29))
        ->assertCreated()
        ->assertJsonPath('data.intended_position', 3)
        ->assertJsonPath('data.effective_position', 2);
    acceptClassified('only-flat', $this->reviewer);
    $flatGallery = Image::query()->where('product_id', $flatOnly->id)->orderBy('position')->get();
    expect($flatGallery->pluck('position')->all())->toBe([1, 2])
        ->and(classifiedRole($flatGallery[1]))->toBe('flat_lay');

    Http::assertNothingSent();
    Bus::assertNotDispatched(SelectedProductImageShopifySyncJob::class);
});

it('rejects a pending image without changing the gallery', function (): void {
    $product = classifiedProduct($this->import, 420);
    $original = classifiedPhotograph($product, 1, classifiedJpeg(15, 18));
    submitClassified($product, 'flat_lay', 'insert', 'reject-flat', classifiedJpeg(23, 31))->assertCreated();
    app(ExternalAgentLifestyleSubmissionService::class)->reject(
        ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'reject-flat')->firstOrFail(),
        $this->reviewer->id,
    );

    expect(Image::query()->where('product_id', $product->id)->count())->toBe(1)
        ->and($original->fresh()->position)->toBe(1)
        ->and($original->fresh()->image_asset_id)->toBe($original->image_asset_id)
        ->and(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'reject-flat')->value('status'))->toBe('rejected');
});

it('places stack lifestyle and flat lay ahead of owned and inherited images', function (): void {
    foreach ([['lifestyle', 'flat_lay'], ['flat_lay', 'lifestyle']] as $index => [$first, $second]) {
        $number = 430 + $index;
        $stack = classifiedProduct($this->import, $number, [
            'handle' => "stack-order-{$number}",
            'is_bundle' => true,
        ]);
        $owned = classifiedPhotograph($stack, 1, classifiedJpeg(16 + $index, 19), [
            'ownership' => ImageOwnership::STACK_OWNED,
            'source_image_id' => null,
        ]);
        $component = classifiedProduct($this->import, 500 + $index, ['status' => 'active', 'handle' => "component-{$number}"]);
        $componentPhoto = classifiedPhotograph($component, 1, classifiedJpeg(18 + $index, 22));
        NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
            'shopify_id' => $stack->shopify_id,
            'handle' => $stack->handle,
            'lifestyle_image_position' => 1,
            'bundle_product_ids' => [$component->id],
        ]));

        submitClassified($stack, $first, 'insert', "stack-{$number}-a", classifiedJpeg(40 + $index, 50))->assertCreated();
        submitClassified($stack, $second, 'insert', "stack-{$number}-b", classifiedJpeg(42 + $index, 52))->assertCreated();
        expect(Image::query()->where('product_id', $stack->id)->count())->toBe(1);
        acceptClassified("stack-{$number}-b", $this->reviewer);
        acceptClassified("stack-{$number}-a", $this->reviewer);

        $beforeRebuild = Image::query()->where('product_id', $stack->id)->orderBy('position')->get();
        expect(classifiedRole($beforeRebuild[0]))->toBe('lifestyle')
            ->and(classifiedRole($beforeRebuild[1]))->toBe('flat_lay')
            ->and($beforeRebuild[2]->id)->toBe($owned->id)
            ->and($beforeRebuild[2]->ownership)->toBe(ImageOwnership::STACK_OWNED)
            ->and($beforeRebuild->pluck('position')->all())->toBe([1, 2, 3]);

        $result = app(ComponentStackPropagation::class)->stageStack($stack->fresh());
        expect($result['rebuilt'] ?? false)->toBeTrue();
        $after = Image::query()->where('product_id', $stack->id)->orderBy('position')->get();
        expect(classifiedRole($after[0]))->toBe('lifestyle')
            ->and(classifiedRole($after[1]))->toBe('flat_lay')
            ->and($after[2]->id)->toBe($owned->id)
            ->and($after[2]->approved_filename)->toBe($beforeRebuild[2]->approved_filename)
            ->and($after[3]->ownership)->toBe(ImageOwnership::COMPONENT_INHERITED)
            ->and($after[3]->source_image_id)->toBe($componentPhoto->id)
            ->and($after->pluck('position')->all())->toBe([1, 2, 3, 4]);
        expect($componentPhoto->fresh()->image_asset_id)->toBe($componentPhoto->image_asset_id)
            ->and($componentPhoto->fresh()->position)->toBe(1);
    }
});

it('does not replace original or inherited photographs and does not copy agent photographs onto stacks', function (): void {
    $product = classifiedProduct($this->import, 440, ['handle' => 'protect-original']);
    $original = classifiedPhotograph($product, 1, classifiedJpeg(19, 24));
    app(ImageGenerationEvidence::class)->designate(
        $original,
        'original',
        true,
        $this->reviewer->id,
        ImageGenerationEvidence::pin($original->fresh(), $original->imageAsset),
    );
    submitClassified($product, 'lifestyle', 'replace', 'replace-missing', classifiedJpeg(25, 33))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['classification_missing']);
    expect($original->fresh()->image_asset_id)->toBe($original->image_asset_id)
        ->and($original->fresh()->shopify_id)->toBe($original->shopify_id);

    $stack = classifiedProduct($this->import, 441, ['handle' => 'protect-inherited', 'is_bundle' => true]);
    $component = classifiedProduct($this->import, 442, ['status' => 'active']);
    $componentPhoto = classifiedPhotograph($component, 1, classifiedJpeg(26, 34));
    $inherited = classifiedPhotograph($stack, 1, classifiedJpeg(27, 35), [
        'ownership' => ImageOwnership::COMPONENT_INHERITED,
        'source_image_id' => $componentPhoto->id,
        'shopify_id' => 'gid://shopify/MediaImage/inherited-441',
    ]);
    submitClassified($stack, 'flat_lay', 'replace', 'replace-inherited', classifiedJpeg(28, 36))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['classification_missing']);
    expect($inherited->fresh()->image_asset_id)->toBe($inherited->image_asset_id)
        ->and($inherited->fresh()->shopify_id)->toBe('gid://shopify/MediaImage/inherited-441')
        ->and($componentPhoto->fresh()->image_asset_id)->toBe($componentPhoto->image_asset_id);

    $source = classifiedProduct($this->import, 443, ['status' => 'active', 'handle' => 'source-443']);
    $flat = classifiedPhotograph($source, 1, classifiedJpeg(29, 37));
    $packshot = classifiedPhotograph($source, 2, classifiedJpeg(31, 39));
    app(ImageGenerationEvidence::class)->designate(
        $flat,
        'flat_lay',
        false,
        $this->reviewer->id,
        ImageGenerationEvidence::pin($flat->fresh(), $flat->imageAsset),
    );
    expect(app(ComponentPhotographSelector::class)->componentSource($source)?->id)->toBe($packshot->id);

    $onlyAgent = classifiedProduct($this->import, 444, ['status' => 'active']);
    $onlyFlat = classifiedPhotograph($onlyAgent, 1, classifiedJpeg(33, 41));
    app(ImageGenerationEvidence::class)->designate(
        $onlyFlat,
        'flat_lay',
        false,
        $this->reviewer->id,
        ImageGenerationEvidence::pin($onlyFlat->fresh(), $onlyFlat->imageAsset),
    );
    expect(app(ComponentPhotographSelector::class)->componentSource($onlyAgent))->toBeNull();
});

it('replaces the classified photograph and refuses a stale target', function (): void {
    $product = classifiedProduct($this->import, 450, ['handle' => 'replace-bracelet']);
    classifiedPhotograph($product, 1, classifiedJpeg(18, 22));
    $neighbour = classifiedPhotograph($product, 2, classifiedJpeg(19, 23), [
        'approved_filename' => 'replace-bracelet-2-v1.jpg',
        'filename_version' => 1,
    ]);
    submitClassified($product, 'lifestyle', 'insert', 'replace-insert', classifiedJpeg(34, 44))->assertCreated();
    acceptClassified('replace-insert', $this->reviewer);
    $lifestyle = Image::query()->where('product_id', $product->id)->where('position', 2)->firstOrFail();
    expect($lifestyle->approved_filename)->toBe('replace-bracelet-2-v2.jpg')
        ->and($neighbour->fresh()->position)->toBe(3)
        ->and($neighbour->fresh()->approved_filename)->toBe('replace-bracelet-2-v1.jpg')
        ->and($neighbour->fresh()->shopify_id)->toBe("gid://shopify/MediaImage/{$product->id}2");

    submitClassified($product, 'lifestyle', 'insert', 'replace-again', classifiedJpeg(35, 45))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['classification_exists']);

    $replacement = submitClassified($product, 'lifestyle', 'replace', 'replace-ok', classifiedJpeg(36, 46), 'A bracelet in the evening light.');
    $replacement->assertCreated()
        ->assertJsonPath('data.operation', 'replace')
        ->assertJsonPath('data.effective_position', 2);
    $pending = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'replace-ok')->firstOrFail();
    expect($pending->target_image_id)->toBe($lifestyle->id)
        ->and($pending->target_photograph_version)->toBe((int) $lifestyle->photograph_version)
        ->and($pending->target_position)->toBe(2);

    DB::table('images')->where('id', $neighbour->id)->update(['position' => 4]);
    DB::table('images')->where('id', $lifestyle->id)->update(['position' => 3]);
    DB::table('images')->where('id', $neighbour->id)->update(['position' => 2]);
    try {
        acceptClassified('replace-ok', $this->reviewer);
        $this->fail('A moved photograph was replaced.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('stale_replacement');
    }
    expect($lifestyle->fresh()->image_asset_id)->toBe($lifestyle->image_asset_id)
        ->and($lifestyle->fresh()->approved_filename)->toBe('replace-bracelet-2-v2.jpg')
        ->and(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'replace-ok')->value('status'))->toBe('pending');

    DB::table('images')->where('id', $lifestyle->id)->update(['position' => 2]);
    DB::table('images')->where('id', $neighbour->id)->update(['position' => 3]);
    acceptClassified('replace-ok', $this->reviewer);
    $updated = $lifestyle->fresh();
    expect($updated->approved_filename)->toBe('replace-bracelet-2-v3.jpg')
        ->and($updated->filename_version)->toBe(3)
        ->and($updated->position)->toBe(2)
        ->and($updated->alt_text)->toBe('A bracelet in the evening light.')
        ->and($updated->alt_text_status)->toBe(Image::ALT_PENDING_REVIEW)
        ->and($updated->shopify_id)->toBeNull()
        ->and($neighbour->fresh()->approved_filename)->toBe('replace-bracelet-2-v1.jpg')
        ->and($neighbour->fresh()->position)->toBe(3)
        ->and(classifiedRole($updated))->toBe('lifestyle');

    $operation = app(ImageUploadOperations::class)->claim($updated, (string) $product->shopify_id, []);
    expect($operation->source_url)->toContain('replace-bracelet-2-v3.jpg');
    expect(app(ImageUploadOperations::class)->claim($updated->fresh(), (string) $product->shopify_id, []))->toBeNull()
        ->and($updated->fresh()->filename_version)->toBe(3);
    Http::assertNothingSent();
});

it('blocks a replacement when the classified photograph no longer matches its designation', function (): void {
    $product = classifiedProduct($this->import, 451, ['handle' => 'stale-pin']);
    classifiedPhotograph($product, 1, classifiedJpeg(20, 24));
    submitClassified($product, 'flat_lay', 'insert', 'stale-insert', classifiedJpeg(37, 47))->assertCreated();
    acceptClassified('stale-insert', $this->reviewer);
    $flat = Image::query()->where('product_id', $product->id)->where('position', 2)->firstOrFail();
    submitClassified($product, 'flat_lay', 'replace', 'stale-replace', classifiedJpeg(38, 48))->assertCreated();
    DB::table('images')->where('id', $flat->id)->update(['photograph_version' => 9]);

    try {
        acceptClassified('stale-replace', $this->reviewer);
        $this->fail('A stale designation was accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('classification_ambiguous');
    }
    expect($flat->fresh()->image_asset_id)->toBe($flat->image_asset_id)
        ->and(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'stale-replace')->value('status'))->toBe('pending');
});

it('keeps a shared flat lay file while another product still references it', function (): void {
    Storage::fake('public');
    $bytes = classifiedJpeg(41, 55);
    $first = classifiedProduct($this->import, 460, ['handle' => 'shared-one']);
    $second = classifiedProduct($this->import, 461, ['handle' => 'shared-two']);
    classifiedPhotograph($first, 1, classifiedJpeg(21, 25));
    classifiedPhotograph($second, 1, classifiedJpeg(22, 26));
    submitClassified($first, 'flat_lay', 'insert', 'shared-one', $bytes, 'Flat lay for the first product.')->assertCreated();
    submitClassified($second, 'flat_lay', 'insert', 'shared-two', $bytes, 'Flat lay for the second product.')->assertCreated();
    expect(ExternalAgentLifestyleSubmission::query()->whereIn('idempotency_key', ['shared-one', 'shared-two'])->pluck('image_asset_id')->unique()->count())->toBe(1);
    acceptClassified('shared-one', $this->reviewer);
    acceptClassified('shared-two', $this->reviewer);

    $images = Image::query()->whereIn('product_id', [$first->id, $second->id])->where('position', 2)->get();
    expect($images)->toHaveCount(2)
        ->and($images->pluck('image_asset_id')->unique()->count())->toBe(1)
        ->and($images->pluck('approved_filename')->unique()->count())->toBe(2)
        ->and($images->pluck('alt_text')->all())->toContain('Flat lay for the first product.')
        ->and($images->pluck('alt_text')->all())->toContain('Flat lay for the second product.');
    $path = (string) $images->first()->image_path;
    $images->first()->delete();
    Storage::disk('public')->assertExists($path);
    $images->last()->delete();
    Storage::disk('public')->assertExists($path);
});

it('does not reuse a filename after the image that used it is deleted', function (): void {
    $product = classifiedProduct($this->import, 470, ['handle' => 'filename-reuse']);
    $image = classifiedPhotograph($product, 1, classifiedJpeg(24, 30), [
        'approved_filename' => 'filename-reuse-1-v1.jpg',
        'filename_version' => 1,
        'last_shopify_synced_filename' => 'filename-reuse-1-v1.jpg',
    ]);
    $image->delete();

    $claimed = app(ProductImageFilenameService::class)->claimImportFilename($product, 1, 1, 'jpg');
    expect($claimed['version'])->toBe(2)
        ->and($claimed['filename'])->toBe('filename-reuse-1-v2.jpg');
});

it('enforces submission safety, duplicates, and the legacy lifestyle boundary', function (): void {
    $product = classifiedProduct($this->import, 480);
    classifiedPhotograph($product, 1, classifiedJpeg(25, 32));
    $bytes = classifiedJpeg(48, 60);
    submitClassified($product, 'lifestyle', 'insert', 'safe-lifestyle', $bytes)->assertCreated();
    submitClassified($product, 'flat_lay', 'insert', 'safe-flat', classifiedJpeg(49, 61))->assertCreated();
    $this->getJson('/api/v1/products/'.$product->id)
        ->assertOk()
        ->assertJsonCount(2, 'data.pending_image_submissions')
        ->assertJsonCount(1, 'data.pending_lifestyle_submissions')
        ->assertJsonPath('data.pending_image_submissions.0.image_type', 'lifestyle')
        ->assertJsonPath('data.pending_image_submissions.1.image_type', 'flat_lay');

    submitClassified($product, 'lifestyle', 'insert', 'safe-lifestyle-again', classifiedJpeg(50, 62))
        ->assertStatus(409);
    submitClassified($product, 'lifestyle', 'insert', 'safe-lifestyle', $bytes)
        ->assertOk()
        ->assertJsonPath('data.id', ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'safe-lifestyle')->value('id'));
    submitClassified($product, 'lifestyle', 'insert', 'safe-lifestyle', $bytes, 'A different alt sentence.')->assertStatus(409);
    submitClassified($product, 'flat_lay', 'insert', 'safe-same-bytes', $bytes)->assertStatus(409);

    $other = classifiedProduct($this->import, 481);
    classifiedPhotograph($other, 1, classifiedJpeg(26, 33));
    submitClassified($other, 'flat_lay', 'insert', 'safe-other-sku', $bytes)->assertCreated();

    $this->post('/api/v1/products/'.$product->id.'/image-submissions', [
        'image' => UploadedFile::fake()->createWithContent('flat.jpg', classifiedJpeg(51, 63)),
        'image_type' => 'poster',
        'operation' => 'move',
        'alt_text' => 'A poster.',
        'idempotency_key' => 'bad-fields',
    ])->assertStatus(422)->assertJsonValidationErrors(['image_type', 'operation']);

    $ambiguous = classifiedProduct($this->import, 482);
    classifiedPhotograph($ambiguous, 1, classifiedJpeg(27, 34));
    classifiedPhotograph($ambiguous, 1, classifiedJpeg(28, 35));
    submitClassified($ambiguous, 'lifestyle', 'insert', 'ambiguous-order', classifiedJpeg(52, 64))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['gallery_order_unresolved']);

    $active = classifiedProduct($this->import, 483, ['status' => 'active']);
    submitClassified($active, 'lifestyle', 'insert', 'active-product', classifiedJpeg(53, 65))->assertForbidden();
    $this->flushHeaders()->post('/api/v1/image-submissions', [
        'sku' => 'SKU-480',
        'image_type' => 'lifestyle',
        'operation' => 'insert',
        'alt_text' => 'A bracelet worn beside a window.',
        'idempotency_key' => 'no-token',
    ])->assertUnauthorized();
    $this->withToken('fixture-agent-token');

    config(['external_agent.submissions_enabled' => false]);
    submitClassified($other, 'lifestyle', 'insert', 'disabled', classifiedJpeg(54, 66))
        ->assertForbidden()
        ->assertJsonPath('message', 'Image submissions are disabled.');
    $this->getJson('/api/v1/products/'.$product->id)->assertOk();
    Image::create([
        'product_id' => $product->id,
        'position' => 8,
        'alt_text' => 'Added in the CMS',
        'src' => 'https://cdn.shopify.com/manual.jpg',
        'sync_state' => Image::SYNC_STATE_LOCAL_NEW,
    ]);
    expect(ExternalAgentLifestyleSubmission::query()->where('product_id', $product->id)->count())->toBe(2)
        ->and(Image::query()->where('product_id', $product->id)->where('position', 8)->exists())->toBeTrue();

    config([
        'external_agent.submissions_enabled' => true,
        'external_agent.submission_rate_per_minute' => 1,
        'external_agent.submission_daily_limit' => 1000,
    ]);
    app(RateLimiter::class)->clear('external-agent-image-submissions:test-agent');
    $limited = classifiedProduct($this->import, 484);
    classifiedPhotograph($limited, 1, classifiedJpeg(29, 36));
    submitClassified($limited, 'lifestyle', 'insert', 'rate-one', classifiedJpeg(55, 67))->assertCreated();
    $secondLimited = classifiedProduct($this->import, 485);
    classifiedPhotograph($secondLimited, 1, classifiedJpeg(30, 37));
    submitClassified($secondLimited, 'lifestyle', 'insert', 'rate-two', classifiedJpeg(56, 68))->assertStatus(429);

    config([
        'external_agent.submission_rate_per_minute' => 1000,
        'external_agent.submission_daily_limit' => 1,
    ]);
    $daily = classifiedProduct($this->import, 486);
    classifiedPhotograph($daily, 1, classifiedJpeg(31, 38));
    submitClassified($daily, 'flat_lay', 'insert', 'daily-over', classifiedJpeg(57, 69))->assertStatus(429);

    $held = Cache::lock('external-agent-image-submissions:test-agent', 15);
    $held->block(1);
    try {
        $waiting = classifiedProduct($this->import, 487);
        classifiedPhotograph($waiting, 1, classifiedJpeg(32, 39));
        submitClassified($waiting, 'lifestyle', 'insert', 'locked', classifiedJpeg(58, 70))
            ->assertStatus(429)
            ->assertJsonPath('message', 'Another image submission for this agent is still being saved. Retry shortly.');
    } finally {
        $held->release();
    }

    config([
        'external_agent.submission_rate_per_minute' => 1000,
        'external_agent.submission_daily_limit' => 1000,
    ]);
    $legacy = classifiedProduct($this->import, 488);
    classifiedPhotograph($legacy, 1, classifiedJpeg(33, 40));
    NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'shopify_id' => $legacy->shopify_id,
        'handle' => $legacy->handle,
        'lifestyle_image_position' => 2,
    ]));
    $this->post('/api/v1/lifestyle-submissions', [
        'sku' => 'SKU-488',
        'image' => UploadedFile::fake()->createWithContent('legacy.jpg', classifiedJpeg(59, 71)),
        'alt_text' => 'A bracelet worn beside a window.',
        'idempotency_key' => 'legacy-still-works',
    ])->assertCreated()
        ->assertJsonPath('data.lifestyle_image_position', 2)
        ->assertJsonPath('data.effective_lifestyle_image_position', 2);
    submitClassified($legacy, 'lifestyle', 'insert', 'legacy-and-classified', classifiedJpeg(60, 72))->assertStatus(409);
    submitClassified($legacy, 'flat_lay', 'insert', 'legacy-plus-flat', classifiedJpeg(61, 73))->assertCreated();
});

it('replaces an unclassified gallery position without inserting or touching the original', function (): void {
    $product = classifiedProduct($this->import, 610, ['handle' => 'position-bracelet']);
    $original = classifiedPhotograph($product, 1, classifiedJpeg(18, 22));
    $lifestyle = classifiedPhotograph($product, 2, classifiedJpeg(19, 24), [
        'approved_filename' => 'position-bracelet-2-v1.jpg',
        'filename_version' => 1,
    ]);
    $before = Image::query()->where('product_id', $product->id)->count();

    submitClassified($product, 'lifestyle', 'replace', 'position-missing-role', classifiedJpeg(40, 50))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['classification_missing']);
    submitClassified($product, 'lifestyle', 'insert', 'position-on-insert', classifiedJpeg(41, 51), null, 2)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['position']);
    submitClassified($product, 'lifestyle', 'replace', 'position-zero', classifiedJpeg(42, 52), null, 0)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['position']);
    submitClassified($product, 'lifestyle', 'replace', 'position-missing', classifiedJpeg(43, 53), null, 9)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['position_not_found']);
    submitClassified($product, 'lifestyle', 'replace', 'position-original', classifiedJpeg(44, 54), null, 1)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['original_image_protected']);

    submitClassified($product, 'lifestyle', 'replace', 'position-lifestyle', classifiedJpeg(45, 55), 'A bracelet worn at dusk.', 2)
        ->assertCreated()
        ->assertJsonPath('data.requested_position', 2)
        ->assertJsonPath('data.intended_position', 2)
        ->assertJsonPath('data.effective_position', 2)
        ->assertJsonPath('data.operation', 'replace');
    expect(Image::query()->where('product_id', $product->id)->count())->toBe($before);
    acceptClassified('position-lifestyle', $this->reviewer);

    $updated = $lifestyle->fresh();
    expect(Image::query()->where('product_id', $product->id)->count())->toBe($before)
        ->and($updated->position)->toBe(2)
        ->and($updated->id)->toBe($lifestyle->id)
        ->and(classifiedRole($updated))->toBe('lifestyle')
        ->and($updated->approved_filename)->toBe('position-bracelet-2-v2.jpg')
        ->and($updated->filename_version)->toBe(2)
        ->and($updated->alt_text)->toBe('A bracelet worn at dusk.')
        ->and($original->fresh()->image_asset_id)->toBe($original->image_asset_id)
        ->and($original->fresh()->shopify_id)->toBe($original->shopify_id);
    $operation = app(ImageUploadOperations::class)->claim($updated, (string) $product->shopify_id, []);
    expect($operation->source_url)->toContain('position-bracelet-2-v2.jpg');

    $flat = classifiedPhotograph($product, 3, classifiedJpeg(21, 28));
    app(ImageGenerationEvidence::class)->designate(
        $flat,
        'flat_lay',
        false,
        $this->reviewer->id,
        ImageGenerationEvidence::pin($flat->fresh(), $flat->imageAsset),
    );
    submitClassified($product, 'lifestyle', 'replace', 'position-conflict', classifiedJpeg(46, 56), null, 3)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['classification_conflict']);

    $explicit = classifiedProduct($this->import, 611, ['handle' => 'explicit-original']);
    classifiedPhotograph($explicit, 1, classifiedJpeg(16, 20));
    $marked = classifiedPhotograph($explicit, 2, classifiedJpeg(17, 21));
    app(ImageGenerationEvidence::class)->designate(
        $marked,
        'original',
        true,
        $this->reviewer->id,
        ImageGenerationEvidence::pin($marked->fresh(), $marked->imageAsset),
    );
    submitClassified($explicit, 'lifestyle', 'replace', 'explicit-original', classifiedJpeg(48, 58), null, 2)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['original_image_protected']);

    submitClassified($product, 'lifestyle', 'replace', 'position-again', classifiedJpeg(47, 57))->assertCreated();
    submitClassified($product, 'lifestyle', 'replace', 'position-lifestyle', classifiedJpeg(45, 55), 'A bracelet worn at dusk.', 2)
        ->assertOk();
    submitClassified($product, 'lifestyle', 'replace', 'position-lifestyle', classifiedJpeg(45, 55), 'A bracelet worn at dusk.', 3)
        ->assertStatus(409);

    $ambiguous = classifiedProduct($this->import, 612, ['handle' => 'ambiguous-position']);
    classifiedPhotograph($ambiguous, 2, classifiedJpeg(12, 16));
    classifiedPhotograph($ambiguous, 2, classifiedJpeg(13, 17));
    submitClassified($ambiguous, 'lifestyle', 'replace', 'position-ambiguous', classifiedJpeg(49, 59), null, 2)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['position_ambiguous']);
    Http::assertNothingSent();
    Bus::assertNotDispatched(SelectedProductImageShopifySyncJob::class);
});

it('replaces a stack-owned lifestyle and inserts the flat lay behind it', function (): void {
    $stack = classifiedProduct($this->import, 620, ['handle' => 'owned-stack', 'is_bundle' => true]);
    $owned = classifiedPhotograph($stack, 1, classifiedJpeg(18, 24), [
        'ownership' => ImageOwnership::STACK_OWNED,
        'source_image_id' => null,
    ]);
    $component = classifiedProduct($this->import, 621, ['status' => 'active', 'handle' => 'owned-component']);
    $componentPhoto = classifiedPhotograph($component, 1, classifiedJpeg(19, 25));
    $firstInherited = classifiedPhotograph($stack, 2, classifiedJpeg(20, 26), [
        'ownership' => ImageOwnership::COMPONENT_INHERITED,
        'source_image_id' => $componentPhoto->id,
    ]);
    $secondInherited = classifiedPhotograph($stack, 3, classifiedJpeg(21, 27), [
        'ownership' => ImageOwnership::COMPONENT_INHERITED,
        'source_image_id' => $componentPhoto->id,
    ]);

    submitClassified($stack, 'flat_lay', 'replace', 'stack-inherited', classifiedJpeg(30, 40), null, 2)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['inherited_image_protected']);
    submitClassified($stack, 'lifestyle', 'replace', 'stack-position', classifiedJpeg(31, 41), null, 1)
        ->assertCreated()
        ->assertJsonPath('data.requested_position', 1);
    expect(Image::query()->where('product_id', $stack->id)->count())->toBe(3);
    acceptClassified('stack-position', $this->reviewer);
    expect(Image::query()->where('product_id', $stack->id)->count())->toBe(3)
        ->and(classifiedRole($owned->fresh()))->toBe('lifestyle')
        ->and($owned->fresh()->ownership)->toBe(ImageOwnership::STACK_OWNED)
        ->and($firstInherited->fresh()->position)->toBe(2)
        ->and($secondInherited->fresh()->image_asset_id)->toBe($secondInherited->image_asset_id);

    submitClassified($stack, 'flat_lay', 'insert', 'stack-flat', classifiedJpeg(32, 42))->assertCreated();
    acceptClassified('stack-flat', $this->reviewer);
    $gallery = Image::query()->where('product_id', $stack->id)->orderBy('position')->get();
    expect($gallery)->toHaveCount(4)
        ->and(classifiedRole($gallery[0]))->toBe('lifestyle')
        ->and(classifiedRole($gallery[1]))->toBe('flat_lay')
        ->and($gallery[2]->id)->toBe($firstInherited->id)
        ->and($gallery[3]->id)->toBe($secondInherited->id)
        ->and($gallery[2]->ownership)->toBe(ImageOwnership::COMPONENT_INHERITED)
        ->and($gallery[3]->source_image_id)->toBe($componentPhoto->id);
    NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'shopify_id' => $stack->shopify_id,
        'handle' => $stack->handle,
        'bundle_product_ids' => [$component->id],
    ]));
    $rebuilt = app(ComponentStackPropagation::class)->stageStack($stack->fresh());
    expect($rebuilt['rebuilt'] ?? false)->toBeTrue();
    $afterRebuild = Image::query()->where('product_id', $stack->id)->orderBy('position')->get();
    expect(classifiedRole($afterRebuild[0]))->toBe('lifestyle')
        ->and(classifiedRole($afterRebuild[1]))->toBe('flat_lay')
        ->and($afterRebuild[0]->ownership)->toBe(ImageOwnership::STACK_OWNED)
        ->and($afterRebuild[1]->ownership)->toBe(ImageOwnership::STACK_OWNED)
        ->and($afterRebuild->filter(fn (Image $image): bool => $image->ownership === ImageOwnership::COMPONENT_INHERITED)->count())->toBeGreaterThan(0);

    $unresolved = classifiedProduct($this->import, 622, ['handle' => 'unresolved-stack', 'is_bundle' => true]);
    classifiedPhotograph($unresolved, 1, classifiedJpeg(22, 30));
    classifiedPhotograph($unresolved, 2, classifiedJpeg(23, 31));
    classifiedPhotograph($unresolved, 3, classifiedJpeg(24, 32));
    submitClassified($unresolved, 'lifestyle', 'replace', 'unresolved-position', classifiedJpeg(33, 43), null, 1)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['ownership_unresolved']);
    expect(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'unresolved-position')->exists())->toBeFalse()
        ->and(Image::query()->where('product_id', $unresolved->id)->count())->toBe(3);
});

it('limits active products to replacement and rejects archived submissions', function (): void {
    config(['external_agent.write_statuses' => ['draft', 'active', 'archived']]);
    $active = classifiedProduct($this->import, 630, ['status' => 'active', 'handle' => 'live-bracelet']);
    classifiedPhotograph($active, 1, classifiedJpeg(18, 22));
    $current = classifiedPhotograph($active, 2, classifiedJpeg(19, 24));
    submitClassified($active, 'lifestyle', 'insert', 'active-insert', classifiedJpeg(40, 50))
        ->assertForbidden()
        ->assertJsonPath('message', 'This product status does not accept lifestyle insertions.');
    NewProductDraft::withoutEvents(fn () => NewProductDraft::create([
        'shopify_id' => $active->shopify_id,
        'handle' => $active->handle,
        'lifestyle_image_position' => 2,
    ]));
    $this->post('/api/v1/products/'.$active->id.'/lifestyle-submissions', [
        'image' => UploadedFile::fake()->createWithContent('legacy.jpg', classifiedJpeg(41, 51)),
        'alt_text' => 'A bracelet worn beside a window.',
        'idempotency_key' => 'active-legacy',
    ])->assertForbidden();
    submitClassified($active, 'lifestyle', 'replace', 'active-replace', classifiedJpeg(42, 52), null, 2)->assertCreated();
    expect(Image::query()->where('product_id', $active->id)->count())->toBe(2);
    acceptClassified('active-replace', $this->reviewer);
    expect(Image::query()->where('product_id', $active->id)->count())->toBe(2)
        ->and(classifiedRole($current->fresh()))->toBe('lifestyle')
        ->and($current->fresh()->shopify_id)->toBeNull();

    submitClassified($active, 'lifestyle', 'replace', 'active-duplicate', classifiedJpeg(43, 53), null, 2)->assertCreated();
    submitClassified($active, 'lifestyle', 'replace', 'active-same-target', classifiedJpeg(44, 54), null, 2)
        ->assertStatus(409)
        ->assertJsonPath('message', 'Another submission is already waiting to replace this image.');
    expect(Image::query()->where('product_id', $active->id)->count())->toBe(2);

    $pending = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'active-duplicate')->firstOrFail();
    DB::table('images')->where('id', $current->id)->update(['ownership' => ImageOwnership::STACK_OWNED]);
    try {
        acceptClassified('active-duplicate', $this->reviewer);
        $this->fail('A changed photograph was replaced.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('stale_replacement');
    }
    expect($pending->fresh()->status)->toBe('pending')
        ->and(Image::query()->where('product_id', $active->id)->count())->toBe(2);

    $archived = classifiedProduct($this->import, 631, ['status' => 'archived']);
    classifiedPhotograph($archived, 1, classifiedJpeg(20, 26));
    classifiedPhotograph($archived, 2, classifiedJpeg(21, 27));
    submitClassified($archived, 'lifestyle', 'replace', 'archived-replace', classifiedJpeg(45, 55), null, 2)
        ->assertForbidden()
        ->assertJsonPath('message', 'This product status does not accept image submissions.');
    Http::assertNothingSent();
    Bus::assertNotDispatched(SelectedProductImageShopifySyncJob::class);
});

it('refreshes a historical stack in either order without rebuilding it', function (): void {
    foreach (['lifestyle' => 710, 'flat_lay' => 711] as $first => $number) {
        $stack = classifiedProduct($this->import, $number, [
            'handle' => "historical-stack-{$number}",
            'is_bundle' => true,
        ]);
        $lifestyle = historicalStackPhotograph($stack, 1, classifiedJpeg(18, 24));
        $firstComponent = historicalStackPhotograph($stack, 2, classifiedJpeg(19, 25));
        $secondComponent = historicalStackPhotograph($stack, 3, classifiedJpeg(20, 26));
        expect(NewProductDraft::query()->where('shopify_id', $stack->shopify_id)->exists())->toBeFalse();
        submitClassified($stack, 'lifestyle', 'insert', "hist-{$number}-life-insert", classifiedJpeg(29, 39))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['classification_exists']);
        submitClassified($stack, 'flat_lay', 'replace', "hist-{$number}-flat-missing", classifiedJpeg(28, 38), null, 2)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['position_not_eligible']);

        if ($first === 'lifestyle') {
            submitClassified($stack, 'lifestyle', 'replace', "hist-{$number}-life", classifiedJpeg(30, 40), null, 1)
                ->assertCreated()
                ->assertJsonPath('data.requested_position', 1);
            expect(Image::query()->where('product_id', $stack->id)->count())->toBe(3);
            acceptClassified("hist-{$number}-life", $this->reviewer);
            submitClassified($stack, 'flat_lay', 'insert', "hist-{$number}-flat", classifiedJpeg(31, 41))
                ->assertCreated()
                ->assertJsonPath('data.effective_position', 2);
            acceptClassified("hist-{$number}-flat", $this->reviewer);
        } else {
            submitClassified($stack, 'flat_lay', 'insert', "hist-{$number}-flat", classifiedJpeg(31, 41))
                ->assertCreated()
                ->assertJsonPath('data.effective_position', 2);
            expect(Image::query()->where('product_id', $stack->id)->count())->toBe(3);
            acceptClassified("hist-{$number}-flat", $this->reviewer);
            submitClassified($stack, 'lifestyle', 'replace', "hist-{$number}-life", classifiedJpeg(30, 40), null, 1)
                ->assertCreated();
            acceptClassified("hist-{$number}-life", $this->reviewer);
        }

        $gallery = Image::query()->where('product_id', $stack->id)->orderBy('position')->get();
        expect($gallery)->toHaveCount(4)
            ->and($gallery[0]->id)->toBe($lifestyle->id)
            ->and(classifiedRole($gallery[0]))->toBe('lifestyle')
            ->and($gallery[0]->ownership)->toBe(ImageOwnership::STACK_OWNED)
            ->and(classifiedRole($gallery[1]))->toBe('flat_lay')
            ->and($gallery[1]->ownership)->toBe(ImageOwnership::STACK_OWNED)
            ->and($gallery[2]->id)->toBe($firstComponent->id)
            ->and($gallery[3]->id)->toBe($secondComponent->id)
            ->and($gallery[2]->ownership)->toBeNull()
            ->and($gallery[2]->source_image_id)->toBeNull()
            ->and($gallery[2]->shopify_id)->toBe($firstComponent->shopify_id)
            ->and($gallery[2]->approved_filename)->toBe($firstComponent->approved_filename)
            ->and($gallery[3]->shopify_id)->toBe($secondComponent->shopify_id)
            ->and($gallery[3]->image_asset_id)->toBe($secondComponent->image_asset_id)
            ->and($stack->fresh()->image_rebuild_status)->toBeNull();
        expect(DB::table('inherited_image_sources')->whereIn('image_id', $gallery->pluck('id'))->count())->toBe(0);
    }

    $again = classifiedProduct($this->import, 712, ['handle' => 'historical-follow-up', 'is_bundle' => true]);
    historicalStackPhotograph($again, 1, classifiedJpeg(18, 24));
    historicalStackPhotograph($again, 2, classifiedJpeg(19, 25));
    submitClassified($again, 'lifestyle', 'replace', 'hist-follow-life', classifiedJpeg(32, 42))
        ->assertCreated()
        ->assertJsonPath('data.effective_position', 1);
    acceptClassified('hist-follow-life', $this->reviewer);
    submitClassified($again, 'lifestyle', 'insert', 'hist-follow-life-again', classifiedJpeg(33, 43))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['classification_exists']);
    submitClassified($again, 'flat_lay', 'insert', 'hist-follow-flat', classifiedJpeg(34, 44))->assertCreated();
    acceptClassified('hist-follow-flat', $this->reviewer);
    submitClassified($again, 'flat_lay', 'insert', 'hist-follow-flat-again', classifiedJpeg(35, 45))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['classification_exists']);
    submitClassified($again, 'flat_lay', 'replace', 'hist-follow-flat-replace', classifiedJpeg(36, 46))->assertCreated();
    expect(Image::query()->where('product_id', $again->id)->count())->toBe(3);
    Bus::assertNotDispatched(RebuildDependentStackImagesJob::class);
    Bus::assertNotDispatched(SelectedProductImageShopifySyncJob::class);
    Http::assertNothingSent();
});

it('inserts a flat lay on an active historical stack and leaves lifestyle insertion closed', function (): void {
    config(['external_agent.write_statuses' => ['draft', 'active']]);
    $stack = classifiedProduct($this->import, 720, [
        'status' => 'active',
        'handle' => 'live-historical-stack',
        'is_bundle' => true,
    ]);
    historicalStackPhotograph($stack, 1, classifiedJpeg(18, 24));
    $component = historicalStackPhotograph($stack, 2, classifiedJpeg(19, 25));
    submitClassified($stack, 'lifestyle', 'insert', 'live-life-insert', classifiedJpeg(30, 40))
        ->assertForbidden()
        ->assertJsonPath('message', 'This product status does not accept lifestyle insertions.');
    submitClassified($stack, 'flat_lay', 'insert', 'live-flat', classifiedJpeg(31, 41))->assertCreated();
    acceptClassified('live-flat', $this->reviewer);
    submitClassified($stack, 'lifestyle', 'replace', 'live-life-replace', classifiedJpeg(32, 42), null, 1)->assertCreated();
    $gallery = Image::query()->where('product_id', $stack->id)->orderBy('position')->get();
    expect($gallery)->toHaveCount(3)
        ->and(classifiedRole($gallery[1]))->toBe('flat_lay')
        ->and($gallery[0]->ownership)->toBeNull()
        ->and($gallery[2]->id)->toBe($component->id)
        ->and($gallery[2]->shopify_id)->toBe($component->shopify_id);
    Http::assertNothingSent();
    Bus::assertNotDispatched(RebuildDependentStackImagesJob::class);
});

it('does not treat a component-only stack as a historical lifestyle', function (): void {
    $stack = classifiedProduct($this->import, 730, ['handle' => 'modern-component-stack', 'is_bundle' => true]);
    $component = classifiedProduct($this->import, 731, ['status' => 'active', 'handle' => 'modern-component']);
    $source = classifiedPhotograph($component, 1, classifiedJpeg(18, 24));
    $inherited = historicalStackPhotograph($stack, 1, classifiedJpeg(19, 25), [
        'ownership' => ImageOwnership::COMPONENT_INHERITED,
        'source_image_id' => $source->id,
    ]);
    historicalStackPhotograph($stack, 2, classifiedJpeg(20, 26), [
        'ownership' => ImageOwnership::COMPONENT_INHERITED,
        'source_image_id' => $source->id,
    ]);
    submitClassified($stack, 'lifestyle', 'replace', 'modern-replace', classifiedJpeg(30, 40), null, 1)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['inherited_image_protected']);
    submitClassified($stack, 'lifestyle', 'insert', 'modern-insert', classifiedJpeg(31, 41))->assertCreated();
    acceptClassified('modern-insert', $this->reviewer);
    $fresh = $inherited->fresh();
    expect($fresh->ownership)->toBe(ImageOwnership::COMPONENT_INHERITED)
        ->and($fresh->source_image_id)->toBe($source->id)
        ->and($fresh->image_asset_id)->toBe($inherited->image_asset_id)
        ->and($fresh->shopify_id)->toBe($inherited->shopify_id)
        ->and($source->fresh()->image_asset_id)->toBe($source->image_asset_id)
        ->and(Image::query()->where('product_id', $stack->id)->count())->toBe(3);
    Bus::assertNotDispatched(RebuildDependentStackImagesJob::class);
});

it('rejects a historical stack whose gallery positions are duplicated', function (): void {
    $stack = classifiedProduct($this->import, 740, ['handle' => 'duplicate-positions', 'is_bundle' => true]);
    historicalStackPhotograph($stack, 1, classifiedJpeg(18, 24));
    historicalStackPhotograph($stack, 2, classifiedJpeg(19, 25));
    historicalStackPhotograph($stack, 2, classifiedJpeg(20, 26));
    submitClassified($stack, 'lifestyle', 'replace', 'dup-life', classifiedJpeg(30, 40), null, 1)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['gallery_order_unresolved']);
    submitClassified($stack, 'flat_lay', 'insert', 'dup-flat', classifiedJpeg(31, 41))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['gallery_order_unresolved']);
    expect(Image::query()->where('product_id', $stack->id)->count())->toBe(3)
        ->and(ExternalAgentLifestyleSubmission::query()->where('product_id', $stack->id)->exists())->toBeFalse();
});
