<?php

namespace App\Filament\Resources\NewProductDraftResource\Pages;

use App\Enums\PermissionEnum;
use App\Filament\Resources\NewProductDraftResource;
use App\Filament\Resources\ProductResource;
use App\Jobs\ProductShopifyUpdateJob;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Services\NewProductDraftProductSync;
use App\Services\StackBundleSellabilityService;
use App\Services\StackCompareAtPriceService;
use App\Services\StackSellabilityShopifyPushService;
use App\Services\StackSellabilitySlackNotifier;
use Filament\Notifications\Notification;
use Filament\Actions;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class EditNewProductDraft extends EditRecord
{
    protected static string $resource = NewProductDraftResource::class;
    protected ?bool $hasUnsavedDataChangesAlert = true;
    protected int $editLockMinutes = 15;
    /** @var array<int, string> */
    protected array $savedDraftAttributes = [];
    /** @var array<int, int> */
    protected array $bundleProductIdsBeforeSave = [];

    public function mount(int | string $record): void
    {
        parent::mount($record);

        $this->refreshCalculatedStackCompareAt();
        $this->acquireEditLock();

        if ($this->record instanceof NewProductDraft && $this->record->isPendingApproval()) {
            Notification::make()
                ->title('Draft pending approval')
                ->body('This draft already has an approval recorded and is pending the current approval cycle. Editing is disabled until that approval cycle is completed.')
                ->warning()
                ->persistent()
                ->send();
        }

        if ($this->hasBlockingShopifyWarnings()) {
            Notification::make()
                ->title('Shopify conflicts detected')
                ->body('This draft has unresolved Shopify sync warnings. Non-conflicting changes can still be saved, but conflicting field changes will not be applied until you resolve them at the top.')
                ->warning()
                ->persistent()
                ->send();
        }
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->bundleProductIdsBeforeSave = $this->normalizeBundleProductIdsForComparison(
            $this->record?->getRawOriginal('bundle_product_ids') ?? $this->record?->bundle_product_ids ?? null
        );

        $data = NewProductDraftResource::mutateDraftFormData($data, $this->record);
        $this->savedDraftAttributes = $this->syncableDraftAttributes(array_keys($data));

        return $data;
    }

    protected function afterSave(): void
    {
        try {
            $this->syncSavedDraftFieldsToProduct();
            $this->syncSeoDraftToProduct();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Draft saved with sync warning')
                ->body("The draft was saved, but the linked product sync could not complete: {$e->getMessage()}")
                ->warning()
                ->send();
        }

        try {
            $this->enforceStackSellabilityAfterAssociationSave();
        } catch (\Throwable $e) {
            report($e);

            Notification::make()
                ->title('Draft saved with stack warning')
                ->body("The draft was saved, but stack sellability could not be checked: {$e->getMessage()}")
                ->warning()
                ->send();
        }

        $this->refreshEditLock();
        $this->refreshCalculatedStackCompareAt();

        $freshRecord = $this->record?->fresh();
        $linkedProduct = $freshRecord instanceof NewProductDraft
            ? NewProductDraftResource::linkedProductForDraft($freshRecord)
            : null;
        if (($linkedProduct?->has_errors ?? false) === true) {
            $errorFields = $linkedProduct?->error_fields;
            $fieldSummary = '';

            if (is_array($errorFields)) {
                $fieldSummary = collect($errorFields)
                    ->map(fn (mixed $field): string => trim((string) $field))
                    ->filter()
                    ->values()
                    ->implode(', ');
            }

            Notification::make()
                ->title('Draft saved')
                ->body(
                    $fieldSummary !== ''
                        ? "This draft still has unresolved product errors: {$fieldSummary}. Saving is allowed, but approval stays blocked until the errors are fixed."
                        : 'This draft still has unresolved product errors. Saving is allowed, but approval stays blocked until the errors are fixed.'
                )
                ->warning()
                ->send();
        }
    }

    protected function getSaveFormAction(): Actions\Action
    {
        return parent::getSaveFormAction()
            ->disabled(fn (): bool => $this->isLockedByAnotherUser() || $this->isPendingApprovalLocked())
            ->tooltip(fn (): ?string => $this->isPendingApprovalLocked()
                ? 'This draft is already pending approval. Finish the current approval cycle before editing it again.'
                : ($this->hasBlockingShopifyWarnings()
                ? 'Conflicting field changes will not be applied until you resolve the Shopify warnings at the top. Non-conflicting changes can still be saved.'
                : ($this->isLockedByAnotherUser()
                    ? 'Another user is actively editing this draft. Saving is locked until that edit session expires or is released.'
                    : null)));
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('editLifestyleImagePosition')
                ->label('Lifestyle Image Position (LIP)')
                ->disabled(fn (): bool => $this->isLockedByAnotherUser() || $this->isPendingApprovalLocked())
                ->fillForm(fn (): array => ['position' => $this->record->fresh()->lifestyle_image_position])
                ->form([
                    TextInput::make('position')
                        ->label('Lifestyle Image Position (LIP)')
                        ->rules(NewProductDraft::LIFESTYLE_IMAGE_POSITION_RULES)
                        ->helperText('Leave blank to clear the position.'),
                ])
                ->action(function (array $data): void {
                    DB::transaction(function () use ($data): void {
                        $draft = NewProductDraft::query()->lockForUpdate()->findOrFail($this->record->getKey());
                        abort_unless(NewProductDraftResource::canEdit($draft), 403);

                        if ($draft->isPendingApproval() || $draft->isActivelyEditedByAnotherUser(Auth::id())) {
                            throw ValidationException::withMessages(['position' => 'This draft is currently locked for editing.']);
                        }

                        $position = $data['position'] ?? null;
                        if (blank($position)) {
                            $position = null;
                        } else {
                            $position = (int) $position;
                        }

                        NewProductDraft::query()->whereKey($draft->id)->update(['lifestyle_image_position' => $position]);
                        $this->record->lifestyle_image_position = $position;
                    });
                }),
            Actions\Action::make('pushApprovedDraft')
                ->label('Push Approved Draft to Shopify')
                ->icon('heroicon-o-cloud-arrow-up')
                ->visible(fn (): bool => $this->approvedProductForDraftPush() !== null)
                ->requiresConfirmation()
                ->modalDescription('Sends the saved and approved values from the linked product. Save any open draft changes before pushing.')
                ->action(function (): void {
                    $product = $this->approvedProductForDraftPush();
                    if ($product === null) {
                        return;
                    }
                    $draft = $this->record->fresh();
                    if ($draft === null || ! NewProductDraftResource::draftPricesAreStaged($draft)) {
                        Notification::make()
                            ->title('Save and approve the draft prices before pushing')
                            ->warning()
                            ->send();

                        return;
                    }

                    ProductShopifyUpdateJob::dispatch([$product->id], Auth::id());
                    Notification::make()->title('Approved draft queued for Shopify')->success()->send();
                }),
            Actions\Action::make('refreshEditLock')
                ->label('Refresh Edit Lock')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->visible(fn (): bool => !$this->isLockedByAnotherUser())
                ->action(function (): void {
                    $this->refreshEditLock();
                }),
            Actions\Action::make('releaseEditLock')
                ->label('Done Editing')
                ->icon('heroicon-o-lock-open')
                ->color('gray')
                ->visible(fn (): bool => !$this->isLockedByAnotherUser() && $this->currentUserOwnsLock())
                ->action(function (): void {
                    $this->releaseEditLock();

                    Notification::make()
                        ->title('Edit lock released')
                        ->success()
                        ->send();
                }),
            Actions\Action::make('withdrawFromApproval')
                ->label('Withdraw Approval')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('warning')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->record instanceof NewProductDraft && $this->record->isPendingApproval())
                ->action(function (): void {
                    if (!$this->record instanceof NewProductDraft) {
                        return;
                    }

                    $result = NewProductDraftResource::withdrawDraftFromApproval($this->record, (int) Auth::id());
                    $this->record = $this->record->fresh(['editingUser']) ?? $this->record;
                    $this->refreshEditLock();

                    Notification::make()
                        ->title('Draft withdrawn from approval')
                        ->body("Removed {$result['removed']} approval record(s).")
                        ->warning()
                        ->send();
                }),
            Actions\Action::make('editImagesAndVariants')
                ->label('Edit Product')
                ->icon('heroicon-o-photo')
                ->color('gray')
                ->visible(fn (): bool => $this->record instanceof NewProductDraft
                    && NewProductDraftResource::linkedProductForDraft($this->record) !== null)
                ->url(function (): ?string {
                    if (!$this->record instanceof NewProductDraft) {
                        return null;
                    }

                    $product = NewProductDraftResource::linkedProductForDraft($this->record);
                    if (!$product instanceof Product) {
                        return null;
                    }

                    return ProductResource::getUrl('edit', [
                        'record' => $product,
                        'activeRelationManager' => '1',
                    ]) . '#relationManager1';
                }),
        ];
    }

    private function approvedProductForDraftPush(): ?Product
    {
        if (! (Auth::user()?->can(PermissionEnum::ShopifyPushProducts->value) ?? false)
            || $this->isLockedByAnotherUser() || ! $this->record instanceof NewProductDraft) {
            return null;
        }
        $draft = $this->record->fresh();
        if ($draft === null || $draft->isPendingApproval() || $draft->isBlockedFromShopifyMissing()
            || $draft->shopifySyncWarnings() !== []) {
            return null;
        }
        $product = NewProductDraftResource::linkedProductForDraft($draft);

        return $product?->isApprovedByTwo() && filled($product->shopify_id) ? $product : null;
    }

    public function resolveSingleShopifyWarningUsingShopify(string $field): void
    {
        if (!$this->record instanceof NewProductDraft) {
            return;
        }

        $result = NewProductDraftResource::resolveSingleShopifyWarning(
            $this->record->fresh() ?? $this->record,
            $field,
            'shopify'
        );

        if (!$result['resolved']) {
            Notification::make()
                ->title('Warning not resolved')
                ->body('That Shopify warning could not be found. Refresh the page and try again.')
                ->warning()
                ->send();

            return;
        }

        $this->record = $this->record->fresh(['editingUser']) ?? $this->record;

        Notification::make()
            ->title('Shopify value applied')
            ->success()
            ->send();

        $this->redirect(static::getResource()::getUrl('edit', ['record' => $this->record]));
    }

    public function resolveSingleShopifyWarningKeepingDraft(string $field): void
    {
        if (!$this->record instanceof NewProductDraft) {
            return;
        }

        $result = NewProductDraftResource::resolveSingleShopifyWarning(
            $this->record->fresh() ?? $this->record,
            $field,
            'draft'
        );

        if (!$result['resolved']) {
            Notification::make()
                ->title('Warning not resolved')
                ->body('That Shopify warning could not be found. Refresh the page and try again.')
                ->warning()
                ->send();

            return;
        }

        $this->record = $this->record->fresh(['editingUser']) ?? $this->record;

        Notification::make()
            ->title('Draft value kept')
            ->body($result['synced'] ? 'That field was synced back to Products.' : null)
            ->success()
            ->send();

        $this->redirect(static::getResource()::getUrl('edit', ['record' => $this->record]));
    }

    private function hasBlockingShopifyWarnings(): bool
    {
        return (($this->record?->shopifySyncWarningCount() ?? 0) > 0);
    }

    private function isPendingApprovalLocked(): bool
    {
        return $this->record instanceof NewProductDraft
            && $this->record->isPendingApproval();
    }

    public function refreshEditorLockStatus(): void
    {
        $this->record = $this->record->fresh(['editingUser']) ?? $this->record;

        if (!$this->isLockedByAnotherUser()) {
            $this->refreshEditLock();
        }
    }

    public function editLockStatusHtml(): HtmlString
    {
        $this->record = $this->record->fresh(['editingUser']) ?? $this->record;

        $editorName = e((string) ($this->record?->editingUser?->name ?? $this->record?->editingUser?->email ?? 'Another user'));
        $expiresAt = $this->record?->editing_expires_at?->diffForHumans();

        if ($this->isLockedByAnotherUser()) {
            $suffix = $expiresAt ? " Lock expires {$expiresAt}." : '';

            return new HtmlString(
                "<div class='rounded-xl border border-warning-300 bg-warning-50 px-4 py-3 text-sm text-warning-900'>"
                . "<strong>{$editorName}</strong> is actively editing this draft. Saving is locked for other users.{$suffix}"
                . '</div>'
            );
        }

        if ($this->currentUserOwnsLock()) {
            $suffix = $expiresAt ? " Lock refreshes until {$expiresAt} if this page stays open." : '';

            return new HtmlString(
                "<div class='rounded-xl border border-success-300 bg-success-50 px-4 py-3 text-sm text-success-900'>"
                . "You currently hold the edit lock for this draft.{$suffix}"
                . '</div>'
            );
        }

        return new HtmlString(
            "<div class='rounded-xl border border-gray-300 bg-gray-50 px-4 py-3 text-sm text-gray-800'>"
            . 'This draft is not currently locked by another user.'
            . '</div>'
        );
    }

    protected function acquireEditLock(): void
    {
        $userId = Auth::id();
        if (!$userId || !$this->record instanceof NewProductDraft) {
            return;
        }

        $this->record->clearExpiredEditLock($this->editLockMinutes);
        if (!$this->record->acquireEditLock($userId, $this->editLockMinutes)) {
            $this->record = $this->record->fresh(['editingUser']) ?? $this->record;

            Notification::make()
                ->title('Draft is being edited')
                ->body($this->lockedByAnotherUserMessage())
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        $this->record = $this->record->fresh(['editingUser']) ?? $this->record;
    }

    protected function refreshEditLock(): void
    {
        $userId = Auth::id();
        if (!$userId || !$this->record instanceof NewProductDraft) {
            return;
        }

        $this->record->refreshEditLock($userId, $this->editLockMinutes);
        $this->record = $this->record->fresh(['editingUser']) ?? $this->record;
    }

    protected function releaseEditLock(): void
    {
        $userId = Auth::id();
        if (!$this->record instanceof NewProductDraft) {
            return;
        }

        $this->record->releaseEditLock($userId);
        $this->record = $this->record->fresh(['editingUser']) ?? $this->record;
    }

    protected function currentUserOwnsLock(): bool
    {
        $userId = Auth::id();

        return $userId !== null
            && (int) ($this->record?->editing_user_id ?? 0) === $userId
            && $this->record?->editing_expires_at !== null
            && $this->record->editing_expires_at->isFuture();
    }

    protected function isLockedByAnotherUser(): bool
    {
        return $this->record instanceof NewProductDraft
            && $this->record->isActivelyEditedByAnotherUser(Auth::id(), $this->editLockMinutes);
    }

    protected function lockedByAnotherUserMessage(): string
    {
        $editor = $this->record?->editingUser?->name ?: $this->record?->editingUser?->email ?: 'Another user';
        $expiresAt = $this->record?->editing_expires_at?->diffForHumans();

        return $expiresAt
            ? "{$editor} is actively editing this draft. The lock expires {$expiresAt}."
            : "{$editor} is actively editing this draft.";
    }

    private function refreshCalculatedStackCompareAt(): void
    {
        if (! $this->record instanceof NewProductDraft || ! $this->recordHasStackComponents($this->record)) {
            return;
        }

        $record = $this->record->fresh(['editingUser']) ?? $this->record;
        app(StackCompareAtPriceService::class)->applyToDraft($record);
        $this->record = $record->fresh(['editingUser']) ?? $record;
        $this->form->model($this->record);
        $this->fillForm();
    }

    private function recordHasStackComponents(NewProductDraft $record): bool
    {
        foreach ((array) $record->bundle_product_ids as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, string> $attributes
     * @return array<int, string>
     */
    private function syncableDraftAttributes(array $attributes): array
    {
        $blocked = [
            'handle',
            'shopify_id',
            'origin',
            'created_by',
            'shopify_sync_warnings',
            'editing_user_id',
            'editing_started_at',
            'editing_expires_at',
            'approval_version',
        ];

        return array_values(array_filter(
            array_unique(array_map('strval', $attributes)),
            static fn (string $attribute): bool => $attribute !== '' && !in_array($attribute, $blocked, true)
        ));
    }

    private function syncSavedDraftFieldsToProduct(): void
    {
        if (!$this->record instanceof NewProductDraft) {
            return;
        }

        if ($this->savedDraftAttributes === []) {
            return;
        }

        app(NewProductDraftProductSync::class)->syncToExistingProduct(
            $this->record->fresh() ?? $this->record,
            ensureApprovalReset: true,
            attributes: $this->savedDraftAttributes
        );

        $this->savedDraftAttributes = [];
        $this->record = $this->record->fresh(['editingUser']) ?? $this->record;
    }

    private function syncSeoDraftToProduct(): void
    {
        if (!$this->record instanceof NewProductDraft) {
            return;
        }

        NewProductDraftResource::mirrorSeoDraftToProduct(
            $this->record->fresh() ?? $this->record
        );

        $this->record = $this->record->fresh(['editingUser']) ?? $this->record;
    }

    private function enforceStackSellabilityAfterAssociationSave(): void
    {
        if (!$this->record instanceof NewProductDraft) {
            return;
        }

        $record = $this->record->fresh() ?? $this->record;
        $bundleProductIdsAfterSave = $this->normalizeBundleProductIdsForComparison($record->bundle_product_ids);

        if ($bundleProductIdsAfterSave === $this->bundleProductIdsBeforeSave) {
            return;
        }

        $this->bundleProductIdsBeforeSave = $bundleProductIdsAfterSave;
        $this->record = $record;

        if ($bundleProductIdsAfterSave === []) {
            return;
        }

        $summary = app(StackBundleSellabilityService::class)->enforceForAffectedStacks(
            [(int) $record->id],
            Auth::id(),
            ['refresh_components' => true]
        );
        $summary['source'] = 'Draft stack association update';
        $summary = app(StackSellabilityShopifyPushService::class)->queuePushForChangedStacks($summary, Auth::id());

        app(StackSellabilitySlackNotifier::class)->notifyIfChanged($summary);
        $this->notifyStackAssociationEnforcement($summary);

        $this->record = $this->record->fresh(['editingUser']) ?? $this->record;
    }

    /**
     * @param array<string, mixed> $summary
     */
    private function notifyStackAssociationEnforcement(array $summary): void
    {
        $forced = (int) ($summary['forced_unsellable'] ?? 0);
        $restored = (int) ($summary['restored_sellable'] ?? 0);
        $refreshFailures = (int) ($summary['shopify_component_refresh_failures'] ?? 0);
        $pushVariants = (int) ($summary['shopify_push_queued_variants'] ?? 0);

        if ($refreshFailures > 0) {
            Notification::make()
                ->title('Stack check incomplete')
                ->body('Associated products were saved, but at least one component could not be refreshed from Shopify. The stack was not changed.')
                ->warning()
                ->send();

            return;
        }

        if (($forced + $restored) === 0) {
            return;
        }

        $action = $forced > 0
            ? 'marked unsellable'
            : 'restored to sellable';
        $pushMessage = $pushVariants > 0
            ? "Queued {$pushVariants} Shopify variant push(es)."
            : 'No Shopify push was queued.';

        Notification::make()
            ->title('Stack sellability updated')
            ->body("The stack was {$action} after checking its associated products. {$pushMessage}")
            ->color($forced > 0 ? 'warning' : 'success')
            ->send();
    }

    /**
     * @return array<int, int>
     */
    private function normalizeBundleProductIdsForComparison(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = json_last_error() === JSON_ERROR_NONE
                ? $decoded
                : explode(',', $value);
        }

        if (!is_array($value)) {
            return [];
        }

        return collect($value)
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
