-- 問卷手動開關。正式執行前先完成備份與隔離還原核對。
-- 預設開啟，既有收件行為不變。先遷移，再部署新版；不刪既有欄位或回覆。
SET NAMES utf8mb4;
ALTER TABLE weddings ADD COLUMN rsvp_enabled tinyint(1) NOT NULL DEFAULT 1 AFTER driving_note;
SELECT COUNT(*) AS new_column_count FROM information_schema.columns
 WHERE table_schema=DATABASE() AND table_name='weddings' AND column_name='rsvp_enabled';
SELECT rsvp_enabled, COUNT(*) AS wedding_count FROM weddings GROUP BY rsvp_enabled;
