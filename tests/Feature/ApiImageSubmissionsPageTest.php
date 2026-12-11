<?php

use App\Enums\PermissionEnum;
use App\Filament\Pages\ApiImageSubmissions;
use App\Http\Controllers\ApiImageSubmissionThumbnailController;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\RelationManagers\ImagesRelationManager;
use App\Filament\Support\ApiImageSubmissionPreview;
use App\Jobs\RebuildDependentStackImagesJob;
use App\Jobs\SelectedProductImageShopifySyncJob;
use App\Models\ExternalAgentLifestyleSubmission;
use App\Models\Image;
use App\Models\Import;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\ExternalAgentLifestyleSubmissionService;
use App\Services\ImageGenerationEvidence;
use App\Services\ProductImageBackupService;
use Filament\Notifications\Notification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    $db = DB::connection();
    if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
        throw new RuntimeException('API image submission page tests require in-memory SQLite.');
    }
    config([
        'external_agent.token_hashes' => ['test-agent' => hash('sha256', 'fixture-agent-token')],
        'external_agent.read_statuses' => ['draft', 'active'],
        'external_agent.write_statuses' => ['draft', 'active'],
        'external_agent.operation_permissions' => [
            'draft' => ['insert', 'replace'],
            'active' => [
                'insert' => ['flat_lay'],
                'replace' => ['lifestyle', 'flat_lay'],
            ],
        ],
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
        'filename' => 'api-image-submissions.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
    ]);
    $this->editor = User::factory()->create([
        'name' => 'Queue Reviewer',
        'email' => 'queue-reviewer@mackscs.com',
        'is_active' => true,
        'force_password_change' => false,
    ]);
    $this->editor->givePermissionTo(Permission::findOrCreate(PermissionEnum::ProductEdit->value, 'web'));
    $this->actingAs($this->editor);
});

function pageQueueJpeg(int $width = 20, int $height = 30): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, 20, 70, 90));
    ob_start();
    imagejpeg($image, null, 80);
    $bytes = ob_get_clean();
    imagedestroy($image);

    return is_string($bytes) ? $bytes : '';
}

function pageQueueProduct(Import $import, int $number, array $overrides = []): Product
{
    $product = Product::withoutEvents(fn () => Product::create($overrides + [
        'import_id' => $import->id,
        'shopify_id' => "gid://shopify/Product/{$number}",
        'handle' => $overrides['handle'] ?? "queue-product-{$number}",
        'status' => $overrides['status'] ?? 'draft',
        'title' => $overrides['title'] ?? "Queue product {$number}",
        'approval_version' => 1,
        'first_image_auto_rename_completed_at' => now(),
    ]));
    Variant::withoutEvents(fn () => Variant::create([
        'product_id' => $product->id,
        'sku' => "SKU-PAGE-{$number}",
        'shopify_id' => "gid://shopify/ProductVariant/{$number}",
        'position' => 1,
        'last_shopify_seen_at' => now(),
    ]));

    return $product;
}

function pageQueuePhotograph(Product $product, int $position, string $bytes, array $extra = []): Image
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

function pageQueueHistoricalPhotograph(Product $product, int $position, string $bytes): Image
{
    return pageQueuePhotograph($product, $position, $bytes, [
        'shopify_id' => "gid://shopify/ProductImage/{$product->id}{$position}",
        'ownership' => null,
        'source_image_id' => null,
        'approved_filename' => $product->handle."-{$position}-v1.jpg",
        'filename_version' => 1,
    ]);
}

function pageQueueOriginal(Product $product, User $reviewer): Image
{
    $image = pageQueuePhotograph($product, 1, pageQueueJpeg(18, 24));
    app(ImageGenerationEvidence::class)->designate(
        $image,
        'original',
        true,
        $reviewer->id,
        ImageGenerationEvidence::pin($image->fresh(), $image->imageAsset),
    );

    return $image->fresh();
}

function pageQueueSubmit(Product $product, string $type, string $operation, string $key, ?int $position = null, ?string $bytes = null)
{
    $payload = [
        'sku' => Variant::query()->where('product_id', $product->id)->value('sku'),
        'image' => UploadedFile::fake()->createWithContent("{$type}.jpg", $bytes ?? pageQueueJpeg(40, 50)),
        'image_type' => $type,
        'operation' => $operation,
        'alt_text' => $type === 'flat_lay' ? 'Products arranged on linen.' : 'A bracelet worn beside a window.',
        'idempotency_key' => $key,
    ];
    if ($position !== null) {
        $payload['position'] = $position;
    }

    return test()->post('/api/v1/image-submissions', $payload);
}

function pageQueueRole(Image $image): ?string
{
    $role = DB::table('image_generation_designations')->where('image_id', $image->id)->value('role');

    return is_string($role) ? $role : null;
}

it('shows the queue only to product editors and counts pending submissions', function (): void {
    expect(ApiImageSubmissions::getNavigationGroup())->toBe('Catalog')
        ->and(ApiImageSubmissions::getNavigationLabel())->toBe('API Image Submissions')
        ->and(ApiImageSubmissions::getNavigationSort())->toBe(2)
        ->and(ProductResource::getNavigationSort())->toBe(2);

    $product = pageQueueProduct($this->import, 801, ['title' => 'Amber Bracelet']);
    pageQueueOriginal($product, $this->editor);
    pageQueueSubmit($product, 'lifestyle', 'insert', 'queue-pending', null, pageQueueJpeg(40, 50))->assertCreated();
    pageQueueSubmit($product, 'flat_lay', 'insert', 'queue-approved', null, pageQueueJpeg(42, 55))->assertCreated();
    app(ExternalAgentLifestyleSubmissionService::class)->approve(
        ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'queue-approved')->firstOrFail(),
        $this->editor->id,
    );

    expect(ApiImageSubmissions::getNavigationBadge())->toBe('1')
        ->and(ApiImageSubmissions::canAccess())->toBeTrue();

    $pending = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'queue-pending')->firstOrFail();
    $accepted = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'queue-approved')->firstOrFail();
    $fullImageUrl = ApiImageSubmissionPreview::payload($pending, $product)['imageUrl'];
    expect($fullImageUrl)->not->toBeNull();

    Livewire::test(ApiImageSubmissions::class)
        ->assertSuccessful()
        ->loadTable()
        ->assertCanSeeTableRecords([$pending])
        ->assertCanNotSeeTableRecords([$accepted])
        ->assertSee('SKU-PAGE-801')
        ->assertSee('Amber Bracelet')
        ->assertSee('Individual')
        ->assertSee('Lifestyle')
        ->assertSee('Insert')
        ->assertSee('Pending')
        ->assertSee('/api-image-submissions/'.$pending->id.'/thumbnail')
        ->assertSee('aspect-ratio: 4 / 5')
        ->assertSee('loading="lazy"', false)
        ->assertSee('acceptSubmission('.$pending->id.')')
        ->assertSee('Preview')
        ->assertDontSee('Current')
        ->assertDontSee('Replacement')
        ->assertDontSee('view=current')
        ->assertDontSee($fullImageUrl)
        ->call('previewImage', $pending->id, 'submitted')
        ->assertDispatched('open-submission-photo')
        ->assertDontSee($fullImageUrl);

    expect(Livewire::test(ApiImageSubmissions::class)->instance()->summaryCounts())->toMatchArray([
        'pending' => 1,
        'approved' => 1,
        'rejected' => 0,
    ]);

    $this->actingAs(User::factory()->create(['is_active' => true, 'email' => 'plain-user@mackscs.com']));
    expect(ApiImageSubmissions::canAccess())->toBeFalse()
        ->and(ApiImageSubmissions::getNavigationBadge())->toBeNull();
    Livewire::test(ApiImageSubmissions::class)->assertForbidden();

    $this->actingAs($this->editor);
    $component = Livewire::test(ApiImageSubmissions::class);
    $this->editor->revokePermissionTo(PermissionEnum::ProductEdit->value);
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    $component->call('acceptReview')->assertForbidden();
});

it('searches and filters submissions without leaving the database query', function (): void {
    $amber = pageQueueProduct($this->import, 811, ['title' => 'Amber Bracelet']);
    pageQueueOriginal($amber, $this->editor);
    pageQueueSubmit($amber, 'lifestyle', 'insert', 'filter-amber')->assertCreated();

    $chain = pageQueueProduct($this->import, 812, ['title' => 'Plain Chain', 'status' => 'active', 'handle' => 'plain-chain']);
    pageQueueOriginal($chain, $this->editor);
    pageQueueSubmit($chain, 'flat_lay', 'insert', 'filter-chain')->assertCreated();

    $stack = pageQueueProduct($this->import, 813, ['title' => 'Historical Stack', 'is_bundle' => true, 'handle' => 'historical-stack-813']);
    pageQueueHistoricalPhotograph($stack, 1, pageQueueJpeg(18, 24));
    pageQueueHistoricalPhotograph($stack, 2, pageQueueJpeg(19, 25));
    pageQueueHistoricalPhotograph($stack, 3, pageQueueJpeg(20, 26));
    pageQueueSubmit($stack, 'lifestyle', 'replace', 'filter-stack', 1)->assertCreated();

    $oldProduct = pageQueueProduct($this->import, 814, ['title' => 'Older Pendant']);
    pageQueueOriginal($oldProduct, $this->editor);
    pageQueueSubmit($oldProduct, 'lifestyle', 'insert', 'filter-old')->assertCreated();
    ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'filter-old')->firstOrFail()
        ->forceFill(['created_at' => now()->subDays(5), 'agent' => 'other-agent'])
        ->save();

    $amberSubmission = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'filter-amber')->firstOrFail();
    $chainSubmission = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'filter-chain')->firstOrFail();
    $stackSubmission = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'filter-stack')->firstOrFail();
    $oldSubmission = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'filter-old')->firstOrFail();

    Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->searchTable('SKU-PAGE-812')
        ->assertCanSeeTableRecords([$chainSubmission])
        ->assertCanNotSeeTableRecords([$amberSubmission, $stackSubmission]);

    Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->searchTable('Amber')
        ->assertCanSeeTableRecords([$amberSubmission])
        ->assertCanNotSeeTableRecords([$chainSubmission]);

    Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->filterTable('product_status', 'active')
        ->assertCanSeeTableRecords([$chainSubmission])
        ->assertCanNotSeeTableRecords([$amberSubmission, $stackSubmission]);

    Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->filterTable('product_type', 'stack')
        ->assertCanSeeTableRecords([$stackSubmission])
        ->assertCanNotSeeTableRecords([$amberSubmission, $chainSubmission]);

    Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->filterTable('image_type', 'flat_lay')
        ->assertCanSeeTableRecords([$chainSubmission])
        ->assertCanNotSeeTableRecords([$amberSubmission, $stackSubmission]);

    Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->filterTable('operation', 'replace')
        ->assertCanSeeTableRecords([$stackSubmission])
        ->assertCanNotSeeTableRecords([$amberSubmission, $chainSubmission])
        ->assertSee('Replace')
        ->assertSee('Preview')
        ->assertDontSee('view=current')
        ->assertSee('aspect-ratio: 4 / 5');

    Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->filterTable('agent', 'other-agent')
        ->assertCanSeeTableRecords([$oldSubmission])
        ->assertCanNotSeeTableRecords([$amberSubmission]);

    Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->filterTable('submitted', ['from' => now()->toDateString(), 'until' => now()->toDateString()])
        ->assertCanSeeTableRecords([$amberSubmission, $chainSubmission, $stackSubmission])
        ->assertCanNotSeeTableRecords([$oldSubmission]);

    $queue = Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->searchTable('SKU-PAGE-812')
        ->filterTable('product_status', 'active')
        ->call('acceptSubmission', $chainSubmission->id)
        ->assertSet('tableSearch', 'SKU-PAGE-812');
    expect(data_get($queue->get('tableFilters'), 'product_status.value'))->toBe('active')
        ->and($chainSubmission->fresh()->status)->toBe('approved')
        ->and(Image::query()->where('product_id', $chain->id)->where('alt_text_status', Image::ALT_PENDING_REVIEW)->count())->toBe(1);
    $queue->assertCanNotSeeTableRecords([$amberSubmission, $chainSubmission->fresh()]);
});

it('reviews one submission at a time and keeps the product page on the same records', function (): void {
    $first = pageQueueProduct($this->import, 821, ['title' => 'First Bracelet', 'handle' => 'first-bracelet']);
    $original = pageQueueOriginal($first, $this->editor);
    pageQueueSubmit($first, 'lifestyle', 'insert', 'review-first', null, pageQueueJpeg(48, 60))->assertCreated();
    $second = pageQueueProduct($this->import, 822, ['title' => 'Second Bracelet', 'handle' => 'second-bracelet']);
    pageQueueOriginal($second, $this->editor);
    pageQueuePhotograph($second, 2, pageQueueJpeg(21, 28));
    pageQueueSubmit($second, 'lifestyle', 'replace', 'review-second', 2, pageQueueJpeg(52, 64))->assertCreated();

    $firstSubmission = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'review-first')->firstOrFail();
    $secondSubmission = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'review-second')->firstOrFail();
    $fullImageUrl = ApiImageSubmissionPreview::payload($firstSubmission, $first)['imageUrl'];
    $storedHash = hash_file('sha256', Storage::disk($firstSubmission->imageAsset->storage_disk ?: 'public')->path($firstSubmission->imageAsset->storage_path));

    Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $first, 'pageClass' => EditProduct::class])
        ->assertTableActionVisible('reviewApiImageSubmissions');

    $page = Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->assertSee('Insert')
        ->assertSee('Replace')
        ->assertSee('acceptSubmission('.$firstSubmission->id.')')
        ->assertSee('promptReject('.$secondSubmission->id.')')
        ->assertSee('previewImage('.$secondSubmission->id.', \'submitted\')', false)
        ->assertDontSee('view=current')
        ->assertSee('loading="lazy"', false)
        ->call('openReview', $firstSubmission->id)
        ->assertSet('reviewSubmissionId', $firstSubmission->id)
        ->assertSee($fullImageUrl)
        ->assertSee('aspect-ratio: 4 / 5')
        ->assertSee('Storefront preview · 4:5')
        ->assertSee('Show full image')
        ->assertSee('First Bracelet')
        ->assertSee('SKU-PAGE-821')
        ->assertSee('Open product')
        ->assertSee(ProductResource::getUrl('edit', ['record' => $first]))
        ->assertDontSee('Existing photograph')
        ->set('rejectionReason', 'Crop cuts off the clasp')
        ->call('rejectReview')
        ->assertSet('reviewSubmissionId', $secondSubmission->id);

    expect($firstSubmission->fresh()->status)->toBe('rejected')
        ->and($firstSubmission->fresh()->rejection_reason)->toBe('Crop cuts off the clasp')
        ->and($firstSubmission->fresh()->approved_by)->toBe($this->editor->id)
        ->and($firstSubmission->fresh()->approved_at)->not->toBeNull()
        ->and(Image::query()->where('product_id', $first->id)->count())->toBe(1)
        ->and($original->fresh()->image_asset_id)->toBe($original->image_asset_id)
        ->and(hash_file('sha256', Storage::disk($firstSubmission->imageAsset->storage_disk ?: 'public')->path($firstSubmission->imageAsset->storage_path)))->toBe($storedHash);

    $page->assertSee('Existing photograph')
        ->assertSee('Proposed replacement')
        ->assertSee('aspect-ratio: 4 / 5')
        ->call('acceptReview')
        ->assertSet('reviewSubmissionId', null);

    $replaced = Image::query()->where('product_id', $second->id)->where('position', 2)->firstOrFail();
    expect($secondSubmission->fresh()->status)->toBe('approved')
        ->and($replaced->alt_text_status)->toBe(Image::ALT_PENDING_REVIEW)
        ->and($replaced->approved_filename)->toContain('-v')
        ->and($replaced->shopify_id)->toBeNull()
        ->and(pageQueueRole($replaced))->toBe('lifestyle');

    Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $first->fresh(), 'pageClass' => EditProduct::class])
        ->assertTableActionHidden('reviewApiImageSubmissions');
    Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $second->fresh(), 'pageClass' => EditProduct::class])
        ->assertTableActionHidden('reviewApiImageSubmissions');

    Livewire::test(ApiImageSubmissions::class)
        ->call('filterStatus', 'rejected')
        ->loadTable()
        ->assertCanSeeTableRecords([$firstSubmission->fresh()])
        ->call('openReview', $firstSubmission->id)
        ->assertSee('Crop cuts off the clasp')
        ->assertSee('Queue Reviewer')
        ->assertSee('Rejected')
        ->assertDontSee('wire:click="acceptReview"')
        ->assertDontSee('acceptSubmission(')
        ->call('acceptReview');

    expect($firstSubmission->fresh()->status)->toBe('rejected')
        ->and(Image::query()->where('product_id', $first->id)->count())->toBe(1);
    Notification::assertNotified('Already reviewed');
    Http::assertNothingSent();
    Bus::assertNotDispatched(SelectedProductImageShopifySyncJob::class);
    Bus::assertNotDispatched(RebuildDependentStackImagesJob::class);
});

it('accepts selected submissions for one product in order and leaves the rest pending', function (): void {
    $stack = pageQueueProduct($this->import, 831, ['title' => 'Queue Stack', 'is_bundle' => true, 'handle' => 'queue-stack-831']);
    $lifestyle = pageQueueHistoricalPhotograph($stack, 1, pageQueueJpeg(18, 24));
    $firstComponent = pageQueueHistoricalPhotograph($stack, 2, pageQueueJpeg(19, 25));
    $secondComponent = pageQueueHistoricalPhotograph($stack, 3, pageQueueJpeg(20, 26));
    pageQueueSubmit($stack, 'lifestyle', 'replace', 'stack-life', 1, pageQueueJpeg(60, 75))->assertCreated();
    pageQueueSubmit($stack, 'flat_lay', 'insert', 'stack-flat', null, pageQueueJpeg(61, 76))->assertCreated();

    $other = pageQueueProduct($this->import, 832, ['title' => 'Left Pending', 'handle' => 'left-pending']);
    pageQueueOriginal($other, $this->editor);
    pageQueueSubmit($other, 'lifestyle', 'insert', 'left-pending')->assertCreated();

    $life = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'stack-life')->firstOrFail();
    $flat = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'stack-flat')->firstOrFail();
    $untouched = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'left-pending')->firstOrFail();

    Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->assertTableBulkActionExists('acceptSelected')
        ->callTableBulkAction('acceptSelected', [$flat, $life]);

    $gallery = Image::query()->where('product_id', $stack->id)->orderBy('position')->get();
    expect($life->fresh()->status)->toBe('approved')
        ->and($flat->fresh()->status)->toBe('approved')
        ->and($untouched->fresh()->status)->toBe('pending')
        ->and($gallery->pluck('position')->all())->toBe([1, 2, 3, 4])
        ->and(pageQueueRole($gallery[0]))->toBe('lifestyle')
        ->and(pageQueueRole($gallery[1]))->toBe('flat_lay')
        ->and($gallery[0]->id)->toBe($lifestyle->id)
        ->and($gallery[0]->approved_filename)->toContain('-v')
        ->and($gallery[0]->alt_text_status)->toBe(Image::ALT_PENDING_REVIEW)
        ->and($gallery[1]->approved_filename)->toContain('-v')
        ->and($gallery[1]->alt_text_status)->toBe(Image::ALT_PENDING_REVIEW)
        ->and($gallery->first(fn (Image $image): bool => $image->image_asset_id === $firstComponent->image_asset_id))->not->toBeNull()
        ->and($gallery->first(fn (Image $image): bool => $image->image_asset_id === $secondComponent->image_asset_id)?->shopify_id)->toBe($secondComponent->shopify_id)
        ->and(Image::query()->where('product_id', $other->id)->count())->toBe(1)
        ->and($stack->fresh()->image_rebuild_status)->toBeNull()
        ->and(DB::table('stack_image_sync_tasks')->where('stack_product_id', $stack->id)->count())->toBe(0);
    Http::assertNothingSent();
    Bus::assertNotDispatched(SelectedProductImageShopifySyncJob::class);
    Bus::assertNotDispatched(RebuildDependentStackImagesJob::class);
});

it('reports stale and already reviewed rows without accepting anything else in the selection', function (): void {
    $staleProduct = pageQueueProduct($this->import, 841, ['title' => 'Stale Target', 'handle' => 'stale-target']);
    pageQueueOriginal($staleProduct, $this->editor);
    $target = pageQueuePhotograph($staleProduct, 2, pageQueueJpeg(22, 29));
    pageQueueSubmit($staleProduct, 'lifestyle', 'replace', 'bulk-stale', 2, pageQueueJpeg(70, 80))->assertCreated();
    $target->forceFill(['photograph_version' => 9])->save();

    $validProduct = pageQueueProduct($this->import, 842, ['title' => 'Valid Insert', 'handle' => 'valid-insert']);
    pageQueueOriginal($validProduct, $this->editor);
    pageQueueSubmit($validProduct, 'lifestyle', 'insert', 'bulk-valid', null, pageQueueJpeg(71, 81))->assertCreated();

    $reviewedProduct = pageQueueProduct($this->import, 843, ['title' => 'Already Reviewed', 'handle' => 'already-reviewed']);
    pageQueueOriginal($reviewedProduct, $this->editor);
    pageQueueSubmit($reviewedProduct, 'lifestyle', 'insert', 'bulk-reviewed')->assertCreated();
    app(ExternalAgentLifestyleSubmissionService::class)->reject(
        ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'bulk-reviewed')->firstOrFail(),
        $this->editor->id,
        'Already decided',
    );

    $leftOut = pageQueueProduct($this->import, 844, ['title' => 'Not Selected', 'handle' => 'not-selected']);
    pageQueueOriginal($leftOut, $this->editor);
    pageQueueSubmit($leftOut, 'lifestyle', 'insert', 'bulk-left-out')->assertCreated();

    $stale = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'bulk-stale')->firstOrFail();
    $valid = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'bulk-valid')->firstOrFail();
    $reviewed = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'bulk-reviewed')->firstOrFail();
    $unselected = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'bulk-left-out')->firstOrFail();

    $page = Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->call('filterStatus', '')
        ->call('openReview', $stale->id)
        ->assertSee('Existing photograph')
        ->assertSee('Proposed replacement');
    $result = $page->instance()->reviewSelected(collect([$reviewed, $stale, $valid]), 'approve');

    expect($result['accepted'])->toBe(1)
        ->and($result['failures'])->toHaveCount(2)
        ->and(collect($result['successes'])->pluck('sku')->all())->toBe(['SKU-PAGE-842'])
        ->and(collect($result['failures'])->pluck('sku')->sort()->values()->all())->toBe(['SKU-PAGE-841', 'SKU-PAGE-843'])
        ->and(collect($result['failures'])->firstWhere('sku', 'SKU-PAGE-841')['reason'])->toContain('changed, moved, or been removed')
        ->and(collect($result['failures'])->firstWhere('sku', 'SKU-PAGE-843')['reason'])->toContain('already been reviewed')
        ->and($stale->fresh()->status)->toBe('pending')
        ->and($target->fresh()->photograph_version)->toBe(9)
        ->and($target->fresh()->image_asset_id)->toBe($target->image_asset_id)
        ->and($valid->fresh()->status)->toBe('approved')
        ->and($reviewed->fresh()->status)->toBe('rejected')
        ->and($reviewed->fresh()->rejection_reason)->toBe('Already decided')
        ->and($unselected->fresh()->status)->toBe('pending')
        ->and(Image::query()->where('product_id', $validProduct->id)->count())->toBe(2)
        ->and(Image::query()->where('product_id', $leftOut->id)->count())->toBe(1)
        ->and(Image::query()->where('product_id', $staleProduct->id)->count())->toBe(2);
    Http::assertNothingSent();
    Bus::assertNotDispatched(SelectedProductImageShopifySyncJob::class);
});

it('rejects a selected set with one reason and serves only a small thumbnail', function (): void {
    $product = pageQueueProduct($this->import, 851, ['title' => 'Thumbnail Bracelet', 'handle' => 'thumbnail-bracelet']);
    pageQueueOriginal($product, $this->editor);
    $bytes = pageQueueJpeg(400, 600);
    pageQueueSubmit($product, 'lifestyle', 'insert', 'thumb-one', null, $bytes)->assertCreated();
    $other = pageQueueProduct($this->import, 852, ['title' => 'Second Thumb', 'handle' => 'second-thumb']);
    pageQueueOriginal($other, $this->editor);
    pageQueueSubmit($other, 'lifestyle', 'insert', 'thumb-two')->assertCreated();

    $first = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'thumb-one')->firstOrFail();
    $second = ExternalAgentLifestyleSubmission::query()->where('idempotency_key', 'thumb-two')->firstOrFail();
    $disk = $first->imageAsset->storage_disk ?: 'public';
    $path = $first->imageAsset->storage_path;
    $storedHash = hash_file('sha256', Storage::disk($disk)->path($path));

    Livewire::test(ApiImageSubmissions::class)->loadTable()
        ->callTableBulkAction('rejectSelected', [$first, $second], ['rejection_reason' => 'Wrong crop']);

    expect($first->fresh()->status)->toBe('rejected')
        ->and($second->fresh()->status)->toBe('rejected')
        ->and($first->fresh()->rejection_reason)->toBe('Wrong crop')
        ->and($second->fresh()->rejection_reason)->toBe('Wrong crop')
        ->and($first->fresh()->approved_by)->toBe($this->editor->id)
        ->and(Image::query()->where('product_id', $product->id)->count())->toBe(1)
        ->and(Image::query()->where('product_id', $other->id)->count())->toBe(1)
        ->and(hash_file('sha256', Storage::disk($disk)->path($path)))->toBe($storedHash)
        ->and(ApiImageSubmissions::getNavigationBadge())->toBeNull();

    $response = $this->get(route('filament.admin.api-image-submissions.thumbnail', $first));
    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('image/jpeg')
        ->and(strlen($response->getContent()))->toBeLessThan(strlen($bytes));
    $thumb = imagecreatefromstring($response->getContent());
    expect($thumb)->not->toBeFalse()
        ->and(max(imagesx($thumb), imagesy($thumb)))->toBe(360)
        ->and(min(imagesx($thumb), imagesy($thumb)))->toBeGreaterThan(96)
        ->and(hash_file('sha256', Storage::disk($disk)->path($path)))->toBe($storedHash);
    imagedestroy($thumb);

    $visitor = User::factory()->create([
        'email' => 'visitor-reviewer@mackscs.com',
        'is_active' => true,
        'force_password_change' => false,
    ]);
    $this->actingAs($visitor);
    $this->get(route('filament.admin.api-image-submissions.thumbnail', $first))->assertForbidden();

    auth()->logout();
    $this->get(route('filament.admin.api-image-submissions.thumbnail', $first))->assertRedirect();
    Http::assertNothingSent();
});

it('does not decode a product photograph that exceeds the memory limit', function (): void {
    $limit = 128 * 1024 * 1024;
    $used = 20 * 1024 * 1024;

    expect(ApiImageSubmissionThumbnailController::decodeFits(2962, 4389, 2992994, $limit, $used))->toBeFalse()
        ->and(ApiImageSubmissionThumbnailController::decodeFits(400, 600, 20000, $limit, $used))->toBeTrue()
        ->and(ApiImageSubmissionThumbnailController::decodeFits(2962, 4389, 2992994, -1, $used))->toBeTrue();
});
