# 會員與身份驗證測試案例

API 契約與限制見[會員 API](../api/authentication.md)及[會員業務規則](../business-rules/member-rules.md)。

帳號與 Session 案例位於 [AuthControllerTest.php](../../tests/Feature/AuthControllerTest.php)，密碼重設位於 [PasswordResetControllerTest.php](../../tests/Feature/PasswordResetControllerTest.php)，Email 與手機驗證位於 [VerificationControllerTest.php](../../tests/Feature/VerificationControllerTest.php)。

## 會員註冊

**API Endpoint：** `POST /api/auth/register`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 合法且未使用的資料 | `201`，會員已建立、密碼為雜湊、派送驗證通知，不自動登入 | `test_register_creates_member_and_dispatches_verification_without_logging_in` |
| 缺欄位、格式不合法、密碼超過上限 | `422`，回傳對應欄位錯誤，無效資料不交給 Service | `test_register_returns_422_when_validation_fails`、`test_register_returns_custom_messages_for_required_and_boundary_rules`、`test_register_returns_password_max_message_when_password_exceeds_255_chars`、`test_register_does_not_call_service_when_validation_fails` |
| 身分證字號、Email 或手機與有效會員重複 | `422`，標示重複欄位 | `test_register_returns_422_when_unique_fields_conflict` |
| 合法輸入或 Service 回報失敗 | 回傳 Service 的狀態與訊息 | `test_register_returns_service_result_when_payload_is_valid`、`test_register_propagates_service_failure_status_and_message` |

## 會員登入

**API Endpoint：** `POST /api/auth/login`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 有效 Email 與密碼 | `200`、建立登入狀態、重建 Session ID | `test_login_returns_success_when_credentials_are_valid`、`test_login_regenerates_session_id_when_credentials_are_valid` |
| 參數不合法或憑證不符 | 分別回 `422` 或 `401` | `test_login_returns_422_when_validation_fails`、`test_login_returns_401_when_credentials_are_invalid` |

## 查詢目前會員

**API Endpoint：** `GET /api/auth/user`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 未登入 | `401` | `test_user_returns_401_when_unauthenticated` |
| 已登入 | `200`、回傳目前會員姓名，不回傳聯絡資料、驗證時間、憑證等隱藏欄位 | `test_user_returns_authenticated_member_when_logged_in` |

## 會員登出

**API Endpoint：** `POST /api/auth/logout`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 未登入 | `401` | `test_logout_returns_401_when_unauthenticated` |
| 已登入並登出 | `200`，原 Session 不可再用於後續受保護請求 | `test_logout_returns_success_when_authenticated`、`test_logout_invalidates_current_session_for_following_requests` |

## 忘記密碼

**API Endpoint：** `POST /api/auth/password/forgot`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 缺少 Email 或 Email 格式不合法 | `422`，欄位錯誤，不呼叫 Service | `test_send_reset_link_returns_422_when_validation_fails`、`test_send_reset_link_returns_custom_validation_messages`、`test_send_reset_link_does_not_call_service_when_validation_fails` |
| 合法 Email 或 Service 回報發送失敗 | 回傳 Service 的狀態與訊息 | `test_send_reset_link_returns_service_result_when_payload_is_valid`、`test_send_reset_link_propagates_service_failure_status_and_message` |

## 重設密碼

**API Endpoint：** `POST /api/auth/password/reset`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| token、Email、新密碼或確認密碼不合法 | `422`，回傳欄位錯誤，不呼叫 Service | `test_reset_password_returns_422_when_validation_fails`、`test_reset_password_returns_custom_validation_messages`、`test_reset_password_does_not_call_service_when_validation_fails` |
| 合法資料或 Service 回報重設失敗 | 回傳 Service 的狀態與訊息 | `test_reset_password_returns_service_result_when_payload_is_valid`、`test_reset_password_propagates_service_failure_status_and_message` |
| 發出連結後第 599 秒使用 token，再以不同密碼重播 | 第一次 `200` 並更新雜湊密碼；第二次 `400`，密碼仍是第一次設定的新值 | `test_reset_link_changes_password_and_cannot_be_replayed` |
| 發出連結後滿 600 秒才首次提交 token | `400`，原密碼雜湊不變 | `test_reset_link_expires_after_ten_minutes_without_changing_password` |

## 發送 Email 驗證連結

**API Endpoint：** `POST /api/verifications/email/send`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 缺少 Email、格式不合法或超過上限 | `422`，回傳欄位錯誤，不呼叫 Service | `test_send_email_verification_link_returns_422_when_validation_fails`、`test_send_email_verification_link_returns_custom_messages_for_required_and_max_rules`、`test_send_email_verification_link_does_not_call_service_when_validation_fails` |
| 合法 Email 或 Service 回報發送失敗 | 回傳 Service 的狀態與訊息 | `test_send_email_verification_link_returns_service_result_when_payload_is_valid`、`test_send_email_verification_link_propagates_service_failure_status_and_message` |
| 已發送後立即重送，並於冷卻到期後再送 | 立即重送回 `429` 且附 `Retry-After`、不重複派送；冷卻後回 `200` 並更新連結 | `test_email_verification_resend_replaces_token_after_cooldown` |

## 驗證 Email

**API Endpoint：** `POST /api/verifications/email/verify`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| token 缺少、長度或字元不合法 | `422`，回傳欄位錯誤，不呼叫 Service | `test_verify_email_returns_422_when_validation_fails`、`test_verify_email_returns_custom_validation_messages`、`test_verify_email_does_not_call_service_when_validation_fails` |
| 合法 token 格式或 Service 回報驗證失敗 | 回傳 Service 的狀態與訊息 | `test_verify_email_returns_service_result_when_payload_is_valid`、`test_verify_email_propagates_service_failure_status_and_message` |
| 重送後立即提交舊 token，在新連結發出後第 599 秒提交新 token，再重播 | 舊 token 回 `422`、驗證時間不變；新 token 回 `200` 並寫入驗證時間；重播回 `422` | `test_email_verification_resend_replaces_token_after_cooldown` |
| 發出連結後滿 600 秒才首次提交 token | `422`，會員的 Email 驗證時間仍為 `null` | `test_email_verification_link_expires_after_ten_minutes_without_verifying_member` |

## 手機驗證（保留路由）

**API Endpoint：** `POST /api/verifications/phone/send`、`POST /api/verifications/phone/verify`

| 情境與輸入 | 預期 HTTP 回應與資料狀態 | 測試方法 |
|---|---|---|
| 呼叫發送簡訊或驗證手機 | `501` 及各自的待實作訊息 | `test_send_sms_verification_code_returns_501_not_implemented`、`test_verify_phone_returns_501_not_implemented` |

## RateLimiter

| 情境 | 預期結果 | 測試方法 |
|---|---|---|
| 同一登入識別值在一分鐘內以無效憑證嘗試六次 | 前五次回 `401`，第六次回 `429` 並附 `Retry-After`，到期恢復 | `test_login_throttles_repeated_attempts_and_recovers_after_a_minute` |
| 同一匿名 IP 於冷卻期間重送 Email 驗證連結 | 冷卻期間回 `429`，到期後允許重送 | `test_email_verification_resend_replaces_token_after_cooldown` |

## 局部測試與驗證範圍

- [MemberServiceTest.php](../../tests/Unit/MemberServiceTest.php) 對照註冊交易、唯一鍵衝突、寫入失敗及通知失敗仍回 `201`。
- [PasswordResetServiceTest.php](../../tests/Unit/PasswordResetServiceTest.php) 對照查無會員仍回 `200`、替換舊 token、發送失敗時清理、token 與 Email 不符、會員不存在及密碼更新失敗。
- [VerificationServiceTest.php](../../tests/Unit/VerificationServiceTest.php) 對照查無會員仍回 `200`、重送、通知／快取失敗、token 找不到或無效、會員不存在、已驗證及狀態更新失敗。
- 整合案例使用實際 Service、測試資料庫及 array cache，替代郵件投遞；連結期限透過測試時鐘驗證。回應映射案例可用 mock 隔離 Service。這些案例不驗收實際郵件／佇列投遞、正式快取後端的到期與併發、所有限流門檻或跨網域瀏覽器操作。
