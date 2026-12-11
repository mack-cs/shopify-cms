<?php

namespace App\Services;

use App\Models\ExternalAgentLifestyleSubmission;
use App\Models\Image;
use App\Models\ImageAsset;
use App\Models\Product;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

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
        private readonly AgentImagePlacement $placement,
        private readonly ProductImageFilenameService $filenames,
        private readonly RateLimiter $rates,
    ) {}

    /**
     * Legacy lifestyle route. Position still comes from the draft lifestyle image position.
     *
     * @return array{submission: ExternalAgentLifestyleSubmission, replayed: bool}
     */
    public function submit(Request $request, Product $product, string $agent): array
    {
        return $this->store($request, $product, $agent, false);
    }

    /**
     * Lifestyle and flat lay submissions. The CMS chooses the gallery position.
     *
     * @return array{submission: ExternalAgentLifestyleSubmission, replayed: bool}
     */
    public function submitClassified(Request $request, Product $product, string $agent): array
    {
        return $this->store($request, $product, $agent, true);
    }

    /**
     * @return array{submission: ExternalAgentLifestyleSubmission, replayed: bool}
     */
    private function store(Request $request, Product $product, string $agent, bool $classified): array
    {
        $this->assertSubmissionsEnabled();
        $alt = trim((string) $request->input('alt_text'));
        $key = trim((string) $request->input('idempotency_key'));
        $file = $request->file('image');
        $operation = $classified ? trim((string) $request->input('operation')) : AgentImagePlacement::OPERATION_INSERT;
        $imageType = $classified ? trim((string) $request->input('image_type')) : AgentImagePlacement::TYPE_LIFESTYLE;
        $this->validateRequest($alt, $key, $file);
        $this->validateClassification($classified, $operation, $imageType);
        $position = $this->requestedPosition($request, $classified, $operation);
        $bytes = (string) file_get_contents($file->getRealPath());
        $image = $this->inspectImage($bytes, $file);
        $hash = $classified
            ? hash('sha256', $product->id.'|classified|'.$operation.'|'.$imageType.'|'.($position === null ? '' : 'position:'.$position.'|').$alt.'|'.$image['sha256'])
            : hash('sha256', $product->id.'|'.$alt.'|'.$image['sha256']);
        $placementMode = ExternalAgentLifestyleSubmission::PLACEMENT_DRAFT_LIP;
        if ($classified) {
            $placementMode = $position === null
                ? ExternalAgentLifestyleSubmission::PLACEMENT_CLASSIFIED
                : ExternalAgentLifestyleSubmission::PLACEMENT_POSITION;
        }

        $lock = null;
        $lockHeld = false;
        try {
            $lock = Cache::lock('external-agent-image-submissions:'.$agent, 15);
            $lock->block(5);
            $lockHeld = true;
        } catch (LockTimeoutException) {
            throw new HttpException(429, 'Another image submission for this agent is still being saved. Retry shortly.');
        } catch (\Throwable) {
            $lock = null;
        }
        try {
            return DB::transaction(function () use ($product, $agent, $key, $hash, $alt, $image, $bytes, $file, $classified, $operation, $imageType, $position, $placementMode): array {
                $locked = Product::query()->whereKey($product->id)->lockForUpdate()->first();
                if ($locked instanceof Product) {
                    $product = $locked;
                }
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

                $this->assertWithinLimits($agent);
                $this->assertOperationPermitted($product, $operation, $imageType);
                $placement = $classified
                    ? $this->requireClassifiedPlacement($product, $imageType, $operation, $position)
                    : $this->requirePlacement($product);
                $this->assertNoPendingTarget($product, $placement['target']['id'] ?? null);
                $this->assertNoPendingOfType($product, $imageType);
                $this->assertPhotographIsNew($product, $image['sha256'], $operation, $placement['target'] ?? null);
                if (! $classified) {
                    $this->assertLegacyInsertAllowed($product);
                }

                $originalName = $file->getClientOriginalName();
                $asset = $this->backups->storeManagedUpload(
                    $bytes,
                    $image['extension'],
                    $image['mime'],
                    $originalName !== '' ? $originalName : $imageType.'.'.$image['extension'],
                );
                $target = $placement['target'] ?? null;
                $submission = ExternalAgentLifestyleSubmission::query()->create([
                    'product_id' => $product->id,
                    'agent' => $agent,
                    'idempotency_key' => $key,
                    'content_sha256' => $hash,
                    'alt_text' => $alt,
                    'lifestyle_image_position' => $placement['requested'],
                    'placement_mode' => $placementMode,
                    'operation' => $operation,
                    'image_type' => $imageType,
                    'status' => ExternalAgentLifestyleSubmission::STATUS_PENDING,
                    'image_asset_id' => $asset->id,
                    'target_image_id' => $target['id'] ?? null,
                    'target_photograph_version' => $target['photograph_version'] ?? null,
                    'target_image_asset_id' => $target['image_asset_id'] ?? null,
                    'target_position' => $target['position'] ?? null,
                    'target_role' => is_array($target) && array_key_exists('role', $target) ? $target['role'] : null,
                    'target_ownership' => is_array($target) && array_key_exists('ownership', $target) ? $target['ownership'] : null,
                    'width_px' => $image['width'],
                    'height_px' => $image['height'],
                    'byte_size' => strlen($bytes),
                    'mime_type' => $image['mime'],
                    'sync_status' => 'awaiting_approval',
                ]);
                $this->rates->hit($this->rateKey($agent), 60);

                return ['submission' => $submission, 'replayed' => false];
            });
        } finally {
            if ($lockHeld) {
                $lock?->release();
            }
        }
    }

    public function effectivePosition(Product $product, ExternalAgentLifestyleSubmission $submission): ?int
    {
        if (! in_array($submission->placement_mode, [
            ExternalAgentLifestyleSubmission::PLACEMENT_CLASSIFIED,
            ExternalAgentLifestyleSubmission::PLACEMENT_POSITION,
        ], true)) {
            return $this->sources->effectiveLifestylePosition($product, (int) $submission->lifestyle_image_position);
        }
        $plan = $this->placement->plan(
            $product,
            (string) $submission->image_type,
            (string) ($submission->operation ?: AgentImagePlacement::OPERATION_INSERT),
            $submission->placement_mode === ExternalAgentLifestyleSubmission::PLACEMENT_POSITION
                ? (int) $submission->target_position
                : null,
        );

        return $plan['effective'];
    }

    public function approve(ExternalAgentLifestyleSubmission $submission, int $userId): ExternalAgentLifestyleSubmission
    {
        return DB::transaction(function () use ($submission, $userId): ExternalAgentLifestyleSubmission {
            $submission = ExternalAgentLifestyleSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($submission->status !== ExternalAgentLifestyleSubmission::STATUS_PENDING) {
                return $submission;
            }

            $product = Product::query()->lockForUpdate()->findOrFail($submission->product_id);
            $this->assertOperationPermitted(
                $product,
                (string) ($submission->operation ?: AgentImagePlacement::OPERATION_INSERT),
                (string) ($submission->image_type ?: AgentImagePlacement::TYPE_LIFESTYLE),
                false,
            );
            $image = in_array($submission->placement_mode, [
                ExternalAgentLifestyleSubmission::PLACEMENT_CLASSIFIED,
                ExternalAgentLifestyleSubmission::PLACEMENT_POSITION,
            ], true)
                ? $this->approveClassified($submission, $product, $userId)
                : $this->approveDraftLip($submission, $product, $userId);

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

    private function approveDraftLip(ExternalAgentLifestyleSubmission $submission, Product $product, int $userId): Image
    {
        $placement = $this->requirePlacement($product);
        if ($placement['requested'] !== (int) $submission->lifestyle_image_position) {
            throw ValidationException::withMessages([
                'lifestyle_image_position' => 'The lifestyle image position changed after this submission. Reject it and submit the image again.',
            ]);
        }
        $this->assertLegacyInsertAllowed($product);

        return $this->insertPhotograph($product, $submission, $placement['effective'], AgentImagePlacement::TYPE_LIFESTYLE, $userId);
    }

    private function approveClassified(ExternalAgentLifestyleSubmission $submission, Product $product, int $userId): Image
    {
        $plan = $this->placement->plan(
            $product,
            (string) $submission->image_type,
            (string) $submission->operation,
            $submission->placement_mode === ExternalAgentLifestyleSubmission::PLACEMENT_POSITION
                ? (int) $submission->target_position
                : null,
        );
        if ($plan['blockers'] !== []) {
            throw ValidationException::withMessages($plan['blockers']);
        }
        if ($submission->operation === AgentImagePlacement::OPERATION_REPLACE) {
            return $this->replacePhotograph($product, $submission, $plan['classified'], $userId);
        }
        if (! is_int($plan['effective'])) {
            throw ValidationException::withMessages([
                'gallery_order_unresolved' => 'The gallery order is ambiguous, so this image was not inserted.',
            ]);
        }

        return $this->insertPhotograph($product, $submission, $plan['effective'], (string) $submission->image_type, $userId);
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

    public function reject(ExternalAgentLifestyleSubmission $submission, int $userId, ?string $reason = null): ExternalAgentLifestyleSubmission
    {
        return DB::transaction(function () use ($submission, $userId, $reason): ExternalAgentLifestyleSubmission {
            $submission = ExternalAgentLifestyleSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($submission->status !== ExternalAgentLifestyleSubmission::STATUS_PENDING) {
                return $submission;
            }

            $submission->forceFill([
                'status' => ExternalAgentLifestyleSubmission::STATUS_REJECTED,
                'approved_by' => $userId,
                'approved_at' => now(),
                'sync_status' => 'not_applied',
                'rejection_reason' => $this->cleanRejectionReason($reason),
            ])->save();

            return $submission->fresh();
        });
    }

    private function cleanRejectionReason(?string $reason): ?string
    {
        $reason = trim((string) $reason);

        return $reason === '' ? null : mb_substr($reason, 0, 2000);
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

    private function assignVersionedFilename(Product $product, Image $image, int $minimumVersion = 1): void
    {
        $extension = (string) ($image->imageAsset?->extension ?: pathinfo((string) $image->image_path, PATHINFO_EXTENSION));
        $position = max(1, (int) $image->position);
        $claimed = $this->filenames->claimImportFilename($product, $position, $minimumVersion, $extension);
        Image::withoutEvents(function () use ($image, $claimed): void {
            $image->forceFill([
                'filename_version' => $claimed['version'],
                'approved_filename' => $claimed['filename'],
                'filename_mode' => Image::FILENAME_MODE_MANUAL,
            ])->save();
        });
    }

    private function insertPhotograph(Product $product, ExternalAgentLifestyleSubmission $submission, int $position, string $role, int $userId): Image
    {
        $asset = ImageAsset::query()->findOrFail($submission->image_asset_id);
        $this->shiftFollowingImages($product, $position);
        $image = Image::query()->create([
            'product_id' => $product->id,
            'position' => $position,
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
        $this->designate($image, $role, $userId);
        $this->bumpApproval($product);

        return $image;
    }

    private function replacePhotograph(Product $product, ExternalAgentLifestyleSubmission $submission, ?Image $classified, int $userId): Image
    {
        $image = $classified instanceof Image
            ? Image::query()->lockForUpdate()->find($classified->id)
            : null;
        if (! $image instanceof Image || ! $this->replacementTargetMatches($image, $submission)) {
            throw ValidationException::withMessages([
                'stale_replacement' => 'The image that was going to be replaced has changed, moved, or been removed. Reject this submission and send it again.',
            ]);
        }
        $asset = ImageAsset::query()->findOrFail($submission->image_asset_id);
        $samePhotograph = (int) $image->image_asset_id === (int) $asset->id;
        app(ImagePhotographEvidence::class)->archive($image, 'Agent photograph replacement');
        $this->filenames->reserve($product, $image->approved_filename);
        $this->filenames->reserve($product, $image->last_shopify_synced_filename);
        $minimumVersion = max(1, (int) $image->filename_version) + ($samePhotograph ? 0 : 1);
        Image::withoutEvents(function () use ($image, $asset, $submission, $samePhotograph, $product): void {
            $attributes = [
                'image_asset_id' => $asset->id,
                'image_path' => $asset->storage_path,
                'backup_status' => Image::BACKUP_STATUS_BACKED_UP,
                'backup_completed_at' => now(),
                'backup_error' => null,
                'alt_text' => $submission->alt_text,
                'alt_text_status' => Image::ALT_PENDING_REVIEW,
                'needs_shopify_image_sync' => true,
                'shopify_image_sync_error' => null,
                'local_dirty' => true,
            ];
            if ($product->isStackProduct()) {
                $attributes['ownership'] = ImageOwnership::STACK_OWNED;
            }
            if (! $samePhotograph) {
                $attributes['shopify_id'] = null;
                $attributes['shopify_cdn_url'] = null;
                $attributes['src'] = null;
                $attributes['shopify_identity_unresolved'] = true;
                $attributes['last_shopify_synced_image_asset_id'] = null;
                $attributes['alt_confirmation_media_id'] = null;
                $attributes['alt_confirmation_text'] = null;
                $attributes['shopify_alt_pending'] = false;
                $attributes['shopify_alt_sync_error'] = null;
                $attributes['shopify_alt_text'] = null;
                $attributes['sync_state'] = filled($image->shopify_id)
                    ? Image::SYNC_STATE_LOCAL_UPDATED
                    : Image::SYNC_STATE_LOCAL_NEW;
            }
            $image->forceFill($attributes)->save();
        });
        $image->load('imageAsset');
        if (! $samePhotograph) {
            $this->assignVersionedFilename($product, $image->fresh(), $minimumVersion);
        }
        $this->designate($image->fresh(), (string) $submission->image_type, $userId);
        $this->bumpApproval($product);

        return $image->fresh();
    }

    private function replacementTargetMatches(Image $image, ExternalAgentLifestyleSubmission $submission): bool
    {
        if ((int) $image->product_id !== (int) $submission->product_id) {
            return false;
        }
        if ($image->ownership === ImageOwnership::COMPONENT_INHERITED || $image->source_image_id !== null) {
            return false;
        }
        if (in_array($image->sync_state, [Image::SYNC_STATE_LOCAL_DELETED, Image::SYNC_STATE_REMOTE_DELETED], true) || $image->is_duplicate_hidden) {
            return false;
        }
        $role = $this->evidence->currentDesignation($image)?->role;
        $expectedRole = $submission->target_role !== null
            ? ($submission->target_role === '' ? null : $submission->target_role)
            : $submission->image_type;
        if ($role !== $expectedRole) {
            return false;
        }
        if ($submission->target_ownership !== null) {
            $expectedOwnership = $submission->target_ownership === '' ? null : $submission->target_ownership;
            if (($image->ownership ?: null) !== $expectedOwnership) {
                return false;
            }
        }

        return (int) $image->id === (int) $submission->target_image_id
            && (int) $image->position === (int) $submission->target_position
            && (int) $image->photograph_version === (int) $submission->target_photograph_version
            && (int) ($image->image_asset_id ?? 0) === (int) ($submission->target_image_asset_id ?? 0);
    }

    private function designate(Image $image, string $role, int $userId): void
    {
        $image->load('imageAsset');
        $this->evidence->designate($image, $role, false, $userId, ImageGenerationEvidence::pin($image, $image->imageAsset));
    }

    private function bumpApproval(Product $product): void
    {
        Product::withoutEvents(function () use ($product): void {
            $product->forceFill([
                'approval_version' => ((int) ($product->approval_version ?? 1)) + 1,
            ])->save();
        });
    }

    private function assertSubmissionsEnabled(): void
    {
        if (config('external_agent.submissions_enabled') !== true) {
            throw new HttpException(403, 'Image submissions are disabled.');
        }
    }

    private function assertWithinLimits(string $agent): void
    {
        $perMinute = (int) config('external_agent.submission_rate_per_minute', 120);
        if ($this->rates->tooManyAttempts($this->rateKey($agent), $perMinute)) {
            throw new HttpException(429, 'The image submission rate limit has been reached. Retry shortly.');
        }
        $daily = (int) config('external_agent.submission_daily_limit', 500);
        $used = ExternalAgentLifestyleSubmission::query()
            ->where('agent', $agent)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();
        if ($used >= $daily) {
            throw new HttpException(429, 'The daily image submission limit has been reached.');
        }
    }

    private function rateKey(string $agent): string
    {
        return 'external-agent-image-submissions:'.$agent;
    }

    /**
     * @return array{requested: int, effective: int, target: ?array{id: int, photograph_version: int, image_asset_id: ?int, position: int, role: string, ownership: string}}
     */
    private function requireClassifiedPlacement(Product $product, string $imageType, string $operation, ?int $position = null): array
    {
        $plan = $this->placement->plan($product, $imageType, $operation, $position);
        if ($plan['blockers'] !== []) {
            throw ValidationException::withMessages($plan['blockers']);
        }
        $target = null;
        if ($operation === AgentImagePlacement::OPERATION_REPLACE && $plan['classified'] instanceof Image) {
            $image = $plan['classified'];
            $role = $this->evidence->currentDesignation($image)?->role;
            $target = [
                'id' => (int) $image->id,
                'photograph_version' => (int) $image->photograph_version,
                'image_asset_id' => filled($image->image_asset_id) ? (int) $image->image_asset_id : null,
                'position' => (int) $image->position,
                'role' => $role ?? '',
                'ownership' => trim((string) $image->ownership),
            ];
        }

        return [
            'requested' => (int) $plan['intended'],
            'effective' => (int) $plan['effective'],
            'target' => $target,
        ];
    }

    private function requestedPosition(Request $request, bool $classified, string $operation): ?int
    {
        if (! $classified || ! $request->exists('position') || trim((string) $request->input('position')) === '') {
            return null;
        }
        $raw = trim((string) $request->input('position'));
        if (preg_match('/\A[1-9]\d*\z/', $raw) !== 1) {
            throw ValidationException::withMessages([
                'position' => 'Position must be a positive whole number.',
            ]);
        }
        if ($operation !== AgentImagePlacement::OPERATION_REPLACE) {
            throw ValidationException::withMessages([
                'position' => 'Insert position is chosen by the CMS. Omit position.',
            ]);
        }

        return (int) $raw;
    }

    private function assertOperationPermitted(Product $product, string $operation, string $imageType, bool $asHttp = true): void
    {
        $status = strtolower(trim((string) $product->status));
        $map = config('external_agent.operation_permissions');
        $rules = is_array($map) && isset($map[$status]) && is_array($map[$status]) ? $map[$status] : [];
        $allowed = $this->operationTypes($rules, $operation);
        if ($rules !== [] && in_array($imageType, $allowed, true)) {
            return;
        }
        $message = $rules === []
            ? 'This product status does not accept image submissions.'
            : ($allowed === []
                ? 'This product status does not accept image '.($operation === AgentImagePlacement::OPERATION_INSERT ? 'insertions' : 'replacements').'.'
                : 'This product status does not accept '.$imageType.' '.($operation === AgentImagePlacement::OPERATION_INSERT ? 'insertions' : 'replacements').'.');
        if ($asHttp) {
            throw new HttpException(403, $message);
        }
        throw ValidationException::withMessages(['operation' => $message]);
    }

    /**
     * A list of operations allows every image type. A map allows the listed types for that operation.
     *
     * @param  array<int|string, mixed>  $rules
     * @return list<string>
     */
    private function operationTypes(array $rules, string $operation): array
    {
        if ($rules === []) {
            return [];
        }
        if (array_is_list($rules)) {
            $operations = array_map(static fn (mixed $value): string => strtolower(trim((string) $value)), $rules);

            return in_array($operation, $operations, true)
                ? [AgentImagePlacement::TYPE_LIFESTYLE, AgentImagePlacement::TYPE_FLAT_LAY]
                : [];
        }
        $types = $rules[$operation] ?? [];
        if (! is_array($types)) {
            return [];
        }

        return array_values(array_map(static fn (mixed $value): string => strtolower(trim((string) $value)), $types));
    }

    private function assertNoPendingTarget(Product $product, ?int $imageId): void
    {
        if ($imageId === null || $imageId < 1) {
            return;
        }
        $pending = ExternalAgentLifestyleSubmission::query()
            ->where('product_id', $product->id)
            ->where('status', ExternalAgentLifestyleSubmission::STATUS_PENDING)
            ->where('target_image_id', $imageId)
            ->lockForUpdate()
            ->exists();
        if ($pending) {
            throw new ConflictHttpException('Another submission is already waiting to replace this image.');
        }
    }

    private function assertNoPendingOfType(Product $product, string $imageType): void
    {
        $pending = ExternalAgentLifestyleSubmission::query()
            ->where('product_id', $product->id)
            ->where('status', ExternalAgentLifestyleSubmission::STATUS_PENDING)
            ->where(function ($query) use ($imageType): void {
                $query->where('image_type', $imageType);
                if ($imageType === AgentImagePlacement::TYPE_LIFESTYLE) {
                    $query->orWhereNull('image_type');
                }
            })
            ->lockForUpdate()
            ->exists();
        if ($pending) {
            throw new ConflictHttpException('A '.$imageType.' submission is already waiting for review on this product.');
        }
    }

    /**
     * @param  ?array{id: int, photograph_version: int, image_asset_id: int, position: int}  $target
     */
    private function assertPhotographIsNew(Product $product, string $sha256, string $operation, ?array $target): void
    {
        $assetIds = ImageAsset::query()->where('sha256', $sha256)->pluck('id');
        if ($assetIds->isEmpty()) {
            return;
        }
        $pending = ExternalAgentLifestyleSubmission::query()
            ->where('product_id', $product->id)
            ->where('status', ExternalAgentLifestyleSubmission::STATUS_PENDING)
            ->whereIn('image_asset_id', $assetIds)
            ->exists();
        if ($pending) {
            throw new ConflictHttpException('This photograph is already waiting for review on this product.');
        }
        $gallery = Image::query()->active()
            ->where('product_id', $product->id)
            ->whereIn('image_asset_id', $assetIds)
            ->get();
        if ($gallery->isEmpty()) {
            return;
        }
        $sameTarget = $operation === AgentImagePlacement::OPERATION_REPLACE
            && $target !== null
            && $gallery->count() === 1
            && (int) $gallery->first()->id === (int) $target['id'];
        if ($sameTarget) {
            throw new ConflictHttpException('This photograph is already the image that replacement would change.');
        }
        throw new ConflictHttpException('This photograph is already in the product gallery.');
    }

    private function assertLegacyInsertAllowed(Product $product): void
    {
        $plan = $this->placement->plan($product, AgentImagePlacement::TYPE_LIFESTYLE, AgentImagePlacement::OPERATION_INSERT);
        if (isset($plan['blockers']['classification_exists']) || isset($plan['blockers']['classification_ambiguous'])) {
            throw ValidationException::withMessages([
                'classification_exists' => $plan['blockers']['classification_exists']
                    ?? $plan['blockers']['classification_ambiguous'],
            ]);
        }
    }

    private function validateClassification(bool $classified, string $operation, string $imageType): void
    {
        if (! $classified) {
            return;
        }
        $errors = [];
        if (! in_array($imageType, $this->placement->types(), true)) {
            $errors['image_type'] = 'Image type must be lifestyle or flat_lay.';
        }
        if (! in_array($operation, $this->placement->operations(), true)) {
            $errors['operation'] = 'Operation must be insert or replace.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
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
