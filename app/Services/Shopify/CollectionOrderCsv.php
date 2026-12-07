<?php

namespace App\Services\Shopify;

use App\Services\ShopYourVibeShopify;
use App\Services\ShopYourVibeWorkflow;
use League\Csv\Reader;
use RuntimeException;

final class CollectionOrderCsv
{
    public function __construct(
        private readonly ShopYourVibeShopify $shopify,
        private readonly ShopYourVibeWorkflow $workflow,
    ) {}

    public function plan(string $path): array
    {
        $groups = $this->read($path);
        $plans = [];
        $errors = [];

        foreach ($groups as $handle => $entries) {
            try {
                $plans[$handle] = $this->planCollection($handle, $entries);
            } catch (RuntimeException $error) {
                $errors[] = $handle.': '.$error->getMessage();
            }
        }

        if ($errors !== []) {
            throw new RuntimeException(implode(PHP_EOL, $errors));
        }

        return $plans;
    }

    private function read(string $path): array
    {
        $columns = ['Page (collection handle)', 'Position', 'Product title', 'SKU(s)'];
        $csv = Reader::createFromPath($path, 'r');
        $csv->setEscape('');
        $csv->setHeaderOffset(0);

        if ($csv->getHeader() !== $columns) {
            throw new RuntimeException('Expected CSV columns: '.implode(', ', $columns));
        }

        $groups = [];
        foreach ($csv->getRecords() as $offset => $row) {
            $line = $offset + 1;
            $page = trim((string) $row[$columns[0]]);
            $position = filter_var(trim((string) $row['Position']), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $title = trim((string) $row['Product title']);
            $skus = array_values(array_filter(array_map($this->sku(...), explode('/', (string) $row['SKU(s)'])), 'strlen'));

            if (! preg_match('/^(?:.*\(([a-z0-9][a-z0-9-]*)\)|([a-z0-9][a-z0-9-]*))$/D', $page, $match)
                || $position === false || $title === '' || $skus === []) {
                throw new RuntimeException('Invalid collection, position, title or SKU on CSV row '.$line.'.');
            }

            $handle = $match[1] !== '' ? $match[1] : $match[2];
            if (isset($groups[$handle][$position])) {
                throw new RuntimeException('Duplicate position '.$position.' in '.$handle.'.');
            }
            $groups[$handle][$position] = ['title' => $title, 'skus' => $skus];
        }

        if ($groups === []) {
            throw new RuntimeException('The CSV contains no product rows.');
        }

        foreach ($groups as $handle => $entries) {
            ksort($entries, SORT_NUMERIC);
            if (array_keys($entries) !== range(1, count($entries))) {
                throw new RuntimeException('Positions must be consecutive starting at 1 in '.$handle.'.');
            }
            $groups[$handle] = $entries;
        }

        return $groups;
    }

    private function planCollection(string $handle, array $entries): array
    {
        $gid = $this->shopify->findCollectionByHandle($handle)['id'] ?? null;
        if ($gid === null) {
            throw new RuntimeException('Shopify collection was not found.');
        }

        $live = $this->shopify->collection($gid);
        if (! $live['manual_supported']) {
            throw new RuntimeException('Shopify does not support manual sorting for this collection.');
        }

        $products = [];
        foreach ($live['products'] as $product) {
            $products[$this->title($product['title'])][] = $product;
        }

        $listed = [];
        $errors = [];
        foreach ($entries as $position => $entry) {
            $matches = [];
            $completeMatches = [];
            foreach ($products[$this->title($entry['title'])] ?? [] as $product) {
                $skus = array_map($this->sku(...), $product['skus'] ?? [(string) ($product['sku'] ?? '')]);
                if (array_intersect($entry['skus'], $skus) === []) {
                    continue;
                }
                $matches[] = $product;
                if (array_diff($entry['skus'], $skus) === []) {
                    $completeMatches[] = $product;
                }
            }

            // A legacy product can share the title and one SKU with a multi-variant product.
            if (count($matches) > 1 && $completeMatches !== []) {
                $matches = $completeMatches;
            }

            if (count($matches) !== 1 || isset($listed[$matches[0]['id']])) {
                $errors[] = sprintf('Position %d, %s (%s): expected one distinct collection member, found %d matches.',
                    $position, $entry['title'], implode(' / ', $entry['skus']), count($matches));
                continue;
            }
            $listed[$matches[0]['id']] = true;
        }

        if ($errors !== []) {
            throw new RuntimeException(implode(PHP_EOL, $errors));
        }

        $current = array_column($live['products'], 'id');
        $desired = array_merge(array_keys($listed), array_values(array_diff($current, array_keys($listed))));

        return [
            'gid' => $gid,
            'sort' => $live['sort'],
            'current' => $current,
            'desired' => $desired,
            'listed' => count($listed),
            'moves' => $this->workflow->moves($current, $desired),
        ];
    }

    public function apply(array $plan): void
    {
        $gid = $plan['gid'];
        $live = $this->shopify->collection($gid);
        $current = array_column($live['products'], 'id');
        if ($live['sort'] !== $plan['sort'] || $current !== $plan['current']) {
            throw new RuntimeException('Collection changed after planning. Re-run the command for '.$gid.'.');
        }

        if ($live['sort'] !== 'MANUAL') {
            $this->shopify->enableManual($gid);
            $live = $this->shopify->collection($gid);
            $current = array_column($live['products'], 'id');
            if ($live['sort'] !== 'MANUAL' || count($current) !== count($plan['desired'])
                || array_diff($current, $plan['desired']) !== []) {
                throw new RuntimeException('Collection sort or membership could not be verified after enabling manual sorting for '.$gid.'.');
            }
        }

        foreach (array_chunk($this->workflow->moves($current, $plan['desired']), 250) as $moves) {
            $job = $this->shopify->reorderProducts($gid, $moves);
            $deadline = microtime(true) + 60;
            while (! $this->shopify->jobDone($job)) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Shopify is still processing '.$job.' for '.$gid.'. Check the job before retrying.');
                }
                sleep(1);
            }
        }

        $verified = $this->shopify->collection($gid);
        if ($verified['sort'] !== 'MANUAL' || array_column($verified['products'], 'id') !== $plan['desired']) {
            throw new RuntimeException('Shopify did not confirm the requested order for '.$gid.'.');
        }
    }

    private function title(string $title): string
    {
        return mb_strtolower(trim(str_replace(['‘', '’'], "'", $title)));
    }

    private function sku(string $sku): string
    {
        return strtoupper(trim($sku));
    }
}
