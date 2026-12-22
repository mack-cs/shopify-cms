<?php

namespace App\Models;

use App\Casts\UtcDateTimeCast;
use App\Services\CategoryTypeMap;
use App\Services\EngravedBeads\EngravedBeadConfiguration;
use App\Services\TagNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Product extends Model
{
    protected $fillable = [
        'import_id', 'shopify_id', 'shopify_created_at', 'handle', 'approved_handle', 'title', 'body_html', 'vendor', 'tags',
        'additional_tags', 'engraved_options',
        'type', 'published',
        'product_category', 'google_product_category', 'status',
        'seo_title', 'seo_description', 'color_string', 'uvp_short_paragraph', 'approval_version',
        'first_image_auto_rename_completed_at', 'first_image_auto_rename_approval_version',
        'first_handle_auto_lock_completed_at', 'first_handle_auto_lock_approval_version',
        'batch', 'sync_batch_id', 'last_synced_at', 'is_bundle', 'you_save',
        'image_import_batch_id', 'image_imported_at', 'image_import_status',
        'image_rebuild_status', 'image_rebuild_message', 'image_rebuild_batch_id', 'image_rebuild_owner',
        'has_errors', 'error_fields',
        'mark_for_archive', 'mark_for_archive_sync_status', 'mark_for_archive_synced_value',
        'mark_for_archive_synced_at', 'mark_for_archive_sync_error',
        'mark_for_archive_desired_version', 'mark_for_archive_source_changed_at',
        'next_eta_date', 'next_eta_date_sync_status', 'next_eta_date_synced_value',
        'next_eta_date_synced_at', 'next_eta_date_sync_error',
        'next_eta_date_desired_version', 'next_eta_date_source_changed_at',
        'engraved_bead_quantity', 'engraved_bead_configuration',
    ];

    protected $casts = [
        'is_bundle' => 'boolean',
        'you_save' => 'decimal:2',
        'has_errors' => 'boolean',
        'error_fields' => 'array',
        // mark_for_archive / mark_for_archive_synced_value stay uncast so null remains null.
        'mark_for_archive_desired_version' => 'integer',
        'mark_for_archive_synced_at' => 'datetime',
        'mark_for_archive_source_changed_at' => 'datetime',
        'next_eta_date' => 'date:Y-m-d',
        'next_eta_date_synced_value' => 'date:Y-m-d',
        'next_eta_date_desired_version' => 'integer',
        'next_eta_date_synced_at' => 'datetime',
        'next_eta_date_source_changed_at' => 'datetime',
        'last_synced_at' => 'datetime',
        'shopify_created_at' => UtcDateTimeCast::class,
        'image_imported_at' => 'datetime',
        'seo_updated_at' => 'datetime',
        'first_image_auto_rename_completed_at' => 'datetime',
        'first_handle_auto_lock_completed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (Product $product): void {
            $current = is_string($product->google_product_category)
                ? trim($product->google_product_category)
                : '';
            if ($current !== '') {
                return;
            }

            $resolved = CategoryTypeMap::resolve(
                is_string($product->product_category) ? $product->product_category : null,
                is_string($product->type) ? $product->type : null,
                null
            );

            $google = trim((string) ($resolved['google_product_category'] ?? ''));
            if ($google !== '') {
                $product->google_product_category = $google;
            }
        });

        static::saving(function (Product $product): void {
            EngravedBeadConfiguration::fromTags(is_string($product->tags) ? $product->tags : null)->apply($product);
        });
    }

    // Quiet imports suppress observers, but must still derive procurement eligibility.
    public function save(array $options = [])
    {
        EngravedBeadConfiguration::fromTags(is_string($this->tags) ? $this->tags : null)->apply($this);

        return parent::save($options);
    }

    public function scopeValidProcurementConfiguration(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('engraved_bead_configuration')
            ->orWhere('engraved_bead_configuration', '!=', 'invalid'));
    }

    public function getGoogleProductCategoryAttribute($value): ?string
    {
        $current = is_string($value) ? trim($value) : '';
        if ($current !== '') {
            return $current;
        }

        $resolved = CategoryTypeMap::resolve(
            is_string($this->attributes['product_category'] ?? null) ? $this->attributes['product_category'] : null,
            is_string($this->attributes['type'] ?? null) ? $this->attributes['type'] : null,
            null
        );

        $google = trim((string) ($resolved['google_product_category'] ?? ''));

        return $google === '' ? null : $google;
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    public function imageImportBatch(): BelongsTo
    {
        return $this->belongsTo(ShopifyImageImportBatch::class, 'image_import_batch_id');
    }

    public function seoUpdatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seo_updated_by');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(Variant::class)->active();
    }

    public function allVariants(): HasMany
    {
        return $this->hasMany(Variant::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(Image::class)->active();
    }

    public function lifestyleSubmissions(): HasMany
    {
        return $this->hasMany(ExternalAgentLifestyleSubmission::class);
    }

    public function scopeActiveStatus(Builder $query): Builder
    {
        return $query->whereRaw('LOWER(TRIM(COALESCE(status, ""))) = ?', ['active']);
    }

    public function scopeInventoryEditableStatus(Builder $query): Builder
    {
        return $query->whereRaw('LOWER(TRIM(COALESCE(status, ""))) in (?, ?)', ['active', 'draft']);
    }

    public function scopeNonBundle(Builder $query): Builder
    {
        return $query->where(fn (Builder $product): Builder => $product
            ->where('is_bundle', false)
            ->orWhereNull('is_bundle'));
    }

    public function scopeExcludeTestProducts(Builder $query): Builder
    {
        return $query
            ->whereRaw('LOWER(COALESCE(title, "")) NOT LIKE ?', ['%test%'])
            ->whereRaw('LOWER(COALESCE(handle, "")) NOT LIKE ?', ['%test%']);
    }

    public function scopeUnlistedEngravedBeadProcurementException(Builder $query): Builder
    {
        if (! (bool) config('engraved_beads.enabled', true)) {
            return $query->whereRaw('0 = 1');
        }

        return $query
            ->whereRaw('LOWER(TRIM(COALESCE(status, ""))) = ?', ['unlisted'])
            ->where('engraved_bead_configuration', 'valid')
            ->whereBetween('engraved_bead_quantity', [1, 4]);
    }

    public function scopeInventoryWorkspaceStatus(Builder $query): Builder
    {
        return $query->where(function (Builder $eligible): void {
            $eligible->inventoryEditableStatus()
                ->orWhere(fn (Builder $exception): Builder => $exception->unlistedEngravedBeadProcurementException());
        });
    }

    public function scopeProcurementCatalogEligible(Builder $query): Builder
    {
        $query->validProcurementConfiguration();
        $query->sharedBeadProcurementSource();
        $query->where(function (Builder $eligible): void {
            $eligible->where(fn (Builder $listed): Builder => $listed->inventoryEditableStatus()->nonBundle())
                ->orWhere(fn (Builder $exception): Builder => $exception->unlistedEngravedBeadProcurementException()->nonBundle());
        });

        if (! (bool) config('procurement.include_test_products', false)) {
            $query->excludeTestProducts();
        }

        return $query;
    }

    public function scopeProcurementOrderEligible(Builder $query): Builder
    {
        $query->validProcurementConfiguration();
        $query->sharedBeadProcurementSource();
        $query->where(function (Builder $eligible): void {
            $eligible->where(fn (Builder $standard): Builder => $standard->inventoryEditableStatus()->nonBundle())
                ->orWhere(fn (Builder $exception): Builder => $exception->unlistedEngravedBeadProcurementException()->nonBundle());
        });

        if (! (bool) config('procurement.include_test_products', false)) {
            $query->excludeTestProducts();
        }

        return $query;
    }

    public function scopeSharedBeadProcurementSource(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->whereNull('products.tags')->orWhere('products.tags', 'not like', '%-bead-family%')
                ->orWhereExists(function ($member): void {
                    $member->selectRaw('1')->from('engraved_bead_family_members as bm')
                        ->join('engraved_bead_families as bf', 'bf.id', '=', 'bm.family_id')
                        ->whereColumn('bm.shopify_product_id', 'products.shopify_id')
                        ->where('bf.status', 'active')->where('bm.required_beads', 1);
                });
        });
    }

    public function isStackProduct(): bool
    {
        return (bool) $this->is_bundle || TagNormalizer::containsBundleOrStackTag($this->tags);
    }

    /** The same predicate as isStackProduct(), for baseline discovery and the operator page. */
    public function scopeRecognizedStacks(Builder $query): Builder
    {
        $ids = $query->getModel()->newQuery()
            ->where(function (Builder $candidate): void {
                $candidate->where('is_bundle', true)
                    ->orWhereRaw('LOWER(COALESCE(tags, "")) LIKE ?', ['%stack%'])
                    ->orWhereRaw('LOWER(COALESCE(tags, "")) LIKE ?', ['%bundle%']);
            })
            ->get(['id', 'is_bundle', 'tags'])
            ->filter(fn (self $product): bool => $product->isStackProduct())
            ->modelKeys();

        return $query->whereIn($query->getModel()->getQualifiedKeyName(), $ids !== [] ? $ids : [0]);
    }

    public function scopeMissingImageAltText(Builder $query): Builder
    {
        return $query->whereHas('images', fn (Builder $imageQuery): Builder => self::applyMissingImageAltTextImageFilter($imageQuery));
    }

    public function scopeActiveMissingImageAltText(Builder $query): Builder
    {
        return $query->activeStatus()->missingImageAltText();
    }

    public static function applyMissingImageAltTextImageFilter(Builder $query): Builder
    {
        return $query->where(function (Builder $altQuery): void {
            $altQuery->whereNull('alt_text')
                ->orWhereRaw("TRIM(COALESCE(alt_text, '')) = ''");
        });
    }

    public function allImages(): HasMany
    {
        return $this->hasMany(Image::class);
    }

    public function pendingImageUpdates(): HasMany
    {
        return $this->allImages()->pendingPublication();
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(Approval::class);
    }

    public function partialApprovalRequests(): HasMany
    {
        return $this->hasMany(ProductPartialApprovalRequest::class);
    }

    public function saleProductUpdates(): HasMany
    {
        return $this->hasMany(SaleProductUpdate::class);
    }

    public function latestSaleProductUpdate(): HasOne
    {
        return $this->hasOne(SaleProductUpdate::class)->latestOfMany();
    }

    public function shopifyAudits(): HasMany
    {
        return $this->hasMany(ShopifyAudit::class);
    }

    public function complementaryProductsAudit(): HasOne
    {
        return $this->hasOne(ShopifyAudit::class)
            ->where('audit_type', ShopifyAudit::TYPE_COMPLEMENTARY_PRODUCTS);
    }

    public function approvalsForCurrentVersion(): HasMany
    {
        return $this->approvals()->where('approval_version', $this->approval_version);
    }

    public function approvalsForCurrentVersionCount(): int
    {
        return $this->approvalsForCurrentVersion()
            ->distinct('user_id')
            ->count('user_id');
    }

    public function isApprovedByTwo(): bool
    {
        return $this->approvalsForCurrentVersionCount() >= 2;
    }

    public function latestApprovalAt(): ?Carbon
    {
        $approval = $this->approvalsForCurrentVersion()
            ->latest('created_at')
            ->first();

        return $approval?->created_at;
    }

    public function latestPartialApprovalAt(): ?Carbon
    {
        $request = $this->partialApprovalRequests()
            ->where('approval_version', $this->approval_version)
            ->where('status', ProductPartialApprovalRequest::STATUS_APPROVED)
            ->latest('approved_at')
            ->first();

        return $request?->approved_at;
    }

    public function changeLogs(): HasMany
    {
        return $this->hasMany(ChangeLog::class);
    }

    public function styleProfiles(): HasMany
    {
        return $this->hasMany(StyleProfile::class);
    }

    public function deletionRequests(): MorphMany
    {
        return $this->morphMany(DeletionRequest::class, 'deletable');
    }

    public function urlRedirects(): HasMany
    {
        return $this->hasMany(ProductUrlRedirect::class);
    }

    public function desiredHandle(): ?string
    {
        $approved = trim((string) ($this->approved_handle ?? ''));
        if ($approved !== '') {
            return $approved;
        }

        $handle = trim((string) ($this->handle ?? ''));

        return $handle === '' ? null : $handle;
    }

    public function hasLockedApprovedHandle(): bool
    {
        return $this->first_handle_auto_lock_completed_at !== null;
    }

    public function shopifySyncState(): string
    {
        if (! $this->hasBeenSynced()) {
            return 'No Sync';
        }

        if ($this->hasChangesSinceLastSync()) {
            return 'Updated After Sync';
        }

        return 'Synced';
    }

    public function hasBeenSynced(): bool
    {
        return $this->last_synced_at !== null;
    }

    public function hasChangesSinceLastSync(): bool
    {
        return $this->last_synced_at !== null
            && $this->updated_at !== null
            && $this->updated_at->gt($this->last_synced_at);
    }

    public function isSyncedAndCurrent(): bool
    {
        return $this->last_synced_at !== null && ! $this->hasChangesSinceLastSync();
    }

    public function hasDuplicateImagePositions(): bool
    {
        $duplicatePositions = Image::query()
            ->where('product_id', $this->getKey())
            ->whereNotNull('position')
            ->whereNotIn('sync_state', [
                Image::SYNC_STATE_LOCAL_DELETED,
                Image::SYNC_STATE_REMOTE_DELETED,
            ])
            ->where(function ($query): void {
                $query->whereNull('is_duplicate_hidden')
                    ->orWhere('is_duplicate_hidden', false);
            })
            ->select('position')
            ->groupBy('position')
            ->havingRaw('COUNT(*) > 1');

        return DB::query()
            ->fromSub($duplicatePositions, 'duplicate_image_positions')
            ->exists();
    }
}
