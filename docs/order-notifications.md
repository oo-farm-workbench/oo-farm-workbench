# LINE 訂單通知

- Webhook 先完成客戶綁定攔截；僅當商品解析有明確 SKU 與正數數量，才使用 replyToken 回覆「已收到您的訂購訊息，請稍候人員確認訂單。確認完成後會通知您訂單編號。」不確定的訊息仍留待人工覆核，不自動宣稱是訂單。
- 多品項只要至少一項可辨識即回覆；和既有過濾規則一致，有商品／數量的訂單即使含測試等字詞仍保留。
- LINE 語音仍先排隊轉寫，不在收到未知內容的音檔時誤回訂購通知；轉寫後人工「確認並預留」可發確認通知。普通電話錄音沒有 LINE 收件資料，會顯示無法通知。
- 預留交易內建立持久化外部編號 `客戶代碼-YYMMDD-NN`（例如 `C03-261217-01`，台北當日，每位客戶每日獨立流水號，超過 99 則繼續 100，不截斷；既有編號保持不變）和通知 outbox；回滾不建立通知。內部 order_id 不變。
- 交易提交後才推送。失敗不改預留成功結果，畫面顯示原因、訂單編號與「重試 LINE 通知」。重複預留或重試不重發已送出的通知；更新同一單不另外通知。
- 推送使用持久化 UUID `X-Line-Retry-Key`、每單 DB advisory lock。網路結果不明／500 等重試使用同一 key；409 必須有 accepted-request-id 才算已送出。首次送出超過 23 小時禁止自動重送，避免 LINE 24 小時 key 失效後重複發送，改人工核對。
- LINE userId 使用 AES-256-GCM、以 channel secret 衍生 key 加密存於專用 `line_delivery_targets`。state API 不選出密文或原始 ID。變更 channel secret 後需等客戶再發訊息刷新收件資料；歷史只有 hash 的訊息不可能反推 userId，無資料仍能預留並清楚提示無法通知。
- migration `012-order-notifications.sql` 和 `013-customer-order-numbers.sql` 可手動匯入；webhook／首次預留會在交易外自動建立表。無新環境變數；沿用 LINE channel secret、access token。應保持資料庫備份與既有伺服器存取權限。
- 不會對部署前已預留的單自動補送。部署後新預留／更新才建立編號與通知。replyToken 收件回覆為一次性 best effort，避免 webhook 重送導致重複回覆；確認通知失敗可從工作台重試。

測試：`tests/line-audio-local.sh` 建立一次性 MariaDB／MinIO／假 LINE API；不連正式 LINE、不動正式資料。`tests/order-notify.php` 覆蓋文字分類、重送、加密／API 隱私、預留失敗、推送失敗及 retry key 去重。
