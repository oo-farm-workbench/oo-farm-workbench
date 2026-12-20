# AGENTS.md

給在這個 repo 工作的 AI（Codex、Claude Code、OpenClaw 等）看的規則。

## 資料庫

- **改資料庫結構前，先讀 [docs/db-migrations.md](docs/db-migrations.md)**。新增 `f-group-mysql/migrations/NNN-*.sql`（pull 之後的下一號），推上 main 後 Coolify 部署時會自動套用。
- 不要手動改正式資料庫，也不要修改、刪除、改名已經存在的 migration 檔。要改就再加一個新號碼的檔案。
- **查資料庫目前狀態**：`GET https://line-bot.nycu.site/migrations-api.php`（本機：`http://127.0.0.1:8787/migrations-api.php`），只讀 JSON。
  - 先看 `healthy`，再看每個 `migrations[]` 的 `health`：`ok`／`pending`／`failed`／`drift`／`changed`／`orphan`。
  - `checks[]` 列出這個檔案建的表、欄位、索引，以及它們現在在不在。
  - `other_tables[]` 裡 `source: untracked` 的表沒有 migration。
- 開始動 schema 前先打一次這個 API 看現況。部署後再打一次，確認新檔案是 `health: ok`。這個 API 不能執行 migration。

## 部署

- 正式站部署設定在 `compose.coolify.yaml`，本機開發用 `compose.yaml`。
