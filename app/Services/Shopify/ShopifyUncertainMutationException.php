<?php

namespace App\Services\Shopify;

use RuntimeException;

class ShopifyUncertainMutationException extends RuntimeException
{
    public function __construct(string $message = 'Shopify mutation outcome is uncertain; automatic replay was blocked. Reconcile the recorded operation before retrying.')
    {
        parent::__construct($message);
    }
}
