<?php

namespace App\Http\Controllers;

use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\Variant;
use App\Services\DropdownCollectionCatalog;
use App\Services\ExternalAgentProductAccess;
use App\Services\ExternalAgentProductDetails;
use App\Services\ExternalAgentSkuFilter;
use App\Services\TagNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class ExternalAgentProductController
{
    public function __construct(
        private readonly ExternalAgentProductAccess $access,
        private readonly ExternalAgentSkuFilter $skuFilter,
        private readonly ExternalAgentProductDetails $details,
    ) {}

    public function products(Request $request): JsonResponse
    {
        ['per_page' => $perPage, 'skus' => $skus] = $this->skuFilter->listParameters($request);
        $details = $this->detailsRequested($request);
        $query = $this->productQuery();
        if ($skus !== null) {
            $query = $this->access->whereProductSkus($query, $skus);
        }
        $page = $query->orderBy('products.id')->simplePaginate($perPage);
        $appends = $this->skuFilter->paginationAppends($request);
        if ($details) {
            $appends['include'] = 'details';
            $agent = (string) $request->attributes->get('external_agent_id');

            return response()->json($page->appends($appends)->through(
                fn (Product $product): array => $this->detailedProduct($product, $agent)
            ));
        }

        return response()->json($page->appends($appends)->through($this->summary(...)));
    }

    public function drafts(Request $request): JsonResponse
    {
        ['per_page' => $perPage, 'skus' => $skus] = $this->skuFilter->listParameters($request);
        $query = $this->access->drafts();
        if ($skus !== null) {
            $query = $this->access->whereDraftSkus($query, $skus);
        }
        $page = $query->orderBy('new_product_drafts.id')->simplePaginate($perPage);

        return response()->json($page->appends($this->skuFilter->paginationAppends($request))->through($this->summary(...)));
    }

    public function product(Request $request, string $id): JsonResponse
    {
        $product = $this->productQuery()->find($id);
        if ($product === null) {
            return response()->json(['message' => 'Product not found.'], 404);
        }

        return response()->json([
            'data' => $this->detailedProduct($product, (string) $request->attributes->get('external_agent_id')),
        ]);
    }

    public function draft(string $id): JsonResponse
    {
        $draft = $this->access->drafts()->find($id);
        if ($draft === null) {
            return response()->json(['message' => 'Product draft not found.'], 404);
        }
        $quantities = $draft->configuredStackComponentQuantities();
        $components = $this->access->products()->whereKey(array_keys($quantities))->get()->keyBy('id');

        return response()->json(['data' => $this->summary($draft) + $this->description($draft) + [
            'variant_defaults' => [
                'sku' => $draft->sku,
                'price' => $draft->variant_price,
                'compare_at_price' => $draft->variant_compare_at_price,
                'inventory_quantity' => $draft->variant_inventory_qty,
                'weight' => $draft->variant_weight,
                'weight_unit' => $draft->variant_weight_unit,
            ],
            'product_materials' => $draft->product_materials,
            'materials_and_dimensions' => $draft->materials_and_dimensions,
            'jewelry_material' => $draft->jewelry_material,
            'product_design' => $draft->product_design,
            'metal' => $draft->metal,
            'colour_style' => $draft->colour_style,
            'size' => $draft->size,
            'bead_colour_finish' => $draft->bead_colour_finish,
            'sibling_collection' => $draft->sibling_collection,
            'stack_components' => collect($quantities)->map(function (int $quantity, int $id) use ($components): ?array {
                $component = $components->get($id);

                return $component ? [
                    'product_id' => $id,
                    'shopify_product_id' => $component->shopify_id,
                    'title' => $component->title,
                    'quantity' => $quantity,
                ] : null;
            })->filter()->values()->all(),
        ]]);
    }

    private function productQuery(): Builder
    {
        $draft = NewProductDraft::query()
            ->whereColumn('new_product_drafts.shopify_id', 'products.shopify_id')
            ->whereIn('new_product_drafts.shopify_id', NewProductDraft::query()->select('shopify_id')
                ->groupBy('shopify_id')->havingRaw('COUNT(*) = 1'));

        return $this->access->products()->select('products.*')->addSelect([
            'linked_draft_id' => (clone $draft)->select('id'),
            'lifestyle_image_position' => (clone $draft)->select('lifestyle_image_position'),
            'primary_sku' => Variant::query()->active()->select('sku')->whereColumn('variants.product_id', 'products.id')
                ->orderByRaw('CASE WHEN position IS NULL THEN 1 ELSE 0 END')->orderBy('position')->orderBy('id')->limit(1),
        ]);
    }

    private function summary(Product|NewProductDraft $record): array
    {
        $draft = $record instanceof NewProductDraft;

        return [
            'id' => $record->id,
            'resource_type' => $draft ? 'product_draft' : 'product',
            'product_id' => $draft ? $record->linked_product_id : $record->id,
            'draft_id' => $draft ? $record->id : $record->linked_draft_id,
            'shopify_product_id' => filled($record->shopify_id) ? $record->shopify_id : null,
            'status' => strtolower(trim((string) ($draft ? ($record->linked_product_status ?? 'draft') : $record->status))),
            'draft_status' => $draft ? $record->status : null,
            'title' => $record->title,
            'handle' => $record->handle,
            'vendor' => $record->vendor,
            'product_type' => $record->type,
            'sku' => $draft ? $record->sku : $record->primary_sku,
            'is_stack' => $draft ? $record->hasConfiguredStackComponents() : $record->isStackProduct(),
            'lifestyle_image_position' => $record->lifestyle_image_position === null ? null : (int) $record->lifestyle_image_position,
        ];
    }

    private function description(Product|NewProductDraft $record): array
    {
        $tags = TagNormalizer::parseTokens($record->tags);

        return [
            'description_html' => $record->body_html,
            'uvp_short_paragraph' => $record->uvp_short_paragraph,
            'tags' => $tags,
            'main_collection' => app(DropdownCollectionCatalog::class)->collectionForTags($tags),
            'color' => $record->color_string,
            'product_category' => $record->product_category,
            'google_product_category' => $record->google_product_category,
            'published' => $record->published,
        ];
    }

    private function detailedProduct(Product $product, string $agent): array
    {
        return $this->summary($product) + $this->description($product) + $this->details->supplement($product, $agent);
    }

    private function detailsRequested(Request $request): bool
    {
        if (! array_key_exists('include', $request->query())) {
            return false;
        }
        if ($request->query('include') !== 'details') {
            throw ValidationException::withMessages([
                'include' => 'The include parameter must be details.',
            ]);
        }

        return true;
    }
}
