# 商品查詢 API

## 共用身份驗證與限流

- 兩支查詢 API 皆可匿名使用，無須登入、Bearer Token 或 `X-XSRF-TOKEN`。
- 列表與詳情共用 `throttle:products` 的讀取額度：每分鐘 120 次（依已解析的會員 ID，未解析到會員時依 IP），以及每 IP 每小時 1,000 次。會員更換 IP 不重置分鐘額度；同 IP 的不同會員各有分鐘額度，仍共用 IP 小時額度。超限回 `429` 並附 `Retry-After`。

本文件不涵蓋尚未實作的商品新增、更新及刪除。

## 熱門商品列表

```http
GET /api/products
```

### 身份驗證與參數

無須登入，不需路徑參數或 request body。

| Query parameter | 必要性 | 格式與限制 |
|---|---|---|
| `row_counts_per_page` | 選填 | 整數，1 至 30；省略或為空值時預設 10 |
| `page` | 選填 | 整數，至少 1；省略或為空值時預設 1 |

### 回應

| HTTP status | 情境 |
|---|---|
| `200` | 查詢成功，包括沒有商品或頁碼超出末頁 |
| `422` | 分頁參數不合法；包含 `message` 與 `errors` |
| `429` | 超出共用讀取額度 |
| `500` | 未處理的查詢或快取例外；關閉 debug 時回 `{"message":"Server Error"}` |

回應含 `data`、`links` 與 `meta`，不另加 `message`。`data` 為[商品資料](#共用商品欄位)陣列。`links` 包含 `first`、`last`、`prev`、`next`；`meta` 包含 `current_page`、`from`、`last_page`、`links`、`path`、`per_page`、`to`、`total`。

當該頁沒有可回傳的資料時，`data` 為 `[]`，`from`／`to` 為 `null`。`meta.total` 即時查詢資料庫，但列表可能仍使用舊的分頁索引與商品資料；即使頁碼大於 `meta.last_page`，也不保證 `data` 為空。客戶端自行組切頁請求時應沿用 `row_counts_per_page`，因為目前產生的分頁連結未附加此參數。

### 副作用

列表可回填快取，不累計商品瀏覽次數，也不保留庫存。

見[列表業務規則](../business-rules/product-rules.md#熱門商品列表)與[列表測試案例](../test-cases/products.md#熱門商品列表)。

## 商品詳情

```http
GET /api/products/{product}
```

### 身份驗證與參數

無須登入。`product` 為數字格式的商品 ID；不需 query string 或 request body。

### 回應

| HTTP status | 情境 |
|---|---|
| `200` | 查詢成功，`data` 為單筆商品物件，不含分頁資訊 |
| `404` | 路徑 ID 格式不合法、商品不存在或已軟刪除 |
| `429` | 超出共用讀取額度 |
| `500` | 未處理的查詢、快取或瀏覽數累計例外 |

回應使用下方的[共用商品欄位](#共用商品欄位)。回應的 `view_counts` 不代表 Redis 中的即時計數。

### 副作用

有效商品的詳情請求即使命中快取仍會累計瀏覽數，但不直接更新資料庫的瀏覽數。

見[詳情業務規則](../business-rules/product-rules.md#商品詳情)與[詳情測試案例](../test-cases/products.md#商品詳情)。

## 共用商品欄位

| 欄位 | 型別與說明 |
|---|---|
| `id` | 整數；商品 ID |
| `name`、`description` | 字串；商品名稱、描述 |
| `view_counts` | 整數；商品資料所帶的已同步瀏覽數，可能來自快取 |
| `image_path` | 字串；首張商品圖的 URL，無圖片時為 `/images/products/default.svg` |
| `variants` | 規格陣列，沒有可讀取的規格時為 `[]` |
| `variants[].id`、`variants[].product_spec_id` | 整數；規格 ID、規格項目 ID |
| `variants[].sku` | 字串；商品規格的 SKU |
| `variants[].price`、`variants[].stock_quantity` | 整數；展示用價格、庫存數量 |
| `variants[].spec.color`、`variants[].spec.size` | 顏色字串與尺寸整數 |

資料新鮮度及失效時機見[商品查詢快取](../architecture/product-cache.md)。
