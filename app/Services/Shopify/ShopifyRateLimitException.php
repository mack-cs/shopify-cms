<?php

namespace App\Services\Shopify;

use RuntimeException;

class ShopifyRateLimitException extends RuntimeException
{
    public function __construct(public int $retryAfterSeconds = 5, string $message = 'Shopify is rate limiting requests. Some changes may still be pending; please retry shortly.')
    {
        parent::__construct($message);
    }
}
