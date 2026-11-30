# 購物車 API

所有端點皆須 `auth:sanctum`。SPA 使用登入後的 Session Cookie：`GET /api/cart` 不需 `X-XSRF-TOKEN`；Stateful 寫入須帶有效的 `X-XSRF-TOKEN`。寫入時缺少或提供不正確的 token，回 `419` 且不更動購物車。未通過身分驗證回 `401`。五支端點共用同一限流：每會員每分鐘 60 次、每 IP 每小時 500 次，超過回 `429`。

| HTTP 與路徑 | 輸入 | 成功回應 |
|---|---|---|
| `GET /api/cart` | 無 | `200`，`data.items` 及 `data.total_quantity`；空購物車回 `[]` 與 `0` |
| `POST /api/cart/items` | `product_variant_id`：存在且未軟刪除的整數規格 ID；`quantity`：整數且至少 1 | `201`，`message` 與 `data`；`data.quantity` 是本次加入量，不是累計量 |
| `PATCH /api/cart/items/{productVariant}` | `quantity`：整數且至少 1 | `200`，`message` 與 `data`；數量替換為指定值，不是增量 |
| `DELETE /api/cart/items/{productVariant}` | 無 | `200`，`message` 與 `data.product_variant_id` |
| `DELETE /api/cart/items` | 無 | `200`，僅 `message`；已空也成功 |

查詢品項包含 `product_variant_id`、`quantity`、`product_name`、`product_image_path`。已軟刪除或不存在的規格仍會列在購物車中，名稱為 `null` 並使用預設圖片。新增與修改數量回應的 `data` 包含規格 ID 與數量。

輸入驗證失敗回 `422`（包含 `message` 與 `errors`）。修改或刪除時，規格 ID 不符合路由數字格式或品項不在自己的購物車，均回 `404`。修改時，規格不存在或已軟刪除也回 `404`。單項刪除只依登入會員的購物車判斷，因此仍能移除已軟刪除或不存在的規格；超出有效整數 ID 範圍回 `404`。

寫入失敗或等待會員鎖逾時回 `503` 及對應操作的失敗訊息；新增、修改及刪除品項的服務錯誤另含 `data: []`，清空失敗只含 `message`。

寫入依會員與結帳協調；查詢不等待寫入鎖，也不保證稍後結帳的價格或庫存。詳見[購物車業務規則](../business-rules/cart-rules.md)、[測試案例](../test-cases/cart.md)與[建立訂單](orders.md#建立訂單)。
