# 訂單金流與物流整合 API

會員訂單本身的契約見[訂單 API](orders.md)。以下回呼皆不要求會員登入；各自使用獨立的限流額度。回呼表中的純文字是應用程式回傳格式，`429` 等中介層回應不遵循供應商格式。

## ECPay 付款回呼

`POST /api/payment-callbacks/ecpay`

### 請求與驗證

接收 ECPay 表單。必要欄位：`MerchantID`、`MerchantTradeNo`、`RtnCode`、`RtnMsg`、`TradeDate`、`TradeNo`、`TradeAmt`、`PaymentType`、`CheckMacValue`。驗證簽章、商店代號及金額；`TradeAmt` 須為數字字串且與原交易金額相符。以 ECPay provider 與 `MerchantTradeNo` 對應交易。

### 回應與限流

| HTTP | 回應 |
|---|---|
| `200` | 純文字 `1\|OK`；已接受通知，不代表付款成功 |
| `400` | 純文字 `0\|...`；欄位、簽章、商店、金額或狀態不符 |
| `404` | 純文字 `0\|Payment transaction not found` |
| `500` | 純文字 `0\|Internal Server Error` |

每交易編號每分鐘 30 次；缺編號以 IP 使用同一層 30 次額度。另有每 IP 每分鐘 300 次。

見[業務規則](../business-rules/order-integration-rules.md#ecpay-付款回呼)與[測試案例](../test-cases/order-integrations.md#ecpay-付款回呼)。

## ECPay 物流回呼

`POST /api/shipment-callbacks/ecpay`

### 請求與驗證

接收 ECPay 表單。必要欄位：`MerchantID`、`MerchantTradeNo`、`AllPayLogisticsID`、`LogisticsType`、`LogisticsSubType`、`GoodsAmount`、`UpdateStatusDate`、`RtnCode`、`RtnMsg`、`CheckMacValue`。驗證物流簽章與商店代號；以 `MerchantTradeNo` 對應訂單編號，再尋找該訂單的 ECPay 物流單。是否更新狀態取決於可選的 `LogisticsStatus` 與目前物流狀態。

### 回應與限流

| HTTP | 回應 |
|---|---|
| `200` | 純文字 `1\|OK`；可能更新貨態，也可能只確認通知 |
| `400` | 純文字 `0\|...`；必要欄位、簽章或商店代號不符 |
| `404` | 純文字 `0\|Order not found` 或 `0\|Shipment not found` |
| `500` | 純文字 `0\|Internal Server Error` |

每 IP 每分鐘 300 次；有交易編號時另限每編號每分鐘 30 次。

見[業務規則](../business-rules/order-integration-rules.md#ecpay-物流回呼)與[測試案例](../test-cases/order-integrations.md#ecpay-物流回呼)。

## 建立門市地圖選擇請求

`POST /api/shipment-store-map-requests`

### 身份與輸入

需要 `auth:sanctum`；SPA 的 Stateful POST 需有效 `X-XSRF-TOKEN`。`store_type` 必填，可為 `UNIMART`、`FAMI`、`HILIFE`；`device` 選填，可為 `0`、`1` 或 `null`，省略或 `null` 時使用 `0`。

### 回應與限流

`201` 的 `data` 含 `id`、`selection_token`、`provider`、`store_type`、`ready: true`、`expires_at`、`checkout_payload`、`request_payload`。前端將 `request_payload` 當作表單欄位，依 `checkout_payload.action` 與 `checkout_payload.method`（`POST`）送往綠界。`ready` 只表示表單已備妥，不表示已選店；保留 `selection_token` 供之後查詢。

未登入 `401`、Stateful CSRF 驗證失敗 `419`、輸入不合法 `422`、建立失敗 `500`。服務層失敗目前回傳 JSON `message`。寫入限流為每會員每分鐘 10 次、每 IP 每小時 50 次，超過回 `429`。

見[業務規則](../business-rules/order-integration-rules.md#建立門市地圖選擇請求)與[測試案例](../test-cases/order-integrations.md#建立門市地圖選擇請求)。

## 查詢門市地圖選擇結果

`GET /api/shipment-store-map-requests/{selectionToken}`

### 身份與回應

需要 `auth:sanctum`，只能讀取本人的請求。路徑參數使用建立時回傳的 `selection_token`，不需 request body。

| HTTP | 回應 |
|---|---|
| `200` | `data` 含 `selection_token`、`store_type`、`selected`、`store`、`expires_at`；已選店時 `store` 含 `code`、`name`、`address`，否則為 `null` |
| `401` | 未登入 |
| `404` | 查無 token 或不屬本人 |
| `410` | 尚未選店且已過期 |
| `500` | 查詢失敗；服務層目前回傳 JSON `message` |

讀取限流為每會員每分鐘 60 次、每 IP 每小時 500 次，與寫入分開計算，超過回 `429`。

見[業務規則](../business-rules/order-integration-rules.md#查詢門市地圖選擇結果)與[測試案例](../test-cases/order-integrations.md#查詢門市地圖選擇結果)。

## ECPay 門市地圖回呼

`POST /api/shipment-store-map-callbacks/ecpay`

### 請求與驗證

必要表單欄位：`MerchantID`、`MerchantTradeNo`、`LogisticsSubType`、`CVSStoreID`、`CVSStoreName`、`CVSAddress`、`ExtraData`。`ExtraData` 為原請求的 `selection_token`。比對商店代號、交易編號與 token 組合、有效期及門市類型；目前此回呼不驗證 `CheckMacValue`，與建立表單時產生簽章是不同的行為。

### 回應與限流

| HTTP | 回應 |
|---|---|
| `302` | 首次保存門市，或有效期內已保存結果而不再寫入；透過 `Location` 導向系統設定的前端結帳頁 |
| `400` | 純文字 `0\|...`；必要欄位、商店代號、有效期或門市類型不符 |
| `404` | 純文字 `0\|Shipment store map request not found` |
| `500` | 純文字 `0\|Internal Server Error`，例如未設定前端導向 URL |

前端導回後以原 token 查詢結果；`302` 不代表本次回傳的門市取代既有結果。若使用者主動改選，建立新請求並以新 token 查詢，不沿用舊 token。每 token 每分鐘 30 次；缺 token 時以 IP 使用同一層 30 次額度。另有每 IP 每分鐘 300 次。

見[業務規則](../business-rules/order-integration-rules.md#ecpay-門市地圖回呼)與[測試案例](../test-cases/order-integrations.md#ecpay-門市地圖回呼)。
