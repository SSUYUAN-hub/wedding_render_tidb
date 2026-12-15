-- 真實資料副本核對查詢（2026-10-19，階段七）。只有查詢，不含任何資料；MariaDB（本機基準）與 TiDB（副本）跑同一份。
-- 輸出只有筆數、合計、指紋（MD5）與孤兒計數；以 mysql -B -N 輸出到檔案後用 fc 比對，不貼到對話。
-- 指紋：每列以固定欄位順序、主鍵排序串接，NULL 以 <NULL> 表示；full=1 代表串接未被 group_concat_max_len 截斷。
-- 2026-10-21（N1～N3）：guests 指紋加 rsvp_name、rsvp_replied_at，新增 guest_logs 列。核對此日期以前的備份（無新欄位／新表）請用提交 843f3b3 版本的本檔。
-- 2026-10-25 W2：weddings 指紋加入 rsvp_enabled。W2 遷移前備份請使用 W2 修改前封存中的本檔。
SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET SESSION group_concat_max_len = 1073741824;
SELECT 'budget_items' AS t, COUNT(*) AS n, MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) AS fp, (COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) = SUM(CHAR_LENGTH(r)) + COUNT(*) - 1) AS complete FROM (SELECT id, CONCAT_WS('|',IFNULL(`id`,'<NULL>'),IFNULL(`wedding_id`,'<NULL>'),IFNULL(`category`,'<NULL>'),IFNULL(`total_amount`,'<NULL>'),IFNULL(`paid_amount`,'<NULL>'),IFNULL(`vendor`,'<NULL>'),IFNULL(`note`,'<NULL>'),IFNULL(`color`,'<NULL>')) AS r FROM `budget_items`) x;
SELECT 'gift_records' AS t, COUNT(*) AS n, MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) AS fp, (COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) = SUM(CHAR_LENGTH(r)) + COUNT(*) - 1) AS complete FROM (SELECT id, CONCAT_WS('|',IFNULL(`id`,'<NULL>'),IFNULL(`wedding_id`,'<NULL>'),IFNULL(`guest_id`,'<NULL>'),IFNULL(`guest_name`,'<NULL>'),IFNULL(`relation`,'<NULL>'),IFNULL(`amount`,'<NULL>'),IFNULL(`method`,'<NULL>'),IFNULL(`note`,'<NULL>'),IFNULL(`recorded_at`,'<NULL>')) AS r FROM `gift_records`) x;
SELECT 'groups' AS t, COUNT(*) AS n, MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) AS fp, (COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) = SUM(CHAR_LENGTH(r)) + COUNT(*) - 1) AS complete FROM (SELECT id, CONCAT_WS('|',IFNULL(`id`,'<NULL>'),IFNULL(`name`,'<NULL>'),IFNULL(`is_locked`,'<NULL>'),IFNULL(`permissions`,'<NULL>'),IFNULL(`created_at`,'<NULL>')) AS r FROM `groups`) x;
SELECT 'guests' AS t, COUNT(*) AS n, MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) AS fp, (COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) = SUM(CHAR_LENGTH(r)) + COUNT(*) - 1) AS complete FROM (SELECT id, CONCAT_WS('|',IFNULL(`id`,'<NULL>'),IFNULL(`checkin_token`,'<NULL>'),IFNULL(`wedding_id`,'<NULL>'),IFNULL(`name`,'<NULL>'),IFNULL(`phone`,'<NULL>'),IFNULL(`email`,'<NULL>'),IFNULL(`table_id`,'<NULL>'),IFNULL(`relation`,'<NULL>'),IFNULL(`rsvp_status`,'<NULL>'),IFNULL(`event_type`,'<NULL>'),IFNULL(`meal_pref`,'<NULL>'),IFNULL(`meat_count`,'<NULL>'),IFNULL(`veg_count`,'<NULL>'),IFNULL(`headcount`,'<NULL>'),IFNULL(`baby_seat`,'<NULL>'),IFNULL(`baby_seat_count`,'<NULL>'),IFNULL(`mail_invite`,'<NULL>'),IFNULL(`mail_recipient`,'<NULL>'),IFNULL(`mail_address`,'<NULL>'),IFNULL(`mail_status`,'<NULL>'),IFNULL(`mail_status_updated_at`,'<NULL>'),IFNULL(`checked_in`,'<NULL>'),IFNULL(`checked_in_at`,'<NULL>'),IFNULL(`note`,'<NULL>'),IFNULL(`created_at`,'<NULL>'),IFNULL(`relation_type_id`,'<NULL>'),IFNULL(`not_in_list`,'<NULL>'),IFNULL(`head_table_count`,'<NULL>'),IFNULL(`rsvp_name`,'<NULL>'),IFNULL(`rsvp_replied_at`,'<NULL>')) AS r FROM `guests`) x;
SELECT 'guest_logs' AS t, COUNT(*) AS n, MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) AS fp, (COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) = SUM(CHAR_LENGTH(r)) + COUNT(*) - 1) AS complete FROM (SELECT id, CONCAT_WS('|',IFNULL(`id`,'<NULL>'),IFNULL(`wedding_id`,'<NULL>'),IFNULL(`guest_id`,'<NULL>'),IFNULL(`guest_name`,'<NULL>'),IFNULL(`source`,'<NULL>'),IFNULL(`user_id`,'<NULL>'),IFNULL(`action`,'<NULL>'),IFNULL(`detail`,'<NULL>'),IFNULL(`created_at`,'<NULL>')) AS r FROM `guest_logs`) x;
SELECT 'tables_setup' AS t, COUNT(*) AS n, MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) AS fp, (COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) = SUM(CHAR_LENGTH(r)) + COUNT(*) - 1) AS complete FROM (SELECT id, CONCAT_WS('|',IFNULL(`id`,'<NULL>'),IFNULL(`wedding_id`,'<NULL>'),IFNULL(`name`,'<NULL>'),IFNULL(`capacity`,'<NULL>'),IFNULL(`note`,'<NULL>'),IFNULL(`sort_order`,'<NULL>'),IFNULL(`is_head_table`,'<NULL>')) AS r FROM `tables_setup`) x;
SELECT 'users' AS t, COUNT(*) AS n, MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) AS fp, (COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) = SUM(CHAR_LENGTH(r)) + COUNT(*) - 1) AS complete FROM (SELECT id, CONCAT_WS('|',IFNULL(`id`,'<NULL>'),IFNULL(`name`,'<NULL>'),IFNULL(`account`,'<NULL>'),IFNULL(`title`,'<NULL>'),IFNULL(`group_id`,'<NULL>'),IFNULL(`status`,'<NULL>'),IFNULL(`email`,'<NULL>'),IFNULL(`phone`,'<NULL>'),IFNULL(`password`,'<NULL>'),IFNULL(`role`,'<NULL>'),IFNULL(`created_at`,'<NULL>')) AS r FROM `users`) x;
SELECT 'weddings' AS t, COUNT(*) AS n, MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) AS fp, (COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) = SUM(CHAR_LENGTH(r)) + COUNT(*) - 1) AS complete FROM (SELECT id, CONCAT_WS('|',IFNULL(`id`,'<NULL>'),IFNULL(`owner_id`,'<NULL>'),IFNULL(`title`,'<NULL>'),IFNULL(`bride`,'<NULL>'),IFNULL(`groom`,'<NULL>'),IFNULL(`wedding_date`,'<NULL>'),IFNULL(`venue`,'<NULL>'),IFNULL(`venue_county`,'<NULL>'),IFNULL(`venue_district`,'<NULL>'),IFNULL(`venue_address`,'<NULL>'),IFNULL(`venue_phone`,'<NULL>'),IFNULL(`maps_url`,'<NULL>'),IFNULL(`driving_note`,'<NULL>'),IFNULL(`rsvp_enabled`,'<NULL>'),IFNULL(`total_budget`,'<NULL>'),IFNULL(`note`,'<NULL>'),IFNULL(`created_at`,'<NULL>')) AS r FROM `weddings`) x;
SELECT 'whos' AS t, COUNT(*) AS n, MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) AS fp, (COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) = SUM(CHAR_LENGTH(r)) + COUNT(*) - 1) AS complete FROM (SELECT id, CONCAT_WS('|',IFNULL(`id`,'<NULL>'),IFNULL(`types`,'<NULL>'),IFNULL(`main_id`,'<NULL>'),IFNULL(`sort_order`,'<NULL>')) AS r FROM `whos`) x;
SELECT 'push_subscriptions' AS t, COUNT(*) AS n FROM push_subscriptions;
SELECT 'sums' AS t,
  (SELECT COUNT(*) FROM guests WHERE rsvp_status='confirmed'),
  (SELECT COUNT(*) FROM guests WHERE rsvp_status='pending'),
  (SELECT COUNT(*) FROM guests WHERE rsvp_status='declined'),
  (SELECT COALESCE(SUM(headcount),0) FROM guests WHERE rsvp_status='confirmed'),
  (SELECT COALESCE(SUM(meat_count),0) FROM guests),
  (SELECT COALESCE(SUM(veg_count),0) FROM guests),
  (SELECT COUNT(*) FROM guests WHERE checked_in=1),
  (SELECT COUNT(*) FROM guests WHERE table_id IS NOT NULL),
  (SELECT COALESCE(SUM(amount),0) FROM gift_records),
  (SELECT COALESCE(SUM(total_amount),0) FROM budget_items),
  (SELECT COALESCE(SUM(paid_amount),0) FROM budget_items),
  (SELECT COALESCE(SUM(total_budget),0) FROM weddings);
SELECT 'orphans' AS t,
  (SELECT COUNT(*) FROM guests g LEFT JOIN weddings w ON w.id=g.wedding_id WHERE w.id IS NULL),
  (SELECT COUNT(*) FROM guests g LEFT JOIN tables_setup s ON s.id=g.table_id WHERE g.table_id IS NOT NULL AND s.id IS NULL),
  (SELECT COUNT(*) FROM guests g LEFT JOIN whos h ON h.id=g.relation_type_id WHERE g.relation_type_id IS NOT NULL AND h.id IS NULL),
  (SELECT COUNT(*) FROM gift_records r LEFT JOIN guests g ON g.id=r.guest_id WHERE r.guest_id IS NOT NULL AND g.id IS NULL),
  (SELECT COUNT(*) FROM gift_records r LEFT JOIN weddings w ON w.id=r.wedding_id WHERE w.id IS NULL),
  (SELECT COUNT(*) FROM budget_items b LEFT JOIN weddings w ON w.id=b.wedding_id WHERE w.id IS NULL),
  (SELECT COUNT(*) FROM tables_setup s LEFT JOIN weddings w ON w.id=s.wedding_id WHERE w.id IS NULL),
  (SELECT COUNT(*) FROM weddings w LEFT JOIN users u ON u.id=w.owner_id WHERE u.id IS NULL),
  (SELECT COUNT(*) FROM users u LEFT JOIN `groups` p ON p.id=u.group_id WHERE u.group_id IS NOT NULL AND p.id IS NULL),
  (SELECT COUNT(*) FROM whos c LEFT JOIN whos p ON p.id=c.main_id WHERE c.main_id<>0 AND p.id IS NULL);

-- G21 cake fingerprints; allocations/logs intentionally survive guest deletion.
-- G24 floorplan mapping (use the archived check file for pre-G24 backups).
SELECT 'seating_floorplans' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(CONCAT_WS('|',id,wedding_id,mapping_json,version) ORDER BY id SEPARATOR '\n')) AS fp FROM seating_floorplans;
SELECT 'cake_settings' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(r ORDER BY wedding_id SEPARATOR '\n')) AS fp,(COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY wedding_id SEPARATOR '\n'))=SUM(CHAR_LENGTH(r))+COUNT(*)-1) AS complete FROM (SELECT *,CONCAT_WS('|',IFNULL(`wedding_id`,'<NULL>'),IFNULL(`total_boxes`,'<NULL>'),IFNULL(`version`,'<NULL>')) AS r FROM cake_settings) x;
SELECT 'cake_allocations' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(r ORDER BY wedding_id,guest_id SEPARATOR '\n')) AS fp,(COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY wedding_id,guest_id SEPARATOR '\n'))=SUM(CHAR_LENGTH(r))+COUNT(*)-1) AS complete FROM (SELECT *,CONCAT_WS('|',IFNULL(`wedding_id`,'<NULL>'),IFNULL(`guest_id`,'<NULL>'),IFNULL(`guest_name`,'<NULL>'),IFNULL(`relation_snapshot`,'<NULL>'),IFNULL(`planned_boxes`,'<NULL>'),IFNULL(`received_boxes`,'<NULL>'),IFNULL(`note`,'<NULL>'),IFNULL(`version`,'<NULL>'),IFNULL(`updated_at`,'<NULL>')) AS r FROM cake_allocations) x;
SELECT 'cake_relation_defaults' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(r ORDER BY wedding_id,whos_id SEPARATOR '\n')) AS fp,(COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY wedding_id,whos_id SEPARATOR '\n'))=SUM(CHAR_LENGTH(r))+COUNT(*)-1) AS complete FROM (SELECT *,CONCAT_WS('|',IFNULL(`wedding_id`,'<NULL>'),IFNULL(`whos_id`,'<NULL>'),IFNULL(`boxes`,'<NULL>'),IFNULL(`updated_at`,'<NULL>')) AS r FROM cake_relation_defaults) x;
SELECT 'cake_extras' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) AS fp,(COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n'))=SUM(CHAR_LENGTH(r))+COUNT(*)-1) AS complete FROM (SELECT *,CONCAT_WS('|',IFNULL(`id`,'<NULL>'),IFNULL(`wedding_id`,'<NULL>'),IFNULL(`name`,'<NULL>'),IFNULL(`role`,'<NULL>'),IFNULL(`planned_boxes`,'<NULL>'),IFNULL(`received_boxes`,'<NULL>'),IFNULL(`note`,'<NULL>'),IFNULL(`version`,'<NULL>'),IFNULL(`created_at`,'<NULL>'),IFNULL(`updated_at`,'<NULL>')) AS r FROM cake_extras) x;
SELECT 'cake_logs' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) AS fp,(COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n'))=SUM(CHAR_LENGTH(r))+COUNT(*)-1) AS complete FROM (SELECT *,CONCAT_WS('|',IFNULL(`id`,'<NULL>'),IFNULL(`wedding_id`,'<NULL>'),IFNULL(`guest_id`,'<NULL>'),IFNULL(`guest_name`,'<NULL>'),IFNULL(`user_id`,'<NULL>'),IFNULL(`actor_name`,'<NULL>'),IFNULL(`action`,'<NULL>'),IFNULL(`old_value`,'<NULL>'),IFNULL(`new_value`,'<NULL>'),IFNULL(`reason`,'<NULL>'),IFNULL(`source`,'<NULL>'),IFNULL(`created_at`,'<NULL>')) AS r FROM cake_logs) x;
-- G30 budget sub-items (use the archived check file for pre-G30 backups).
SELECT 'budget_details' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n')) AS fp,(COUNT(*)=0 OR CHAR_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR '\n'))=SUM(CHAR_LENGTH(r))+COUNT(*)-1) AS complete,SUM(orphan) AS orphans FROM (SELECT d.id,CONCAT_WS('|',d.id,d.wedding_id,d.item_id,d.name,d.unit_price,d.quantity,d.paid_amount,d.sort_order) AS r,(b.id IS NULL) AS orphan FROM budget_details d LEFT JOIN budget_items b ON b.id=d.item_id AND b.wedding_id=d.wedding_id) x;

-- GA1 optional gallery fingerprints: safe before migration; all tables verified after install.
SET SESSION group_concat_max_len=16777216;
SET @gallery_check=IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='gallery_albums'),'SELECT ''gallery_albums'' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR ''~'')) AS fp,(COUNT(*)=0 OR OCTET_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR ''~''))=SUM(OCTET_LENGTH(r))+(COUNT(*)-1)) AS complete FROM (SELECT *,CAST(JSON_ARRAY(id,wedding_id,title,description,cover_photo_id,event_date,sort_order,status,created_at,updated_at) AS CHAR) AS r FROM gallery_albums) x','SELECT ''gallery_albums'' AS t,0 AS n,''not-installed'' AS fp,1 AS complete');
PREPARE gallery_stmt FROM @gallery_check;
EXECUTE gallery_stmt;
DEALLOCATE PREPARE gallery_stmt;
-- GA2 optional resumable job receipts; includes leases and payload for restore checks.
SET @gallery_jobs_check=IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='gallery_jobs'),'SELECT ''gallery_jobs'' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR ''~'')) AS fp,(COUNT(*)=0 OR OCTET_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR ''~''))=SUM(OCTET_LENGTH(r))+(COUNT(*)-1)) AS complete FROM (SELECT *,CAST(JSON_ARRAY(id,wedding_id,album_id,kind,payload,status,attempts,lease_token,lease_until,result_photo_id,last_error,created_by,created_at,updated_at) AS CHAR) AS r FROM gallery_jobs) x','SELECT ''gallery_jobs'' AS t,0 AS n,''not-installed'' AS fp,1 AS complete');
PREPARE gallery_jobs_stmt FROM @gallery_jobs_check;
EXECUTE gallery_jobs_stmt;
DEALLOCATE PREPARE gallery_jobs_stmt;
SET @gallery_check=IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='gallery_photos'),'SELECT ''gallery_photos'' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR ''~'')) AS fp,(COUNT(*)=0 OR OCTET_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR ''~''))=SUM(OCTET_LENGTH(r))+(COUNT(*)-1)) AS complete FROM (SELECT *,CAST(JSON_ARRAY(id,album_id,original_name,original_key,thumbnail_key,preview_key,mime_type,file_size,sha256,thumbnail_sha256,preview_sha256,profile,width,height,thumbnail_width,thumbnail_height,preview_width,preview_height,medium_key,medium_sha256,medium_width,medium_height,taken_at,sort_order,status,created_at) AS CHAR) AS r FROM gallery_photos) x','SELECT ''gallery_photos'' AS t,0 AS n,''not-installed'' AS fp,1 AS complete');
PREPARE gallery_stmt FROM @gallery_check;
EXECUTE gallery_stmt;
DEALLOCATE PREPARE gallery_stmt;
SET @gallery_check=IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='gallery_members'),'SELECT ''gallery_members'' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR ''~'')) AS fp,(COUNT(*)=0 OR OCTET_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR ''~''))=SUM(OCTET_LENGTH(r))+(COUNT(*)-1)) AS complete FROM (SELECT *,CAST(JSON_ARRAY(id,wedding_id,account,display_name,password_hash,status,auth_version,created_at,updated_at) AS CHAR) AS r FROM gallery_members) x','SELECT ''gallery_members'' AS t,0 AS n,''not-installed'' AS fp,1 AS complete');
PREPARE gallery_stmt FROM @gallery_check;
EXECUTE gallery_stmt;
DEALLOCATE PREPARE gallery_stmt;
SET @gallery_check=IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='gallery_album_acl'),'SELECT ''gallery_album_acl'' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(r ORDER BY album_id,member_id SEPARATOR ''~'')) AS fp,(COUNT(*)=0 OR OCTET_LENGTH(GROUP_CONCAT(r ORDER BY album_id,member_id SEPARATOR ''~''))=SUM(OCTET_LENGTH(r))+(COUNT(*)-1)) AS complete FROM (SELECT *,CAST(JSON_ARRAY(album_id,member_id,can_download,created_at,updated_at) AS CHAR) AS r FROM gallery_album_acl) x','SELECT ''gallery_album_acl'' AS t,0 AS n,''not-installed'' AS fp,1 AS complete');
PREPARE gallery_stmt FROM @gallery_check;
EXECUTE gallery_stmt;
DEALLOCATE PREPARE gallery_stmt;
SET @gallery_check=IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='gallery_download_logs'),'SELECT ''gallery_download_logs'' AS t,COUNT(*) AS n,MD5(GROUP_CONCAT(r ORDER BY id SEPARATOR ''~'')) AS fp,(COUNT(*)=0 OR OCTET_LENGTH(GROUP_CONCAT(r ORDER BY id SEPARATOR ''~''))=SUM(OCTET_LENGTH(r))+(COUNT(*)-1)) AS complete FROM (SELECT *,CAST(JSON_ARRAY(id,member_id,album_id,resource_type,resource_id,terms_version,accepted_at,issued_at,expires_at) AS CHAR) AS r FROM gallery_download_logs) x','SELECT ''gallery_download_logs'' AS t,0 AS n,''not-installed'' AS fp,1 AS complete');
PREPARE gallery_stmt FROM @gallery_check;
EXECUTE gallery_stmt;
DEALLOCATE PREPARE gallery_stmt;
-- GA51 photo names (album code, serial, name date): 'not-installed' before the GA51 migration.
SET @gallery_check=IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='gallery_album_codes'),'SELECT ''gallery_names'' AS t,(SELECT COUNT(*) FROM gallery_album_codes) AS n,MD5(CONCAT_WS(''#'',(SELECT GROUP_CONCAT(CAST(JSON_ARRAY(wedding_id,next_code) AS CHAR) ORDER BY wedding_id SEPARATOR ''~'') FROM gallery_album_codes),(SELECT GROUP_CONCAT(CAST(JSON_ARRAY(id,code,next_photo_no) AS CHAR) ORDER BY id SEPARATOR ''~'') FROM gallery_albums),(SELECT GROUP_CONCAT(CAST(JSON_ARRAY(id,photo_no,name_date,name_date_source) AS CHAR) ORDER BY id SEPARATOR ''~'') FROM gallery_photos))) AS fp,1 AS complete','SELECT ''gallery_names'' AS t,0 AS n,''not-installed'' AS fp,1 AS complete');
PREPARE gallery_stmt FROM @gallery_check;
EXECUTE gallery_stmt;
DEALLOCATE PREPARE gallery_stmt;
SET @gallery_check=IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('gallery_albums','gallery_photos','gallery_members','gallery_album_acl','gallery_download_logs'))=5,'SELECT ''gallery_relations'' AS t,(SELECT COUNT(*) FROM gallery_albums a LEFT JOIN weddings w ON w.id=a.wedding_id WHERE w.id IS NULL) AS albums,(SELECT COUNT(*) FROM gallery_photos p LEFT JOIN gallery_albums a ON a.id=p.album_id WHERE a.id IS NULL) AS photos,(SELECT COUNT(*) FROM gallery_albums a LEFT JOIN gallery_photos p ON p.id=a.cover_photo_id AND p.album_id=a.id WHERE a.cover_photo_id IS NOT NULL AND p.id IS NULL) AS covers,(SELECT COUNT(*) FROM gallery_album_acl c LEFT JOIN gallery_albums a ON a.id=c.album_id LEFT JOIN gallery_members m ON m.id=c.member_id WHERE a.id IS NULL OR m.id IS NULL OR a.wedding_id<>m.wedding_id OR c.can_download NOT IN(0,1)) AS acl','SELECT ''gallery_relations'' AS t,''not-installed-or-incomplete'' AS state');
PREPARE gallery_stmt FROM @gallery_check;
EXECUTE gallery_stmt;
DEALLOCATE PREPARE gallery_stmt;
