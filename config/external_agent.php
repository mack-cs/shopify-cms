<?php

$operationPermissions = json_decode((string) env('EXTERNAL_AGENT_OPERATION_PERMISSIONS', ''), true);

return [
    'token_hashes' => json_decode((string) env('EXTERNAL_AGENT_TOKEN_HASHES', '{}'), true),
    'read_statuses' => explode(',', (string) env('EXTERNAL_AGENT_READ_STATUSES', 'draft')),
    'write_statuses' => explode(',', (string) env('EXTERNAL_AGENT_WRITE_STATUSES', '')),
    // Image posts only. Read routes stay available when this is false.
    // Defaults sit above a 40-product launch of about 80 images.
    'submissions_enabled' => ! in_array(strtolower((string) env('EXTERNAL_AGENT_IMAGE_SUBMISSIONS_ENABLED', 'true')), ['0', 'false', 'no', 'off'], true),
    'submission_rate_per_minute' => max(1, (int) env('EXTERNAL_AGENT_SUBMISSION_RATE_PER_MINUTE', 120)),
    'submission_daily_limit' => max(1, (int) env('EXTERNAL_AGENT_SUBMISSION_DAILY_LIMIT', 500)),
    // Drafts can insert or replace either type. Active products can replace either type and can
    // insert a flat lay only. Archived products are omitted. Active access still requires active
    // in write_statuses. Production leaves that list without active.
    'operation_permissions' => is_array($operationPermissions) ? $operationPermissions : [
        'draft' => ['insert', 'replace'],
        'active' => [
            'insert' => ['flat_lay'],
            'replace' => ['lifestyle', 'flat_lay'],
        ],
    ],
    // Optional local, test or staging fixtures. Persisted evidence takes precedence.
    'original_sources' => [],
    'source_url_ttl_minutes' => 15,
    // Agent names from token_hashes that may call the read-only procurement routes.
    'procurement_readers' => array_values(array_filter(array_map(
        static fn (string $name): string => strtolower(trim($name)),
        explode(',', (string) env('EXTERNAL_AGENT_PROCUREMENT_READERS', ''))
    ))),
    // Agent names from token_hashes that may call the read-only stock prediction routes.
    'stock_prediction_readers' => array_values(array_filter(array_map(
        static fn (string $name): string => strtolower(trim($name)),
        explode(',', (string) env('EXTERNAL_AGENT_STOCK_PREDICTION_READERS', ''))
    ))),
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
