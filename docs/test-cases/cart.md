# 購物車測試案例

API 契約與限制見[購物車 API](../api/cart.md)及[購物車業務規則](../business-rules/cart-rules.md)。

## 五支端點

[CartControllerTest.php](../../tests/Feature/CartControllerTest.php) 包含下列情境；以 mock 測試回應封裝，另以實際快取讀寫驗證結果。

| 端點 | 情境與預期 |
|---|---|
| `GET /api/cart` | 空車與有品項回 `200`，驗證品項結構、總數與會員取值 |
| `POST /api/cart/items` | 缺欄位、規格不存在、格式或數量不合法回 `422`；新增／累加回 `201`，保留會員隔離；寫入失敗回 `503` |
| `PATCH /api/cart/items/{productVariant}` | 輸入不合法回 `422`；更新後讀到新數量；規格或購物車品項不存在回 `404`；失敗回 `503`，避免影響其他會員 |
| `DELETE /api/cart/items/{productVariant}` | 移除後不再出現；刪除唯一品項後為空車；品項不在登入會員的購物車或 ID 超出有效整數範圍回 `404`；失敗回 `503`，避免影響其他會員 |
| `DELETE /api/cart/items` | 清空與重複清空回 `200`，不影響其他會員；寫入失敗回 `503` |
| 共用中介層 | 五支 API 分別驗證未登入的 `401` 及會員分鐘限流的 `429`；規格路由驗證非數字回 `404` |

`test_cart_hourly_limit_is_shared_across_methods_and_isolated_by_ip` 用測試時鐘累計同一 IP 的 500 次讀取；下一次寫入回 `429` 且附 `Retry-After`，另一 IP 的寫入不受影響，原 IP 小時額度到期後恢復。

[CartServiceTest.php](../../tests/Unit/CartServiceTest.php) 驗證商品資訊補齊、預設圖片與儲存結果轉換；[CartStoreTest.php](../../tests/Unit/CartStoreTest.php) 驗證快取寫回、資料順序、有效期參數、空值與失敗記錄。共用 Session／CSRF 架構見[身份驗證](../architecture/authentication.md)。

## SPA Session 與 CSRF

會員先取得 CSRF Cookie 並透過登入 API 建立 Session。後續請求沿用登入後的 Cookie，經過 Sanctum 與 CSRF 中介層，不使用模擬登入。

| 操作 | 預期結果 |
|---|---|
| 在空購物車對 `POST /api/cart/items` 提交合法品項，省略 `X-XSRF-TOKEN` | 回 `419`，購物車仍為空 |
| 使用同一 Session 提交相同品項，但帶錯誤的 `X-XSRF-TOKEN` | 回 `419`，購物車仍為空 |
| 使用同一 Session 及正確的 `X-XSRF-TOKEN` 再次提交相同品項 | 回 `201` 並回傳新增的規格 ID 與數量 |
| 項目加入後，用同一 Session 呼叫 `GET /api/cart`，不帶 `X-XSRF-TOKEN` | 回 `200`，讀到剛加入的品項及正確總數 |

## 已刪除的商品規格

| 前置條件與操作 | 預期結果 |
|---|---|
| 會員加入兩個規格，其中一個被軟刪除；對該規格再次新增、改量、查詢後再移除 | 新增回 `422` 且錯誤欄位為 `product_variant_id`；改量回 `404`。查詢仍列出原數量、`null` 名稱與預設圖片；移除回 `200`，另一個品項及其數量不變 |
| 購物車內的規格被硬刪除；另一位會員嘗試移除，原會員再移除兩次 | 另一位會員回 `404`；原會員第一次成功移除並回傳規格 ID，第二次回 `404` |

## 併發及與結帳交互

| 情境 | 預期結果 | 測試方法 |
|---|---|---|
| 同會員新增暫停於快取讀取後，另一請求新增、改量、刪除或清空 | 後者確實等待同一把鎖；依序得到累加數量、指定數量或空車 | [test_cart_writes_wait_for_the_same_members_cart_snapshot](../../tests/Feature/OrderCreationConcurrencyTest.php) |
| 結帳扣庫存後暫停，同會員再加另一個規格 | 兩邊皆回 `201`；訂單只包含原品項，新品項保留、庫存不因加購物車而扣除 | [test_add_waits_for_checkout_and_survives_its_cart_clear](../../tests/Feature/OrderCreationConcurrencyTest.php) |
| 會員鎖持續被占用 | GET 仍可讀；新增回 `503` 且不改資料；解鎖後可重新新增 | [test_cart_write_times_out_without_mutation_while_reads_remain_available](../../tests/Feature/CartControllerTest.php) |

並行測試用獨立 PHP 行程、共享 file cache 與明確同步點。這不等同於 Redis 多節點與故障、鎖租期耗盡，或瀏覽器 Cookie 政策的驗收。
