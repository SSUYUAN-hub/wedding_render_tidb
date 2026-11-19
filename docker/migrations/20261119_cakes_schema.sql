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

-- Every existing guest group starts with one box; later edits are stored independently.
INSERT INTO cake_allocations(wedding_id,guest_id,guest_name,relation_snapshot,planned_boxes,received_boxes,note,version,updated_at)
 SELECT wedding_id,id,name,relation,1,NULL,'',1,NOW() FROM guests;
INSERT INTO cake_logs(wedding_id,guest_id,guest_name,user_id,actor_name,action,old_value,new_value,reason,source,created_at)
 SELECT wedding_id,id,name,0,'系統預設','plan','null','1','初次建立喜餅管理，每組預設 1 盒','default',NOW() FROM guests;
