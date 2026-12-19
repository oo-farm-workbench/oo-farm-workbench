# ACC-8B 小組部署與升級操作說明

此版沿用同一套工作台、MariaDB、MinIO、Gemini 與 LINE 語音 worker。帳務 CSV 和月結列印由工作台根據當下權限即時產生，無需額外儲存服務。MinIO 仍負責原有傳真與語音附件。

## 已沿用的小組變更

| 提交 | 沿用內容 |
|---|---|
| `682b53b`、`916436c` | Coolify 使用獨立 MariaDB resource，反向代理傳遞 HTTPS 與工作台允許的 Host |
| `c8092c5` | 唯讀掛載 PHP lib，修正傳真端點載入 |
| `3827501`、`0037f7c` | Web 與 worker 共用的 MinIO，另掛載傳真主檔別名 |
| `9270ec4`、`9f66b3d` | Gemini 金鑰環境變數、共用 AI 設定檔、傳真正確識別正式 schema |
| `0b10c0f`、`67a9bea` | LINE 通知與公開單號所需的核心 012／013 |

## 部署變數

| 類別 | 既有或新增設定 |
|---|---|
| MariaDB | Coolify 的 `OO_FARM_DB_HOST`、`OO_FARM_DB_NAME`、`OO_FARM_DB_USER`、`OO_FARM_DB_PASSWORD`，由 Compose 組成 `OO_FARM_DB_DSN`。Web 與語音 worker 要選同一個 schema。 |
| 附件 | 既有 `OO_FARM_S3_ENDPOINT`、`OO_FARM_S3_BUCKET`、`OO_FARM_S3_ACCESS_KEY`、`OO_FARM_S3_SECRET_KEY`。Max 權限限工作台所用 bucket，既有 `oo-farm-ai-private` 卷須可寫並持久化。沒有配置 MinIO 時傳真可存本機私有卷。已啟用的 MinIO 暫時失聯會回報儲存錯誤，避免無聲改寫到不同位置。 |
| Gemini | 沿用同一 `OO_FARM_GEMINI_API_KEY` 和 `OO_FARM_AI_CONFIG`。必要時由管理者調低 `OO_FARM_AI_REQUESTS_PER_MINUTE`、`OO_FARM_AI_REQUESTS_PER_DAY` 至實際額度。 |
| 每日摘要 | 新增 `OO_FARM_DAILY_BRIEF_ENABLED=0`、`OO_FARM_DAILY_BRIEF_SCHEMA`、`OO_FARM_DAILY_BRIEF_FAX_RESERVE_PER_DAY=5`。啟用後最多每分鐘 2 次、每天 20 次，且共用總額度會留下每分鐘 1 次及預設每日 5 次作為傳真額度空間。總額度太低時摘要暫不可產生。欄位成本是本機請求計數，專案的 token 和其他部署用量仍由 Google 共同計算。 |
| 帳務與入口 | `OO_FARM_ACCOUNTING_ENABLED=0`、`OO_FARM_ACCOUNTING_SCHEMA`、`OO_FARM_ACCOUNTING_GATEWAY_TOKEN`、`OO_FARM_LOCAL_HOST`。日常使用的帳號不得有 DDL 權限。 |
| 收件與語音 | 沿用 `OO_FARM_LINE_CHANNEL_SECRET`、`OO_FARM_LINE_CHANNEL_ACCESS_TOKEN`、`OO_FARM_WHISPER_URL`、`OO_FARM_STT_API_KEY`、`OO_FARM_STT_MODEL` 及原語音長度限制。 |

帳務與每日摘要可獨立啟用。每日摘要要求 `OO_FARM_DAILY_BRIEF_SCHEMA` 明確等於實際連線 schema。私有閘道須先驗證員工身分、核准完整工作台作業資料的查閱權限，移除瀏覽器傳入的同名標頭，再注入 `X-OO-FARM-ACCOUNTING-GATEWAY`、穩定且不用真名的 `X-OO-FARM-STAFF-ID` 與 `X-OO-FARM-DAILY-BRIEF-ACCESS: 1`。瀏覽器請求仍須通過同源及 Host 驗證。須禁止直連後端。若只有分部或個案授權，現階段維持關閉。缺 Gemini Key 時，已授權人員仍能看規則摘要及原始清單。

XAMPP 維持既有站外配置及 `enabled.local`。容器支援共用金鑰與私有卷；同一套額度帳本需要共享卷與檔案鎖，正式運作先維持單一 Web 實例。實際 Coolify 的掛載、反向代理規則、執行帳號、配額及健康檢查須由管理者確認。

## 資料庫升級

1. 取得維護同意，備份正式資料庫和私有物件，記錄目前提交與掛載配置。先用支援 InnoDB、相同定序與欄位型別的隔離副本還原演練。
2. 先以原小組定義核對核心表。只補尚未套用的核心 Migration，順序 `001、002、003、005、006、007、008、009、010、011、012、013`。核心 004 沿用暫緩決策。附加 `line-file-jobs.sql`、工作台收件過濾與捨棄用表依主版要求建置。既有資料卷應走升級，Docker 初始化 SQL 只用於首次建立資料卷。
3. 以受控維護作業及獨立 DDL 帳號，使用正式目標庫名稱替換下方參數。Web 與 worker 帳號權限維持原狀。

```sh
php /tools/migrate-accounting.php status <target-schema>
php /tools/migrate-accounting.php apply <target-schema>
php /tools/migrate-accounting.php status <target-schema>
```

工具固定依 `accounting/001-price-posting.sql`、`002-team-price-source.sql`、`003-settlements.sql` 執行，以目標 schema 的具名鎖、完整相對路徑和 SHA-256 記錄版本。中途失敗停在 started，應核對資料庫現況再由管理者決定修復或還原。既有帳務表沒有 ledger 時會拒絕執行，須先在隔離庫核對欄位、FK、索引、view 與版本來源，禁止直接補寫版本或盲跑。Migration 不匯入任何展示帳款、付款、價格或成本。
4. 以正式 App 授權身分檢查查詢與就緒條件。部署初次讓 `OO_FARM_ACCOUNTING_ENABLED=0` 與 `OO_FARM_DAILY_BRIEF_ENABLED=0`，確認 LINE／電話／傳真、庫存、進出貨照常。管理者確認閘道與 ACL 後，再針對核准的 schema 開啟功能。已預留但缺價的舊訂單須人工確認價格。
5. 發生異常時先停相關交易寫入。保留新交易、帳款、附件與稽核資料。尚未產生正式過帳可回切映像並保留新增結構；已有正式交易時須先對帳並決定向前修復或回復點，避免產生漏過帳。

GitHub 先前已有 Coolify 機器人在 main 更新後部署的記錄。推送前應確認所選 branch、Webhook、維護窗與環境變數。尚未有容器、正式代理、正式 MinIO 或正式資料庫的實機驗收，應在隔離的 Docker/Coolify 部署補驗。
