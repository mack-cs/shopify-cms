<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExternalAgentLifestyleSubmission extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'product_id',
        'agent',
        'idempotency_key',
        'content_sha256',
        'alt_text',
        'lifestyle_image_position',
        'status',
        'image_asset_id',
        'image_id',
        'width_px',
        'height_px',
        'byte_size',
        'mime_type',
        'sync_status',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'approved_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function imageAsset(): BelongsTo
    {
        return $this->belongsTo(ImageAsset::class);
    }

    public function image(): BelongsTo
    {
        return $this->belongsTo(Image::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function currentSyncStatus(): string
    {
        if ($this->status === self::STATUS_REJECTED) {
            return 'not_applied';
        }
        if ($this->status !== self::STATUS_APPROVED) {
            return 'awaiting_approval';
        }

        $image = $this->relationLoaded('image') ? $this->image : $this->image()->first();
        if ($image instanceof Image
            && filled($image->shopify_id)
            && ! $image->needs_shopify_image_sync
            && ! $image->shopify_alt_pending
            && $image->alt_text_status === Image::ALT_PUBLISHED) {
            return 'synced';
        }

        return 'not_sent';
    }

    /**
     * @return array<string, mixed>
     */
    public function toAgentSummary(Product $product, ?int $effectivePosition = null): array
    {
        return [
            'id' => $this->id,
            'product_id' => $product->id,
            'sku' => $product->variants()->orderBy('position')->orderBy('id')->value('sku'),
            'agent' => $this->agent,
            'lifestyle_image_position' => (int) $this->lifestyle_image_position,
            'effective_lifestyle_image_position' => $effectivePosition,
            'status' => $this->status,
            'awaiting_approval' => $this->status === self::STATUS_PENDING,
            'sync_status' => $this->currentSyncStatus(),
            'alt_text' => $this->alt_text,
            'submitted_at' => $this->created_at?->toIso8601String(),
        ];
    }
};
