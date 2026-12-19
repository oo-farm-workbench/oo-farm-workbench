# ACC-8D 課堂展示版部署與驗收

本版只用於受限制的課堂展示及純模擬資料。由管理者限制工作台入口，例如校內私網或限制來源的網段。公開 LINE webhook 仍使用原有驗簽並可單獨轉接。工作台、帳務 API 及附件入口留在受限制的路由，反向代理應建立 HTTPS，並由代理設定可信的轉送協定。操作人、核准人及責任人為業務標記，未經身分驗證，未指派即保持未指派。

## 最少的 Coolify 設定

在原 Web 與 worker 的 MariaDB、MinIO、LINE 和 Gemini 設定正確的前提下，新增下列三項。兩項功能可各自啟用。Compose 直接將 `OO_FARM_DB_NAME` 對應到帳務和摘要的 schema 選項，預設 `oo_farm_demo`。若省略金鑰，摘要維持規則統計。若沒有設定既有 `OO_FARM_LOCAL_HOST` 的展示域名，遠端 Host 檢查會拒絕請求。

| 變數 | 預設 | 啟用時 |
|---|---|---|
| `OO_FARM_DEMO_MODE` | `0` | 確認資料都是模擬且入口受限，設為 `1` |
| `OO_FARM_ACCOUNTING_ENABLED` | `0` | 只在資料庫升級、價格與就緒檢查完成後設為 `1` |
| `OO_FARM_DAILY_BRIEF_ENABLED` | `0` | 受限 HTTPS 展示站可設為 `1` |

沿用 `OO_FARM_GEMINI_API_KEY` 和 `OO_FARM_AI_CONFIG`。摘要最多每日 20 次、每分鐘 2 次，快取 10 分鐘。共用總額度會保留傳真每分鐘一個名額及每日預設 5 次，可用 `OO_FARM_DAILY_BRIEF_FAX_RESERVE_PER_DAY` 調整既有專案的保留量。維持一個使用持久化卷的 Web 實例。XAMPP 仍可使用原本的本機站外金鑰與開關。

## 資料庫升級與價格初始化

1. 確認分支、Coolify 的推送觸發與目標 schema。備份資料庫、MinIO 私有附件及設定，先驗證隔離還原。核對既有核心 Migration 001、002、003、005～013，僅補缺少的核心檔。維持兩個功能開關為 0，確認原工作台仍可操作。
2. 在同版容器的管理者維護環境，使用經核准的 DDL 帳號及正確連線，替換 `DEMO_SCHEMA` 為實際 schema，再依序執行。升級工具固定套用 `accounting/001 → 002 → 003`，以 checksum 與 ledger 防止重跑。中途失敗、遇到未登記帳務表或 schema 不符時，先查明現況。

```sh
php /tools/migrate-accounting.php status DEMO_SCHEMA
php /tools/migrate-accounting.php apply DEMO_SCHEMA
```

3. 把同版維護環境的 `OO_FARM_DEMO_MODE` 開成 `1`，保持目標 schema 綁定。先預覽，再由管理者決定是否寫入初始價格。這一步只需帳務價格表的必要讀寫權限與商品讀取／交易鎖權限。

```sh
php /tools/init-accounting-prices.php dry-run DEMO_SCHEMA
php /tools/init-accounting-prices.php apply DEMO_SCHEMA
```

工具使用既有核准清單來核對 SKU、名稱、類別、規格、來源單位、換算重量及計價基礎，**初始金額取自目標庫的 `products.unit_price`**。任何已有版本的商品整項略過，包括未生效的版本。缺價、零價、包裝不符及未知基礎列入人工檢查。供應商與採購成本另依實際展示情境輸入，工具不建立帳款、交易或採購成本。重跑不會新增重複版本。只有當操作人能確認上游 `unit_price` 是同一計價基礎的商品售價時才執行 apply。

4. 帳務開關設為 1 前，先用同一 schema 和應用帳號在候選啟用條件下執行 `php /tools/check-accounting-readiness.php`。開啟經核准的功能並重建容器。既有預留但缺價的訂單須人工補確認。透過展示站驗收 LINE、電話、傳真、出入庫、帳務 CSV 和每日摘要的規則回退。
5. 若已有新的示範過帳且必須回復，先停止對應交易寫入，保存新帳務和附件供核對。只切換功能開關卻讓物流繼續寫入，可能漏過帳。保留本機 `78f65da` 作為程式還原基準。

## 推送與 SRS 範圍

Coolify 過去在 main 更新後觸發正式服務部署。主版推送可能重新建立 Web 和 worker。先確認管理者已安排維護窗、受限制入口、備份、schema 與功能開關。未啟用兩項功能時，隔離測試已確認既有流程可用。此版未在真正的 Docker／Coolify 或正式資料庫實跑。

期中 SRS 的 **NFR-02／NAC-02** 角色與單據級授權、申請人與核准人分離仍未實作。**NFR-04／NAC-04** 的 AI 資料最小化保留，依個別身分控制附件及訂單的部分未實作。**FR-13／AI-02／AC-13** 可在共同展示資料範圍驗收摘要、追溯及空資料， 個別使用者的 授權範圍仍未驗收。NFR-07 的責任人是作業標記，未建立可信員工指派。課堂展示通過不代表上述正式權限需求已滿足。
