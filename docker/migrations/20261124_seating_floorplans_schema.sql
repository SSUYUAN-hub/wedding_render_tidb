-- G24: only the floorplan mapping; existing tables and guest assignments are unchanged.
CREATE TABLE seating_floorplans (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 wedding_id INT NOT NULL,
 mapping_json TEXT NOT NULL,
 version INT UNSIGNED NOT NULL DEFAULT 1,
 UNIQUE KEY wedding_floorplan (wedding_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
