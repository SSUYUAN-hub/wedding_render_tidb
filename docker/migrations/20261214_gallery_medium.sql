-- GA37: optional grid-size derivative (long edge 2048, WebP q90). Existing rows stay valid; NULL = not generated yet.
ALTER TABLE gallery_photos ADD COLUMN medium_key VARCHAR(512) NULL AFTER preview_key;
ALTER TABLE gallery_photos ADD COLUMN medium_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER preview_sha256;
ALTER TABLE gallery_photos ADD COLUMN medium_width INT UNSIGNED NULL AFTER preview_height;
ALTER TABLE gallery_photos ADD COLUMN medium_height INT UNSIGNED NULL AFTER medium_width;
