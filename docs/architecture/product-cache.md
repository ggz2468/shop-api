# 商品查詢快取

商品列表與詳情共用可從資料庫重建的快取，由 [ProductCache](../../app/Cache/ProductCache.php) 管理。快取後端須支援 Laravel 的 cache tags。

| 資料 | 標籤 | 鍵 | 有效期 |
|---|---|---|---|
| 熱門列表的當頁商品 ID | `products_index` | `product_ids:page:{page}:row_counts_per_page:{rowCountsPerPage}` | 1 小時 |
| 列表與詳情共用的單筆商品資料 | `products` | `product:{productId}` | 1 小時 |

- 列表由 [ProductRepository](../../app/Repositories/ProductRepository.php) 查詢商品總數與分頁索引，批次讀取商品快取，未命中時從資料庫補查。排序仍為瀏覽數降冪、同瀏覽數時依商品 ID 升冪。
- 詳情由 [ProductService](../../app/Services/ProductService.php) 累計 Redis 瀏覽數，不因命中快取而略過計數。列表與詳情在回填前共用 [ProductDataMapper](../../app/Mappers/ProductDataMapper.php)，將商品模型與關聯映射為內部陣列。HTTP 回應格式仍由 [ProductResource](../../app/Http/Resources/ProductResource.php) 負責。
- [瀏覽數同步命令](../../app/Console/Commands/SyncProductViewCounts.php) 在資料庫交易成功後，使列表索引與單筆商品資料失效，再清除 Redis 中的瀏覽數累計。累計值不是商品查詢快取的一部分。
- 快取中的價格及庫存僅供瀏覽使用；[結帳](../business-rules/order-rules.md#建立訂單)仍以資料庫資料為準。
