# 購物車測試案例

API 契約與限制見[購物車 API](../api/cart.md)及[購物車業務規則](../business-rules/cart-rules.md)。

除另有註明外，下列方法位於 [CartControllerTest.php](../../tests/Feature/CartControllerTest.php)。回應封裝與失敗映射可用 mock 隔離；持久化、會員隔離及已刪除規格的流程以實際購物車快取讀寫驗證。

## 查詢購物車

**API Endpoint：** `GET /api/cart`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 未登入查詢 | `401` | `test_guest_cannot_access_cart` |
| 已登入、無品項 | `200`，`data.items` 為 `[]`、`data.total_quantity` 為 0 | `test_show_returns_empty_cart_for_authenticated_member` |
| 已登入且有品項 | 使用登入會員 ID 取值；`200` 並回各品項的規格 ID、數量、商品名稱、圖片路徑；總數為數量加總 | `test_show_uses_authenticated_member_id_to_fetch_cart_items`、`test_show_returns_expected_cart_item_structure`、`test_show_calculates_total_quantity_from_cart_items` |
| 購物車中某規格已軟刪除 | 仍回原規格 ID、數量、`null` 名稱與預設圖；總數納入該品項 | `test_soft_deleted_variant_cannot_be_added_or_updated_but_can_be_removed` |
| 有效 Session 但不帶 XSRF header | `200` 且讀到先前成功加入的品項 | 見[SPA Session 與 CSRF](#spa-session-與-csrf) |

## 加入購物車

**API Endpoint：** `POST /api/cart/items`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 未登入提交 | `401` | `test_guest_cannot_add_product_to_cart` |
| 缺必填欄位、規格不存在或 ID 不是整數 | `422`，回傳對應欄位錯誤，不呼叫寫入服務 | `test_store_returns_422_when_required_payload_is_missing`、`test_store_returns_422_when_product_does_not_exist`、`test_store_returns_422_when_product_id_is_not_integer` |
| `quantity` 為 `0`、`-1` 或非數字字串 | `422`，包含 `quantity` 錯誤，不呼叫寫入服務 | `test_store_returns_422_when_quantity_is_invalid` |
| 首次加入合法規格 | `201`，回傳規格 ID 與本次數量；後續查詢讀得品項，其他會員不受影響 | `test_store_persists_product_to_cart_for_authenticated_member`、`test_store_keeps_cart_items_isolated_between_members` |
| 同規格依序加入 1 件與 2 件 | 兩次皆回 `201`；查詢顯示該規格數量為 3、總數為 3 | `test_store_increments_quantity_when_product_already_exists_in_cart` |
| 原有品項的規格被軟刪除後再次加入 | `422`，包含 `product_variant_id` 錯誤，原數量不變 | `test_soft_deleted_variant_cannot_be_added_or_updated_but_can_be_removed` |
| 寫入服務失敗或等待會員鎖逾時 | `503`，回操作別 `message` 與 `data: []`；鎖逾時案例不寫入，解鎖後可重試 | `test_store_returns_503_when_cart_service_cannot_store_item`、`test_cart_write_times_out_without_mutation_while_reads_remain_available` |

## 修改品項數量

**API Endpoint：** `PATCH /api/cart/items/{productVariant}`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 未登入改量 | `401` | `test_guest_cannot_update_cart_item_quantity` |
| 非數字路徑或規格不存在 | `404`，不呼叫改量服務 | `test_cart_item_routes_reject_non_numeric_identifiers`、`test_update_returns_404_when_product_does_not_exist` |
| 數量未填或不合法 | `422`，包含 `quantity` 錯誤 | `test_update_returns_422_when_required_payload_is_missing`、`test_update_returns_422_when_quantity_is_invalid` |
| 規格存在但不在本人購物車 | `404`，`data: []`，不新增該品項 | `test_update_returns_404_when_existing_product_is_not_in_member_cart`、`test_update_returns_404_when_product_is_not_in_cart` |
| 本人已有品項，但規格已軟刪除 | `404`，查詢仍讀到原數量 | `test_soft_deleted_variant_cannot_be_added_or_updated_but_can_be_removed` |
| 以合法數量更新本人品項 | `200`，回規格 ID 與更新後數量；後續查詢讀到指定值，不影響他人 | `test_update_persists_cart_item_quantity_for_authenticated_member`、`test_update_keeps_cart_items_isolated_between_members` |
| 改量服務失敗 | `503`，回操作別 `message` 與 `data: []` | `test_update_returns_503_when_cart_service_cannot_update_item` |

## 移除單一品項

**API Endpoint：** `DELETE /api/cart/items/{productVariant}`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 未登入移除 | `401` | `test_guest_cannot_delete_cart_item` |
| 非數字路徑或 ID 超出有效整數範圍 | `404` | `test_cart_item_routes_reject_non_numeric_identifiers`、`test_destroy_uses_cart_membership_when_variant_no_longer_exists` |
| 刪除本人已有品項 | `200`，回傳已移除的規格 ID；查詢不再出現該品項，其他項目與其他會員不受影響 | `test_destroy_persists_removed_cart_item_for_authenticated_member`、`test_destroy_keeps_cart_items_isolated_between_members` |
| 刪除唯一品項 | `200`，後續查詢為空車且總數為 0 | `test_destroy_returns_empty_cart_after_removing_only_cart_item` |
| 規格存在但本人購物車沒有該品項 | `404`，`data: []` | `test_destroy_returns_404_when_existing_product_is_not_in_member_cart`、`test_destroy_returns_404_when_product_is_not_in_cart` |
| 本人購物車有已軟刪除或硬刪除的規格 | 本人仍可單獨移除；硬刪除案例中，未持有該品項的其他會員及本人移除後再送皆為 `404` | `test_soft_deleted_variant_cannot_be_added_or_updated_but_can_be_removed`、`test_destroy_uses_cart_membership_when_variant_no_longer_exists` |
| 移除服務失敗 | `503`，回操作別 `message` 與 `data: []` | `test_destroy_returns_503_when_cart_service_cannot_destroy_item` |

## 清空購物車

**API Endpoint：** `DELETE /api/cart/items`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 未登入清空 | `401` | `test_guest_cannot_clear_cart_items` |
| 購物車已有品項 | `200`，只回 `message`；後續查詢為空車且總數為 0；其他會員原有品項不變 | `test_clear_persists_empty_cart_for_authenticated_member`、`test_clear_keeps_cart_items_isolated_between_members` |
| 空購物車再次清空 | `200`，仍只回成功訊息 | `test_clear_returns_ok_when_cart_is_already_empty` |
| 清空服務失敗 | `503`，只回操作別 `message`，不含 `data` | `test_clear_returns_503_when_cart_service_cannot_clear_items` |

## 共用 RateLimiter

| 情境 | 預期結果 | 測試方法 |
|---|---|---|
| 同會員對任一端點在一分鐘內連續請求 | 各端點前 60 次走到服務；第 61 次回 `429` | `test_show_is_rate_limited_for_authenticated_member`、`test_store_is_rate_limited_for_authenticated_member`、`test_update_is_rate_limited_for_authenticated_member`、`test_destroy_is_rate_limited_for_authenticated_member`、`test_clear_is_rate_limited_for_authenticated_member` |
| 同 IP 用測試時鐘分批做滿 500 次讀取 | 下一次寫入回 `429` 且附 `Retry-After`；另一 IP 的寫入不受影響，原 IP 小時額度到期後恢復 | `test_cart_hourly_limit_is_shared_across_methods_and_isolated_by_ip` |

## SPA Session 與 CSRF

`test_cart_session_can_read_without_csrf_but_requires_valid_csrf_to_add_items` 先取得 CSRF Cookie 並透過登入 API 建立 Session。後續請求沿用登入後的 Cookie，經過 Sanctum 與 CSRF 中介層，不使用模擬登入。此案例直接驗證 GET 與 POST；PATCH 與兩支 DELETE 採用相同的中介層契約，但未在這個案例逐一重送。共用流程見[身份驗證架構](../architecture/authentication.md)。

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
| 結帳時購物車仍包含找不到的商品規格 | `409`，不建立訂單、不派送 `OrderCreated`；對照 [OrderControllerTest.php](../../tests/Feature/OrderControllerTest.php) 的 `test_store_real_checkout_returns_409_when_cart_contains_missing_product_variant`（以不存在的規格 ID 建立前置資料） |

## 併發及與結帳交互

| 情境 | 預期結果 | 測試方法 |
|---|---|---|
| 同會員新增暫停於快取讀取後，另一請求新增、改量、刪除或清空 | 後者確實等待同一把鎖；依序得到累加數量、指定數量或空車 | [test_cart_writes_wait_for_the_same_members_cart_snapshot](../../tests/Feature/OrderCreationConcurrencyTest.php) |
| 結帳扣庫存後暫停，同會員再加另一個規格 | 兩邊皆回 `201`；訂單只包含原品項，新品項保留、庫存不因加購物車而扣除 | [test_add_waits_for_checkout_and_survives_its_cart_clear](../../tests/Feature/OrderCreationConcurrencyTest.php) |
| 會員鎖持續被占用 | GET 仍可讀；新增回 `503` 且不改資料；解鎖後可重新新增 | [test_cart_write_times_out_without_mutation_while_reads_remain_available](../../tests/Feature/CartControllerTest.php) |

並行測試用獨立 PHP 行程、共享 file cache 與明確同步點，驗證購物車寫入與結帳透過 [MemberCartLock](../../app/Support/MemberCartLock.php) 競爭同一把會員鎖。這不等同於 Redis 多節點與故障、鎖租期耗盡，或瀏覽器 Cookie 政策的驗收。

## 局部測試與驗證範圍

- [CartServiceTest.php](../../tests/Unit/CartServiceTest.php) 驗證商品資訊補齊、預設圖片與儲存結果轉換。
- [CartStoreTest.php](../../tests/Unit/CartStoreTest.php) 驗證快取寫回、資料順序、七天有效期參數、空值與失敗記錄；不驗證部署環境中 Redis 實際到期或續期。
