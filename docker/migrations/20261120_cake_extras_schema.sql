-- G23: manually added (non-guest) cake recipients, e.g. the MC. Additive only; existing tables and data untouched.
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
