<?php

namespace App\Services;

use App\Models\ExternalAgentLifestyleSubmission;
use App\Models\Image;
use App\Models\Product;
use App\Models\Variant;

final class ExternalAgentProductDetails
{
    public function __construct(
        private readonly ExternalAgentProductAccess $access,
        private readonly ExternalAgentLifestyleSources $sources,
        private readonly ExternalAgentOriginalSourceLinks $links,
        private readonly ImageGenerationEvidence $evidence,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function supplement(Product $product, string $agent): array
    {
        $product->loadMissing([
            'variants' => fn ($query) => $query->orderBy('position')->orderBy('id'),
            'images' => fn ($query) => $query->orderBy('position')->orderBy('id'),
            'images.imageAsset',
            'images.sourceImage' => fn ($query) => $query->active()->whereIn(
                'product_id', $this->access->products()->select('products.id')
            ),
        ]);
        $evaluation = $this->sources->evaluate($product);
        $pending = ExternalAgentLifestyleSubmission::query()
            ->where('product_id', $product->id)
            ->where('status', ExternalAgentLifestyleSubmission::STATUS_PENDING)
            ->orderBy('id')
            ->get();
        $bases = [];
        foreach ($evaluation['sources'] as $image) {
            $bases[$image->id] = $image->generation_source_basis;
        }

        return [
            'seo_title' => $product->seo_title,
            'seo_description' => $product->seo_description,
            'variants' => $product->variants->map(fn (Variant $variant): array => [
                'id' => $variant->id,
                'shopify_variant_id' => $variant->shopify_id,
                'sku' => $variant->sku,
                'barcode' => $variant->barcode,
                'options' => collect([1, 2, 3])->map(fn (int $number): array => [
                    'name' => $variant->{"option{$number}_name"},
                    'value' => $variant->{"option{$number}_value"},
                ])->filter(fn (array $option): bool => filled($option['name']))->values()->all(),
                'price' => $variant->price,
                'compare_at_price' => $variant->compare_at_price,
                'inventory_quantity' => $variant->inventory_qty,
                'weight' => $variant->weight,
                'weight_unit' => $variant->weight_unit,
            ])->all(),
            'images' => $this->images($product, $bases, $agent),
            'stack_components' => $this->components($evaluation, $bases, $agent),
            'generation_readiness' => $evaluation['status'],
            'blockers' => $evaluation['blockers'],
            'original_source_images' => $this->links->present($product, $evaluation['sources'], $agent),
            'image_acceptance' => config('external_agent.lifestyle_acceptance'),
            'pending_lifestyle_submissions' => $pending
                ->filter(fn (ExternalAgentLifestyleSubmission $submission): bool => $submission->image_type === null
                    || $submission->image_type === 'lifestyle')
                ->map(fn (ExternalAgentLifestyleSubmission $submission): array => $submission->toAgentSummary(
                    $product,
                    $this->sources->effectiveLifestylePosition($product, (int) $submission->lifestyle_image_position),
                ))
                ->values()
                ->all(),
            'pending_image_submissions' => $pending
                ->map(function (ExternalAgentLifestyleSubmission $submission) use ($product): array {
                    if ($submission->placement_mode === ExternalAgentLifestyleSubmission::PLACEMENT_CLASSIFIED) {
                        return $submission->toClassifiedSummary(
                            $product,
                            app(ExternalAgentLifestyleSubmissionService::class)->effectivePosition($product, $submission),
                        );
                    }

                    return $submission->toAgentSummary(
                        $product,
                        $this->sources->effectiveLifestylePosition($product, (int) $submission->lifestyle_image_position),
                    );
                })
                ->all(),
        ];
    }

    /**
     * @param  array<int, string|null>  $bases
     * @return list<array<string, mixed>>
     */
    private function images(Product $product, array $bases, string $agent): array
    {
        return $product->images->sortBy(fn (Image $image): string => sprintf(
            '%010d-%010d',
            $image->position ?? PHP_INT_MAX,
            $image->id,
        ))->filter(function (Image $image) use ($product): bool {
            if ($product->isStackProduct()) {
                return true;
            }

            if ($image->source_image_id === null && $image->ownership !== ImageOwnership::COMPONENT_INHERITED) {
                return true;
            }

            return $image->relationLoaded('sourceImage') && $image->sourceImage !== null;
        })->map(fn (Image $image): array => $this->image($image, $bases[$image->id] ?? null, $agent))->values()->all();
    }

    /**
     * @param  array<string, mixed>  $evaluation
     * @param  array<int, string|null>  $bases
     * @return list<array<string, mixed>>
     */
    private function components(array $evaluation, array $bases, string $agent): array
    {
        $rows = $evaluation['components'];
        $ids = array_column($rows, 'product_id');
        $records = Product::query()->whereKey($ids)->with([
            'images' => fn ($query) => $query->orderBy('position')->orderBy('id'),
            'images.imageAsset',
        ])->get()->keyBy('id');

        return array_map(function (array $row) use ($records, $bases, $agent): array {
            $component = $records->get($row['product_id']);

            return $row + [
                'images' => $component ? $this->images($component, $bases, $agent) : [],
            ];
        }, $rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function image(Image $image, ?string $basis, string $agent): array
    {
        $role = $this->evidence->currentDesignation($image)?->role;

        return [
            'id' => $image->id,
            'shopify_media_id' => $image->shopify_id,
            'position' => $image->position,
            'alt_text' => $image->alt_text,
            'url' => ExternalAgentImageUrl::deliveryUrl($image, $agent),
            'ownership' => ImageOwnership::effective($image),
            'source_image_id' => $image->source_image_id,
            'role' => in_array($role, ['original', 'lifestyle'], true) ? $role : 'unclassified',
            'source_basis' => in_array($basis, ['explicit_selection', 'designated_upload', 'fixture_evidence'], true) ? $basis : null,
        ];
    }
}
