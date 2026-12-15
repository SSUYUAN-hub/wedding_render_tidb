-- GA51: automatic photo names "AA-20261206-0001.jpg".
--   gallery_albums.code          two letters AA..ZZ, given once per wedding in creation order, never reused
--   gallery_albums.next_photo_no next serial number for the album
--   gallery_photos.photo_no      serial number in the album, given once
--   gallery_photos.name_date     date in the name: EXIF shooting date, else upload date, or a date chosen by the admin
--   gallery_photos.name_date_source  exif | upload | manual (NULL = not read yet; the original name is shown meanwhile)
--   gallery_album_codes          per-wedding counter, so a deleted album's code is not given again
ALTER TABLE gallery_albums ADD COLUMN code CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER title;
ALTER TABLE gallery_albums ADD COLUMN next_photo_no INT UNSIGNED NOT NULL DEFAULT 1 AFTER code;
ALTER TABLE gallery_albums ADD UNIQUE KEY uq_album_code (wedding_id,code);
ALTER TABLE gallery_photos ADD COLUMN photo_no INT UNSIGNED NULL AFTER original_name;
ALTER TABLE gallery_photos ADD COLUMN name_date DATE NULL AFTER photo_no;
ALTER TABLE gallery_photos ADD COLUMN name_date_source VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER name_date;
ALTER TABLE gallery_photos ADD UNIQUE KEY uq_album_photo_no (album_id,photo_no);
CREATE TABLE gallery_album_codes (
 wedding_id INT NOT NULL PRIMARY KEY,
 next_code INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
START TRANSACTION;
UPDATE gallery_albums a JOIN (SELECT id,ROW_NUMBER() OVER (PARTITION BY wedding_id ORDER BY created_at,id)-1 AS n FROM gallery_albums) x ON x.id=a.id
 SET a.code=CONCAT(CHAR(65+FLOOR(x.n/26) USING ascii),CHAR(65+MOD(x.n,26) USING ascii)) WHERE x.n<676;
INSERT INTO gallery_album_codes(wedding_id,next_code) SELECT wedding_id,COUNT(*) FROM gallery_albums GROUP BY wedding_id;
UPDATE gallery_photos p JOIN (SELECT id,ROW_NUMBER() OVER (PARTITION BY album_id ORDER BY sort_order,id) AS n FROM gallery_photos) x ON x.id=p.id SET p.photo_no=x.n;
UPDATE gallery_albums a SET a.next_photo_no=COALESCE((SELECT MAX(p.photo_no) FROM gallery_photos p WHERE p.album_id=a.id),0)+1;
COMMIT;
