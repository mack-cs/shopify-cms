<?php

namespace App\Services;

use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\Tag;
use Illuminate\Validation\ValidationException;

final class EngravedOptionSelection
{
    public const HEADER = 'LR Engraved Options';

    public const SUFFIX = '-engrave';

    /** @var array<int, string> */
    public const KNOWN = [
        'chevron-engrave',
        'large-facets-engrave',
        'rectangle-engrave',
        'rounded-engrave',
        'rounded-squares-engrave',
        'slims-engrave',
        'square-medium-engrave',
    ];

    public static function isEngraving(string $tag): bool
    {
        return str_ends_with(strtolower(trim($tag)), self::SUFFIX);
    }

    /**
     * @return array<int, string>
     */
    public static function tags(array|string|null $tags): array
    {
        $values = is_array($tags) ? $tags : preg_split('/[,;]/', (string) ($tags ?? ''));
        $engraved = [];
        foreach ($values ?: [] as $value) {
            $value = trim((string) $value);
            if ($value !== '' && self::isEngraving($value)) {
                $engraved[strtolower($value)] = $value;
            }
        }
        ksort($engraved, SORT_STRING);

        return array_values($engraved);
    }

    public function discover(array $tags): void
    {
        $observed = self::tags($tags);
        if ($observed === []) {
            return;
        }

        $existing = [];
        foreach ($this->catalogue() as $tag) {
            $existing[strtolower($tag)] = true;
        }

        $missing = array_values(array_filter(
            $observed,
            fn (string $tag): bool => ! isset($existing[strtolower($tag)])
        ));

        foreach (array_chunk($missing, 250) as $chunk) {
            Tag::query()->insertOrIgnore(array_map(
                fn (string $name): array => ['name' => $name, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
                $chunk,
            ));
        }
    }

    /**
     * @return array<int, string>
     */
    public function catalogue(): array
    {
        $tags = Tag::query()
            ->whereRaw('LOWER(name) LIKE ?', ['%-engrave'])
            ->pluck('name')
            ->all();

        return self::tags([...self::KNOWN, ...$tags]);
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        $tags = $this->catalogue();

        return array_combine($tags, $tags) ?: [];
    }

    /**
     * @return array<int, string>
     */
    public function validate(mixed $selection): array
    {
        if ($selection === null || $selection === '' || $selection === []) {
            return [];
        }

        $values = is_array($selection) ? $selection : preg_split('/[,;\r\n]+/', (string) $selection);
        $normalized = [];
        foreach ($values ?: [] as $value) {
            if (! is_scalar($value)) {
                throw $this->invalid('Engraved Options must be discovered engraving tags.');
            }
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            $normalized[strtolower($value)] = $value;
        }

        $catalogue = [];
        foreach ($this->catalogue() as $tag) {
            $catalogue[strtolower($tag)] = $tag;
        }

        $selected = [];
        $unknown = [];
        foreach ($normalized as $key => $value) {
            if (! isset($catalogue[$key])) {
                $unknown[] = $value;

                continue;
            }
            $selected[$key] = $catalogue[$key];
        }

        if ($unknown !== []) {
            throw $this->invalid('Reclassify using discovered engraving tags. Unrecognised values: '.implode(', ', $unknown));
        }

        ksort($selected, SORT_STRING);

        return array_values($selected);
    }

    public function apply(array|string|null $tags, array $engraved): ?string
    {
        $tokens = is_array($tags) ? $tags : TagNormalizer::parseTokens(is_string($tags) ? $tags : null);
        $ordinary = array_values(array_filter(
            $tokens,
            fn (string $tag): bool => ! self::isEngraving($tag)
        ));

        return TagNormalizer::normalizeFromArray([...$ordinary, ...$engraved]);
    }

    /**
     * @return array<int, string>
     */
    public function selected(NewProductDraft|Product|null $record): array
    {
        if ($record === null) {
            return [];
        }

        if ($record->engraved_options !== null) {
            return self::tags($record->engraved_options);
        }

        return self::tags($record->tags ?? null);
    }

    public function invalid(string $message): ValidationException
    {
        return ValidationException::withMessages(['engraved_options' => $message]);
    }
}
