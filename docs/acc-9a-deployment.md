# ACC-9A 部署流程

以小組 main `7d0319550f356565025cb02a8dea291cfa4b9944` 為基準。小組的 `ed2ad01` 已將核心升級接到 Coolify 部署後命令 `php /tools/migrate.php apply`。核心檔案由 `schema_migrations` 記錄版本與校驗值。根目錄的 014 增加對外訂單號碼、序號與舊號關聯。015 增加 LINE 草稿、送貨地址及收款資訊所需結構。

帳務升級沿用同一個部署後命令及備份 volume。帳務 001 → 002 → 003 維持在 `migrations/accounting/`，由 `acc_schema_migrations` 紀錄狀態及 SHA-256。核心成功後才進帳務階段。帳務有待執行檔案時，須先完成備份並保持帳務關閉。任一檔案卡在 `started` 或校驗不符時，先由管理者核對實際 DDL 狀態。MariaDB DDL 可能已部分生效。直接重跑或手動標記成功無法保證結構正確。

## 管理者最少操作

1. 確認此站是受限制存取的純模擬展示站，並確認代理 HTTPS、允許的 Host、資料庫名稱及掛載的 `/db-backups`。帳務操作人是業務標示，系統沒有可辨認員工的登入。
2. 確認 Coolify 已把部署後命令設為 `php /tools/migrate.php apply`，容器為 `web`。確認 MariaDB 連線帳號在目標 schema 已有執行核心與帳務 DDL、備份與寫入遷移紀錄的權限。維持原有帳號與權限分工。
3. 核准後把 `OO_FARM_DEMO_MODE`、`OO_FARM_ACCOUNTING_AUTO_UPGRADE` 設為 `1`，保留 `OO_FARM_ACCOUNTING_ENABLED=0` 並部署。Compose 將帳務及每日摘要的 schema 綁定既有 `OO_FARM_DB_NAME`。核對遷移日誌、備份檔、帳務 ledger 與價目預覽。自動預覽只輸出符合、已存在及待核對筆數。
4. 在 `web` 容器取得完整價目預覽。管理者核對計價單位與新價格後才執行 `apply`。工具讀取 `products.unit_price` 並驗證 SKU、規格及計價基礎，僅補建缺少的模擬售價版本，採購成本仍由實際驗收入庫確認。
5. 驗證完成後，設 `OO_FARM_ACCOUNTING_AUTO_UPGRADE=0` 和 `OO_FARM_ACCOUNTING_ENABLED=1`，重新部署並驗證訂單覆核、進出貨與帳務。Coolify 可能先將部署標記完成，再執行部署後命令。請以命令日誌及資料庫 ledger 判定升級結果。

~~~sh
php /tools/migrate.php status
php /tools/migrate-accounting.php status <OO_FARM_DB_NAME>
php /tools/init-accounting-prices.php dry-run <OO_FARM_DB_NAME>
php /tools/init-accounting-prices.php apply <OO_FARM_DB_NAME>
~~~

如每日工作摘要要先上線，確認核心資料表和展示站限制後，把 `OO_FARM_DEMO_MODE` 和 `OO_FARM_DAILY_BRIEF_ENABLED` 設為 `1` 即可。帳務與帳務自動升級可維持 `0`。摘要沿用傳真 Gemini 共用金鑰與額度，維持手動觸發。沒有金鑰時仍有規則摘要與待辦。四個開關在 Compose 均預設為 `0`。

若升級失敗，保留備份及兩套 ledger，保持帳務關閉。先保存已發生的交易與附件，再比對恢復點與差異。若部署後已有新交易，採停寫、資料保全及向前修復，避免直接回灌舊資料庫。

## 權限界線

Coolify `Write` 可修改該應用程式 runtime 設定，`Deploy` 可觸發部署，`Read` 可核對狀態。實際可用端點取決於該 Coolify 版本和專案範圍。設定旗標與發起部署需分別核准。Coolify Token 的權限不等同 MariaDB 權限，也不等同容器 Terminal 權限。若只有 API Token，且現行平台沒有受授權的命令執行端點，價格確認後的 `apply` 仍須由有容器 Terminal 權限的組員執行。
