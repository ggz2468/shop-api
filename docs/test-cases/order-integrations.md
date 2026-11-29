# 訂單金流與物流整合測試案例

以下案例以本機 HTTP Kernel、測試資料庫及供應商 fixture 驗證，不連線至綠界，也不代表已完成外部對帳、退款或瀏覽器跳轉驗收。Controller mock 案例只驗證路由與回應封裝，狀態更新以真實 Service 的案例為準。

## ECPay 付款回呼

**API Endpoint：** `POST /api/payment-callbacks/ecpay`

- [API 規格](../api/order-integrations.md#ecpay-付款回呼)／[業務規則](../business-rules/order-integration-rules.md#ecpay-付款回呼)
- [EcpayPaymentCallbackControllerTest.php](../../tests/Feature/EcpayPaymentCallbackControllerTest.php)

| 情境 | 預期結果 | 測試方法 |
|---|---|---|
| 信用卡及非信用卡成功通知 | `200`／`1\|OK`；交易與訂單付款狀態皆更新 | `test_callback_processes_real_success_payload_and_updates_payment_state`、`test_callback_processes_real_success_payload_for_non_credit_card_ecpay_payment` |
| 非即時付款授權，之後成功 | 授權時訂單付款處理中；成功後已付款 | `test_callback_marks_non_instant_payment_as_pending_when_authorized`、`test_callback_processes_success_payload_after_non_instant_payment_was_authorized` |
| 付款失敗通知 | `200`／`1\|OK`；交易及訂單付款狀態轉為失敗 | `test_callback_processes_real_failed_payload_and_updates_payment_state` |
| 成功、授權或失敗通知重送 | `200`，不改寫既有結果 | `test_callback_acknowledges_paid_duplicate_without_reprocessing`、`test_callback_acknowledges_authorized_duplicate_without_reprocessing`、`test_callback_acknowledges_failed_duplicate_without_reprocessing` |
| 授權後收到失敗、失敗後收到成功 | `400`，保留原狀態 | `test_callback_rejects_failed_payload_after_non_instant_payment_was_authorized`、`test_callback_rejects_success_payload_after_payment_was_failed` |
| 簽章錯誤、缺欄位、商店不符、金額格式錯誤、已付款交易重送但金額不符 | `400` | `test_callback_rejects_invalid_check_mac_value_without_updating_payment_state`、`test_callback_rejects_missing_required_field`、`test_callback_rejects_invalid_merchant_id_without_updating_payment_state`、`test_callback_rejects_invalid_trade_amount_format_without_updating_payment_state`、`test_callback_rejects_paid_duplicate_when_payload_does_not_match_transaction` |
| 未知交易 | `404` | `test_callback_rejects_unknown_payment_transaction` |
| 失敗回呼已更新付款交易，接著發生 SQL 錯誤 | 通用 `500`；交易及訂單快照不變 | `test_failed_payment_callback_rolls_back_after_transaction_update` |
| 編號限流、不同編號隔離、缺編號時以 IP 限流 | 超過額度回 `429` | `test_callback_is_rate_limited_by_merchant_trade_no`、`test_callback_rate_limit_uses_separate_bucket_for_each_merchant_trade_no`、`test_callback_without_merchant_trade_no_is_rate_limited_by_ip` |
| 同一 IP 在一分鐘內使用不同交易編號 | 前 300 次回 `200`，第 301 次回 `429` 且含 `Retry-After`；另一 IP 使用第 301 筆編號仍可通過 | `test_callback_enforces_the_ip_limit_across_merchant_trade_numbers` |

Controller 另以 mock 驗證 `test_callback_returns_ecpay_success_response_when_service_accepts_payload`、`test_callback_passes_failed_payment_payload_to_service`、`test_callback_propagates_service_rejection_response`。[EcpayPaymentCallbackServiceTest.php](../../tests/Unit/EcpayPaymentCallbackServiceTest.php) 驗證非預期錯誤使用通用回應。與取消競爭的雙向鎖定案例見[取消訂單](orders.md#取消訂單)。

## ECPay 物流回呼

**API Endpoint：** `POST /api/shipment-callbacks/ecpay`

- [API 規格](../api/order-integrations.md#ecpay-物流回呼)／[業務規則](../business-rules/order-integration-rules.md#ecpay-物流回呼)
- [EcpayShipmentCallbackControllerTest.php](../../tests/Feature/EcpayShipmentCallbackControllerTest.php)

| 情境 | 預期結果 | 測試方法 |
|---|---|---|
| 配送中／已送達 | `200`，更新物流與訂單、記錄時間與回呼資料 | `test_callback_processes_shipped_payload_and_updates_shipment_state`、`test_callback_processes_delivered_payload_and_updates_shipment_state` |
| 失敗或未知貨態、送達重送、送達後才收到配送通知 | `200`／`1\|OK`，保留既有配送資料 | `test_callback_acknowledges_failed_payload_without_updating_shipment_state`、`test_callback_acknowledges_unsupported_logistics_status_without_updating_shipment`、`test_callback_acknowledges_delivered_duplicate_without_reprocessing`、`test_callback_acknowledges_late_shipped_notification_without_regressing_delivery` |
| 簽章錯誤、缺欄位或商店代號不符 | `400` | `test_callback_rejects_invalid_check_mac_value_without_updating_shipment_state`、`test_callback_rejects_missing_required_field`、`test_callback_rejects_invalid_merchant_id` |
| 查無訂單或物流單 | `404` | `test_callback_rejects_unknown_order`、`test_callback_rejects_unknown_shipment` |
| 編號限流、不同編號隔離、缺編號時以 IP 限流 | 超過額度回 `429` | `test_callback_is_rate_limited_by_merchant_trade_no`、`test_callback_rate_limit_uses_separate_bucket_for_each_merchant_trade_no`、`test_callback_without_merchant_trade_no_is_rate_limited_by_ip` |

Controller 的成功與拒絕封裝另有 mock 案例。[EcpayShipmentCallbackServiceTest.php](../../tests/Unit/EcpayShipmentCallbackServiceTest.php) 驗證配送／送達事件選擇、忽略及拒絕分支；與取消競爭的案例見[取消訂單](orders.md#取消訂單)。

## 建立門市地圖選擇請求

**API Endpoint：** `POST /api/shipment-store-map-requests`

- [API 規格](../api/order-integrations.md#建立門市地圖選擇請求)／[業務規則](../business-rules/order-integration-rules.md#建立門市地圖選擇請求)
- [ShipmentStoreMapRequestControllerTest.php](../../tests/Feature/ShipmentStoreMapRequestControllerTest.php)

| 情境 | 預期結果 | 測試方法 |
|---|---|---|
| 未登入 | `401` | `test_guest_cannot_create_shipment_store_map_request` |
| 缺少門市類型、類型非法、裝置非法 | `422`，回傳對應欄位錯誤 | `test_store_returns_422_when_store_type_is_missing`、`test_store_returns_422_when_store_type_is_invalid`、`test_store_returns_422_when_device_is_invalid` |
| 合法輸入或省略裝置 | `201`，轉傳表單資料；省略裝置可建立 | `test_store_returns_checkout_and_request_payload`、`test_store_allows_missing_device` |
| 真實建立 | `201`，資料歸登入會員並回傳對應識別值、有效期及表單 | `test_store_creates_request_with_real_service` |
| Mock 服務回傳 `409` | Controller 原樣轉傳 `409` 與訊息；此案例只驗證回應封裝，不代表真實服務回傳 `409` | `test_store_returns_service_failure_response` |
| 達會員寫入分鐘額度 | `429` | `test_store_is_rate_limited_for_authenticated_member` |
| 真實 Session 登入後，POST 缺少／帶錯 XSRF header，再以正確 token 重送 | 前兩次 `419` 且不建立資料；正確 token 回 `201` 且資料歸登入會員 | `test_store_map_routes_use_session_and_require_csrf_only_for_the_write` |
| 同 IP 跨分鐘用完 50 次寫入額度 | 下一次回 `429` 且含 `Retry-After`；讀取不受影響，另一 IP 仍可寫入，原 IP 小時額度到期後恢復 | `test_store_map_hourly_limit_is_isolated_by_ip_and_method`，`write` |

[ShipmentStoreMapRequestServiceTest.php](../../tests/Unit/ShipmentStoreMapRequestServiceTest.php) 補充驗證編號、簽章、有效期、裝置預設、三種門市對應，以及真實服務缺少必要設定時回傳 `500` 且不建立資料（`test_create_returns_error_when_required_ecpay_logistics_config_is_missing`）。整合路徑見下方查詢 API。

## 查詢門市地圖選擇結果

**API Endpoint：** `GET /api/shipment-store-map-requests/{selectionToken}`

- [API 規格](../api/order-integrations.md#查詢門市地圖選擇結果)／[業務規則](../business-rules/order-integration-rules.md#查詢門市地圖選擇結果)
- [ShipmentStoreMapRequestControllerTest.php](../../tests/Feature/ShipmentStoreMapRequestControllerTest.php)

| 情境 | 預期結果 | 測試方法 |
|---|---|---|
| 未登入、他人的 token、未知 token | 分別回 `401`、`404`、`404` | `test_guest_cannot_show_shipment_store_map_request`、`test_show_returns_404_for_another_members_store_map_request`、`test_show_returns_404_when_store_map_request_does_not_exist` |
| 已選店／尚未選店 | `200`，分別回傳門市資訊或 `store: null` | `test_show_returns_selected_store_map_request`、`test_show_returns_unselected_store_map_request` |
| 有效期已過 | 未選店回 `410`；已選店仍回 `200` 與門市資訊 | `test_show_returns_410_when_unselected_store_map_request_expired`、`test_show_returns_selected_store_map_request_after_expiration_time` |
| 達會員讀取分鐘額度 | `429` | `test_show_is_rate_limited_for_authenticated_member` |
| 同 IP 跨分鐘用完 500 次讀取額度 | 下一次回 `429` 且含 `Retry-After`；寫入不受影響，另一 IP 仍可讀取，原 IP 小時額度到期後恢復 | `test_store_map_hourly_limit_is_isolated_by_ip_and_method`，`read` |
| 同一登入 Session 不帶 XSRF header 查詢剛建立的請求 | `200`，回傳該 token 與 `selected: false`，未發出 PAT | `test_store_map_routes_use_session_and_require_csrf_only_for_the_write` |
| 用真實建立回應的欄位完成回呼，同一會員用原 token 查詢 | 建立 `201`、首次查詢未選店、回呼 `302`、再次查詢回相同 token 與期限、原樣門市碼，不回傳供應商原始資料 | `test_created_store_map_request_can_be_selected_and_read` |

跨端點案例用測試專用 PAT 呼叫會員 API，回呼不帶驗證 header。Session 案例另外透過 CSRF Cookie 與真實登入執行 token 比對，使用 array session，不代表瀏覽器政策驗收。每 IP 小時限流以 array cache 與測試時鐘驗證，不代表已驗證分散式快取。

## ECPay 門市地圖回呼

**API Endpoint：** `POST /api/shipment-store-map-callbacks/ecpay`

- [API 規格](../api/order-integrations.md#ecpay-門市地圖回呼)／[業務規則](../business-rules/order-integration-rules.md#ecpay-門市地圖回呼)
- [EcpayShipmentStoreMapCallbackControllerTest.php](../../tests/Feature/EcpayShipmentStoreMapCallbackControllerTest.php)

| 情境 | 預期結果 | 測試方法 |
|---|---|---|
| 有效門市資料 | 保存正規化資料，`302` 導回前端 | `test_callback_processes_valid_store_selection_and_redirects_to_checkout` |
| 首次成功後，同 token 重送同一間或不同門市 | 仍回 `302`，保留原門市、原回呼內容與更新時間 | `test_callback_does_not_replace_the_first_selection` |
| 回呼查到尚未選店後，另一筆結果先寫入 | 仍回 `302`，原子條件更新不得覆寫先寫入的門市與回呼內容 | `test_callback_preserves_a_selection_written_between_its_read_and_update` |
| 兩個獨立的 HTTP Kernel 請求送不同門市到同一 token；測試在第一筆寫入後暫緩提交，並確認 MySQL 已收到第二筆 UPDATE | 第一筆提交後，兩次均回 `302` 至同一結帳頁；只保存先寫入的門市與回呼內容 | `test_concurrent_callback_waits_and_preserves_the_committed_selection` |
| 歷史請求僅保存部分門市欄位 | 通用 `500`，不改動原資料 | `test_callback_does_not_overwrite_an_incomplete_selection` |
| 缺必要欄位、商店錯誤、門市子類型不符 | `400` | `test_callback_rejects_missing_required_field`、`test_callback_rejects_invalid_merchant_id`、`test_callback_rejects_logistics_sub_type_mismatch_without_updating_store_selection` |
| 不存在的請求或 token 不符 | `404` | `test_callback_rejects_unknown_store_map_request`、`test_callback_rejects_mismatched_selection_token_without_updating_store_selection` |
| 已過期、沒有到期時間、恰好到期 | 分別回 `400`、`302`、`302` | `test_callback_rejects_expired_store_map_request`、`test_callback_allows_store_map_request_without_expiration_time`、`test_callback_allows_store_map_request_at_exact_expiration_time` |
| 未設定前端導向 URL | 通用 `500` | `test_callback_returns_server_error_when_client_redirect_url_is_not_configured` |
| token 限流、不同 token 隔離、缺 token 時以 IP 限流 | 超過額度回 `429` | `test_callback_is_rate_limited_by_extra_data`、`test_callback_rate_limit_uses_separate_bucket_for_each_extra_data`、`test_callback_without_extra_data_is_rate_limited_by_ip` |
| 同一 IP 在一分鐘內使用不同 token | 前 300 次回 `302`，第 301 次回 `429` 且含 `Retry-After`；另一 IP 使用第 301 筆 token 仍可通過 | `test_callback_enforces_the_ip_limit_across_selection_tokens` |

交錯案例在真實查詢完成後插入競爭寫入；雙連線案例另外用 MySQL 觀察等待中的更新，外層交易僅用來固定測試時序。`302` 仍只表示導回結帳頁，應以查詢結果為準。
