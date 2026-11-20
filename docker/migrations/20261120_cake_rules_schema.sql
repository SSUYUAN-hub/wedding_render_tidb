-- G22: per-relation default cake boxes for newly created guests. whos_id 0 = unclassified.
-- Additive only: existing tables and data are untouched; rows for deleted relations are ignored by the app.
CREATE TABLE cake_relation_defaults (
 wedding_id INT NOT NULL,
 whos_id INT NOT NULL,
 boxes INT UNSIGNED NOT NULL,
 updated_at DATETIME NOT NULL,
 PRIMARY KEY(wedding_id,whos_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
