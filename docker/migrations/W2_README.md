# W2 問卷開關與設定排版

狀態：本機測試站已更新且使用者已驗收，現在準備正式更新；正式資料庫遷移與部署尚未執行。只控制公開問卷收件，不影響管理者編輯與報到。

## 資料庫變更

新增 weddings.rsvp_enabled tinyint(1) NOT NULL DEFAULT 1，既有婚禮預設開啟。不刪回覆、不改姓名電話比對、不改桌次。新程式必須在遷移後部署；舊程式可在新增欄位後運行，但不會遵守關閉開關。

## 本機示範庫驗收（需使用者確認本機示範環境）

前提：已有 wedding-demo-db、本機 W1 遷移完成；以下命令會改示範庫，不是本次離線測試的一部分。

```powershell
Set-Location 'D:\系統專案\wedding_render_tidb'
docker cp docker/migrations/. wedding-demo-db:/tmp/mig
docker exec wedding-demo-db sh /tmp/mig/w2_apply.sh local
```

完成後按原本本機啟動流程重建應用映像，再由最高權限登入驗收。不要將示範庫連線改指正式庫。

## 離線開關測試

以下只用模擬 PDO，不載入設定、不連資料庫。使用本機已存在的 php:8.3-cli 映像：

```powershell
Set-Location 'D:\系統專案\wedding_render_tidb'
docker run --rm --network none --read-only --cap-drop ALL --security-opt no-new-privileges --mount 'type=bind,source=D:\系統專案\wedding_render_tidb,target=/src,readonly' --workdir /src php:8.3-cli php tests/rsvp_gate_unit.php
```

預期 19 checks passed。此測試不能代替實際 DB／HTTP 驗收。

## 正式變更順序

1. 先依移植計畫的現行流程做同 TSO 備份、隔離還原與核對，使用新的專案外備份目錄。本次封存只是程式備份。
2. 正式庫尚無新欄位時，/chk 掛 `_封存/W2_問卷開關與設定排版修改前_20261025/docker/real`；不要掛已更新的 docker/real。備份成功後才能做下一步。
3. 使用者確認正式資料庫作業後，才在既有 mysql:8.4 用戶端環境（/sql 掛專案 docker 唯讀、/cnf 掛管理連線設定唯讀）執行 `sh /sql/migrations/w2_apply.sh tidb`。腳本拒絕重複遷移，預設開啟。
4. 之後由使用者依既定流程 Git、機密掃描、推送及部署。未做備份核對不要先套 DDL，也不要先部署讀新欄位的程式。
5. 遷移後 /chk 改回 docker/real，驗收以下項目。

## 實際環境待驗收

- 預設開啟，原本填表、姓名電話比對、既有桌次保留均正常。
- 切換需儲存並確認，重新開頁仍是已存狀態；非最高權限、缺少 CSRF 不能改設定。
- 關閉後入口只顯示截止頁；直接呼叫比對／送出也拒絕，無新回覆或賓客異動。
- 關閉前已開表單，關閉儲存成功後再送出仍遭拒絕。
- 並行時以同一婚禮列鎖定順序為界：先取得鎖的送出可以完成；關閉完成後的送出不能寫入。
- 重新開啟可填；既有回覆、QR Code、報到查詢及工作人員報到可用。
- 桌機正常縮放下主要欄位一屏可見；視窗較矮／展開設定／字體放大時可以捲動，內容不得裁切。手機維持單欄自然捲動。
## 2026-10-25 實際 Docker 驗收結果

已在隔離還原副本驗收：W2 整合 34／34、RSVP 38／38、登入權限 52／52、限速 31／31、設定 31／31、實際 Docker 畫面 11／11，共 197 項全過；10 表遷移前後原資料核對及重複遷移防護也通過。詳見修改執行討論紀錄。

這次未更新原 wedding-app 或原 wedding-demo-db；測試容器及網路已移除，測試映像 wedding-app:w2-test 與專案外示範備份保留。原 localhost:8080 仍是舊版。正式 TiDB 尚未遷移。

保存的 tests/w2_clone_prepare.php 僅用於空 root 密碼、無對外資料庫連接埠的全新隔離副本，不能拿來對原示範庫或正式庫執行。它以測試網站環境參數建立副本網站帳號並記錄遷移前指紋。tests/w2_docker_smoke.php 必須以 www-data 執行，並確認 testing／wedding-demo-db／wedding_demo、推播關閉及副本基準檔；會建立並清理臨時帳號與賓客、恢復開關，驗證後核對全部資料列。測試用檔案不進部署映像。

## 最新狀態（使用者 2026-10-25 確認本機完成）

原本 localhost:8080 已更新，正式 TiDB 尚未新增 rsvp_enabled。本機修改前後備份及還原核對完成，使用者已確認可進入正式程式更新準備。正式候選檔與完整上線步驟在 _封存/W2_正式更新候選_20261025/。本節取代先前『本機仍是舊版』的歷史狀態。
