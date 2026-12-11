<?php

it('renders a storefront-framed lifestyle preview without a submit control', function (): void {
    $html = view('filament.partials.api-lifestyle-submission-preview', [
        'imageUrl' => 'https://cdn.example.test/lifestyle-full.jpg',
        'agent' => 'prod-agent-submission',
        'submittedAt' => '2026-12-10 07:15:00',
        'requestedPosition' => 4,
        'insertionPosition' => '2',
        'altText' => 'Gold bracelet on marble',
    ])->render();

    expect($html)
        ->toContain('aspect-ratio: 4 / 5')
        ->toContain('object-fit: cover')
        ->toContain('object-fit: contain')
        ->toContain('https://cdn.example.test/lifestyle-full.jpg')
        ->toContain('Open full-screen preview')
        ->toContain('Show full image')
        ->toContain('Storefront preview · 4:5')
        ->toContain('api-lifestyle-preview__positions')
        ->not->toContain('The framed preview matches the product gallery')
        ->toContain('Zoom in')
        ->toContain('Zoom out')
        ->toContain('prod-agent-submission')
        ->toContain('2026-12-10 07:15:00')
        ->toContain('Requested position')
        ->toContain('Actual insertion position')
        ->toContain('Gold bracelet on marble')
        ->toContain('type="button"')
        ->not->toContain('<form')
        ->not->toContain('type="submit"')
        ->not->toContain('max-width:240px');
});

it('lists every pending submission for independent review', function (): void {
    $html = view('filament.partials.api-image-submissions-review', [
        'submissions' => [
            [
                'id' => 11,
                'imageUrl' => 'https://cdn.example.test/lifestyle.jpg',
                'currentImageUrl' => null,
                'agent' => 'prod-agent-submission',
                'submittedAt' => '2026-12-11 09:00:00',
                'requestedPosition' => 2,
                'insertionPosition' => '2',
                'altText' => 'A bracelet worn beside a window.',
                'imageType' => 'lifestyle',
                'operation' => 'insert',
            ],
            [
                'id' => 12,
                'imageUrl' => 'https://cdn.example.test/flat-lay.jpg',
                'currentImageUrl' => 'https://cdn.example.test/current-flat-lay.jpg',
                'agent' => 'prod-agent-submission',
                'submittedAt' => '2026-12-11 09:05:00',
                'requestedPosition' => 3,
                'insertionPosition' => '3',
                'altText' => 'Products arranged on linen.',
                'imageType' => 'flat_lay',
                'operation' => 'replace',
            ],
        ],
    ])->render();

    expect($html)
        ->toContain('lifestyle')
        ->toContain('flat_lay')
        ->toContain('wire:click="approvePendingSubmission(11)"')
        ->toContain('wire:click="rejectPendingSubmission(12)"')
        ->toContain('Add to gallery')
        ->toContain('Replace gallery image')
        ->toContain('Existing photograph')
        ->toContain('Proposed replacement')
        ->toContain('https://cdn.example.test/current-flat-lay.jpg')
        ->toContain('type="button"')
        ->not->toContain('<form')
        ->not->toContain('type="submit"');
});

it('keeps the submission details when the image file cannot be previewed', function (): void {
    $html = view('filament.partials.api-lifestyle-submission-preview', [
        'imageUrl' => null,
        'agent' => 'prod-agent-submission',
        'submittedAt' => '2026-12-10 07:15:00',
        'requestedPosition' => 1,
        'insertionPosition' => 'Not available until the gallery order is resolved.',
        'altText' => 'Missing file',
    ])->render();

    expect($html)
        ->toContain('The submitted image is not available to preview.')
        ->toContain('Not available until the gallery order is resolved.')
        ->toContain('Missing file')
        ->not->toContain('<img')
        ->not->toContain('Open full-screen preview');
});
