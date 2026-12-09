<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

final class ExternalAgentSkuFilter
{
    public const MAX_SKUS = 100;

    public const MAX_LENGTH = 255;

    /**
     * @return array{per_page:int, skus:list<string>|null}
     */
    public function listParameters(Request $request): array
    {
        $query = $request->query();
        $parsed = null;
        $validator = validator($query, [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);
        $validator->after(function (Validator $validator) use ($query, &$parsed): void {
            $parsed = $this->parse($query, $validator);
        });
        $validated = $validator->validate();

        return [
            'per_page' => (int) ($validated['per_page'] ?? 25),
            'skus' => $parsed,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function requireSingleSku(mixed $value): string
    {
        $validator = validator([], []);
        if (! is_string($value) || trim($value) === '') {
            $validator->errors()->add('sku', 'The sku must be one non-empty SKU.');
        } elseif (str_contains(trim($value), ',') || $this->malformed(trim($value))) {
            $validator->errors()->add('sku', 'The sku must be one valid SKU.');
        }
        if ($validator->errors()->isNotEmpty()) {
            throw new ValidationException($validator);
        }

        return trim($value);
    }

    public function paginationAppends(Request $request): array
    {
        return array_filter(
            $request->only(['per_page', 'sku', 'skus']),
            static fn (mixed $value): bool => $value !== null && $value !== '',
        );
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<string>|null
     */
    private function parse(array $query, Validator $validator): ?array
    {
        $hasSku = array_key_exists('sku', $query);
        $hasSkus = array_key_exists('skus', $query);
        if (! $hasSku && ! $hasSkus) {
            return null;
        }
        if ($hasSku && $hasSkus) {
            $validator->errors()->add('sku', 'Provide either sku or skus, not both.');

            return null;
        }

        return $hasSku
            ? $this->parseSku($query['sku'], $validator)
            : $this->parseSkus($query['skus'], $validator);
    }

    /**
     * @return list<string>|null
     */
    private function parseSku(mixed $value, Validator $validator): ?array
    {
        if (! is_string($value) || trim($value) === '') {
            $validator->errors()->add('sku', 'The sku filter must be one non-empty SKU.');

            return null;
        }
        $sku = trim($value);
        if (str_contains($sku, ',')) {
            $validator->errors()->add('sku', 'Use the skus parameter to filter by more than one SKU.');

            return null;
        }
        if ($this->malformed($sku)) {
            $validator->errors()->add('sku', 'The sku filter is not a valid SKU.');

            return null;
        }

        return [$sku];
    }

    /**
     * @return list<string>|null
     */
    private function parseSkus(mixed $value, Validator $validator): ?array
    {
        if (! is_string($value) || trim($value) === '') {
            $validator->errors()->add('skus', 'The skus filter must contain at least one SKU.');

            return null;
        }

        $tokens = array_map(trim(...), explode(',', $value));
        if (count($tokens) > self::MAX_SKUS) {
            $validator->errors()->add('skus', 'The skus filter cannot contain more than '.self::MAX_SKUS.' SKUs.');

            return null;
        }
        foreach ($tokens as $token) {
            if ($token === '') {
                $validator->errors()->add('skus', 'The skus filter contains an empty SKU.');

                return null;
            }
            if ($this->malformed($token)) {
                $validator->errors()->add('skus', 'The skus filter contains an invalid SKU.');

                return null;
            }
        }

        return $tokens;
    }

    private function malformed(string $sku): bool
    {
        return mb_strlen($sku) > self::MAX_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $sku) === 1;
    }
}
