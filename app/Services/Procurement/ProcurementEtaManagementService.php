<?php

namespace App\Services\Procurement;

use App\Jobs\PublishOperationalProcurementRowsJob;
use App\Models\ChangeLog;
use App\Models\ProcurementSupplierOrder;
use App\Models\ProcurementSupplierOrderAmendment;
use App\Models\ProcurementSupplierOrderLine;
use App\Models\Product;
use App\Models\User;
use App\Services\GoogleSheets\ProcurementSheetSyncService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class ProcurementEtaManagementService
{
    public const SOURCE = 'eta_management';

    public function __construct(
        private readonly ProcurementEtaAttentionService $attention,
        private readonly SupplierOrderService $orders,
        private readonly ProcurementSheetSyncService $sheets,
        private readonly NextEtaDateSyncService $nextEta,
    ) {}

    /**
     * @param  array<int, string>  $expectedUpdatedAt
     * @return array<string, mixed>
     */
    public function updateEta(User $user, array $lineIds, string $date, array $expectedUpdatedAt, bool $confirmed, bool $expandToOrder, bool $copySavedDate = false): array
    {
        $this->assertUser($user);
        $copyingSavedDate = $copySavedDate;
        try {
            $date = $this->attentionDate($date, $copyingSavedDate);
            $lines = $this->lockedTargets($lineIds, $expandToOrder);
            if ($copyingSavedDate && $this->dateIsPast($date) && ! $lines->contains(fn (ProcurementSupplierOrderLine $line): bool => $line->eta_date?->format('Y-m-d') === $date)) {
                throw ValidationException::withMessages(['eta_date' => 'The new ETA cannot be in the past.']);
            }
        } catch (ValidationException $exception) {
            return $this->result(false, false, $this->validationMessage($exception), null, false);
        }

        $changed = $lines->filter(fn (ProcurementSupplierOrderLine $line): bool => $line->eta_date?->format('Y-m-d') !== $date)->values();
        if ($changed->isEmpty()) {
            return $this->result(true, false, 'Every listed line already has that ETA. Enter a different date to update them. Shopify was not contacted.', null, false);
        }
        if ($lines->count() > 1 && ! $confirmed) {
            return $this->preview('eta', $lines, $date, $expandToOrder);
        }
        if ($confirmed && $missing = $this->missingToken($lines, $expectedUpdatedAt)) {
            return $missing;
        }

        $before = $this->snapshot($changed);
        try {
            DB::transaction(function () use ($changed, $date, $user, $expectedUpdatedAt): void {
                foreach ($changed as $line) {
                    $this->orders->amendLine(
                        $line,
                        ['eta_date' => $date],
                        (int) $user->id,
                        'ETA Management',
                        $expectedUpdatedAt[$line->id] ?? $expectedUpdatedAt[(string) $line->id] ?? null,
                    );
                }
            });
        } catch (ValidationException $exception) {
            return $this->result(false, false, $this->validationMessage($exception), null, false);
        } catch (\Throwable $exception) {
            if (! $this->datesMatch($changed, $date)) {
                throw $exception;
            }
            Log::error('Procurement ETA was saved but a follow-up step failed.', [
                'line_ids' => $changed->modelKeys(),
                'error' => $exception->getMessage(),
            ]);
        }

        return $this->finishEta($user, $before, $date, $lines->count() > 1);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelOutstanding(User $user, int $lineId, string $reason, string $expectedUpdatedAt, bool $confirmed): array
    {
        $this->assertUser($user);
        $reason = trim($reason);
        if ($reason === '') {
            return $this->result(false, false, 'A reason is required to cancel outstanding quantity.', null, false);
        }

        try {
            $line = $this->findOpenLine($lineId);
        } catch (ValidationException $exception) {
            return $this->result(false, false, $this->validationMessage($exception), null, false);
        }
        if (! $confirmed) {
            return $this->preview('cancel', collect([$line]), null, false, $reason);
        }
        if (trim($expectedUpdatedAt) === '') {
            return $this->result(false, false, 'Refresh the page and review the outstanding quantity before cancelling.', null, false);
        }

        $before = $this->snapshot(collect([$line]));
        $order = $line->order()->with('lines')->first();
        $previousOrderStatus = $order instanceof ProcurementSupplierOrder ? $this->attention->orderStatus($order) : null;
        try {
            $this->orders->cancelOutstanding($line, (int) $user->id, $reason, $expectedUpdatedAt, self::SOURCE);
        } catch (ValidationException $exception) {
            return $this->result(false, false, $this->validationMessage($exception), null, false);
        } catch (\Throwable $exception) {
            $fresh = $line->fresh();
            if ($fresh?->status !== 'cancelled') {
                throw $exception;
            }
            Log::error('Outstanding quantity was cancelled but a follow-up step failed.', [
                'line_id' => $line->id,
                'error' => $exception->getMessage(),
            ]);
        }

        $fresh = $line->fresh(['order.lines', 'variant.product']);
        $this->auditCancellation($user, $before[$line->id], $fresh, $reason, $previousOrderStatus);
        $shopify = $this->shopifyOutcome($fresh?->variant?->product, $before[$line->id]['sync_status'] ?? null, $user);
        $warnings = $this->publishSheets($fresh?->variant_id ? [(int) $fresh->variant_id] : []);

        return $this->result(
            true,
            false,
            'Outstanding quantity cancelled for '.$before[$line->id]['sku'].' on '.$before[$line->id]['order_number'].'. Physical stock and receiving history were not changed. '.$shopify['message'],
            $shopify,
            false,
            $warnings,
        );
    }

    /**
     * @param  array<int, string>  $expectedUpdatedAt
     * @return array<string, mixed>
     */
    public function closeOrder(User $user, int $orderId, string $reason, array $expectedUpdatedAt, bool $confirmed): array
    {
        $this->assertUser($user);
        $order = ProcurementSupplierOrder::query()->with('lines')->find($orderId);
        if (! $order instanceof ProcurementSupplierOrder) {
            return $this->result(false, false, 'That purchase order could not be found.', null, false);
        }

        $lines = $this->attention->allOutstandingLinesForOrder($orderId);
        if ($lines->isEmpty()) {
            return $this->result(true, false, 'This purchase order has no outstanding quantity to close.', null, false);
        }

        $reason = trim($reason);
        if ($reason === '') {
            return $this->result(false, false, 'A reason is required to close a purchase order with outstanding quantity.', null, false);
        }
        if (! $confirmed) {
            return $this->preview('close', $lines, null, true, $reason);
        }

        foreach ($lines as $line) {
            $expected = $expectedUpdatedAt[$line->id] ?? $expectedUpdatedAt[(string) $line->id] ?? null;
            if ($expected === null) {
                return $this->result(false, false, 'The purchase order changed. Review the outstanding quantities and try again.', null, false);
            }
        }

        $previousStatus = $this->attention->orderStatus($order->fresh('lines'));
        $before = $this->snapshot($lines);
        try {
            DB::transaction(function () use ($lines, $user, $reason, $expectedUpdatedAt): void {
                foreach ($lines as $line) {
                    $this->orders->cancelOutstanding(
                        $line,
                        (int) $user->id,
                        $reason,
                        $expectedUpdatedAt[$line->id] ?? $expectedUpdatedAt[(string) $line->id] ?? null,
                        self::SOURCE,
                    );
                }
            });
        } catch (ValidationException $exception) {
            return $this->result(false, false, $this->validationMessage($exception), null, false);
        } catch (\Throwable $exception) {
            $stillOpen = $lines->contains(fn (ProcurementSupplierOrderLine $line): bool => $line->fresh()?->status !== 'cancelled');
            if ($stillOpen) {
                throw $exception;
            }
            Log::error('Purchase order closure was saved but a follow-up step failed.', [
                'order_id' => $order->id,
                'error' => $exception->getMessage(),
            ]);
        }

        $order->refresh()->load('lines');
        $nextStatus = $this->attention->orderStatus($order);
        $this->auditClosure($user, $order, $previousStatus, $nextStatus, $reason, $before);
        $shopifyMessages = [];
        $confirmedShopify = true;
        $variantIds = [];
        foreach ($before as $lineId => $snapshot) {
            $fresh = ProcurementSupplierOrderLine::query()->with('variant.product')->find($lineId);
            $outcome = $this->shopifyOutcome($fresh?->variant?->product, $snapshot['sync_status'] ?? null, $user);
            $shopifyMessages[] = $snapshot['sku'].': '.$outcome['message'];
            $confirmedShopify = $confirmedShopify && $outcome['confirmed'];
            if ($fresh?->variant_id) {
                $variantIds[] = (int) $fresh->variant_id;
            }
        }
        $warnings = $this->publishSheets($variantIds);
        ProcurementSupplierOrderAmendment::query()->create([
            'supplier_order_id' => $order->id,
            'supplier_order_line_id' => null,
            'amended_by' => $user->id,
            'field' => 'status',
            'old_value' => $previousStatus,
            'new_value' => $nextStatus,
            'reason' => $reason,
        ]);

        return $this->result(
            true,
            false,
            'Purchase order '.($order->order_number ?: '#'.$order->id).' is now '.$nextStatus.'. Outstanding quantities were cancelled without changing physical stock. '.implode(' ', $shopifyMessages),
            ['confirmed' => $confirmedShopify, 'status' => $confirmedShopify ? 'synced' : 'pending', 'message' => implode(' ', $shopifyMessages)],
            false,
            $warnings,
        );
    }

    /**
     * @param  Collection<int, ProcurementSupplierOrderLine>  $lines
     * @param  array<int, string>  $expectedUpdatedAt
     * @return array<string, mixed>|null
     */
    private function missingToken(Collection $lines, array $expectedUpdatedAt): ?array
    {
        foreach ($lines as $line) {
            $token = $expectedUpdatedAt[$line->id] ?? $expectedUpdatedAt[(string) $line->id] ?? null;
            if ($token === null || trim((string) $token) === '') {
                return $this->result(false, false, 'Refresh the page and review the lines before saving.', null, false);
            }
        }

        return null;
    }

    private function assertUser(?User $user): void
    {
        abort_unless(ProcurementEtaPermission::allows($user), 403);
    }

    private function attentionDate(string $date, bool $allowPast = false): string
    {
        $text = trim($date);
        if ($text === '') {
            throw ValidationException::withMessages(['eta_date' => 'Enter a valid ETA.']);
        }

        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
                $parsed = Carbon::createFromFormat('!Y-m-d', $text, $this->attention->timezone());
            } elseif (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $text) === 1) {
                $parsed = Carbon::createFromFormat('!d/m/Y', $text, $this->attention->timezone());
            } else {
                $parsed = false;
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if ($parsed === false || (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))) {
                throw new \InvalidArgumentException;
            }
        } catch (\Throwable) {
            throw ValidationException::withMessages(['eta_date' => 'Enter a valid ETA.']);
        }

        $parsed = $parsed->startOfDay();
        if (! $allowPast && $parsed->lt($this->attention->today())) {
            throw ValidationException::withMessages(['eta_date' => 'The new ETA cannot be in the past.']);
        }

        return $parsed->toDateString();
    }

    private function dateIsPast(string $date): bool
    {
        $parsed = Carbon::createFromFormat('!Y-m-d', $date, $this->attention->timezone());

        return $parsed instanceof Carbon && $parsed->startOfDay()->lt($this->attention->today());
    }

    /**
     * @param  array<int, int|string>  $lineIds
     * @return Collection<int, ProcurementSupplierOrderLine>
     */
    private function lockedTargets(array $lineIds, bool $expandToOrder): Collection
    {
        $ids = collect($lineIds)->map(fn (mixed $id): int => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            throw ValidationException::withMessages(['eta_date' => 'Select at least one purchase order line.']);
        }

        $lines = ProcurementSupplierOrderLine::query()->with(['order', 'variant.product'])->whereIn('id', $ids->all())->get();
        if ($lines->count() !== $ids->count()) {
            throw ValidationException::withMessages(['eta_date' => 'A selected purchase order line could not be found. Refresh and try again.']);
        }
        if ($expandToOrder) {
            $orderIds = $lines->pluck('supplier_order_id')->unique();
            if ($orderIds->count() !== 1) {
                throw ValidationException::withMessages(['eta_date' => 'Choose lines from one purchase order to update the whole order.']);
            }
            $lines = $this->attention->outstandingLinesForOrder((int) $orderIds->first());
        }

        foreach ($lines as $line) {
            if ($line->status !== 'open' || $line->quantity_outstanding <= 0) {
                throw ValidationException::withMessages(['eta_date' => 'Only open lines with outstanding quantity can be updated.']);
            }
        }

        return $lines->values();
    }

    private function findOpenLine(int $lineId): ProcurementSupplierOrderLine
    {
        $line = ProcurementSupplierOrderLine::query()->with(['order', 'variant.product'])->find($lineId);
        if (! $line instanceof ProcurementSupplierOrderLine || $line->status !== 'open' || $line->quantity_outstanding <= 0) {
            throw ValidationException::withMessages(['status' => 'That outstanding line is no longer open. Refresh and try again.']);
        }

        return $line;
    }

    /**
     * @param  Collection<int, ProcurementSupplierOrderLine>  $lines
     * @return array<string, mixed>
     */
    private function preview(string $action, Collection $lines, ?string $date, bool $wholeOrder, ?string $reason = null): array
    {
        $rows = $lines->map(fn (ProcurementSupplierOrderLine $line): array => $this->attention->present($line))->values()->all();
        $orderNumbers = collect($rows)->pluck('order_number')->unique()->implode(', ');
        $shownDate = $date === null ? 'this ETA' : Carbon::createFromFormat('!Y-m-d', $date, $this->attention->timezone())->format('d/m/Y');
        $message = match ($action) {
            'cancel' => 'Cancel '.$rows[0]['outstanding'].' outstanding for '.$rows[0]['sku'].' on '.$rows[0]['order_number'].'. Physical stock will not change, and other products on this purchase order will stay open.',
            'close' => 'Close '.$orderNumbers.' by cancelling the outstanding quantity on the '.count($rows).' line(s) listed below, including archived products. Received lines stay in the receiving history. Physical stock will not change. Lines that are not listed will not be cancelled.',
            default => $wholeOrder
                ? count($rows).' outstanding Active or Draft line(s) on '.$orderNumbers.' will use '.$shownDate.'. Archived products stay on the purchase order workflow and are left unchanged.'
                : count($rows).' selected order line(s) will use '.$shownDate.'. Unselected lines, including other products on the same purchase orders, keep their current ETAs.',
        };

        return $this->result(false, true, $message, null, false, [], [
            'action' => $action,
            'date' => $date,
            'reason' => $reason,
            'whole_order' => $wholeOrder,
            'rows' => $rows,
        ]);
    }

    /**
     * @param  Collection<int, ProcurementSupplierOrderLine>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function snapshot(Collection $lines): array
    {
        $snapshot = [];
        foreach ($lines as $line) {
            $line->loadMissing(['order', 'variant.product']);
            $snapshot[(int) $line->id] = [
                'sku' => (string) $line->sku,
                'order_number' => (string) ($line->order?->order_number ?? ''),
                'order_id' => (int) $line->supplier_order_id,
                'product_id' => $line->variant?->product_id,
                'import_id' => $line->variant?->product?->import_id,
                'eta' => $line->eta_date?->format('Y-m-d') ?? '',
                'outstanding' => (int) $line->quantity_outstanding,
                'ordered' => (int) $line->quantity_ordered,
                'received' => (int) $line->quantity_received,
                'status' => (string) $line->status,
                'sync_status' => $line->variant?->product?->next_eta_date_sync_status,
            ];
        }

        return $snapshot;
    }

    /**
     * @param  array<int, array<string, mixed>>  $before
     * @return array<string, mixed>
     */
    private function finishEta(User $user, array $before, string $date, bool $multiple): array
    {
        $messages = [];
        $confirmed = true;
        $variantIds = [];
        foreach ($before as $lineId => $snapshot) {
            $fresh = ProcurementSupplierOrderLine::query()->with(['order', 'variant.product'])->find($lineId);
            $this->writeChange($user, $fresh, $snapshot, 'eta_date', (string) $snapshot['eta'], $date);
            $this->writeChange($user, $fresh, $snapshot, 'purchase_order_line', $snapshot['order_number'].' / '.$snapshot['sku'], $snapshot['order_number'].' / '.$snapshot['sku']);
            $outcome = $this->shopifyOutcome($fresh?->variant?->product, $snapshot['sync_status'] ?? null, $user);
            $messages[] = $snapshot['sku'].' on '.$snapshot['order_number'].': '.$outcome['message'];
            $confirmed = $confirmed && $outcome['confirmed'];
            if ($fresh?->variant_id) {
                $variantIds[] = (int) $fresh->variant_id;
            }
        }
        $warnings = $this->publishSheets($variantIds);
        $scope = $multiple
            ? 'The selected lines were updated. Unselected products were left unchanged.'
            : 'Only this purchase order line was updated. Other products on the purchase order were left unchanged.';

        return $this->result(true, false, $scope.' '.implode(' ', $messages), [
            'confirmed' => $confirmed,
            'status' => $confirmed ? NextEtaDateSyncService::STATUS_SYNCED : 'pending',
            'message' => implode(' ', $messages),
        ], false, $warnings);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function auditCancellation(User $user, array $snapshot, ?ProcurementSupplierOrderLine $fresh, string $reason, ?string $previousOrderStatus): void
    {
        $this->writeChange($user, $fresh, $snapshot, 'quantity_outstanding', (string) $snapshot['outstanding'], '0');
        $this->writeChange($user, $fresh, $snapshot, 'status', (string) $snapshot['status'], 'cancelled');
        $this->writeChange($user, $fresh, $snapshot, 'cancellation_reason', '', $reason);
        $this->writeChange($user, $fresh, $snapshot, 'purchase_order_line', $snapshot['order_number'].' / '.$snapshot['sku'], $snapshot['order_number'].' / '.$snapshot['sku']);
        if ($previousOrderStatus !== null && $fresh?->order) {
            $next = $this->attention->orderStatus($fresh->order->fresh('lines'));
            $this->writeChange($user, $fresh, $snapshot, 'purchase_order_status', $previousOrderStatus, $next);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $before
     */
    private function auditClosure(User $user, ProcurementSupplierOrder $order, string $previousStatus, string $nextStatus, string $reason, array $before): void
    {
        foreach ($before as $lineId => $snapshot) {
            $fresh = ProcurementSupplierOrderLine::query()->with('variant.product')->find($lineId);
            $this->writeChange($user, $fresh, $snapshot, 'quantity_outstanding', (string) $snapshot['outstanding'], '0');
            $this->writeChange($user, $fresh, $snapshot, 'status', (string) $snapshot['status'], (string) ($fresh?->status ?? 'cancelled'));
            $this->writeChange($user, $fresh, $snapshot, 'purchase_order_status', $previousStatus, $nextStatus);
            $this->writeChange($user, $fresh, $snapshot, 'closure_reason', '', $reason);
        }
        ChangeLog::query()->create([
            'changed_by' => $user->id,
            'source' => self::SOURCE,
            'model_type' => ProcurementSupplierOrder::class,
            'model_id' => $order->id,
            'field' => 'purchase_order_status',
            'old_value' => $previousStatus,
            'new_value' => $nextStatus.' | '.$reason,
        ]);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function writeChange(User $user, ?ProcurementSupplierOrderLine $line, array $snapshot, string $field, string $old, string $new): void
    {
        ChangeLog::query()->create([
            'import_id' => $snapshot['import_id'] ?? null,
            'product_id' => $snapshot['product_id'] ?? null,
            'changed_by' => $user->id,
            'source' => self::SOURCE,
            'model_type' => ProcurementSupplierOrderLine::class,
            'model_id' => $line?->id,
            'field' => $field,
            'old_value' => $old,
            'new_value' => $new,
        ]);
    }

    /**
     * @return array{confirmed:bool,status:string,message:string}
     */
    private function shopifyOutcome(?Product $product, ?string $previousStatus, User $user): array
    {
        if (! $product instanceof Product) {
            return ['confirmed' => false, 'status' => 'unmapped', 'message' => 'Shopify was not updated because the line has no product.'];
        }

        $product->refresh();
        if (! $this->nextEta->enabled()) {
            $status = 'disabled';
            $message = 'Procurement was saved. Shopify synchronisation is turned off, so the metafield was not updated.';
        } elseif ($product->next_eta_date_sync_status === NextEtaDateSyncService::STATUS_SYNCED) {
            $status = NextEtaDateSyncService::STATUS_SYNCED;
            $message = 'Shopify confirmed the Next ETA Date.';
        } elseif ($product->next_eta_date_sync_status === NextEtaDateSyncService::STATUS_FAILED) {
            $status = NextEtaDateSyncService::STATUS_FAILED;
            $message = 'Procurement was saved. Shopify synchronisation failed and can be retried. It has not been confirmed.';
        } elseif ($product->next_eta_date_sync_status === NextEtaDateSyncService::STATUS_UNMAPPED) {
            $status = NextEtaDateSyncService::STATUS_UNMAPPED;
            $message = 'Procurement was saved. The product has no Shopify ID, so the metafield was not updated.';
        } else {
            $status = NextEtaDateSyncService::STATUS_PENDING;
            $message = 'Procurement was saved. Shopify synchronisation is queued and has not been confirmed.';
        }

        ChangeLog::query()->create([
            'import_id' => $product->import_id,
            'product_id' => $product->id,
            'changed_by' => $user->id,
            'source' => self::SOURCE,
            'model_type' => Product::class,
            'model_id' => $product->id,
            'field' => 'shopify_next_eta_sync',
            'old_value' => (string) ($previousStatus ?? ''),
            'new_value' => $status.($product->next_eta_date_sync_error ? ': '.$product->next_eta_date_sync_error : ''),
        ]);

        return [
            'confirmed' => $status === NextEtaDateSyncService::STATUS_SYNCED,
            'status' => $status,
            'message' => $message,
        ];
    }

    /**
     * @param  array<int, int>  $variantIds
     * @return array<int, string>
     */
    private function publishSheets(array $variantIds): array
    {
        $variantIds = array_values(array_unique(array_filter($variantIds)));
        if ($variantIds === [] || ! $this->sheets->enabled()) {
            return [];
        }

        PublishOperationalProcurementRowsJob::dispatch($variantIds)
            ->onQueue((string) config('procurement.queue', 'procurement'));

        return [];
    }

    /**
     * @param  Collection<int, ProcurementSupplierOrderLine>  $lines
     */
    private function datesMatch(Collection $lines, string $date): bool
    {
        foreach ($lines as $line) {
            if ($line->fresh()?->eta_date?->format('Y-m-d') !== $date) {
                return false;
            }
        }

        return true;
    }

    private function validationMessage(ValidationException $exception): string
    {
        return $exception->validator->errors()->first() ?: $exception->getMessage();
    }

    /**
     * @param  array<string, mixed>|null  $shopify
     * @param  array<int, string>  $warnings
     * @param  array<string, mixed>|null  $pending
     * @return array<string, mixed>
     */
    private function result(bool $saved, bool $requiresConfirmation, string $message, ?array $shopify, bool $shopifyConfirmed, array $warnings = [], ?array $pending = null): array
    {
        return [
            'saved' => $saved,
            'requires_confirmation' => $requiresConfirmation,
            'message' => $message,
            'shopify' => $shopify,
            'shopify_confirmed' => $shopify['confirmed'] ?? $shopifyConfirmed,
            'warnings' => $warnings,
            'pending' => $pending,
        ];
    }
}
