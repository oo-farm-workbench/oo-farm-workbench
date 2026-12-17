-- 接單待辦「刪除」按鈕：LINE／電話來源只標記 dismissed_at，不刪原始資料。
-- api.php 第一次刪除時會自動補這兩個欄位；想先手動建立也可以跑這支（已存在會報 Duplicate column，可忽略）。
ALTER TABLE line_inbox ADD COLUMN dismissed_at DATETIME NULL DEFAULT NULL;
ALTER TABLE phone_inbox ADD COLUMN dismissed_at DATETIME NULL DEFAULT NULL;
