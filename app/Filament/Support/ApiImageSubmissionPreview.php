<?php

namespace App\Filament\Support;

use App\Filament\Resources\ProductResource;
use App\Models\ExternalAgentLifestyleSubmission;
use App\Models\Image;
use App\Models\ImageAsset;
use App\Models\Product;
use App\Models\Variant;
use App\Services\ExternalAgentLifestyleSubmissionService;
use Illuminate\Support\Facades\Storage;

final class ApiImageSubmissionPreview
{
    /**
     * Shared with the product API Update modal. Optional review-page fields are omitted
     * unless forReviewPage() adds them, so an empty value does not change that modal.
     *
     * @return array<string, mixed>
     */
    public static function payload(ExternalAgentLifestyleSubmission $submission, ?Product $product = null): array
    {
        $product ??= $submission->product;
        $submission->loadMissing('imageAsset');
        $effective = $product instanceof Product
            ? app(ExternalAgentLifestyleSubmissionService::class)->effectivePosition($product, $submission)
            : null;

        return [
            'id' => $submission->id,
            'imageUrl' => self::assetPreviewUrl($submission->imageAsset),
            'currentImageUrl' => self::currentImageUrl($submission),
            'agent' => $submission->agent,
            'submittedAt' => (string) $submission->created_at,
            'requestedPosition' => (int) $submission->lifestyle_image_position,
            'insertionPosition' => $effective === null
                ? 'Not available until the gallery order is resolved.'
                : (string) $effective,
            'altText' => $submission->alt_text,
            'imageType' => $submission->image_type ?: 'lifestyle',
            'operation' => $submission->operation ?: ExternalAgentLifestyleSubmission::OPERATION_INSERT,
            'productStatus' => $product instanceof Product ? (string) $product->status : '',
            'targetPosition' => $submission->operation === ExternalAgentLifestyleSubmission::OPERATION_REPLACE
                ? $submission->target_position
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function forReviewPage(ExternalAgentLifestyleSubmission $submission): array
    {
        $submission->loadMissing(['product.variants', 'imageAsset', 'approver']);
        $product = $submission->product;
        $payload = self::payload($submission, $product instanceof Product ? $product : null);
        $payload['productName'] = $product?->title;
        $payload['sku'] = self::sku($product);
        $payload['productType'] = $product instanceof Product
            ? ($product->isStackProduct() ? 'Stack' : 'Individual')
            : null;
        $payload['productUrl'] = $product instanceof Product
            ? ProductResource::getUrl('edit', ['record' => $product])
            : null;
        $payload['reviewStatus'] = match ($submission->status) {
            ExternalAgentLifestyleSubmission::STATUS_APPROVED => 'Accepted',
            ExternalAgentLifestyleSubmission::STATUS_REJECTED => 'Rejected',
            default => 'Pending',
        };
        $payload['reviewer'] = $submission->approver?->name;
        $payload['reviewedAt'] = $submission->approved_at?->timezone(config('app.timezone'))->format('M j, Y H:i');
        $payload['rejectionReason'] = $submission->rejection_reason;

        return $payload;
    }

    public static function sku(?Product $product): string
    {
        if (! $product instanceof Product) {
            return '—';
        }

        $variants = $product->relationLoaded('variants')
            ? $product->variants
            : $product->variants()->orderBy('position')->orderBy('id')->get();
        $variant = $variants
            ->sort(fn (Variant $left, Variant $right): int => [(int) $left->position, (int) $left->id] <=> [(int) $right->position, (int) $right->id])
            ->first();
        $sku = trim((string) ($variant?->sku ?? ''));

        return $sku !== '' ? $sku : '—';
    }

    public static function assetPreviewUrl(?ImageAsset $asset): ?string
    {
        if (! $asset instanceof ImageAsset || ! $asset->isAvailable()) {
            return null;
        }

        try {
            $diskName = $asset->storage_disk ?: 'public';
            $disk = Storage::disk($diskName);

            return $diskName === 's3'
                ? $disk->temporaryUrl($asset->storage_path, now()->addMinutes(15))
                : $disk->url($asset->storage_path);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Listing fields only. Full-resolution URLs stay out of this payload so the
     * queue can render thumbnails without requesting the original files.
     *
     * @return array<string, mixed>
     */
    public static function listing(ExternalAgentLifestyleSubmission $submission): array
    {
        $submission->loadMissing(['product.variants', 'imageAsset', 'approver', 'targetImage.imageAsset']);
        $product = $submission->product instanceof Product ? $submission->product : null;
        $replace = $submission->operation === ExternalAgentLifestyleSubmission::OPERATION_REPLACE;
        $effective = $product instanceof Product
            ? app(ExternalAgentLifestyleSubmissionService::class)->effectivePosition($product, $submission)
            : null;
        $requested = $replace && $submission->target_position
            ? (int) $submission->target_position
            : (int) $submission->lifestyle_image_position;
        $pending = $submission->status === ExternalAgentLifestyleSubmission::STATUS_PENDING;

        return [
            'id' => $submission->id,
            'pending' => $pending,
            'replace' => $replace,
            'thumbUrl' => $submission->imageAsset?->isAvailable()
                ? route('filament.admin.api-image-submissions.thumbnail', $submission)
                : null,
            'currentThumbUrl' => $replace && self::currentImageIsLocal($submission)
                ? route('filament.admin.api-image-submissions.thumbnail', ['submission' => $submission, 'view' => 'current'])
                : null,
            'productName' => $product?->title ?: 'Product unavailable',
            'sku' => self::sku($product),
            'productType' => $product instanceof Product ? ($product->isStackProduct() ? 'Stack' : 'Individual') : '—',
            'productStatus' => $product instanceof Product && filled($product->status) ? ucfirst((string) $product->status) : '—',
            'productUrl' => $product instanceof Product ? ProductResource::getUrl('edit', ['record' => $product]) : null,
            'imageType' => self::imageTypeLabel($submission->image_type),
            'operation' => $replace ? 'Replace' : 'Insert',
            'position' => $effective === null ? (string) $requested : $requested.' → '.$effective,
            'altText' => (string) $submission->alt_text,
            'agent' => (string) $submission->agent,
            'submittedAt' => $submission->created_at?->timezone(config('app.timezone'))->format('M j, Y H:i') ?? '',
            'status' => match ($submission->status) {
                ExternalAgentLifestyleSubmission::STATUS_APPROVED => 'Accepted',
                ExternalAgentLifestyleSubmission::STATUS_REJECTED => 'Rejected',
                default => 'Pending',
            },
            'reviewer' => $submission->approver?->name,
            'reviewedAt' => $submission->approved_at?->timezone(config('app.timezone'))->format('M j, Y H:i'),
            'rejectionReason' => $submission->rejection_reason,
        ];
    }

    public static function fullImageUrl(ExternalAgentLifestyleSubmission $submission, string $subject): ?string
    {
        if ($subject === 'current') {
            return self::currentImageUrl($submission);
        }

        $submission->loadMissing('imageAsset');

        return self::assetPreviewUrl($submission->imageAsset);
    }

    private static function imageTypeLabel(?string $type): string
    {
        return match ($type) {
            'flat_lay' => 'Flat lay',
            'lifestyle' => 'Lifestyle',
            default => $type ? ucfirst(str_replace('_', ' ', $type)) : '—',
        };
    }

    private static function currentImageIsLocal(ExternalAgentLifestyleSubmission $submission): bool
    {
        $current = $submission->relationLoaded('targetImage')
            ? $submission->targetImage
            : null;
        if (! $current instanceof Image && $submission->target_image_id) {
            $current = Image::query()->with('imageAsset')->find($submission->target_image_id);
        }
        if (! $current instanceof Image) {
            return false;
        }
        if ($current->imageAsset?->isAvailable()) {
            return true;
        }

        $path = trim((string) $current->image_path);

        return $path !== '' && Storage::disk('public')->exists($path);
    }

    private static function currentImageUrl(ExternalAgentLifestyleSubmission $submission): ?string
    {
        if ($submission->operation !== ExternalAgentLifestyleSubmission::OPERATION_REPLACE || ! $submission->target_image_id) {
            return null;
        }

        $current = Image::query()->with('imageAsset')->find($submission->target_image_id);
        if (! $current instanceof Image) {
            return null;
        }

        return $current->backupPublicUrl() ?: self::normalizeImageUrl($current->src);
    }

    private static function normalizeImageUrl(?string $src): ?string
    {
        if ($src === null) {
            return null;
        }

        $trimmed = trim($src);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, '//')) {
            return 'https:'.$trimmed;
        }

        return $trimmed;
    }
}
