<?php

namespace App\Services\Shopify;

use App\Contracts\ShopifyGraphqlGateway;
use App\Enums\PermissionEnum;
use App\Models\ChangeLog;
use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

final class ProductSalesChannelService
{
    public function __construct(private readonly ShopifyGraphqlGateway $client) {}

    /**
     * @return list<array{id:string,name:string}>
     */
    public function channels(): array
    {
        $channels = [];
        $after = null;
        do {
            $data = $this->client->graphql(<<<'GRAPHQL'
query SalesChannelCatalog($after: String) {
  publications(first: 50, after: $after, catalogType: APP) {
    nodes {
      id
      name
      catalog {
        ... on AppCatalog {
          apps(first: 1) { nodes { title } }
        }
      }
    }
    pageInfo { hasNextPage endCursor }
  }
}
GRAPHQL, ['after' => $after]);
            $connection = data_get($data, 'publications');
            if (! is_array($connection['nodes'] ?? null)) {
                throw new \RuntimeException('Shopify did not return the sales channels.');
            }
            foreach ($connection['nodes'] as $node) {
                if (! is_array($node)) {
                    continue;
                }
                $id = trim((string) ($node['id'] ?? ''));
                if ($id === '') {
                    continue;
                }
                $channels[$id] = [
                    'id' => $id,
                    'name' => $this->channelName($node),
                ];
            }
            $after = $this->nextCursor($connection['pageInfo'] ?? null);
        } while ($after !== null);

        return array_values($channels);
    }

    /**
     * @return array{status:string,published_ids:list<string>,channels:list<array{id:string,name:string,published:bool,live:bool,available:bool}>}
     */
    public function snapshot(Product $product): array
    {
        $channels = $this->channels();
        $remote = $this->readProduct($product);
        $published = $remote['published'];
        $known = [];
        $rows = [];
        foreach ($channels as $channel) {
            $known[$channel['id']] = true;
            $rows[] = [
                'id' => $channel['id'],
                'name' => $channel['name'],
                'published' => isset($published[$channel['id']]),
                'live' => (bool) ($published[$channel['id']]['live'] ?? false),
                'available' => true,
            ];
        }
        foreach ($published as $id => $assignment) {
            if (isset($known[$id])) {
                continue;
            }
            $rows[] = [
                'id' => $id,
                'name' => $assignment['name'] !== '' ? $assignment['name'] : 'Unavailable sales channel',
                'published' => true,
                'live' => (bool) $assignment['live'],
                'available' => false,
            ];
        }

        return [
            'status' => $remote['status'],
            'published_ids' => array_keys($published),
            'channels' => $rows,
        ];
    }

    /**
     * @param  list<string>  $selectedIds
     * @return array{ok:bool,message:string,snapshot:array<string,mixed>}
     */
    public function apply(Product $product, array $selectedIds, ?User $user): array
    {
        if (! $user?->can(PermissionEnum::ShopifyPushProducts->value)) {
            throw new AuthorizationException('Shopify product permission is required to change sales channels.');
        }

        $before = $this->snapshot($product);
        $available = [];
        foreach ($before['channels'] as $channel) {
            if ($channel['available']) {
                $available[$channel['id']] = $channel['name'];
            }
        }
        $selected = [];
        foreach ($selectedIds as $id) {
            $id = trim((string) $id);
            if ($id === '') {
                continue;
            }
            if (! isset($available[$id]) && ! in_array($id, $before['published_ids'], true)) {
                return $this->result(false, 'One of the selected sales channels is no longer available.', $before);
            }
            $selected[$id] = true;
        }

        $current = array_fill_keys($before['published_ids'], true);
        $publish = array_values(array_diff(array_keys($selected), array_keys($current)));
        $unpublish = array_values(array_diff(array_keys($current), array_keys($selected)));
        if ($publish === [] && $unpublish === []) {
            return $this->result(true, 'Sales channels are already up to date.', $before);
        }

        try {
            if ($publish !== []) {
                $this->mutate('publishablePublish', $product, $publish);
            }
            if ($unpublish !== []) {
                $this->mutate('publishableUnpublish', $product, $unpublish);
            }
            $after = $this->snapshot($product);
        } catch (\Throwable $exception) {
            $after = null;
            try {
                $after = $this->snapshot($product);
            } catch (\Throwable) {
                $after = null;
            }
            $this->log($product, $user, $before, $after, 'failed', $exception->getMessage());

            return $this->result(false, $this->friendlyError($exception), $after ?? $before);
        }

        $expected = array_keys($selected);
        sort($expected);
        $actual = $after['published_ids'];
        sort($actual);
        $statusUnchanged = $after['status'] === $before['status'];
        $verified = $expected === $actual && $statusUnchanged;
        $message = $verified
            ? ($after['status'] === 'DRAFT'
                ? 'Shopify confirmed the sales channel assignments. The product is still DRAFT, so those channels are not live until the product is activated.'
                : 'Shopify confirmed the sales channel changes. Product status is still '.$after['status'].'.')
            : 'Shopify did not confirm the requested sales channels. The product was not reported as updated.';
        if (! $statusUnchanged) {
            $message = 'Shopify changed the product status during the sales channel update. Review the product in Shopify.';
        }
        $this->log($product, $user, $before, $after, $verified ? 'confirmed' : 'failed', $message);

        return $this->result($verified, $message, $verified ? $after : $after);
    }

    /**
     * @return array{status:string,published:array<string,array{name:string,live:bool}>}
     */
    private function readProduct(Product $product): array
    {
        $published = [];
        $status = '';
        $after = null;
        do {
            $data = $this->client->graphql(<<<'GRAPHQL'
query ProductSalesChannels($id: ID!, $after: String) {
  product(id: $id) {
    status
    resourcePublicationsV2(first: 50, after: $after, onlyPublished: false) {
      nodes { isPublished publication { id name } }
      pageInfo { hasNextPage endCursor }
    }
  }
}
GRAPHQL, ['id' => $this->productGid($product), 'after' => $after]);
            $remote = data_get($data, 'product');
            if (! is_array($remote)) {
                throw new \RuntimeException('Shopify did not return this product.');
            }
            $status = strtoupper(trim((string) ($remote['status'] ?? '')));
            $connection = $remote['resourcePublicationsV2'] ?? null;
            if (! is_array($connection['nodes'] ?? null)) {
                throw new \RuntimeException('Shopify did not return the product sales channels.');
            }
            foreach ($connection['nodes'] as $node) {
                if (! is_array($node)) {
                    continue;
                }
                $id = trim((string) data_get($node, 'publication.id'));
                if ($id !== '') {
                    $published[$id] = [
                        'name' => trim((string) data_get($node, 'publication.name')),
                        'live' => (bool) ($node['isPublished'] ?? false),
                    ];
                }
            }
            $after = $this->nextCursor($connection['pageInfo'] ?? null);
        } while ($after !== null);

        return ['status' => $status, 'published' => $published];
    }

    /** @param list<string> $publicationIds */
    private function mutate(string $mutation, Product $product, array $publicationIds): void
    {
        $field = $mutation === 'publishablePublish' ? 'publishablePublish' : 'publishableUnpublish';
        $data = $this->client->graphql(<<<GRAPHQL
mutation ProductSalesChannelChange(\$id: ID!, \$input: [PublicationInput!]!) {
  {$field}(id: \$id, input: \$input) {
    userErrors { field message }
  }
}
GRAPHQL, [
            'id' => $this->productGid($product),
            'input' => array_map(fn (string $id): array => ['publicationId' => $id], $publicationIds),
        ]);
        $errors = data_get($data, $field.'.userErrors', []);
        if (is_array($errors) && $errors !== []) {
            $message = collect($errors)->pluck('message')->filter()->implode(' ');
            throw new \RuntimeException($message !== '' ? $message : 'Shopify rejected the sales channel update.');
        }
        if (! is_array(data_get($data, $field))) {
            throw new \RuntimeException('Shopify did not confirm the sales channel update.');
        }
    }

    /** @param array<string, mixed> $node */
    private function channelName(array $node): string
    {
        $publicationName = trim((string) ($node['name'] ?? ''));
        if ($publicationName !== '') {
            return $publicationName;
        }
        $appTitle = trim((string) data_get($node, 'catalog.apps.nodes.0.title'));

        return $appTitle !== '' ? $appTitle : trim((string) ($node['id'] ?? ''));
    }

    private function nextCursor(mixed $pageInfo): ?string
    {
        if (! is_array($pageInfo) || empty($pageInfo['hasNextPage'])) {
            return null;
        }
        $cursor = trim((string) ($pageInfo['endCursor'] ?? ''));
        if ($cursor === '') {
            throw new \RuntimeException('Shopify did not return the next sales channel page.');
        }

        return $cursor;
    }

    private function productGid(Product $product): string
    {
        $id = trim((string) $product->shopify_id);
        if ($id === '') {
            throw new \RuntimeException('This product has no Shopify product ID.');
        }

        return str_starts_with($id, 'gid://shopify/') ? $id : 'gid://shopify/Product/'.$id;
    }

    private function friendlyError(\Throwable $exception): string
    {
        $message = trim($exception->getMessage());
        if (str_contains(strtolower($message), 'access denied') || str_contains(strtolower($message), 'permission')) {
            return 'Shopify refused the sales channel request because this app does not have publication permission.';
        }

        return $message !== '' ? $message : 'Shopify could not update the sales channels.';
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>|null  $after
     */
    private function log(Product $product, User $user, array $before, ?array $after, string $verification, string $message): void
    {
        ChangeLog::query()->create([
            'import_id' => $product->import_id,
            'product_id' => $product->id,
            'changed_by' => $user->id,
            'source' => 'sales_channels',
            'model_type' => Product::class,
            'model_id' => $product->id,
            'field' => 'sales_channels',
            'old_value' => json_encode($this->publishedNames($before), JSON_UNESCAPED_SLASHES),
            'new_value' => json_encode([
                'channels' => $after === null ? null : $this->publishedNames($after),
                'verification' => $verification,
                'message' => $message,
                'status' => $after['status'] ?? $before['status'],
            ], JSON_UNESCAPED_SLASHES),
        ]);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return list<string>
     */
    private function publishedNames(array $snapshot): array
    {
        return collect($snapshot['channels'] ?? [])
            ->filter(fn (array $channel): bool => (bool) ($channel['published'] ?? false))
            ->pluck('name')
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array{ok:bool,message:string,snapshot:array<string,mixed>}
     */
    private function result(bool $ok, string $message, array $snapshot): array
    {
        return ['ok' => $ok, 'message' => $message, 'snapshot' => $snapshot];
    }
}
