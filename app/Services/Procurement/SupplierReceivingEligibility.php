<?php

namespace App\Services\Procurement;

use App\Models\EngravedBeadFamilyMember;
use App\Models\ProcurementSupplierOrderLine;
use App\Models\Variant;
use App\Services\EngravedBeads\EngravedBeadConfiguration;
use App\Services\EngravedBeads\EngravedBeadProcurementContract;
use Illuminate\Validation\ValidationException;

final class SupplierReceivingEligibility
{
    public function variantForLine(ProcurementSupplierOrderLine $line, bool $persist = false): Variant
    {
        $variant = $this->matchingVariant($line);
        if (! $variant) {
            throw ValidationException::withMessages(['sku' => "SKU {$line->sku}: create the product in Shopify, then synchronize its product, variant and inventory item mappings before receiving inventory."]);
        }
        $this->assertVariant($variant);
        if ($persist && (int) $line->variant_id !== (int) $variant->id) {
            $line->update(['variant_id' => $variant->id]);
            $line->setRelation('variant', $variant);
            app(SupplierOrderSummaryService::class)->refreshVariant($variant->fresh(['product', 'procurementIncomingStock']), null, 'cms:resolve-receiving-draft');
        }

        return $variant;
    }

    public function assertCanStage(ProcurementSupplierOrderLine $line): void
    {
        $variant = $this->matchingVariant($line);
        if ($variant) {
            $this->assertVariant($variant);

            return;
        }
        if ($this->canStageUnmappedDraft($line)) {
            return;
        }

        throw ValidationException::withMessages(['sku' => "SKU {$line->sku}: create the product in Shopify, then synchronize its product, variant and inventory item mappings before receiving inventory."]);
    }

    public function canPushToShopify(ProcurementSupplierOrderLine $line): bool
    {
        try {
            $this->variantForLine($line);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    public function canStageUnmappedDraft(ProcurementSupplierOrderLine $line): bool
    {
        $line->loadMissing('draft');
        $draft = $line->draft;
        if (! $draft || $draft->isBundleOrStack()) {
            return false;
        }
        $sku = strtoupper(trim((string) $line->sku));
        if ($sku === '' || strtoupper(trim((string) $draft->sku)) !== $sku) {
            return false;
        }
        if (! in_array(strtolower(trim((string) $draft->status)), ['active', 'draft'], true)) {
            return false;
        }

        return $this->matchingVariant($line) === null;
    }

    private function matchingVariant(ProcurementSupplierOrderLine $line): ?Variant
    {
        $variant = $line->variant;
        if ($variant) {
            return $variant;
        }

        $line->loadMissing('draft');
        $matches = Variant::active()->whereRaw('UPPER(TRIM(sku)) = ?', [strtoupper(trim((string) $line->sku))])
            ->whereHas('product', fn ($q) => $q->procurementOrderEligible()
                ->when($line->draft?->shopify_id, fn ($q, $id) => $q->where('shopify_id', $id)))->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    public function assertVariant(Variant $variant): void
    {
        $variant->loadMissing('product');
        $product = $variant->product;
        if (! $product || $product->isStackProduct()) {
            throw ValidationException::withMessages(['sku' => 'This SKU is a stack product. Receive its component products instead of the stack.']);
        }
        if (! in_array(strtolower((string) $product->status), ['active', 'draft', 'unlisted'], true)) {
            throw ValidationException::withMessages(['sku' => 'This product is not eligible for supplier receiving.']);
        }
        foreach (['product' => $product->shopify_id, 'variant' => $variant->shopify_id, 'inventory item' => $variant->shopify_inventory_item_id] as $name => $id) {
            if (blank($id)) {
                throw ValidationException::withMessages(['sku' => "SKU {$variant->sku}: synchronize its Shopify {$name} mapping before receiving inventory."]);
            }
        }
        if ($variant->inventory_tracked !== true) {
            throw ValidationException::withMessages(['sku' => $this->trackingMessage($variant)]);
        }
        if ($this->isBead($variant) && $this->approvedSource($variant) === null) {
            $message = $this->beadCount($variant) === 1
                ? 'This tracked 1-bead source is not approved for receiving. Complete the existing family source approval. Do not enable automation flags to bypass this check.'
                : 'This SKU is a multi-bead product. Receive inventory against its tracked 1-bead source instead.';
            throw ValidationException::withMessages(['sku' => $message]);
        }
    }

    private function beadCount(Variant $variant): ?int
    {
        $beads = EngravedBeadConfiguration::fromProduct($variant->product)->beads();
        if ($beads !== null) {
            return $beads;
        }
        $required = EngravedBeadFamilyMember::query()
            ->where('shopify_inventory_item_id', $variant->shopify_inventory_item_id)
            ->value('required_beads');

        return $required === null ? null : (int) $required;
    }

    private function trackingMessage(Variant $variant): string
    {
        if ($this->isUntrackedMultiBead($variant)) {
            return 'This SKU is an untracked multi-bead product. Receive inventory against its tracked 1-bead source instead.';
        }
        if ($this->isBead($variant)) {
            return 'This 1-bead source is not confirmed as tracked in Shopify. Synchronize inventory tracking before receiving.';
        }
        if ($variant->inventory_tracked === null) {
            return 'Shopify inventory tracking has not been synchronized for this product. Synchronize inventory before receiving.';
        }

        return 'This product is not tracked in Shopify. Enable inventory tracking and synchronize it before receiving.';
    }

    private function isUntrackedMultiBead(Variant $variant): bool
    {
        if (! $this->isBead($variant)) {
            return false;
        }
        $beads = $this->beadCount($variant);
        if (in_array($beads, [2, 3, 4], true)) {
            return true;
        }

        return EngravedBeadFamilyMember::query()
            ->where('shopify_inventory_item_id', $variant->shopify_inventory_item_id)
            ->whereIn('required_beads', [2, 3, 4])
            ->exists();
    }

    public function isBead(Variant $variant): bool
    {
        return EngravedBeadConfiguration::fromProduct($variant->product)->participating()
            || preg_match('/(?:^|[,\s])[a-z0-9-]+-bead-family(?:$|[,\s])/', (string) $variant->product?->tags) === 1
            || EngravedBeadFamilyMember::where('shopify_inventory_item_id', $variant->shopify_inventory_item_id)->exists();
    }

    public function approvedSource(Variant $variant): ?array
    {
        return collect(app(EngravedBeadProcurementContract::class)->export()['families'])
            ->first(fn ($source) => $source['source_product_id'] === $variant->product?->shopify_id
                && $source['source_variant_id'] === $variant->shopify_id && $source['source_inventory_item_id'] === $variant->shopify_inventory_item_id);
    }
}
