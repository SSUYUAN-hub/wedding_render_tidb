# 家庭相簿工具與 GA2 本機驗收

已提供家庭登入／授權瀏覽／照片檢視／單張原圖下載確認，以及既有管理員使用的相簿、照片上傳與刪除、家庭成員／權限管理。GA2目前僅在獨立本機驗收站提供20張樣本，未部署正式站。原圖完全保留，批次工具匯入仍為draft、不自動授權。全相簿／自選ZIP依原規劃屬P1，尚未實作。第1至9節為GA1工具與歷史驗證，第10節為目前驗收方式。

## 本次已完成的本機驗證

- 原始目錄：`D:\115-12-06-婚禮照片`。兩個分類各 10 張已完成縮圖／預覽、60 個物件的真實私有 R2 上傳與網站唯讀金鑰核對。重跑量測為零 PUT，物件 ETag／大小／修改時間保持不變。
- 現行q95樣本產物：`C:\Users\思遠\AppData\Local\Temp\wedding-gallery-q95-sample-20261212\manifest.jsonl`。原圖路徑仍指向原目錄，不複製／覆寫來源。舊v1樣本另保留在`wedding-gallery-ga1-sample-20261212`，不可混用成同一規格。
- 使用者已於2026-12-12確認採用 `webp-v2-400q80-fullq95`：400 px／WebP quality 80 縮圖、原始尺寸／quality 95 預覽；先 EXIF 轉正、必要時轉 sRGB，衍生圖移除 metadata。預覽不縮小、不放大；q95仍為有損壓縮，原圖位元組保持不變。
- 舊版 `webp-v1-400q80-2400q90` 仍可驗證與讀取，新產物另用v2 key；不覆寫或自動清除舊物件。已有資料庫紀錄若仍指向v1，不能用一般重複匯入直接換版，須另行規劃明確的預覽升級；目前20張只曾匯入拋棄式測試庫。
- Python：重複內容、EXIF 方向、metadata 清理、不放大、原圖一致、重跑、來源改變、遠端衝突、中斷恢復、dry-run 無網路。
- PHP／MariaDB：交易回滾、三版本檢查、重複匯入、隱藏狀態不被重開、範圍與物件 key 驗證、草稿狀態、SDK 離線簽署，以及遷移／備份查詢。20 張真實樣本 metadata 在儲存介面替身下匯入兩次，仍為 20 筆／兩本草稿。此項為離線驗證；後續真實 R2 驗證另見下方補充。
- 新映像 `wedding-app:ga1` 可建置，PHP 8.3.36／Composer 平台需求通過；既有 auth 52、RSVP 38、ratelimit 31、config 31 項回歸均通過。
- 沒有連線正式 TiDB、執行 Git、部署 Render 或改動原本的 `wedding-app`／`wedding-demo-db`。

## 1. 在本機保存兩組 R2 金鑰

以下腳本只建立缺少的範本；已有設定會保留，不讀取、不覆寫其內容。

```powershell
& {
    $ErrorActionPreference = 'Stop'
    Set-Location -LiteralPath 'D:\系統專案\wedding_render_tidb'
    & .\docker\gallery\setup_local.ps1
}
```

開啟並在自己的電腦填寫：

- `D:\系統專案\wedding_render_tidb_private\gallery\website.env`：網站 Object Read only 金鑰。
- `D:\系統專案\wedding_render_tidb_private\gallery\upload.env`：本機 Object Read & Write 金鑰。

兩份都要填 `R2_ACCOUNT_ID`、`R2_ACCESS_KEY_ID`、`R2_SECRET_ACCESS_KEY`；`R2_BUCKET` 保留 `our-wedding-photos`。Account ID 是 S3 端點 `https://<Account ID>.r2.cloudflarestorage.com` 中 32 字元的那段，不含 https 或網址後綴。保存時用 UTF-8。不要把金鑰貼到聊天、提交 Git 或放進映像。website.env 中的 DB 欄位先保留測試範本，第一個 R2 檢查不連資料庫。

## 2. R2 唯讀連線檢查（不會上傳或匯入）

先啟動 Docker Desktop。檢查只列舉指定桶的相簿前綴，不列印端點、金鑰或照片名稱。

```powershell
& {
    $ErrorActionPreference = 'Stop'
    Set-Location -LiteralPath 'D:\系統專案\wedding_render_tidb'
    & .\docker\gallery\check_local.ps1
}
```

通過應顯示「R2 指定貯體連線與物件列舉檢查通過」。本機如需企業／系統信任 CA，可透過 `-TrustedCAFile` 提供 PEM，工具始終保留 TLS 驗證。本次環境已將公開系統信任憑證匯出至忽略的 tmp，不含私鑰；正式 Render 不使用本機信任憑證。

## 3. 重新產生樣本與上傳預演

本次已安裝隔離 Python 環境於 `tmp/gallery-venv`。新電腦需以 Python 3.12 建立 venv，再安裝 `docker/gallery/requirements.txt`；不要使用機器上舊 PHP 7.3 執行本模組，PHP 工具須用 8.3 映像。

```powershell
& {
    $ErrorActionPreference = 'Stop'
    Set-Location -LiteralPath 'D:\系統專案\wedding_render_tidb'
    $python = Join-Path (Get-Location) 'tmp\gallery-venv\Scripts\python.exe'
    if (-not (Test-Path -LiteralPath $python -PathType Leaf)) { throw '缺少本機 Python venv' }
    & $python docker/gallery/prepare_photos.py --input 'D:\115-12-06-婚禮照片' --output 'D:\GalleryBuild\GA1Q95' --wedding-id 1 --per-album 10
    if ($LASTEXITCODE -ne 0) { throw '照片處理未通過，先查看 prepare-failures.json' }
    & $python docker/gallery/upload_photos.py --manifest 'D:\GalleryBuild\GA1Q95\manifest.jsonl' --dry-run
    if ($LASTEXITCODE -ne 0) { throw '上傳預演未通過' }
}
```

輸出目錄不可位於專案或原始照片資料夾內，兩者也不得互相包含。相簿依來源第一層資料夾分類，檔名排序，每類先取 10 個不同內容的有效檔案。SHA256 在相簿範圍去重；UUID 以 wedding_id／分類名稱／內容決定。移動分類或改分類名稱代表新相簿，不自動搬移已有資料。

失敗清單在產物 `prepare-failures.json`；遇到 HEIC、動畫、超過 80M 像素或 256 MB 等不支援來源，停止並保留既有成功 manifest，不把未完成清單當成完成。不同產物版本的影像若改變，同一路徑不覆寫；需另訂版本及遷移方式。

## 4. 私有 R2 樣本上傳（先完成步驟 2、3）

下列會實際寫入 R2；本批 20 張樣本已執行且通過，重跑會核對既有物件並補缺件。桶維持私有，不開啟 r2.dev 或公開自訂網域。

```powershell
& {
    $ErrorActionPreference = 'Stop'
    Set-Location -LiteralPath 'D:\系統專案\wedding_render_tidb'
    $python = Join-Path (Get-Location) 'tmp\gallery-venv\Scripts\python.exe'
    if (-not (Test-Path -LiteralPath $python -PathType Leaf)) { throw '缺少 Python venv' }
    & $python docker/gallery/upload_photos.py --manifest 'D:\GalleryBuild\GA1Q95\manifest.jsonl' --env-file 'D:\系統專案\wedding_render_tidb_private\gallery\upload.env' --workers 4
    if ($LASTEXITCODE -ne 0) { throw '上傳未全部通過，先核對 manifest.upload.json' }
}
```

每張先核對本機 SHA256。已存在物件核對大小、Content-Type 與 SHA256 metadata；不一致即停止，不覆寫。缺物件用單次條件 PUT 加 Content-MD5，上傳後 HEAD 再核對。預設 4 張並行（最大 8），SDK 最多 4 次嘗試。三物件均完成才把照片 ID 寫入 `manifest.upload.json`。重跑會再驗遠端狀態，不能只相信舊 receipt；PHP 也不憑 receipt 放行。

## 5. 資料庫匯入與正式界線

遷移檔：`docker/migrations/20261212_gallery_schema.sql`；runner：`ga1_apply.sh local|tidb`。新增五表，沒有修改既有業務表；任一新表已存在即拒絕，DDL 部分成功需先核對，不假設可交易回滾。新環境兩份基準 Schema 已同步這五表，不能在已含表的新庫重跑相同遷移。

本批在全新拋棄式資料庫測試，尚未更動使用者本機示範庫。更新原示範庫前要完成其前後備份、保留原容器及映像、核對資料指紋；不能直接用只支援無遷移的 update_local.ps1 更新。正式 TiDB 備份／遷移、Git、Render 仍由使用者依既有流程執行。

`bin/gallery_import.php --manifest <外部清單>` 預設 dry-run：先獨立 HEAD 檢查三版本，完成驗證後開啟資料庫交易，預演並回滾。加 `--apply` 才保存。需提供已完成本機遷移的測試 DB 設定與網站唯讀 R2 金鑰，PHP 8.3 容器同時掛載設定及清單（唯讀）。尚未配置此真實 R2／本機資料庫端到端環境前，不直接執行正式匯入。

同一 manifest 重跑不新增照片，不覆寫既有名稱／排序／發布狀態，hidden/deleting 不會被重新設 ready。相同 UUID 或相簿＋SHA256 已存在但不可變 metadata 不同，整個資料庫交易回滾。DB 交易不涵蓋 R2，殘留物件先對帳，不自動清除。

## 6. 回滾

修改前封存：`_封存/GA1_相簿基礎工具修改前_20261212/`，內含 SHA256 清單。關閉 GALLERY_ENABLED、退回原程式及映像；本批尚無公開入口。新增表及 R2 私有物件先保留核對，不能隨退版 DROP 表或刪照片。原圖不受影響。

## 7. 尚待完成的驗收

- 已完成真實 R2：20 張／60 個物件上傳、重跑零 PUT、網站唯讀 HEAD 核對、兩本相簿各一張原圖下載 SHA256。仍待使用者查看實際預覽品質。
- 使用者查看真實縮圖與預覽，確認畫質、方向、色彩後再全量處理。
- 真實 R2＋已備份的本機示範庫端到端匯入，以及本機示範站換版驗收。
- 後續家庭帳號／ACL 執行、PhotoSwipe、單張下載確認與紀錄、全部／自選 ZIP。這批已建帳號／ACL／紀錄表，但尚未開放任何登入或下載 API。


## 8. 真實 R2 驗證補充（2026-12-12）

使用者填完專案外設定後，唯讀連線、60 個物件核對與重跑皆通過。網站金鑰對兩本相簿各抽一張原圖，以簽署網址讀取，SHA256 與原始來源一致。相同 S3 網址移除簽署參數後回 400 InvalidArgument，沒有回傳照片；這項只驗證 S3 端點，不單獨證明其他公開入口狀態。

以真實 R2 HEAD 驗證接全新拋棄式 MariaDB，dry-run 回滾、第一次新增 20、第二次新增 0／已有 20，兩本草稿。測試後容器／資料卷／網路已清理，R2 私有樣本保留。未連線正式 TiDB，也未修改使用者本機示範庫或部署網站。

新增 tests/gallery_r2_replay.py 與 gallery_r2_live.php 為明確的實際雲端測試，須有使用者設定金鑰與樣本；不在一般離線回歸自動執行，不輸出憑證、端點、簽署網址或照片名稱。

## 9. 原尺寸q95採用結果（2026-12-12）

現行v2的20張預覽共92,672,494 bytes；全部逐張確認原圖未改、預覽保留轉正後尺寸，且與使用者看過的原尺寸q95比較檔SHA256一致。縮圖內容維持原400px/q80。已新增上傳20張新版縮圖與20張新版預覽，沿用20個原圖，重跑0次PUT，舊60個物件ETag／大小／修改時間不變；網站唯讀金鑰核對新版全部60物件，兩本各抽一張原圖與預覽下載SHA256一致，未簽署S3網址不回照片。

Python9項、PHP規格／簽署13項、相簿匯入12項及既有152項回歸均通過；隔離映像為`wedding-app:ga1q95`，測試DB與網路已清理。尚未進行521張全量處理、示範站換版或正式部署。舊版R2樣本暫留，因此目前實際用量包含新舊衍生檔；後續對帳再處理清理需求，不以換版自動刪除。

## 10. GA2 網站瀏覽與管理驗收（2026-12-13）

- 管理入口：http://localhost:8081/wedding/pages/gallery.php ，沿用工作人員登入；僅鎖定管理員組別可進入。
- 家庭入口：http://localhost:8081/wedding/gallery/ ，獨立FAMILY_GALLERY Session、cookie限/wedding/gallery/，不可取得管理權。
- 本次測試帳號檔：`C:\Users\思遠\AppData\Local\Temp\wedding-gallery-ga2-20261212\accounts.txt`。內有管理員、一般工作人員、兩本可下載家人、僅文定瀏覽家人、未授權家人；只供本機驗收，不是正式帳號。
- 建議依序驗收：家人瀏覽兩本／20張、原尺寸放大與左右切換；只限瀏覽帳號不能下載；管理員另建測試相簿、上傳照片、等待處理、設定封面／順序／發布與ACL；最後測試多選刪除及整本刪除、查看工作與下載授權紀錄。

管理站連接真實私有R2；上傳與刪除會實際影響雲端物件，確認對話框會列明範圍。請用另建測試相簿驗收刪除；D槽原圖不會被修改。原本8080示範站、正式TiDB／Render均未更動。
人工驗收請使用localhost網址，讓cookie主機與原127.0.0.1:8080示範站分開；連接埠仍只綁本機。自動化測試使用獨立瀏覽器context，不共用使用者的登入cookie。

### 本機重啟

Docker Desktop啟動後，可重啟已建立的專用環境；腳本只操作帶有本次標籤的驗收容器，不讀既有demo／tidb設定。

```powershell
& {
    $ErrorActionPreference = 'Stop'
    Set-Location -LiteralPath 'D:\系統專案\wedding_render_tidb'
    & .\docker\gallery\start_review.ps1
    if ($LASTEXITCODE -ne 0) { throw '本機驗收站未啟動完成' }
}
```

映像預設沿用`containers.json`記錄的`image`（目前`wedding-app:ga40-upload-switch`）；換版加`-Refresh -Image <tag>`，舊容器改名保留。網站容器固定加`GALLERY_UPLOAD_ENABLED=true`以驗收網頁上傳。腳本相容Windows PowerShell 5.1。

本次設定、帳號及樣本產物置於Temp，驗收前請保留。新環境須先完成GA1樣本、建立`prepare_review.py`所需的專案外兩組金鑰，再建立獨立測試資料庫，不可將驗收腳本接正式庫。

### 實作與資源界線

- 新增`gallery_jobs`及`ga2_apply.sh`；新建庫Schema、備份指紋及還原表辨識均包含工作表。部署先依既有流程備份、安裝GA1／GA2遷移，再部署程式；資料庫、Git及正式部署仍由使用者操作。
- `GALLERY_ENABLED`、`GALLERY_WRITE_ENABLED`、`GALLERY_WORKER_ENABLED`、`GALLERY_UPLOAD_ENABLED`預設關閉。網站維持原R2唯讀金鑰；上傳／刪除另設`GALLERY_R2_WRITE_ACCESS_KEY_ID`、`GALLERY_R2_WRITE_SECRET_ACCESS_KEY`，皆僅保存在伺服器環境。
- 原始照片每張最多32 MiB、4,000萬像素，僅接受解碼可驗證的JPG／PNG／WebP；每次HTTP傳一張、多選依序傳送，最多50筆未完成接收／上傳工作。背景程序一次處理一張，EXIF轉正、必要時轉sRGB、原尺寸q95；新照片預設接續既有順序。已接收工作離開頁面仍會處理，尚未傳送的檔案不會自動上傳。
- 工作使用資料庫租約、期限及防重複匯入；接收逾時與失敗可見並可重試。失敗上傳的原始暫存保留7天後清理；已建立但未完成匯入的不可變產物保留於工作收據供對帳，不因處理失敗推測所有權而直接刪除。
- 刪除先標記不可瀏覽，再清理該DB範圍的原圖／預覽／縮圖，最後移除照片／ACL／相簿紀錄；下載授權紀錄保留。ZIP尚未產生，P1加入後須同步失效／清理。備份前先等待接收／處理／刪除佇列清空並停止新增操作，以免背景更新影響核對。
- 實際6720×4480照片的網頁上傳及背景處理通過；整站容器峰值757,149,696 bytes（約722 MiB／757 MB），本機驗收配置1 GiB，未發生OOM。單獨512 MiB編碼容器雖可完成，不能據此推定含Apache及PHP的512 MiB正式主機足夠。正式啟用前須確認主機資源；R2儲存費與網站主機費分開，沒有自動購買或升級主機。
- 2026-12-14：網頁上傳另由`GALLERY_UPLOAD_ENABLED`控制。關閉時`upload.php`與上傳工作重試回503，管理頁停用上傳控制並提示改用本機匯入；背景程序不領取`upload`工作（已排入者保留至重新開啟），刪除與ZIP照常處理。512 MiB正式主機建議：寫入與背景處理開啟、網頁上傳關閉，照片走第3、4節本機處理上傳再以`gallery_import.php`匯入。
- 家庭檢視器只按需授權目前與鄰近照片，載入失敗會重新授權一次；每次簽發都重查成員、相簿與照片狀態。單張下載必須POST、CSRF、當次確認及目前聲明版本，先保存授權紀錄才發放短效網址。
