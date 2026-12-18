<?php

namespace App\Console\Commands;

use App\Services\Procurement\ProcurementEtaReportService;
use Illuminate\Console\Command;

final class ReportProcurementEtaAttention extends Command
{
    protected $signature = 'procurement:report-eta-attention
        {--dry-run : Preview the report and recipients without sending email}
        {--force : Send again even if this week was already completed}';

    protected $description = 'Report overdue, due-today and upcoming procurement ETAs. The weekly schedule uses the same list as ETA Management.';

    public function handle(ProcurementEtaReportService $reports): int
    {
        $result = $reports->deliver(
            dryRun: (bool) $this->option('dry-run'),
            force: (bool) $this->option('force'),
        );
        $this->line($result['message']);

        return in_array($result['status'], ['failed', 'configuration_error'], true) ? self::FAILURE : self::SUCCESS;
    }
}
