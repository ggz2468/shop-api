<?php

namespace App\Cache;

use Closure;
use Illuminate\Cache\CacheManager;
use Predis\PredisException;
use Psr\Log\LoggerInterface;
use RedisException;

final class ProductCache
{
    private const int TTL_SECONDS = 3600;

    private const string INDEX_TAG = 'products_index';

    private const string PRODUCT_TAG = 'products';

    public function __construct(
        private CacheManager $cache,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param  Closure(): list<int>  $load
     * @return list<int>
     */
    public function rememberPageIds(int $page, int $rowCountsPerPage, Closure $load): array
    {
        return $this->cache->tags([self::INDEX_TAG])->remember(
            "product_ids:page:{$page}:row_counts_per_page:{$rowCountsPerPage}",
            self::TTL_SECONDS,
            $load,
        );
    }

    /** @return array<string, mixed>|null */
    public function get(int $productId): ?array
    {
        return $this->cache->tags([self::PRODUCT_TAG])->get($this->productKey($productId));
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, array<string, mixed>>
     */
    public function getMany(array $productIds): array
    {
        $keys = array_map($this->productKey(...), $productIds);
        $cached = $this->cache->tags([self::PRODUCT_TAG])->many($keys);
        $products = [];

        foreach ($keys as $index => $key) {
            if (isset($cached[$key])) {
                $products[$productIds[$index]] = $cached[$key];
            }
        }

        return $products;
    }

    /** @param array<string, mixed> $product */
    public function put(int $productId, array $product): void
    {
        $this->cache->tags([self::PRODUCT_TAG])->put($this->productKey($productId), $product, self::TTL_SECONDS);
    }

    /** @param array<int, array<string, mixed>> $products */
    public function putMany(array $products): void
    {
        $entries = [];

        foreach ($products as $productId => $product) {
            $entries[$this->productKey($productId)] = $product;
        }

        $this->cache->tags([self::PRODUCT_TAG])->putMany($entries, self::TTL_SECONDS);
    }

    /** @param array<int, int> $productIds */
    public function forgetProducts(array $productIds): void
    {
        $store = $this->cache->store();
        if (! $store->supportsTags()) {
            return;
        }

        $products = $store->tags([self::PRODUCT_TAG]);

        foreach (array_unique($productIds) as $productId) {
            try {
                $products->forget($this->productKey($productId));
            } catch (RedisException|PredisException $e) {
                $this->logger->warning('商品快取失效失敗', ['product_id' => $productId, 'exception' => $e]);
            }
        }
    }

    public function invalidate(): void
    {
        $this->cache->tags([self::INDEX_TAG])->flush();
        $this->cache->tags([self::PRODUCT_TAG])->flush();
    }

    private function productKey(int $productId): string
    {
        return "product:{$productId}";
    }
}
