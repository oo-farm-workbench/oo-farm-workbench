#!/usr/bin/env bash
# macOS / Linux 啟動腳本：沒有 .env 時自動產生隨機資料庫密碼，再啟動 Docker Compose。
# 用法：./scripts/start-local.sh [--with-sql]
#   --with-sql  一併啟動 phpMyAdmin（db-tools profile）
set -euo pipefail
cd "$(dirname "$0")/.."

profiles=()
for arg in "$@"; do
  case "$arg" in
    --with-sql) profiles+=(--profile db-tools) ;;
    -h|--help) sed -n '2,4p' "$0"; exit 0 ;;
    *) echo "未知參數：$arg（可用 --with-sql）" >&2; exit 2 ;;
  esac
done

if [ -z "${OO_FARM_DB_PASSWORD:-}" ] && [ ! -f .env ]; then
  if command -v openssl >/dev/null 2>&1; then
    password=$(openssl rand -hex 24)
  else
    password=$(LC_ALL=C tr -dc 'A-Za-z0-9' </dev/urandom | head -c 48)
  fi
  umask 077
  {
    echo "OO_FARM_DB_PASSWORD=$password"
    echo "OO_FARM_PORT=8787"
    echo "OO_FARM_PMA_PORT=8789"
  } > .env
  echo "已建立 .env（隨機資料庫密碼）。"
fi

if ! docker compose ${profiles[@]+"${profiles[@]}"} up -d --build --wait; then
  echo "Docker Compose 無法啟動工作台。請確認 Docker Desktop（或 Docker Engine）正在執行，並查看上方輸出。" >&2
  exit 1
fi
port=$(docker compose port web 8080 | awk -F: '{print $NF}')
echo "工作台：http://127.0.0.1:${port}/  （也可用 http://localhost:${port}/）"
if [ ${#profiles[@]} -gt 0 ]; then
  pma=$(docker compose --profile db-tools port phpmyadmin 80 | awk -F: '{print $NF}')
  echo "phpMyAdmin：http://127.0.0.1:${pma}/"
fi
