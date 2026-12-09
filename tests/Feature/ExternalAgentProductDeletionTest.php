<?php

use App\Jobs\ProcessDeletionRequestJob;
use App\Models\ChangeLog;
use App\Models\DeletionRequest;
use App\Models\DeletionRequestApproval;
use App\Models\ExternalAgentLifestyleSubmission;
use App\Models\Image;
use App\Models\ImageAsset;
use App\Models\Import;
use App\Models\Product;
use App\Models\User;
use App\Services\DeletionRequestWorkflowService;
use App\Services\ExternalAgentLifestyleSubmissionService;
use App\Services\ShopifyDeletionService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $db = DB::connection();
    if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
        throw new RuntimeException('External agent API tests require in-memory SQLite.');
    }
    Storage::fake('public');
    Http::fake([
        '*' => Http::response([
            'data' => [
                'productDelete' => [
                    'deletedProductId' => 'gid://shopify/Product/1',
                    'userErrors' => [],
                ],
            ],
        ]),
    ]);
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $this->import = Import::create([
        'created_by' => User::factory()->create()->id,
        'filename' => 'deletion.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
    ]);
});

it('deletes an approved product when lifestyle submissions and source designations exist', function (): void {
    $pendingAsset = deletionAsset('pending-only');
    $pending = deletionProduct($this->import, 1);
    deletionSubmission($pending, $pendingAsset, 'pending');

    $acceptedAsset = deletionAsset('accepted-only');
    $accepted = deletionProduct($this->import, 2);
    $acceptedImage = deletionImage($accepted, $acceptedAsset);
    deletionSubmission($accepted, $acceptedAsset, 'approved', $acceptedImage->id);
    deletionDesignation($acceptedImage, $acceptedAsset);

    $rejectedAsset = deletionAsset('rejected-only');
    $rejected = deletionProduct($this->import, 3);
    deletionSubmission($rejected, $rejectedAsset, 'rejected');

    $sharedAsset = deletionAsset('shared');
    $sharing = deletionProduct($this->import, 4);
    deletionSubmission($sharing, $sharedAsset, 'pending');
    $other = deletionProduct($this->import, 5);
    $otherImage = deletionImage($other, $sharedAsset);

    $plainAsset = deletionAsset('plain-gallery');
    $plain = deletionProduct($this->import, 6);
    deletionImage($plain, $plainAsset);

    foreach ([$pending, $accepted, $rejected, $sharing, $plain] as $product) {
        deletionJob($product, $this->import->id);
    }

    expect(Product::query()->whereIn('id', [$pending->id, $accepted->id, $rejected->id, $sharing->id, $plain->id])->exists())->toBeFalse()
        ->and(ExternalAgentLifestyleSubmission::query()->count())->toBe(0)
        ->and(Image::query()->whereIn('product_id', [$pending->id, $accepted->id, $rejected->id, $sharing->id, $plain->id])->exists())->toBeFalse()
        ->and(DB::table('image_generation_designations')->where('product_id', $accepted->id)->exists())->toBeFalse()
        ->and(ImageAsset::query()->whereIn('id', [$pendingAsset->id, $acceptedAsset->id, $rejectedAsset->id])->exists())->toBeFalse()
        ->and(Storage::disk('public')->exists($pendingAsset->storage_path))->toBeFalse()
        ->and(Storage::disk('public')->exists($acceptedAsset->storage_path))->toBeFalse()
        ->and(ImageAsset::query()->find($sharedAsset->id))->not->toBeNull()
        ->and(Storage::disk('public')->exists($sharedAsset->storage_path))->toBeTrue()
        ->and($otherImage->fresh()->image_asset_id)->toBe($sharedAsset->id)
        ->and(ImageAsset::query()->find($plainAsset->id))->not->toBeNull()
        ->and(Storage::disk('public')->exists($plainAsset->storage_path))->toBeTrue()
        ->and(DeletionRequest::query()->count())->toBe(5)
        ->and(DeletionRequest::query()->where('status', DeletionRequest::STATUS_COMPLETED)->count())->toBe(5)
        ->and(ChangeLog::query()->where('field', 'deletion_completed')->count())->toBe(5);
});

it('keeps the deletion audit when a failed approved deletion is retried', function (): void {
    $asset = deletionAsset('retry');
    $product = deletionProduct($this->import, 7);
    deletionSubmission($product, $asset, 'pending');
    $requester = User::factory()->create();
    $request = DeletionRequest::create([
        'deletable_type' => Product::class,
        'deletable_id' => $product->id,
        'import_id' => $this->import->id,
        'requested_by' => $requester->id,
        'entity_type' => 'product',
        'entity_title' => $product->title,
        'entity_handle' => $product->handle,
        'shopify_id' => $product->shopify_id,
        'status' => DeletionRequest::STATUS_FAILED,
        'failure_message' => 'SQLSTATE[23000]: Integrity constraint violation: 1451',
    ]);
    ChangeLog::create([
        'import_id' => $this->import->id,
        'product_id' => $product->id,
        'changed_by' => $requester->id,
        'model_type' => Product::class,
        'model_id' => $product->id,
        'field' => 'deletion_failed',
        'new_value' => json_encode(['status' => 'failed']),
    ]);
    Http::fake([
        '*' => Http::response([
            'data' => [
                'productDelete' => [
                    'deletedProductId' => null,
                    'userErrors' => [[
                        'field' => ['id'],
                        'message' => 'Product does not exist',
                    ]],
                ],
            ],
        ]),
    ]);

    (new ProcessDeletionRequestJob($request->id, $requester->id))->handle(
        app(ShopifyDeletionService::class),
        app(ExternalAgentLifestyleSubmissionService::class),
    );
    Http::assertSentCount(1);

    expect(Product::query()->find($product->id))->toBeNull()
        ->and(ExternalAgentLifestyleSubmission::query()->count())->toBe(0)
        ->and($request->fresh()->status)->toBe(DeletionRequest::STATUS_COMPLETED)
        ->and(ChangeLog::query()->where('field', 'deletion_failed')->where('model_id', $product->id)->exists())->toBeTrue()
        ->and(ChangeLog::query()->where('field', 'deletion_completed')->where('model_id', $product->id)->exists())->toBeTrue();
});

it('still requires two deletion approvals before removing the product', function (): void {
    Bus::fake();
    $product = deletionProduct($this->import, 8);
    $asset = deletionAsset('approval');
    deletionSubmission($product, $asset, 'pending');
    $first = User::factory()->create();
    $second = User::factory()->create();
    $workflow = app(DeletionRequestWorkflowService::class);
    $workflow->submit($product, $first->id, 'Remove the test product.');

    expect(fn () => $workflow->approve($product, $first->id))
        ->toThrow(RuntimeException::class);
    expect(Product::query()->find($product->id))->not->toBeNull()
        ->and(ExternalAgentLifestyleSubmission::query()->count())->toBe(1);

    $result = $workflow->approve($product, $second->id);
    expect($result['queued'])->toBeTrue()
        ->and($result['request']->status)->toBe(DeletionRequest::STATUS_PROCESSING)
        ->and(Product::query()->find($product->id))->not->toBeNull();
    Bus::assertDispatched(ProcessDeletionRequestJob::class);

    (new ProcessDeletionRequestJob($result['request']->id, $second->id))->handle(
        app(ShopifyDeletionService::class),
        app(ExternalAgentLifestyleSubmissionService::class),
    );

    expect(Product::query()->find($product->id))->toBeNull()
        ->and(DeletionRequestApproval::query()->count())->toBe(2)
        ->and(ChangeLog::query()->where('field', 'deletion_approved')->count())->toBe(1)
        ->and(ChangeLog::query()->where('field', 'deletion_requested')->count())->toBe(1)
        ->and(ChangeLog::query()->where('field', 'deletion_completed')->count())->toBe(1);
});

function deletionProduct(Import $import, int $number): Product
{
    return Product::withoutEvents(fn () => Product::create([
        'import_id' => $import->id,
        'shopify_id' => "gid://shopify/Product/{$number}",
        'handle' => "deletion-{$number}",
        'status' => 'draft',
        'title' => "Deletion {$number}",
        'approval_version' => 1,
    ]));
}

function deletionAsset(string $name): ImageAsset
{
    $bytes = "lifestyle-file-{$name}";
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

function deletionImage(Product $product, ImageAsset $asset): Image
{
    return Image::withoutEvents(fn () => Image::create([
        'product_id' => $product->id,
        'position' => 1,
        'alt_text' => 'Gallery',
        'image_asset_id' => $asset->id,
        'image_path' => $asset->storage_path,
        'src' => 'https://cdn.shopify.com/deletion.jpg',
    ]));
}

function deletionSubmission(Product $product, ImageAsset $asset, string $status, ?int $imageId = null): void
{
    ExternalAgentLifestyleSubmission::query()->create([
        'product_id' => $product->id,
        'agent' => 'test-agent',
        'idempotency_key' => "deletion-{$product->id}-{$status}",
        'content_sha256' => hash('sha256', $product->id.$status),
        'alt_text' => 'A bracelet worn beside a window.',
        'lifestyle_image_position' => 1,
        'status' => $status,
        'image_asset_id' => $asset->id,
        'image_id' => $imageId,
        'width_px' => 10,
        'height_px' => 10,
        'byte_size' => 12,
        'mime_type' => 'image/jpeg',
        'sync_status' => $status === 'pending' ? 'awaiting_approval' : 'not_sent',
    ]);
}

function deletionDesignation(Image $image, ImageAsset $asset): void
{
    DB::table('image_generation_designations')->insert([
        'image_id' => $image->id,
        'product_id' => $image->product_id,
        'role' => 'lifestyle',
        'selected' => false,
        'evidence' => json_encode([
            'asset_id' => $asset->id,
            'sha256' => $asset->sha256,
            'photograph_version' => 1,
        ]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function deletionJob(Product $product, int $importId): void
{
    $user = User::factory()->create();
    $request = DeletionRequest::create([
        'deletable_type' => Product::class,
        'deletable_id' => $product->id,
        'import_id' => $importId,
        'requested_by' => $user->id,
        'entity_type' => 'product',
        'entity_title' => $product->title,
        'entity_handle' => $product->handle,
        'shopify_id' => null,
        'status' => DeletionRequest::STATUS_PROCESSING,
    ]);
    DeletionRequestApproval::create(['deletion_request_id' => $request->id, 'user_id' => $user->id]);
    DeletionRequestApproval::create([
        'deletion_request_id' => $request->id,
        'user_id' => User::factory()->create()->id,
    ]);

    (new ProcessDeletionRequestJob($request->id, $user->id))->handle(
        app(ShopifyDeletionService::class),
        app(ExternalAgentLifestyleSubmissionService::class),
    );
}
