<?php

return [
    'token_hashes' => json_decode((string) env('EXTERNAL_AGENT_TOKEN_HASHES', '{}'), true),
    'read_statuses' => explode(',', (string) env('EXTERNAL_AGENT_READ_STATUSES', 'draft')),
    'write_statuses' => explode(',', (string) env('EXTERNAL_AGENT_WRITE_STATUSES', '')),
    // Optional local, test or staging fixtures. Persisted evidence takes precedence.
    'original_sources' => [],
    'source_url_ttl_minutes' => 15,
    'lifestyle_acceptance' => [
        'requirements' => [
            'mime_types' => ['image/jpeg', 'image/png'],
            'max_bytes' => 10000000,
            'max_width_px' => 5000,
            'max_height_px' => 5000,
            'max_pixels' => 25000000,
            'alt_text' => ['required' => true, 'max_characters' => 125, 'format' => 'plain_text'],
        ],
        'recommendations' => [
            'preferred_format' => 'JPEG is recommended for lifestyle photography because it is generally a smaller file than PNG. PNG is accepted when the image needs transparency or lossless detail.',
            'resize_before_submission' => 'Images exceeding 5000 pixels on either edge must be proportionally resized before submission. The CMS does not resize, convert, or compress images.',
            'fixed_aspect_ratio' => null,
            'required_orientation' => null,
            'dpi' => null,
            'business_reference' => [
                'width_px' => 3072,
                'height_px' => 5504,
                'pixels' => 16908288,
                'acceptable_submission_size' => false,
                'note' => 'Informational only. This reference exceeds the 5000 pixel maximum on one edge and is not an acceptable submission size.',
            ],
        ],
    ],
];
