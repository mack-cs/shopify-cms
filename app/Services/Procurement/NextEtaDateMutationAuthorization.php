<?php

namespace App\Services\Procurement;

/**
 * Scoped capability that allows only custom.next_eta_date metafield writes.
 * Engraved-bead products otherwise block Shopify mutations. The permit is one
 * metafield identifier: set a date, or delete that key. It never authorises
 * another metafield, product field, or inventory change.
 */
final class NextEtaDateMutationAuthorization
{
    public const NAMESPACE = 'custom';

    public const KEY = 'next_eta_date';

    public const TYPE = 'date';

    private ?string $ownerId = null;

    public function run(string $ownerId, callable $send): mixed
    {
        $previous = $this->ownerId;
        $this->ownerId = $ownerId;
        try {
            return $send();
        } finally {
            $this->ownerId = $previous;
        }
    }

    public function permits(string $query, array $variables): bool
    {
        if ($this->ownerId === null) {
            return false;
        }
        if (preg_match('/\b(productUpdate|productSet|inventoryAdjustQuantities|inventorySetQuantities)\b/', $query) === 1) {
            return false;
        }

        $isSet = preg_match('/\bmetafieldsSet\b/', $query) === 1;
        $isDelete = preg_match('/\bmetafieldsDelete\b/', $query) === 1;
        if ($isSet === $isDelete) {
            return false;
        }

        $metafields = $variables['metafields'] ?? null;
        if (! is_array($metafields) || count($metafields) !== 1 || ! is_array($metafields[0])) {
            return false;
        }

        $metafield = $metafields[0];
        if (($metafield['ownerId'] ?? null) !== $this->ownerId
            || ($metafield['namespace'] ?? null) !== self::NAMESPACE
            || ($metafield['key'] ?? null) !== self::KEY) {
            return false;
        }

        if ($isDelete) {
            return ! array_key_exists('type', $metafield) && ! array_key_exists('value', $metafield);
        }

        return ($metafield['type'] ?? null) === self::TYPE
            && is_string($metafield['value'] ?? null)
            && preg_match('/^\d{4}-\d{2}-\d{2}$/', $metafield['value']) === 1;
    }
}
