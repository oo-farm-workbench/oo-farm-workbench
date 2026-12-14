# 傳真工作台：本機整合與審查指南

本功能支援 PDF／JPEG／PNG 原件保存與預覽、Gemini 結構化辨識、主檔和重量核對、純人工起稿、追加版本、一份原件一張待覆核訂單及多品項整單預留。現階段真實傳真訂單的修改、取消、揀貨與出貨尚未開放。既有 LINE、電話與靜態傳真流程保留。

這是本機整合版本。操作者欄位為自行填寫，應用層尚無正式角色授權及逐單附件權限。請將站台限制於本機，避免經公開網址、Tunnel 或反向代理直接發布。

## 本機設定

- 使用具 `PDO`、`pdo_mysql`、`mbstring`、`fileinfo` 及 JSON 的 PHP。若開啟線上辨識，另需 cURL 與可驗證 Google API 的 TLS 憑證鏈。以站台實際的 PHP SAPI 檢查設定。
- 以 `f-group-mysql/public` 為唯一文件根目錄，保留其上層 `f-group-mysql/lib` 供 PHP 載入。XAMPP Alias 應限制本機存取並停用目錄瀏覽。開發時亦可在隔離環境以 loopback 啟動 PHP 開發伺服器。
- 建立專用 `oo_farm_integration` 資料庫。現行傳真入口與 state 只在這個 schema 啟用。資料庫設定使用站外 `OO_FARM_DB_CONFIG`，或依現有 bootstrap 以 `OO_FARM_DB_DSN`、`OO_FARM_DB_USER`、`OO_FARM_DB_PASSWORD` 注入。帳密、實際設定與備份放在工作目錄和 Web 根目錄之外。
- PHP `upload_max_filesize` 至少 8 MiB。 `post_max_size` 與 Web Server 請求限制需容納 8 MiB 加 multipart 開銷，可採 9 MiB 以上。應用層實際檔案上限仍為 8 MiB。

### AI 設定與私有檔案

把 [AI 設定範例](../oo-farm-ai-config.example.php) 複製至工作目錄外的私有 PHP 設定檔。設定 `OO_FARM_AI_CONFIG` 指向副本。範例金鑰留空，線上模式預設停用。需要線上測試時才由授權人寫入憑證並開啟 `enabled`，使用程式支援的模型、端點及 API 版本。確認速率、用量限制與資料傳送政策，避免把憑證或真實客戶資料放入 repository 或測試證據。

Coolify 部署（`compose.coolify.yaml`）已內建設定檔 `docker/oo-farm-ai-config.php`，模型固定為 `gemini-3.5-flash-lite`。金鑰填在 Coolify 環境變數 `OO_FARM_GEMINI_API_KEY`，留空即停用；本機速率上限用 `OO_FARM_AI_REQUESTS_PER_MINUTE`（預設 10）、`OO_FARM_AI_REQUESTS_PER_DAY`（預設 500）調整，計數檔存在 named volume `oo-farm-ai-private`。

~~~text
<私有設定根目錄>/
    <AI 設定檔>.php
    oo-farm-ai-private/
        fax/
        rate-limit.json    （執行時建立）
        rate-limit.lock    （執行時建立）
    replay/                （僅隔離重播使用）
~~~

設定檔由 PHP 服務帳號唯讀，目錄與原件只讓必要帳號存取。`fax/` 和額度目錄需可寫，針對執行帳號給最小權限；禁止公開掛載或由 HTTP 直接讀取。使用 `enabled=false` 可停用模型呼叫，同時保留上傳、人工輸入及查閱。正式備份要一併保存資料庫及私有原件，還原後比對 ID、SHA-256、版本與庫存。

## Migration

**白名單順序為 001 → 002 → 003 → 005。** 004 仍暫緩，保留 `order_lines(order_id, sku_id)` 唯一鍵。禁止以萬用字元將同目錄所有 SQL 一起執行。

| 腳本 | 相依與用途 |
| --- | --- |
| [001-fax-recognition.sql](../f-group-mysql/migrations/001-fax-recognition.sql) | 基礎 `orders` 完成後建立原件及辨識 |
| [002-fax-review.sql](../f-group-mysql/migrations/002-fax-review.sql) | 依賴 001，新增追加式人工版本及 AI 追溯 |
| [003-fax-pending-orders.sql](../f-group-mysql/migrations/003-fax-pending-orders.sql) | 依賴 002 與 `orders`，建立唯一來源與正式訂單關聯 |
| [005-fax-manual-review.sql](../f-group-mysql/migrations/005-fax-manual-review.sql) | 依賴 001–003，加入 AI／MANUAL 來源、直接原件外鍵及檢查條件。可獨立跳過 004 |

新環境先依 `compose.yaml` 的七份 seed SQL 建立基礎 schema，再個別執行白名單。原始主檔 seed 可能含 `oo_farm_demo` 選庫與重建表的語句，需先檢查待匯入副本所有 `CREATE DATABASE`／`USE` 與刪除語句，小心核對從未使用的專用目標庫。既有環境先用 `information_schema` 查送達版本及各項約束，只執行缺失且已核准的 Migration。002／003／005 不可盲目重跑。Migration 前停寫、核對 `SELECT DATABASE()`，先做資料庫、私有附件與設定備份，於隔離環境驗證還原。DDL 可能隱式提交，回退前須核對後續寫入。已保存純人工版的環境不能直接回退成強制每版有 AI。

DDL 由獨立部署帳號執行。站台在四張傳真表需 `SELECT, INSERT`；`fax_documents` 另需 `UPDATE(order_id)`；`fax_extraction_runs` 只允許更新狀態、結果、完成時間、耗時與 AI 用量欄位，即 `status`、`error_code`、`provider_request_id`、`provider_http_status`、`input_tokens`、`output_tokens`、`thought_tokens`、`total_tokens`、`elapsed_ms`、`result_json`、`finished_at`。現有共用功能維持對訂單、明細、商品、客戶及庫存檢視的必要權限。保留傳真版本和來源表的追加式寫入，應用帳號無須 DDL 或跨庫權限。

## 使用及離線測試

1. 在「訂單覆核預留」展開「處理傳真文件」，保存原件後可預覽、下載或查閱已保存紀錄。
2. 線上模式可用時由人員明確開始辨識。失敗可查看狀態並在適當時重試，或選擇「改為人工輸入」。人工版保留原件，無需成功 AI 紀錄。
3. 完成主檔、日期、各 SKU 數量／重量、操作人員與修正原因，再保存核對版本。建單及整單預留各需明確操作。缺貨時待覆核，整單無部分預留。

~~~sh
php tests/fax-local.php
php tests/fax-master-match.php
php tests/fax-review.php
git diff --check
~~~

使用合成附件，寫入測試限獨立 MariaDB 與 loopback PHP 程序。`tests/fax-test-router.php` 為隔離替身入口，需 CLI web server、明確 selector 和 nonce 環境值，生產 Web 根不得包含 tests。 `tests/replay-fax-fixtures.php` 只在 CLI 且 `OO_FARM_FAX_REPLAY=1` 及獨立 `oo_farm_integration` 目標時使用。manifest 放在站外 `replay/`，包含原檔、SHA-256、來源、時間與 Schema 相容結果。不把測試輸出、DB、私有檔案或額度檔加入 Git。

## Docker、Coolify 與正式驗收

現有小組 Compose 預設用 `oo_farm_demo`，只掛載 public 路徑。此傳真模組目前已在 XAMPP 和隔離本機環境測試，現行 Docker／Coolify 配置尚未驗證且缺少相鄰 PHP lib、專用資料庫、擴充、私有儲存與授權配置。另案調整掛載，確保 lib 在 Web 根之外可由 PHP 載入。驗證 PHP 擴充及請求限制、持久化原件、專用 Migration、授權及備份演練。公開部署還需真正的登入、角色／單據附件授權、可信代理及 HTTPS。

現有本機證據涵蓋人工核對、人工接續、來源追溯、建單回滾、並行及整單預留。正式 SRS 仍需凍結資料集與簽核，特別是 AC-03／NAC-05 的 AI 正確率、缺漏攔截與誤攔截，KPI-01 效率，及多品項修改、取消、揀貨、出貨與後端權限驗收。
