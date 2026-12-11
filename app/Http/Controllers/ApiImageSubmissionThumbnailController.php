<?php

namespace App\Http\Controllers;

use App\Filament\Resources\ProductResource;
use App\Models\ExternalAgentLifestyleSubmission;
use App\Models\Image;
use App\Models\ImageAsset;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

final class ApiImageSubmissionThumbnailController extends Controller
{
    private const EDGE = 360;

    public function __invoke(Request $request, ExternalAgentLifestyleSubmission $submission): Response
    {
        abort_unless(ProductResource::canEdit(null), 403);

        $current = $request->query('view') === 'current';
        $submission->loadMissing('imageAsset');
        $bytes = $current
            ? $this->currentBytes($submission)
            : $this->assetBytes($submission->imageAsset);
        abort_unless(is_string($bytes) && $bytes !== '', 404);

        $jpeg = $this->thumbnail($bytes);
        if (is_string($jpeg) && $jpeg !== '') {
            return response($jpeg, 200, [
                'Content-Type' => 'image/jpeg',
                'Cache-Control' => 'private, max-age=3600',
            ]);
        }

        return response($bytes, 200, [
            'Content-Type' => $this->browserType($bytes, $current ? null : $submission->imageAsset?->mime_type),
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    private function currentBytes(ExternalAgentLifestyleSubmission $submission): ?string
    {
        if ($submission->operation !== ExternalAgentLifestyleSubmission::OPERATION_REPLACE || ! $submission->target_image_id) {
            return null;
        }

        $image = $submission->targetImage()->with('imageAsset')->first();
        if (! $image instanceof Image) {
            return null;
        }

        $bytes = $this->assetBytes($image->imageAsset);
        if (is_string($bytes) && $bytes !== '') {
            return $bytes;
        }

        $path = trim((string) $image->image_path);
        if ($path === '' || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        $stored = Storage::disk('public')->get($path);

        return is_string($stored) && $stored !== '' ? $stored : null;
    }

    private function assetBytes(?ImageAsset $asset): ?string
    {
        if (! $asset instanceof ImageAsset || ! $asset->isAvailable()) {
            return null;
        }

        $diskName = $asset->storage_disk ?: 'public';
        $stored = Storage::disk($diskName)->get($asset->storage_path);

        return is_string($stored) && $stored !== '' ? $stored : null;
    }

    private function thumbnail(?string $bytes): ?string
    {
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $info = @getimagesizefromstring($bytes);
        $width = is_array($info) ? (int) ($info[0] ?? 0) : 0;
        $height = is_array($info) ? (int) ($info[1] ?? 0) : 0;
        if ($width < 1 || $height < 1 || ! $this->fitsInMemory($width, $height, strlen($bytes))) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $longest = max($width, $height);
        if ($width < 1 || $height < 1 || $longest < 1) {
            imagedestroy($image);

            return null;
        }

        $scale = min(1, self::EDGE / $longest);
        $thumbWidth = max(1, (int) round($width * $scale));
        $thumbHeight = max(1, (int) round($height * $scale));
        $thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);
        if ($thumb === false) {
            imagedestroy($image);

            return null;
        }

        imagecopyresampled($thumb, $image, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $width, $height);
        ob_start();
        imagejpeg($thumb, null, 75);
        $jpeg = ob_get_clean();
        imagedestroy($image);
        imagedestroy($thumb);

        return is_string($jpeg) && $jpeg !== '' ? $jpeg : null;
    }

    /**
     * GD decodes the whole photograph before it can scale it. A 3000×4400
     * product photo needs more than the usual 128MB limit, and the fatal
     * error reaches the browser as a broken image. Skip that decode when
     * the estimate does not fit, and let the caller send the original file.
     */
    private function fitsInMemory(int $width, int $height, int $fileBytes): bool
    {
        return self::decodeFits($width, $height, $fileBytes, $this->memoryLimitBytes(), memory_get_usage(true));
    }

    public static function decodeFits(int $width, int $height, int $fileBytes, int $limitBytes, int $usedBytes): bool
    {
        if ($width < 1 || $height < 1 || $limitBytes < 0) {
            return $limitBytes < 0 && $width > 0 && $height > 0;
        }

        $needed = ($width * $height * 8) + $fileBytes + (32 * 1024 * 1024);

        return ($limitBytes - $usedBytes) > $needed;
    }

    private function memoryLimitBytes(): int
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return -1;
        }

        $unit = strtolower(substr($limit, -1));
        $number = (int) $limit;
        $multiplier = match ($unit) {
            'g' => 1024 * 1024 * 1024,
            'm' => 1024 * 1024,
            'k' => 1024,
            default => 1,
        };

        return $number * $multiplier;
    }

    private function browserType(string $bytes, ?string $fallback): string
    {
        $info = @getimagesizefromstring($bytes);
        $detected = is_array($info) ? (string) ($info['mime'] ?? '') : '';
        $candidate = $detected !== '' ? $detected : trim((string) $fallback);

        return in_array($candidate, ['image/jpeg', 'image/png'], true)
            ? $candidate
            : 'application/octet-stream';
    }
}
