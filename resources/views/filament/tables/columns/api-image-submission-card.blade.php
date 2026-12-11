@php
    $card = \App\Filament\Support\ApiImageSubmissionPreview::listing($getRecord());
    $statusTone = strtolower((string) $card['productStatus']);
@endphp

<div class="api-submission-row">
    <button type="button" class="api-submission-frame" wire:click="previewImage({{ $card['id'] }}, 'submitted')" aria-label="Open the submitted photograph">
        @if ($card['thumbUrl'])
            <img
                src="{{ $card['thumbUrl'] }}"
                alt="{{ $card['altText'] }}"
                loading="lazy"
                onload="window.apiSubmissionFit?.(this)"
            >
        @else
            <span>No preview</span>
        @endif
        <span class="api-submission-zoom" aria-hidden="true">
            <svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg">
                <circle cx="8.5" cy="8.5" r="5.25" stroke="currentColor" stroke-width="1.6"/>
                <path d="M12.5 12.5L16.5 16.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
            </svg>
        </span>
    </button>

    <div class="api-submission-meta">
        <p class="api-submission-name">
            @if ($card['productUrl'])
                <a href="{{ $card['productUrl'] }}" target="_blank" rel="noopener">{{ $card['productName'] }}</a>
            @else
                {{ $card['productName'] }}
            @endif
        </p>
        <p class="api-submission-sku">{{ $card['sku'] }}</p>
        <p class="api-submission-pills">
            <span class="api-submission-pill">{{ $card['productType'] }}</span>
            <span @class(['api-submission-pill', 'api-submission-pill--'.$statusTone])>{{ $card['productStatus'] }}</span>
        </p>
        <p class="api-submission-operation">{{ $card['imageType'] }} · {{ $card['operation'] }}</p>
        <p class="api-submission-quiet">Position {{ $card['position'] }}</p>
        <p class="api-submission-alt" title="{{ $card['altText'] }}">{{ $card['altText'] }}</p>
        <p class="api-submission-secondary">
            <svg viewBox="0 0 20 20" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">
                <circle cx="10" cy="6.5" r="2.6" fill="currentColor"/>
                <path d="M4.8 15.2c.7-2.3 2.6-3.5 5.2-3.5s4.5 1.2 5.2 3.5" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/>
            </svg>
            <span>{{ $card['agent'] }}</span>
            <span>{{ $card['submittedAt'] }}</span>
            @unless ($card['pending'])
                <span>{{ $card['status'] }}@if ($card['reviewer']) · {{ $card['reviewer'] }}@endif @if ($card['reviewedAt']) · {{ $card['reviewedAt'] }}@endif</span>
            @endunless
        </p>
        @if (! $card['pending'] && filled($card['rejectionReason']))
            <p class="api-submission-quiet">Reason: {{ $card['rejectionReason'] }}</p>
        @endif
    </div>

    <div class="api-submission-actions">
        @if ($card['pending'])
            <x-filament::button size="sm" color="success" icon="heroicon-m-check" wire:click="acceptSubmission({{ $card['id'] }})" wire:confirm="Accept this submission into the local gallery? Shopify will not be updated.">
                Accept
            </x-filament::button>
            <x-filament::button size="sm" color="danger" outlined icon="heroicon-m-x-mark" wire:click="promptReject({{ $card['id'] }})">
                Reject
            </x-filament::button>
        @endif
        <x-filament::button size="sm" color="gray" outlined icon="heroicon-o-photo" wire:click="previewImage({{ $card['id'] }}, 'submitted')">
            Preview
        </x-filament::button>
    </div>
</div>
