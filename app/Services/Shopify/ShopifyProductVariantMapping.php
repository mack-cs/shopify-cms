<?php

namespace App\Services\Shopify;

use App\Contracts\ShopifyGraphqlGateway;
use App\Models\Product;
use App\Models\Variant;
use Illuminate\Support\Facades\Log;

final class ShopifyProductVariantMapping
{
    public function __construct(
        private readonly ShopifyGraphqlGateway $client,
    ) {}

    public function isIncomplete(?Variant $variant): bool
    {
        if (! $variant instanceof Variant) {
            return true;
        }

        return $variant->inventory_tracked === null
            || trim((string) $variant->shopify_id) === ''
            || trim((string) $variant->shopify_inventory_item_id) === '';
    }

    public function refreshProduct(Product $product): void
    {
        $product->loadMissing('variants');
        foreach ($product->variants as $variant) {
            if (! $variant instanceof Variant || ! $this->isIncomplete($variant)) {
                continue;
            }
            $this->refreshVariant($product, $variant);
        }
    }

    public function refreshCreatedProducts(iterable $drafts): void
    {
        foreach ($drafts as $draft) {
            $shopifyId = trim((string) ($draft->shopify_id ?? ''));
            $handle = trim((string) ($draft->handle ?? ''));
            if ($shopifyId === '' && $handle === '') {
                continue;
            }

            $product = Product::query()
                ->when($shopifyId !== '', fn ($query) => $query->where('shopify_id', $shopifyId))
                ->when($shopifyId === '' && $handle !== '', fn ($query) => $query->where('handle', $handle))
                ->first();
            if (! $product instanceof Product && $handle !== '') {
                $product = Product::query()->where('handle', $handle)->first();
            }
            if (! $product instanceof Product) {
                continue;
            }

            try {
                $this->refreshProduct($product);
            } catch (\Throwable $exception) {
                Log::warning('Created product Shopify variant mapping could not be saved.', [
                    'product_id' => $product->id,
                    'shopify_id' => $product->shopify_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    public function refreshVariant(Product $product, Variant $variant): Variant
    {
        $remoteVariants = $this->fetchRemoteVariants($product);
        $matched = $this->matchVariant($product, $variant, $remoteVariants);
        $this->persist($variant, $matched);

        return $variant->fresh() ?? $variant;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchRemoteVariants(Product $product): array
    {
        $productId = $this->productGid($product);
        $locationId = $this->inventoryLocationId();
        $inventoryLevel = $locationId !== ''
            ? 'inventoryLevel(locationId: $locationId) { quantities(names: ["available", "on_hand", "committed"]) { name quantity } }'
            : '';
        $signature = $locationId !== ''
            ? 'query ProductVariantMapping($id: ID!, $locationId: ID!)'
            : 'query ProductVariantMapping($id: ID!)';
        $variables = ['id' => $productId];
        if ($locationId !== '') {
            $variables['locationId'] = $locationId;
        }

        try {
            $data = $this->client->graphql(<<<GRAPHQL
{$signature} {
  product(id: \$id) {
    id
    variants(first: 20) {
      nodes {
        id
        sku
        barcode
        inventoryItem {
          id
          tracked
          sku
          {$inventoryLevel}
        }
      }
    }
  }
}
GRAPHQL, $variables);
        } catch (\Throwable $exception) {
            throw new \RuntimeException('Shopify could not be reached to verify the variant mapping.', 0, $exception);
        }

        $remote = data_get($data, 'product');
        if (! is_array($remote) || trim((string) ($remote['id'] ?? '')) === '') {
            throw new \RuntimeException('Shopify did not return the product, so the variant mapping could not be verified.');
        }
        if ($this->productGid($product) !== trim((string) $remote['id']) && trim((string) $product->shopify_id) !== trim((string) $remote['id'])) {
            throw new \RuntimeException('Shopify returned a different product than the CMS product association.');
        }

        $variants = [];
        foreach ((array) data_get($remote, 'variants.nodes', []) as $node) {
            if (is_array($node)) {
                $variants[] = $node;
            }
        }
        if ($variants === []) {
            throw new \RuntimeException('Shopify did not return any variants for this product.');
        }

        return $variants;
    }

    /**
     * @param  array<int, array<string, mixed>>  $remoteVariants
     * @return array<string, mixed>
     */
    private function matchVariant(Product $product, Variant $variant, array $remoteVariants): array
    {
        $localShopifyId = trim((string) $variant->shopify_id);
        $localSku = trim((string) $variant->sku);
        $matches = [];

        foreach ($remoteVariants as $remote) {
            $remoteId = trim((string) ($remote['id'] ?? ''));
            $remoteSku = trim((string) ($remote['sku'] ?? ''));
            $inventorySku = trim((string) data_get($remote, 'inventoryItem.sku', ''));
            if ($remoteId === '') {
                continue;
            }
            if ($localShopifyId !== '' && $remoteId === $localShopifyId) {
                $matches[] = $remote;

                continue;
            }
            if ($localShopifyId === '' && $localSku !== '' && ($this->sameSku($remoteSku, $localSku) || $this->sameSku($inventorySku, $localSku))) {
                $matches[] = $remote;
            }
        }

        if ($matches === [] && $localShopifyId === '' && $localSku === '' && count($remoteVariants) === 1 && $product->variants()->count() === 1) {
            $matches[] = $remoteVariants[0];
        }

        if ($matches === []) {
            throw new \RuntimeException('The Shopify variant could not be identified for this product.');
        }
        if (count($matches) > 1) {
            throw new \RuntimeException('The Shopify variant mapping is ambiguous.');
        }

        $matched = $matches[0];
        $remoteSku = trim((string) ($matched['sku'] ?? ''));
        $inventorySku = trim((string) data_get($matched, 'inventoryItem.sku', ''));
        if ($localSku !== '' && ! $this->sameSku($remoteSku, $localSku) && ! $this->sameSku($inventorySku, $localSku)) {
            throw new \RuntimeException('The Shopify variant SKU does not match the CMS variant.');
        }

        $matchedId = trim((string) ($matched['id'] ?? ''));
        $conflict = Variant::query()
            ->where('product_id', $product->id)
            ->where('id', '!=', $variant->id)
            ->where('shopify_id', $matchedId)
            ->exists();
        if ($conflict) {
            throw new \RuntimeException('The Shopify variant mapping is ambiguous.');
        }

        $inventoryItemId = trim((string) data_get($matched, 'inventoryItem.id', ''));
        $tracked = data_get($matched, 'inventoryItem.tracked');
        if ($matchedId === '' || $inventoryItemId === '' || ! is_bool($tracked)) {
            throw new \RuntimeException('Shopify did not return the variant ID, inventory item ID, and tracking status.');
        }

        return $matched;
    }

    /**
     * @param  array<string, mixed>  $remote
     */
    private function persist(Variant $variant, array $remote): void
    {
        $quantities = [];
        foreach ((array) data_get($remote, 'inventoryItem.inventoryLevel.quantities', []) as $quantity) {
            if (is_array($quantity) && isset($quantity['name'], $quantity['quantity']) && is_numeric($quantity['quantity'])) {
                $quantities[(string) $quantity['name']] = (int) $quantity['quantity'];
            }
        }

        $updates = [
            'shopify_id' => trim((string) $remote['id']),
            'shopify_inventory_item_id' => trim((string) data_get($remote, 'inventoryItem.id')),
            'inventory_tracked' => (bool) data_get($remote, 'inventoryItem.tracked'),
            'last_shopify_seen_at' => now(),
            'last_synced_at' => now(),
            'inventory_last_synced_at' => now(),
        ];
        $barcode = trim((string) ($remote['barcode'] ?? ''));
        if ($barcode !== '' && trim((string) $variant->barcode) === '') {
            $updates['barcode'] = $barcode;
        }
        if (array_key_exists('on_hand', $quantities)) {
            $updates['current_on_hand_quantity'] = $quantities['on_hand'];
        }
        if (array_key_exists('available', $quantities)) {
            $updates['current_available_quantity'] = $quantities['available'];
            $updates['current_inventory_quantity'] = $quantities['available'];
        }
        if (array_key_exists('committed', $quantities)) {
            $updates['current_committed_quantity'] = $quantities['committed'];
        }
        if ($variant->sync_state === Variant::SYNC_STATE_LOCAL_NEW || trim((string) $variant->sync_state) === '') {
            $updates['sync_state'] = Variant::SYNC_STATE_SYNCED;
        }

        Variant::withoutEvents(function () use ($variant, $updates): void {
            $variant->forceFill($updates)->save();
        });
    }

    private function inventoryLocationId(): string
    {
        $configured = trim((string) config('services.shopify.inventory_location_id'));
        if ($configured !== '') {
            return $configured;
        }

        try {
            $locations = $this->client->graphql('query ProductVariantMappingLocation { locations(first: 1) { nodes { id } } }');
        } catch (\Throwable $exception) {
            throw new \RuntimeException('Shopify could not be reached to verify the variant mapping.', 0, $exception);
        }

        return trim((string) data_get($locations, 'locations.nodes.0.id'));
    }

    private function productGid(Product $product): string
    {
        $id = trim((string) $product->shopify_id);
        if ($id === '') {
            throw new \RuntimeException('The Shopify product mapping is missing.');
        }

        return str_starts_with($id, 'gid://shopify/') ? $id : 'gid://shopify/Product/'.$id;
    }

    private function sameSku(string $left, string $right): bool
    {
        return strtolower(trim($left)) === strtolower(trim($right)) && trim($left) !== '';
    }
}
