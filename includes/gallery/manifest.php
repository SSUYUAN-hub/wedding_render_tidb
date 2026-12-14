<?php
const GALLERY_PROFILE = 'webp-v2-400q80-fullq95';
const GALLERY_SUPPORTED_PROFILES = [GALLERY_PROFILE, 'webp-v1-400q80-2400q90'];
// GA37: optional grid-size derivative (long edge 2048, WebP q90), independent of the profile.
const GALLERY_MEDIUM_SPEC = 'm2048q90';
const GALLERY_MEDIUM_EDGE = 2048;
function gallery_medium_key(string $albumId, string $photoId): string { return 'family-gallery/medium/'.$albumId.'/'.$photoId.'-'.GALLERY_MEDIUM_SPEC.'.webp'; }

function gallery_uuid(mixed $v): bool {
    return is_string($v) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $v);
}
function gallery_manifest(string $path): array {
    $real = realpath($path);
    $root = str_replace('\\', '/', dirname(__DIR__, 2)) . '/';
    if ($real === false || !is_file($real) || !is_readable($real)
        || str_starts_with(strtolower(str_replace('\\', '/', $real)), strtolower($root))
        || filesize($real) > 67108864) {
        throw new AppException('GALLERY_MANIFEST', 'manifest 必須可讀且位於專案外，大小最多 64 MB');
    }
    $rows = []; $seen = []; $photoIds = []; $albumTitles = []; $weddingId = null;
    $handle = fopen($real, 'rb');
    try {
        while (($line = fgets($handle, 1048577)) !== false) {
            if (strlen($line) >= 1048576) throw new RuntimeException('line too long');
            $line = trim($line);
            if ($line === '') continue;
            $r = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($r) || ($r['version'] ?? null) !== 1 || !in_array($r['profile'] ?? null, GALLERY_SUPPORTED_PROFILES, true)) throw new RuntimeException('version');
            foreach (['album_id', 'photo_id'] as $field) if (!gallery_uuid($r[$field] ?? null)) throw new RuntimeException('uuid');
            foreach (['wedding_id','width','height','preview_width','preview_height','thumbnail_width','thumbnail_height'] as $field) {
                if (!is_int($r[$field] ?? null) || $r[$field] < 1 || $r[$field] > 100000) throw new RuntimeException('integer');
            }
            if (!is_int($r['sort_order'] ?? null) || $r['sort_order'] < 0 || $r['sort_order'] > 2147483647) throw new RuntimeException('sort');
            if ($r['profile'] === GALLERY_PROFILE && ($r['preview_width'] !== $r['width'] || $r['preview_height'] !== $r['height'])) throw new RuntimeException('full preview size');
            foreach (['album_title' => 150, 'original_name' => 255] as $field => $limit) {
                $v = $r[$field] ?? null;
                if (!is_string($v) || !preg_match('//u', $v) || mb_strlen($v) < 1 || mb_strlen($v) > $limit
                    || preg_match('/[\x00-\x1f\x7f]/', $v)) throw new RuntimeException('text');
            }
            if (!is_string($r['sha256'] ?? null) || !preg_match('/^[0-9a-f]{64}$/D', $r['sha256'])) throw new RuntimeException('hash');
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$r['mime_type'] ?? ''] ?? null;
            if ($ext === null || ($r['taken_at'] ?? null) !== null) throw new RuntimeException('mime or unsupported date');
            foreach (['original','thumbnail','preview'] as $kind) {
                $f = $r['files'][$kind] ?? null;
                $expected = 'family-gallery/' . $kind . '/' . $r['album_id'] . '/' . $r['photo_id']
                    . ($kind === 'original' ? '.' . $ext : '-' . $r['profile'] . '.webp');
                if (!is_array($f) || ($f['key'] ?? null) !== $expected || !is_int($f['size'] ?? null)
                    || $f['size'] < 1 || $f['size'] > 268435456 || !is_string($f['sha256'] ?? null)
                    || !preg_match('/^[0-9a-f]{64}$/D', $f['sha256'])
                    || ($f['mime'] ?? null) !== ($kind === 'original' ? $r['mime_type'] : 'image/webp')) throw new RuntimeException('object');
            }
            $kinds = ['original','thumbnail','preview'];
            if (isset($r['files']['medium'])) {
                $f = $r['files']['medium'];$kinds[] = 'medium';
                if (!is_array($f) || ($f['key'] ?? null) !== gallery_medium_key($r['album_id'], $r['photo_id']) || !is_int($f['size'] ?? null)
                    || $f['size'] < 1 || $f['size'] > 268435456 || !is_string($f['sha256'] ?? null) || !preg_match('/^[0-9a-f]{64}$/D', $f['sha256'])
                    || ($f['mime'] ?? null) !== 'image/webp') throw new RuntimeException('medium object');
                foreach (['medium_width','medium_height'] as $field) if (!is_int($r[$field] ?? null) || $r[$field] < 1 || $r[$field] > GALLERY_MEDIUM_EDGE) throw new RuntimeException('medium size');
            }
            if (!is_array($r['files']) || array_diff(array_keys($r['files']), $kinds)) throw new RuntimeException('object kinds');
            if ($r['files']['original']['sha256'] !== $r['sha256']) throw new RuntimeException('hash mismatch');
            $identity = $r['album_id'] . '/' . $r['sha256'];
            if (isset($seen[$identity]) || isset($photoIds[$r['photo_id']])) throw new RuntimeException('duplicate');
            if ($weddingId !== null && $weddingId !== $r['wedding_id']) throw new RuntimeException('multiple weddings');
            $weddingId = $r['wedding_id'];
            if (isset($albumTitles[$r['album_id']]) && $albumTitles[$r['album_id']] !== $r['album_title']) throw new RuntimeException('album conflict');
            $albumTitles[$r['album_id']] = $r['album_title'];
            $seen[$identity] = true; $photoIds[$r['photo_id']] = true; $rows[] = $r;
            if (count($rows) > 10000) throw new RuntimeException('too many');
        }
        if (!$rows) throw new RuntimeException('empty');
    } catch (Throwable $e) {
        throw new AppException('GALLERY_MANIFEST', 'manifest 格式、範圍、影像規格或重複內容檢查失敗');
    } finally { fclose($handle); }
    return $rows;
}
