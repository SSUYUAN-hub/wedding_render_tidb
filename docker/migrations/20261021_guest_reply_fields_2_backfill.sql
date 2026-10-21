-- N1／N2／N3 遷移階段二（補值）：2026-10-21
-- 補上線前已回覆賓客的回覆時間 rsvp_replied_at（使用者同意取範圍結束時間，全部視為賓客自己回覆）。
-- 執行時機：新程式已部署、Render 顯示部署完成（舊容器已停止）之後。
-- 只補「rsvp_replied_at 仍為空」的資料：新程式已記的精確時間不會被覆蓋；重跑時已補過的不會再改。
-- 規則（依序）：
--   ① 不在名單中（由表單新增）→ created_at
--   ② 私人檔 replied_backfill.sql（快照比對的 id 清單）→ 2026-10-19 20:49:00 或 2026-10-19 23:27:05
--   ③ 其餘已非 pending 且仍為空 → 一個固定截止時間 @cutoff（本腳本開始執行的時間，只取一次）
--   仍為 pending → 不補（顯示「尚未回覆」）
-- 每一類先算預期筆數、更新後核對實際筆數；不符時以「Subquery returns more than 1 row」錯誤停止，
-- mysql 遇錯即結束連線，整段交易自動回復（不會只補一半）。
-- 呼叫方式：mysql … wedding < 本檔（需掛載 /n3＝private\n3，內有 replied_backfill.sql）。

SET NAMES utf8mb4;
SET time_zone = '+08:00';
SET @cutoff = NOW();

-- 前提：本系統只有一場婚禮且 id=1；否則停止
SELECT (SELECT 1 FROM (SELECT 1 AS x UNION ALL SELECT 2) t
        WHERE (SELECT COUNT(*) FROM weddings) <> 1 OR (SELECT COUNT(*) FROM weddings WHERE id = 1) <> 1) AS `婚禮檢查（NULL＝通過）`;

BEGIN;

-- ①
SET @e1 = (SELECT COUNT(*) FROM guests WHERE wedding_id=1 AND rsvp_replied_at IS NULL AND not_in_list=1);
UPDATE guests SET rsvp_replied_at = created_at WHERE wedding_id=1 AND rsvp_replied_at IS NULL AND not_in_list=1;
SET @g1 = ROW_COUNT();
SELECT (SELECT 1 FROM (SELECT 1 AS x UNION ALL SELECT 2) t WHERE NOT (@e1 <=> @g1)) AS `1 筆數核對（NULL＝相符）`;

-- ②
source /n3/replied_backfill.sql

-- ③
SET @e3 = (SELECT COUNT(*) FROM guests WHERE wedding_id=1 AND rsvp_replied_at IS NULL AND rsvp_status<>'pending');
UPDATE guests SET rsvp_replied_at = @cutoff WHERE wedding_id=1 AND rsvp_replied_at IS NULL AND rsvp_status<>'pending';
SET @g3 = ROW_COUNT();
SELECT (SELECT 1 FROM (SELECT 1 AS x UNION ALL SELECT 2) t WHERE NOT (@e3 <=> @g3)) AS `3 筆數核對（NULL＝相符）`;

COMMIT;

-- 結果（只顯示筆數與截止時間，請截圖保存於討論紀錄）
SELECT DATE_FORMAT(@cutoff, '%Y-%m-%d %H:%i:%s') AS `③ 截止時間`,
       @g1 AS `① 不在名單中`, @g2a AS `② 20:49 類（本次更新）`, @n2a AS `② 20:49 類（清單筆數）`,
       @g2b AS `② 23:27 類（本次更新）`, @n2b AS `② 23:27 類（清單筆數）`, @g3 AS `③ 截止時間類`;
SELECT SUM(rsvp_status<>'pending' AND rsvp_replied_at IS NULL) AS `已回覆但仍無時間（應為 0）`,
       SUM(rsvp_status='pending' AND rsvp_replied_at IS NULL) AS `尚未回覆`,
       SUM(rsvp_replied_at IS NOT NULL) AS `有回覆時間`
FROM guests WHERE wedding_id=1;
