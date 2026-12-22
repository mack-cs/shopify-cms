<?php

namespace App\Services;

use App\Models\NewProductDraft;
use App\Models\Product;
use Illuminate\Support\Facades\Schema;

final class PersistentProductTags
{
    public function __construct(
        private readonly AdditionalProductTags $additional,
        private readonly EngravedOptionSelection $engraved,
    ) {}

    public function supported(): bool
    {
        return Schema::hasColumn('new_product_drafts', 'additional_tags')
            && Schema::hasColumn('new_product_drafts', 'engraved_options');
    }

    /**
     * @return array<int, string>
     */
    public function additionalTokens(NewProductDraft|Product|null $record): array
    {
        return TagNormalizer::parseTokens($this->additional->normalize($record?->additional_tags));
    }

    /**
     * @return array<int, string>
     */
    public function engravedTokens(NewProductDraft|Product|null $record): array
    {
        return $this->engraved->selected($record);
    }

    public function mergeIntoTags(?string $tags, NewProductDraft|Product|null $record): ?string
    {
        $merged = TagNormalizer::parseTokens($tags);
        $merged = $this->additional->merge($merged, $this->additionalTokens($record));
        $merged = $this->additional->merge($merged, $this->engravedTokens($record));

        return TagNormalizer::normalizeFromArray($merged);
    }

    /**
     * Keep custom tags that a regenerated import list would otherwise drop.
     *
     * @param  array<int, string>  $generated
     * @param  array<int, string>  $previous
     * @return array<int, string>
     */
    public function preserveUnmanaged(array $generated, array $previous): array
    {
        return $this->additional->merge($generated, $this->unmanagedTokens($previous));
    }

    /**
     * @param  array<int, string>  $tags
     * @return array<int, string>
     */
    public function unmanagedTokens(array $tags): array
    {
        $managed = $this->managedLookup();

        return array_values(array_filter(
            TagNormalizer::parseTokens(TagNormalizer::normalizeFromArray($tags)),
            function (string $tag) use ($managed): bool {
                $key = strtolower($tag);
                if (isset($managed[$key]) || StyleEditSelection::isLook($tag) || EngravedOptionSelection::isEngraving($tag)) {
                    return false;
                }

                return ! str_ends_with($key, '-new-in') && ! str_ends_with($key, '-sibling');
            }
        ));
    }

    /**
     * @return array<string, true>
     */
    private function managedLookup(): array
    {
        $managed = [];
        foreach ([
            ...NewInTagService::TAGS,
            'all-products',
            'all-products-collections',
            'all-products-collection',
            'exclude-from-the-sale',
            'sale',
            'bracelet',
            'bracelets',
            'necklace',
            'necklaces',
            'earring',
            'earrings',
            'ring',
            'rings',
            'anklet',
            'anklets',
            'charm',
            'charms',
            'bundle',
            'bundles',
            'stack',
            'stacks',
        ] as $tag) {
            $managed[strtolower($tag)] = true;
        }

        if (Schema::hasTable('prepopulation_rules')) {
            foreach (\App\Models\PrepopulationRule::query()->pluck('add_tags') as $addTags) {
                foreach ((array) $addTags as $tag) {
                    $token = TagNormalizer::normalizeToken((string) $tag);
                    if ($token !== null) {
                        $managed[strtolower($token)] = true;
                    }
                }
            }
        }

        return $managed;
    }

    public function rememberAdditional(NewProductDraft|Product $record, mixed $additional): void
    {
        if (! $this->supported()) {
            return;
        }

        $record->additional_tags = $this->additional->normalize([
            ...$this->additionalTokens($record),
            ...TagNormalizer::parseTokens($this->additional->normalize($additional)),
        ]);
    }

    public function replaceEngraved(NewProductDraft|Product $record, mixed $selection): void
    {
        if (! $this->supported()) {
            return;
        }

        $selected = $this->engraved->validate($selection);
        $record->engraved_options = $selected === [] ? '' : implode(', ', $selected);
        $record->tags = $this->engraved->apply($record->tags, $selected);
    }

    public function syncFromCurrentTags(NewProductDraft|Product $record): void
    {
        if (! $this->supported()) {
            return;
        }

        $currentEngraved = EngravedOptionSelection::tags($record->tags);
        if ($record->engraved_options === null && $currentEngraved !== []) {
            $record->engraved_options = implode(', ', $currentEngraved);
        }

        $record->tags = $this->mergeIntoTags($record->tags, $record);
    }

    public function copyToProduct(NewProductDraft $draft, Product $product): void
    {
        if (! $this->supported() || ! Schema::hasColumn('products', 'additional_tags')) {
            return;
        }

        $product->additional_tags = $draft->additional_tags;
        $product->engraved_options = $draft->engraved_options;
        $product->tags = $this->mergeIntoTags($product->tags, $product);
    }

    public function restoreAfterInbound(Product $product): void
    {
        if (! $this->supported() || ! Schema::hasColumn('products', 'additional_tags')) {
            return;
        }

        $draft = $this->draftForProduct($product);
        if ($draft) {
            $product->additional_tags = $product->additional_tags ?: $draft->additional_tags;
            $product->engraved_options = $product->engraved_options ?: $draft->engraved_options;
        }

        $this->syncFromCurrentTags($product);
        $product->tags = $this->mergeIntoTags($product->tags, $product);
        if ($draft) {
            $draft->additional_tags = $draft->additional_tags ?: $product->additional_tags;
            $draft->engraved_options = $draft->engraved_options ?: $product->engraved_options;
            $draft->tags = $this->mergeIntoTags($draft->tags, $draft);
            NewProductDraft::withoutEvents(fn () => $draft->save());
        }
    }

    /**
     * Keep live Shopify tags that another workflow added, apply the CMS delta,
     * and always include persistent additional and engraving tags.
     *
     * @param  array<int, string>  $desired
     * @param  array<int, string>  $live
     * @param  array<int, string>  $previousLocal
     * @return array<int, string>
     */
    public function concurrentMerge(array $desired, array $live, array $previousLocal, NewProductDraft|Product|null $record): array
    {
        $desired = TagNormalizer::parseTokens(TagNormalizer::normalizeFromArray($desired));
        $live = TagNormalizer::parseTokens(TagNormalizer::normalizeFromArray($live));
        $previousLocal = TagNormalizer::parseTokens(TagNormalizer::normalizeFromArray($previousLocal));

        $removed = array_values(array_diff($previousLocal, $desired));
        $next = array_values(array_diff($live, $removed));
        $next = $this->additional->merge($next, $desired);
        $merged = TagNormalizer::parseTokens($this->mergeIntoTags(
            TagNormalizer::normalizeFromArray($next),
            $record
        ));

        return $merged;
    }

    public function draftForProduct(Product $product): ?NewProductDraft
    {
        $shopifyId = trim((string) ($product->shopify_id ?? ''));
        if ($shopifyId !== '') {
            $draft = NewProductDraft::query()->where('shopify_id', $shopifyId)->latest('id')->first();
            if ($draft) {
                return $draft;
            }
        }

        $handle = trim((string) ($product->handle ?? ''));
        if ($handle !== '') {
            $draft = NewProductDraft::query()->where('handle', $handle)->latest('id')->first();
            if ($draft) {
                return $draft;
            }
        }

        $sku = trim((string) ($product->allVariants()->orderBy('id')->value('sku') ?? ''));
        if ($sku === '') {
            return null;
        }

        return NewProductDraft::query()->where('sku', $sku)->latest('id')->first();
    }

    /**
     * @return array<int, string>
     */
    public function tagsForProduct(Product $product): array
    {
        $draft = $this->draftForProduct($product);
        $record = $draft ?? $product;
        if ($draft) {
            $product->additional_tags = $product->additional_tags ?: $draft->additional_tags;
            $product->engraved_options = $product->engraved_options ?: $draft->engraved_options;
        }

        return TagNormalizer::parseTokens($this->mergeIntoTags($product->tags, $record));
    }
}
