#!/usr/bin/env bash
# LINE 語音匯入的離線測試：一次性 MariaDB + PHP 容器，假 LINE 內容 API 與假 Whisper（不下載、不執行模型）。
# 用法：tests/line-audio-local.sh [PHP 映像，需含 pdo_mysql；預設先 build 本專案 Dockerfile]
set -euo pipefail
cd "$(dirname "$0")/.."
root=$(pwd)
tag=oo-farm-line-audio-test-$$
image=${1:-}
if [ -z "$image" ]; then image=$tag-php; docker build -q -t "$image" . >/dev/null; fi
cleanup() { docker rm -f "$tag-db" "$tag-app" "$tag-s3" >/dev/null 2>&1 || true; docker network rm "$tag" >/dev/null 2>&1 || true; }
trap cleanup EXIT
docker network create "$tag" >/dev/null
docker run -d --name "$tag-db" --network "$tag" \
  -e MARIADB_DATABASE=oo_farm_demo -e MARIADB_USER=oo_farm -e MARIADB_PASSWORD=test -e MARIADB_RANDOM_ROOT_PASSWORD=1 \
  -v "$root/F組_模擬資料集/mysql/OO農產_phpMyAdmin_擴充模擬資料.sql:/docker-entrypoint-initdb.d/01-master.sql:ro" \
  -v "$root/f-group-mysql/shipments.sql:/docker-entrypoint-initdb.d/02-shipments.sql:ro" \
  -v "$root/f-group-mysql/receipts.sql:/docker-entrypoint-initdb.d/03-receipts.sql:ro" \
  -v "$root/datasets/customer-needs-50/01-customers.sql:/docker-entrypoint-initdb.d/04-customers.sql:ro" \
  -v "$root/datasets/customer-needs-50/02-pending-orders.sql:/docker-entrypoint-initdb.d/05-orders.sql:ro" \
  -v "$root/f-group-mysql/line-inbox.sql:/docker-entrypoint-initdb.d/06-line-inbox.sql:ro" \
  -v "$root/f-group-mysql/phone-inbox.sql:/docker-entrypoint-initdb.d/07-phone-inbox.sql:ro" \
  -v "$root/f-group-mysql/line-audio-jobs.sql:/docker-entrypoint-initdb.d/08-line-audio-jobs.sql:ro" \
  -v "$root/f-group-mysql/migrations/001-fax-recognition.sql:/docker-entrypoint-initdb.d/09-fax-001.sql:ro" \
  -v "$root/f-group-mysql/migrations/002-fax-review.sql:/docker-entrypoint-initdb.d/10-fax-002.sql:ro" \
  -v "$root/f-group-mysql/migrations/003-fax-pending-orders.sql:/docker-entrypoint-initdb.d/11-fax-003.sql:ro" \
  -v "$root/f-group-mysql/migrations/005-fax-manual-review.sql:/docker-entrypoint-initdb.d/12-fax-005.sql:ro" \
  -v "$root/f-group-mysql/line-file-jobs.sql:/docker-entrypoint-initdb.d/13-line-file-jobs.sql:ro" \
  mariadb:11.4 >/dev/null
docker run -d --name "$tag-s3" --network "$tag" -e MINIO_ROOT_USER=testadmin -e MINIO_ROOT_PASSWORD=testpassword \
  pgsty/silo:RELEASE.2026-10-15T00-00-00Z server /data >/dev/null
for _ in $(seq 60); do
  docker exec "$tag-db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 && break; sleep 2
done
for _ in $(seq 30); do docker exec "$tag-s3" mc ready local >/dev/null 2>&1 && break; sleep 1; done
docker exec "$tag-s3" sh -c 'mc alias set t http://127.0.0.1:9000 testadmin testpassword >/dev/null && mc mb t/oo-farm >/dev/null'
docker run -d --name "$tag-app" --network "$tag" \
  -e OO_FARM_S3_ENDPOINT="http://$tag-s3:9000" -e OO_FARM_S3_BUCKET=oo-farm \
  -e OO_FARM_S3_ACCESS_KEY=testadmin -e OO_FARM_S3_SECRET_KEY=testpassword \
  -e OO_FARM_DB_DSN="mysql:host=$tag-db;dbname=oo_farm_demo;charset=utf8mb4" -e OO_FARM_DB_USER=oo_farm -e OO_FARM_DB_PASSWORD=test \
  -e OO_FARM_LOCAL_HOST=127.0.0.1:8787 -e OO_FARM_LINE_CHANNEL_SECRET=test-channel-secret -e OO_FARM_FAX_ENABLED=1 \
  -e OO_FARM_LINE_CHANNEL_ACCESS_TOKEN=test-access-token -e OO_FARM_LINE_DATA_API=http://127.0.0.1:9090 -e OO_FARM_LINE_API=http://127.0.0.1:9090 \
  -e OO_FARM_WHISPER_URL=http://127.0.0.1:9090/inference \
  -e WEBHOOK_URL=http://127.0.0.1:8080/line-webhook.php -e STUB_LOG=/tmp/line-audio-stub-calls.log \
  -v "$root/f-group-mysql/public:/srv/workbench/public:ro" -v "$root/f-group-mysql/lib:/srv/workbench/lib:ro" -v "$root/f-group-mysql/cli:/tools:ro" \
  -v "$root/datasets:/datasets:ro" -v "$root/tests:/tests:ro" -v "$root/f-group-mysql/migrations:/migrations:ro" \
  "$image" sh -c 'php -S 127.0.0.1:9090 /tests/line-audio-stub-router.php >/dev/null 2>&1 & exec php -d display_errors=0 -S 127.0.0.1:8080 -t /srv/workbench/public' >/dev/null
sleep 2
docker exec "$tag-app" php /tests/line-audio-local.php
docker exec "$tag-app" php /tests/line-file-local.php
# 重構後的電話錄音 CLI 仍可匯入（共用 phone-audio-lib.php），重跑讀回同一筆草稿
first=$(docker exec -i "$tag-app" php /tools/import-phone-audio.php 2026-12-07 < datasets/voice-demo/phone-order-test.wav)
again=$(docker exec -i "$tag-app" php /tools/import-phone-audio.php 2026-12-07 < datasets/voice-demo/phone-order-test.wav)
echo "$first" | grep -q '"existing":false' && echo "$first" | grep -q '"customer_id":"C21"' && echo "PASS 電話錄音 CLI 匯入" || { echo "FAIL 電話錄音 CLI：$first"; exit 1; }
echo "$again" | grep -q '"existing":true' && echo "PASS 電話錄音 CLI 重跑讀回原草稿" || { echo "FAIL 重跑：$again"; exit 1; }
key=$(echo "$first" | grep -o '"source_id":"SRC-PHONE-[a-f0-9]*"' | cut -d'"' -f4)
docker exec "$tag-s3" sh -c "mc stat t/oo-farm/voice/phone/$key >/dev/null" && echo "PASS 電話錄音原檔存進 MinIO" || { echo "FAIL 電話錄音沒存進 MinIO"; exit 1; }
# 傳真測試單的模擬庫存（datasets/fax-demo）：套用前不夠、套用後五張單都能預留
docker exec "$tag-app" php /tests/fax-demo-stock.php
# LINE／電話多品項訂單：自動帶入、整單預留、整單出貨、舊資料庫自動升級
docker exec "$tag-app" php /tests/multi-item-order.php
# 傳真訂單：整單預留、取消、單品項與多品項出貨、改單重新送出
docker exec "$tag-app" php /tests/fax-order-flow.php
docker exec "$tag-app" php /tests/inbox-dismiss.php
# LINE 帳號自動對應客戶：加好友綁定、工作台記住、改對應／解除綁定
docker exec "$tag-app" php /tests/line-customer-links.php
# LINE 好友名稱：webhook 抓顯示名稱、工作台帶出
docker exec "$tag-app" php /tests/line-profile-names.php
# 接單待辦關鍵字過濾
docker exec "$tag-app" php /tests/inbox-filter.php
# 語音／LINE 文字擷取（單品項、多品項），不需資料庫
docker run --rm -v "$root:/w:ro" -w /w "$image" php tests/voice-order-fields.php
# 品名有多種規格、訊息沒寫規格（小徑焗飯 高麗菜5箱→改4箱）：帶候選規格、不猜；補規格後定下
docker run --rm -v "$root:/w:ro" -w /w "$image" php tests/spec-candidates.php
# 圖文選單「價目表」：reply 價目表圖片＋說明（假 LINE）
docker exec "$tag-app" php /tests/line-price-list.php
# 群發邀請既有好友綁定客戶：broadcast、10 分鐘防重複、錯誤翻譯、7 天內精準店名綁定
docker exec "$tag-app" php /tests/line-broadcast.php

# 訂購回覆、預留後通知、持久化編號、重試與隱私
docker exec "$tag-app" php /tests/order-notify.php

# LINE 語音訂單：轉寫後 push 辨識內容、回「確認」、預留後推訂單編號（同文字訂單）；無 LINE 的電話單／示範單不推
docker exec "$tag-app" php /tests/voice-order-notify.php

# 第二階段：LINE 回覆辨識內容／確認、連續訊息合併、送貨地址、付款條件、收款帳戶、月銷售
docker exec "$tag-app" php /tests/phase2-drafts.php

# 虛構送貨地址 seed（migrations/016，不覆蓋既有地址、可重跑）＋綁定的 LINE 帳號自動帶入預設地址
docker exec "$tag-app" php /tests/virtual-addresses.php

# 進貨入庫用的虛構供應商（migrations/018，帳務表不存在時不動作、不覆蓋、可重跑；範例標籤 SUP-01 都存在）
docker exec "$tag-app" php /tests/demo-suppliers.php

# 交易售價預設用價目表、批次補鎖、出貨前自動鎖、模擬進價（migrations/019）；測試內暫時套帳務表，結束移除
docker exec "$tag-app" php /tests/default-pricing.php

# 訂單編號全部改成 客戶代碼-接單日-流水號：預覽、執行、依建立時間、舊號查詢、可重跑（放最後，會重編全部訂單）
docker exec "$tag-app" php /tests/order-renumber.php
