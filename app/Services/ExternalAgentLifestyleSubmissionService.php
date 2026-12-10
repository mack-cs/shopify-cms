<?php

namespace App\Services;

use App\Models\ExternalAgentLifestyleSubmission;
use App\Models\Image;
use App\Models\ImageAsset;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ExternalAgentLifestyleSubmissionService
{
    /**
     * Blockers that describe missing source photographs. A lifestyle submission
     * is the new photograph, so those do not prevent accepting the file.
     *
     * @var list<string>
     */
    private const SOURCE_BLOCKERS = [
        'original_image_missing',
        'component_image_missing',
        'source_image_unavailable',
    ];

    public function __construct(
        private readonly ExternalAgentLifestyleSources $sources,
        private readonly ProductImageBackupService $backups,
        private readonly ImageGenerationEvidence $evidence,
    ) {}

    /**
     * @return array{submission: ExternalAgentLifestyleSubmission, replayed: bool}
     */
    public function submit(Request $request, Product $product, string $agent): array
    {
        $alt = trim((string) $request->input('alt_text'));
        $key = trim((string) $request->input('idempotency_key'));
        $file = $request->file('image');
        $this->validateRequest($alt, $key, $file);
        $bytes = (string) file_get_contents($file->getRealPath());
        $image = $this->inspectImage($bytes, $file);
        $hash = hash('sha256', $product->id.'|'.$alt.'|'.$image['sha256']);
        $placement = $this->requirePlacement($product);

        return DB::transaction(function () use ($product, $agent, $key, $hash, $alt, $image, $bytes, $file, $placement): array {
            $existing = ExternalAgentLifestyleSubmission::query()
                ->where('agent', $agent)
                ->where('idempotency_key', $key)
                ->lockForUpdate()
                ->first();
            if ($existing instanceof ExternalAgentLifestyleSubmission) {
                if (! hash_equals($existing->content_sha256, $hash) || (int) $existing->product_id !== (int) $product->id) {
                    throw new ConflictHttpException('This idempotency key was already used with different content.');
                }

                return ['submission' => $existing, 'replayed' => true];
            }

            $originalName = $file->getClientOriginalName();
            $asset = $this->backups->storeManagedUpload(
                $bytes,
                $image['extension'],
                $image['mime'],
                $originalName !== '' ? $originalName : 'lifestyle.'.$image['extension'],
            );
            $submission = ExternalAgentLifestyleSubmission::query()->create([
                'product_id' => $product->id,
                'agent' => $agent,
                'idempotency_key' => $key,
                'content_sha256' => $hash,
                'alt_text' => $alt,
                'lifestyle_image_position' => $placement['requested'],
                'status' => ExternalAgentLifestyleSubmission::STATUS_PENDING,
                'image_asset_id' => $asset->id,
                'width_px' => $image['width'],
                'height_px' => $image['height'],
                'byte_size' => strlen($bytes),
                'mime_type' => $image['mime'],
                'sync_status' => 'awaiting_approval',
            ]);

            return ['submission' => $submission, 'replayed' => false];
        });
    }

    public function approve(ExternalAgentLifestyleSubmission $submission, int $userId): ExternalAgentLifestyleSubmission
    {
        return DB::transaction(function () use ($submission, $userId): ExternalAgentLifestyleSubmission {
            $submission = ExternalAgentLifestyleSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($submission->status !== ExternalAgentLifestyleSubmission::STATUS_PENDING) {
                return $submission;
            }

            $product = Product::query()->lockForUpdate()->findOrFail($submission->product_id);
            $placement = $this->requirePlacement($product);
            if ($placement['requested'] !== (int) $submission->lifestyle_image_position) {
                throw ValidationException::withMessages([
                    'lifestyle_image_position' => 'The lifestyle image position changed after this submission. Reject it and submit the image again.',
                ]);
            }

            $asset = ImageAsset::query()->findOrFail($submission->image_asset_id);
            $this->shiftFollowingImages($product, $placement['effective']);
            $image = Image::query()->create([
                'product_id' => $product->id,
                'position' => $placement['effective'],
                'alt_text' => $submission->alt_text,
                'alt_text_status' => Image::ALT_PENDING_REVIEW,
                'image_asset_id' => $asset->id,
                'image_path' => $asset->storage_path,
                'backup_status' => Image::BACKUP_STATUS_BACKED_UP,
                'backup_completed_at' => now(),
                'ownership' => $product->isStackProduct() ? ImageOwnership::STACK_OWNED : null,
                'source_image_id' => null,
                'photograph_version' => 1,
                'alt_text_version' => 1,
                'shopify_alt_pending' => false,
            ]);
            $image->load('imageAsset');
            $this->assignVersionedFilename($product, $image);
            $this->evidence->designate(
                $image,
                'lifestyle',
                false,
                $userId,
                ImageGenerationEvidence::pin($image, $image->imageAsset),
            );

            Product::withoutEvents(function () use ($product): void {
                $product->forceFill([
                    'approval_version' => ((int) ($product->approval_version ?? 1)) + 1,
                ])->save();
            });

            $submission->forceFill([
                'status' => ExternalAgentLifestyleSubmission::STATUS_APPROVED,
                'image_id' => $image->id,
                'approved_by' => $userId,
                'approved_at' => now(),
                'sync_status' => 'not_sent',
            ])->save();

            return $submission->fresh();
        });
    }

    /**
     * Remove submission rows that would block product deletion. Returns the
     * managed asset ids that belonged to those submissions.
     *
     * @return list<int>
     */
    public function releaseForProductDeletion(Product $product): array
    {
        $this->preserveSharedManagedFiles($product);
        $assetIds = ExternalAgentLifestyleSubmission::query()
            ->where('product_id', $product->id)
            ->whereNotNull('image_asset_id')
            ->pluck('image_asset_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        ExternalAgentLifestyleSubmission::query()->where('product_id', $product->id)->delete();

        return $assetIds;
    }

    /**
     * @param  list<int>  $assetIds
     */
    public function deleteUnreferencedAssets(array $assetIds): void
    {
        foreach (array_unique($assetIds) as $assetId) {
            if ($this->assetIsReferenced($assetId)) {
                continue;
            }
            $asset = ImageAsset::query()->find($assetId);
            if (! $asset instanceof ImageAsset) {
                continue;
            }
            try {
                $disk = trim((string) $asset->storage_disk) !== '' ? $asset->storage_disk : 'public';
                Storage::disk($disk)->delete($asset->storage_path);
                $asset->delete();
            } catch (\Throwable $exception) {
                Log::warning('Unreferenced lifestyle submission file could not be removed.', [
                    'image_asset_id' => $assetId,
                    'message' => $exception->getMessage(),
                ]);
            }
        }
    }

    public function reject(ExternalAgentLifestyleSubmission $submission, int $userId): ExternalAgentLifestyleSubmission
    {
        return DB::transaction(function () use ($submission, $userId): ExternalAgentLifestyleSubmission {
            $submission = ExternalAgentLifestyleSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($submission->status !== ExternalAgentLifestyleSubmission::STATUS_PENDING) {
                return $submission;
            }

            $submission->forceFill([
                'status' => ExternalAgentLifestyleSubmission::STATUS_REJECTED,
                'approved_by' => $userId,
                'approved_at' => now(),
                'sync_status' => 'not_applied',
            ])->save();

            return $submission->fresh();
        });
    }

    private function preserveSharedManagedFiles(Product $product): void
    {
        $paths = Image::query()
            ->where('product_id', $product->id)
            ->whereNotNull('image_path')
            ->pluck('image_path');
        foreach ($paths as $path) {
            $asset = ImageAsset::query()->where('storage_path', $path)->first();
            if (! $asset instanceof ImageAsset || ! $this->assetIsReferencedByAnotherProduct($asset, $product)) {
                continue;
            }
            DB::table('images')
                ->where('product_id', $product->id)
                ->where('image_path', $path)
                ->update(['image_path' => null]);
        }
    }

    private function assetIsReferencedByAnotherProduct(ImageAsset $asset, Product $product): bool
    {
        $usedByImage = Image::query()
            ->where('product_id', '!=', $product->id)
            ->where(function ($query) use ($asset): void {
                $query->where('image_asset_id', $asset->id)
                    ->orWhere('last_shopify_synced_image_asset_id', $asset->id)
                    ->orWhere('image_path', $asset->storage_path);
            })
            ->exists();
        if ($usedByImage) {
            return true;
        }

        return ExternalAgentLifestyleSubmission::query()
            ->where('product_id', '!=', $product->id)
            ->where('image_asset_id', $asset->id)
            ->exists();
    }

    private function assetIsReferenced(int $assetId): bool
    {
        if (ExternalAgentLifestyleSubmission::query()->where('image_asset_id', $assetId)->exists()) {
            return true;
        }

        return Image::query()->where(function ($query) use ($assetId): void {
            $query->where('image_asset_id', $assetId)
                ->orWhere('last_shopify_synced_image_asset_id', $assetId);
        })->exists();
    }

    private function validateRequest(string $alt, string $key, mixed $file): void
    {
        $errors = [];
        $maxAlt = (int) config('external_agent.lifestyle_acceptance.requirements.alt_text.max_characters', 125);
        if ($key === '' || strlen($key) > 255 || preg_match('/[\x00-\x1F]/', $key) === 1) {
            $errors['idempotency_key'] = 'Provide an idempotency key of up to 255 characters.';
        }
        if ($alt === '') {
            $errors['alt_text'] = 'Alt text is required.';
        } elseif (mb_strlen($alt) > $maxAlt || preg_match('/[<>\r\n\x00-\x1F]/u', $alt) === 1) {
            $errors['alt_text'] = "Alt text must be plain text of no more than {$maxAlt} characters.";
        }
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            $errors['image'] = 'An image file is required.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return array{sha256: string, mime: string, extension: string, width: int, height: int}
     */
    private function inspectImage(string $bytes, UploadedFile $file): array
    {
        $requirements = (array) config('external_agent.lifestyle_acceptance.requirements');
        $maxBytes = (int) ($requirements['max_bytes'] ?? 10000000);
        if ($bytes === '' || strlen($bytes) > $maxBytes) {
            throw ValidationException::withMessages([
                'image' => 'The image must be a JPEG or PNG no larger than '.$maxBytes.' bytes.',
            ]);
        }

        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
        $allowed = array_values((array) ($requirements['mime_types'] ?? ['image/jpeg', 'image/png']));
        $types = [
            'image/jpeg' => IMAGETYPE_JPEG,
            'image/png' => IMAGETYPE_PNG,
        ];
        $expectedType = $types[$mime] ?? null;
        if ($info === false || ! in_array($mime, $allowed, true) || $expectedType === null || ($info[2] ?? null) !== $expectedType) {
            throw ValidationException::withMessages([
                'image' => 'The file content must be JPEG or PNG ('.implode(', ', $allowed).'). The file extension is not used.',
            ]);
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        $maxWidth = (int) ($requirements['max_width_px'] ?? 5000);
        $maxHeight = (int) ($requirements['max_height_px'] ?? 5000);
        $maxPixels = (int) ($requirements['max_pixels'] ?? 25000000);
        $dimensionError = $this->dimensionError($width, $height, $maxWidth, $maxHeight, $maxPixels);
        if ($dimensionError !== null) {
            throw ValidationException::withMessages([
                'image' => $dimensionError,
            ]);
        }

        return [
            'sha256' => hash('sha256', $bytes),
            'mime' => $mime,
            'extension' => $expectedType === IMAGETYPE_PNG ? 'png' : 'jpg',
            'width' => $width,
            'height' => $height,
        ];
    }

    private function dimensionError(int $width, int $height, int $maxWidth, int $maxHeight, int $maxPixels): ?string
    {
        $pixels = $width * $height;
        $problems = [];
        if ($width < 1 || $height < 1) {
            $problems[] = 'width and height must each be at least 1 px';
        }
        if ($width > $maxWidth) {
            $problems[] = "width {$width} px exceeds the maximum of {$maxWidth} px";
        }
        if ($height > $maxHeight) {
            $problems[] = "height {$height} px exceeds the maximum of {$maxHeight} px";
        }
        if ($pixels > $maxPixels) {
            $problems[] = number_format($pixels).' pixels exceeds the maximum of '.number_format($maxPixels).' pixels';
        }
        if ($problems === []) {
            return null;
        }

        $message = "The image is {$width} × {$height} pixels (".number_format($pixels).' pixels). '
            .implode('; ', $problems)
            .'. Permitted maximums are '.number_format($maxWidth).' px width, '.number_format($maxHeight).' px height, and '.number_format($maxPixels).' pixels.';
        if ($width > $maxWidth || $height > $maxHeight) {
            $message .= " Images exceeding {$maxWidth} pixels in width or {$maxHeight} pixels in height must be proportionally resized before submission.";
        }

        return $message;
    }

    /**
     * @return array{requested: int, effective: int}
     */
    private function requirePlacement(Product $product): array
    {
        $evaluation = $this->sources->evaluate($product);
        $rawPosition = $evaluation['lifestyle_image_position'] ?? null;
        $requested = is_numeric($rawPosition) ? (int) $rawPosition : null;
        $effective = $evaluation['effective_lifestyle_image_position'] ?? null;
        $blockers = [];
        foreach ($evaluation['blockers'] as $blocker) {
            $code = (string) ($blocker['code'] ?? '');
            if ($code === '' || in_array($code, self::SOURCE_BLOCKERS, true) || isset($blockers[$code])) {
                continue;
            }
            $blockers[$code] = (string) ($blocker['message'] ?? 'This product is not ready for a lifestyle image.');
        }
        if (is_int($effective) && $effective >= 1 && $requested !== null && $requested >= 1 && $blockers === []) {
            return ['requested' => $requested, 'effective' => $effective];
        }
        if ($blockers === []) {
            $blockers['lip_not_specified'] = 'No lifestyle image position is specified.';
        }

        throw ValidationException::withMessages($blockers);
    }

    private function assignVersionedFilename(Product $product, Image $image): void
    {
        $filenames = app(ProductImageFilenameService::class);
        $extension = (string) ($image->imageAsset?->extension ?: pathinfo((string) $image->image_path, PATHINFO_EXTENSION));
        $position = max(1, (int) $image->position);
        $version = $filenames->nextAvailableImportVersion($product, $position, 1);
        Image::withoutEvents(function () use ($image, $filenames, $product, $position, $version, $extension): void {
            $image->forceFill([
                'filename_version' => $version,
                'approved_filename' => $filenames->generateApprovedImportFilename($product, $position, $version, $extension),
                'filename_mode' => Image::FILENAME_MODE_MANUAL,
            ])->save();
        });
    }

    private function shiftFollowingImages(Product $product, int $position): void
    {
        DB::table('images')
            ->where('product_id', $product->id)
            ->where('position', '>=', $position)
            ->where(function ($query): void {
                $query->whereNull('sync_state')
                    ->orWhereNotIn('sync_state', [
                        Image::SYNC_STATE_LOCAL_DELETED,
                        Image::SYNC_STATE_REMOTE_DELETED,
                    ]);
            })
            ->update([
                'position' => DB::raw('position + 1'),
                'needs_shopify_image_sync' => true,
                'updated_at' => now(),
            ]);
    }
};
