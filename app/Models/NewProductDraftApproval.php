<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NewProductDraftApproval extends Model
{
    protected static function booted(): void
    {
        static::creating(function (self $approval): void {
            if (\App\Services\StyleEditSelection::enabled()) {
                app(\App\Services\StyleEditSelection::class)->assertClassified(
                    NewProductDraft::query()->findOrFail($approval->new_product_draft_id)
                );
            }
        });
    }

    protected $fillable = [
        'new_product_draft_id',
        'user_id',
        'approval_version',
    ];
}
