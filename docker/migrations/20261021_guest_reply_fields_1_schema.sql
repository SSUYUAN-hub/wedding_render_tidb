-- N1／N2／N3 遷移階段一（結構）：2026-10-21
-- 只新增可為空的欄位與一張新表，舊程式照常運作（不讀也不寫這些欄位）。
-- 執行時機：P5 備份成功之後、部署新程式之前。可重跑檢查：欄位或表已存在時會報錯停止，不會重複建立。
-- 注意：結構變更（ALTER／CREATE）無法 rollback；回復舊程式時不刪除這些欄位與表。
-- 不含資料、不含帳號或連線資訊。
-- TiDB 與本機 MariaDB 示範庫共用此檔：/*T![auto_id_cache] … */ 只有 TiDB 會執行（自動編號連續），MariaDB 視為註解。

SET NAMES utf8mb4;

-- N2：表單填寫的姓名（與預建名單不同時才有值）
ALTER TABLE `guests` ADD COLUMN `rsvp_name` varchar(50) DEFAULT NULL AFTER `name`;

-- N3：賓客回覆時間（尚未回覆＝NULL）
ALTER TABLE `guests` ADD COLUMN `rsvp_replied_at` datetime DEFAULT NULL AFTER `head_table_count`;

-- N3 L1：修改紀錄（只記回覆／改狀態／匹配／移除標籤）。guest_id 不設外鍵，賓客刪除後紀錄仍保留。
CREATE TABLE `guest_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `wedding_id` int(11) NOT NULL,
  `guest_id` int(11) DEFAULT NULL,
  `guest_name` varchar(50) DEFAULT NULL,
  `source` enum('form','admin') NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `action` enum('reply','status','merge','unflag') NOT NULL,
  `detail` text DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `wedding_guest` (`wedding_id`, `guest_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci /*T![auto_id_cache] AUTO_ID_CACHE=1 */;

-- 確認（只顯示欄位名稱與筆數）
SELECT COUNT(*) AS `新欄位數（應為 2）` FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'guests' AND column_name IN ('rsvp_name','rsvp_replied_at');
SELECT COUNT(*) AS `guest_logs 表（應為 1）` FROM information_schema.tables
 WHERE table_schema = DATABASE() AND table_name = 'guest_logs';
