<x-filament-panels::page>
    @php
        $counts = $this->summaryCounts();
        $statusFilter = data_get($this->tableFilters, 'status.value');
        $preview = $this->reviewPreview();
        $queueUrl = \App\Filament\Pages\ApiImageSubmissions::getUrl();
    @endphp

    <div class="mb-4 flex flex-wrap gap-2">
        <x-filament::button size="sm" :color="$statusFilter === 'pending' ? 'warning' : 'gray'" wire:click="filterStatus('pending')">
            Pending {{ $counts['pending'] }}
        </x-filament::button>
        <x-filament::button size="sm" :color="$statusFilter === 'approved' ? 'success' : 'gray'" wire:click="filterStatus('approved')">
            Accepted {{ $counts['approved'] }}
        </x-filament::button>
        <x-filament::button size="sm" :color="$statusFilter === 'rejected' ? 'danger' : 'gray'" wire:click="filterStatus('rejected')">
            Rejected {{ $counts['rejected'] }}
        </x-filament::button>
        <x-filament::button size="sm" :color="blank($statusFilter) ? 'primary' : 'gray'" wire:click="filterStatus('')">
            All
        </x-filament::button>
    </div>

    @if ($bulkResult !== [])
        <div class="mb-4 rounded-lg border border-gray-200 bg-white p-3 text-sm leading-6 dark:border-gray-700 dark:bg-gray-900">
            <div class="mb-2 flex items-center justify-between gap-3">
                <p class="font-medium">
                    {{ $bulkResult['accepted'] }} accepted, {{ $bulkResult['rejected'] }} rejected, {{ count($bulkResult['failures']) }} failed.
                </p>
                <x-filament::button size="sm" color="gray" wire:click="dismissBulkResult">Dismiss</x-filament::button>
            </div>
            @if ($bulkResult['successes'] !== [] || $bulkResult['failures'] !== [])
                <ul class="list-disc space-y-1 pl-5">
                    @foreach ($bulkResult['successes'] as $success)
                        <li>{{ $success['action'] }} {{ $success['sku'] }}.</li>
                    @endforeach
                    @foreach ($bulkResult['failures'] as $failure)
                        <li>{{ $failure['sku'] }}: {{ $failure['reason'] }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    <div class="api-submission-queue">
        {{ $this->table }}
    </div>

    <x-filament::modal
        id="review-api-submission"
        width="7xl"
        sticky-header
        sticky-footer
        :close-by-clicking-away="false"
        :extra-modal-window-attribute-bag="new \Illuminate\View\ComponentAttributeBag(['class' => 'api-lifestyle-modal'])"
    >
        <x-slot name="heading">API image submission</x-slot>
        <x-slot name="description">
            @if (is_array($preview) && ($preview['reviewStatus'] ?? null) === 'Pending')
                Accepting updates the local gallery only. Shopify is not updated.
            @elseif (is_array($preview))
                This submission has already been reviewed.
            @endif
        </x-slot>

        @if (is_array($preview))
            <div wire:key="api-submission-review-{{ $this->reviewSubmissionId }}">
                @include('filament.partials.api-lifestyle-submission-preview', $preview)
            </div>
        @endif

        <x-slot name="footer">
            <div class="flex w-full flex-wrap items-end justify-end gap-2">
                @if (is_array($preview) && ($preview['reviewStatus'] ?? null) === 'Pending')
                    <div class="me-auto min-w-64 flex-1">
                        <label class="mb-1 block text-sm font-medium" for="api-submission-rejection-reason">Rejection reason</label>
                        <textarea
                            id="api-submission-rejection-reason"
                            wire:model="rejectionReason"
                            rows="2"
                            maxlength="2000"
                            class="w-full rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-900"
                            placeholder="Optional"
                        ></textarea>
                    </div>
                    <x-filament::button color="gray" wire:click="closeReview">Close</x-filament::button>
                    <x-filament::button color="gray" wire:click="nextPending">Next pending</x-filament::button>
                    <x-filament::button color="danger" wire:click="rejectReview" wire:confirm="Reject this submission? The gallery will not change.">Reject</x-filament::button>
                    <x-filament::button color="success" wire:click="acceptReview" wire:confirm="Accept this submission into the local gallery? Shopify will not be updated.">Accept</x-filament::button>
                @else
                    <x-filament::button color="gray" wire:click="closeReview">Close</x-filament::button>
                    <x-filament::button color="gray" wire:click="nextPending">Next pending</x-filament::button>
                @endif
            </div>
        </x-slot>
    </x-filament::modal>

    <x-filament::modal id="reject-api-submission" width="md" :close-by-clicking-away="false">
        <x-slot name="heading">Reject submission</x-slot>
        <x-slot name="description">The gallery will not change. A reason is optional.</x-slot>
        <label class="mb-1 block text-sm font-medium" for="api-submission-listing-rejection-reason">Rejection reason</label>
        <textarea
            id="api-submission-listing-rejection-reason"
            wire:model="rejectionReason"
            rows="3"
            maxlength="2000"
            class="w-full rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-900"
            placeholder="Optional"
        ></textarea>
        <x-slot name="footer">
            <x-filament::button color="gray" wire:click="cancelListingReject">Cancel</x-filament::button>
            <x-filament::button color="danger" wire:click="confirmListingReject">Reject</x-filament::button>
        </x-slot>
    </x-filament::modal>

    <div
        class="api-submission-lightbox"
        x-data="{ open: false, src: '', label: '' }"
        x-show="open"
        x-cloak
        x-on:open-submission-photo.window="open = true; src = $event.detail.url ?? $event.detail?.[0]?.url ?? ''; label = $event.detail.label ?? $event.detail?.[0]?.label ?? 'Photograph'"
        x-on:keydown.escape.window="open = false; src = ''"
    >
        <div class="api-submission-lightbox__bar">
            <span x-text="label"></span>
            <button type="button" x-on:click="open = false; src = ''">Close</button>
        </div>
        <div class="api-submission-lightbox__stage" x-on:click.self="open = false; src = ''">
            <template x-if="src">
                <img x-bind:src="src" x-bind:alt="label">
            </template>
        </div>
    </div>

    <style>
        .fi-page:has(.api-submission-queue) section.flex { gap: 0.75rem; padding-top: 1rem; padding-bottom: 1rem; }
        .fi-page:has(.api-submission-queue) .gap-y-8 { row-gap: 0.75rem; }
        .api-submission-queue .fi-ta-table { table-layout: fixed; }
        .api-submission-queue .fi-ta-table > thead > tr > th:first-child,
        .api-submission-queue .fi-ta-table > tbody > tr > td:first-child { width: 3.25rem; }
        .api-submission-queue .fi-ta-row { align-items: center; }
        .api-submission-queue .fi-ta-cell { padding-top: 0.65rem; padding-bottom: 0.65rem; vertical-align: middle; }
        .api-submission-queue .fi-ta-col-wrp { width: 100%; }
        .api-submission-row { display: flex; align-items: center; gap: 1rem 1.25rem; width: 100%; min-width: 0; }
        .api-submission-frame { position: relative; display: flex; align-items: center; justify-content: center; width: 152px; flex: 0 0 152px; aspect-ratio: 4 / 5; margin: 0; padding: 0; overflow: hidden; border: 1px solid #e5e7eb; border-radius: 0.5rem; background: #f3f4f6; color: #6b7280; font-size: 0.75rem; cursor: zoom-in; }
        .api-submission-frame:focus { outline: none; }
        .api-submission-frame:focus-visible { outline: 2px solid #fdba74; outline-offset: 2px; }
        .api-submission-frame img { width: 100%; height: 100%; object-fit: cover; object-position: center; display: block; }
        .api-submission-frame img.is-native { width: auto; height: auto; max-width: 100%; max-height: 100%; object-fit: contain; }
        .api-submission-zoom { position: absolute; right: 0.35rem; bottom: 0.35rem; display: flex; align-items: center; justify-content: center; width: 1.5rem; height: 1.5rem; border-radius: 999px; background: rgba(255, 255, 255, 0.94); color: #374151; box-shadow: 0 1px 2px rgba(17, 24, 39, 0.16); pointer-events: none; }
        .api-submission-zoom svg { width: 0.85rem; height: 0.85rem; }
        .api-submission-meta { flex: 1 1 auto; min-width: 0; color: #111827; font-size: 0.875rem; line-height: 1.25rem; }
        .api-submission-meta p { margin: 0; }
        .api-submission-name { font-weight: 650; font-size: 0.95rem; line-height: 1.3rem; }
        .api-submission-name a { color: inherit; text-decoration: none; }
        .api-submission-name a:hover { text-decoration: underline; text-underline-offset: 2px; }
        .api-submission-sku, .api-submission-quiet, .api-submission-secondary { color: #6b7280; }
        .api-submission-pills { display: flex; flex-wrap: wrap; gap: 0.3rem; margin: 0.28rem 0 0.35rem; }
        .api-submission-pill { display: inline-flex; align-items: center; border-radius: 0.375rem; background: #f3f4f6; color: #374151; font-size: 0.75rem; font-weight: 600; line-height: 1rem; padding: 0.12rem 0.4rem; }
        .api-submission-pill--draft { background: #ffedd5; color: #c2410c; }
        .api-submission-pill--active { background: #dcfce7; color: #15803d; }
        .api-submission-operation { font-weight: 650; }
        .api-submission-alt { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: anywhere; margin-top: 0.1rem; }
        .api-submission-secondary { display: flex; flex-wrap: wrap; align-items: center; gap: 0.35rem 0.7rem; margin-top: 0.35rem; font-size: 0.75rem; line-height: 1rem; }
        .api-submission-secondary svg { width: 0.9rem; height: 0.9rem; flex: 0 0 auto; }
        .api-submission-actions { display: flex; flex: 0 0 7.5rem; flex-direction: column; gap: 0.4rem; width: 7.5rem; margin-left: auto; }
        .api-submission-actions .fi-btn { width: 100%; }
        .api-submission-lightbox { position: fixed; inset: 0; z-index: 80; display: flex; flex-direction: column; background: rgba(28, 25, 23, 0.92); }
        .api-submission-lightbox[x-cloak] { display: none !important; }
        .api-submission-lightbox__bar { display: flex; align-items: center; justify-content: flex-end; gap: 0.75rem; padding: 0.75rem; }
        .api-submission-lightbox__bar span { margin-right: auto; color: #fafaf9; font-size: 0.875rem; }
        .api-submission-lightbox__bar button { appearance: none; border: 1px solid #d1d5db; border-radius: 0.5rem; background: #fff; color: #374151; font: inherit; font-size: 0.875rem; font-weight: 600; padding: 0.375rem 0.75rem; cursor: pointer; }
        .api-submission-lightbox__stage { flex: 1; min-height: 0; display: flex; align-items: center; justify-content: center; }
        .api-submission-lightbox__stage img { max-width: 92vw; max-height: 84vh; width: auto; height: auto; object-fit: contain; }
        @media (max-width: 720px) {
            .api-submission-row { flex-wrap: wrap; }
            .api-submission-frame { width: 140px; flex-basis: 140px; }
            .api-submission-actions { width: 100%; flex-basis: auto; flex-direction: row; }
            .api-submission-actions .fi-btn { width: auto; flex: 1 1 0; }
        }
    </style>

    <script>
        window.apiSubmissionFit = function (img) {
            const frame = img.parentElement;
            if (!frame) {
                return;
            }
            const longest = Math.max(img.naturalWidth, img.naturalHeight);
            const box = Math.max(frame.clientWidth, frame.clientHeight);
            img.classList.toggle('is-native', longest > 0 && box > 0 && longest < box);
        };
        if (!window.apiImageSubmissionBadgeBound) {
            window.apiImageSubmissionBadgeBound = true;
            const queueUrl = @json($queueUrl);
            document.addEventListener('api-image-submissions-updated', (event) => {
                const pending = event.detail?.pending ?? event.detail?.[0]?.pending;
                if (pending === undefined || pending === null) {
                    return;
                }
                const link = document.querySelector(`a[href="${queueUrl}"]`);
                if (!link) {
                    return;
                }
                let badge = link.querySelector('.fi-badge');
                const count = Number(pending);
                if (!Number.isFinite(count) || count <= 0) {
                    badge?.remove();
                    return;
                }
                if (!badge) {
                    badge = document.createElement('span');
                    badge.className = 'fi-badge';
                    link.appendChild(badge);
                }
                const label = badge.querySelector('span') ?? badge;
                label.textContent = String(count);
            });
        }
    </script>
</x-filament-panels::page>
