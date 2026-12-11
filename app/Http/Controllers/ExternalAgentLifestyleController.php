<?php

namespace App\Http\Controllers;

use App\Models\ExternalAgentLifestyleSubmission;
use App\Models\Image;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Services\ExternalAgentLifestyleSources;
use App\Services\ExternalAgentLifestyleSubmissionService;
use App\Services\ExternalAgentOriginalSourceLinks;
use App\Services\ExternalAgentProductAccess;
use App\Services\ExternalAgentSkuFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ExternalAgentLifestyleController
{
    public function __construct(
        private readonly ExternalAgentProductAccess $access,
        private readonly ExternalAgentLifestyleSources $sources,
        private readonly ExternalAgentSkuFilter $skuFilter,
        private readonly ExternalAgentOriginalSourceLinks $links,
        private readonly ExternalAgentLifestyleSubmissionService $submissions,
    ) {}

    public function candidates(Request $request): JsonResponse
    {
        ['per_page' => $perPage, 'skus' => $skus] = $this->skuFilter->listParameters($request);
        $query = $this->access->products()->with(['variants', 'images.imageAsset'])
            ->whereIn('products.shopify_id', NewProductDraft::query()->select('shopify_id')->whereNotNull('lifestyle_image_position'));
        if ($skus !== null) {
            $query = $this->access->whereProductSkus($query, $skus);
        }
        $page = $query->orderBy('products.id')->simplePaginate($perPage);
        $agent = (string) $request->attributes->get('external_agent_id');
        $ready = $page->getCollection()->map(function (Product $product) use ($agent): ?array {
            $evaluation = $this->sources->evaluate($product);

            return $evaluation['status'] === 'ready' ? $this->present($product, $evaluation, $agent) : null;
        })->filter()->values();

        return response()->json($page->setCollection($ready)->appends($this->skuFilter->paginationAppends($request)));
    }

    public function readiness(Request $request, string $id): JsonResponse
    {
        $product = $this->access->products()->find($id);
        if (! $product) {
            return response()->json(['message' => 'Product not found.'], 404);
        }

        return response()->json(['data' => $this->present(
            $product, $this->sources->evaluate($product), (string) $request->attributes->get('external_agent_id')
        )]);
    }

    public function download(Request $request, string $id, string $imageId): Response
    {
        $agent = $request->query('agent');
        $agents = (array) config('external_agent.token_hashes');
        $product = is_string($agent) && is_string($agents[$agent] ?? null)
            ? $this->access->products()->find($id)
            : null;
        if (! $product) {
            abort(404);
        }

        $evaluation = $this->sources->evaluate($product);
        foreach ($evaluation['sources'] as $image) {
            if ((string) $image->id !== $imageId
                || $request->query('sha256') !== $image->imageAsset->sha256
                || $request->query('version') !== (string) $image->photograph_version) {
                continue;
            }

            return $this->streamStored(
                $image->imageAsset->storage_disk,
                $image->imageAsset->storage_path,
                $image->imageAsset->mime_type,
            );
        }

        abort(404);
    }

    public function galleryImage(Request $request, string $id, string $imageId): Response
    {
        $agent = $request->query('agent');
        $agents = (array) config('external_agent.token_hashes');
        $product = is_string($agent) && is_string($agents[$agent] ?? null)
            ? $this->access->galleryProduct((int) $id)
            : null;
        $image = $product?->images()->with('imageAsset')->whereKey($imageId)->first();
        if (! $image instanceof Image) {
            abort(404);
        }
        if ($request->query('version') !== (string) (int) $image->photograph_version) {
            abort(404);
        }

        $asset = $image->imageAsset;
        if ($asset !== null && $asset->isAvailable() && $request->query('sha256') === $asset->sha256) {
            return $this->streamStored($asset->storage_disk, $asset->storage_path, $asset->mime_type);
        }

        $path = trim((string) $image->image_path);
        if (($asset === null || ! $asset->isAvailable()) && $path !== '' && $request->query('sha256') === ''
            && Storage::disk('public')->exists($path)) {
            return $this->streamStored('public', $path, 'image/jpeg');
        }

        abort(404);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $product = $this->access->identifiedProduct($id);
        if (! $product instanceof Product) {
            return response()->json(['message' => 'Product not found.'], 404);
        }

        $status = strtolower(trim((string) $product->status));
        if (! in_array($status, $this->access->writeStatuses(), true)) {
            return response()->json([
                'message' => 'This product status does not accept lifestyle image submissions.',
            ], 403);
        }

        return $this->submissionResponse($this->submissions->submit(
            $request,
            $product,
            (string) $request->attributes->get('external_agent_id'),
        ), $product);
    }

    public function storeBySku(Request $request): JsonResponse
    {
        $sku = $this->skuFilter->requireSingleSku($request->input('sku'));
        $matches = $this->access->whereProductSkus($this->access->identifiedProducts(), [$sku])
            ->orderBy('products.id')
            ->get();
        $writable = $matches->filter(function (Product $product): bool {
            return in_array(strtolower(trim((string) $product->status)), $this->access->writeStatuses(), true);
        })->values();

        if ($writable->count() > 1) {
            return response()->json([
                'message' => 'This SKU matches more than one product. Use the CMS product id to choose one.',
                'errors' => [
                    'sku' => ['This SKU matches more than one product.'],
                ],
                'product_ids' => $writable->pluck('id')->all(),
            ], 409);
        }
        if ($writable->count() === 1) {
            $product = $writable->first();

            return $this->submissionResponse($this->submissions->submit(
                $request,
                $product,
                (string) $request->attributes->get('external_agent_id'),
            ), $product);
        }
        if ($matches->isNotEmpty()) {
            return response()->json([
                'message' => 'This product status does not accept lifestyle image submissions.',
            ], 403);
        }

        return response()->json(['message' => 'Product not found.'], 404);
    }

    public function storeImage(Request $request, int $id): JsonResponse
    {
        $product = $this->writableProduct($this->access->identifiedProduct($id));
        if ($product instanceof JsonResponse) {
            return $product;
        }

        return $this->classifiedResponse($this->submissions->submitClassified(
            $request,
            $product,
            (string) $request->attributes->get('external_agent_id'),
        ), $product);
    }

    public function storeImageBySku(Request $request): JsonResponse
    {
        $product = $this->writableSku($request->input('sku'));
        if ($product instanceof JsonResponse) {
            return $product;
        }

        return $this->classifiedResponse($this->submissions->submitClassified(
            $request,
            $product,
            (string) $request->attributes->get('external_agent_id'),
        ), $product);
    }

    private function writableProduct(mixed $product): Product|JsonResponse
    {
        if (! $product instanceof Product) {
            return response()->json(['message' => 'Product not found.'], 404);
        }
        if (! in_array(strtolower(trim((string) $product->status)), $this->access->writeStatuses(), true)) {
            return response()->json([
                'message' => 'This product status does not accept lifestyle image submissions.',
            ], 403);
        }

        return $product;
    }

    private function writableSku(mixed $sku): Product|JsonResponse
    {
        $sku = $this->skuFilter->requireSingleSku($sku);
        $matches = $this->access->whereProductSkus($this->access->identifiedProducts(), [$sku])
            ->orderBy('products.id')
            ->get();
        $writable = $matches->filter(function (Product $product): bool {
            return in_array(strtolower(trim((string) $product->status)), $this->access->writeStatuses(), true);
        })->values();
        if ($writable->count() > 1) {
            return response()->json([
                'message' => 'This SKU matches more than one product. Use the CMS product id to choose one.',
                'errors' => [
                    'sku' => ['This SKU matches more than one product.'],
                ],
                'product_ids' => $writable->pluck('id')->all(),
            ], 409);
        }
        if ($writable->count() === 1) {
            return $writable->first();
        }
        if ($matches->isNotEmpty()) {
            return response()->json([
                'message' => 'This product status does not accept lifestyle image submissions.',
            ], 403);
        }

        return response()->json(['message' => 'Product not found.'], 404);
    }

    private function streamStored(string $disk, string $path, ?string $mime): Response
    {
        try {
            $stream = Storage::disk($disk)->readStream($path);
        } catch (Throwable) {
            abort(404);
        }
        abort_unless(is_resource($stream), 404);

        return response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mime ?: 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function submissionResponse(array $result, Product $product): JsonResponse
    {
        return response()->json([
            'data' => $result['submission']->toAgentSummary(
                $product,
                $this->sources->effectiveLifestylePosition($product, (int) $result['submission']->lifestyle_image_position),
            ),
        ], $result['replayed'] ? 200 : 201);
    }

    /**
     * @param  array{submission: ExternalAgentLifestyleSubmission, replayed: bool}  $result
     */
    private function classifiedResponse(array $result, Product $product): JsonResponse
    {
        return response()->json([
            'data' => $result['submission']->toClassifiedSummary(
                $product,
                $this->submissions->effectivePosition($product, $result['submission']),
            ),
        ], $result['replayed'] ? 200 : 201);
    }

    private function present(Product $product, array $evaluation, string $agent): array
    {
        return [
            'resource_type' => 'product',
            'product_id' => $product->id,
            'draft_id' => $evaluation['draft_id'],
            'shopify_product_id' => $product->shopify_id,
            'handle' => $product->handle,
            'sku' => $evaluation['sku'],
            'title' => $product->title,
            'description_html' => $product->body_html,
            'product_type' => $product->type,
            'status' => strtolower(trim((string) $product->status)),
            'is_stack' => $evaluation['is_stack'],
            'lifestyle_image_position' => $evaluation['lifestyle_image_position'],
            'effective_lifestyle_image_position' => $evaluation['effective_lifestyle_image_position'],
            'generation_readiness' => $evaluation['status'],
            'blockers' => $evaluation['blockers'],
            'stack_components' => $evaluation['components'],
            'original_source_images' => $this->links->present($product, $evaluation['sources'], $agent),
            'image_acceptance' => config('external_agent.lifestyle_acceptance'),
        ];
    }
}
