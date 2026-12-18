<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProcurementEtaReportDelivery extends Model
{
    public const STATUS_SENT = 'sent';

    public const STATUS_SKIPPED_EMPTY = 'skipped_empty';

    public const STATUS_FAILED = 'failed';

    protected $guarded = [];

    protected $casts = [
        'cc_recipients' => 'array',
        'sent_at' => 'datetime',
        'overdue_lines' => 'integer',
        'due_today_lines' => 'integer',
        'upcoming_lines' => 'integer',
    ];
}
