# OO 農產｜蔬果接單工作台

餐飲採購與庫存管理的本機原型。工作台可覆核訂單、掃碼進貨和出貨，以及查詢現有、已預留和可用庫存。

## 教授可以先看

- [50 家虛擬客戶的採購需求與逐筆審閱表](datasets/customer-needs-50/README.md)。含客戶原話、用量判讀、45 筆資料完整的待覆核訂單，以及 5 筆需要補問的案例。
- [原始程式與商品標籤](f-group-mysql)。工作台的進貨選檔可直接瀏覽專案的標籤資料夾，共有 48 個商品規格的可試掃標籤。
- [完整原始碼 ZIP（main 最新版）](https://github.com/oo-farm-workbench/oo-farm-workbench/archive/refs/heads/main.zip)，等同在 GitHub 按 **Code → Download ZIP**。儲存庫裡的 `oo-farm-workbench-source.zip` 是 2026-12-07 的舊快照，不含之後的傳真、MinIO、LINE 語音／檔案等功能，請不要再用。
- [驗收案例的起始庫存](docs/acceptance-preconditions.md)。`05_acceptance_scenarios.json` 各案例假設的現有／預留量和種子資料不同，跑案例前先照這份把狀態做出來。

## 資料庫 Migration

- 要改資料庫結構，照 [docs/db-migrations.md](docs/db-migrations.md) 新增 `f-group-mysql/migrations/NNN-*.sql`。正式站部署時會自動套用，本機用 `docker compose exec web php /tools/migrate.php apply`。目前狀態看 `GET /migrations-api.php`（JSON）。

## 傳真整合預覽

- [傳真工作台本機設定、操作與驗收範圍](docs/fax-workbench.md)。先使用本機私有環境，參照文件套用核准的 Migration。

## 本機試用

先啟動 Docker Desktop，在儲存庫根目錄執行：

Windows（PowerShell）：

~~~powershell
.\scripts\start-local.ps1 -WithSql
~~~

macOS／Linux（終端機）：

~~~sh
./scripts/start-local.sh --with-sql
~~~

兩個腳本在沒有 `.env` 時都會自動產生隨機資料庫密碼。工作台可用 <http://127.0.0.1:8787/> 或 <http://localhost:8787/> 開啟。

首次啟動會建立示範資料庫，匯入 48 項商品、70 位客戶和待覆核示範資料。開啟[工作台](http://127.0.0.1:8787/)與 [phpMyAdmin](http://127.0.0.1:8789/)。使用既有開發環境時，可以在 `.env` 設定其他未占用的連接埠。

也可複製 `.env.example` 成 `.env`，填入自訂的本機資料庫密碼，再執行 `docker compose --profile db-tools up -d --build --wait`。只需工作台時可略過 `-WithSql` 或 `--profile db-tools`。用 `docker compose --profile db-tools stop` 停止服務，資料仍存放在本機 Docker 資料卷。儲存庫內包含模擬資料，供重新建立示範環境。

**重設示範資料**：初始化 SQL 只在資料卷第一次建立時匯入，之前的預留、進貨和出貨會一直保留。要回到乾淨的示範資料，執行：

~~~sh
docker compose --profile db-tools down -v
./scripts/start-local.sh --with-sql   # Windows：.\scripts\start-local.ps1 -WithSql
~~~

`down -v` 會刪除資料卷（含所有操作紀錄），`.env` 保留不動。

## 商品售價

`products.unit_price` 儲存新台幣單價，最多兩位小數。`NULL` 表示未定價。固定包裝依 `source_unit` 按箱或袋計價，散裝及實秤商品按公斤計價。例如白蘿蔔按箱訂購，售價按實秤公斤計算。

新建的本機 Compose 資料庫會自動載入 48 筆示範價，僅供展示。既有資料庫請在 phpMyAdmin 選取工作台資料庫後匯入 [011-product-unit-price.sql](f-group-mysql/migrations/011-product-unit-price.sql)，不需要重建資料庫。只有示範環境需要填入範例價格時，再匯入 [product-prices-demo.sql](datasets/product-prices-demo.sql)，已定價的商品會保留原價。修改資料庫售價不會自動更新 LINE 已上傳的圖片。

## 可操作的示範

頁面依流程分成 ① 訂單覆核預留 → ② 進貨入庫 → ③ 揀貨出貨 → 庫存總覽，最上方的摘要列顯示待覆核、已預留、待出貨與庫存不足品項數。按鈕不能按時，下方會寫出原因。乾淨資料庫的高麗菜 5 kg／箱（SKU-A）現有 4 箱（20 kg）、已預留 0。

1. **訂單覆核**：選一筆示範來源，核對商品、數量和交期後預留。數量欄下方會顯示本單可用庫存，超量或在整箱、整袋商品輸入小數時會先提醒。例如先對 LINE 示範「明天高麗菜5公斤裝先來兩箱」（SRC-DEMO-01）按「確認並預留」，再點同一張卡片裡的「電話 · 改單」（SRC-DEMO-02）按「套用改單並更新預留」，預留會從 2 箱改成 3 箱。成功後，訂單會從待辦移到下方的「已預留訂單」區塊。點選可回到覆核區更新或取消預留；取消的來源會標上「已取消」，可再重新預留。庫存不足時會列出本單需求、其他單已預留量與可供本單使用的數量。
2. **進貨入庫**：選「菠菜 · 6 kg／箱」，按「選擇檔案」挑選菠菜標籤，填批次 `LOT-017-01`、數量，從下拉選單選確認人，再確認入庫。成功會同時寫入 `receipts` 並增加 `products.on_hand_kg`。在 phpMyAdmin 重新整理可核對結果。
3. **出貨與庫存**：對已預留訂單試掃對應標籤，核對實出量再確認出貨。出貨後的來源會移到待辦下方可展開的「已出貨」清單。庫存表中可用不到 1 單位的品項標紅、不到 3 單位標黃，並排在最上方。固定箱裝庫存顯示整箱，固定袋裝顯示整袋，散裝和變動重量用公斤表示。往下捲時，庫存欄名會留在視窗上方。

45 筆客戶資料集的訂單可在 SQL 的 `orders` 表查閱，工作台的示範待辦、LINE 新收件和這批彙整資料各有不同用途。

## LINE 接單

已實作並以模擬 LINE 訊息驗證收件、驗簽、重送去重、手動選客戶與預留流程。正式收件需設定官方帳號與 HTTPS webhook，這份儲存庫附的是未連線的示範設定。

1. 在 [LINE Official Account Manager](https://manager.line.biz/) 為專案的官方帳號啟用 Messaging API。
2. 在伺服器私密環境設定 `OO_FARM_LINE_CHANNEL_SECRET`，再重新建立網頁服務容器。可在 LINE Developers Console 的 Basic settings 查看 Channel secret。
3. 提供 LINE 能連到的 HTTPS 網址，並只對外發布 `line-webhook.php` 收件路由。工作台、資料庫和 phpMyAdmin 維持本機。到 Messaging API 分頁填入 HTTPS 網址，依序按 **Verify**、開啟 **Use webhook**。 [LINE 官方設定說明](https://developers.line.biz/en/docs/messaging-api/building-bot/#set-webhook-url)
4. 用個人 LINE 傳一則文字給官方帳號，例如「C21 晨霧蒸飯所，明天要菠菜 6 公斤裝一箱」，再在工作台按「重新讀取」。第一版支援一對一文字訊息，每則可人工建立一筆單品項訂單。

### LINE 帳號自動對應客戶

LINE 帳號（只存 userId 雜湊後的聯絡代碼 sender_code）和客戶的對應記在 `line_customer_links`，有兩種來源：

- **加好友綁定**：客戶加官方帳號好友時，webhook 用 LINE reply API 回「請回覆您的店名或客戶代碼」。客戶回覆完整店名或客戶代碼（不分全半形、大小寫，C4 = C04）並對到唯一客戶就綁定，回覆「已綁定：店名（代碼）」，這則不進接單待辦。對不到或有多個可能時列出最多 3 個候選請客戶回代碼；連續兩次對不到就回「已轉交人工確認」，之後訊息照常進待辦。等待超過 24 小時，或等待中傳來超過 30 字／多行的訊息（看起來是訂單），照常進待辦。已綁定的人重新加好友只回歡迎訊息。
- **工作台記住**：LINE 文字或 LINE 語音的單「確認並預留」時，這個 LINE 帳號還沒有對應就記住所選客戶。已有對應但選了不同客戶時不會覆蓋，覆核區會提示並提供「更新這個 LINE 帳號的對應客戶」。

已綁定帳號的新訂單在預留前會自動帶入客戶（顯示「依 LINE 綁定自動帶入客戶」）。接單待辦下方的「🔗 LINE 帳號綁定」可改對應客戶、解除綁定，或替待人工確認的帳號指定客戶。

設定：網站服務（web）也要有 `OO_FARM_LINE_CHANNEL_ACCESS_TOKEN` 才能回覆；沒設定時仍會記錄等待狀態，只是不回訊息。對應表會在第一次需要時自動建立，也可以先手動匯入 `f-group-mysql/migrations/008-line-customer-links.sql`。

## LINE 下載的電話錄音

用 `./scripts/start-local.ps1 -WithSql -WithVoice` 啟動。語音功能第一次會下載多語言 Whisper 模型（181 MiB）；模型留在本機，辨識不需要 LINE 或雲端 API 金鑰。既有資料庫請先匯入 `f-group-mysql/phone-inbox.sql`。

可用[合成測試錄音與預期結果](datasets/voice-demo/README.md)練習匯入。

1. 從 LINE 把電話錄音下載到本機，記下錄音當天的日期。
2. 在本機以 Node.js 執行 `node scripts/import-phone-audio.cjs "錄音檔完整路徑" YYYY-MM-DD`。程式直接讀取檔案，用本機 Whisper 轉寫，將逐字稿和能辨識的客戶、商品規格、數量、單位、實秤重量及交貨日寫入 `phone_inbox`。同一份錄音及日期重試會讀回原有草稿。資料庫保存文字與欄位，錄音檔留在原本位置。
3. 在 phpMyAdmin 的 `phone_inbox` 查看匯入結果，或在工作台按「重新讀取」查看待覆核草稿。要預留庫存時，先對照逐字稿核對欄位，再按「確認並預留」。第一版每段錄音建立一筆單品項草稿，提到多個品項時需逐項核對。

## LINE 語音訊息自動轉文字

客戶在 LINE 一對一傳**語音訊息**時，系統會自動轉成文字，變成工作台的待覆核草稿（標示「LINE 語音」）。流程：

1. `line-webhook.php` 驗簽後，只把語音排入 `line_audio_jobs` 佇列並立即回 200（LINE 重送同一則不會重複排程）。
2. `line-audio-worker` 容器執行 `php /tools/process-line-audio.php --loop`：用 Channel access token 向 `api-data.line.me/v2/bot/message/{messageId}/content` 下載音檔（上限 8 MB、預設 180 秒，可用 `OO_FARM_LINE_AUDIO_MAX_SECONDS` 調整），送到 `OO_FARM_WHISPER_URL` 轉寫，再用電話錄音同一套規則擷取客戶、商品、數量、交期，寫入 `phone_inbox`。有設定 MinIO 時，原始音檔會先存進 `voice/line/{messageId}`（見下方「原始檔案存放（MinIO）」）。
3. LINE 尚未準備好、語音服務忙碌等暫時錯誤會自動重試（最多 5 次）；過期、太長、格式不符則標為失敗，工作台待辦上方會提示「LINE 語音無法轉寫」。客戶收回語音時，尚未預留的草稿與 MinIO 上的原始語音會一併刪除。

設定：

- LINE Developers Console → Messaging API 分頁 → **Channel access token (long-lived)** 按 Issue，設成伺服器環境變數 `OO_FARM_LINE_CHANNEL_ACCESS_TOKEN`。
- `OO_FARM_WHISPER_URL`：本機 compose 預設 `http://speech:8080/inference`（`--profile voice` 會一起啟動 whisper-server 與 worker）。若改用 OpenAI 相容的雲端轉寫，設成 `https://api.openai.com/v1/audio/transcriptions`，並設定 `OO_FARM_STT_API_KEY` 與 `OO_FARM_STT_MODEL`（例如 `gpt-4o-mini-transcribe`）。
- 既有資料庫先匯入 `f-group-mysql/line-audio-jobs.sql`。未匯入時，webhook 會略過語音，文字收件不受影響。

離線測試（假 LINE 內容 API、假 Whisper，會另外開一個臨時 MinIO，不需要模型與 LINE 帳號）：`tests/line-audio-local.sh`。

## 原始檔案存放（MinIO）

語音與傳真的原始檔存在 S3 相容的物件儲存（Coolify 上是 oo-farm 專案裡的 MinIO，只開在內部網路）。設定這四個環境變數就會啟用，web 與 line-audio-worker 都要設：

- `OO_FARM_S3_ENDPOINT`：例如 `http://minio-xxxx:9000`
- `OO_FARM_S3_BUCKET`：例如 `oo-farm`
- `OO_FARM_S3_ACCESS_KEY`、`OO_FARM_S3_SECRET_KEY`：只限這個 bucket 的帳號，不要用 MinIO root

物件名稱：

- `voice/line/{LINE messageId}`：LINE 語音訊息原檔
- `voice/phone/{source_id}`：`import-phone-audio.php` 匯入的電話錄音
- `fax/{sha256}`：傳真原檔（PDF／PNG／JPG），讀取時會再核對 sha256

`phone_inbox.audio_key` 記錄草稿對應的錄音，工作台覆核畫面會出現播放器（`voice-audio.php`，只有工作台網址能開）。既有資料庫要先跑 `f-group-mysql/migrations/006-phone-audio-key.sql`。沒有設定 MinIO 時：語音只留逐字稿，傳真照舊存在 `oo-farm-ai-private/fax` 資料夾；啟用 MinIO 前存在資料夾裡的舊傳真也還讀得到。

## 以 XAMPP 啟動

若已有 PHP 與 MySQL／MariaDB，可把 `f-group-mysql/public/` 內所有檔案放到網站目錄。在空白資料庫依序匯入 [Compose 列出的 SQL](compose.yaml)，啟用 PHP 的 PDO MySQL 與 mbstring，並把 `OO_FARM_DB_CONFIG` 設成指向網站目錄外的 PHP 設定檔。設定檔需回傳 `dsn`、`user`、`password` 三個欄位；DSN 請指定示範資料庫和 `utf8mb4`。亦可使用 `OO_FARM_DB_DSN`、`OO_FARM_DB_USER`、`OO_FARM_DB_PASSWORD` 三個環境變數。
