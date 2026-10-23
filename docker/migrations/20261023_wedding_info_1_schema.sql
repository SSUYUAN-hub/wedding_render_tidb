-- W1 婚禮資料集中管理・第一階段遷移（2026-10-23）
-- weddings 新增可為空的欄位，並把目前首頁寫死、正式在用的場地資訊寫入 id=1（只在尚未填寫時寫入）。
-- 舊程式不讀這些欄位，執行後網站照常運作；新程式部署後改由這些欄位顯示。
-- 結構變更無法 rollback；回復舊程式時不刪除這些欄位。TiDB 與本機 MariaDB 示範庫共用此檔。

SET NAMES utf8mb4;

ALTER TABLE `weddings` ADD COLUMN `venue_county` varchar(10) DEFAULT NULL AFTER `venue`;
ALTER TABLE `weddings` ADD COLUMN `venue_district` varchar(10) DEFAULT NULL AFTER `venue_county`;
ALTER TABLE `weddings` ADD COLUMN `venue_address` varchar(200) DEFAULT NULL AFTER `venue_district`;
ALTER TABLE `weddings` ADD COLUMN `venue_phone` varchar(30) DEFAULT NULL AFTER `venue_address`;
ALTER TABLE `weddings` ADD COLUMN `maps_url` varchar(500) DEFAULT NULL AFTER `venue_phone`;
ALTER TABLE `weddings` ADD COLUMN `driving_note` text DEFAULT NULL AFTER `maps_url`;

-- 種入目前首頁使用中的值（index.php 原本寫死的內容）；maps_url 留空＝依地址自動產生
UPDATE `weddings` SET
  `venue_county` = '宜蘭縣', `venue_district` = '五結鄉', `venue_address` = '公園二路15號',
  `venue_phone` = '+886 3 9605-388',
  `driving_note` = '國道 5 號下羅東交流道，接北宜快速道路往五結方向，沿公園二路即可抵達飯店，車程約 15 分鐘。'
WHERE `id` = 1 AND `venue_county` IS NULL AND `venue_address` IS NULL;

-- 確認（只顯示筆數與縣市）
SELECT COUNT(*) AS `新欄位數（應為 6）` FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'weddings'
   AND column_name IN ('venue_county','venue_district','venue_address','venue_phone','maps_url','driving_note');
SELECT id, venue_county AS `縣市`, venue_district AS `鄉鎮`, (venue_address IS NOT NULL) AS `已填地址` FROM `weddings` ORDER BY id;
