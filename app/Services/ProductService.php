<?php

namespace App\Services;

use App\Cache\ProductCache;
use App\Mappers\ProductDataMapper;
use App\Models\Product;
use App\Repositories\ProductRepository;
use Illuminate\Redis\RedisManager;

class ProductService
{
    public function __construct(
        private ProductRepository $productRepository,
        private ProductCache $cache,
        private RedisManager $redis,
    ) {}

    /**
     * 依瀏覽次數降冪取得熱門產品；同分按產品 ID 升冪，預設每頁十筆。
     *
     * @return array<string, array<int, array<string, mixed>>|int>
     */
    public function getPopularProducts(int $rowCountsPerPage = ProductRepository::DEFAULT_ROW_COUNTS_PER_PAGE, int $page = ProductRepository::DEFAULT_PAGE): array
    {
        return $this->productRepository->getProducts($rowCountsPerPage, $page);
    }

    /**
     * 取得單一產品資料
     *
     * @return array<string, mixed>
     */
    public function getProductData(Product $product): array
    {
        // 將儲存於 Redis 中的產品被瀏覽次數遞增
        $this->redis->zIncrby('product_view_counts', 1, (string) $product->id);

        // 如果產品資料存在於 Cache 中，直接從 Cache 中取得並回傳
        $cached = $this->cache->get($product->id);
        if ($cached !== null) {
            return $cached;
        }

        $product->load(['images', 'variants.productSpec']);
        $productData = ProductDataMapper::fromProduct($product);

        // 將產品資料存入 Cache 中，並設定過期時間為 1 小時
        $this->cache->put($product->id, $productData);

        return $productData;
    }
}
