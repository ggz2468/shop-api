# 商品查詢測試案例

見[商品 API 規格](../api/products.md)及[商品查詢業務規則](../business-rules/product-rules.md)。除另行註明，案例位於 [ProductControllerTest.php](../../tests/Feature/ProductControllerTest.php)。

## 熱門商品列表

**API Endpoint：** `GET /api/products`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 未帶分頁參數，或只帶其中一個 | 省略的參數使用每頁 10 筆或第 1 頁；回傳資源集合與分頁資訊 | `test_index_uses_default_parameters_and_returns_resource_collection`、`test_index_uses_default_page_when_only_row_count_is_provided`、`test_index_uses_default_row_count_when_only_page_is_provided` |
| 指定合法分頁，含每頁 1 與 30 筆的邊界 | 使用指定的頁碼／每頁筆數，回傳對應 `meta` | `test_index_passes_custom_parameters_to_service_and_returns_pagination_meta`、`test_index_accepts_minimum_row_count_boundary`、`test_index_accepts_maximum_row_count_boundary` |
| 每頁 31 筆或非數字，且頁碼為 0 | `422`，列出兩個欄位的錯誤；驗證失敗不呼叫 Service | `test_index_returns_422_when_validation_fails`、`test_index_does_not_call_service_when_validation_fails` |
| 無既有分頁快取時，匿名查詢三件有效商品（兩件同瀏覽數）及一件已軟刪除商品，每頁兩筆，查第 1 至 3 頁 | 依瀏覽數降冪、同分按 ID 升冪；排除已刪除商品。第三頁回 `200`，`data` 為 `[]`，`meta.from`／`meta.to` 皆為 `null`，仍保留 `meta.total` 為 3、`meta.last_page` 為 2 | `test_index_orders_and_paginates_visible_products_from_the_database` |
| 商品含規格及規格項目 | 回傳完整商品欄位與巢狀規格資料 | `test_index_returns_full_product_resource_fields` |
| 列表 Service 拋出未處理的例外，且關閉 debug | `500`，僅回傳 `{"message":"Server Error"}`，不偽裝成空列表 | `test_index_returns_500_when_service_throws_unexpected_exception` |

排序與分頁案例使用真實資料庫、Service、Repository 與支援 tags 的 array cache；參數轉交與回應封裝案例可用 mock 隔離 Service。

## 商品詳情

**API Endpoint：** `GET /api/products/{product}`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 商品存在且有規格 | `200`，`data` 為單筆商品，包含完整規格欄位 | `test_show_returns_product_resource_when_product_exists`、`test_show_returns_full_product_resource_fields` |
| 商品不存在，或 ID 為非數字、負數、小數 | `404`，不呼叫商品詳情服務 | `test_show_returns_404_when_product_not_found`、`test_product_routes_reject_non_numeric_identifiers` |
| 匿名查詢無圖且只有一筆未軟刪除規格的商品；快取回填後改商品名稱，再查一次 | 僅回有效規格、庫存與預設圖；第二次回相同快取內容。兩次都發出瀏覽數累計指令，資料庫瀏覽數不立即更新 | `test_show_returns_visible_variants_and_counts_each_view_even_on_cache_hit` |
| 上述已回填快取的商品被軟刪除 | 詳情回 `404`，不再發出瀏覽數累計指令 | 同上 |
| 詳情 Service 拋出未處理的例外 | `500` | `test_show_returns_500_when_service_throws_unexpected_exception` |

詳情整合案例走真實模型綁定與商品快取，僅模擬 Redis 瀏覽數指令。

## 共用 RateLimiter

下列案例使用實際限流 middleware 與測試時鐘，商品查詢 Service 使用 mock。會員案例以 `web` guard 設定已驗證會員，不測試 Session 登入流程。

| 情境 | 預期結果 | 測試方法 |
|---|---|---|
| 同一匿名來源在一分鐘內交替查列表與詳情 | 合計前 120 次 `200`；第 121 次 `429`、附 `Retry-After`；分鐘額度到期後恢復 | `test_product_reads_share_the_minute_limit_and_recover_after_expiry` |
| 同一會員從某 IP 用完分鐘額度後換 IP；另一會員從原 IP 查詢 | 原會員第 121 次仍回 `429`、附 `Retry-After`；另一會員在原 IP 查詢回 `200` | `test_product_reads_share_the_minute_limit_by_member_across_ips` |
| 同 IP 跨分鐘交替查列表與詳情，避免先超過分鐘額度 | 合計第 1,001 次 `429`、附 `Retry-After`；換 IP 不受影響，原 IP 小時額度到期後恢復 | `test_product_reads_share_the_hour_limit_and_isolate_it_by_ip` |

## 快取相關覆蓋與邊界

- [ProductRepositoryTest.php](../../tests/Unit/ProductRepositoryTest.php) 涵蓋列表索引、商品資料命中／未命中與瀏覽數同步後失效；[ProductServiceTest.php](../../tests/Unit/ProductServiceTest.php) 涵蓋詳情快取命中、回填與預設圖。
- 結帳扣庫存及取消回補後的商品快取失效見[訂單測試案例](orders.md#建立訂單)。本批測試不取代真實 Redis 的 TTL、tags 或故障驗收，也不驗證瀏覽數同步期間的併發計數。
