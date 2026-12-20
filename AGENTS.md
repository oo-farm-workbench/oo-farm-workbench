# AGENTS.md

給在這個 repo 工作的 AI（Codex、Claude Code、OpenClaw 等）看的規則。

- **改資料庫結構前，先讀 [docs/db-migrations.md](docs/db-migrations.md)**。新增 `f-group-mysql/migrations/NNN-*.sql`，推上 main 後 Coolify 部署時會自動套用。不要手動改正式資料庫，也不要修改已經存在的 migration 檔。
- 正式站部署設定在 `compose.coolify.yaml`，本機開發用 `compose.yaml`。
