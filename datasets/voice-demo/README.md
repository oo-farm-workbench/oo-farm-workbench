# 電話錄音匯入示範

[測試錄音 WAV](phone-order-test.wav)是以語音合成製作的虛擬電話訂單。測試內容為「客戶代碼 C21，明天請送菠菜，六公斤裝，兩箱」。

在 Windows 啟動 Docker Desktop，安裝 Node.js 後，在儲存庫根目錄開啟 PowerShell：

~~~powershell
.\scripts\start-local.ps1 -WithSql -WithVoice
node scripts/import-phone-audio.cjs "datasets/voice-demo/phone-order-test.wav" 2026-12-07
~~~

匯入會直接讀取本機檔案，將逐字稿與擷取欄位寫入 `phone_inbox`。可從 [phpMyAdmin 的電話草稿表](http://127.0.0.1:8789/index.php?route=/sql&db=oo_farm_demo&table=phone_inbox&pos=0) 或[工作台的待覆核清單](http://127.0.0.1:8787/#orders)核對。應以模擬錄音日 2026 年 12 月 7 日換算「明天」。

| 欄位 | 預期結果 |
|---|---|
| 客戶 | C21 晨霧蒸飯所 |
| 商品規格 | SKU-017 菠菜，6 公斤／箱 |
| 訂購數量 | 2 箱 |
| 交貨日期 | 2026-12-08 |

匯入只會建立草稿。使用同一檔案與日期再匯入，會讀回同一筆草稿。若語音輸出有異，請對照逐字稿核對資料。
