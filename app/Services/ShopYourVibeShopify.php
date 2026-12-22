<?php

namespace App\Services;

use App\Contracts\ShopifyGraphqlGateway;
use App\Exceptions\ShopYourVibeCollectionUnavailableException;
use App\Models\Import;
use App\Models\ShopifyCollection;
use App\Models\ShopYourVibeCollectionMapping;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Shopify access for preview cards, linked collections and their images. */
class ShopYourVibeShopify
{
    public const TYPE = 'shop_your_vibe_card_preview';

    public const KEY = 'shop_your_vibe_preview';

    private ?bool $publishable = null;

    /** @var null|callable(int, int, string): void */
    public $productProgress = null;

    /** @var null|callable(): void Authorization rechecked immediately before each remote write. */
    public $beforeMutation = null;

    /** @var null|callable(): void Fences expired refresh workers around each complete API read. */
    public $refreshGuard = null;

    private function graphql(string $query, array $variables = [], ?callable $beforeRequest = null): array
    {
        if ($this->refreshGuard) {
            ($this->refreshGuard)();
        }
        if (preg_match('/^\s*mutation\b/', $query) && $this->beforeMutation) {
            ($this->beforeMutation)();
        }

        if ($beforeRequest !== null && $this->client instanceof ShopifyApiClient) {
            $result = $this->client->graphql($query, $variables, $beforeRequest);
        } else {
            if ($beforeRequest !== null) {
                $beforeRequest();
            }
            $result = $this->client->graphql($query, $variables);
        }
        if ($this->refreshGuard) {
            ($this->refreshGuard)();
        }

        return $result;
    }

    public function __construct(private readonly ShopifyGraphqlGateway $client) {}

    public function definition(): array
    {
        $data = $this->graphql(<<<'GQL'
query VibeDefinition { metaobjectDefinitionByType(type: "shop_your_vibe_card_preview") {
  type capabilities { publishable { enabled } } fieldDefinitions { key type { name } }
} }
GQL);
        $fields = collect(data_get($data, 'metaobjectDefinitionByType.fieldDefinitions', []))
            ->mapWithKeys(fn ($field) => [$field['key'] => $field['type']['name']])->all();
        foreach (['image' => 'file_reference', 'name' => 'single_line_text_field', 'link' => 'url'] as $key => $type) {
            if (($fields[$key] ?? null) !== $type) {
                throw new RuntimeException('The Shopify preview card definition has changed. Please ask an administrator to review it.');
            }
        }

        $this->publishable = (bool) data_get($data, 'metaobjectDefinitionByType.capabilities.publishable.enabled', false);

        return $fields;
    }

    public function parents(): array
    {
        $result = [];
        $after = null;
        do {
            $data = $this->graphql(<<<'GQL'
query VibeParents($after: String) { collections(first: 100, after: $after) {
  nodes { id title handle image { url } updatedAt productsCount { count }
    metafield(namespace: "custom", key: "shop_your_vibe_preview") { type value }
  } pageInfo { hasNextPage endCursor }
} }
GQL, ['after' => $after]);
            foreach ($data['collections']['nodes'] as $node) {
                $ids = $this->references($node['metafield']);
                if ($ids !== []) {
                    $result[] = ['gid' => $node['id'], 'title' => $node['title'], 'handle' => $node['handle'],
                        'image' => data_get($node, 'image.url'), 'count' => count($ids),
                        'product_count' => (int) data_get($node, 'productsCount.count', 0), 'updated_at' => $node['updatedAt']];
                }
            }
            $after = $this->cursor($data['collections']);
        } while ($after !== null);

        return $result;
    }

    /** Writes Shopify's current collection id, title, and handle into the stored catalogue. */
    public function syncStoredCollections(?int $userId = null): void
    {
        $after = null;
        do {
            $data = $this->graphql(<<<'GQL'
query VibeCollectionCatalogue($after: String) { collections(first: 100, after: $after) {
  nodes { id title handle } pageInfo { hasNextPage endCursor }
} }
GQL, ['after' => $after]);
            $connection = $data['collections'] ?? null;
            if (! is_array($connection) || ! isset($connection['nodes'], $connection['pageInfo'])) {
                throw new RuntimeException('Shopify did not return the collection catalogue. Stored collections were left unchanged.');
            }
            foreach ($connection['nodes'] as $node) {
                $this->rememberCollection($node, $userId);
            }
            $after = $this->cursor($connection);
        } while ($after !== null);
    }

    public function parent(string $gid): array
    {
        $this->gid($gid, 'Collection');
        $data = $this->graphql(<<<'GQL'
query VibeParent($id: ID!) { collection(id: $id) { id title handle image { url } productsCount { count }
  metafield(namespace: "custom", key: "shop_your_vibe_preview") { type value compareDigest }
} }
GQL, ['id' => $gid]);
        $node = $this->collectionResponseNode($data, $gid);
        $ids = $this->references($node['metafield']);
        $cards = [];
        foreach (array_chunk($ids, 100) as $chunk) {
            $objects = $this->graphql(<<<'GQL'
query VibeCards($ids: [ID!]!) { nodes(ids: $ids) { ... on Metaobject {
  id type handle fields { key value reference { ... on MediaImage { image { url } } } }
} } }
GQL, ['ids' => $chunk]);
            $byId = collect($objects['nodes'])->filter()->keyBy('id');
            foreach ($chunk as $id) {
                $object = $byId->get($id);
                if (! $object || $object['type'] !== self::TYPE) {
                    throw new RuntimeException('A preview card is missing or uses a different definition. Refresh after correcting it in Shopify.');
                }
                $fields = collect($object['fields'])->keyBy('key');
                $link = (string) data_get($fields->get('link'), 'value', '');
                $cards[] = ['key' => $id, 'id' => $id, 'handle' => $object['handle'],
                    'name' => (string) data_get($fields->get('name'), 'value', ''),
                    'image' => (string) data_get($fields->get('image'), 'value', ''),
                    'image_url' => data_get($fields->get('image'), 'reference.image.url'), 'link' => $link,
                    'collection_gid' => $this->resolveLink($link)];
            }
        }

        return ['parent' => ['gid' => $gid, 'title' => $node['title'], 'handle' => $node['handle'],
            'image' => data_get($node, 'image.url'), 'product_count' => (int) data_get($node, 'productsCount.count', 0)],
            'cards' => $cards, 'reference_ids' => $ids, 'collections' => [], 'digest' => data_get($node, 'metafield.compareDigest')];
    }

    public function resolveLink(string $link): ?string
    {
        $host = parse_url($link, PHP_URL_HOST);
        $allowed = array_filter([parse_url(config('services.shopify.storefront_url'), PHP_URL_HOST), config('services.shopify.shop')]);
        if ($host && ! in_array(strtolower($host), array_map('strtolower', $allowed), true)) {
            return null;
        }
        if (! preg_match('~^/collections/([^/]+)/?$~', (string) parse_url($link, PHP_URL_PATH), $match)) {
            return null;
        }
        $handle = rawurldecode($match[1]);
        $local = ShopifyCollection::query()->where('handle', $handle)->whereNotNull('shopify_id')->latest('id')->value('shopify_id');
        $local ??= ShopYourVibeCollectionMapping::query()->where('collection_handle', $handle)->latest('id')->value('shopify_collection_id');
        if ($local && preg_match('~^gid://shopify/Collection/\d+$~', $local)) {
            return $local;
        }
        $data = $this->graphql(<<<'GQL'
query VibeLinkedCollection($query: String!) { collections(first: 10, query: $query) { nodes { id handle } } }
GQL, ['query' => 'handle:'.json_encode($handle)]);

        return collect($data['collections']['nodes'])->firstWhere('handle', $handle)['id'] ?? null;
    }

    public function collection(string $gid): array
    {
        return $this->stableCollectionRead(fn () => $this->readCollection($gid));
    }

    private function stableCollectionRead(callable $read): array
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return $read();
            } catch (RuntimeException $error) {
                if ($attempt >= 1 || ! str_contains($error->getMessage(), 'changed while it was being read')) {
                    throw $error;
                }
            }
        }
    }

    private function readCollection(string $gid): array
    {
        $this->gid($gid, 'Collection');
        $retrievalStartedAt = now()->format('Y-m-d\TH:i:s.uP');
        $after = null;
        $products = [];
        $seenCursors = [];
        $seenProducts = [];
        $expectedCount = null;
        do {
            if (count($seenCursors) > 1000) {
                throw new RuntimeException('Shopify returned incomplete pagination for '.$gid.'.');
            }
            $data = $this->graphql(<<<'GQL'
query VibeProducts($id: ID!, $after: String) { collection(id: $id) {
  id title handle sortOrder productsCount { count }
  ruleSet { appliedDisjunctively rules { column relation condition } }
  products(first: 100, after: $after, sortKey: COLLECTION_DEFAULT) {
    nodes {
      id title vendor productType status tags featuredImage { url }
      materialsAndDimensions: metafield(namespace: "custom", key: "materials_and_dimensions") { type value reference { ... on Metaobject { displayName handle } } references(first: 50) { nodes { ... on Metaobject { displayName handle } } } }
      colorPattern: metafield(namespace: "shopify", key: "color-pattern") { type value reference { ... on Metaobject { displayName handle } } references(first: 50) { nodes { ... on Metaobject { displayName handle } } } }
      jewelryMaterial: metafield(namespace: "shopify", key: "jewelry-material") { type value reference { ... on Metaobject { displayName handle } } references(first: 50) { nodes { ... on Metaobject { displayName handle } } } }
      beadColourFinish: metafield(namespace: "stiletto", key: "bead_colour_finish") { type value reference { ... on Metaobject { displayName handle } } references(first: 50) { nodes { ... on Metaobject { displayName handle } } } }
      variants(first: 20) { nodes { sku inventoryQuantity availableForSale inventoryItem { tracked } } }
    }
    pageInfo { hasNextPage endCursor }
  }
} }
GQL, ['id' => $gid, 'after' => $after]);
            if ($after !== null && array_key_exists('collection', $data) && $data['collection'] === null) {
                throw new RuntimeException('Shopify collection pagination was interrupted for '.$gid.'. Existence could not be verified.');
            }
            $node = $this->collectionResponseNode($data, $gid);
            $this->collectionCount($node, $expectedCount, $gid);
            if (! is_string($node['title'] ?? null)
                || ! is_string($node['handle'] ?? null)
                || ! is_string($node['sortOrder'] ?? null)
                || ! array_key_exists('ruleSet', $node)
                || ($node['ruleSet'] !== null && ! is_array($node['ruleSet']))
                || ! is_array(data_get($node, 'products.nodes'))
                || ! array_is_list($node['products']['nodes'])
                || ! is_bool(data_get($node, 'products.pageInfo.hasNextPage'))
                || ! array_key_exists('endCursor', $node['products']['pageInfo'])
                || ($node['products']['pageInfo']['endCursor'] !== null && ! is_string($node['products']['pageInfo']['endCursor']))) {
                throw new RuntimeException('Shopify returned a malformed collection response for '.$gid.'. The collection could not be verified; changes remain pending.');
            }
            foreach ($node['products']['nodes'] as $product) {
                if (! is_array($product) || ! is_string($product['id'] ?? null)
                    || ! preg_match('~^gid://shopify/Product/\d+$~', $product['id'])
                    || ! is_string($product['title'] ?? null)
                    || ! is_string($product['vendor'] ?? null)
                    || ! is_string($product['productType'] ?? null)
                    || ! is_string($product['status'] ?? null)
                    || ! is_array($product['tags'] ?? null)
                    || ! array_is_list($product['tags'])
                    || count(array_filter($product['tags'], 'is_string')) !== count($product['tags'])) {
                    throw new RuntimeException('Shopify returned malformed collection products for '.$gid.'. Changes remain pending.');
                }
                foreach (['featuredImage', 'materialsAndDimensions', 'colorPattern', 'jewelryMaterial', 'beadColourFinish'] as $field) {
                    if (! array_key_exists($field, $product) || ($product[$field] !== null && ! is_array($product[$field]))) {
                        throw new RuntimeException('Shopify returned incomplete product fields for '.$gid.'. The last confirmed state was kept.');
                    }
                    if ($field !== 'featuredImage' && $product[$field] !== null
                        && (! is_string($product[$field]['type'] ?? null) || ! is_string($product[$field]['value'] ?? null))) {
                        throw new RuntimeException('Shopify returned incomplete product metafields for '.$gid.'. The last confirmed state was kept.');
                    }
                }
                if (! is_array(data_get($product, 'variants.nodes')) || ! array_is_list($product['variants']['nodes'])) {
                    throw new RuntimeException('Shopify returned incomplete product variants for '.$gid.'. The last confirmed state was kept.');
                }
                $this->uniqueCollectionProduct($seenProducts, $product['id'], $gid);
                $products[] = $this->productCard($product);
            }
            $total = (int) data_get($node, 'productsCount.count', count($products));
            if ($this->productProgress) {
                ($this->productProgress)(count($products), max($total, count($products)), $gid, (string) ($node['title'] ?? ''));
            }
            $after = $this->cursor($node['products']);
            if ($after !== null) {
                if (isset($seenCursors[$after])) {
                    throw new RuntimeException('Shopify returned incomplete pagination for '.$gid.'. Existence could not be verified.');
                }
                $seenCursors[$after] = true;
            }
        } while ($after !== null);

        $this->completeCollectionCount($expectedCount, count($products), $gid);

        $tagRules = collect(data_get($node, 'ruleSet.rules', []))
            ->filter(fn ($rule) => strtoupper((string) ($rule['column'] ?? '')) === 'TAG'
                && strtoupper((string) ($rule['relation'] ?? '')) === 'EQUALS')
            ->pluck('condition')->filter(fn ($tag) => trim((string) $tag) !== '')->unique(fn ($tag) => mb_strtolower(trim($tag)))->values();

        return ['gid' => $gid, 'title' => $node['title'], 'handle' => $node['handle'], 'sort' => $node['sortOrder'],
            'retrieval_started_at' => $retrievalStartedAt,
            'manual_supported' => $node['sortOrder'] !== 'UNSUPPORTED',
            'membership_supported' => $node['ruleSet'] === null, 'enable_manual' => false,
            'detected_membership_tag' => $tagRules->count() === 1 ? trim((string) $tagRules->first()) : null,
            'product_count' => (int) data_get($node, 'productsCount.count', count($products)), 'products' => $products];
    }

    /**
     * Complete collection membership, product id and title only.
     * An incomplete page is rejected and is never returned as an empty collection.
     *
     * @return array{gid:string,title:string,retrieval_started_at:string,product_count:int,products:array<int,array{id:string,title:string}>}
     */
    public function collectionMembership(string $gid): array
    {
        $this->gid($gid, 'Collection');
        return $this->stableCollectionRead(fn () => $this->readCollectionMembership($gid));
    }

    /**
     * @return array{gid:string,title:string,retrieval_started_at:string,product_count:int,products:array<int,array{id:string,title:string}>}
     */
    private function readCollectionMembership(string $gid): array
    {
        $retrievalStartedAt = now()->toISOString();
        $after = null;
        $products = [];
        $seen = [];
        $seenCursors = [];
        $reported = null;
        $title = '';
        do {
            if (count($seenCursors) > 100) {
                throw new RuntimeException('Shopify returned incomplete pagination for '.$gid.'. Sorting was not started.');
            }
            $data = $this->graphql(<<<'GQL'
query VibeMembership($id: ID!, $after: String) { collection(id: $id) {
  id title productsCount { count }
  products(first: 100, after: $after, sortKey: COLLECTION_DEFAULT) {
    nodes { id title }
    pageInfo { hasNextPage endCursor }
  }
} }
GQL, ['id' => $gid, 'after' => $after]);
            if ($after !== null && array_key_exists('collection', $data) && $data['collection'] === null) {
                throw new RuntimeException('Shopify returned incomplete pagination for '.$gid.'. Sorting was not started.');
            }
            $node = $this->collectionResponseNode($data, $gid);
            if (! is_string($node['title'] ?? null)
                || ! is_array(data_get($node, 'products.nodes'))
                || ! array_is_list($node['products']['nodes'])
                || ! is_bool(data_get($node, 'products.pageInfo.hasNextPage'))
                || ! array_key_exists('endCursor', $node['products']['pageInfo'] ?? [])
                || ($node['products']['pageInfo']['endCursor'] !== null && ! is_string($node['products']['pageInfo']['endCursor']))) {
                throw new RuntimeException('Shopify returned incomplete pagination for '.$gid.'. Sorting was not started.');
            }
            $title = $node['title'];
            $this->collectionCount($node, $reported, $gid);
            foreach ($node['products']['nodes'] as $product) {
                $id = $product['id'] ?? null;
                if (! is_array($product) || ! is_string($id) || ! preg_match('~^gid://shopify/Product/\d+$~', $id) || ! is_string($product['title'] ?? null)) {
                    throw new RuntimeException('Shopify returned incomplete pagination for '.$gid.'. Sorting was not started.');
                }
                $this->uniqueCollectionProduct($seen, $id, $gid);
                $products[] = ['id' => $id, 'title' => $product['title']];
            }
            $after = $this->cursor($node['products']);
            if ($after !== null) {
                if (isset($seenCursors[$after])) {
                    throw new RuntimeException('Shopify returned incomplete pagination for '.$gid.'. Sorting was not started.');
                }
                $seenCursors[$after] = true;
            }
        } while ($after !== null);

        $fetched = count($products);
        $this->completeCollectionCount($reported, $fetched, $gid);

        return [
            'gid' => $gid,
            'title' => $title,
            'retrieval_started_at' => $retrievalStartedAt,
            'product_count' => $fetched,
            'products' => $products,
        ];
    }

    private function collectionCount(array $node, ?int &$expected, string $gid): void
    {
        $count = data_get($node, 'productsCount.count');
        if (! is_int($count) || $count < 0) {
            throw new RuntimeException('Shopify returned a malformed product count for '.$gid.'. Changes remain pending.');
        }
        if ($expected !== null && $expected !== $count) {
            throw new RuntimeException('Shopify membership for '.$gid.' changed while it was being read.');
        }
        $expected = $count;
    }

    private function uniqueCollectionProduct(array &$seen, string $id, string $gid): void
    {
        if (isset($seen[$id])) {
            throw new RuntimeException('Shopify membership for '.$gid.' changed while it was being read. Duplicate product ID.');
        }
        $seen[$id] = true;
    }

    private function completeCollectionCount(?int $expected, int $fetched, string $gid): void
    {
        if ($expected !== $fetched) {
            throw new RuntimeException('Shopify returned incomplete pagination for '.$gid.'. Membership changed while it was being read; changes remain pending.');
        }
    }

    /** Only an explicit null in a successful, parsed response establishes unavailability. */
    private function collectionResponseNode(array $data, string $gid): array
    {
        if (! array_key_exists('collection', $data)) {
            throw new RuntimeException('Shopify returned an incomplete collection response for '.$gid.'. The collection could not be verified; changes remain pending.');
        }
        if ($data['collection'] === null) {
            throw new ShopYourVibeCollectionUnavailableException($gid);
        }
        if (! is_array($data['collection']) || ($data['collection']['id'] ?? null) !== $gid) {
            throw new RuntimeException('Shopify returned a malformed collection response for '.$gid.'. The collection could not be verified; changes remain pending.');
        }

        return $data['collection'];
    }

    /** Lightweight collection data used while globally configuring mappings. */
    public function collectionMapping(string $gid): array
    {
        $this->gid($gid, 'Collection');
        $data = $this->graphql(<<<'GQL'
query VibeCollectionMapping($id: ID!) { collection(id: $id) {
  id title handle productsCount { count }
  ruleSet { appliedDisjunctively rules { column relation condition } }
} }
GQL, ['id' => $gid]);
        $node = $this->collectionResponseNode($data, $gid);
        $tagRules = collect(data_get($node, 'ruleSet.rules', []))
            ->filter(fn ($rule) => strtoupper((string) ($rule['column'] ?? '')) === 'TAG'
                && strtoupper((string) ($rule['relation'] ?? '')) === 'EQUALS')
            ->pluck('condition')->filter(fn ($tag) => trim((string) $tag) !== '')->unique(fn ($tag) => mb_strtolower(trim($tag)))->values();

        return [
            'gid' => $gid,
            'title' => $node['title'],
            'handle' => $node['handle'],
            'detected_membership_tag' => $tagRules->count() === 1 ? trim((string) $tagRules->first()) : null,
            'product_count' => (int) data_get($node, 'productsCount.count', 0),
        ];
    }

    /**
     * @return array<int, array{gid:string,title:string,handle:string,tag_rules:array<int,string>}>
     */
    public function siblingCollectionCandidates(): array
    {
        $result = [];
        $after = null;
        do {
            $data = $this->graphql(<<<'GQL'
query VibeSiblingCollections($after: String) { collections(first: 100, after: $after) {
  nodes {
    id title handle
    ruleSet { rules { column relation condition } }
  }
  pageInfo { hasNextPage endCursor }
} }
GQL, ['after' => $after]);
            foreach ($data['collections']['nodes'] as $node) {
                $tagRules = collect(data_get($node, 'ruleSet.rules', []))
                    ->filter(fn ($rule) => strtoupper((string) ($rule['column'] ?? '')) === 'TAG')
                    ->pluck('condition')
                    ->filter(fn ($tag) => trim((string) $tag) !== '')
                    ->values()
                    ->all();
                $haystack = strtolower($node['title'].' '.$node['handle'].' '.implode(' ', $tagRules));
                if (! preg_match('/(?:^|[\s_-])siblings?(?:$|[\s_-])/', $haystack)) {
                    continue;
                }

                $result[] = [
                    'gid' => $node['id'],
                    'title' => $node['title'],
                    'handle' => $node['handle'],
                    'tag_rules' => $tagRules,
                ];
            }
            $after = $this->cursor($data['collections']);
        } while ($after !== null);

        return $result;
    }

    public function parentProducts(string $gid): array
    {
        $this->gid($gid, 'Collection');
        $after = null;
        $products = [];
        do {
            $data = $this->graphql(<<<'GQL'
query VibeParentProducts($id: ID!, $after: String) { collection(id: $id) {
  products(first: 100, after: $after, sortKey: COLLECTION_DEFAULT) {
    nodes {
      id title vendor productType status tags featuredImage { url }
      materialsAndDimensions: metafield(namespace: "custom", key: "materials_and_dimensions") { type value reference { ... on Metaobject { displayName handle } } references(first: 50) { nodes { ... on Metaobject { displayName handle } } } }
      colorPattern: metafield(namespace: "shopify", key: "color-pattern") { type value reference { ... on Metaobject { displayName handle } } references(first: 50) { nodes { ... on Metaobject { displayName handle } } } }
      jewelryMaterial: metafield(namespace: "shopify", key: "jewelry-material") { type value reference { ... on Metaobject { displayName handle } } references(first: 50) { nodes { ... on Metaobject { displayName handle } } } }
      beadColourFinish: metafield(namespace: "stiletto", key: "bead_colour_finish") { type value reference { ... on Metaobject { displayName handle } } references(first: 50) { nodes { ... on Metaobject { displayName handle } } } }
      variants(first: 20) { nodes { sku inventoryQuantity availableForSale inventoryItem { tracked } } }
    }
    pageInfo { hasNextPage endCursor }
  }
} }
GQL, ['id' => $gid, 'after' => $after]);
            $connection = data_get($data, 'collection.products')
                ?? throw new RuntimeException('The selected collection is no longer available in Shopify.');
            foreach ($connection['nodes'] as $product) {
                $products[] = $this->productCard($product);
            }
            $after = $this->cursor($connection);
        } while ($after !== null);

        return $products;
    }

    public function productTags(string $gid): array
    {
        $this->gid($gid, 'Product');
        $data = $this->graphql(<<<'GQL'
query VibeProductTags($id: ID!) { product(id: $id) { id tags } }
GQL, ['id' => $gid]);

        $product = $data['product'] ?? throw new RuntimeException('This product is no longer available in Shopify.');
        if (($product['id'] ?? null) === $gid && is_array($product['tags'] ?? null)) {
            app(StyleEditSelection::class)->discover($product['tags']);
            app(EngravedOptionSelection::class)->discover($product['tags']);
        }

        return $product;
    }

    private function productCard(array $product): array
    {
        $variants = collect(data_get($product, 'variants.nodes', []));
        $variant = $variants->first(fn (mixed $node): bool => trim((string) data_get($node, 'sku')) !== '')
            ?? $variants->first()
            ?? [];

        return [
            'id' => $product['id'],
            'title' => $product['title'],
            'vendor' => $product['vendor'] ?? null,
            'type' => $product['productType'] ?? null,
            'status' => $product['status'] ?? null,
            'tags' => array_values($product['tags'] ?? []),
            'image' => data_get($product, 'featuredImage.url'),
            'sku' => data_get($variant, 'sku'),
            'skus' => $variants->pluck('sku')->filter(fn ($sku) => is_string($sku) && trim($sku) !== '')->values()->all(),
            'inventory_quantity' => data_get($variant, 'inventoryQuantity'),
            'inventory_tracked' => data_get($variant, 'inventoryItem.tracked'),
            'available_for_sale' => data_get($variant, 'availableForSale'),
            'shopify_metafields' => [
                HeaderStore::MATERIALS_AND_DIMENSIONS => $product['materialsAndDimensions'] ?? null,
                HeaderStore::COLOR_METAFIELD => $product['colorPattern'] ?? null,
                HeaderStore::JEWELRY_MATERIAL => $product['jewelryMaterial'] ?? null,
                HeaderStore::BEAD_COLOUR_FINISH => $product['beadColourFinish'] ?? null,
            ],
        ];
    }

    public function addProductTags(string $gid, array $tags, ?callable $beforeWrite = null): void
    {
        if (! config('new_in_expiration.enforcement_enabled')
            || ! app(NewInTagClassifier::class)->hasAutoRemove($tags)) {
            $this->tagMutation('tagsAdd', 'VibeTagsAdd', $gid, $tags, $beforeWrite);

            return;
        }

        app(NewInTagExpirationService::class)->withGuardedTagMutation(
            $gid,
            $tags,
            function (array $filtered, ?callable $beforeRequest) use ($gid, $tags, $beforeWrite): void {
                if (count($filtered) !== count($tags)) {
                    throw new RuntimeException('New In tags require a verified Shopify creation date within the New In window.');
                }

                $this->tagMutation('tagsAdd', 'VibeTagsAdd', $gid, $filtered, function () use ($beforeRequest, $beforeWrite): void {
                    if ($beforeRequest !== null) {
                        $beforeRequest();
                    }
                    if ($beforeWrite !== null) {
                        $beforeWrite();
                    }
                });
            },
        );
    }

    public function removeProductTags(string $gid, array $tags, ?callable $beforeWrite = null): void
    {
        $this->tagMutation('tagsRemove', 'VibeTagsRemove', $gid, $tags, $beforeWrite);
    }

    private function tagMutation(string $field, string $operation, string $gid, array $tags, ?callable $beforeRequest = null): void
    {
        $this->gid($gid, 'Product');
        $data = $this->graphql("mutation {$operation}(\$id: ID!, \$tags: [String!]!) { {$field}(id: \$id, tags: \$tags) { node { id } userErrors { field message } } }", [
            'id' => $gid, 'tags' => array_values(array_unique($tags)),
        ], $beforeRequest);
        $errors = data_get($data, $field.'.userErrors', []);
        if ($errors !== []) {
            throw new RuntimeException(collect($errors)->pluck('message')->join('; '));
        }
    }

    public function images(string $search = '', ?string $after = null): array
    {
        $data = $this->graphql(<<<'GQL'
query VibeImages($query: String!, $after: String) { files(first: 24, after: $after, query: $query) {
  nodes { ... on MediaImage { id alt fileStatus image { url } } } pageInfo { hasNextPage endCursor }
} }
GQL, ['query' => 'media_type:IMAGE'.($search !== '' ? ' AND filename:'.json_encode('*'.$search.'*') : ''), 'after' => $after]);

        return ['images' => array_values(array_filter($data['files']['nodes'], fn ($image) => ($image['fileStatus'] ?? '') === 'READY')),
            'after' => $this->cursor($data['files'])];
    }

    public function saveCard(array $card): string
    {
        $fields = collect(['name', 'image', 'link'])->map(fn ($key) => ['key' => $key, 'value' => (string) $card[$key]])->all();
        if ($card['id']) {
            $this->gid($card['id'], 'Metaobject');
            $data = $this->mutation(<<<'GQL'
mutation VibeUpdate($id: ID!, $input: MetaobjectUpdateInput!) { metaobjectUpdate(id: $id, metaobject: $input) {
  metaobject { id } userErrors { field message }
} }
GQL, ['id' => $card['id'], 'input' => ['fields' => $fields]], 'metaobjectUpdate');
        } else {
            if ($this->publishable === null) {
                $this->definition();
            }
            $input = ['fields' => $fields];
            if ($this->publishable) {
                $input['capabilities'] = ['publishable' => ['status' => 'ACTIVE']];
            }
            // A persisted UUID handle makes retries safe after an ambiguous network response.
            $data = $this->mutation(<<<'GQL'
mutation VibeCreate($handle: MetaobjectHandleInput!, $input: MetaobjectUpsertInput!) { metaobjectUpsert(handle: $handle, metaobject: $input) {
  metaobject { id capabilities { publishable { status } } } userErrors { field message }
} }
GQL, ['handle' => ['type' => self::TYPE, 'handle' => $card['handle']], 'input' => $input], 'metaobjectUpsert');
            if ($this->publishable && data_get($data, 'metaobject.capabilities.publishable.status') !== 'ACTIVE') {
                throw new RuntimeException('Shopify did not confirm that the new vibe card is active. Retry the push to finish activating it.');
            }
        }

        return $data['metaobject']['id'] ?? throw new RuntimeException('Shopify did not confirm the saved card.');
    }

    public function image(string $gid, bool $wait = false): array
    {
        $this->gid($gid, 'MediaImage');
        for ($attempt = 0; $attempt < ($wait ? 10 : 1); $attempt++) {
            $data = $this->graphql(<<<'GQL'
query VibeImage($id: ID!) { node(id: $id) { ... on MediaImage { id alt fileStatus image { url } } } }
GQL, ['id' => $gid]);
            $image = $data['node'] ?? null;
            if (($image['fileStatus'] ?? '') === 'READY' && ! empty($image['image']['url'])) {
                return $image;
            }
            if (! $wait || ! $image || ($image['fileStatus'] ?? '') === 'FAILED') {
                break;
            }
            usleep(500000);
        }
        throw new RuntimeException('The Shopify image is not ready. Wait a moment and retry the push, or choose another image.');
    }

    public function assertCardDeletable(array $card, ?string $allowedParent = null): ?string
    {
        if ($card['id']) {
            $this->gid($card['id'], 'Metaobject');
        }
        $after = null;
        do {
            $selection = $card['id'] ? 'metaobject(id: $id)' : 'metaobjectByHandle(handle: $handle)';
            $argument = $card['id'] ? '$id: ID!' : '$handle: MetaobjectHandleInput!';
            $variables = $card['id'] ? ['id' => $card['id']] : ['handle' => ['type' => self::TYPE, 'handle' => $card['handle']]];
            $data = $this->graphql('query VibeDeletionCheck('.$argument.', $after: String) { object: '.$selection.' {
                id type fields { key value }
                referencedBy(first: 100, after: $after) {
                    nodes { namespace key referencer { ... on Collection { id } } }
                    pageInfo { hasNextPage endCursor }
                }
            } }', $variables + ['after' => $after]);
            if (! array_key_exists('object', $data)) {
                throw new RuntimeException('Shopify did not confirm whether the vibe card exists.');
            }
            $object = $data['object'];
            if ($object === null) {
                return null;
            }
            if ($object['type'] !== self::TYPE) {
                throw new RuntimeException('Only Shop Your Vibe preview cards can be deleted here.');
            }
            $fields = array_column($object['fields'], 'value', 'key');
            foreach (['name', 'image', 'link'] as $field) {
                $remote = self::canonicalCardField($field, (string) ($fields[$field] ?? ''));
                $expected = self::canonicalCardField($field, (string) ($card[$field] ?? ''));
                if ($remote !== $expected) {
                    $name = trim((string) ($card['name'] ?? 'Untitled'));
                    throw new RuntimeException('The vibe card changed in Shopify after removal was requested ('.$name.', field: '.$field.'). Refresh and review it before deleting.');
                }
            }
            foreach ($object['referencedBy']['nodes'] as $reference) {
                if (! $allowedParent || $reference['namespace'] !== 'custom' || $reference['key'] !== self::KEY
                    || data_get($reference, 'referencer.id') !== $allowedParent) {
                    throw new RuntimeException('This vibe card is still referenced elsewhere in Shopify. Remove it from this layout only, or remove its other references before deleting it permanently.');
                }
            }
            $after = $this->cursor($object['referencedBy']);
        } while ($after !== null);

        return $object['id'];
    }

    public function deleteCard(array $card): void
    {
        // Recheck after detaching the current layout; never delete a shared card.
        $gid = $this->assertCardDeletable($card);
        if ($gid === null) {
            return;
        }
        $result = $this->mutation(<<<'GQL'
mutation VibeDeleteCard($id: ID!) { metaobjectDelete(id: $id) { deletedId userErrors { field message } } }
GQL, ['id' => $gid], 'metaobjectDelete');
        if (($result['deletedId'] ?? null) !== $gid) {
            throw new RuntimeException('Shopify did not confirm deletion of the vibe card. Retry the push to confirm.');
        }
    }

    public function collectionForDeletion(array $deletion): ?array
    {
        $isNew = str_starts_with($deletion['gid'], 'new:');
        if (! $isNew) {
            $this->gid($deletion['gid'], 'Collection');
        }
        $argument = $isNew ? '$handle: String!' : '$id: ID!';
        $selection = $isNew ? 'collectionByIdentifier(identifier: {handle: $handle})' : 'collection(id: $id)';
        $data = $this->graphql('query VibeCollectionDeletionCheck('.$argument.') { target: '.$selection.' {
            id title handle metafield(namespace: "custom", key: "syv_creation_token") { value }
        } }', $isNew ? ['handle' => $deletion['handle']] : ['id' => $deletion['gid']]);
        if (! array_key_exists('target', $data)) {
            throw new RuntimeException('Shopify did not confirm whether the collection exists.');
        }
        $collection = $data['target'];
        if ($collection && ($collection['handle'] !== $deletion['handle']
            || ($isNew && (empty($deletion['token']) || data_get($collection, 'metafield.value') !== $deletion['token'])))) {
            throw new RuntimeException('The collection changed in Shopify. Refresh and review before deleting it.');
        }

        return $collection;
    }

    public function deleteCollectionOnly(array $deletion): ?string
    {
        $collection = $this->collectionForDeletion($deletion);
        if ($collection === null) {
            return null;
        }
        // collectionDelete removes the grouping, not its products. Do not use productDelete here.
        $result = $this->mutation(<<<'GQL'
mutation VibeDeleteCollection($input: CollectionDeleteInput!) { collectionDelete(input: $input) {
  deletedCollectionId userErrors { field message }
} }
GQL, ['input' => ['id' => $collection['id']]], 'collectionDelete');
        if (($result['deletedCollectionId'] ?? null) !== $collection['id']) {
            throw new RuntimeException('Shopify did not confirm deletion of the collection. Retry the push to confirm.');
        }

        return $collection['id'];
    }

    public function uploadImage(string $path, string $token, string $title): string
    {
        if (! preg_match('~^shop-your-vibe/[a-zA-Z0-9_-]+\.(jpg|jpeg|png|webp)$~', $path)) {
            throw new RuntimeException('Invalid collection image path.');
        }
        $filename = 'cms-vibe-'.$token.'.'.pathinfo($path, PATHINFO_EXTENSION);
        // A stable filename and RAISE_ERROR prevent duplicate files after a lost response.
        $found = $this->graphql(<<<'GQL'
query VibeUploadedImage($query: String!) { files(first: 2, query: $query) { nodes { ... on MediaImage { id } } } }
GQL, ['query' => 'filename:'.json_encode($filename)]);
        if ($gid = data_get($found, 'files.nodes.0.id')) {
            return $gid;
        }
        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            throw new RuntimeException('The uploaded image is missing. Choose another image before pushing.');
        }
        $staged = $this->mutation(<<<'GQL'
mutation VibeStageImage($input: [StagedUploadInput!]!) { stagedUploadsCreate(input: $input) {
  stagedTargets { url resourceUrl parameters { name value } } userErrors { field message }
} }
GQL, ['input' => [['resource' => 'FILE', 'filename' => $filename, 'mimeType' => $disk->mimeType($path), 'httpMethod' => 'POST']]], 'stagedUploadsCreate');
        $target = $staged['stagedTargets'][0] ?? throw new RuntimeException('Shopify did not provide an upload target.');
        $stream = $disk->readStream($path);
        try {
            if ($this->beforeMutation) {
                ($this->beforeMutation)();
            }
            Http::timeout(120)->attach('file', $stream, $filename)
                ->post($target['url'], array_column($target['parameters'], 'value', 'name'))->throw();
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $result = $this->mutation(<<<'GQL'
mutation VibeFileCreate($files: [FileCreateInput!]!) { fileCreate(files: $files) {
  files { id } userErrors { field message }
} }
GQL, ['files' => [['originalSource' => $target['resourceUrl'], 'filename' => $filename,
            'contentType' => 'IMAGE', 'alt' => $title, 'duplicateResolutionMode' => 'RAISE_ERROR']]], 'fileCreate');

        return $result['files'][0]['id'] ?? throw new RuntimeException('Shopify did not confirm the uploaded image.');
    }

    public static function canonicalCardField(string $field, string $value): string
    {
        $value = trim($value);
        if ($field === 'link') {
            return self::canonicalLink($value);
        }

        return $value;
    }

    public static function canonicalLink(string $link): string
    {
        $link = trim($link);
        if ($link === '') {
            return '';
        }
        $parts = parse_url($link);
        if (! is_array($parts) || empty($parts['host'])) {
            $path = (string) (parse_url($link, PHP_URL_PATH) ?? $link);

            return rtrim($path, '/');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';

        return $scheme.'://'.$host.$path.$query;
    }

    public function findCollectionByHandle(string $handle): ?array
    {
        $data = $this->graphql(<<<'GQL'
query VibeCollectionByHandle($handle: String!) { collectionByIdentifier(identifier: {handle: $handle}) {
  id title handle metafield(namespace: "custom", key: "syv_creation_token") { value }
} }
GQL, ['handle' => $handle]);

        if (! array_key_exists('collectionByIdentifier', $data)) {
            throw new RuntimeException('Shopify did not confirm whether the handle "'.$handle.'" is available. The collection was not created.');
        }

        return $data['collectionByIdentifier'];
    }

    public function createCollection(array $creation, ?string $imageUrl): array
    {
        $existing = $this->graphql(<<<'GQL'
query VibeCollectionByHandle($handle: String!) { collectionByIdentifier(identifier: {handle: $handle}) {
  id title handle metafield(namespace: "custom", key: "syv_creation_token") { value }
} }
GQL, ['handle' => $creation['handle']]);
        if ($collection = $existing['collectionByIdentifier'] ?? null) {
            if (data_get($collection, 'metafield.value') !== $creation['token']) {
                throw new RuntimeException('The handle "'.$creation['handle'].'" is already used in Shopify. Remove this new vibe and choose the existing collection or a different handle.');
            }

            return $collection;
        }
        $membershipTag = trim((string) ($creation['membership_tag'] ?? $creation['handle']));
        $input = ['title' => $creation['title'], 'handle' => $creation['handle'], 'sortOrder' => 'MANUAL',
            'ruleSet' => ['appliedDisjunctively' => false, 'rules' => [[
                'column' => 'TAG',
                'relation' => 'EQUALS',
                'condition' => $membershipTag,
            ]]],
            'metafields' => [['namespace' => 'custom', 'key' => 'syv_creation_token', 'type' => 'single_line_text_field', 'value' => $creation['token']]]];
        if ($imageUrl) {
            $input['image'] = ['src' => $imageUrl, 'altText' => $creation['title']];
        }
        $result = $this->mutation(<<<'GQL'
mutation VibeCollectionCreate($input: CollectionInput!) { collectionCreate(input: $input) {
  collection { id title handle image { url } } userErrors { field message }
} }
GQL, ['input' => $input], 'collectionCreate');

        return $result['collection'] ?? throw new RuntimeException('Shopify did not confirm the new collection.');
    }

    public function onlineStorePublication(): string
    {
        $after = null;
        do {
            $data = $this->graphql(<<<'GQL'
query VibePublications($after: String) { publications(first: 100, after: $after) {
  nodes { id name app { title } } pageInfo { hasNextPage endCursor }
} }
GQL, ['after' => $after]);
            foreach ($data['publications']['nodes'] as $publication) {
                if (strtolower($publication['name']) === 'online store' || strtolower(data_get($publication, 'app.title', '')) === 'online store') {
                    return $publication['id'];
                }
            }
            $after = $this->cursor($data['publications']);
        } while ($after !== null);
        throw new RuntimeException('The Online Store publication was not found. Check the Shopify app’s read_publications and write_publications access.');
    }

    public function publishCollection(string $gid, string $publication): void
    {
        $this->mutation(<<<'GQL'
mutation VibePublishCollection($id: ID!, $input: [PublicationInput!]!) { publishablePublish(id: $id, input: $input) {
  userErrors { field message }
} }
GQL, ['id' => $gid, 'input' => [['publicationId' => $publication]]], 'publishablePublish');
        $result = $this->graphql(<<<'GQL'
query VibePublicationStatus($id: ID!, $publication: ID!) { collection(id: $id) { publishedOnPublication(publicationId: $publication) } }
GQL, ['id' => $gid, 'publication' => $publication]);
        if (data_get($result, 'collection.publishedOnPublication') !== true) {
            throw new RuntimeException('Shopify has not confirmed Online Store publication. Retry the push to confirm.');
        }
    }

    public function setReferences(string $gid, array $ids, ?string $digest): void
    {
        $this->gid($gid, 'Collection');
        foreach ($ids as $id) {
            $this->gid($id, 'Metaobject');
        }
        $data = $this->mutation(<<<'GQL'
mutation VibeReferences($metafields: [MetafieldsSetInput!]!) { metafieldsSet(metafields: $metafields) {
  metafields { value } userErrors { field message }
} }
GQL, ['metafields' => [['ownerId' => $gid, 'namespace' => 'custom', 'key' => self::KEY,
            'type' => 'list.metaobject_reference', 'value' => json_encode(array_values($ids)), 'compareDigest' => $digest]]], 'metafieldsSet');
        if (json_decode($data['metafields'][0]['value'] ?? 'null', true) !== array_values($ids)) {
            throw new RuntimeException('Shopify did not confirm the preview card order.');
        }
    }

    public function enableManual(string $gid): void
    {
        $data = $this->mutation(<<<'GQL'
mutation VibeManual($input: CollectionInput!) { collectionUpdate(input: $input) {
  collection { id sortOrder } userErrors { field message }
} }
GQL, ['input' => ['id' => $gid, 'sortOrder' => 'MANUAL']], 'collectionUpdate');
        if (($data['collection']['sortOrder'] ?? '') !== 'MANUAL') {
            throw new RuntimeException('Shopify did not confirm manual sorting.');
        }
    }

    public function addProducts(string $gid, array $ids): void
    {
        $this->mutation(<<<'GQL'
mutation VibeAddProducts($id: ID!, $ids: [ID!]!) { collectionAddProducts(id: $id, productIds: $ids) {
  collection { id } userErrors { field message }
} }
GQL, ['id' => $gid, 'ids' => array_values($ids)], 'collectionAddProducts');
    }

    public function removeProducts(string $gid, array $ids): string
    {
        $data = $this->mutation(<<<'GQL'
mutation VibeRemoveProducts($id: ID!, $ids: [ID!]!) { collectionRemoveProducts(id: $id, productIds: $ids) {
  job { id } userErrors { field message }
} }
GQL, ['id' => $gid, 'ids' => array_values($ids)], 'collectionRemoveProducts');

        return $data['job']['id'] ?? throw new RuntimeException('Shopify did not return the membership job.');
    }

    public function reorderProducts(string $gid, array $moves): string
    {
        $data = $this->mutation(<<<'GQL'
mutation VibeReorderProducts($id: ID!, $moves: [MoveInput!]!) { collectionReorderProducts(id: $id, moves: $moves) {
  job { id } userErrors { field message }
} }
GQL, ['id' => $gid, 'moves' => $moves], 'collectionReorderProducts');

        return $data['job']['id'] ?? throw new RuntimeException('Shopify did not return the ordering job.');
    }

    public function jobDone(string $gid): bool
    {
        $data = $this->graphql('query VibeJob($id: ID!) { job(id: $id) { id done } }', ['id' => $gid]);
        if (! isset($data['job'])) {
            throw new RuntimeException('The Shopify job could not be confirmed. Changes remain pending.');
        }

        return $data['job']['done'] === true;
    }

    private function mutation(string $query, array $variables, string $key): array
    {
        $data = $this->graphql($query, $variables);
        $payload = $data[$key] ?? throw new RuntimeException('Shopify returned an incomplete response.');
        if (! array_key_exists('userErrors', $payload) || $payload['userErrors'] !== []) {
            throw new RuntimeException(collect($payload['userErrors'] ?? [])->pluck('message')->implode('; ') ?: 'Shopify did not confirm the operation.');
        }

        return $payload;
    }

    private function references(?array $metafield): array
    {
        if ($metafield === null) {
            return [];
        }
        if ($metafield['type'] !== 'list.metaobject_reference') {
            throw new RuntimeException('The preview collection field has an unexpected type.');
        }
        $ids = json_decode($metafield['value'], true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($ids) || ! array_is_list($ids)) {
            throw new RuntimeException('The preview card reference list is invalid.');
        }
        foreach ($ids as $id) {
            $this->gid($id, 'Metaobject');
        }

        return $ids;
    }

    private function rememberCollection(array $node, ?int $userId): void
    {
        $gid = trim((string) ($node['id'] ?? ''));
        $handle = trim((string) ($node['handle'] ?? ''));
        $title = trim((string) ($node['title'] ?? ''));
        if ($gid === '' || $handle === '' || $title === '' || ! preg_match('~^gid://shopify/Collection/\d+$~', $gid)) {
            return;
        }

        $existing = ShopifyCollection::query()->where('shopify_id', $gid)->latest('id')->first();
        if ($existing) {
            if ($existing->handle === $handle && trim((string) $existing->title) === $title) {
                return;
            }
            $existing->fill(['handle' => $handle, 'title' => $title, 'last_synced_at' => now()]);
            if ($existing->isDirty()) {
                $existing->save();
            }

            return;
        }

        $importId = ShopifyCollection::query()->latest('id')->value('import_id')
            ?? Import::query()->where('filename', 'shopify-collections')->latest('id')->value('id');
        if (! $importId) {
            if (! $userId) {
                throw new RuntimeException('Shopify returned a new collection, but there is no stored catalogue to add it to.');
            }
            $importId = Import::create([
                'filename' => 'shopify-collections',
                'mode' => 'overwrite',
                'status' => 'ready',
                'created_by' => $userId,
                'is_current' => false,
                'is_valid' => true,
            ])->id;
        }

        ShopifyCollection::withoutEvents(fn () => ShopifyCollection::create([
            'import_id' => $importId,
            'shopify_id' => $gid,
            'handle' => $handle,
            'title' => $title,
            'last_synced_at' => now(),
            'sync_status' => ShopifyCollection::SYNC_STATUS_SYNCED,
        ]));
    }

    private function cursor(array $connection): ?string
    {
        if ($connection['pageInfo']['hasNextPage']) {
            return $connection['pageInfo']['endCursor'] ?: throw new RuntimeException('Shopify returned incomplete pagination.');
        }

        return null;
    }

    public function gid(string $id, string $type): void
    {
        if (! preg_match('~^gid://shopify/'.$type.'/\d+$~', $id)) {
            throw new RuntimeException('This record does not have a valid Shopify identifier.');
        }
    }
}
