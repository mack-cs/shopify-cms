@php
    $record = $getRecord();
    $progress = $record->deductionProgress();
    $active = $record->deductionIsActive();
    $throttled = $record->inventory_update_status === 'throttled';
@endphp

<div @if($active) wire:poll.4s="refreshProcessingStatus" @endif class="space-y-3">
    @if($active && $throttled)
        <p>Shopify is temporarily limiting API requests. Inventory processing will resume automatically.</p>
    @elseif($active)
        <p>Your order has been created successfully. Shopify inventory deductions are being processed in the background. You can safely leave this page. A confirmation email will be sent once processing is complete.</p>
    @endif

    <p>
        {{ $progress['completed'] }} of {{ $progress['total'] }} inventory lines completed
        ({{ $progress['percent'] }}%).
        {{ $progress['pending'] }} pending,
        {{ $progress['failed'] }} failed.
    </p>

    @if($record->last_error)
        <p>{{ $record->last_error }}</p>
    @endif
</div>
