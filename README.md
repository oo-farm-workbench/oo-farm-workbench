# 餐飲採購與庫存管理農產工作台

XAMPP 本機原型，包含訂單覆核、進貨入庫、掃碼出貨和庫存查詢。

## 下載原始碼

下載 [oo-farm-workbench-source.zip](./oo-farm-workbench-source.zip) 後解壓縮，即可取得完整程式碼、模擬資料與條碼標籤。

## 本機安裝

1. 啟動 XAMPP 的 Apache 和 MySQL Database。
2. 在 phpMyAdmin 建立空的 oo_farm_demo 資料庫，依序匯入 F組_模擬資料集/mysql 內的擴充 SQL、f-group-mysql/shipments.sql 和 f-group-mysql/receipts.sql。
3. 將 f-group-mysql/public 的檔案放進 XAMPP htdocs/oo-farm，並以 f-group-mysql/xampp-api.php 作為該目錄的 api.php。
4. 在 XAMPP 的 etc 目錄建立 oo-farm-db.php，回傳含 dsn、user、password 的 PHP 陣列。DSN 使用 XAMPP 的 MySQL socket 及 oo_farm_demo。帳號需要該資料庫的查詢權限、訂單和明細的新增與更新權限、products.on_hand_kg 的更新權限，以及 shipments、receipts 的新增權限。請將設定檔保留在網站目錄外。
5. 開啟 http://localhost/oo-farm/ 。

資料集內含模擬訂單、條碼標籤與 AI 驗收案例。
