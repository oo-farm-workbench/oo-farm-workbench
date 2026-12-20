# 資料庫 Migration（給人和 AI 看）

要改資料庫結構（加表、加欄位、加索引、改型別）時照這份做。**不要自己進正式資料庫手動跑 SQL**，也不要只靠程式裡的 `CREATE TABLE IF NOT EXISTS` 偷偷建表。

## 怎麼運作

- migration 是 `f-group-mysql/migrations/NNN-簡短名稱.sql`，NNN 是三位數流水號，照檔名順序套用。
- 資料庫裡有一張 `schema_migrations` 表，記錄每個檔案有沒有跑過、跑的時候的 checksum。
- **正式站（Coolify）每次部署完會自動在 web 容器執行 `php /tools/migrate.php apply`**，只跑還沒跑過的檔案。有新檔案要跑時，會先用 `mariadb-dump` 備份整個資料庫到 web 容器的 `/db-backups`（Docker volume `oo-farm-db-backups`，保留最近 20 份）。備份失敗就整批不跑。
- 所以流程就是：**新增一個 migration 檔 → 推上 main → 部署時自動套用**。
- 001–015 在正式站是以前手動跑的，已登記成 `baseline`。
- 會計模組 `migrations/accounting/` 是另一套（`cli/migrate-accounting.php`，見 [acc-8d-deployment.md](acc-8d-deployment.md)），帳務檔案不進核心清單。經管理者核准，可由同一部署後命令接續執行獨立帳務升級，見 [ACC-9A 部署流程](acc-9a-deployment.md)。

## 查目前資料庫狀態（API）

`GET /migrations-api.php`（只讀 JSON，只能從工作台網址開，正式站是 <https://line-bot.nycu.site/migrations-api.php>，本機是 <http://127.0.0.1:8787/migrations-api.php>）。

- `healthy`：`true` 表示全部 migration 都套用了，建的東西也都在。`false` 時看 `problems` 和 `migrations[].health`。
- `migrations[]`：每個檔案一筆。
  - `state`：`applied`（部署時自動跑的）、`baseline`（以前手動跑過、登記進來的）、`pending`（還沒跑）、`started`（跑到一半失敗）。
  - `health`：`ok`、`pending`、`failed`、`drift`（紀錄說跑過，但建的表／欄位不見了）、`changed`（上線後檔案被改過）、`orphan`（紀錄有、檔案不見了）。
  - `checks[]`：從 SQL 解析出來這個檔案建立／刪除的表、欄位、索引，`exists` 是現在資料庫裡有沒有，`ok` 是符不符合預期。後面的 migration 又改掉同一個東西時，`superseded_by` 會寫是哪個檔案。
  - `data_changes`：檔案裡有 UPDATE／INSERT／DELETE，這部分看不出來有沒有做完。
- `other_tables[]`：不是 migration 建的表。`source` 是 `seed`（初始化 SQL）、`ledger`（紀錄表）、`accounting`（會計模組），或 `untracked`（程式第一次用到時自己建的，沒有 migration）。
- `accounting[]`：會計模組那套 migration 的狀態。
- `backups[]`：最近 5 份套用前自動備份。

同樣的報告也可以在容器裡跑：`php /tools/migrate.php check`（有問題時 exit 1）。
API 不能執行 migration。套用只會在部署時自動跑，或由有主機權限的人手動跑 `apply`。

## 新增一個 migration

1. 看 `f-group-mysql/migrations/` 最大的號碼，用下一號，例如 `016-order-memo.sql`。**先 `git pull`**，別人可能已經用掉那個號碼；兩個檔案同號碼時 migrate 會直接報錯擋下來。
2. 寫 SQL，規則：
   - **要能重跑**：用 `CREATE TABLE IF NOT EXISTS`、`ALTER TABLE ... ADD COLUMN IF NOT EXISTS`、`ADD INDEX IF NOT EXISTS`、`DROP ... IF EXISTS`（MariaDB 11.4 都支援）。失敗後重跑才不會卡住。
   - 每個敘述用分號結尾，**分號放在行尾**（runner 是用「行尾分號」切敘述）。不要用 `DELIMITER`、預存程序、trigger 本體。
   - 註解用**整行** `-- `，第一行寫這個檔案在做什麼。
   - 新表加 `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`。有外鍵時，兩邊欄位字元集要一樣。
   - 不要寫 `USE oo_farm_demo`，也不要寫死資料庫名稱。runner 會連到環境變數指定的資料庫。
   - 可以搬資料（`UPDATE`／`INSERT ... SELECT`），但要能重跑，也不要刪掉客戶資料。要刪欄位、刪表、改掉既有資料前，先問專案負責人。
3. **程式要相容新舊兩種 schema**：部署時新程式會先啟動，migration 之後才跑，中間會有幾秒新程式配舊 schema。新欄位先給預設值或允許 NULL，程式讀不到也不要直接爆掉。
4. 在本機跑一次（見下面），再把 SQL 檔和程式**放在同一個 commit 或同一個 PR** 推上去。
5. 推上 main 後到 GitHub 看 commit 狀態 `coolify/deploy`。部署完打 `GET /migrations-api.php`，確認你的檔案是 `health: ok`，而且 `healthy: true`。失敗時請有 ampere／Coolify 權限的人看部署 log。

## 已經上線的檔案不能改

跑過的檔案 checksum 已經記在資料庫裡。改了內容之後，下一次 apply 會報錯 `file changed after it was applied`，後面的 migration 全部不會跑。
**要修改就再加一個新號碼的檔案**。也不要刪除或改名已經跑過的檔案。

## 指令

正式站（在 ampere 上，或 Coolify 的 web 容器 Terminal）：

~~~sh
php /tools/migrate.php status          # 每個檔案的狀態：pending / applied / baseline / started
php /tools/migrate.php apply           # 套用 pending 的檔案（部署時會自動跑）
php /tools/migrate.php retry 016-x.sql # 跑到一半失敗的檔案：改好、清掉做一半的變更後，讓它下次重跑
php /tools/migrate.php resolve 016-x.sql # 跑到一半失敗、已經手動補完：直接標成完成
php /tools/migrate.php baseline 015    # 只在資料庫已經手動跑過這些檔案時用：把 015 以前的登記成已跑，不執行 SQL
~~~

本機 Docker（`compose.yaml`）：

~~~sh
docker compose exec web php /tools/migrate.php status
docker compose exec web php /tools/migrate.php apply
~~~

- 新建的本機資料庫：直接 `apply`，001 起全部會跑一次（已測過，可以從頭跑到最後一號）。
- 本機資料庫是舊的，以前手動匯入過部分 migration，`apply` 報「已存在」的錯：先 `status` 看是哪一個，對照資料庫確認那個檔案的變更真的已經在了，再 `resolve` 那一個，然後繼續 `apply`。最簡單的做法是重建本機資料庫（README 的「重設示範資料」），再 `apply`。
- XAMPP：在 `f-group-mysql` 目錄執行 `php cli/migrate.php apply`，資料庫設定讀 `OO_FARM_DB_CONFIG`（跟網站一樣）。

## 失敗時怎麼辦

`apply` 失敗時，那個檔案會留在 `started` 狀態，之後所有 apply 都會停下來，要人處理：

1. `status` 看是哪個檔案，看錯誤訊息。
2. 檢查資料庫，看那個檔案做到哪裡（MySQL 的 DDL 不能 rollback，前面幾句可能已經生效）。
3. 二選一：
   - SQL 本身寫錯：**檔案還沒成功跑過，可以直接改**。改好、清掉做到一半的東西（SQL 能重跑的話通常不用清），執行 `retry <檔名>`，再推上去重新部署，或直接 `apply`。
   - 已經手動補完：`resolve <檔名>`。
4. 要還原資料：備份在 web 容器 `/db-backups/*-pre-migrate.sql.gz`。ampere 另外每天 04:00 會備份一次。還原正式資料庫前要先跟專案負責人確認。

## 給 AI 的檢查清單

- [ ] 要改 schema → 新增 `migrations/NNN-*.sql`，號碼是 pull 之後的下一號
- [ ] SQL 能重跑（IF NOT EXISTS / IF EXISTS），分號在行尾，沒有 DELIMITER、USE
- [ ] 沒有修改、刪除、改名任何已經存在的 migration 檔
- [ ] 程式在 migration 還沒跑時不會壞
- [ ] 本機 `php /tools/migrate.php apply` 跑過，再跑一次顯示 `up to date`
- [ ] SQL 和用到它的程式放在同一個 commit / PR
- [ ] 沒有手動連進正式資料庫改 schema
- [ ] 部署後 `GET /migrations-api.php` 顯示你的檔案 `health: ok`、`healthy: true`
