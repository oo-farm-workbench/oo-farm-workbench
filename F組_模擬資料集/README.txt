F組餐飲採購與庫存管理模擬資料集 v1.6

所有客戶、供應商、單據、事件 ID 和測試條碼均為模擬資料。
一、期中報告驗收資料
先讀 01_master_data.json。02_inbox_demo.json 的 sources 提供模擬 LINE、電話與傳真接單資料。
傳真附件的路徑以本資料夾為準。

二、附件與操作結果
06_attachment_cases.json 記錄每張附件的檔案路徑、用途與預期結果。
在本機工作台的「揀貨出貨」選一張已預留的訂單，再拍攝或上傳出貨佐證照片。
照片中的條碼用於核對訂單品項；掃描結果不會改寫訂單。
attachments/label-5kg.png：CASE14-A，辨識為高麗菜 5 kg／箱（SKU-A）。
attachments/label-3kg.png：CASE14-B，辨識為高麗菜 3 kg／箱（SKU-B）。
attachments/label-blurry.png：模糊情境。圖片可開啟，應顯示讀不到條碼。
attachments/fax-001.png：模擬傳真訂購單。在左側傳真待辦查看附件；圖片只有文字。
原有四張圖已使用 Chrome 實際上傳驗證。手機相機仍待實機驗證。
新增 10 張蔬果標籤，已印上模擬批次，請用載入擴充商品主檔的工作台掃描。
attachments/label-tomato.png：番茄 3 kg／箱（CASE14-G）。
attachments/label-cucumber.png：小黃瓜 2 kg／袋（CASE14-H）。
attachments/label-baby-corn.png：玉米筍 1 kg／袋（CASE14-I）。
attachments/label-sweet-potato.png：地瓜 5 kg／箱（CASE14-J）。
attachments/label-banana.png：香蕉 5 kg／箱（CASE14-K）。
attachments/label-guava.png：芭樂 3 kg／箱（CASE14-L）。
attachments/label-pineapple.png：鳳梨 6 kg／箱（CASE14-M）。
attachments/label-orange.png：柳橙 5 kg／箱（CASE14-N）。
attachments/label-dragon-fruit.png：紅肉火龍果 3 kg／箱（CASE14-O）。
attachments/label-papaya.png：木瓜 4 kg／箱（CASE14-P）。

三、AI 擷取與流程驗收
AC-03：03_ac03_inputs.json 是輸入，04_ac03_expected.json 是答案與計分欄位。
以 sample_id 對照。完整 40 筆每筆單品項，待確認 20 筆只計攔截。
issue_codes 是案例的主要分類，不要求系統輸出相同代碼。
日期固定以 Asia/Taipei 的 received_at 解析，年份省略案例進待確認。
先使用原有 12 筆開發範例調整提示詞，正式驗收前由組員獨立複核此 60 筆與主檔，
確認後固定版本與 SHA256。驗收時只把輸入和主檔交給模型。
模型準確率與實際掃碼相容性仍須在你們的系統與手機實測。

05_acceptance_scenarios.json 是手動測試腳本，各案例獨立重置庫存。
05 涵蓋報告第 26 至 27 頁的核心功能 AC-01 至 AC-12，以及第 28 頁 NAC-01。
個別案例的起始庫存與預留優先於主檔預設值，請在執行前設定相應條件。
AC-13 為選配，AC-P01 屬第二階段，本雛形依第一階段核心流程整理。
05 中的預期結果用於後續系統驗收。

四、phpMyAdmin 擴充資料
mysql/OO農產_phpMyAdmin_擴充模擬資料.sql 包含 48 個蔬果商品規格（26 筆蔬菜、
22 筆水果）、20 筆模擬客戶、240 筆初始訂單及 707 筆訂單明細。
在 phpMyAdmin 建立新的空資料庫，選取後從「匯入」上傳 SQL。
匯入後可從 products、customers、orders、order_lines 瀏覽資料，
也可從 inventory_availability 查現有量、預留量與可用量。
SQL 使用擴充商品主檔。AC-03 驗收使用本資料夾的 01 至 04 JSON，依各檔版本搭配使用。

補充標籤：青江菜 CASE14-C、小白菜 CASE14-D、白蘿蔔 CASE14-E、紅蘿蔔 CASE14-F。
揀貨出貨的「下載商品範例標籤」可取得 16 種商品標籤。
