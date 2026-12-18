<?php

namespace App\Services\Procurement;

use App\Filament\Pages\ProcurementEtaManagement;
use App\Mail\ProcurementEtaReportMail;
use App\Models\ProcurementEtaReportDelivery;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

final class ProcurementEtaReportService
{
    public const LOCK = 'procurement-eta-weekly-report';

    public function __construct(
        private readonly ProcurementEtaAttentionService $attention,
    ) {}

    /**
     * @return array{status:string,sent:bool,message:string}
     */
    public function deliver(bool $dryRun = false, bool $force = false): array
    {
        $lock = Cache::lock(self::LOCK, 120);
        if (! $lock->get()) {
            Log::warning('Procurement ETA report skipped because another execution is still running.');

            return ['status' => 'overlapping', 'sent' => false, 'message' => 'Another ETA report is already running.'];
        }

        try {
            return $this->deliverLocked($dryRun, $force);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{status:string,sent:bool,message:string}
     */
    private function deliverLocked(bool $dryRun, bool $force): array
    {
        $report = $this->attention->report([
            'product_status' => ProcurementEtaAttentionService::STATUS_ACTIVE,
        ]);
        $period = $this->attention->today()->format('o-\WW');
        $summary = $report['summary'];
        Log::info('Procurement ETA report generated.', [
            'period' => $period,
            'dry_run' => $dryRun,
            'overdue_lines' => $summary['overdue']['lines'],
            'due_today_lines' => $summary['due_today']['lines'],
            'upcoming_lines' => $summary['upcoming']['lines'],
            'total_lines' => $summary['total']['lines'],
        ]);

        $existing = ProcurementEtaReportDelivery::query()->where('period_key', $period)->first();
        if (! $dryRun && ! $force && $existing && in_array($existing->status, [ProcurementEtaReportDelivery::STATUS_SENT, ProcurementEtaReportDelivery::STATUS_SKIPPED_EMPTY], true)) {
            Log::info('Procurement ETA report skipped because this period was already completed.', [
                'period' => $period,
                'status' => $existing->status,
            ]);

            return ['status' => 'duplicate', 'sent' => false, 'message' => 'This week\'s ETA report was already completed.'];
        }

        if ($summary['total']['lines'] === 0) {
            Log::info('Procurement ETA report found nothing requiring attention. No email was sent.', [
                'period' => $period,
                'dry_run' => $dryRun,
            ]);
            if (! $dryRun) {
                $this->record($period, ProcurementEtaReportDelivery::STATUS_SKIPPED_EMPTY, [
                    'ok' => true,
                    'to' => null,
                    'cc' => [],
                    'primary_user_id' => null,
                    'reason' => null,
                ], $summary, null);
            }

            return ['status' => 'empty', 'sent' => false, 'message' => 'No incoming ETAs require attention. No email was sent.'];
        }

        $recipients = $this->recipients();
        if (! $recipients['ok']) {
            return ['status' => 'configuration_error', 'sent' => false, 'message' => (string) $recipients['reason']];
        }

        if ($dryRun) {
            Log::info('Procurement ETA report dry run completed without sending email.', [
                'period' => $period,
                'to' => $recipients['to'],
                'cc' => $recipients['cc'],
            ]);

            return [
                'status' => 'dry_run',
                'sent' => false,
                'message' => 'Dry run only. Email was not sent to '.$recipients['to'].'. CC: '.(implode(', ', $recipients['cc']) ?: 'none').'.',
            ];
        }

        $primary = User::query()->find($recipients['primary_user_id']);
        $name = trim((string) ($primary?->name ?? ''));
        $firstName = $name === '' ? 'there' : explode(' ', $name)[0];
        try {
            $pending = Mail::to($recipients['to']);
            if ($recipients['cc'] !== []) {
                $pending->cc($recipients['cc']);
            }
            $pending->send(new ProcurementEtaReportMail(
                $report,
                ProcurementEtaManagement::getUrl().'?product_status=active',
                $firstName,
            ));
        } catch (\Throwable $exception) {
            Log::error('Procurement ETA report email failed.', [
                'period' => $period,
                'to' => $recipients['to'],
                'cc' => $recipients['cc'],
                'error' => $exception->getMessage(),
            ]);
            $this->record($period, ProcurementEtaReportDelivery::STATUS_FAILED, $recipients, $summary, $exception->getMessage());

            return ['status' => 'failed', 'sent' => false, 'message' => 'The ETA report email could not be sent.'];
        }

        $this->record($period, ProcurementEtaReportDelivery::STATUS_SENT, $recipients, $summary, null);
        Log::info('Procurement ETA report email sent.', [
            'period' => $period,
            'to' => $recipients['to'],
            'cc' => $recipients['cc'],
        ]);

        return ['status' => 'sent', 'sent' => true, 'message' => 'ETA report sent to '.$recipients['to'].'.'];
    }

    /**
     * @param  array{ok:bool,to:?string,cc:array<int, string>,primary_user_id:?int,reason:?string}  $recipients
     * @param  array<string, array{products:int,lines:int}>  $summary
     */
    private function record(string $period, string $status, array $recipients, array $summary, ?string $error): void
    {
        ProcurementEtaReportDelivery::query()->updateOrCreate(
            ['period_key' => $period],
            [
                'status' => $status,
                'primary_recipient' => $recipients['to'],
                'cc_recipients' => $recipients['cc'],
                'overdue_lines' => $summary['overdue']['lines'],
                'due_today_lines' => $summary['due_today']['lines'],
                'upcoming_lines' => $summary['upcoming']['lines'],
                'error' => $error,
                'sent_at' => $status === ProcurementEtaReportDelivery::STATUS_SENT ? now() : null,
            ]
        );
    }

    /**
     * Leanne is the active CMS user named Leanne. Her address is read from that
     * user record. Other copies use the same active-user mail list as the direct
     * inventory correction report, which leaves syv-drag-check off.
     *
     * @return array{ok:bool,to:?string,cc:array<int, string>,primary_user_id:?int,reason:?string}
     */
    private function recipients(): array
    {
        $failed = [
            'ok' => false,
            'to' => null,
            'cc' => [],
            'primary_user_id' => null,
            'reason' => 'The active CMS user named Leanne could not be found. No substitute recipient was selected.',
        ];
        $primary = ProcurementEtaPermission::activeLeanne();
        $email = trim((string) ($primary?->email ?? ''));
        if (! $primary instanceof User || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            Log::error($failed['reason']);

            return $failed;
        }

        $copies = User::query()
            ->receivesCmsMailCopy()
            ->pluck('email')
            ->map(fn ($address): string => trim((string) $address))
            ->filter(fn (string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) && strcasecmp($address, $email) !== 0)
            ->unique(fn (string $address): string => strtolower($address))
            ->values()
            ->all();

        return [
            'ok' => true,
            'to' => $email,
            'cc' => $copies,
            'primary_user_id' => $primary->id,
            'reason' => null,
        ];
    }
}
