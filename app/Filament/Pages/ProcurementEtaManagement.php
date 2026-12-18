<?php

namespace App\Filament\Pages;

use App\Models\ProcurementSupplierOrderLine;
use App\Models\User;
use App\Services\Procurement\NextEtaDateSyncService;
use App\Services\Procurement\ProcurementEtaAttentionService;
use App\Services\Procurement\ProcurementEtaManagementService;
use App\Services\Procurement\ProcurementEtaPermission;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class ProcurementEtaManagement extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?string $navigationGroup = 'Procurement';

    protected static ?string $navigationLabel = 'ETA Management';

    protected static ?string $title = 'ETA Management';

    protected static ?string $slug = 'eta-management';

    protected static ?int $navigationSort = 10;

    protected static string $view = 'filament.pages.procurement-eta-management';

    public string $search = '';

    public string $category = 'all';

    public string $stock = 'all';

    public string $productStatus = ProcurementEtaAttentionService::STATUS_ACTIVE_DRAFT;

    public string $sort = 'oldest';

    /** @var array<int, int|string> */
    public array $selected = [];

    public string $bulkDate = '';

    public string $wholeOrderDate = '';

    public string $reason = '';

    /** @var array<string, mixed>|null */
    public ?array $pending = null;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return ProcurementEtaPermission::allows($user instanceof User ? $user : null);
    }

    public function mount(): void
    {
        $requested = strtolower(trim((string) request()->query('product_status', '')));
        if (in_array($requested, [
            ProcurementEtaAttentionService::STATUS_ACTIVE,
            ProcurementEtaAttentionService::STATUS_DRAFT,
            ProcurementEtaAttentionService::STATUS_ACTIVE_DRAFT,
        ], true)) {
            $this->productStatus = $requested;
        }
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(): Collection
    {
        return app(ProcurementEtaAttentionService::class)->rows([
            'search' => $this->search,
            'category' => $this->category,
            'stock' => $this->stock,
            'product_status' => $this->productStatus,
            'sort' => $this->sort,
        ]);
    }

    /**
     * @return array<string, array{products:int,lines:int}>
     */
    public function summary(): array
    {
        $attention = app(ProcurementEtaAttentionService::class);

        return $attention->summarize($attention->rows([
            'product_status' => $this->productStatus,
        ]));
    }

    public function syncEnabled(): bool
    {
        return app(NextEtaDateSyncService::class)->enabled();
    }

    public function today(): string
    {
        return app(ProcurementEtaAttentionService::class)->today()->toDateString();
    }

    public function saveLineDate(int $lineId, string $date, string $expectedUpdatedAt): bool
    {
        $this->authorizeManager();
        $user = Auth::user();
        if (! $user instanceof User) {
            abort(403);
        }

        $lock = Cache::lock('procurement-eta-line-'.$lineId, 20);
        if (! $lock->get()) {
            return false;
        }

        try {
            $result = app(ProcurementEtaManagementService::class)->updateEta(
                $user,
                [$lineId],
                $date,
                [$lineId => $expectedUpdatedAt],
                confirmed: true,
                expandToOrder: false,
            );
        } finally {
            $lock->release();
        }

        if (! ($result['saved'] ?? false) || ($result['requires_confirmation'] ?? false)) {
            Notification::make()
                ->title('ETA change was not saved')
                ->body((string) ($result['message'] ?? 'Enter a valid ETA.'))
                ->danger()
                ->send();

            return false;
        }

        if (! str_contains((string) $result['message'], 'already')) {
            Notification::make()->title('ETA saved')->success()->seconds(4)->send();
        }

        return true;
    }

    public function requestWholeOrder(int $lineId): void
    {
        $this->authorizeManager();
        $attention = app(ProcurementEtaAttentionService::class);
        $line = ProcurementSupplierOrderLine::query()->find($lineId);
        if (! $line instanceof ProcurementSupplierOrderLine) {
            Notification::make()->title('ETA change was not saved')->body('That purchase order line could not be found. Refresh and try again.')->danger()->send();

            return;
        }

        $lines = $attention->outstandingLinesForOrder((int) $line->supplier_order_id);
        if ($lines->isEmpty()) {
            Notification::make()->title('ETA change was not saved')->body('That purchase order has no outstanding Active or Draft lines.')->danger()->send();

            return;
        }

        $rows = $lines->map(fn (ProcurementSupplierOrderLine $row): array => $attention->present($row))->values()->all();
        $orderNumber = (string) ($rows[0]['order_number'] ?? 'this purchase order');
        $this->wholeOrderDate = '';
        $this->reason = '';
        $this->pending = [
            'action' => 'eta',
            'date' => '',
            'reason' => null,
            'whole_order' => true,
            'rows' => $rows,
            'message' => count($rows).' outstanding Active or Draft line(s) on '.$orderNumber.' will use the ETA you enter below. Archived products stay on the purchase order and are left unchanged.',
        ];
    }

    public function saveBulk(array $tokens): void
    {
        $this->authorizeManager();
        $user = Auth::user();
        if (! $user instanceof User) {
            abort(403);
        }

        $normalized = [];
        foreach ($tokens as $lineId => $updatedAt) {
            $normalized[(int) $lineId] = (string) $updatedAt;
        }
        if ($normalized === []) {
            Notification::make()->title('Select at least one line')->warning()->send();

            return;
        }

        $result = app(ProcurementEtaManagementService::class)->updateEta(
            $user,
            array_keys($normalized),
            $this->bulkDate,
            $normalized,
            confirmed: count($normalized) === 1,
            expandToOrder: false,
        );
        $this->finish($result, array_keys($normalized));
    }

    public function requestCancel(int $lineId): void
    {
        $this->authorizeManager();
        $user = Auth::user();
        if (! $user instanceof User) {
            abort(403);
        }
        $row = $this->rows()->firstWhere('line_id', $lineId);
        $result = app(ProcurementEtaManagementService::class)->cancelOutstanding(
            $user,
            $lineId,
            'Review outstanding quantity',
            (string) ($row['updated_at'] ?? ''),
            false,
        );
        $this->finish($result, [$lineId]);
    }

    public function requestClose(int $orderId): void
    {
        $this->authorizeManager();
        $user = Auth::user();
        if (! $user instanceof User) {
            abort(403);
        }
        $result = app(ProcurementEtaManagementService::class)->closeOrder($user, $orderId, 'Review outstanding quantities', [], false);
        $this->finish($result, []);
    }

    public function confirmPending(?string $chosenDate = null): void
    {
        $this->authorizeManager();
        $user = Auth::user();
        $pending = $this->pending;
        if (! $user instanceof User || ! is_array($pending)) {
            abort(403);
        }
        if (is_string($chosenDate) && trim($chosenDate) !== '') {
            $this->wholeOrderDate = trim($chosenDate);
        }

        $tokens = [];
        foreach ($pending['rows'] as $row) {
            $tokens[(int) $row['line_id']] = (string) $row['updated_at'];
        }
        $result = match ($pending['action']) {
            'cancel' => app(ProcurementEtaManagementService::class)->cancelOutstanding(
                $user,
                (int) array_key_first($tokens),
                $this->reason,
                (string) ($tokens[array_key_first($tokens)] ?? ''),
                true,
            ),
            'close' => app(ProcurementEtaManagementService::class)->closeOrder(
                $user,
                (int) ($pending['rows'][0]['order_id'] ?? 0),
                $this->reason,
                $tokens,
                true,
            ),
            default => app(ProcurementEtaManagementService::class)->updateEta(
                $user,
                array_keys($tokens),
                ($pending['whole_order'] ?? false) ? $this->wholeOrderDate : (string) ($pending['date'] ?? ''),
                $tokens,
                confirmed: true,
                expandToOrder: false,
            ),
        };
        if (($pending['whole_order'] ?? false) && ($pending['action'] ?? '') === 'eta' && (! ($result['saved'] ?? false) || str_contains((string) $result['message'], 'already'))) {
            Notification::make()
                ->title(($result['saved'] ?? false) ? 'Enter a different ETA' : 'ETA change was not saved')
                ->body((string) $result['message'])
                ->danger()
                ->send();

            return;
        }
        $this->finish($result, array_keys($tokens));
    }

    public function cancelPending(): void
    {
        $this->authorizeManager();
        $this->pending = null;
        $this->wholeOrderDate = '';
        $this->reason = '';
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<int, int|string>  $lineIds
     */
    private function finish(array $result, array $lineIds): void
    {
        if ($result['requires_confirmation'] ?? false) {
            $this->pending = $result['pending'];
            $this->reason = '';

            return;
        }

        $this->pending = null;
        $this->wholeOrderDate = '';
        $already = str_contains((string) $result['message'], 'already');
        $notification = Notification::make()->title($already ? 'Enter a different ETA' : ($result['saved'] ? 'Procurement updated' : 'ETA change was not saved'))->body($result['message']);
        if ($result['saved'] && ($result['shopify_confirmed'] ?? false)) {
            $notification->success();
        } elseif ($result['saved']) {
            $notification->warning();
        } else {
            $notification->danger();
        }
        $notification->send();
        foreach ($result['warnings'] ?? [] as $warning) {
            Notification::make()->title('Sheet update needs attention')->body($warning)->warning()->send();
        }
        if ($result['saved']) {
            $this->selected = [];
            $this->bulkDate = '';
            $this->reason = '';
        }
    }

    private function authorizeManager(): void
    {
        abort_unless(self::canAccess(), 403);
    }
}
