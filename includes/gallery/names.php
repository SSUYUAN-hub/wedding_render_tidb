<?php
// GA51: automatic photo names "AA-20261206-0001.jpg".
// Album codes AA..ZZ are given once per wedding in creation order (a counter row, so a deleted album's code is never
// reused); photo numbers are given once per album; the date is the EXIF shooting date, else the upload date, and the
// admin may choose a date for photos without one. Nothing here renames stored files: names are computed on display.

const GALLERY_NAME_HEAD_BYTES = 262144; // EXIF sits in the first APP1 segment, well inside the first 256 KB

function gallery_album_code(int $n): string {
    if ($n < 0 || $n >= 676) throw new AppException('GALLERY_INPUT', '相簿代碼已用完（AA～ZZ 共 676 本）');
    return chr(65 + intdiv($n, 26)) . chr(65 + $n % 26);
}

// Next free code for the wedding; the caller holds the admin lock / transaction.
function gallery_next_album_code(PDO $db, int $weddingId): string {
    $db->prepare('INSERT IGNORE INTO gallery_album_codes(wedding_id,next_code) VALUES(?,0)')->execute([$weddingId]);
    $query = $db->prepare('SELECT next_code FROM gallery_album_codes WHERE wedding_id=? FOR UPDATE'); $query->execute([$weddingId]);
    $n = (int)$query->fetchColumn(); $code = gallery_album_code($n);
    $db->prepare('UPDATE gallery_album_codes SET next_code=? WHERE wedding_id=?')->execute([$n + 1, $weddingId]);
    return $code;
}

// Shooting time from a JPEG's EXIF (DateTimeOriginal, else DateTimeDigitized, else DateTime), as 'Y-m-d H:i:s'.
function gallery_exif_taken(string $data): ?string {
    if (strlen($data) < 4 || substr($data, 0, 2) !== "\xFF\xD8") return null;
    $pos = 2; $len = strlen($data);
    while ($pos + 4 <= $len && $data[$pos] === "\xFF") {
        $marker = ord($data[$pos + 1]);
        if ($marker === 0xD9 || $marker === 0xDA) return null;            // end of image / start of scan: no EXIF
        if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) { $pos += 2; continue; }
        $size = unpack('n', substr($data, $pos + 2, 2))[1];
        if ($size < 2) return null;
        if ($marker === 0xE1 && substr($data, $pos + 4, 6) === "Exif\0\0") return gallery_tiff_taken(substr($data, $pos + 10, $size - 8));
        $pos += 2 + $size;
    }
    return null;
}
function gallery_tiff_taken(string $t): ?string {
    if (strlen($t) < 8) return null;
    $le = substr($t, 0, 2) === 'II'; if (!$le && substr($t, 0, 2) !== 'MM') return null;
    $u16 = fn(int $o) => $o + 2 <= strlen($t) ? unpack($le ? 'v' : 'n', substr($t, $o, 2))[1] : null;
    $u32 = fn(int $o) => $o + 4 <= strlen($t) ? unpack($le ? 'V' : 'N', substr($t, $o, 4))[1] : null;
    $entries = function (int $ifd) use ($t, $u16, $u32): array {
        $out = []; $count = $u16($ifd); if ($count === null || $count > 512) return $out;
        for ($i = 0; $i < $count; $i++) {
            $e = $ifd + 2 + 12 * $i; $tag = $u16($e); $type = $u16($e + 2); $n = $u32($e + 4); if ($tag === null || $n === null) break;
            $out[$tag] = ['type' => $type, 'count' => $n, 'value' => $u32($e + 8), 'inline' => substr($t, $e + 8, 4)];
        }
        return $out;
    };
    $text = function (?array $e) use ($t): ?string {
        if (!$e || $e['type'] !== 2 || $e['count'] < 19) return null;
        $s = $e['count'] <= 4 ? $e['inline'] : substr($t, (int)$e['value'], 19);
        if (!preg_match('/^(\d{4}):(\d{2}):(\d{2}) (\d{2}):(\d{2}):(\d{2})/', $s, $m)) return null;
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[1] < 1900 || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59) return null;
        return "$m[1]-$m[2]-$m[3] $m[4]:$m[5]:$m[6]";
    };
    $ifd0 = $u32(4); if ($ifd0 === null) return null;
    $main = $entries($ifd0); $exif = isset($main[0x8769]) ? $entries((int)$main[0x8769]['value']) : [];
    return $text($exif[0x9003] ?? null) ?? $text($exif[0x9004] ?? null) ?? $text($main[0x0132] ?? null);
}

function gallery_today(): string { return (new DateTimeImmutable('now', new DateTimeZone('Asia/Taipei')))->format('Y-m-d'); }

// Name fields for a new upload: EXIF date, else today's date (Taiwan).
function gallery_name_fields(string $head): array {
    $taken = gallery_exif_taken($head);
    return $taken ? ['taken_at' => $taken, 'name_date' => substr($taken, 0, 10), 'name_date_source' => 'exif']
        : ['taken_at' => null, 'name_date' => gallery_today(), 'name_date_source' => 'upload'];
}

// Next photo number in an album; the caller has locked the album row in its transaction.
function gallery_next_photo_no(PDO $db, string $albumId): int {
    $query = $db->prepare('SELECT next_photo_no FROM gallery_albums WHERE id=? FOR UPDATE'); $query->execute([$albumId]);
    $no = max(1, (int)$query->fetchColumn());
    $db->prepare('UPDATE gallery_albums SET next_photo_no=? WHERE id=?')->execute([$no + 1, $albumId]);
    return $no;
}

// Background pass (worker, when idle): codes for albums without one, numbers for photos without one (album order),
// then the name date of up to $limit photos, read from the first bytes of the original in storage.
function gallery_backfill_names(PDO $db, GalleryR2 $writer, int $limit = 10): int {
    static $skip = [];
    $done = 0;
    $albums = $db->query('SELECT id,wedding_id FROM gallery_albums WHERE code IS NULL ORDER BY created_at,id LIMIT 20')->fetchAll();
    foreach ($albums as $a) {
        $db->beginTransaction();
        try { $lock = $db->prepare('SELECT code FROM gallery_albums WHERE id=? FOR UPDATE'); $lock->execute([$a['id']]); if ($lock->fetchColumn() !== null) { $db->commit(); continue; } $db->prepare('UPDATE gallery_albums SET code=? WHERE id=? AND code IS NULL')->execute([gallery_next_album_code($db, (int)$a['wedding_id']), $a['id']]); $db->commit(); $done++; }
        catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
    $pending = $db->query('SELECT DISTINCT album_id FROM gallery_photos WHERE photo_no IS NULL LIMIT 20')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($pending as $aid) {
        $db->beginTransaction();
        try {
            $db->prepare('SELECT id FROM gallery_albums WHERE id=? FOR UPDATE')->execute([$aid]);
            $rows = $db->prepare('SELECT id FROM gallery_photos WHERE album_id=? AND photo_no IS NULL ORDER BY sort_order,id'); $rows->execute([$aid]);
            $set = $db->prepare('UPDATE gallery_photos SET photo_no=? WHERE id=? AND photo_no IS NULL');
            foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $id) { $set->execute([gallery_next_photo_no($db, $aid), $id]); $done++; }
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
    $query = $db->query("SELECT id,original_key,mime_type,created_at FROM gallery_photos WHERE name_date IS NULL AND status IN ('ready','hidden') ORDER BY created_at,id LIMIT " . (count($skip) + $limit));
    $reads = 0;
    foreach ($query->fetchAll() as $p) {
        if (isset($skip[$p['id']]) || $reads >= $limit) continue;
        $reads++;
        try { $head = $p['mime_type'] === 'image/jpeg' ? $writer->readHead($p['original_key'], GALLERY_NAME_HEAD_BYTES) : ''; }
        catch (Throwable $e) { $skip[$p['id']] = true; wedding_log('GALLERY_NAME_READ', $e); continue; } // try again after the worker restarts
        $taken = gallery_exif_taken($head);
        $db->prepare('UPDATE gallery_photos SET taken_at=?,name_date=?,name_date_source=? WHERE id=? AND name_date IS NULL')
            ->execute([$taken, $taken ? substr($taken, 0, 10) : substr((string)$p['created_at'], 0, 10), $taken ? 'exif' : 'upload', $p['id']]);
        $done++;
    }
    return $done;
}
