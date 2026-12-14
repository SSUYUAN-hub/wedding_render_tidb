-- GA1: additive private gallery tables; original business tables are untouched.
-- No IF NOT EXISTS: runner rejects full or partial pre-existing migrations.
CREATE TABLE gallery_albums (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 wedding_id INT NOT NULL,
 title VARCHAR(150) NOT NULL,
 description TEXT NULL,
 cover_photo_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 event_date DATE NULL,
 sort_order INT NOT NULL DEFAULT 0,
 status VARCHAR(20) NOT NULL DEFAULT 'draft',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_album_list (wedding_id,status,sort_order,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gallery_photos (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 album_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 original_name VARCHAR(255) NOT NULL,
 original_key VARCHAR(512) NOT NULL,
 thumbnail_key VARCHAR(512) NOT NULL,
 preview_key VARCHAR(512) NOT NULL,
 mime_type VARCHAR(100) NOT NULL,
 file_size BIGINT UNSIGNED NOT NULL,
 sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 thumbnail_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 preview_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 profile VARCHAR(80) NOT NULL,
 width INT UNSIGNED NOT NULL,
 height INT UNSIGNED NOT NULL,
 thumbnail_width INT UNSIGNED NOT NULL,
 thumbnail_height INT UNSIGNED NOT NULL,
 preview_width INT UNSIGNED NOT NULL,
 preview_height INT UNSIGNED NOT NULL,
 taken_at DATETIME NULL,
 sort_order INT NOT NULL DEFAULT 0,
 status VARCHAR(20) NOT NULL DEFAULT 'ready',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_album_hash (album_id,sha256),
 KEY idx_photo_page (album_id,status,sort_order,id)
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
