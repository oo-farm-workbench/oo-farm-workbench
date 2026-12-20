-- 進貨入庫用的虛構供應商（yy 2026-12-20 16:48：帳務模組開啟後 acc_suppliers 沒資料，進貨入庫選不到供應商、無法入庫）。
-- acc_suppliers 屬於帳務模組（migrations/accounting/001）；這裡只在表已存在時寫入，帳務沒開的資料庫不會有任何變化。
-- 不放進 migrations/accounting：那邊是固定清單＋只放 DDL，新增檔案會要求先關閉帳務才能升級。
-- SUP-01 沿用 F組_模擬資料集/01_master_data.json 與範例進貨標籤（label-5kg、label-3kg、label-sku-017～048 都印「供應商 SUP-01」）。
-- 其餘名稱皆為虛構（名稱後綴「（虛構）」畫面會自動去掉）。INSERT IGNORE：已有同編號不覆蓋；整份可重跑。
SET @oo_demo_suppliers_sql = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'acc_suppliers') = 1, 'INSERT IGNORE INTO acc_suppliers (supplier_id, display_name, active, is_simulated) VALUES (''SUP-01'', ''晨田農產（虛構）'', TRUE, TRUE), (''SUP-02'', ''西螺晨露蔬菜合作社（虛構）'', TRUE, TRUE), (''SUP-03'', ''溪州青畦果菜產銷班（虛構）'', TRUE, TRUE), (''SUP-04'', ''九如蕉風果園（虛構）'', TRUE, TRUE), (''SUP-05'', ''三星蔥香產銷班（虛構）'', TRUE, TRUE), (''SUP-06'', ''池上穗光有機農場（虛構）'', TRUE, TRUE)', 'DO 0');
PREPARE oo_demo_suppliers FROM @oo_demo_suppliers_sql;
EXECUTE oo_demo_suppliers;
DEALLOCATE PREPARE oo_demo_suppliers;
