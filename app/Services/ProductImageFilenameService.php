<?php

namespace App\Services;

use App\Models\Image;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProductImageFilenameService
{
    public function generateForImage(Image $image, ?string $title = null, ?int $position = null): string
    {
        $base = Str::slug(trim((string) ($title ?? $image->product?->title ?? '')));
        if ($base === '') {
            $base = 'product-image';
        }

        $index = max(1, (int) ($position ?? $image->position ?? 1));
        $extension = $this->resolveExtension($image);

        return sprintf('%s-%02d.%s', $base, $index, $extension);
    }

    public function generateForProductHandle(Image $image, Product $product, ?int $position = null): string
    {
        $base = Str::slug(trim((string) $product->handle));
        if ($base === '') {
            $base = Str::slug(trim((string) $product->title));
        }
        if ($base === '') {
            $base = 'product-image';
        }

        $index = max(1, (int) ($position ?? $image->position ?? 1));
        $extension = $this->resolveExtension($image);

        return sprintf('%s-%d.%s', $base, $index, $extension);
    }

    public function generateApprovedImportFilename(Product $product, int $position, int $filenameVersion, string $extension): string
    {
        $base = Str::slug(trim((string) $product->handle));
        if ($base === '') {
            $base = Str::slug(trim((string) $product->title));
        }
        if ($base === '') {
            $base = 'product-image';
        }

        $extension = strtolower(preg_replace('/[^a-z0-9]+/', '', strtolower($extension)) ?? '');
        if ($extension === '') {
            $extension = 'jpg';
        }

        return sprintf('%s-%d-v%d.%s', $base, max(1, $position), max(1, $filenameVersion), $extension);
    }

    public function nextAvailableImportVersion(Product $product, int $position, int $minimum): int
    {
        $sample = $this->generateApprovedImportFilename($product, $position, 1, 'jpg');
        $prefix = substr($sample, 0, -strlen('1.jpg'));
        $pattern = '/^'.preg_quote($prefix, '/').'(\d+)\.[a-z0-9]+$/i';
        $version = $minimum;
        $filenames = $product->allImages()->get(['approved_filename', 'last_shopify_synced_filename'])
            ->flatMap(fn (Image $image): array => [$image->approved_filename, $image->last_shopify_synced_filename])
            ->merge(DB::table('product_image_filename_reservations')->where('product_id', $product->id)->pluck('filename'));
        foreach ($filenames as $filename) {
            if (preg_match($pattern, (string) $filename, $matches)) {
                $version = max($version, (int) $matches[1] + 1);
            }
        }

        return $version;
    }

    /**
     * Remember a filename that was published or assigned so a later image cannot reuse it.
     */
    public function reserve(Product $product, mixed $filename): void
    {
        $name = trim((string) $filename);
        if ($name === '' || (int) $product->id < 1) {
            return;
        }
        $now = now();
        DB::table('product_image_filename_reservations')->insertOrIgnore([
            'product_id' => $product->id,
            'filename' => $name,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @return array{version: int, filename: string}
     */
    public function claimImportFilename(Product $product, int $position, int $minimum, string $extension): array
    {
        $version = max(1, $minimum);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $version = $this->nextAvailableImportVersion($product, $position, $version);
            $filename = $this->generateApprovedImportFilename($product, $position, $version, $extension);
            $inserted = DB::table('product_image_filename_reservations')->insertOrIgnore([
                'product_id' => $product->id,
                'filename' => $filename,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted === 1) {
                return ['version' => $version, 'filename' => $filename];
            }
            $version++;
        }

        throw new \RuntimeException('Could not reserve a unique image filename.');
    }

    public function assignFromCurrentTitle(Product $product, bool $manual = false): int
    {
        $product->loadMissing([
            'allImages' => fn ($query) => $query
                ->where('sync_state', '!=', Image::SYNC_STATE_LOCAL_DELETED)
                ->orderByRaw('CASE WHEN position IS NULL THEN 1 ELSE 0 END')
                ->orderBy('position')
                ->orderBy('id'),
        ]);

        $updated = 0;
        $position = 0;

        foreach ($product->allImages as $image) {
            if (!$image instanceof Image) {
                continue;
            }

            if (!$image->hasManagedSource()) {
                continue;
            }

            $position++;
            $filename = $this->generateForImage($image, $product->title, $position);
            $mode = $manual ? Image::FILENAME_MODE_MANUAL : Image::FILENAME_MODE_AUTO;

            if (
                trim((string) $image->approved_filename) === $filename
                && trim((string) $image->filename_mode) === $mode
            ) {
                continue;
            }

            Image::withoutEvents(function () use ($image, $filename, $mode): void {
                $image->forceFill([
                    'approved_filename' => $filename,
                    'filename_mode' => $mode,
                ])->save();
            });

            $updated++;
        }

        return $updated;
    }

    private function resolveExtension(Image $image): string
    {
        $candidates = [
            $image->imageAsset?->extension,
            pathinfo((string) $image->image_path, PATHINFO_EXTENSION),
            pathinfo((string) parse_url((string) $image->src, PHP_URL_PATH), PATHINFO_EXTENSION),
        ];

        foreach ($candidates as $candidate) {
            $extension = strtolower(trim((string) $candidate));
            $extension = preg_replace('/[^a-z0-9]+/', '', $extension) ?? $extension;
            if ($extension !== '') {
                return $extension;
            }
        }

        return 'jpg';
    }
}
