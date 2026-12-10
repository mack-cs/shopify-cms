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
