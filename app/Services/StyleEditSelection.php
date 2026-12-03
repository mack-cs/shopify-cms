<?php

namespace App\Services;

use App\Models\NewProductDraft;
use App\Models\Tag;
use Illuminate\Validation\ValidationException;

final class StyleEditSelection
{
    public const HEADER = 'Shop the Style Edit';
    public const NONE = 'No applicable look';
    public const KEY = '_style_edit';

    public static function enabled(): bool
    {
        return (bool) config('google_sheets.style_edit_enabled');
    }

    public static function isLook(string $tag): bool
    {
        return str_ends_with(strtolower(trim($tag)), '-stse');
    }

    public static function looks(array|string|null $tags): array
    {
        $values = is_array($tags) ? $tags : preg_split('/[,;]/', $tags ?? '');
        $looks = [];
        foreach ($values as $value) {
            $value = strtolower(trim((string) $value));
            if (self::isLook($value)) {
                $looks[$value] = $value;
            }
        }
        sort($looks, SORT_STRING);

        return $looks;
    }

    public function discover(array $tags): void
    {
        $observed = self::looks($tags);
        if ($observed === []) {
            return;
        }
        $missing = array_diff($observed, $this->catalogue());
        foreach (array_chunk($missing, 250) as $chunk) {
            Tag::query()->insertOrIgnore(array_map(
                fn (string $name): array => ['name' => $name, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
                $chunk,
            ));
        }
    }

    public function catalogue(): array
    {
        return self::looks(Tag::query()->whereRaw('LOWER(name) LIKE ?', ['%-stse'])->pluck('name')->all());
    }

    public function options(): array
    {
        $tags = $this->catalogue();

        return [self::NONE => self::NONE] + array_combine($tags, $tags);
    }

    public function validate(mixed $selection): array
    {
        $values = is_array($selection) ? $selection : preg_split('/[,;\r\n]+/', (string) $selection);
        $values = array_values(array_unique(array_filter(array_map(
            fn ($value): string => is_scalar($value) ? strtolower(trim((string) $value)) : '[invalid selection]',
            $values,
        ), fn (string $value): bool => $value !== '')));
        $none = strtolower(self::NONE);
        if ($values === [$none]) {
            return [];
        }
        if ($values === []) {
            throw $this->invalid('Choose one or more discovered looks, or No applicable look.');
        }
        if (in_array($none, $values, true)) {
            throw $this->invalid('No applicable look cannot be combined with Style Edit tags.');
        }
        $unknown = array_diff($values, $this->catalogue());
        if ($unknown !== []) {
            throw $this->invalid('Reclassify using discovered Style Edit tags. Unrecognised values: '.implode(', ', $unknown));
        }
        sort($values, SORT_STRING);

        return $values;
    }

    public function apply(array|string|null $tags, array $looks): ?string
    {
        $tokens = is_array($tags) ? $tags : TagNormalizer::parseTokens($tags);
        $ordinary = array_filter($tokens, fn (string $tag): bool => ! self::isLook($tag)
            && TagNormalizer::normalizeToken($tag) !== 'no-applicable-look');
        $ordinary = TagNormalizer::parseTokens(TagNormalizer::normalizeFromArray($ordinary));

        return ($combined = array_merge($ordinary, $looks)) === [] ? null : implode(', ', $combined);
    }

    public function selected(?NewProductDraft $draft): array
    {
        $looks = self::looks($draft?->tags);

        return $looks !== [] ? $looks : (data_get($draft?->payload, self::KEY.'.none') === true ? [self::NONE] : []);
    }

    public function formSelection(?NewProductDraft $draft): array
    {
        $selected = $this->selected($draft);

        return $selected === [] && $draft ? self::looks($draft->product?->tags) : $selected;
    }

    public function decision(array $looks, ?NewProductDraft $draft, ?string $observedTags = null): array
    {
        $previous = (array) data_get($draft?->payload, self::KEY, []);
        $baseline = $previous['baseline'] ?? self::looks($observedTags ?? $draft?->tags);
        if ($previous === [] && $baseline === [] && $draft) {
            $baseline = self::looks($draft->product?->tags);
        }

        $decision = ['none' => $looks === [], 'baseline' => $baseline];
        if ($previous === [] || ($previous['pending'] ?? false) || self::looks($draft?->tags) !== $looks) {
            $decision['pending'] = true;
        }
        if (($previous['attempt'] ?? null) === $looks) {
            $decision['attempt'] = $looks;
        }

        return $decision;
    }

    public function assertClassified(NewProductDraft $draft): void
    {
        if (self::enabled()) {
            $this->validate($this->selected($draft));
        }
    }

    public function invalid(string $message): ValidationException
    {
        return ValidationException::withMessages(['style_edit_selection' => $message]);
    }
}
