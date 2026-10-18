-- 婚禮系統示範庫結構：取自舊站 phpMyAdmin「只含結構」匯出（2026-10-17 00:22，MariaDB 11.4.13），
-- 只移除匯出工具的標頭註解，結構與正式庫完全相同（含 whos 的 MyISAM 與表預設 latin1）。不含任何資料。


SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET AUTOCOMMIT = 0;
START TRANSACTION;
SET time_zone = "+00:00";

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

CREATE TABLE `budget_items` (
  `id` int(11) NOT NULL,
  `wedding_id` int(11) NOT NULL,
  `category` varchar(50) NOT NULL,
  `total_amount` int(11) NOT NULL DEFAULT 0,
  `paid_amount` int(11) NOT NULL DEFAULT 0,
  `vendor` varchar(100) DEFAULT NULL,
  `note` text DEFAULT NULL,
  `color` varchar(10) DEFAULT '#7F77DD'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `gift_records` (
  `id` int(11) NOT NULL,
  `wedding_id` int(11) NOT NULL,
  `guest_id` int(11) DEFAULT NULL,
  `guest_name` varchar(50) DEFAULT NULL,
  `relation` varchar(30) DEFAULT NULL,
  `amount` int(11) NOT NULL DEFAULT 0,
  `method` enum('cash','transfer','envelope','other') DEFAULT 'cash',
  `note` varchar(200) DEFAULT NULL,
  `recorded_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `groups` (
  `id` int(11) NOT NULL,
  `name` varchar(50) NOT NULL,
  `is_locked` tinyint(1) NOT NULL DEFAULT 0,
  `permissions` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `guests` (
  `id` int(11) NOT NULL,
  `checkin_token` varchar(32) DEFAULT NULL,
  `wedding_id` int(11) NOT NULL,
  `name` varchar(50) NOT NULL,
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
  `head_table_count` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `push_subscriptions` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `endpoint` text NOT NULL,
  `endpoint_hash` char(64) NOT NULL,
  `p256dh` varchar(255) NOT NULL,
  `auth` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `tables_setup` (
  `id` int(11) NOT NULL,
  `wedding_id` int(11) NOT NULL,
  `name` varchar(30) NOT NULL,
  `capacity` int(11) DEFAULT 10,
  `note` varchar(100) DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_head_table` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `name` varchar(50) NOT NULL,
  `account` varchar(50) NOT NULL,
  `title` varchar(50) DEFAULT NULL,
  `group_id` int(11) DEFAULT NULL,
  `status` enum('pending','active') NOT NULL DEFAULT 'active',
  `email` varchar(100) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','staff') NOT NULL DEFAULT 'staff',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `weddings` (
  `id` int(11) NOT NULL,
  `owner_id` int(11) NOT NULL,
  `title` varchar(100) NOT NULL,
  `bride` varchar(50) DEFAULT NULL,
  `groom` varchar(50) DEFAULT NULL,
  `wedding_date` date DEFAULT NULL,
  `venue` varchar(200) DEFAULT NULL,
  `total_budget` int(11) DEFAULT 0,
  `note` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `whos` (
  `id` int(10) UNSIGNED NOT NULL,
  `types` varchar(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `main_id` int(10) UNSIGNED NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0
) ENGINE=MyISAM DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;

ALTER TABLE `budget_items`
  ADD PRIMARY KEY (`id`),
  ADD KEY `wedding_id` (`wedding_id`);

ALTER TABLE `gift_records`
  ADD PRIMARY KEY (`id`),
  ADD KEY `wedding_id` (`wedding_id`),
  ADD KEY `guest_id` (`guest_id`);

ALTER TABLE `groups`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `guests`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_checkin_token` (`checkin_token`),
  ADD KEY `wedding_id` (`wedding_id`),
  ADD KEY `table_id` (`table_id`);

ALTER TABLE `push_subscriptions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `user_endpoint` (`user_id`,`endpoint_hash`);

ALTER TABLE `tables_setup`
  ADD PRIMARY KEY (`id`),
  ADD KEY `wedding_id` (`wedding_id`);

ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`),
  ADD UNIQUE KEY `account_unique` (`account`),
  ADD UNIQUE KEY `name_unique` (`name`),
  ADD UNIQUE KEY `phone_unique` (`phone`);

ALTER TABLE `weddings`
  ADD PRIMARY KEY (`id`),
  ADD KEY `owner_id` (`owner_id`);

ALTER TABLE `whos`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `budget_items`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `gift_records`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `groups`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `guests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `push_subscriptions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `tables_setup`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `weddings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `whos`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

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
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
