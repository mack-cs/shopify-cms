<?php

namespace App\Services;

use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\Variant;
use Illuminate\Support\Carbon;

final class StackInventoryAuditService
{
    /** @var array<int, Product|null> */
    private array $products = [];

    private array $shopifyObservations = [];

    public function checkShopify(NewProductDraft $stack): array
    {
        $components = [];
        foreach ($this->componentIds($stack) as $index => $productId) {
            $component = $this->component($stack, $index + 1);
            $observation = $this->observeProduct($this->product($productId));
            $components[$index + 1] = $observation + [
                'title' => $component['title'],
                'quantity_per_stack' => $component['quantity_per_stack'],
                'ready' => isset($observation['error']) ? null
                    : (strtoupper($observation['product_status']) === 'ACTIVE'
                        && ($observation['tracked'] === false
                            || $observation['available_quantity'] >= $component['quantity_per_stack'])),
            ];
        }

        $parent = filled($stack->shopify_id)
            ? Product::query()->where('shopify_id', $stack->shopify_id)->first()
            : (filled($stack->handle) ? Product::query()->where('handle', $stack->handle)->first() : null);
        $live = $this->observeProduct($parent);
        $variant = $parent?->variants->sortBy('id')->first();
        $componentRows = collect($components);
        $blocked = $componentRows->first(fn (array $row): bool => $row['ready'] === false);
        $unknown = $componentRows->first(fn (array $row): bool => $row['ready'] === null);
        $status = 'Unable to verify';
        $reason = $live['error'] ?? ($unknown['error'] ?? 'No components configured.');

        if (isset($live['error'])) {
            $reason = $live['error'];
        } elseif (in_array(strtoupper($live['product_status']), ['ARCHIVED', 'DRAFT'], true)) {
            $status = ucfirst(strtolower($live['product_status']));
            $reason = 'Shopify product status is '.$status.'.';
        } elseif ($blocked && $live['available_for_sale'] === true) {
            $status = 'Understocked · Shopify available';
            $available = $blocked['available_quantity'] ?? 'unknown';
            $reason = "{$blocked['title']} has {$available} available and needs {$blocked['quantity_per_stack']} per stack. Shopify still reports the stack available for sale.";
        } elseif ($blocked && ($live['tracked'] !== true || $live['inventory_policy'] !== 'deny'
            || $live['available_quantity'] !== 0 || $live['has_nonzero_location_stock'])) {
            $status = 'Understocked · Shopify inventory mismatch';
            $reason = 'Shopify should track the stack at zero available per location with policy DENY.';
        } elseif ($blocked) {
            $status = 'Component unavailable';
            $available = $blocked['available_quantity'] ?? 'unknown';
            $reason = "{$blocked['title']} · Shopify status {$blocked['product_status']} · {$available} available · {$blocked['quantity_per_stack']} needed";
        } elseif ($components !== [] && ! $unknown && ! isset($live['error'])) {
            if (strtoupper($live['product_status']) !== 'ACTIVE' || $live['available_for_sale'] === false) {
                $status = 'Ready · Shopify unavailable';
                $reason = 'Components are available. Shopify reports the parent stack as unavailable.';
            } elseif ($live['available_for_sale'] === null) {
                $reason = 'Shopify did not report whether the parent variant is available for sale.';
            } elseif ($variant?->inventory_tracked === true && $variant->inventory_qty !== null && $variant->inventory_qty <= 0) {
                $status = 'Ready · CMS shows zero';
                $reason = 'Shopify reports the stack as available for sale. The CMS parent variant is tracked at zero.';
            } elseif ($live['tracked'] === true && $live['available_quantity'] <= 0) {
                $status = 'Ready · Shopify shows zero';
                $reason = 'Shopify reports the stack as available for sale with no available parent stock.';
            } elseif ($live['tracked'] === true) {
                $status = 'Ready · Shopify inventory tracked';
                $reason = 'Components are available. Shopify still tracks the parent stack inventory.';
            } elseif ($this->health($stack)['status'] === 'Out of stock') {
                $status = 'Ready · CMS shows out of stock';
                $reason = 'Shopify reports the parent and its components as available. The CMS component status is out of stock.';
            } else {
                $status = 'Ready · Shopify available';
                $reason = 'Components and parent stack are available in Shopify.';
            }
        }

        return ['status' => $status, 'reason' => $reason, 'parent' => $live, 'components' => $components];
    }

    private function observeProduct(?Product $product): array
    {
        $variant = $product?->variants->sortBy('id')->first();
        if (! $variant || blank($product->shopify_id) || blank($variant->shopify_id)) {
            return ['error' => 'Missing Shopify product or variant link.'];
        }

        if (! array_key_exists($product->id, $this->shopifyObservations)) {
            try {
                $observed = app(ProductInventorySyncService::class)->observeVariantInventory($product, $variant, true);
                $this->shopifyObservations[$product->id] = filled($observed['product_status']) ? $observed
                    : ['error' => 'Shopify did not return the product status.'];
            } catch (\Exception $exception) {
                report($exception);
                $this->shopifyObservations[$product->id] = ['error' => 'Shopify inventory could not be verified for '.$variant->sku.'.'];
            }
        }

        return $this->shopifyObservations[$product->id];
    }

    /**
     * @return array{
     *     product_id:int,
     *     title:string,
     *     sku:?string,
     *     quantity_per_stack:int,
     *     available:?int,
     *     on_hand:?int,
     *     tracked:?bool,
     *     status:string,
     *     reason:?string,
     *     synced_at:?Carbon
     * }|null
     */
    public function component(NewProductDraft $stack, int $position): ?array
    {
        $componentIds = $this->componentIds($stack);
        $productId = $componentIds[$position - 1] ?? null;

        if ($productId === null) {
            return null;
        }

        $quantityPerStack = $this->quantityPerStack($stack, $productId);
        $product = $this->product($productId);

        if (! $product instanceof Product) {
            return [
                'product_id' => $productId,
                'title' => "Missing product #{$productId}",
                'sku' => null,
                'quantity_per_stack' => $quantityPerStack,
                'available' => null,
                'on_hand' => null,
                'tracked' => null,
                'status' => 'Missing',
                'reason' => 'The configured component product is missing locally.',
                'synced_at' => null,
            ];
        }

        $variant = $product->variants->sortBy('id')->first();
        if (! $variant instanceof Variant) {
            return [
                'product_id' => $productId,
                'title' => $this->productTitle($product),
                'sku' => null,
                'quantity_per_stack' => $quantityPerStack,
                'available' => null,
                'on_hand' => null,
                'tracked' => null,
                'status' => 'No variant',
                'reason' => 'The component has no active local variant.',
                'synced_at' => null,
            ];
        }

        $available = $variant->current_available_quantity ?? $variant->inventory_qty;
        $status = strtolower(trim((string) $product->status));
        $reason = null;

        if ($status !== 'active') {
            $health = 'Inactive';
            $reason = $status === ''
                ? 'The component product has no local status.'
                : 'The component product is '.strtoupper($status).'.';
        } elseif ($variant->inventory_tracked === false) {
            $health = 'Not tracked';
        } elseif ($available === null) {
            $health = 'Unknown';
            $reason = 'Available inventory has not been synced yet.';
        } elseif ((int) $available < $quantityPerStack) {
            $health = (int) $available <= 0 ? 'Out of stock' : 'Insufficient';
            $reason = "Needs {$quantityPerStack} per stack; {$available} available.";
        } else {
            $health = 'In stock';
        }

        return [
            'product_id' => $productId,
            'title' => $this->productTitle($product),
            'sku' => trim((string) $variant->sku) ?: null,
            'quantity_per_stack' => $quantityPerStack,
            'available' => $available !== null ? (int) $available : null,
            'on_hand' => $variant->current_on_hand_quantity,
            'tracked' => $variant->inventory_tracked,
            'status' => $health,
            'reason' => $reason,
            'synced_at' => $variant->inventory_last_synced_at,
        ];
    }

    /** @return array{status:string,reason:?string} */
    public function health(NewProductDraft $stack): array
    {
        $componentIds = $this->componentIds($stack);
        if ($componentIds === []) {
            return ['status' => 'No components', 'reason' => 'No component products are configured.'];
        }

        foreach (array_keys($componentIds) as $index) {
            $component = $this->component($stack, $index + 1);
            if ($component === null || in_array($component['status'], ['In stock', 'Not tracked'], true)) {
                continue;
            }

            return [
                'status' => 'Out of stock',
                'reason' => 'Component '.($index + 1).": {$component['title']} - ".($component['reason'] ?? $component['status']),
            ];
        }

        return ['status' => 'Ready', 'reason' => null];
    }

    /** @return array<int, int> */
    private function componentIds(NewProductDraft $stack): array
    {
        return collect((array) $stack->bundle_product_ids)
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    private function quantityPerStack(NewProductDraft $stack, int $productId): int
    {
        return $stack->configuredStackComponentQuantities()[$productId] ?? 1;
    }

    private function product(int $productId): ?Product
    {
        if (! array_key_exists($productId, $this->products)) {
            $this->products[$productId] = Product::query()
                ->with(['variants' => fn ($query) => $query->orderBy('id')])
                ->find($productId);
        }

        return $this->products[$productId];
    }

    private function productTitle(Product $product): string
    {
        return trim((string) $product->title) ?: "Product #{$product->id}";
    }
}
