# 會員與身份驗證業務規則

## 會員註冊

**API Endpoint：** `POST /api/auth/register`

### 1. 註冊資格與唯一性

身分證字號、Email 和手機不得與未軟刪除會員重複。格式與唯一性檢查未通過回 `422`；若資料通過驗證後發生資料庫唯一鍵衝突，回 `409`，不建立重複會員。

### 2. 成功結果與通知

建立會員的資料庫寫入使用交易。密碼以雜湊保存，註冊不自動登入。建立成功後嘗試派送 Email 驗證通知；若派送流程回報失敗，已建立的會員不回滾，仍回 `201` 及提示。註冊內部派送不經發送 Email 驗證端點的路由限流。

## 會員登入

**API Endpoint：** `POST /api/auth/login`

### 1. 憑證與 Session

以 Email 和密碼驗證會員。登入本身不以 Email 或手機已驗證為條件。憑證錯誤回 `401`；成功時重建 Session ID。

## 查詢目前會員

**API Endpoint：** `GET /api/auth/user`

### 1. 資料範圍

只回傳登入會員可序列化的公開欄位，忽略由客戶端指定的會員識別值。未登入回 `401`；不更新會員資料。

## 會員登出

**API Endpoint：** `POST /api/auth/logout`

### 1. 登出範圍

使目前 Session 失效並更新 CSRF Token。原 Session 不再能存取受保護端點；不保證撤銷其他裝置的登入。

## 忘記密碼

**API Endpoint：** `POST /api/auth/password/forgot`

### 1. 回應與通知

未找到會員時，回與通知正常派送相同的 `200` 訊息，但不發通知、不建立 token。派送流程回報失敗為 `500`，不應讓這次未成功派送的連結正常使用。

## 重設密碼

**API Endpoint：** `POST /api/auth/password/reset`

### 1. 重設資格與結果

連結有效期為 10 分鐘。token 必須對應未軟刪除會員，請求 Email 與帳號 Email 須一致（不區分大小寫）。服務先取出並移除 token，再比對會員並更新雜湊密碼；無效連結或 Email 不符回 `400`，寫入失敗回 `500`。成功不建立 Session，也不應視為撤銷所有現有 Session。

## 發送 Email 驗證連結

**API Endpoint：** `POST /api/verifications/email/send`

### 1. 回應與通知

找不到會員與正常派送回相同 `200` 訊息；找不到會員時不派送通知。已驗證會員也可以請求發送，發送本身不改驗證時間。連結有效期為 10 分鐘。

## 驗證 Email

**API Endpoint：** `POST /api/verifications/email/verify`

### 1. 驗證資格與結果

依 token 對應的會員驗證，不依登入身份或客戶端提交的 Email 選擇會員。取出並移除有效 token 後，首次成功寫入驗證時間；已有驗證時間時回 `200` 並保留原時間。同一連結循序重播回 `422`。若取出 token 後會員不存在或更新失敗，回 `500`，不保證原連結仍可用。

## 手機驗證（保留路由）

**API Endpoint：** `POST /api/verifications/phone/send`、`POST /api/verifications/phone/verify`

### 1. 尚未實作的範圍

限流正常生效；到達 Controller 時回 `501`，目前沒有驗證碼期限、簡訊發送及手機狀態異動的業務契約。

## 共用規則

- 密碼重設和 Email 驗證使用各自的快取索引，保存 token 雜湊而非明文 token。循序重送會使舊連結失效；取出和刪除涉及快取，不承諾併發重送或消耗的原子性。
- 請求回 `200` 或 `201` 不代表郵件已送達。郵件通知透過可排入佇列的通知類別處理。
- 限流、參數及回應見[會員 API](../api/authentication.md)，Session／CSRF／CORS 見[身份驗證架構](../architecture/authentication.md)。
