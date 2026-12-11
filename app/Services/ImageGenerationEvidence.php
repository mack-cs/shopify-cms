<?php

namespace App\Services;

use App\Models\Image;
use App\Models\ImageAsset;
use App\Models\Product;
use App\Models\ShopifyImageImportBatch;
use App\Models\ShopifyImageImportItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ImageGenerationEvidence
{
    public const ROLES = [
        'unclassified' => 'Unclassified',
        'original' => 'Original product photograph',
        'lifestyle' => 'Lifestyle photograph',
        'flat_lay' => 'Flat lay photograph',
    ];

    /** Photographs an agent may submit. These are never a component source. */
    public const AGENT_MANAGED_ROLES = [
        'lifestyle',
        'flat_lay',
    ];

    public static function pin(Image $image, ImageAsset $asset): array
    {
        return [
            'asset_id' => (int) $asset->id,
            'sha256' => $asset->sha256,
            'photograph_version' => (int) $image->photograph_version,
        ];
    }

    public function currentDesignation(Image $image): ?object
    {
        $record = $this->designation($image);

        return $record && $this->matches($image, json_decode($record->evidence, true)) ? $record : null;
    }

    public function label(Image $image): string
    {
        $record = $this->designation($image);
        $current = $record && $this->matches($image, json_decode($record->evidence, true));
        if ($record?->selected) {
            return $current ? 'Selected generation source' : 'Selected source needs review';
        }
        if ($current && in_array($record->role, self::AGENT_MANAGED_ROLES, true)) {
            return self::ROLES[$record->role];
        }
        $uploaded = ShopifyImageImportItem::query()->where('original_image_id', $image->id)
            ->where('product_id', $image->product_id)->where('status', ShopifyImageImportItem::STATUS_UPDATED)
            ->whereHas('batch', fn ($batch) => $batch->where('originals_for_generation', true)
                ->where('status', ShopifyImageImportBatch::STATUS_COMPLETED))->get();

        return $uploaded->contains(fn (ShopifyImageImportItem $item): bool => $this->matches($image, $item->original_evidence))
            ? 'Verified original upload'
            : self::ROLES[$current ? $record->role : 'unclassified'];
    }

    private function designation(Image $image): ?object
    {
        return DB::table('image_generation_designations')->where('image_id', $image->id)
            ->where('product_id', $image->product_id)->first();
    }

    public function designate(Image $image, string $role, bool $selected, int $userId, ?array $reviewed): void
    {
        if (! array_key_exists($role, self::ROLES) || ($selected && $role !== 'original')) {
            throw ValidationException::withMessages(['role' => 'A generation source must be an original product photograph.']);
        }

        DB::transaction(function () use ($image, $role, $selected, $userId, $reviewed): void {
            $fresh = Image::query()->active()->with('imageAsset')->lockForUpdate()->find($image->id);
            if (! $fresh || (int) $fresh->product_id !== (int) $image->product_id || ! $this->owned($fresh)
                || ! $this->matches($fresh, $reviewed)) {
                throw ValidationException::withMessages(['role' => 'The managed photograph changed or is unavailable. Reload the image before reviewing it.']);
            }

            $now = now();
            DB::table('image_generation_designations')->upsert([[
                'image_id' => $fresh->id,
                'product_id' => $fresh->product_id,
                'role' => $role,
                'selected' => $selected,
                'evidence' => json_encode(self::pin($fresh, $fresh->imageAsset), JSON_THROW_ON_ERROR),
                'updated_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['image_id'], ['product_id', 'role', 'selected', 'evidence', 'updated_by', 'updated_at']);
        });
    }

    public function clearUnavailableSelections(Product $product, int $userId): void
    {
        DB::transaction(function () use ($product, $userId): void {
            $images = $product->images()->with('imageAsset')->lockForUpdate()->get()->keyBy('id');
            $rows = DB::table('image_generation_designations')->where('product_id', $product->id)
                ->where('selected', true)->lockForUpdate()->get();

            foreach ($rows as $row) {
                $image = $images->get($row->image_id);
                if (! $image || ! $this->owned($image) || ! $this->matches($image, json_decode($row->evidence, true))) {
                    DB::table('image_generation_designations')->where('image_id', $row->image_id)
                        ->update(['selected' => false, 'updated_by' => $userId, 'updated_at' => now()]);
                }
            }
        });
    }

    /** Resolve persisted declarations. Null leaves the historical or fixture fallback available. */
    public function resolve(Product $owner, bool $component, array &$codes): ?array
    {
        $images = $owner->images->keyBy('id');
        $manual = DB::table('image_generation_designations')->where('product_id', $owner->id)->orderBy('image_id')->get();
        $lifestyle = $manual->filter(fn (object $row): bool => $row->role === 'lifestyle'
            && $this->matches($images->get($row->image_id), json_decode($row->evidence, true)))->pluck('image_id');
        $selected = $manual->where('selected', true);
        $relevant = $this->relevantImports($owner);
        $attempts = (clone $relevant)->with('batch')->whereHas('batch', fn ($batch) => $batch->where('originals_for_generation', true))
            ->orderBy('batch_id')->orderBy('id')->get();
        if ($relevant->whereHas('batch', fn ($batch) => $batch->whereIn('status', [
            ShopifyImageImportBatch::STATUS_PENDING, ShopifyImageImportBatch::STATUS_RUNNING,
        ]))->exists()) {
            $codes[] = 'image_upload_incomplete';
        }
        $byFilename = $attempts->groupBy(fn (ShopifyImageImportItem $item): string => mb_strtolower(basename($item->s3_key)));
        foreach ($byFilename as $history) {
            $latestBatch = $history->last()->batch_id;
            if ($history->where('batch_id', $latestBatch)->contains(fn (ShopifyImageImportItem $item): bool => ! $this->completed($item, $owner))) {
                $codes[] = 'image_upload_incomplete';
            }
        }

        if ($selected->isNotEmpty()) {
            $sources = [];
            foreach ($selected as $row) {
                $image = $images->get($row->image_id);
                if (! $this->matches($image, json_decode($row->evidence, true)) || ! $this->owned($image)) {
                    $codes[] = 'original_image_missing';

                    continue;
                }
                $sources[] = $this->annotate($image, 'explicit_selection');
            }

            return $sources;
        }

        if ($attempts->isNotEmpty()) {
            $sources = [];
            $lastByImage = $attempts->filter(fn (ShopifyImageImportItem $item): bool => $this->completed($item, $owner))
                ->groupBy('original_image_id')->map(fn (Collection $history) => $history->last());
            foreach ($lastByImage as $item) {
                $image = $images->get($item->original_image_id);
                if (! $this->matches($image, $item->original_evidence) || ! $this->owned($image)) {
                    $newer = $byFilename->get(mb_strtolower(basename($item->s3_key)))->last();
                    if ($newer->batch_id > $item->batch_id && $this->completed($newer, $owner)) {
                        continue;
                    }
                    $codes[] = 'original_image_missing';

                    continue;
                }

                if (! $lifestyle->contains($image->id)) {
                    $sources[] = $this->annotate($image, 'designated_upload');
                }
            }
            if ($sources === []) {
                $codes[] = 'original_image_missing';
            }

            // Use the first declared current original for components. Explicit selections may contain several.
            return $component ? array_slice($sources, 0, 1) : $sources;
        }

        return null;
    }

    public function historicalComponent(Product $owner): ?Image
    {
        $primary = $owner->images->filter(fn (Image $image): bool => (int) $image->position === 1);
        $image = $primary->count() === 1 ? $primary->first() : null;

        return $image && $this->owned($image) && ! in_array($this->currentDesignation($image)?->role, self::AGENT_MANAGED_ROLES, true)
            ? $this->annotate($image, 'historical_first_image')
            : null;
    }

    private function relevantImports(Product $owner): Builder
    {
        $skus = $owner->variants->pluck('sku')->filter(fn ($sku): bool => filled($sku))
            ->map(fn (string $sku): string => mb_strtolower(trim($sku)))->all();

        return ShopifyImageImportItem::query()
            ->where(function ($query) use ($owner, $skus): void {
                $query->where('product_id', $owner->id)->orWhere(function ($unresolved) use ($skus): void {
                    $unresolved->whereNull('original_image_id')->whereIn(DB::raw('LOWER(TRIM(sku))'), $skus);
                });
            });
    }

    private function completed(ShopifyImageImportItem $item, Product $owner): bool
    {
        return $item->batch->status === ShopifyImageImportBatch::STATUS_COMPLETED
            && $item->status === ShopifyImageImportItem::STATUS_UPDATED
            && (int) $item->product_id === (int) $owner->id
            && $item->shopify_product_id === $owner->shopify_id
            && $item->original_image_id !== null && is_array($item->original_evidence);
    }

    private function matches(?Image $image, ?array $pin): bool
    {
        if ($pin === null || $image?->imageAsset === null) {
            return false;
        }

        $current = self::pin($image, $image->imageAsset);

        return $current['asset_id'] === (int) ($pin['asset_id'] ?? 0)
            && $current['sha256'] === ($pin['sha256'] ?? null)
            && $current['photograph_version'] === (int) ($pin['photograph_version'] ?? 0);
    }

    private function owned(Image $image): bool
    {
        return $image->source_image_id === null && $image->ownership !== ImageOwnership::COMPONENT_INHERITED;
    }

    private function annotate(Image $image, string $basis): Image
    {
        return $image->setAttribute('generation_source_basis', $basis);
    }
}
