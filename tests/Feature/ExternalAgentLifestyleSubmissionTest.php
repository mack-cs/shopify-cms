<?php

use App\Jobs\SelectedProductImageShopifySyncJob;
use App\Models\Approval;
use App\Models\ExternalAgentLifestyleSubmission;
use App\Models\Image;
use App\Models\ImageAsset;
use App\Models\Import;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\ComponentStackPropagation;
use App\Services\ExternalAgentLifestyleSubmissionService;
use App\Services\ImageOwnership;
use App\Services\ImageUploadOperations;
use App\Services\ProductImageBackupService;
use App\Services\ProductShopifyUpdater;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $db = DB::connection();
    if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
        throw new RuntimeException('External agent API tests require in-memory SQLite.');
    }
    config([
        'external_agent.token_hashes' => ['test-agent' => hash('sha256', 'fixture-agent-token')],
        'external_agent.read_statuses' => ['draft'],
        'external_agent.write_statuses' => ['draft'],
    ]);
    Http::fake();
    Bus::fake();
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $this->withToken('fixture-agent-token');
    $this->import = Import::create([
        'created_by' => User::factory()->create()->id,
        'filename' => 'lifestyle-submission.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
    ]);
});

function submissionJpeg(int $width = 20, int $height = 30): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, 18, 64, 96));
    ob_start();
    imagejpeg($image, null, 80);
    $bytes = ob_get_clean();
    imagedestroy($image);

    return is_string($bytes) ? $bytes : '';
}

function submissionPng(int $width = 8, int $height = 8): string
{
    $image = imagecreatetruecolor($width, $height);
    imagesavealpha($image, true);
    imagealphablending($image, false);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    ob_start();
    imagepng($image);
    $bytes = ob_get_clean();
    imagedestroy($image);

    return is_string($bytes) ? $bytes : '';
}

function submissionProduct(Import $import, int $number, string $status = 'draft', array $overrides = []): Product
{
    $product = Product::withoutEvents(fn () => Product::create($overrides + [
        'import_id' => $import->id,
        'shopify_id' => "gid://shopify/Product/{$number}",
        'handle' => "submission-{$number}",
        'status' => $status,
        'title' => "Product {$number}",
        'approval_version' => 1,
    ]));
    Variant::withoutEvents(fn () => Variant::create([
        'product_id' => $product->id,
        'sku' => "SKU-{$number}",
        'shopify_id' => "gid://shopify/ProductVariant/{$number}",
        'last_shopify_seen_at' => now(),
    ]));

    return $product;
}

function submissionDraft(Product $product, ?int $lip, array $extra = []): NewProductDraft
{
    return NewProductDraft::withoutEvents(fn () => NewProductDraft::create($extra + [
        'shopify_id' => $product->shopify_id,
        'handle' => $product->handle,
        'lifestyle_image_position' => $lip,
    ]));
}

function submissionGalleryImage(Product $product, int $position, array $extra = []): Image
{
    return Image::withoutEvents(fn () => Image::create($extra + [
        'product_id' => $product->id,
        'position' => $position,
        'alt_text' => "Existing {$position}",
        'src' => "https://cdn.shopify.com/existing-{$product->id}-{$position}.jpg",
        'shopify_id' => "gid://shopify/MediaImage/{$product->id}{$position}",
        'needs_shopify_image_sync' => false,
        'alt_text_status' => Image::ALT_PUBLISHED,
    ]));
}

function submitLifestyle(Product $product, string $key, string $alt = 'A bracelet worn beside a window.', ?string $bytes = null)
{
    return test()->post('/api/v1/products/'.$product->id.'/lifestyle-submissions', [
        'image' => UploadedFile::fake()->createWithContent('lifestyle.jpg', $bytes ?? submissionJpeg()),
        'alt_text' => $alt,
        'idempotency_key' => $key,
    ]);
}

it('stores a lifestyle image for a normal product and applies it through the existing gallery', function (): void {
    $product = submissionProduct($this->import, 15);
    $first = submissionGalleryImage($product, 1);
    $second = submissionGalleryImage($product, 2);
    submissionDraft($product, 2);
    $reviewer = User::factory()->create();
    $other = User::factory()->create();
    Approval::create(['product_id' => $product->id, 'user_id' => $reviewer->id, 'approval_version' => 1]);
    Approval::create(['product_id' => $product->id, 'user_id' => $other->id, 'approval_version' => 1]);
    expect($product->fresh()->isApprovedByTwo())->toBeTrue();

    submitLifestyle($product, 'normal-1')
        ->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.product_id', $product->id)
        ->assertJsonPath('data.sku', 'SKU-15')
        ->assertJsonPath('data.lifestyle_image_position', 2)
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.awaiting_approval', true)
        ->assertJsonPath('data.sync_status', 'awaiting_approval');

    expect(Image::query()->where('product_id', $product->id)->count())->toBe(2)
        ->and($first->fresh()->position)->toBe(1)
        ->and($first->fresh()->shopify_id)->toBe("gid://shopify/MediaImage/{$product->id}1")
        ->and($first->fresh()->needs_shopify_image_sync)->toBeFalse()
        ->and($second->fresh()->position)->toBe(2);
    Http::assertNothingSent();
    Bus::assertNotDispatched(SelectedProductImageShopifySyncJob::class);

    $this->getJson('/api/v1/products/'.$product->id)
        ->assertOk()
        ->assertJsonPath('data.pending_lifestyle_submissions.0.status', 'pending')
        ->assertJsonPath('data.pending_lifestyle_submissions.0.awaiting_approval', true);

    $submission = ExternalAgentLifestyleSubmission::query()->firstOrFail();
    app(ExternalAgentLifestyleSubmissionService::class)->approve($submission, $reviewer->id);

    $added = Image::query()->where('product_id', $product->id)->where('alt_text', 'A bracelet worn beside a window.')->firstOrFail();
    expect($added->position)->toBe(2)
        ->and($added->source_image_id)->toBeNull()
        ->and($added->shopify_id)->toBeNull()
        ->and($added->alt_text_status)->toBe(Image::ALT_PENDING_REVIEW)
        ->and($added->needs_shopify_image_sync)->toBeTrue()
        ->and($first->fresh()->position)->toBe(1)
        ->and($first->fresh()->shopify_id)->toBe("gid://shopify/MediaImage/{$product->id}1")
        ->and($second->fresh()->position)->toBe(3)
        ->and($second->fresh()->shopify_id)->toBe("gid://shopify/MediaImage/{$product->id}2")
        ->and($product->fresh()->isApprovedByTwo())->toBeFalse()
        ->and($submission->fresh()->status)->toBe('approved')
        ->and($submission->fresh()->image_id)->toBe($added->id);

    $result = app(ProductShopifyUpdater::class)->syncSelectedProductImages($product->fresh(), [$added->id]);
    expect($result['skipped_not_approved'])->toBe(1)
        ->and($added->fresh()->shopify_id)->toBeNull();
    Http::assertNothingSent();
    Bus::assertNotDispatched(SelectedProductImageShopifySyncJob::class);
});

it('keeps a stack lifestyle image owned by the parent and ahead of inherited images', function (): void {
    $stack = submissionProduct($this->import, 90, overrides: ['is_bundle' => true, 'title' => 'Stack']);
    $component = submissionProduct($this->import, 91, 'active', ['title' => 'Component']);
    $owned = submissionGalleryImage($stack, 1, ['ownership' => ImageOwnership::STACK_OWNED]);
    $componentImage = submissionGalleryImage($component, 1);
    $inherited = submissionGalleryImage($stack, 2, [
        'ownership' => ImageOwnership::COMPONENT_INHERITED,
        'source_image_id' => $componentImage->id,
    ]);
    submissionDraft($stack, 1, ['bundle_product_ids' => [$component->id]]);

    submitLifestyle($stack, 'stack-1', 'The stack arranged on linen.')->assertCreated()
        ->assertJsonPath('data.lifestyle_image_position', 1)
        ->assertJsonPath('data.sku', 'SKU-90');

    $reviewer = User::factory()->create();
    $submission = ExternalAgentLifestyleSubmission::query()->firstOrFail();
    app(ExternalAgentLifestyleSubmissionService::class)->approve($submission, $reviewer->id);
    $added = Image::query()->findOrFail($submission->fresh()->image_id);

    expect($added->ownership)->toBe(ImageOwnership::STACK_OWNED)
        ->and($added->source_image_id)->toBeNull()
        ->and($added->position)->toBe(1)
        ->and($owned->fresh()->position)->toBe(2)
        ->and($owned->fresh()->ownership)->toBe(ImageOwnership::STACK_OWNED)
        ->and($inherited->fresh()->position)->toBe(3)
        ->and($inherited->fresh()->source_image_id)->toBe($componentImage->id);

    Http::assertNothingSent();
    Bus::assertNotDispatched(SelectedProductImageShopifySyncJob::class);

    app(ComponentStackPropagation::class)->stageStack($stack->fresh());

    expect(Image::query()->find($added->id))->not->toBeNull()
        ->and($added->fresh()->ownership)->toBe(ImageOwnership::STACK_OWNED)
        ->and($added->fresh()->source_image_id)->toBeNull()
        ->and($added->fresh()->position)->toBe(1)
        ->and($added->fresh()->shopify_id)->toBeNull()
        ->and(Image::query()->find($inherited->id)?->source_image_id)->toBe($componentImage->id);
    Bus::assertNotDispatched(SelectedProductImageShopifySyncJob::class);
});

it('accepts any jpeg within 5000 by 5000 and 25 megapixels', function (): void {
    ini_set('memory_limit', '512M');
    $product = submissionProduct($this->import, 41);
    submissionDraft($product, 1);

    $this->getJson('/api/v1/products/'.$product->id)
        ->assertOk()
        ->assertJsonPath('data.image_acceptance.requirements.max_width_px', 5000)
        ->assertJsonPath('data.image_acceptance.requirements.max_height_px', 5000)
        ->assertJsonPath('data.image_acceptance.requirements.max_pixels', 25000000)
        ->assertJsonPath('data.image_acceptance.recommendations.business_reference.acceptable_submission_size', false)
        ->assertJsonPath('data.image_acceptance.recommendations.business_reference.height_px', 5504);

    foreach ([[640, 480], [480, 640], [100, 100], [5000, 1000], [1000, 5000], [5000, 5000]] as [$width, $height]) {
        $key = "size-{$width}x{$height}";
        submitLifestyle($product, $key, bytes: submissionJpeg($width, $height))->assertCreated();
        $stored = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', $key)->firstOrFail();
        expect($stored->width_px)->toBe($width)->and($stored->height_px)->toBe($height);
    }
});

it('rejects images over 5000 pixels on either edge or over 25 megapixels', function (): void {
    ini_set('memory_limit', '512M');
    $product = submissionProduct($this->import, 42);
    submissionDraft($product, 1);

    $overWidth = submitLifestyle($product, 'over-width', bytes: submissionJpeg(5001, 10));
    $overWidth->assertStatus(422)->assertJsonValidationErrors(['image']);
    expect($overWidth->json('errors.image.0'))
        ->toContain('5001 × 10')
        ->toContain('5,000 px width');

    $overHeight = submitLifestyle($product, 'over-height', bytes: submissionJpeg(10, 5001));
    $overHeight->assertStatus(422);
    expect($overHeight->json('errors.image.0'))
        ->toContain('10 × 5001')
        ->toContain('5,000 px height')
        ->toContain('proportionally resized');

    $reference = submitLifestyle($product, 'business-reference', bytes: submissionJpeg(3072, 5504));
    $reference->assertStatus(422);
    expect($reference->json('errors.image.0'))
        ->toContain('3072 × 5504')
        ->toContain('height 5504 px exceeds the maximum of 5000 px');

    $megapixels = submitLifestyle($product, 'twenty-six-megapixels', bytes: submissionJpeg(5200, 5000));
    $megapixels->assertStatus(422);
    expect($megapixels->json('errors.image.0'))
        ->toContain('5200 × 5000')
        ->toContain('26,000,000 pixels exceeds the maximum of 25,000,000 pixels');

    expect(ExternalAgentLifestyleSubmission::query()->count())->toBe(0);
});

it('stores jpeg and transparent png from the file content and keeps both available for approval and sync', function (): void {
    $product = submissionProduct($this->import, 43);
    submissionDraft($product, 1);
    $png = submissionPng();
    expect(ord($png[25]))->toBe(6);

    $this->post('/api/v1/products/'.$product->id.'/lifestyle-submissions', [
        'image' => UploadedFile::fake()->createWithContent('lifestyle.jpg', $png),
        'alt_text' => 'A bracelet worn beside a window.',
        'idempotency_key' => 'png-named-jpg',
    ])->assertCreated();

    $pngSubmission = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'png-named-jpg')->firstOrFail();
    $pngAsset = ImageAsset::query()->findOrFail($pngSubmission->image_asset_id);
    expect($pngSubmission->mime_type)->toBe('image/png')
        ->and($pngAsset->mime_type)->toBe('image/png')
        ->and($pngAsset->extension)->toBe('png')
        ->and(str_ends_with($pngAsset->storage_path, '.png'))->toBeTrue()
        ->and(Storage::disk('public')->get($pngAsset->storage_path))->toBe($png);

    $jpeg = submissionJpeg();
    $this->post('/api/v1/products/'.$product->id.'/lifestyle-submissions', [
        'image' => UploadedFile::fake()->createWithContent('photo.png', $jpeg),
        'alt_text' => 'A second bracelet on linen.',
        'idempotency_key' => 'jpeg-named-png',
    ])->assertCreated();
    $jpegAsset = ImageAsset::query()->findOrFail(
        ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'jpeg-named-png')->value('image_asset_id')
    );
    expect($jpegAsset->mime_type)->toBe('image/jpeg')
        ->and($jpegAsset->extension)->toBe('jpg')
        ->and(str_ends_with($jpegAsset->storage_path, '.jpg'))->toBeTrue()
        ->and(Storage::disk('public')->get($jpegAsset->storage_path))->toBe($jpeg);

    $reviewer = User::factory()->create();
    app(ExternalAgentLifestyleSubmissionService::class)->approve($pngSubmission, $reviewer->id);
    $image = Image::query()->with('imageAsset')->findOrFail($pngSubmission->fresh()->image_id);
    expect(str_ends_with($image->preferredFilename(), '.png'))->toBeTrue()
        ->and($image->desiredSyncSourceUrl())->not->toBeNull()
        ->and($image->alt_text_status)->toBe(Image::ALT_PENDING_REVIEW)
        ->and(Storage::disk('public')->get($image->imageAsset->storage_path))->toBe($png);

    $result = app(ProductShopifyUpdater::class)->syncSelectedProductImages($product->fresh(), [$image->id]);
    expect($result['skipped_not_approved'])->toBe(1)
        ->and($image->fresh()->shopify_id)->toBeNull()
        ->and(Storage::disk('public')->get($pngAsset->storage_path))->toBe($png);
    Http::assertNothingSent();
});

it('rejects a missing, zero, or negative lifestyle position and leaves the gallery unchanged', function (): void {
    $missing = submissionProduct($this->import, 30);
    submissionDraft($missing, null);
    submissionGalleryImage($missing, 1);
    submitLifestyle($missing, 'missing-lip')->assertStatus(422)
        ->assertJsonValidationErrors(['lip_not_specified'])
        ->assertJsonMissingValidationErrors(['lifestyle_image_position']);

    $zero = submissionProduct($this->import, 31);
    submissionDraft($zero, 0);
    $image = submissionGalleryImage($zero, 1);
    submitLifestyle($zero, 'zero-lip')->assertStatus(422)
        ->assertJsonValidationErrors(['lip_infeasible'])
        ->assertJsonMissingValidationErrors(['lifestyle_image_position']);

    $negative = submissionProduct($this->import, 32);
    $draft = submissionDraft($negative, 1);
    NewProductDraft::withoutEvents(fn () => $draft->forceFill(['lifestyle_image_position' => -3])->save());
    submissionGalleryImage($negative, 1);
    submitLifestyle($negative, 'negative-lip')->assertStatus(422)->assertJsonValidationErrors(['lip_infeasible']);

    $unordered = submissionProduct($this->import, 33);
    submissionDraft($unordered, 2);
    submissionGalleryImage($unordered, 1);
    submissionGalleryImage($unordered, 1);
    submitLifestyle($unordered, 'unordered-gallery')->assertStatus(422)
        ->assertJsonValidationErrors(['gallery_order_unresolved'])
        ->assertJsonMissingValidationErrors(['lip_infeasible']);

    expect(ExternalAgentLifestyleSubmission::query()->count())->toBe(0)
        ->and($image->fresh()->position)->toBe(1)
        ->and(Image::query()->count())->toBe(5);
});

it('rejects an invalid image or alt text before storing a submission', function (): void {
    $product = submissionProduct($this->import, 40);
    submissionDraft($product, 1);

    $this->post('/api/v1/products/'.$product->id.'/lifestyle-submissions', [
        'image' => UploadedFile::fake()->create('notes.txt', 20, 'text/plain'),
        'alt_text' => 'A bracelet worn beside a window.',
        'idempotency_key' => 'bad-file',
    ])->assertStatus(422)->assertJsonValidationErrors(['image']);

    $gif = imagecreatetruecolor(10, 10);
    ob_start();
    imagegif($gif);
    $gifBytes = ob_get_clean();
    imagedestroy($gif);
    $rejected = $this->post('/api/v1/products/'.$product->id.'/lifestyle-submissions', [
        'image' => UploadedFile::fake()->createWithContent('lifestyle.png', $gifBytes),
        'alt_text' => 'A bracelet worn beside a window.',
        'idempotency_key' => 'gif-named-png',
    ])->assertStatus(422)->assertJsonValidationErrors(['image']);
    expect($rejected->json('errors.image.0'))->toContain('JPEG or PNG')->toContain('file extension is not used');

    submitLifestyle($product, 'long-alt', str_repeat('a', 126))->assertStatus(422)->assertJsonValidationErrors(['alt_text']);
    submitLifestyle($product, 'html-alt', '<b>A bracelet</b>')->assertStatus(422)->assertJsonValidationErrors(['alt_text']);

    config([
        'external_agent.lifestyle_acceptance.requirements.max_width_px' => 5,
        'external_agent.lifestyle_acceptance.requirements.max_height_px' => 5,
    ]);
    submitLifestyle($product, 'too-wide')->assertStatus(422)->assertJsonValidationErrors(['image']);

    expect(ExternalAgentLifestyleSubmission::query()->count())->toBe(0)
        ->and(Image::query()->count())->toBe(0);
});

it('rejects unauthenticated requests and products outside the write statuses', function (): void {
    $draft = submissionProduct($this->import, 50);
    $active = submissionProduct($this->import, 51, 'active');
    submissionDraft($draft, 1);
    submissionDraft($active, 1);

    $this->flushHeaders()->post('/api/v1/products/'.$draft->id.'/lifestyle-submissions')->assertUnauthorized();
    $this->withToken('fixture-agent-token');
    submitLifestyle($active, 'active')->assertForbidden()
        ->assertJsonPath('message', 'This product status does not accept lifestyle image submissions.');
    $this->post('/api/v1/products/999999/lifestyle-submissions', [
        'image' => UploadedFile::fake()->createWithContent('lifestyle.jpg', submissionJpeg()),
        'alt_text' => 'A bracelet worn beside a window.',
        'idempotency_key' => 'missing',
    ])->assertNotFound();

    config(['external_agent.write_statuses' => []]);
    submitLifestyle($draft, 'disabled')->assertForbidden();
    expect(ExternalAgentLifestyleSubmission::query()->count())->toBe(0);
});

it('replays an identical submission and rejects the same key with different content', function (): void {
    $product = submissionProduct($this->import, 60);
    submissionDraft($product, 1);
    $bytes = submissionJpeg();
    $first = submitLifestyle($product, 'same-key', bytes: $bytes)->assertCreated();
    $second = submitLifestyle($product, 'same-key', bytes: $bytes)->assertOk();

    expect($first->json('data.id'))->toBe($second->json('data.id'))
        ->and(ExternalAgentLifestyleSubmission::query()->count())->toBe(1)
        ->and(Image::query()->count())->toBe(0);

    submitLifestyle($product, 'same-key', 'A different bracelet description.', $bytes)->assertStatus(409);
    expect(ExternalAgentLifestyleSubmission::query()->count())->toBe(1);

    $reviewer = User::factory()->create();
    app(ExternalAgentLifestyleSubmissionService::class)->approve(
        ExternalAgentLifestyleSubmission::query()->firstOrFail(),
        $reviewer->id,
    );
    submitLifestyle($product, 'same-key', bytes: $bytes)->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.awaiting_approval', false);
    expect(Image::query()->where('product_id', $product->id)->count())->toBe(1);
});

it('does not apply a submission after the lifestyle position changes', function (): void {
    $product = submissionProduct($this->import, 70);
    $existing = submissionGalleryImage($product, 1);
    $draft = submissionDraft($product, 2);
    submitLifestyle($product, 'stale')->assertCreated();
    NewProductDraft::withoutEvents(fn () => $draft->forceFill(['lifestyle_image_position' => 1])->save());

    $reviewer = User::factory()->create();
    expect(fn () => app(ExternalAgentLifestyleSubmissionService::class)->approve(
        ExternalAgentLifestyleSubmission::query()->firstOrFail(),
        $reviewer->id,
    ))->toThrow(Illuminate\Validation\ValidationException::class);

    expect(Image::query()->where('product_id', $product->id)->count())->toBe(1)
        ->and($existing->fresh()->position)->toBe(1)
        ->and(ExternalAgentLifestyleSubmission::query()->firstOrFail()->status)->toBe('pending');
});

it('places a lifestyle image at the requested position or the next available position', function (): void {
    $reviewer = User::factory()->create();
    $service = app(ExternalAgentLifestyleSubmissionService::class);

    $empty = submissionProduct($this->import, 110);
    $emptyDraft = submissionDraft($empty, 4);
    submitLifestyle($empty, 'empty-gallery')->assertCreated()
        ->assertJsonPath('data.lifestyle_image_position', 4)
        ->assertJsonPath('data.effective_lifestyle_image_position', 1);
    $service->approve(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'empty-gallery')->firstOrFail(), $reviewer->id);
    expect(Image::query()->where('product_id', $empty->id)->sole()->position)->toBe(1)
        ->and($emptyDraft->fresh()->lifestyle_image_position)->toBe(4);

    $partial = submissionProduct($this->import, 111);
    $partialDraft = submissionDraft($partial, 4);
    $partialFirst = submissionGalleryImage($partial, 1);
    submitLifestyle($partial, 'partial-gallery')->assertCreated()
        ->assertJsonPath('data.lifestyle_image_position', 4)
        ->assertJsonPath('data.effective_lifestyle_image_position', 2);
    $service->approve(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'partial-gallery')->firstOrFail(), $reviewer->id);
    expect($partialFirst->fresh()->position)->toBe(1)
        ->and(Image::query()->where('product_id', $partial->id)->orderBy('id')->pluck('position')->all())->toBe([1, 2])
        ->and($partialDraft->fresh()->lifestyle_image_position)->toBe(4);

    $full = submissionProduct($this->import, 112);
    submissionDraft($full, 2);
    $fullImages = [
        submissionGalleryImage($full, 1),
        submissionGalleryImage($full, 2),
        submissionGalleryImage($full, 3),
    ];
    submitLifestyle($full, 'full-gallery')->assertCreated()
        ->assertJsonPath('data.lifestyle_image_position', 2)
        ->assertJsonPath('data.effective_lifestyle_image_position', 2);
    $service->approve(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'full-gallery')->firstOrFail(), $reviewer->id);
    expect($fullImages[0]->fresh()->position)->toBe(1)
        ->and($fullImages[1]->fresh()->position)->toBe(3)
        ->and($fullImages[2]->fresh()->position)->toBe(4)
        ->and(Image::query()->where('product_id', $full->id)->where('position', 2)->count())->toBe(1);

    $beyond = submissionProduct($this->import, 113);
    $beyondDraft = submissionDraft($beyond, 9);
    $beyondImages = [
        submissionGalleryImage($beyond, 1),
        submissionGalleryImage($beyond, 2),
        submissionGalleryImage($beyond, 3),
    ];
    submitLifestyle($beyond, 'beyond-gallery')->assertCreated()
        ->assertJsonPath('data.lifestyle_image_position', 9)
        ->assertJsonPath('data.effective_lifestyle_image_position', 4);
    submissionGalleryImage($beyond, 4);
    $service->approve(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'beyond-gallery')->firstOrFail(), $reviewer->id);
    expect($beyondImages[0]->fresh()->position)->toBe(1)
        ->and($beyondImages[1]->fresh()->position)->toBe(2)
        ->and($beyondImages[2]->fresh()->position)->toBe(3)
        ->and(Image::query()->where('product_id', $beyond->id)->orderBy('position')->pluck('position')->all())->toBe([1, 2, 3, 4, 5])
        ->and($beyondDraft->fresh()->lifestyle_image_position)->toBe(9);

    $stack = submissionProduct($this->import, 114, overrides: ['is_bundle' => true, 'title' => 'Stack']);
    $component = submissionProduct($this->import, 115, 'active', ['title' => 'Component']);
    $owned = submissionGalleryImage($stack, 1, ['ownership' => ImageOwnership::STACK_OWNED]);
    $componentImage = submissionGalleryImage($component, 1);
    $inherited = [
        submissionGalleryImage($stack, 2, [
            'ownership' => ImageOwnership::COMPONENT_INHERITED,
            'source_image_id' => $componentImage->id,
        ]),
        submissionGalleryImage($stack, 3, [
            'ownership' => ImageOwnership::COMPONENT_INHERITED,
            'source_image_id' => $componentImage->id,
        ]),
    ];
    $stackDraft = submissionDraft($stack, 6, ['bundle_product_ids' => [$component->id]]);
    submitLifestyle($stack, 'stack-beyond')->assertCreated()
        ->assertJsonPath('data.lifestyle_image_position', 6)
        ->assertJsonPath('data.effective_lifestyle_image_position', 2);
    $service->approve(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'stack-beyond')->firstOrFail(), $reviewer->id);
    $added = Image::query()->where('product_id', $stack->id)->where('position', 2)->firstOrFail();
    expect($added->ownership)->toBe(ImageOwnership::STACK_OWNED)
        ->and($added->source_image_id)->toBeNull()
        ->and($owned->fresh()->position)->toBe(1)
        ->and($inherited[0]->fresh()->position)->toBe(3)
        ->and($inherited[1]->fresh()->position)->toBe(4)
        ->and($stackDraft->fresh()->lifestyle_image_position)->toBe(6);
});

it('still marks a manually created gallery image for Shopify sync', function (): void {
    $product = submissionProduct($this->import, 80);
    $image = Image::query()->create([
        'product_id' => $product->id,
        'position' => 1,
        'alt_text' => 'Manual upload',
        'image_path' => 'manual/manual.jpg',
    ]);

    expect($image->fresh()->needs_shopify_image_sync)->toBeTrue()
        ->and(ExternalAgentLifestyleSubmission::query()->count())->toBe(0);
    Bus::assertNotDispatched(SelectedProductImageShopifySyncJob::class);
    Http::assertNothingSent();
});

it('submits a lifestyle image by SKU and rejects an ambiguous SKU', function (): void {
    $product = submissionProduct($this->import, 90);
    submissionDraft($product, 1);
    test()->post('/api/v1/lifestyle-submissions', [
        'sku' => 'sku-90',
        'image' => UploadedFile::fake()->createWithContent('lifestyle.jpg', submissionJpeg()),
        'alt_text' => 'A bracelet worn beside a window.',
        'idempotency_key' => 'sku-90',
    ])->assertCreated()->assertJsonPath('data.product_id', $product->id)->assertJsonPath('data.sku', 'SKU-90');

    $other = submissionProduct($this->import, 91);
    Variant::query()->where('product_id', $other->id)->update(['sku' => 'SKU-90']);
    submissionDraft($other, 1);
    $ambiguous = test()->post('/api/v1/lifestyle-submissions', [
        'sku' => 'SKU-90',
        'image' => UploadedFile::fake()->createWithContent('lifestyle.jpg', submissionJpeg()),
        'alt_text' => 'A second bracelet.',
        'idempotency_key' => 'sku-90-ambiguous',
    ])->assertStatus(409)->assertJsonValidationErrors(['sku']);
    expect($ambiguous->json('product_ids'))->toBe([$product->id, $other->id])
        ->and(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'sku-90-ambiguous')->exists())->toBeFalse();

    test()->post('/api/v1/lifestyle-submissions', [
        'sku' => 'SKU-MISSING',
        'image' => UploadedFile::fake()->createWithContent('lifestyle.jpg', submissionJpeg()),
        'alt_text' => 'A bracelet worn beside a window.',
        'idempotency_key' => 'missing-sku',
    ])->assertNotFound();

    $active = submissionProduct($this->import, 92, 'active');
    submissionDraft($active, 1);
    test()->post('/api/v1/lifestyle-submissions', [
        'sku' => 'SKU-92',
        'image' => UploadedFile::fake()->createWithContent('lifestyle.jpg', submissionJpeg()),
        'alt_text' => 'A bracelet worn beside a window.',
        'idempotency_key' => 'active-sku',
    ])->assertForbidden();
});

it('accepts a product created in Shopify before the next catalog observation', function (): void {
    $product = submissionProduct($this->import, 93);
    Variant::query()->where('product_id', $product->id)->update([
        'shopify_id' => null,
        'last_shopify_seen_at' => null,
    ]);
    submissionDraft($product, 1);
    submitLifestyle($product, 'created-in-shopify')->assertCreated();

    $typed = submissionProduct($this->import, 94);
    Variant::query()->where('product_id', $typed->id)->update([
        'shopify_id' => null,
        'last_shopify_seen_at' => null,
    ]);
    submissionDraft($typed, 1, ['handle' => 'typed-handle']);
    submitLifestyle($typed, 'typed-shopify-id')->assertStatus(422)
        ->assertJsonValidationErrors(['shopify_creation_unverified'])
        ->assertJsonMissingValidationErrors(['lifestyle_image_position']);
});

it('returns every current readiness blocker under its own code', function (): void {
    $product = submissionProduct($this->import, 95, 'draft', ['handle' => '']);
    Variant::query()->where('product_id', $product->id)->update([
        'shopify_id' => null,
        'last_shopify_seen_at' => null,
    ]);
    submissionDraft($product, null, ['handle' => '']);

    submitLifestyle($product, 'several-blockers')->assertStatus(422)
        ->assertJsonValidationErrors(['shopify_handle_missing', 'shopify_creation_unverified', 'lip_not_specified'])
        ->assertJsonMissingValidationErrors(['lifestyle_image_position']);
});

it('gives an approved lifestyle image the versioned import filename sent to Shopify', function (): void {
    $reviewer = User::factory()->create();
    $service = app(ExternalAgentLifestyleSubmissionService::class);
    $product = submissionProduct($this->import, 210, 'draft', [
        'handle' => 'test-stack-sunshine-sangria-secrets-stack',
        'title' => 'Test Stack Sunshine, Sangria & Secrets Stack',
        'first_image_auto_rename_completed_at' => now(),
    ]);
    submissionDraft($product, 1);
    submitLifestyle($product, 'versioned-normal')->assertCreated();
    $service->approve(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'versioned-normal')->firstOrFail(), $reviewer->id);
    $first = Image::query()->where('product_id', $product->id)->firstOrFail();

    expect($first->approved_filename)->toBe('test-stack-sunshine-sangria-secrets-stack-1-v1.jpg')
        ->and($first->filename_version)->toBe(1)
        ->and($first->desiredSyncSourceUrl())->toContain('test-stack-sunshine-sangria-secrets-stack-1-v1.jpg')
        ->and($first->approved_filename)->not->toBe('test-stack-sunshine-sangria-secrets-stack-01.jpg');

    submitLifestyle($product, 'versioned-replacement', bytes: submissionJpeg(24, 36))->assertCreated();
    $service->approve(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'versioned-replacement')->firstOrFail(), $reviewer->id);
    $replacement = Image::query()->where('product_id', $product->id)->where('position', 1)->where('id', '!=', $first->id)->firstOrFail();

    expect($replacement->approved_filename)->toBe('test-stack-sunshine-sangria-secrets-stack-1-v2.jpg')
        ->and($replacement->filename_version)->toBe(2)
        ->and($first->fresh()->approved_filename)->toBe('test-stack-sunshine-sangria-secrets-stack-1-v1.jpg')
        ->and($first->fresh()->filename_version)->toBe(1)
        ->and($replacement->desiredSyncSourceUrl())->toContain('test-stack-sunshine-sangria-secrets-stack-1-v2.jpg');

    $operation = app(ImageUploadOperations::class)->claim($replacement->fresh(), (string) $product->shopify_id, []);
    expect($operation->source_url)->toContain('test-stack-sunshine-sangria-secrets-stack-1-v2.jpg')
        ->and($replacement->fresh()->filename_version)->toBe(2)
        ->and($first->fresh()->filename_version)->toBe(1);

    $stack = submissionProduct($this->import, 211, 'draft', [
        'handle' => 'test-stack-sunshine-sangria-secrets-stack-b',
        'is_bundle' => true,
        'first_image_auto_rename_completed_at' => now(),
    ]);
    $component = submissionProduct($this->import, 212, 'active');
    $componentAsset = app(ProductImageBackupService::class)->storeManagedUpload(submissionJpeg(12, 16), 'jpg', 'image/jpeg', 'component.jpg');
    Image::withoutEvents(fn () => Image::create([
        'product_id' => $component->id,
        'position' => 2,
        'image_asset_id' => $componentAsset->id,
        'backup_status' => Image::BACKUP_STATUS_BACKED_UP,
        'backup_completed_at' => now(),
        'sync_state' => Image::SYNC_STATE_LOCAL_NEW,
    ]));
    submissionDraft($stack, 1, ['bundle_product_ids' => [$component->id]]);
    submitLifestyle($stack, 'versioned-stack')->assertCreated();
    $service->approve(ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'versioned-stack')->firstOrFail(), $reviewer->id);
    $stackImage = Image::query()->where('product_id', $stack->id)->where('ownership', ImageOwnership::STACK_OWNED)->firstOrFail();

    app(ComponentStackPropagation::class)->stageStack($stack->fresh());

    expect($stackImage->fresh()->approved_filename)->toBe('test-stack-sunshine-sangria-secrets-stack-b-1-v1.jpg')
        ->and($stackImage->fresh()->filename_version)->toBe(1)
        ->and($stackImage->fresh()->ownership)->toBe(ImageOwnership::STACK_OWNED)
        ->and(Image::query()->where('product_id', $stack->id)->where('ownership', ImageOwnership::COMPONENT_INHERITED)->count())->toBe(1)
        ->and(Image::query()->where('product_id', $stack->id)->pluck('approved_filename')->unique()->count())->toBe(2);
});
