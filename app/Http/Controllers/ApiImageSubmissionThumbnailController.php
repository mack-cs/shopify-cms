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

        $bytes = $request->query('view') === 'current'
            ? $this->currentBytes($submission)
            : $this->assetBytes($submission->imageAsset);
        $jpeg = $this->thumbnail($bytes);
        abort_unless(is_string($jpeg) && $jpeg !== '', 404);

        return response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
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
        $image = is_string($bytes) && $bytes !== '' ? @imagecreatefromstring($bytes) : false;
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
}
