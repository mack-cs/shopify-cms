<div style="display: grid; gap: 1.5rem;">
    @forelse ($submissions as $submission)
        <section style="display: grid; gap: 0.75rem; padding-bottom: 1.25rem; border-bottom: 1px solid #e5e7eb;">
            @include('filament.partials.api-lifestyle-submission-preview', $submission)
            <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
                <button
                    type="button"
                    wire:click="rejectPendingSubmission({{ (int) $submission['id'] }})"
                    wire:confirm="Rejecting leaves the current gallery unchanged."
                    style="border: 1px solid #d1d5db; border-radius: 0.5rem; background: #fff; color: #b91c1c; font: inherit; font-size: 0.875rem; font-weight: 600; padding: 0.5rem 0.75rem; cursor: pointer;"
                >Reject</button>
                <button
                    type="button"
                    wire:click="approvePendingSubmission({{ (int) $submission['id'] }})"
                    wire:confirm="This updates the local gallery only. Shopify is not changed."
                    style="border: 1px solid #111827; border-radius: 0.5rem; background: #111827; color: #fff; font: inherit; font-size: 0.875rem; font-weight: 600; padding: 0.5rem 0.75rem; cursor: pointer;"
                >{{ ($submission['operation'] ?? 'insert') === 'replace' ? 'Replace gallery image' : 'Add to gallery' }}</button>
            </div>
        </section>
    @empty
        <p>No image submissions are waiting for review.</p>
    @endforelse
</div>
