<?php

namespace App\Services;

use App\Models\Image;
use App\Models\Product;
use Illuminate\Support\Facades\URL;

final class ExternalAgentOriginalSourceLinks
{
    /**
     * Signed links for photographs that already have verified source evidence.
     *
     * @param  array<int, Image>  $images
     * @return list<array<string, mixed>>
     */
    public function present(Product $product, array $images, string $agent): array
    {
        $expiry = now()->addMinutes((int) config('external_agent.source_url_ttl_minutes'));
        $baseUrl = rtrim((string) config('app.url'), '/');

        return array_map(function (Image $image) use ($product, $agent, $expiry, $baseUrl): array {
            $asset = $image->imageAsset;

            return [
                'image_id' => $image->id,
                'source_product_id' => $image->product_id,
                'photograph_version' => (int) $image->photograph_version,
                'sha256' => $asset->sha256,
                'mime_type' => $asset->mime_type,
                'source_basis' => $image->generation_source_basis,
                'url_type' => 'signed_cms_original',
                'expires_at' => $expiry->toIso8601String(),
                'url' => $baseUrl.URL::temporarySignedRoute('external-agent.lifestyle-source', $expiry, [
                    'id' => $product->id,
                    'imageId' => $image->id,
                    'sha256' => $asset->sha256,
                    'version' => $image->photograph_version,
                    'agent' => $agent,
                ], absolute: false),
            ];
        }, $images);
    }
}
