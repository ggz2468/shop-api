# 購物車 API

## 共用身份驗證與限流

- 五支端點皆使用 `auth:sanctum`，僅操作登入會員的購物車，不接受 client 指定會員。未通過身份驗證回 `401`；不符合路由格式的請求可能先回 `404`。
- SPA 使用登入後的 Session Cookie。GET 不需要 `X-XSRF-TOKEN`；Stateful POST、PATCH、DELETE 須帶有效的 `X-XSRF-TOKEN`，缺少或不正確時回 `419`，不改動購物車。見[身份驗證架構](../architecture/authentication.md)。
- 五支端點共用 `throttle:cart`：每會員每分鐘 60 次、每 IP 每小時 500 次。讀寫不分配額；更換 IP 不重置會員分鐘額度，同 IP 的請求共用小時額度。超限回 `429` 並帶 `Retry-After`。
- `422` 驗證回應包含 `message` 與 `errors`，欄位錯誤以欄位名稱為鍵。路由或模型綁定的 `404` 不使用購物車服務的 `data: []` 封裝。

## 查詢購物車

```http
GET /api/cart
```

### 身份驗證與參數

需登入；不需路徑參數、query string、request body 或 XSRF header。不分頁。

### 回應

| HTTP status | 情境 |
|---|---|
| `200` | 取得登入會員的購物車，包括空車 |
| `401` | 未通過身份驗證 |
| `429` | 超過購物車共用限流 |
| `500` | 未處理的讀取或商品資料查詢例外；不是空購物車回應 |

`200` 僅包含 `data`，空車為 `{"data":{"items":[],"total_quantity":0}}`。

| 欄位 | 型別與說明 |
|---|---|
| `data.items` | 品項陣列 |
| `data.items[].product_variant_id` | 整數，商品規格 ID |
| `data.items[].quantity` | 整數，此品項在購物車中的數量 |
| `data.items[].product_name` | 字串或 `null`，目前商品名稱 |
| `data.items[].product_image_path` | 字串，第一張商品圖的 URL；取不到時使用 `/images/products/default.svg` |
| `data.total_quantity` | 整數，所有品項的數量加總，不是品項筆數 |

### 副作用

不修改購物車或延長有效期，也不等待寫入鎖。規格已刪除仍保留品項與數量，以 `null` 名稱及預設圖片顯示；不回傳結帳價格，也不保留庫存。

見[查詢業務規則](../business-rules/cart-rules.md#查詢購物車)與[查詢測試案例](../test-cases/cart.md#查詢購物車)。

## 加入購物車

```http
POST /api/cart/items
```

### 身份驗證與參數

需登入；SPA 寫入適用共用 CSRF 規則。JSON body：

| 欄位 | 必要性 | 格式與限制 |
|---|---|---|
| `product_variant_id` | 必填 | 整數，規格須存在且未軟刪除 |
| `quantity` | 必填 | 整數，至少 1 |

### 回應

| HTTP status | 情境 |
|---|---|
| `201` | 新增品項或累加同規格數量 |
| `401` / `419` / `429` | 共用身份驗證、CSRF 或限流拒絕 |
| `422` | 欄位不合法，或規格不存在／已軟刪除 |
| `503` | 寫入失敗或等待會員鎖逾時；`data` 為 `[]` |

```json
{"message":"產品已加入購物車。","data":{"product_variant_id":12,"quantity":2}}
```

`data.quantity` 是**這次加入的量**。若原有 3 件、這次加入 2 件，回應仍為 2，查詢購物車才會看到累計 5 件。成功後刷新購物車七天有效期，不扣庫存；重送同一請求可能再次累加。

見[加入業務規則](../business-rules/cart-rules.md#加入購物車)與[加入測試案例](../test-cases/cart.md#加入購物車)。

## 修改品項數量

```http
PATCH /api/cart/items/{productVariant}
```

### 身份驗證與參數

需登入；SPA 寫入適用共用 CSRF 規則。`productVariant` 為數字路徑參數，對應存在且未軟刪除的規格。JSON body 必填 `quantity`，為至少 1 的整數；不能用 `0` 代替刪除。

### 回應

| HTTP status | 情境 |
|---|---|
| `200` | 本人購物車中的指定品項已更新 |
| `401` / `419` / `429` | 共用身份驗證、CSRF 或限流拒絕 |
| `404` | 路徑不合法、規格不存在／已軟刪除，或品項不在本人購物車 |
| `422` | 數量未填或不合法 |
| `503` | 寫入失敗或等待會員鎖逾時；`data` 為 `[]` |

```json
{"message":"購物車產品數量已更新。","data":{"product_variant_id":12,"quantity":5}}
```

找不到購物車品項的服務回應為 `{"message":"會員購物車中找不到指定產品。","data":[]}`。成功時用指定數量**取代**原數量，不累加、不補建品項，並刷新七天有效期。

見[改量業務規則](../business-rules/cart-rules.md#修改品項數量)與[改量測試案例](../test-cases/cart.md#修改品項數量)。

## 移除單一品項

```http
DELETE /api/cart/items/{productVariant}
```

### 身份驗證與參數

需登入；SPA 寫入適用共用 CSRF 規則。不需要 request body。`productVariant` 為數字路徑參數，須在系統可接受的正整數 ID 範圍；不要求商品規格仍存在，只檢查本人購物車。

### 回應

| HTTP status | 情境 |
|---|---|
| `200` | 指定品項已移除，即使規格已軟刪除或不存在 |
| `401` / `419` / `429` | 共用身份驗證、CSRF 或限流拒絕 |
| `404` | 路徑不合法、ID 超出有效範圍，或本人購物車沒有該品項 |
| `503` | 寫入失敗或等待會員鎖逾時；`data` 為 `[]` |

```json
{"message":"購物車產品已刪除。","data":{"product_variant_id":12}}
```

找不到購物車品項的服務回應同修改數量。成功時移除該品項的全部數量、保留其他品項並刷新七天有效期。移除最後一項後，查詢會回空購物車；未重新加入就再刪同一品項時回 `404`。

見[移除業務規則](../business-rules/cart-rules.md#移除單一品項)與[移除測試案例](../test-cases/cart.md#移除單一品項)。

## 清空購物車

```http
DELETE /api/cart/items
```

### 身份驗證與參數

需登入；SPA 寫入適用共用 CSRF 規則。不需要規格 ID、query string 或 request body。

### 回應

| HTTP status | 情境 |
|---|---|
| `200` | 本人購物車已清空；原本已空也成功 |
| `401` / `419` / `429` | 共用身份驗證、CSRF 或限流拒絕 |
| `503` | 清空失敗或等待會員鎖逾時 |

```json
{"message":"購物車已清空。"}
```

成功與 `503` 皆只有 `message`，不含 `data`。成功時移除本人購物車快取，不刷新有效期，也不影響其他會員。

見[清空業務規則](../business-rules/cart-rules.md#清空購物車)與[清空測試案例](../test-cases/cart.md#清空購物車)。

四種寫入都與[建立訂單](orders.md#建立訂單)共用會員鎖；相關保障與限制見[並行與故障範圍](../business-rules/cart-rules.md#並行與故障範圍)。
