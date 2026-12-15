-- 婚禮系統 TiDB 專用結構（2026-10-19，使用者同意新增）。不含任何資料。
-- 來源：docker/demo-db/01_schema.sql（舊站 MariaDB 11.4.13 結構匯出）。欄位、型別、預設值、索引、外鍵完全相同，只改寫法：
--   1. 主鍵、唯一鍵、索引與 AUTO_INCREMENT 直接寫在 CREATE TABLE 內（TiDB 不支援事後以 ALTER … MODIFY 加 AUTO_INCREMENT）。
--   2. whos 表：ENGINE=InnoDB、表預設字元集 utf8mb4／utf8mb4_general_ci（原為 MyISAM／latin1；types 欄位維持明確的 utf8mb4_unicode_ci，其他欄位皆為數字，資料與行為不變）。
--   3. 各表 AUTO_ID_CACHE=1：自動編號與 MariaDB 一樣連續遞增，不成批跳號。
-- 舊站與本機示範庫不使用此檔。
-- 2026-10-21（N1～N3）：guests 加 rsvp_name、rsvp_replied_at，新增 guest_logs；已上線的正式庫以 docker/migrations/20261021_guest_reply_fields_1_schema.sql 變更，本檔供日後全新建立時使用。

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE `budget_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `wedding_id` int(11) NOT NULL,
  `category` varchar(50) NOT NULL,
  `total_amount` int(11) NOT NULL DEFAULT 0,
  `paid_amount` int(11) NOT NULL DEFAULT 0,
  `vendor` varchar(100) DEFAULT NULL,
  `note` text DEFAULT NULL,
  `color` varchar(10) DEFAULT '#7F77DD',
  PRIMARY KEY (`id`),
  KEY `wedding_id` (`wedding_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci AUTO_ID_CACHE=1;

CREATE TABLE `gift_records` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `wedding_id` int(11) NOT NULL,
  `guest_id` int(11) DEFAULT NULL,
  `guest_name` varchar(50) DEFAULT NULL,
  `relation` varchar(30) DEFAULT NULL,
  `amount` int(11) NOT NULL DEFAULT 0,
  `method` enum('cash','transfer','envelope','other') DEFAULT 'cash',
  `note` varchar(200) DEFAULT NULL,
  `recorded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `wedding_id` (`wedding_id`),
  KEY `guest_id` (`guest_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci AUTO_ID_CACHE=1;

CREATE TABLE `groups` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  `is_locked` tinyint(1) NOT NULL DEFAULT 0,
  `permissions` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci AUTO_ID_CACHE=1;

CREATE TABLE `guests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `checkin_token` varchar(32) DEFAULT NULL,
  `wedding_id` int(11) NOT NULL,
  `name` varchar(50) NOT NULL,
  `rsvp_name` varchar(50) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `table_id` int(11) DEFAULT NULL,
  `relation` varchar(30) DEFAULT NULL,
  `rsvp_status` enum('pending','confirmed','declined') DEFAULT 'pending',
  `event_type` enum('full','dinner') DEFAULT 'dinner',
  `meal_pref` enum('normal','vegetarian','mixed') DEFAULT 'normal',
  `meat_count` int(11) DEFAULT 0,
  `veg_count` int(11) DEFAULT 0,
  `headcount` int(11) DEFAULT 1,
  `baby_seat` tinyint(1) DEFAULT 0,
  `baby_seat_count` int(11) DEFAULT 0,
  `mail_invite` tinyint(1) DEFAULT 0,
  `mail_recipient` varchar(50) DEFAULT NULL,
  `mail_address` varchar(255) DEFAULT NULL,
  `mail_status` enum('none','sent','hand') NOT NULL DEFAULT 'none',
  `mail_status_updated_at` datetime DEFAULT NULL,
  `checked_in` tinyint(1) DEFAULT 0,
  `checked_in_at` datetime DEFAULT NULL,
  `note` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `relation_type_id` int(11) DEFAULT NULL,
  `not_in_list` tinyint(1) NOT NULL DEFAULT 0,
  `head_table_count` int(11) NOT NULL DEFAULT 0,
  `rsvp_replied_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_checkin_token` (`checkin_token`),
  KEY `wedding_id` (`wedding_id`),
  KEY `table_id` (`table_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci AUTO_ID_CACHE=1;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci AUTO_ID_CACHE=1;

CREATE TABLE `push_subscriptions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `endpoint` text NOT NULL,
  `endpoint_hash` char(64) NOT NULL,
  `p256dh` varchar(255) NOT NULL,
  `auth` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_endpoint` (`user_id`,`endpoint_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci AUTO_ID_CACHE=1;

CREATE TABLE `tables_setup` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `wedding_id` int(11) NOT NULL,
  `name` varchar(30) NOT NULL,
  `capacity` int(11) DEFAULT 10,
  `note` varchar(100) DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_head_table` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `wedding_id` (`wedding_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci AUTO_ID_CACHE=1;

CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  `account` varchar(50) NOT NULL,
  `title` varchar(50) DEFAULT NULL,
  `group_id` int(11) DEFAULT NULL,
  `status` enum('pending','active') NOT NULL DEFAULT 'active',
  `email` varchar(100) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','staff') NOT NULL DEFAULT 'staff',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `account_unique` (`account`),
  UNIQUE KEY `name_unique` (`name`),
  UNIQUE KEY `phone_unique` (`phone`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci AUTO_ID_CACHE=1;

CREATE TABLE `weddings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `owner_id` int(11) NOT NULL,
  `title` varchar(100) NOT NULL,
  `bride` varchar(50) DEFAULT NULL,
  `groom` varchar(50) DEFAULT NULL,
  `wedding_date` date DEFAULT NULL,
  `venue` varchar(200) DEFAULT NULL,
  `venue_county` varchar(10) DEFAULT NULL,
  `venue_district` varchar(10) DEFAULT NULL,
  `venue_address` varchar(200) DEFAULT NULL,
  `venue_phone` varchar(30) DEFAULT NULL,
  `maps_url` varchar(500) DEFAULT NULL,
  `driving_note` text DEFAULT NULL,
  `rsvp_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `total_budget` int(11) DEFAULT 0,
  `note` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `owner_id` (`owner_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci AUTO_ID_CACHE=1;

CREATE TABLE `whos` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `types` varchar(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `main_id` int(10) UNSIGNED NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci AUTO_ID_CACHE=1;

-- 外鍵（與原結構相同）
ALTER TABLE `budget_items`
  ADD CONSTRAINT `budget_items_ibfk_1` FOREIGN KEY (`wedding_id`) REFERENCES `weddings` (`id`) ON DELETE CASCADE;

ALTER TABLE `gift_records`
  ADD CONSTRAINT `gift_records_ibfk_1` FOREIGN KEY (`wedding_id`) REFERENCES `weddings` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `gift_records_ibfk_2` FOREIGN KEY (`guest_id`) REFERENCES `guests` (`id`) ON DELETE SET NULL;

ALTER TABLE `guests`
  ADD CONSTRAINT `guests_ibfk_1` FOREIGN KEY (`wedding_id`) REFERENCES `weddings` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `guests_ibfk_2` FOREIGN KEY (`table_id`) REFERENCES `tables_setup` (`id`) ON DELETE SET NULL;

ALTER TABLE `tables_setup`
  ADD CONSTRAINT `tables_setup_ibfk_1` FOREIGN KEY (`wedding_id`) REFERENCES `weddings` (`id`) ON DELETE CASCADE;

ALTER TABLE `weddings`
  ADD CONSTRAINT `weddings_ibfk_1` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`);

-- G21: cake planning, receipts and audit.
-- G21: allocations are intentionally independent of guest/user deletion.
CREATE TABLE cake_settings (
 wedding_id INT NOT NULL PRIMARY KEY,
 total_boxes INT UNSIGNED NOT NULL DEFAULT 0,
 version INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE cake_allocations (
 wedding_id INT NOT NULL,
 guest_id INT NOT NULL,
 guest_name VARCHAR(50) NOT NULL,
 relation_snapshot VARCHAR(30) DEFAULT NULL,
 planned_boxes INT UNSIGNED DEFAULT NULL,
 received_boxes INT UNSIGNED DEFAULT NULL,
 note VARCHAR(200) NOT NULL DEFAULT '',
 version INT UNSIGNED NOT NULL DEFAULT 0,
 updated_at DATETIME NOT NULL,
 PRIMARY KEY(wedding_id,guest_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE cake_logs (
 id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 wedding_id INT NOT NULL,
 guest_id INT DEFAULT NULL,
 guest_name VARCHAR(50) DEFAULT NULL,
 user_id INT NOT NULL,
 actor_name VARCHAR(50) NOT NULL,
 action VARCHAR(24) NOT NULL,
 old_value TEXT DEFAULT NULL,
 new_value TEXT DEFAULT NULL,
 reason VARCHAR(200) NOT NULL DEFAULT '',
 source VARCHAR(24) NOT NULL,
 created_at DATETIME NOT NULL,
 KEY wedding_guest(wedding_id,guest_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO cake_settings(wedding_id) SELECT id FROM weddings;

-- G23: manually added (non-guest) cake recipients.
CREATE TABLE cake_extras (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 wedding_id INT NOT NULL,
 name VARCHAR(50) NOT NULL,
 role VARCHAR(30) NOT NULL DEFAULT '',
 planned_boxes INT UNSIGNED DEFAULT NULL,
 received_boxes INT UNSIGNED DEFAULT NULL,
 note VARCHAR(200) NOT NULL DEFAULT '',
 version INT UNSIGNED NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 KEY wedding_name(wedding_id,name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- G22: per-relation default boxes for newly created guests (whos_id 0 = unclassified).
CREATE TABLE cake_relation_defaults (
 wedding_id INT NOT NULL,
 whos_id INT NOT NULL,
 boxes INT UNSIGNED NOT NULL,
 updated_at DATETIME NOT NULL,
 PRIMARY KEY(wedding_id,whos_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- GA1: additive private gallery tables; original business tables are untouched.
-- No IF NOT EXISTS: runner rejects full or partial pre-existing migrations.
CREATE TABLE gallery_albums (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 wedding_id INT NOT NULL,
 title VARCHAR(150) NOT NULL,
 code CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL,
 next_photo_no INT UNSIGNED NOT NULL DEFAULT 1,
 description TEXT NULL,
 cover_photo_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 event_date DATE NULL,
 sort_order INT NOT NULL DEFAULT 0,
 status VARCHAR(20) NOT NULL DEFAULT 'draft',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_album_code (wedding_id,code),
 KEY idx_album_list (wedding_id,status,sort_order,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gallery_photos (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 album_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 original_name VARCHAR(255) NOT NULL,
 photo_no INT UNSIGNED NULL,
 name_date DATE NULL,
 name_date_source VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NULL,
 original_key VARCHAR(512) NOT NULL,
 thumbnail_key VARCHAR(512) NOT NULL,
 preview_key VARCHAR(512) NOT NULL,
 medium_key VARCHAR(512) NULL,
 mime_type VARCHAR(100) NOT NULL,
 file_size BIGINT UNSIGNED NOT NULL,
 sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 thumbnail_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 preview_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 medium_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 profile VARCHAR(80) NOT NULL,
 width INT UNSIGNED NOT NULL,
 height INT UNSIGNED NOT NULL,
 thumbnail_width INT UNSIGNED NOT NULL,
 thumbnail_height INT UNSIGNED NOT NULL,
 preview_width INT UNSIGNED NOT NULL,
 preview_height INT UNSIGNED NOT NULL,
 medium_width INT UNSIGNED NULL,
 medium_height INT UNSIGNED NULL,
 taken_at DATETIME NULL,
 sort_order INT NOT NULL DEFAULT 0,
 status VARCHAR(20) NOT NULL DEFAULT 'ready',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_album_hash (album_id,sha256),
 UNIQUE KEY uq_album_photo_no (album_id,photo_no),
 KEY idx_photo_page (album_id,status,sort_order,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GA51: per-wedding album code counter (codes are never reused)
CREATE TABLE gallery_album_codes (
 wedding_id INT NOT NULL PRIMARY KEY,
 next_code INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gallery_members (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 wedding_id INT NOT NULL,
 account VARCHAR(100) NOT NULL,
 display_name VARCHAR(100) NOT NULL,
 password_hash VARCHAR(255) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'active',
 auth_version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_gallery_account (account),
 KEY idx_member_scope (wedding_id,status,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gallery_album_acl (
 album_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 member_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 can_download TINYINT UNSIGNED NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (album_id,member_id),
 KEY idx_member_albums (member_id,album_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gallery_download_logs (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 member_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 album_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 resource_type VARCHAR(20) NOT NULL,
 resource_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 terms_version VARCHAR(50) NOT NULL,
 accepted_at DATETIME NOT NULL,
 issued_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 KEY idx_download_member (member_id,issued_at),
 KEY idx_download_album (album_id,issued_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GA2: resumable private uploads/deletions. No existing business table is changed.
CREATE TABLE gallery_jobs (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 wedding_id INT NOT NULL,
 album_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 kind VARCHAR(30) NOT NULL,
 payload LONGTEXT NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'queued',
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 lease_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 lease_until DATETIME NULL,
 result_photo_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 last_error VARCHAR(100) NULL,
 created_by INT NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_gallery_job_queue (status,created_at,id),
 KEY idx_gallery_job_album (wedding_id,album_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
