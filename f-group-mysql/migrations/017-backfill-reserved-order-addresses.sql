-- 已預留但沒有存送貨地址的 6 筆舊訂單（地址功能上線前預留的），補上該客戶的預設地址快照（yy 2026-12-20 15:05 決定）。
-- 只動列出的訂單、只在地址還是空的時候寫入；已有地址的訂單不動。整份可重跑；其他資料庫沒有這些訂單就不會有變化。
-- 傳真單（C17 三筆 SRC-FAX）不在範圍內，揀貨出貨畫面仍顯示客戶預設地址。
UPDATE orders o JOIN customer_addresses a ON a.customer_id = o.customer_id AND a.is_default = 1 SET o.delivery_address_id = a.address_id, o.delivery_address = a.address WHERE o.status = 'reserved' AND o.delivery_address IS NULL AND o.delivery_address_id IS NULL AND o.order_id IN ('ORD-SRC-LINE-ef0c8e628ca2415a55b1170566', 'ORD-SRC-DEMO-03', 'ORD-SRC-DEMO-05', 'ORD-SRC-LINE-f3d82241e447ccc90d0cddaa0b', 'ORD-SRC-LINE-38b72ae2381b1bce7ba9cdc7e3', 'ORD-SRC-LINE-13f8eaa3a98ee748e56b36002a');
