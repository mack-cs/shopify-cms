<?php

namespace App\Services\ManualStock;

use App\Filament\Resources\ManualStockTransactionResource;
use App\Mail\ManualStockOrderAttentionMail;
use App\Mail\ManualStockOrderCompletedMail;
use App\Models\ManualStockTransaction;
use App\Models\ManualStockTransactionImpact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class ManualStockOrderNotifier
{
    public function sendIfCompleted(ManualStockTransaction $transaction): bool
    {
        try {
            return DB::transaction(function () use ($transaction): bool {
                $locked = ManualStockTransaction::query()->lockForUpdate()->find($transaction->id);
                if (! $locked instanceof ManualStockTransaction || $locked->completion_notified_at !== null) {
                    return false;
                }
                if (! $this->eligible($locked)) {
                    return false;
                }

                $locked->load(['creator', 'items', 'impacts']);
                $email = trim((string) ($locked->creator?->email ?? ''));
                if (! filter_var($email, FILTER_VALIDATE_EMAIL) || $locked->creator === null) {
                    $this->recordFailure($locked, 'The order creator does not have a valid email address.');

                    return false;
                }

                $negativeRows = $this->negativeRows($locked);
                try {
                    $pending = Mail::to($email);
                    $copies = $this->copyRecipients($email);
                    if ($copies !== []) {
                        $pending->cc($copies);
                    }
                    $pending->send(new ManualStockOrderCompletedMail(
                        $locked,
                        $locked->creator,
                        $negativeRows,
                        $this->orderUrl($locked),
                        $locked->items->count(),
                        (int) $locked->items->sum('quantity'),
                    ));
                } catch (Throwable $exception) {
                    $this->recordFailure($locked, $exception->getMessage());

                    return false;
                }

                $locked->update([
                    'completion_notified_at' => now(),
                    'completion_notification_error' => null,
                ]);

                return true;
            });
        } catch (Throwable $exception) {
            Log::error('Manual order completion email could not be recorded.', [
                'manual_stock_transaction_id' => $transaction->id,
                'exception' => $exception,
            ]);

            return false;
        }
    }

    public function sendIfAttentionRequired(ManualStockTransaction $transaction): bool
    {
        try {
            return DB::transaction(function () use ($transaction): bool {
                $locked = ManualStockTransaction::query()->lockForUpdate()->find($transaction->id);
                if (! $locked instanceof ManualStockTransaction || ! $this->attentionEligible($locked)) {
                    return false;
                }
                $locked->load(['creator', 'impacts']);
                $fingerprint = $this->attentionFingerprint($locked);
                if ($locked->attention_notification_fingerprint === $fingerprint) {
                    return false;
                }
                $email = trim((string) ($locked->creator?->email ?? ''));
                if (! filter_var($email, FILTER_VALIDATE_EMAIL) || $locked->creator === null) {
                    Log::error('Manual order attention email was not sent.', [
                        'manual_stock_transaction_id' => $locked->id,
                        'error' => 'The order creator does not have a valid email address.',
                    ]);

                    return false;
                }
                $progress = $locked->deductionProgress();
                try {
                    Mail::to($email)->send(new ManualStockOrderAttentionMail(
                        $locked,
                        $locked->creator,
                        $this->orderUrl($locked),
                        $progress['completed'],
                        $progress['total'] - $progress['completed'],
                        (string) ($locked->last_error ?: $locked->workflowLabel()),
                    ));
                } catch (Throwable $exception) {
                    Log::error('Manual order attention email failed.', [
                        'manual_stock_transaction_id' => $locked->id,
                        'error' => $exception->getMessage(),
                    ]);

                    return false;
                }
                $locked->update([
                    'attention_notified_at' => now(),
                    'attention_notification_fingerprint' => $fingerprint,
                ]);

                return true;
            });
        } catch (Throwable $exception) {
            Log::error('Manual order attention email could not be recorded.', [
                'manual_stock_transaction_id' => $transaction->id,
                'exception' => $exception,
            ]);

            return false;
        }
    }

    private function attentionEligible(ManualStockTransaction $transaction): bool
    {
        if ($transaction->is_historical || $transaction->processing_mode === ManualStockTransaction::MODE_HISTORICAL) {
            return false;
        }
        if ($transaction->inventory_update_status === 'throttled') {
            return false;
        }
        if ($transaction->isDeferred() && $transaction->inventory_update_status === 'pending') {
            return false;
        }

        return in_array($transaction->status, ['failed', 'partially_failed', 'needs_attention'], true);
    }

    private function attentionFingerprint(ManualStockTransaction $transaction): string
    {
        $lines = $transaction->impacts
            ->sortBy('id')
            ->map(fn (ManualStockTransactionImpact $impact): string => $impact->id.'|'.$impact->status.'|'.(string) $impact->error_message)
            ->implode("\n");

        return hash('sha256', $transaction->status.'|'.$transaction->inventory_update_status.'|'.(string) $transaction->last_error."\n".$lines);
    }

    private function eligible(ManualStockTransaction $transaction): bool
    {
        return $transaction->status === 'completed'
            && $transaction->inventory_update_status === 'completed'
            && ! $transaction->is_historical
            && $transaction->processing_mode !== ManualStockTransaction::MODE_HISTORICAL;
    }

    /**
     * Confirmed Shopify quantities only. Projected remaining stock is not used.
     *
     * @return list<array{sku: string, product: string, previous: int, deducted: int, current: int}>
     */
    private function negativeRows(ManualStockTransaction $transaction): array
    {
        return $transaction->impacts
            ->filter(function (ManualStockTransactionImpact $impact): bool {
                if ($impact->status !== 'completed') {
                    return false;
                }
                if ($impact->on_hand_after !== null && (int) $impact->on_hand_after < 0) {
                    return true;
                }

                return $impact->available_after !== null && (int) $impact->available_after < 0;
            })
            ->map(function (ManualStockTransactionImpact $impact): array {
                $onHandNegative = $impact->on_hand_after !== null && (int) $impact->on_hand_after < 0;

                return [
                    'sku' => (string) $impact->sku,
                    'product' => (string) $impact->product_title,
                    'previous' => (int) ($onHandNegative ? $impact->on_hand_before : $impact->available_before),
                    'deducted' => (int) $impact->quantity_required,
                    'current' => (int) ($onHandNegative ? $impact->on_hand_after : $impact->available_after),
                ];
            })
            ->sortBy('sku')
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function copyRecipients(string $primary): array
    {
        $configured = config('inventory_monitor.notification_cc');
        $addresses = is_array($configured) && $configured !== []
            ? $configured
            : explode(',', (string) config('inventory_monitor.recipient'));

        return collect($addresses)
            ->map(fn ($email): string => trim((string) $email))
            ->filter(fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) && strcasecmp($email, $primary) !== 0)
            ->unique(fn (string $email): string => strtolower($email))
            ->values()
            ->all();
    }

    private function orderUrl(ManualStockTransaction $transaction): string
    {
        return ManualStockTransactionResource::getUrl('view', ['record' => $transaction]);
    }

    private function recordFailure(ManualStockTransaction $transaction, string $message): void
    {
        $transaction->update(['completion_notification_error' => $message]);
        Log::error('Manual order completion email failed.', [
            'manual_stock_transaction_id' => $transaction->id,
            'error' => $message,
        ]);
    }
}
