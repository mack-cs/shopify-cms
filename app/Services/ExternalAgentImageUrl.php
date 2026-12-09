<?php

namespace App\Services;

use App\Models\Image;

final class ExternalAgentImageUrl
{
    public static function publicUrl(Image $image): ?string
    {
        $url = $image->shopify_cdn_url ?: $image->src;
        $parts = parse_url((string) $url);

        return ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? null) === 'cdn.shopify.com'
            && ! isset($parts['user']) && ! isset($parts['pass']) ? $url : null;
    }
}
