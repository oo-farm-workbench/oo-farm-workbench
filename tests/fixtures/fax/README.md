# Synthetic fax fixtures

These fixtures were synthesized for local development and are not customer records.
They cover text and scanned PDF, PNG, JPEG, incomplete/blurred content and document instructions.
The test order payloads and replay provenance are generated separately. PDF or image bytes do not represent an AI provider call.

## 餐廳傳真

檔名採用「訂購方_訂單日期.pdf」。工作台依 PDF 內容比對舊範例，保留原始檔名紀錄。更新範例內容時，請同步更新 `faxDisplayName` 的 SHA-256 對照表。
