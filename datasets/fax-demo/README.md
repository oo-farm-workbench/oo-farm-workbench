# 傳真測試單的模擬庫存

`tests/fixtures/fax/` 的五張模擬餐廳傳真（禾日小館、青禾廚房、木棉食堂、小丘餐桌、稻香便當）合計需要
高麗菜 30 kg、小白菜 11 kg、青江菜 12 kg、菠菜 18 kg、柳橙 15 kg。
種子資料（`F組_模擬資料集/mysql/`）的 SKU-A／SKU-C／SKU-D 不夠，五張單無法全部預留。

- `orders.json`：五張傳真的內容（人工抄錄）與模糊配對的建議客戶。
- `stock-topup.sql`：把相關 SKU 的現有量補到下限，可重複執行。

套用（本機 compose）：

```sh
docker compose exec -T db sh -c 'mariadb -uoo_farm -p"$MARIADB_PASSWORD" oo_farm_demo' < datasets/fax-demo/stock-topup.sql
```

正式站（Coolify 的 oo-farm-db）請從資料庫終端機或 phpMyAdmin 執行同一份 SQL。

> 跑 `F組_模擬資料集/05_acceptance_scenarios.json` 的驗收案例前不要套用：那些案例以種子庫存為前提。

測試：`tests/line-audio-local.sh` 最後會跑 `tests/fax-demo-stock.php`，確認套用前不夠、套用後五張單的需求都在可用量內。
