<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ManualStockTransaction extends Model
{
    public const TYPES = ['direct_order' => 'Direct Order', 'complimentary' => 'Complimentary / Given Away', 'internal_use' => 'Internal Use', 'other' => 'Other'];

    public const MODE_PROCESS = 'process_inventory';

    public const MODE_DEFERRED = 'defer_inventory';

    public const MODE_HISTORICAL = 'historical';

    public const PROCESSING_OPTIONS = [
        self::MODE_PROCESS => 'Update CMS and deduct Shopify inventory',
        self::MODE_DEFERRED => 'Update CMS only – deduct Shopify inventory later',
        self::MODE_HISTORICAL => 'Historical record – inventory already deducted outside the CMS',
    ];

    public const ON_HAND_BLOCKED = 'The requested deduction exceeds the current on-hand inventory in Shopify. Shopify does not permit this deduction because it would result in negative on-hand inventory. Please verify the physical stock and correct any inventory discrepancies in Shopify before proceeding.';

    public const OVERRIDE_CONFIRMATION = 'Yes, I confirm that physical stock is available and authorise the full deduction, resulting in negative Shopify inventory.';

    public const OVERRIDE_REQUIRED = 'Please confirm that you authorise negative inventory before continuing.';

    protected $guarded = [];

    protected $casts = [
        'transaction_date' => 'date',
        'is_historical' => 'boolean',
        'processed_at' => 'datetime',
        'inventory_override_authorised' => 'boolean',
        'inventory_override_authorised_at' => 'datetime',
        'inventory_override_snapshot' => 'array',
        'completion_notified_at' => 'datetime',
        'deduction_heartbeat_at' => 'datetime',
        'attention_notified_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $record): void {
            $record->created_by ??= auth()->id();
            $record->is_historical = $record->processing_mode === self::MODE_HISTORICAL;
        });
        static::saving(function (self $record): void {
            $record->is_historical = $record->processing_mode === self::MODE_HISTORICAL;
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(ManualStockTransactionItem::class);
    }

    public function impacts(): HasMany
    {
        return $this->hasMany(ManualStockTransactionImpact::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function overrideAuthoriser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inventory_override_authorised_by');
    }

    public function isDeferred(): bool
    {
        return $this->processing_mode === self::MODE_DEFERRED;
    }

    public function workflowLabel(): string
    {
        if ($this->is_historical || $this->processing_mode === self::MODE_HISTORICAL) {
            return 'Historical transaction';
        }

        if ($this->inventory_update_status === 'unverified') {
            return 'Shopify inventory could not be verified';
        }

        if ($this->inventory_update_status === 'throttled') {
            return 'Waiting for Shopify API capacity';
        }

        if ($this->status === 'queued') {
            return 'Queued for Shopify deduction';
        }

        if ($this->status === 'processing') {
            return 'Shopify deduction in progress';
        }

        if ($this->inventory_update_status === 'pending' || ($this->isDeferred() && in_array($this->status, ['draft', 'ready'], true))) {
            return 'Pending Shopify deduction';
        }

        return match ($this->status) {
            'completed' => 'Successfully completed Shopify deduction',
            'failed' => 'Failed Shopify deduction',
            'partially_failed' => 'Partially completed Shopify deduction',
            'needs_attention' => 'Shopify on-hand inventory is insufficient',
            default => (string) $this->status,
        };
    }

    public function deductionIsActive(): bool
    {
        return ! $this->is_historical
            && $this->processing_mode !== self::MODE_HISTORICAL
            && in_array($this->status, ['queued', 'processing'], true);
    }

    /**
     * @return array{total:int,completed:int,pending:int,failed:int,percent:int}
     */
    public function deductionProgress(): array
    {
        $impacts = $this->relationLoaded('impacts') ? $this->impacts : $this->impacts()->get();
        $total = $impacts->count();
        $completed = $impacts->where('status', 'completed')->count();
        $failed = $impacts->whereIn('status', ['failed', 'uncertain'])->count();
        $pending = max(0, $total - $completed - $failed);
        $percent = $total === 0 ? 0 : (int) floor(($completed / $total) * 100);

        return [
            'total' => $total,
            'completed' => $completed,
            'pending' => $pending,
            'failed' => $failed,
            'percent' => $percent,
        ];
    }
}
