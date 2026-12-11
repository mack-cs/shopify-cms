<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ProductResource;
use App\Filament\Support\ApiImageSubmissionPreview;
use App\Models\ExternalAgentLifestyleSubmission;
use App\Services\ExternalAgentLifestyleSubmissionService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Actions\BulkAction;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Renderless;

final class ApiImageSubmissions extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationGroup = 'Catalog';

    protected static ?string $navigationLabel = 'API Image Submissions';

    protected static ?string $title = 'API Image Submissions';

    protected static ?string $navigationIcon = 'heroicon-o-photo';

    protected static ?int $navigationSort = 2;

    protected static string $view = 'filament.pages.api-image-submissions';

    protected ?string $maxContentWidth = 'full';

    public ?int $reviewSubmissionId = null;

    public ?int $listingRejectId = null;

    public string $rejectionReason = '';

    /** @var array{accepted: int, rejected: int, successes: list<array{sku: string, action: string}>, failures: list<array{sku: string, reason: string}>} */
    public array $bulkResult = [];

    public static function canAccess(): bool
    {
        return self::canReview();
    }

    public static function canReview(): bool
    {
        return ProductResource::canEdit(null);
    }

    public static function getNavigationBadge(): ?string
    {
        if (! self::canReview()) {
            return null;
        }

        $count = self::pendingCount();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Pending API image submissions';
    }

    public function mount(): void
    {
        abort_unless(self::canReview(), 403);

        if (blank(data_get($this->tableFilters, 'status.value'))) {
            $this->tableFilters['status']['value'] = ExternalAgentLifestyleSubmission::STATUS_PENDING;
        }
    }

    public function hydrate(): void
    {
        abort_unless(self::canReview(), 403);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                ExternalAgentLifestyleSubmission::query()->with([
                    'product.variants',
                    'imageAsset',
                    'approver:id,name',
                    'targetImage.imageAsset',
                ]),
            )
            ->searchPlaceholder('Search SKU or product name')
            ->persistFiltersInSession(false)
            ->persistSearchInSession(false)
            ->defaultSort('created_at', 'desc')
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->columns([
                Tables\Columns\ViewColumn::make('review_card')
                    ->label('')
                    ->view('filament.tables.columns.api-image-submission-card')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where(function (Builder $query) use ($search): void {
                            $query->whereHas(
                                'product',
                                fn (Builder $product): Builder => $product->where('title', 'like', "%{$search}%"),
                            )->orWhereHas(
                                'product.variants',
                                fn (Builder $variants): Builder => $variants->where('sku', 'like', "%{$search}%"),
                            );
                        });
                    }),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Submission status')
                    ->options([
                        ExternalAgentLifestyleSubmission::STATUS_PENDING => 'Pending',
                        ExternalAgentLifestyleSubmission::STATUS_APPROVED => 'Accepted',
                        ExternalAgentLifestyleSubmission::STATUS_REJECTED => 'Rejected',
                    ])
                    ->default(ExternalAgentLifestyleSubmission::STATUS_PENDING)
                    ->indicateUsing(fn (): array => []),
                SelectFilter::make('product_status')
                    ->label('Product status')
                    ->options([
                        'draft' => 'Draft',
                        'active' => 'Active',
                        'archived' => 'Archived',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $status = $data['value'] ?? null;

                        return $query->when(
                            filled($status),
                            fn (Builder $query): Builder => $query->whereHas(
                                'product',
                                fn (Builder $product): Builder => $product->where('status', $status),
                            ),
                        );
                    }),
                SelectFilter::make('product_type')
                    ->label('Product type')
                    ->options([
                        'individual' => 'Individual',
                        'stack' => 'Stack',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $type = $data['value'] ?? null;
                        if (! in_array($type, ['individual', 'stack'], true)) {
                            return $query;
                        }

                        return $query->whereHas('product', function (Builder $product) use ($type): void {
                            $product->where(function (Builder $candidate) use ($type): void {
                                $stack = function (Builder $stack): void {
                                    $stack->where('is_bundle', true)
                                        ->orWhereRaw('LOWER(COALESCE(tags, "")) LIKE ?', ['%stack%'])
                                        ->orWhereRaw('LOWER(COALESCE(tags, "")) LIKE ?', ['%bundle%']);
                                };
                                if ($type === 'stack') {
                                    $candidate->where($stack);

                                    return;
                                }
                                $candidate->where(function (Builder $individual): void {
                                    $individual->where('is_bundle', false)->orWhereNull('is_bundle');
                                })->whereRaw('LOWER(COALESCE(tags, "")) NOT LIKE ?', ['%stack%'])
                                    ->whereRaw('LOWER(COALESCE(tags, "")) NOT LIKE ?', ['%bundle%']);
                            });
                        });
                    }),
                SelectFilter::make('image_type')
                    ->label('Image type')
                    ->options([
                        'lifestyle' => 'Lifestyle',
                        'flat_lay' => 'Flat lay',
                    ]),
                SelectFilter::make('operation')
                    ->label('Operation')
                    ->options([
                        ExternalAgentLifestyleSubmission::OPERATION_INSERT => 'Insert',
                        ExternalAgentLifestyleSubmission::OPERATION_REPLACE => 'Replace',
                    ]),
                SelectFilter::make('agent')
                    ->label('Submitting agent')
                    ->options(fn (): array => ExternalAgentLifestyleSubmission::query()
                        ->whereNotNull('agent')
                        ->distinct()
                        ->orderBy('agent')
                        ->pluck('agent', 'agent')
                        ->all()),
                Tables\Filters\Filter::make('submitted')
                    ->label('Submission date')
                    ->form([
                        DatePicker::make('from')->label('From'),
                        DatePicker::make('until')->label('Until'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('external_agent_lifestyle_submissions.created_at', '>=', $date))
                            ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('external_agent_lifestyle_submissions.created_at', '<=', $date));
                    }),
            ])
            ->actions([])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('acceptSelected')
                        ->label('Accept selected')
                        ->icon('heroicon-o-check')
                        ->color('success')
                        ->authorize(fn (): bool => self::canReview())
                        ->requiresConfirmation()
                        ->modalHeading('Accept selected submissions')
                        ->modalDescription(fn (Collection $records): string => 'Accept '.$records->count().' selected '.str('submission')->plural($records->count()).' into the local gallery. Shopify is not updated.')
                        ->action(fn (Collection $records) => $this->reviewSelected($records, 'approve'))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('rejectSelected')
                        ->label('Reject selected')
                        ->icon('heroicon-o-x-mark')
                        ->color('danger')
                        ->authorize(fn (): bool => self::canReview())
                        ->requiresConfirmation()
                        ->modalHeading('Reject selected submissions')
                        ->modalDescription(fn (Collection $records): string => 'Reject '.$records->count().' selected '.str('submission')->plural($records->count()).'. The gallery will not change.')
                        ->form([
                            Textarea::make('rejection_reason')
                                ->label('Rejection reason')
                                ->rows(3)
                                ->maxLength(2000),
                        ])
                        ->action(fn (Collection $records, array $data) => $this->reviewSelected($records, 'reject', $data['rejection_reason'] ?? null))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    /**
     * @return array{pending: int, approved: int, rejected: int}
     */
    public function summaryCounts(): array
    {
        $counts = ExternalAgentLifestyleSubmission::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'pending' => (int) ($counts[ExternalAgentLifestyleSubmission::STATUS_PENDING] ?? 0),
            'approved' => (int) ($counts[ExternalAgentLifestyleSubmission::STATUS_APPROVED] ?? 0),
            'rejected' => (int) ($counts[ExternalAgentLifestyleSubmission::STATUS_REJECTED] ?? 0),
        ];
    }

    public function filterStatus(?string $status): void
    {
        abort_unless(self::canReview(), 403);
        $this->tableFilters['status']['value'] = filled($status) ? $status : null;
        $this->resetPage();
    }

    public function openReview(int $submissionId): void
    {
        abort_unless(self::canReview(), 403);
        $submission = ExternalAgentLifestyleSubmission::query()->findOrFail($submissionId);
        $this->reviewSubmissionId = $submission->id;
        $this->rejectionReason = '';
        $this->dispatch('open-modal', id: 'review-api-submission');
    }

    public function closeReview(): void
    {
        abort_unless(self::canReview(), 403);
        $this->reviewSubmissionId = null;
        $this->rejectionReason = '';
        $this->dispatch('close-modal', id: 'review-api-submission');
    }

    public function nextPending(): void
    {
        abort_unless(self::canReview(), 403);
        $next = $this->findNextPending($this->reviewSubmission());
        if (! $next instanceof ExternalAgentLifestyleSubmission) {
            Notification::make()->title('No further pending submissions')->send();

            return;
        }
        $this->reviewSubmissionId = $next->id;
        $this->rejectionReason = '';
    }

    public function acceptReview(): void
    {
        $this->decideCurrent('approve');
    }

    public function rejectReview(): void
    {
        $this->decideCurrent('reject');
    }

    public function acceptSubmission(int $submissionId): void
    {
        $this->decideSubmission($submissionId, 'approve');
    }

    public function promptReject(int $submissionId): void
    {
        abort_unless(self::canReview(), 403);
        $submission = ExternalAgentLifestyleSubmission::query()->findOrFail($submissionId);
        if ($submission->status !== ExternalAgentLifestyleSubmission::STATUS_PENDING) {
            Notification::make()
                ->title('Already reviewed')
                ->body('This submission has already been reviewed.')
                ->warning()
                ->send();

            return;
        }

        $this->listingRejectId = $submission->id;
        $this->rejectionReason = '';
        $this->dispatch('open-modal', id: 'reject-api-submission');
    }

    public function confirmListingReject(): void
    {
        abort_unless(self::canReview(), 403);
        $submissionId = $this->listingRejectId;
        $reason = $this->rejectionReason;
        $this->listingRejectId = null;
        $this->rejectionReason = '';
        $this->dispatch('close-modal', id: 'reject-api-submission');
        if ($submissionId !== null) {
            $this->decideSubmission($submissionId, 'reject', $reason);
        }
    }

    public function cancelListingReject(): void
    {
        abort_unless(self::canReview(), 403);
        $this->listingRejectId = null;
        $this->rejectionReason = '';
        $this->dispatch('close-modal', id: 'reject-api-submission');
    }

    #[Renderless]
    public function previewImage(int $submissionId, string $subject): void
    {
        abort_unless(self::canReview(), 403);
        $submission = ExternalAgentLifestyleSubmission::query()
            ->with(['imageAsset', 'targetImage.imageAsset'])
            ->findOrFail($submissionId);
        $url = ApiImageSubmissionPreview::fullImageUrl($submission, $subject);
        if (! is_string($url) || $url === '') {
            Notification::make()->title('Image preview is not available')->warning()->send();

            return;
        }

        $this->dispatch('open-submission-photo', url: $url, label: $subject === 'current' ? 'Current photograph' : 'Submitted photograph');
    }

    public function dismissBulkResult(): void
    {
        abort_unless(self::canReview(), 403);
        $this->bulkResult = [];
    }

    /**
     * @param  Collection<int, ExternalAgentLifestyleSubmission>  $records
     * @return array{accepted: int, rejected: int, successes: list<array{sku: string, action: string}>, failures: list<array{sku: string, reason: string}>}
     */
    public function reviewSelected(Collection $records, string $decision, ?string $reason = null): array
    {
        abort_unless(self::canReview(), 403);
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422);

        $service = app(ExternalAgentLifestyleSubmissionService::class);
        $userId = (int) Auth::id();
        $ordered = $records
            ->filter(fn (mixed $record): bool => $record instanceof ExternalAgentLifestyleSubmission)
            ->sort(fn (ExternalAgentLifestyleSubmission $left, ExternalAgentLifestyleSubmission $right): int => [(int) $left->product_id, (int) $left->id] <=> [(int) $right->product_id, (int) $right->id])
            ->values();

        $successes = [];
        $failures = [];
        foreach ($ordered as $record) {
            $label = 'Submission '.$record->id;
            try {
                $submission = ExternalAgentLifestyleSubmission::query()->find($record->id);
                if (! $submission instanceof ExternalAgentLifestyleSubmission) {
                    $failures[] = ['sku' => $label, 'reason' => 'The submission no longer exists.'];

                    continue;
                }
                $submission->loadMissing('product.variants');
                $label = $this->submissionLabel($submission);
                if ($submission->status !== ExternalAgentLifestyleSubmission::STATUS_PENDING) {
                    $failures[] = ['sku' => $label, 'reason' => 'This submission has already been reviewed.'];

                    continue;
                }
                $updated = $decision === 'approve'
                    ? $service->approve($submission, $userId)
                    : $service->reject($submission, $userId, $reason);
                $expected = $decision === 'approve'
                    ? ExternalAgentLifestyleSubmission::STATUS_APPROVED
                    : ExternalAgentLifestyleSubmission::STATUS_REJECTED;
                if ($updated->status !== $expected) {
                    $failures[] = ['sku' => $label, 'reason' => 'This submission has already been reviewed.'];

                    continue;
                }
                $successes[] = [
                    'sku' => $label,
                    'action' => $decision === 'approve' ? 'Accepted' : 'Rejected',
                ];
            } catch (ValidationException $exception) {
                $failures[] = ['sku' => $label, 'reason' => $this->validationMessage($exception)];
            } catch (\Throwable $exception) {
                $failures[] = [
                    'sku' => $label,
                    'reason' => $exception->getMessage() !== '' ? $exception->getMessage() : 'The submission could not be reviewed.',
                ];
            }
        }

        $result = [
            'accepted' => $decision === 'approve' ? count($successes) : 0,
            'rejected' => $decision === 'reject' ? count($successes) : 0,
            'successes' => $successes,
            'failures' => $failures,
        ];
        $this->bulkResult = $result;
        $this->refreshQueue();
        $this->notifyBulkResult($result);

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function reviewPreview(): ?array
    {
        $submission = $this->reviewSubmission();

        return $submission instanceof ExternalAgentLifestyleSubmission
            ? ApiImageSubmissionPreview::forReviewPage($submission)
            : null;
    }

    private function decideSubmission(int $submissionId, string $decision, ?string $reason = null): void
    {
        abort_unless(self::canReview(), 403);
        $submission = ExternalAgentLifestyleSubmission::query()->find($submissionId);
        if (! $submission instanceof ExternalAgentLifestyleSubmission) {
            Notification::make()->title('The submission no longer exists.')->warning()->send();

            return;
        }
        if ($submission->status !== ExternalAgentLifestyleSubmission::STATUS_PENDING) {
            Notification::make()
                ->title('Already reviewed')
                ->body('This submission has already been reviewed.')
                ->warning()
                ->send();

            return;
        }

        try {
            $updated = $decision === 'approve'
                ? app(ExternalAgentLifestyleSubmissionService::class)->approve($submission, (int) Auth::id())
                : app(ExternalAgentLifestyleSubmissionService::class)->reject($submission, (int) Auth::id(), $reason);
        } catch (ValidationException $exception) {
            Notification::make()
                ->title('Image was not changed')
                ->body($this->validationMessage($exception))
                ->warning()
                ->send();

            return;
        }

        $expected = $decision === 'approve'
            ? ExternalAgentLifestyleSubmission::STATUS_APPROVED
            : ExternalAgentLifestyleSubmission::STATUS_REJECTED;
        if ($updated->status !== $expected) {
            Notification::make()
                ->title('Already reviewed')
                ->body('This submission has already been reviewed.')
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title($decision === 'approve' ? 'Gallery image updated' : 'API update rejected')
            ->success()
            ->send();
        $this->refreshQueue();
    }

    private function decideCurrent(string $decision): void
    {
        abort_unless(self::canReview(), 403);
        $submission = $this->reviewSubmission();
        if (! $submission instanceof ExternalAgentLifestyleSubmission) {
            $this->closeReview();

            return;
        }
        if ($submission->status !== ExternalAgentLifestyleSubmission::STATUS_PENDING) {
            Notification::make()
                ->title('Already reviewed')
                ->body('This submission has already been reviewed.')
                ->warning()
                ->send();

            return;
        }

        try {
            $updated = $decision === 'approve'
                ? app(ExternalAgentLifestyleSubmissionService::class)->approve($submission, (int) Auth::id())
                : app(ExternalAgentLifestyleSubmissionService::class)->reject($submission, (int) Auth::id(), $this->rejectionReason);
        } catch (ValidationException $exception) {
            Notification::make()
                ->title('Image was not changed')
                ->body($this->validationMessage($exception))
                ->warning()
                ->send();

            return;
        }

        $expected = $decision === 'approve'
            ? ExternalAgentLifestyleSubmission::STATUS_APPROVED
            : ExternalAgentLifestyleSubmission::STATUS_REJECTED;
        if ($updated->status !== $expected) {
            Notification::make()
                ->title('Already reviewed')
                ->body('This submission has already been reviewed.')
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title($decision === 'approve' ? 'Gallery image updated' : 'API update rejected')
            ->success()
            ->send();
        $this->advanceAfterDecision($submission);
        $this->refreshQueue();
    }

    private function advanceAfterDecision(ExternalAgentLifestyleSubmission $current): void
    {
        $this->rejectionReason = '';
        $next = $this->findNextPending($current);
        if ($next instanceof ExternalAgentLifestyleSubmission) {
            $this->reviewSubmissionId = $next->id;

            return;
        }

        $this->reviewSubmissionId = null;
        $this->dispatch('close-modal', id: 'review-api-submission');
    }

    private function findNextPending(?ExternalAgentLifestyleSubmission $current): ?ExternalAgentLifestyleSubmission
    {
        $pending = ExternalAgentLifestyleSubmission::query()
            ->where('status', ExternalAgentLifestyleSubmission::STATUS_PENDING);
        if (! $current instanceof ExternalAgentLifestyleSubmission) {
            return $pending->orderBy('product_id')->orderBy('id')->first();
        }

        $next = (clone $pending)
            ->where('id', '!=', $current->id)
            ->where(function (Builder $query) use ($current): void {
                $query->where('product_id', '>', $current->product_id)
                    ->orWhere(function (Builder $query) use ($current): void {
                        $query->where('product_id', $current->product_id)
                            ->where('id', '>', $current->id);
                    });
            })
            ->orderBy('product_id')
            ->orderBy('id')
            ->first();
        if ($next instanceof ExternalAgentLifestyleSubmission) {
            return $next;
        }

        return $pending
            ->where('id', '!=', $current->id)
            ->orderBy('product_id')
            ->orderBy('id')
            ->first();
    }

    private function reviewSubmission(): ?ExternalAgentLifestyleSubmission
    {
        if ($this->reviewSubmissionId === null) {
            return null;
        }

        return ExternalAgentLifestyleSubmission::query()->find($this->reviewSubmissionId);
    }

    private function submissionLabel(ExternalAgentLifestyleSubmission $submission): string
    {
        $sku = ApiImageSubmissionPreview::sku($submission->product);

        return $sku !== '—' ? $sku : 'Submission '.$submission->id;
    }

    private function validationMessage(ValidationException $exception): string
    {
        $message = collect($exception->errors())->flatten()->first();

        return is_string($message) && $message !== '' ? $message : 'The submission could not be reviewed.';
    }

    /**
     * @param  array{accepted: int, rejected: int, successes: list<array{sku: string, action: string}>, failures: list<array{sku: string, reason: string}>}  $result
     */
    private function notifyBulkResult(array $result): void
    {
        $failures = $result['failures'];
        $accepted = $result['accepted'];
        $rejected = $result['rejected'];
        if ($accepted === 0 && $rejected === 0 && $failures === []) {
            return;
        }

        $lines = [];
        foreach ($result['successes'] as $success) {
            $lines[] = $success['action'].' '.$success['sku'].'.';
        }
        foreach ($failures as $failure) {
            $lines[] = $failure['sku'].': '.$failure['reason'];
        }

        $title = trim(implode(', ', array_filter([
            $accepted > 0 ? $accepted.' accepted' : null,
            $rejected > 0 ? $rejected.' rejected' : null,
            $failures !== [] ? count($failures).' failed' : null,
        ])));

        Notification::make()
            ->title($title !== '' ? $title : 'Review finished')
            ->body(implode(' ', array_slice($lines, 0, 8)))
            ->status($failures === [] ? 'success' : (($accepted + $rejected) > 0 ? 'warning' : 'danger'))
            ->persistent()
            ->send();
    }

    private function refreshQueue(): void
    {
        $this->dispatch('api-image-submissions-updated', pending: self::pendingCount());
    }

    private static function pendingCount(): int
    {
        return ExternalAgentLifestyleSubmission::query()
            ->where('status', ExternalAgentLifestyleSubmission::STATUS_PENDING)
            ->count();
    }

}
