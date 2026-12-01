<?php

namespace App\Repositories;

use App\Cache\ProductCache;
use App\Mappers\ProductDataMapper;
use App\Models\Product;

class ProductRepository extends Repository
{
    /**
     * 預設排序欄位
     */
    public const string DEFAULT_SORT_FIELD = 'view_counts';

    /**
     * 預設排序方向
     */
    public const string DEFAULT_SORT_DIRECTION = 'desc';

    /**
     * 預設每頁資料筆數
     */
    public const int DEFAULT_ROW_COUNTS_PER_PAGE = 10;

    /**
     * 預設頁碼
     */
    public const int DEFAULT_PAGE = 1;

    public function __construct(
        private ProductCache $cache,
    ) {
        parent::__construct();
    }

    /**
     * 取得產品
     *
     * @return array<string, array<int, array<string, mixed>>|int>
     */
    public function getProducts(int $rowCountsPerPage = self::DEFAULT_ROW_COUNTS_PER_PAGE, int $page = self::DEFAULT_PAGE): array
    {
        // 定義資料總筆數
        $totalRowCounts = Product::count();

        // 取得產品編號
        $productIds = $this->cache->rememberPageIds($page, $rowCountsPerPage, function () use ($rowCountsPerPage, $page) {
            $paginator = $this->paginate([], ['images', 'variants.productSpec'], [[self::DEFAULT_SORT_FIELD, self::DEFAULT_SORT_DIRECTION], ['id', 'asc']], $rowCountsPerPage, $page);

            return collect($paginator->items())
                ->pluck('id')
                ->all();
        });

        // 取得存在 Cache 中的產品資料
        $products = $this->cache->getMany($productIds);

        // 取得不存在於 Cache 中的產品編號
        $missingProductIds = array_diff($productIds, array_keys($products));

        // 取得不存在於 Cache 中的產品資料
        $missingProducts = Product::with(['images', 'variants.productSpec'])
            ->whereIn('id', $missingProductIds)
            ->get()
            ->mapWithKeys(fn (Product $product) => [$product->id => ProductDataMapper::fromProduct($product)])
            ->all();

        // 將原先不存在於 Cache 中的產品資料存入 Cache
        $this->cache->putMany($missingProducts);

        // 將原先存在於 Cache 中的產品資料與剛剛從資料庫中取得的產品資料合併
        $products += $missingProducts;

        // 再次將產品資料排序
        $products = collect($products)
            ->sortBy([
                [self::DEFAULT_SORT_FIELD, self::DEFAULT_SORT_DIRECTION],
                ['id', 'asc'],
            ])
            ->values()
            ->all();

        return [
            'products' => $products,
            'total_row_counts' => $totalRowCounts,
        ];
    }
}
