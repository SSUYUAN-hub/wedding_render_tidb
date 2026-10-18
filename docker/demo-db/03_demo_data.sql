-- 婚禮系統示範庫：純虛構的合成資料，不含任何真實姓名、電話、Email 或地址。
-- 帳號（users）由 private\demo\02_users.sql 先行建立（含密碼雜湊，不進專案）。
-- 外鍵檢查全程開啟，依外鍵順序寫入；所有 id 固定，結果可重現。
--
-- 預期核對數字（tests/db_smoke.php 的 S4 會逐項比對）：
--   weddings 1、users 4、groups 3、push_subscriptions 0、whos 15、tables_setup 6
--   guests 20 組／33 人：confirmed 11 組 22 人、pending 7 組 8 人、declined 2 組 3 人
--   已報到 5 組 11 人
--   gift_records 4 筆、amount 合計 13400
--   budget_items 5 筆、total_amount 合計 458000、paid_amount 合計 163000

SET NAMES utf8mb4;
SET time_zone = '+08:00';
START TRANSACTION;

INSERT INTO `groups` (`id`, `name`, `is_locked`, `permissions`) VALUES
(1, '最高權限', 1, '{"guests":1,"rsvp":1,"seats":1,"checkin":1,"gift":1,"budget":1,"account":1}'),
(2, '接待組',   0, '{"checkin":1,"guests":1}'),
(3, '座位組',   0, '{"seats":1,"guests":1,"edit":1}');

INSERT INTO `weddings` (`id`, `owner_id`, `title`, `bride`, `groom`, `wedding_date`, `venue`, `total_budget`, `note`) VALUES
(1, 1, '示範婚禮', '示範新娘', '示範新郎', '2030-12-31', '示範會館', 600000, '示範資料，非真實婚禮');

-- 關係分類：main_id=0 為主分類。含半形連字號、多音字（重、樂、曾）、罕見字（堃）、GBK 無法表示的字（𠮷，4 位元組 UTF-8）
INSERT INTO `whos` (`id`, `types`, `main_id`, `sort_order`) VALUES
(1,  '男方',         0, 10),
(2,  '女方',         0, 20),
(3,  '共同友人',     0, 30),
(4,  '新郎',         1, 10),
(5,  '爸爸的親友',   1, 20),
(6,  '主婚人-男方',  1, 30),
(14, '曾氏宗親',     1, 40),
(7,  '新娘',         2, 10),
(8,  '媽媽的親友',   2, 20),
(9,  '主婚人-女方',  2, 30),
(10, '大學同學',     3, 10),
(11, '重訓社',       3, 20),
(12, '樂團朋友',     3, 30),
(13, '𠮷野家同事',   3, 40),
(15, '堃哥朋友',     3, 50);

INSERT INTO `tables_setup` (`id`, `wedding_id`, `name`, `capacity`, `note`, `sort_order`, `is_head_table`) VALUES
(1, 1, '主桌',  12, NULL,       0,  1),
(2, 1, '第1桌', 10, NULL,       10, 0),
(3, 1, '第2桌', 10, NULL,       20, 0),
(4, 1, '第3桌', 10, NULL,       30, 0),
(5, 1, '第4桌', 10, NULL,       40, 0),
(6, 1, '小桌',  2,  '測試超額', 50, 0);

-- 賓客：電話皆為 09000000xx（符合 ^09\d{8}$，末 4 碼各不相同）；確認出席者有 20 碼十六進位的示範 checkin_token
-- 情境：#1／#11 同名不同電話；#4 已報到未排桌；#5 一人指定主桌；#19 整組指定主桌；#6 兩張嬰兒座椅且小桌超額；
--       #15 問卷填寫但不在名單（not_in_list=1）；#12～#14 郵寄喜帖三種狀態；#16 姓名與備註含 HTML／引號（輸出跳脫測試）
INSERT INTO `guests`
(`id`, `checkin_token`, `wedding_id`, `name`, `phone`, `email`, `table_id`, `relation`, `rsvp_status`, `event_type`, `meal_pref`,
 `meat_count`, `veg_count`, `headcount`, `baby_seat`, `baby_seat_count`, `mail_invite`, `mail_recipient`, `mail_address`, `mail_status`,
 `mail_status_updated_at`, `checked_in`, `checked_in_at`, `note`, `relation_type_id`, `not_in_list`, `head_table_count`) VALUES
(1,  'de000000000000000001', 1, '王示範', '0900000001', 'guest01@example.com', 2,    '男方-新郎',       'confirmed', 'full',   'normal',     2, 0, 2, 0, 0, 0, NULL, NULL, 'none', NULL, 1, '2030-12-31 17:30:00', NULL, 4, 0, 0),
(2,  'de000000000000000002', 1, '李示範', '0900000002', NULL,                  2,    '男方-爸爸的親友', 'confirmed', 'dinner', 'mixed',      2, 1, 3, 1, 1, 0, NULL, NULL, 'none', NULL, 0, NULL, NULL, 5, 0, 0),
(3,  'de000000000000000003', 1, '張示範', '0900000003', NULL,                  3,    '女方-新娘',       'confirmed', 'dinner', 'vegetarian', 0, 1, 1, 0, 0, 0, NULL, NULL, 'none', NULL, 1, '2030-12-31 17:35:00', NULL, 7, 0, 0),
(4,  'de000000000000000004', 1, '陳示範', '0900000004', NULL,                  NULL, '女方-媽媽的親友', 'confirmed', 'full',   'normal',     4, 0, 4, 0, 0, 0, NULL, NULL, 'none', NULL, 1, '2030-12-31 17:40:00', '已報到但尚未排桌', 8, 0, 0),
(5,  'de000000000000000005', 1, '林示範', '0900000005', NULL,                  4,    '共同友人-大學同學','confirmed', 'dinner', 'normal',     2, 0, 2, 0, 0, 0, NULL, NULL, 'none', NULL, 0, NULL, '一人指定主桌', 10, 0, 1),
(6,  'de000000000000000006', 1, '黃示範', '0900000006', NULL,                  6,    '共同友人-重訓社', 'confirmed', 'dinner', 'normal',     2, 0, 2, 1, 2, 0, NULL, NULL, 'none', NULL, 0, NULL, '兩張嬰兒座椅，小桌超額', 11, 0, 0),
(7,  NULL,                   1, '吳示範', '0900000007', NULL,                  NULL, '共同友人-樂團朋友','pending',   'dinner', 'normal',     0, 0, 1, 0, 0, 0, NULL, NULL, 'none', NULL, 0, NULL, NULL, 12, 0, 0),
(8,  NULL,                   1, '劉示範', '0900000008', NULL,                  3,    '共同友人-𠮷野家同事','pending', 'dinner', 'normal',     0, 0, 2, 0, 0, 0, NULL, NULL, 'none', NULL, 0, NULL, '未回覆但已預排桌', 13, 0, 0),
(9,  NULL,                   1, '蔡示範', '0900000009', NULL,                  NULL, '男方-曾氏宗親',   'declined',  'dinner', 'normal',     0, 0, 1, 0, 0, 0, NULL, NULL, 'none', NULL, 0, NULL, NULL, 14, 0, 0),
(10, NULL,                   1, '楊示範', '0900000010', NULL,                  NULL, '女方-主婚人-女方','declined',  'dinner', 'normal',     0, 0, 2, 0, 0, 0, NULL, NULL, 'none', NULL, 0, NULL, NULL, 9, 0, 0),
(11, 'de000000000000000011', 1, '王示範', '0900000011', NULL,                  5,    '共同友人-堃哥朋友','confirmed', 'dinner', 'normal',     1, 0, 1, 0, 0, 0, NULL, NULL, 'none', NULL, 0, NULL, '與 #1 同名，電話末 4 碼不同', 15, 0, 0),
(12, 'de000000000000000012', 1, '許示範', '0900000012', NULL,                  5,    '男方-主婚人-男方','confirmed', 'full',   'normal',     1, 0, 1, 0, 0, 1, '許示範', '示範市示範路1號', 'sent', '2030-12-01 10:00:00', 0, NULL, NULL, 6, 0, 0),
(13, NULL,                   1, '鄭示範', '0900000013', NULL,                  NULL, '女方-主婚人-女方','pending',   'dinner', 'normal',     0, 0, 1, 0, 0, 1, '鄭示範', '示範市示範路2號', 'hand', '2030-12-02 10:00:00', 0, NULL, NULL, 9, 0, 0),
(14, NULL,                   1, '謝示範', '0900000014', NULL,                  NULL, '男方-新郎',       'pending',   'dinner', 'normal',     0, 0, 1, 0, 0, 1, '謝示範', '示範市示範路3號', 'none', NULL, 0, NULL, NULL, 4, 0, 0),
(15, 'de000000000000000015', 1, '郭示範', '0900000015', NULL,                  NULL, '問卷新增',        'confirmed', 'dinner', 'mixed',      1, 1, 2, 0, 0, 0, NULL, NULL, 'none', NULL, 0, NULL, '問卷填寫但不在名單', NULL, 1, 0),
(16, NULL,                   1, '測試<b>粗體</b>', '0900000016', NULL,       NULL, '共同友人-大學同學','pending',   'dinner', 'normal',     0, 0, 1, 0, 0, 0, NULL, NULL, 'none', NULL, 0, NULL, '備註含 "雙引號"、''單引號''與 <script>alert(1)</script>', 10, 0, 0),
(17, 'de000000000000000017', 1, '曾示範', '0900000017', NULL,                  4,    '男方-曾氏宗親',   'confirmed', 'dinner', 'normal',     1, 0, 1, 0, 0, 0, NULL, NULL, 'none', NULL, 1, '2030-12-31 17:50:00', NULL, 14, 0, 0),
(18, NULL,                   1, '堃示範', '0900000018', NULL,                  NULL, '共同友人-堃哥朋友','pending',   'dinner', 'normal',     0, 0, 1, 0, 0, 0, NULL, NULL, 'none', NULL, 0, NULL, NULL, 15, 0, 0),
(19, 'de000000000000000019', 1, '何主桌', '0900000019', NULL,                  4,    '男方-爸爸的親友', 'confirmed', 'full',   'normal',     3, 0, 3, 0, 0, 0, NULL, NULL, 'none', NULL, 1, '2030-12-31 18:00:00', '整組指定主桌', 5, 0, 3),
(20, NULL,                   1, '何示範', '0900000020', NULL,                  NULL, '女方-新娘',       'pending',   'dinner', 'normal',     0, 0, 1, 0, 0, 0, NULL, NULL, 'none', NULL, 0, NULL, NULL, 7, 0, 0);

INSERT INTO `gift_records` (`id`, `wedding_id`, `guest_id`, `guest_name`, `relation`, `amount`, `method`, `note`, `recorded_at`) VALUES
(1, 1, 1,    '王示範',       '男方-新郎', 3600, 'cash',     NULL,               '2030-12-31 17:31:00'),
(2, 1, NULL, '名單外示範',   '朋友',      2000, 'transfer', '轉帳末五碼 00000', '2030-12-20 12:00:00'),
(3, 1, 3,    '張示範',       '女方-新娘', 6600, 'envelope', NULL,               '2030-12-31 17:36:00'),
(4, 1, NULL, '其他示範',     NULL,        1200, 'other',    '示範備註',         '2030-12-31 19:00:00');

INSERT INTO `budget_items` (`id`, `wedding_id`, `category`, `total_amount`, `paid_amount`, `vendor`, `note`, `color`) VALUES
(1, 1, '場地',     300000, 100000, '示範會館', '訂金已付',          '#7F77DD'),
(2, 1, '喜餅',     50000,  50000,  '示範餅店', NULL,                '#E8A87C'),
(3, 1, '婚紗攝影', 80000,  0,      '示範攝影', NULL,                '#85CDCA'),
(4, 1, '喜帖',     8000,   8000,   '示範印刷', NULL,                '#C38D9E'),
(5, 1, '其他',     20000,  5000,   NULL,       '含 "引號" 測試',    '#41B3A3');

COMMIT;
