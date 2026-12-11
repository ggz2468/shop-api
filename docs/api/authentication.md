# 會員與身份驗證 API

## 共用身份驗證與限流

- SPA 使用 Session Cookie；先呼叫 `GET /sanctum/csrf-cookie`。被 Sanctum 判定為 Stateful 的 POST 請求須帶有效的 `X-XSRF-TOKEN`，即使端點不要求登入；缺少或不正確時回 `419`。GET 不需要此 header。見[身份驗證架構](../architecture/authentication.md)。
- 除查詢目前會員外，以下端點的成功回應只包含 `message`，不包裝 `data`。欄位驗證失敗回 `422`，含 `message` 與按欄位索引的 `errors`；業務錯誤另依各端點說明。
- 限流設在路由，可在欄位驗證或業務處理前拒絕請求；超限回 `429` 並附 `Retry-After`。

| 端點 | 限流額度 |
|---|---|
| 登入 | 每識別值每分鐘 5 次、每 IP 每小時 30 次 |
| 註冊 | 每識別值每分鐘 5 次、每 IP 每小時 20 次 |
| 忘記密碼 | 每 Email 冷卻 1 分鐘且每 15 分鐘 5 次、每 IP 每小時 30 次 |
| 重設密碼 | 每 IP 每分鐘 5 次、每 Email 每 15 分鐘 10 次、每 token 每小時 20 次 |
| 查詢目前會員／登出 | 共用每會員每分鐘 60 次、每 IP 每小時 500 次 |
| 發送 Email 驗證連結 | 每會員或匿名 IP 冷卻 1 分鐘、每 15 分鐘 5 次、每天 20 次；另有每 IP 每小時 30 次 |
| 驗證 Email | 每 IP 每分鐘 10 次、每會員或匿名 IP 每 15 分鐘 30 次 |
| 發送簡訊驗證碼（保留路由） | 每手機冷卻 1 分鐘、每 15 分鐘 3 次、每天 10 次；另有每 IP 每小時 20 次 |
| 驗證手機（保留路由） | 每手機每 10 分鐘 5 次、每 IP 每小時 30 次 |

登入與註冊以請求的 Email 為識別值，未提供時依序使用手機欄位、IP；這不代表支援手機登入。忘記密碼缺少 Email 時使用 IP；重設密碼使用轉小寫並去除首尾空白的 Email，空值使用 IP。手機限流優先使用已解析會員的手機，再使用請求的 `phone` 或 IP。實際規則見 [AppServiceProvider](../../app/Providers/AppServiceProvider.php)。

## 會員註冊

```http
POST /api/auth/register
```

### 身份驗證與參數

不需登入；JSON body：

| 欄位 | 必要性 | 格式與限制 |
|---|---|---|
| `national_id_number` | 必填 | 10 碼字串；大寫英文字母、`1` 或 `2`、再接 8 位數字 |
| `email` | 必填 | 有效 Email 字串，最多 100 字元 |
| `phone` | 必填 | `09` 開頭的 10 位數字字串 |
| `password` | 必填 | 8 至 255 字元，至少含大寫字母、小寫字母及數字 |

### 回應

| HTTP status | 情境 |
|---|---|
| `201` | 會員已建立；通知發送流程回報失敗時仍為 `201`，訊息會提示稍後重試 |
| `422` | 欄位不合法或欄位已被未刪除會員使用 |
| `409` | 驗證後寫入時遇到資料庫唯一鍵衝突 |
| `500` | 未預期的註冊寫入錯誤 |

### 副作用

儲存雜湊密碼並嘗試派送 Email 驗證通知。不自動登入，不發簡訊。

## 會員登入

```http
POST /api/auth/login
```

### 身份驗證與參數

不需登入；JSON body 必須提供有效的 `email` 與非空 `password` 字串。

### 回應

| HTTP status | 情境 |
|---|---|
| `200` | `{"message":"登入成功"}` |
| `401` | `{"message":"登入失敗"}` |
| `422` | 參數不合法 |

### 副作用

成功後以 `web` guard 建立登入狀態並重建 Session ID，不回傳 Bearer Token。

## 查詢目前會員

```http
GET /api/auth/user
```

### 身份驗證與參數

需要 `auth:sanctum`；只取得目前登入會員，不需路徑參數、query string 或 request body。

### 回應

`200` 直接回傳會員物件，不含 `data` 或 `message` 外層。欄位為 `first_name`、`last_name`（字串或 `null`）、`gender`（整數或 `null`）、`created_at`、`updated_at`（日期時間字串或 `null`）。不回傳會員 ID、聯絡資訊、驗證時間、身分證字號、生日、住址、密碼與內部欄位。未登入回 `401`。

## 會員登出

```http
POST /api/auth/logout
```

### 身份驗證與參數

需要 `auth:sanctum` 及 SPA 的 CSRF 資料；不需 request body。

### 回應

成功回 `200` 與 `{"message":"登出成功"}`；未登入回 `401`。

### 副作用

使目前 Session 失效並重新產生 CSRF Token；不代表登出所有裝置。

## 忘記密碼

```http
POST /api/auth/password/forgot
```

### 身份驗證與參數

不需登入；JSON body 必須提供有效的 `email`。

### 回應

| HTTP status | 情境 |
|---|---|
| `200` | `{"message":"重設密碼連結已發送（如果該電子郵件存在）。"}`；不代表帳號存在或郵件已送達 |
| `422` | 參數不合法 |
| `500` | 已找到會員，但建立連結或派送通知失敗 |

### 副作用

若找到會員，建立 10 分鐘有效的重設連結並派送郵件通知；循序重送會撤銷舊連結。

## 重設密碼

```http
POST /api/auth/password/reset
```

### 身份驗證與參數

不需登入；JSON body：

| 欄位 | 必要性 | 格式與限制 |
|---|---|---|
| `token` | 必填 | 通知連結中的非空字串 |
| `email` | 必填 | 合法 Email 字串，須對應 token 的會員 |
| `password` | 必填 | 與註冊相同的密碼格式 |
| `password_confirmation` | 必填 | 須等同新密碼 |

### 回應

| HTTP status | 情境 |
|---|---|
| `200` | `{"message":"密碼已成功重設。"}` |
| `400` | token 無效、已過期或已消耗，或找不到對應會員／Email 不符 |
| `422` | 欄位不合法或新密碼確認不符 |
| `500` | 更新密碼失敗 |

### 副作用

更新雜湊密碼，不自動登入。服務在比對會員與寫入之前取出並移除 token，不能假設失敗後可重用同一連結。

## 發送 Email 驗證連結

```http
POST /api/verifications/email/send
```

### 身份驗證與參數

不需登入；JSON body 的 `email` 必填，須為有效 Email 字串，最多 255 字元。

### 回應

| HTTP status | 情境 |
|---|---|
| `200` | `{"message":"電子郵件驗證連結發送成功。"}`；不代表帳號存在或郵件已送達 |
| `422` | 參數不合法 |
| `500` | 已找到會員，但建立連結或派送通知失敗 |

### 副作用

若找到會員，建立 10 分鐘有效的連結並派送郵件通知；循序重送會撤銷舊連結。發送本身不更新驗證時間。

## 驗證 Email

```http
POST /api/verifications/email/verify
```

### 身份驗證與參數

不需登入；JSON body 的 `token` 必填，須為連結中的 43 字元 Base64URL 字串（只允許英數字、`-`、`_`）。

### 回應

| HTTP status | 情境 |
|---|---|
| `200` | 驗證成功，或有效 token 對應的會員已完成驗證 |
| `422` | token 格式不合法，或連結無效、過期、已消耗 |
| `500` | 找不到 token 對應會員，或更新驗證時間失敗 |

### 副作用

取出並移除 token。首次成功時更新 `email_verified_at`；已驗證時不重寫時間。不建立登入狀態。

## 手機驗證（保留路由）

```http
POST /api/verifications/phone/send
POST /api/verifications/phone/verify
```

兩支端點皆不要求登入，仍套用共用 CSRF 條件及各自限流。進入 Controller 後直接回 `501` 與「流程待實作」訊息，不驗證 payload、不派送簡訊，也不更新手機驗證狀態。

見[會員業務規則](../business-rules/member-rules.md)及[會員測試案例](../test-cases/authentication.md)。
