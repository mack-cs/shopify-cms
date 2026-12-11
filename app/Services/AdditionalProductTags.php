<?php

namespace App\Services;

use App\Models\Product;

/**
 * Adds tag values onto a product that already exists in Shopify.
 * Reads the current tags and sends only the missing ones through tagsAdd,
 * so tags that exist only in Shopify stay in place.
 */
final class AdditionalProductTags
{
    public function __construct(
        private readonly ShopifyApiClient $client,
    ) {}

    public function normalize(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = implode(', ', array_map(static fn (mixed $tag): string => trim((string) $tag), $value));
        }

        return TagNormalizer::normalizeString(is_string($value) ? $value : null);
    }

    /**
     * @param  array<int, string>  $tags
     * @return array<int, string>
     */
    public function merge(array $tags, mixed $additional): array
    {
        $extra = TagNormalizer::parseTokens($this->normalize($additional));
        if ($extra === []) {
            return array_values($tags);
        }

        return TagNormalizer::parseTokens(TagNormalizer::normalizeFromArray([...$tags, ...$extra]));
    }

    /**
     * Additional tags that are not already present. A blank field returns nothing,
     * so the caller does not add or remove Shopify tags.
     *
     * @param  array<int, string>  $current
     * @return array<int, string>
     */
    public function missing(array $current, mixed $additional): array
    {
        $wanted = TagNormalizer::parseTokens($this->normalize($additional));
        if ($wanted === []) {
            return [];
        }

        $present = [];
        foreach ($current as $tag) {
            $token = TagNormalizer::normalizeToken((string) $tag);
            if ($token !== null) {
                $present[$token] = true;
            }
        }

        return array_values(array_filter(
            $wanted,
            fn (string $tag): bool => ! isset($present[$tag])
        ));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function includeInCreateInput(array $input, mixed $additional): array
    {
        if (TagNormalizer::parseTokens($this->normalize($additional)) === []) {
            return $input;
        }

        $tags = is_array($input['tags'] ?? null) ? array_values($input['tags']) : [];
        $merged = $this->merge($tags, $additional);
        if ($merged === []) {
            unset($input['tags']);

            return $input;
        }

        $input['tags'] = $merged;

        return $input;
    }

    /**
     * Append additional tags to an existing Shopify product.
     * Reads the current tags and sends only tags that are not already there.
     *
     * @return array<int, string> tags sent to tagsAdd
     */
    public function appendToExistingProduct(string $productGid, mixed $additional, ?Product $product = null): array
    {
        $productGid = trim($productGid);
        $missing = $this->missing([], $additional);
        if ($productGid === '' || $missing === []) {
            return [];
        }

        $current = $this->currentTags($productGid);
        $missing = $this->missing($current, $additional);
        if ($missing === []) {
            return [];
        }

        app(NewInTagExpirationService::class)->withGuardedTagMutation(
            $productGid,
            $missing,
            function (array $filtered, ?callable $beforeRequest) use ($productGid): void {
                if ($filtered === []) {
                    return;
                }

                $this->tagsAdd($productGid, $filtered, $beforeRequest);
            },
            $product,
        );

        return $missing;
    }

    /**
     * @return array<int, string>
     */
    public function currentTags(string $productGid): array
    {
        $data = $this->client->graphql(<<<'GQL'
query AdditionalProductTags($id: ID!) {
  product(id: $id) { id tags }
}
GQL, ['id' => $productGid]);

        $product = $data['product'] ?? null;
        if (! is_array($product)) {
            throw new \RuntimeException('Shopify did not return the product tags.');
        }

        $tags = $product['tags'] ?? [];

        return is_array($tags) ? array_values(array_map(static fn (mixed $tag): string => (string) $tag, $tags)) : [];
    }

    /**
     * @param  array<int, string>  $tags
     */
    private function tagsAdd(string $productGid, array $tags, ?callable $beforeRequest = null): void
    {
        $data = $this->client->graphql(<<<'GQL'
mutation AdditionalProductTagsAdd($id: ID!, $tags: [String!]!) {
  tagsAdd(id: $id, tags: $tags) {
    node { id }
    userErrors { field message }
  }
}
GQL, [
            'id' => $productGid,
            'tags' => array_values($tags),
        ], $beforeRequest);

        $payload = $data['tagsAdd'] ?? null;
        if (! is_array($payload)) {
            throw new \RuntimeException('Shopify did not return the additional tag result.');
        }

        $errors = $payload['userErrors'] ?? [];
        if (is_array($errors) && $errors !== []) {
            $message = collect($errors)->pluck('message')->filter()->implode('; ');
            throw new \RuntimeException($message !== '' ? $message : 'Shopify rejected the additional tags.');
        }
    }
}
