-- 傳真測試單（tests/fixtures/fax 的五張模擬餐廳傳真，內容見 orders.json）需要的模擬庫存。
-- 五張單合計：高麗菜 5 kg／箱 6 箱（30 kg）、小白菜 1 kg／袋 11 袋（11 kg）、青江菜 2 kg／袋 6 袋（12 kg）、
-- 菠菜 6 kg／箱 3 箱（18 kg）、柳橙 5 kg／箱 3 箱（15 kg）。
-- 種子只有 SKU-A 20 kg、SKU-C 10 kg、SKU-D 8 kg，五張單無法全部預留；這裡把現有量補到下限（另留給 LINE／電話示範單）。
-- 可重複執行：GREATEST 只補到下限，不會重複累加。
-- 注意：F組_模擬資料集/05_acceptance_scenarios.json 的案例以種子庫存為前提（例如 SKU-A 現有 20 kg），
-- 跑那些驗收案例前請用乾淨的資料庫，不要先套這個檔。這個檔不在 compose.yaml 的預設初始化清單中。
SET NAMES utf8mb4;
UPDATE products SET on_hand_kg = GREATEST(on_hand_kg, 50.000) WHERE sku_id = 'SKU-A';
UPDATE products SET on_hand_kg = GREATEST(on_hand_kg, 30.000) WHERE sku_id = 'SKU-C';
UPDATE products SET on_hand_kg = GREATEST(on_hand_kg, 30.000) WHERE sku_id = 'SKU-D';
UPDATE products SET on_hand_kg = GREATEST(on_hand_kg, 40.000) WHERE sku_id = 'SKU-017';
UPDATE products SET on_hand_kg = GREATEST(on_hand_kg, 40.000) WHERE sku_id = 'SKU-N';
