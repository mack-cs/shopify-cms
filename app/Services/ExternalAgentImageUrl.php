<?php

namespace App\Services;

use App\Models\Image;
use Illuminate\Support\Facades\URL;

final class ExternalAgentImageUrl
{
    public static function available(Image $image): bool
    {
        return self::shopifyCdnIsCurrent($image) || self::currentBytesAvailable($image);
    }

    public static function deliveryUrl(Image $image, string $agent): ?string
    {
        if (self::shopifyCdnIsCurrent($image)) {
            return self::shopifyCdnUrl($image);
        }
        if ($agent === '' || ! self::currentBytesAvailable($image)) {
            return null;
        }

        $image->loadMissing('imageAsset');
        $expiry = now()->addMinutes((int) config('external_agent.source_url_ttl_minutes', 15));
        $baseUrl = rtrim((string) config('app.url'), '/');

        return $baseUrl.URL::temporarySignedRoute('external-agent.gallery-image', $expiry, [
            'id' => $image->product_id,
            'imageId' => $image->id,
            'sha256' => (string) ($image->imageAsset?->sha256 ?? ''),
            'version' => (int) $image->photograph_version,
            'agent' => $agent,
        ], absolute: false);
    }

    public static function shopifyCdnIsCurrent(Image $image): bool
    {
        if (self::shopifyCdnUrl($image) === null) {
            return false;
        }

        return ! self::cmsIsNewer($image);
    }

    /**
     * The stored CDN address is stale when the CMS has a local change,
     * a different managed file from the last Shopify sync, or a republish
     * flag backed by bytes the CMS can actually serve.
     */
    private static function cmsIsNewer(Image $image): bool
    {
        if (in_array($image->sync_state, [
            Image::SYNC_STATE_LOCAL_NEW,
            Image::SYNC_STATE_LOCAL_UPDATED,
        ], true)) {
            return true;
        }

        $currentAsset = (int) ($image->image_asset_id ?? 0);
        $syncedAsset = (int) ($image->last_shopify_synced_image_asset_id ?? 0);
        if ($currentAsset !== 0 && $currentAsset !== $syncedAsset) {
            return true;
        }

        return (bool) $image->needs_shopify_image_sync && self::currentBytesAvailable($image);
    }

    public static function currentBytesAvailable(Image $image): bool
    {
        $image->loadMissing('imageAsset');

        return ($image->imageAsset !== null && $image->imageAsset->isAvailable()) || $image->localUploadReady();
    }

    private static function shopifyCdnUrl(Image $image): ?string
    {
        $url = $image->shopify_cdn_url ?: $image->src;
        $parts = parse_url((string) $url);

        return ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? null) === 'cdn.shopify.com'
            && ! isset($parts['user']) && ! isset($parts['pass']) ? $url : null;
    }
}
