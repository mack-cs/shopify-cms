<?php

namespace App\Services\Procurement;

use App\Models\ChangeLog;
use App\Models\NewProductDraft;
use App\Models\ProcurementIncomingStock;
use App\Models\ProcurementSupplierOrder;
use App\Models\ProcurementSupplierOrderAmendment;
use App\Models\ProcurementSupplierOrderLine;
use App\Models\Variant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SupplierOrderService
{
    public function __construct(private readonly SupplierOrderSummaryService $summary) {}

    public function createForVariant(Variant $variant, string $orderNumber, mixed $quantity, mixed $eta, ?int $userId = null, string $source = 'cms', bool $allowExistingOrder = false): ProcurementSupplierOrderLine
    {
        $variant->loadMissing('product');
        if ($variant->product?->is_bundle === true) {
            throw ValidationException::withMessages(['sku' => 'Stack products cannot be added to procurement orders.']);
        }
        if (app(SupplierReceivingEligibility::class)->isBead($variant)) {
            app(SupplierReceivingEligibility::class)->assertVariant($variant);
        }

        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            throw ValidationException::withMessages(['order_number' => 'Order ID is required.']);
        }
        if (! is_numeric($quantity) || (int) $quantity <= 0 || (float) $quantity !== (float) (int) $quantity) {
            throw ValidationException::withMessages(['quantity_ordered' => 'Quantity must be a positive whole number.']);
        }
        try {
            $etaDate = $this->date((string) $eta)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['eta_date' => 'ETA must be a valid date.']);
        }

        $line = DB::transaction(function () use ($variant, $orderNumber, $quantity, $etaDate, $userId, $source, $allowExistingOrder): ProcurementSupplierOrderLine {
            $order = ProcurementSupplierOrder::query()->where('order_number', $orderNumber)->lockForUpdate()->first();
            if ($order && ! $allowExistingOrder) {
                throw ValidationException::withMessages(['order_number' => "Order ID {$orderNumber} already exists and cannot be uploaded as a new pending order."]);
            }
            $order ??= ProcurementSupplierOrder::query()->create([
                'uuid' => (string) Str::uuid(), 'order_number' => $orderNumber,
                'source' => $source, 'created_by' => $userId,
            ]);
            $existing = ProcurementSupplierOrderLine::query()->where('supplier_order_id', $order->id)->where('variant_id', $variant->id)->first();
            if ($existing) {
                throw ValidationException::withMessages(['order_number' => 'This order already contains this SKU.']);
            }
            $line = ProcurementSupplierOrderLine::query()->create([
                'supplier_order_id' => $order->id, 'variant_id' => $variant->id,
                'sku' => strtoupper(trim((string) $variant->sku)), 'quantity_ordered' => (int) $quantity,
                'eta_date' => $etaDate, 'status' => 'open', 'source' => $source,
            ]);
            $stock = $variant->procurementIncomingStock()->lockForUpdate()->first();
            if ($stock && (int) $stock->quantity_to_order > 0) {
                $previous = (int) $stock->quantity_to_order;
                $stock->update(['quantity_to_order' => 0]);
                ChangeLog::query()->create([
                    'import_id' => $variant->product?->import_id,
                    'product_id' => $variant->product_id,
                    'changed_by' => $userId,
                    'source' => $source.':order-created',
                    'model_type' => ProcurementIncomingStock::class,
                    'model_id' => $stock->id,
                    'field' => 'quantity_to_order',
                    'old_value' => (string) $previous,
                    'new_value' => '0',
                ]);
            }

            return $line;
        });
        $this->summary->refreshVariant($variant->fresh(['product', 'procurementIncomingStock']), $userId, $source);

        return $line;
    }

    public function createForDraft(NewProductDraft $draft, string $orderNumber, mixed $quantity, mixed $eta, ?int $userId = null, string $source = 'cms', bool $allowExistingOrder = false): ProcurementSupplierOrderLine
    {
        if ($draft->isBundleOrStack()) {
            throw ValidationException::withMessages(['sku' => 'Stack products cannot be added to procurement orders.']);
        }

        $sku = strtoupper(trim((string) ($draft->sku ?? '')));
        if ($sku === '') {
            throw ValidationException::withMessages(['sku' => 'Draft SKU is required.']);
        }

        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            throw ValidationException::withMessages(['order_number' => 'Order ID is required.']);
        }
        if (! is_numeric($quantity) || (int) $quantity <= 0 || (float) $quantity !== (float) (int) $quantity) {
            throw ValidationException::withMessages(['quantity_ordered' => 'Quantity must be a positive whole number.']);
        }
        try {
            $etaDate = $this->date((string) $eta)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['eta_date' => 'ETA must be a valid date.']);
        }

        return DB::transaction(function () use ($draft, $sku, $orderNumber, $quantity, $etaDate, $userId, $source, $allowExistingOrder): ProcurementSupplierOrderLine {
            $order = ProcurementSupplierOrder::query()->where('order_number', $orderNumber)->lockForUpdate()->first();
            if ($order && ! $allowExistingOrder) {
                throw ValidationException::withMessages(['order_number' => "Order ID {$orderNumber} already exists and cannot be uploaded as a new pending order."]);
            }
            $order ??= ProcurementSupplierOrder::query()->create([
                'uuid' => (string) Str::uuid(), 'order_number' => $orderNumber,
                'source' => $source, 'created_by' => $userId,
            ]);
            $existing = ProcurementSupplierOrderLine::query()
                ->where('supplier_order_id', $order->id)
                ->where('new_product_draft_id', $draft->id)
                ->first();
            if ($existing) {
                throw ValidationException::withMessages(['order_number' => 'This order already contains this SKU.']);
            }

            return ProcurementSupplierOrderLine::query()->create([
                'supplier_order_id' => $order->id,
                'variant_id' => null,
                'new_product_draft_id' => $draft->id,
                'sku' => $sku,
                'quantity_ordered' => (int) $quantity,
                'eta_date' => $etaDate,
                'status' => 'open',
                'source' => $source,
            ]);
        });
    }

    public function createFromRow(array $row, ?int $userId = null, string $source = 'csv'): ProcurementSupplierOrderLine
    {
        $sku = strtoupper(trim((string) ($row['sku'] ?? '')));
        $matches = Variant::query()->active()
            ->whereHas('product', fn ($query) => $query->procurementOrderEligible())
            ->whereRaw('UPPER(TRIM(sku)) = ?', [$sku])->with('product')->get();
        $drafts = NewProductDraft::query()
            ->whereIn(DB::raw('LOWER(TRIM(COALESCE(status, "")))'), ['active', 'draft'])
            ->whereRaw('UPPER(TRIM(sku)) = ?', [$sku])
            ->get()
            ->reject(fn (NewProductDraft $draft): bool => $draft->isBundleOrStack() || $this->draftMirrorsVariant($draft, $matches))
            ->values();
        $matchCount = $matches->count() + $drafts->count();
        if ($matchCount !== 1) {
            throw ValidationException::withMessages(['sku' => $matchCount === 0 ? "SKU {$sku} was not found." : "SKU {$sku} is ambiguous."]);
        }

        if ($matches->count() === 1) {
            return $this->createForVariant(
                $matches->first(), (string) ($row['order_id'] ?? ''),
                $row['quantity_ordered'] ?? null, $row['eta'] ?? null,
                $userId, $source, allowExistingOrder: true,
            );
        }

        return $this->createForDraft(
            $drafts->first(), (string) ($row['order_id'] ?? ''),
            $row['quantity_ordered'] ?? null, $row['eta'] ?? null,
            $userId, $source, allowExistingOrder: true,
        );
    }

    public function linkOpenLinesToMatchingVariant(string $sku): void
    {
        $sku = strtoupper(trim($sku));
        if ($sku === '') {
            return;
        }

        $variants = Variant::query()->active()
            ->whereHas('product', fn ($query) => $query->procurementOrderEligible())
            ->whereRaw('UPPER(TRIM(sku)) = ?', [$sku])
            ->get();
        if ($variants->count() !== 1) {
            return;
        }

        $variant = $variants->first();
        $linked = false;
        DB::transaction(function () use ($sku, $variant, &$linked): void {
            $lines = ProcurementSupplierOrderLine::query()
                ->where('status', 'open')
                ->whereNull('variant_id')
                ->whereRaw('UPPER(TRIM(sku)) = ?', [$sku])
                ->lockForUpdate()
                ->get();

            foreach ($lines as $line) {
                $alreadyOnVariant = ProcurementSupplierOrderLine::query()
                    ->where('supplier_order_id', $line->supplier_order_id)
                    ->where('variant_id', $variant->id)
                    ->where('id', '!=', $line->id)
                    ->exists();
                if ($alreadyOnVariant) {
                    continue;
                }

                $line->variant_id = $variant->id;
                $line->save();
                $linked = true;
            }
        });

        if ($linked) {
            $this->summary->refreshVariant($variant->fresh(['product', 'procurementIncomingStock']), null, 'cms:link-existing-order');
        }
    }

    public function amendLine(ProcurementSupplierOrderLine $line, array $data, ?int $userId = null, ?string $reason = null, ?string $expectedUpdatedAt = null): ProcurementSupplierOrderLine
    {
        return DB::transaction(function () use ($line, $data, $userId, $reason, $expectedUpdatedAt): ProcurementSupplierOrderLine {
            $locked = ProcurementSupplierOrderLine::query()->with('order')->lockForUpdate()->findOrFail($line->id);
            $this->guardFresh($locked, $expectedUpdatedAt);
            if ($locked->status !== 'open') {
                throw ValidationException::withMessages(['status' => 'Only open supplier order lines can be amended.']);
            }

            $changes = [];
            if (array_key_exists('quantity_ordered', $data)) {
                $quantity = $data['quantity_ordered'];
                if (! is_numeric($quantity) || (int) $quantity <= 0 || (float) $quantity !== (float) (int) $quantity) {
                    throw ValidationException::withMessages(['quantity_ordered' => 'Quantity must be a positive whole number.']);
                }
                $received = (int) $locked->receipts()->where('status', 'succeeded')->sum('quantity_received');
                if ((int) $quantity < $received) {
                    throw ValidationException::withMessages(['quantity_ordered' => "Quantity ordered cannot be less than {$received} already received."]);
                }
                if ((int) $locked->quantity_ordered !== (int) $quantity) {
                    $changes['quantity_ordered'] = [(string) $locked->quantity_ordered, (string) (int) $quantity];
                    $locked->quantity_ordered = (int) $quantity;
                }
            }
            if (array_key_exists('eta_date', $data)) {
                $eta = $data['eta_date'] ? $this->date((string) $data['eta_date'])->toDateString() : null;
                if (($locked->eta_date?->toDateString()) !== $eta) {
                    $changes['eta_date'] = [(string) ($locked->eta_date?->toDateString() ?? ''), (string) ($eta ?? '')];
                    $locked->eta_date = $eta;
                }
            }

            if ($changes === []) {
                return $locked;
            }

            $locked->updated_by = $userId;
            $locked->save();
            foreach ($changes as $field => [$old, $new]) {
                ProcurementSupplierOrderAmendment::query()->create([
                    'supplier_order_id' => $locked->supplier_order_id,
                    'supplier_order_line_id' => $locked->id,
                    'amended_by' => $userId,
                    'field' => $field,
                    'old_value' => $old,
                    'new_value' => $new,
                    'reason' => $reason,
                ]);
            }
            if ($locked->variant_id) {
                $this->summary->refreshVariant($locked->variant, $userId, 'cms:order-amended');
            }

            return $locked->fresh(['order', 'receipts']);
        });
    }

    public function cancelOutstanding(ProcurementSupplierOrderLine $line, ?int $userId = null, ?string $reason = null, ?string $expectedUpdatedAt = null, string $source = 'cms:order-cancelled'): ProcurementSupplierOrderLine
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required to cancel outstanding quantity.']);
        }

        return DB::transaction(function () use ($line, $userId, $reason, $expectedUpdatedAt, $source): ProcurementSupplierOrderLine {
            $locked = ProcurementSupplierOrderLine::query()->with('order')->lockForUpdate()->findOrFail($line->id);
            $this->guardFresh($locked, $expectedUpdatedAt);
            if ($locked->status !== 'open') {
                throw ValidationException::withMessages(['status' => 'Only open supplier order lines can be cancelled.']);
            }
            if ($locked->quantity_staged > 0 || $locked->quantity_uncertain > 0) {
                throw ValidationException::withMessages(['status' => 'A receipt is still pending, processing, or waiting for manual review. Resolve it before cancelling outstanding quantity.']);
            }

            $received = (int) $locked->receipts()->where('status', 'succeeded')->sum('quantity_received');
            $outstanding = max(0, (int) $locked->quantity_ordered - $received);
            if ($outstanding <= 0) {
                throw ValidationException::withMessages(['status' => 'This line has no outstanding quantity to cancel.']);
            }

            $previousStatus = (string) $locked->status;
            $locked->forceFill([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'updated_by' => $userId,
            ])->save();

            foreach ([
                'status' => [$previousStatus, 'cancelled'],
                'quantity_outstanding' => [(string) $outstanding, '0'],
            ] as $field => [$old, $new]) {
                ProcurementSupplierOrderAmendment::query()->create([
                    'supplier_order_id' => $locked->supplier_order_id,
                    'supplier_order_line_id' => $locked->id,
                    'amended_by' => $userId,
                    'field' => $field,
                    'old_value' => $old,
                    'new_value' => $new,
                    'reason' => $reason,
                ]);
            }

            if ($locked->variant_id) {
                $this->summary->refreshVariant($locked->variant, $userId, $source);
            }

            return $locked->fresh(['order', 'receipts']);
        });
    }

    private function guardFresh(ProcurementSupplierOrderLine $line, ?string $expectedUpdatedAt): void
    {
        if ($expectedUpdatedAt === null || trim($expectedUpdatedAt) === '') {
            return;
        }

        $actual = $line->updated_at?->clone()->timezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
        try {
            $expected = Carbon::parse($expectedUpdatedAt)->timezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'eta_date' => 'This purchase order line could not be verified. Refresh the page and try again.',
            ]);
        }

        if ($actual !== $expected) {
            throw ValidationException::withMessages([
                'eta_date' => 'This purchase order line was updated by someone else. Refresh the page and try again.',
            ]);
        }
    }

    private function draftMirrorsVariant(NewProductDraft $draft, $variants): bool
    {
        return $variants->contains(function (Variant $variant) use ($draft, $variants): bool {
            $product = $variant->product;

            return (filled($draft->shopify_id) && $draft->shopify_id === $product?->shopify_id)
                || (filled($draft->handle) && $draft->handle === $product?->handle)
                || ($draft->origin === NewProductDraft::ORIGIN_PRODUCT_MIRROR && $variants->count() === 1);
        });
    }

    private function date(string $value): Carbon
    {
        $value = trim($value);
        if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $value)) {
            $date = Carbon::createFromFormat('!d/m/Y', $value);
            $errors = \DateTimeImmutable::getLastErrors();
            if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
                throw new \InvalidArgumentException;
            }

            return $date;
        }

        return Carbon::parse($value);
    }
}
