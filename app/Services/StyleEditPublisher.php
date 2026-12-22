<?php

namespace App\Services;

use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\ShopifyRow;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class StyleEditPublisher
{
    public function __construct(
        private readonly StyleEditSelection $selection,
        private readonly ShopYourVibeShopify $shopify,
    ) {}

    public function publish(NewProductDraft $draft, string $gid): void
    {
        $revision = (int) ($draft->approval_version ?? 1);
        $desired = $this->selection->validate($this->selection->selected($draft));
        $lock = Cache::store('database')->lock('style-edit-product:'.$gid, 360);
        $lock->block(5, function () use ($draft, $revision, $desired, $gid, $lock): void {
            $draft->refresh();
            $this->assertCurrent($draft, $revision);
            $state = (array) data_get($draft->payload, StyleEditSelection::KEY, []);
            $baseline = $state['baseline'] ?? $desired;
            $tags = $this->remoteTags($gid);
            $current = StyleEditSelection::looks($tags);
            $remainingAddition = array_values(array_diff($desired, $baseline));
            $intermediate = StyleEditSelection::looks([...$baseline, ...$remainingAddition]);
            if ($current !== $baseline && $current !== $desired
                && ($current !== $intermediate || ($state['attempt'] ?? null) !== $desired)) {
                throw new RuntimeException('Shopify Style Edit tags changed. Review the Shopify classification before publishing. Current looks: '.implode(', ', $current));
            }

            if ($current !== $desired) {
                $beforeWrite = function () use ($draft, $revision, $lock): void {
                    $this->assertCurrent($draft, $revision);
                    if (! $lock->isOwnedByCurrentProcess()) {
                        throw new RuntimeException('Style Edit publication lock expired.');
                    }
                };
                $state['attempt'] = $desired;
                $this->storeState($draft, $state);
                $add = array_values(array_diff($desired, $current));
                if ($add !== []) {
                    $this->shopify->addProductTags($gid, $add, $beforeWrite);
                }

                $tags = $this->remoteTags($gid);
                if (StyleEditSelection::looks($tags) !== $intermediate) {
                    throw new RuntimeException('Shopify did not confirm the expected Style Edit additions.');
                }
                $remove = array_values(array_filter($tags, fn (string $tag): bool => StyleEditSelection::isLook($tag)
                    && in_array(strtolower(trim($tag)), array_diff($baseline, $desired), true)));
                if ($remove !== []) {
                    $this->shopify->removeProductTags($gid, $remove, $beforeWrite);
                }
                $tags = $this->remoteTags($gid);
            }

            if (StyleEditSelection::looks($tags) !== $desired) {
                throw new RuntimeException('Shopify did not confirm the requested Style Edit classification.');
            }

            $this->mirror($draft, $gid, $revision, $tags, $desired);
        });
    }

    public function confirmCreation(NewProductDraft $draft, string $gid): void
    {
        $desired = $this->selection->validate($this->selection->selected($draft));
        $tags = $this->remoteTags($gid);
        if (StyleEditSelection::looks($tags) !== $desired) {
            throw new RuntimeException('Shopify did not confirm the draft Style Edit classification.');
        }

        $this->mirror($draft, $gid, (int) ($draft->approval_version ?? 1), $tags, $desired);
    }

    public function remoteTags(string $gid): array
    {
        $remote = $this->shopify->productTags($gid);
        if (($remote['id'] ?? null) !== $gid || ! is_array($remote['tags'] ?? null)) {
            throw new RuntimeException('Shopify did not return complete product tag evidence.');
        }
        return $remote['tags'];
    }

    private function mirror(NewProductDraft $draft, string $gid, int $revision, array $tags, array $desired): void
    {
        DB::transaction(function () use ($draft, $gid, $revision, $tags, $desired): void {
            $current = NewProductDraft::query()->lockForUpdate()->findOrFail($draft->id);
            $this->assertCurrent($current, $revision);
            $persistent = app(PersistentProductTags::class);
            $confirmed = $persistent->mergeIntoTags(TagNormalizer::normalizeFromArray($tags), $current);
            $state = ['none' => $desired === [], 'baseline' => $desired];
            NewProductDraft::withoutEvents(fn () => $current->update([
                'tags' => $confirmed, 'payload' => array_replace($current->payload ?? [], [StyleEditSelection::KEY => $state]),
            ]));
            $product = Product::query()->where('shopify_id', $gid)->latest('id')->first();
            if ($product) {
                $product->additional_tags = $product->additional_tags ?: $current->additional_tags;
                $product->engraved_options = $product->engraved_options ?: $current->engraved_options;
                $productTags = $persistent->mergeIntoTags($confirmed, $product);
                Product::withoutEvents(fn () => $product->update([
                    'tags' => $productTags,
                    'additional_tags' => $product->additional_tags,
                    'engraved_options' => $product->engraved_options,
                ]));
                $row = ShopifyRow::query()->where('import_id', $product->import_id)
                    ->where('handle', $product->handle)->where('row_type', 'product_primary')->first();
                if ($row) {
                    $row->update(['data' => array_replace($row->data ?? [], [HeaderStore::TAGS => $productTags])]);
                }
            }
        });
    }

    private function storeState(NewProductDraft $draft, array $state): void
    {
        $updates = ['payload' => json_encode(array_replace($draft->payload ?? [], [StyleEditSelection::KEY => $state]), JSON_THROW_ON_ERROR)];
        $saved = NewProductDraft::query()->whereKey($draft->id)->where('approval_version', $draft->approval_version)->update($updates);
        if ($saved !== 1) {
            throw new RuntimeException('The draft changed during Style Edit publication.');
        }
    }

    private function assertCurrent(NewProductDraft $draft, int $revision): void
    {
        if ((int) NewProductDraft::query()->whereKey($draft->id)->value('approval_version') !== $revision) {
            throw new RuntimeException('The draft changed during Style Edit publication.');
        }
    }
}
