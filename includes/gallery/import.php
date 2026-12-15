<?php
require_once __DIR__ . '/manifest.php';
require_once __DIR__ . '/names.php';

// $verify performs independent HEAD checks; the JSON upload receipt is never trusted.
function gallery_import(PDO $db, array $rows, callable $verify, bool $apply, ?callable $guard = null): array {
    foreach ($rows as $row) foreach ($row['files'] as $item) $verify($item);
    $added = 0; $existing = 0; $albums = [];
    $db->beginTransaction();
    try {
        if ($guard !== null) $guard($db);
        $wedding = $db->prepare('SELECT id FROM weddings WHERE id=?');
        $wedding->execute([$rows[0]['wedding_id']]);
        if (!$wedding->fetch()) throw new AppException('GALLERY_SCOPE', '婚禮不存在');
        foreach ($rows as $r) {
            $aid = $r['album_id'];
            if (!isset($albums[$aid])) {
                $find = $db->prepare('SELECT wedding_id FROM gallery_albums WHERE id=? FOR UPDATE');
                $find->execute([$aid]); $a = $find->fetch();
                if ($a && (int)$a['wedding_id'] !== $r['wedding_id']) throw new AppException('GALLERY_SCOPE', '相簿婚禮範圍不一致');
                if (!$a) $db->prepare('INSERT INTO gallery_albums (id,wedding_id,title,code,status) VALUES (?,?,?,?,\'draft\')')
                    ->execute([$aid, $r['wedding_id'], $r['album_title'], gallery_next_album_code($db, (int)$r['wedding_id'])]);
                $albums[$aid] = true;
            }
            $values = ['id' => $r['photo_id'], 'album_id' => $aid, 'original_key' => $r['files']['original']['key'],
                'thumbnail_key' => $r['files']['thumbnail']['key'], 'preview_key' => $r['files']['preview']['key'],
                'mime_type' => $r['mime_type'], 'file_size' => $r['files']['original']['size'], 'sha256' => $r['sha256'],
                'width' => $r['width'], 'height' => $r['height'], 'preview_width' => $r['preview_width'],
                'preview_height' => $r['preview_height'], 'thumbnail_width' => $r['thumbnail_width'],
                'thumbnail_height' => $r['thumbnail_height'], 'thumbnail_sha256' => $r['files']['thumbnail']['sha256'],
                'preview_sha256' => $r['files']['preview']['sha256'], 'profile' => $r['profile']];
            $find = $db->prepare('SELECT * FROM gallery_photos WHERE id=? OR (album_id=? AND sha256=?) FOR UPDATE');
            $find->execute([$r['photo_id'], $aid, $r['sha256']]); $old = $find->fetchAll();
            if ($old) {
                if (count($old) !== 1) throw new AppException('GALLERY_CONFLICT', '照片 ID 與雜湊指向不同紀錄');
                foreach ($values as $column => $value) {
                    if ((string)$old[0][$column] !== (string)$value) throw new AppException('GALLERY_CONFLICT', '既有照片內容不同，拒絕覆寫');
                }
                // GA37: an existing row without a medium derivative may receive one; a different one is a conflict.
                if (isset($r['files']['medium'])) {
                    $medium = [$r['files']['medium']['key'], $r['files']['medium']['sha256'], $r['medium_width'], $r['medium_height']];
                    if ($old[0]['medium_key'] === null) {
                        $db->prepare('UPDATE gallery_photos SET medium_key=?,medium_sha256=?,medium_width=?,medium_height=? WHERE id=? AND medium_key IS NULL')
                            ->execute(array_merge($medium, [$old[0]['id']]));
                    } elseif ([(string)$old[0]['medium_key'], (string)$old[0]['medium_sha256'], (int)$old[0]['medium_width'], (int)$old[0]['medium_height']] !== [(string)$medium[0], (string)$medium[1], (int)$medium[2], (int)$medium[3]]) {
                        throw new AppException('GALLERY_CONFLICT', '既有中尺寸預覽不同，拒絕覆寫');
                    }
                }
                // Preserve existing hidden/deleting status, names, order and album publication.
                $existing++; continue;
            }
            $values += ['original_name' => $r['original_name'], 'sort_order' => $r['sort_order'], 'status' => 'ready'];
            // GA51: number given at insert; the name date when the caller knows it (web upload), else the worker reads it later.
            $values['photo_no'] = gallery_next_photo_no($db, $aid);
            if (!empty($r['name_date'])) $values += ['taken_at' => $r['taken_at'] ?? null, 'name_date' => $r['name_date'], 'name_date_source' => $r['name_date_source']];
            if (isset($r['files']['medium'])) $values += ['medium_key' => $r['files']['medium']['key'], 'medium_sha256' => $r['files']['medium']['sha256'],
                'medium_width' => $r['medium_width'], 'medium_height' => $r['medium_height']];
            $columns = array_keys($values);
            $sql = 'INSERT INTO gallery_photos (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
            $db->prepare($sql)->execute(array_values($values)); $added++;
        }
        if ($apply) $db->commit(); else $db->rollBack();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return ['added' => $added, 'existing' => $existing, 'albums' => count($albums), 'applied' => $apply];
}
