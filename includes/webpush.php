<?php
// 自己實作的 Web Push 發送函式（不依賴 composer 套件，純用 PHP 內建的 openssl/curl/hash）
// 實作依據：RFC 8291（Message Encryption for Web Push，aes128gcm）＋ RFC 8292（VAPID）
// 需要 PHP 8.1 以上（openssl_pkey_derive 函式），這個系統確認是用 PHP 8.3

require_once __DIR__ . '/push_config.php';

function wp_b64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function wp_b64url_decode(string $data): string {
    $data = strtr($data, '-_', '+/');
    $pad = strlen($data) % 4;
    if ($pad) $data .= str_repeat('=', 4 - $pad);
    return base64_decode($data);
}

// RFC5869 HKDF 的 Extract / Expand 兩個步驟要分開做，不能用 PHP 內建的 hash_hkdf()，
// 因為 hash_hkdf() 一定會把 extract 跟 expand 綁在一起做，RFC8291 的流程裡
// 有些地方只需要單獨的 extract（PRK_key）、有些只需要單獨的 expand（IKM／CEK／NONCE）。
function wp_hkdf_extract(string $salt, string $ikm): string {
    return hash_hmac('sha256', $ikm, $salt, true);
}

function wp_hkdf_expand(string $prk, string $info, int $length): string {
    $t = '';
    $okm = '';
    $counter = 1;
    while (strlen($okm) < $length) {
        $t = hash_hmac('sha256', $t . $info . chr($counter), $prk, true);
        $okm .= $t;
        $counter++;
    }
    return substr($okm, 0, $length);
}

// ECDSA 簽章 openssl_sign() 產生的是 DER 編碼，JWS(ES256) 需要的是固定長度 r||s（各 32 bytes）
function wp_der_sig_to_rs(string $der): string {
    $offset = 2; // skip SEQUENCE tag + length
    // r
    if (ord($der[$offset]) !== 0x02) throw new Exception('簽章格式錯誤');
    $offset++;
    $rLen = ord($der[$offset]); $offset++;
    $r = substr($der, $offset, $rLen); $offset += $rLen;
    // s
    if (ord($der[$offset]) !== 0x02) throw new Exception('簽章格式錯誤');
    $offset++;
    $sLen = ord($der[$offset]); $offset++;
    $s = substr($der, $offset, $sLen);

    $r = ltrim($r, "\x00");
    $s = ltrim($s, "\x00");
    $r = str_pad($r, 32, "\x00", STR_PAD_LEFT);
    $s = str_pad($s, 32, "\x00", STR_PAD_LEFT);
    return $r . $s;
}

// 產生 VAPID 用的 JWT（ES256 簽章），aud 要是推播服務端點的 origin
function wp_build_vapid_jwt(string $audience, string $subjectMailto, string $vapidPrivatePem): string {
    $header = wp_b64url_encode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $claims = wp_b64url_encode(json_encode([
        'aud' => $audience,
        'exp' => time() + 12 * 3600,
        'sub' => $subjectMailto,
    ]));
    $signingInput = $header . '.' . $claims;

    $key = openssl_pkey_get_private($vapidPrivatePem);
    if (!$key) throw new Exception('VAPID 私鑰讀取失敗');
    $ok = openssl_sign($signingInput, $derSig, $key, OPENSSL_ALGO_SHA256);
    if (!$ok) throw new Exception('VAPID 簽章失敗');

    $rawSig = wp_der_sig_to_rs($derSig);
    return $signingInput . '.' . wp_b64url_encode($rawSig);
}

// 依 RFC8291 把訊息內容加密成 aes128gcm 格式
// $receiverP256dhB64 / $receiverAuthB64：瀏覽器訂閱時給的 p256dh / auth（base64url 字串）
function wp_encrypt_payload(string $plaintext, string $receiverP256dhB64, string $receiverAuthB64): string {
    $receiverPubRaw = wp_b64url_decode($receiverP256dhB64); // 65 bytes，0x04開頭的未壓縮公鑰
    $authSecret     = wp_b64url_decode($receiverAuthB64);   // 16 bytes

    if (strlen($receiverPubRaw) !== 65 || $receiverPubRaw[0] !== "\x04") {
        throw new Exception('訂閱的 p256dh 金鑰格式不正確');
    }

    // 把對方的未壓縮 EC 公鑰包成 PEM，才能用 openssl_pkey_derive
    $receiverPubPem = wp_raw_ec_pubkey_to_pem($receiverPubRaw);
    $receiverPubKey = openssl_pkey_get_public($receiverPubPem);
    if (!$receiverPubKey) throw new Exception('訂閱公鑰讀取失敗');

    // 產生這次訊息專用的臨時（ephemeral）EC 金鑰對
    $ephemeral = openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name' => 'prime256v1',
    ]);
    if (!$ephemeral) throw new Exception('臨時金鑰產生失敗');
    $ephemeralDetails = openssl_pkey_get_details($ephemeral);
    $asPublicRaw = "\x04" . $ephemeralDetails['ec']['x'] . $ephemeralDetails['ec']['y'];
    if (strlen($asPublicRaw) !== 65) throw new Exception('臨時公鑰長度不正確');

    // ECDH：算出共享密鑰
    $sharedSecret = openssl_pkey_derive($receiverPubKey, $ephemeral);
    if ($sharedSecret === false) throw new Exception('ECDH 計算失敗');

    // RFC8291 的 HKDF 鏈（extract 跟 expand 要分開呼叫，見上面的說明）
    $prkKey = wp_hkdf_extract($authSecret, $sharedSecret);
    $keyInfo = "WebPush: info\x00" . $receiverPubRaw . $asPublicRaw;
    $ikm = wp_hkdf_expand($prkKey, $keyInfo, 32);

    $salt = random_bytes(16);
    $prk  = wp_hkdf_extract($salt, $ikm);
    $cek  = wp_hkdf_expand($prk, "Content-Encoding: aes128gcm\x00", 16);
    $nonce = wp_hkdf_expand($prk, "Content-Encoding: nonce\x00", 12);

    // 單一 record，結尾補一個 delimiter byte 0x02，不另外加 padding
    $record = $plaintext . "\x02";

    $ciphertext = openssl_encrypt($record, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($ciphertext === false) throw new Exception('內容加密失敗');

    $rs = strlen($record) + 16; // record size 只要大於等於實際密文長度即可
    $header = $salt . pack('N', $rs) . chr(65) . $asPublicRaw; // idlen=65, keyid=臨時公鑰

    return $header . $ciphertext . $tag;
}

// 把未壓縮格式 (0x04 || X || Y) 的 EC 公鑰轉成 PEM，才能用 openssl_pkey_get_public()
function wp_raw_ec_pubkey_to_pem(string $raw): string {
    // SubjectPublicKeyInfo for prime256v1(P-256)，固定前綴 + 公鑰點
    $prefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
    $der = $prefix . $raw;
    $b64 = chunk_split(base64_encode($der), 64, "\n");
    return "-----BEGIN PUBLIC KEY-----\n" . $b64 . "-----END PUBLIC KEY-----\n";
}

// 發送一則推播給一個訂閱裝置
// $subscription = ['endpoint' => ..., 'p256dh' => ..., 'auth' => ...]
// 回傳 ['ok' => bool, 'code' => int, 'body' => string, 'expired' => bool]
function wp_send_notification(array $subscription, array $payload, array $vapid): array {
    $plaintext = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $body = wp_encrypt_payload($plaintext, $subscription['p256dh'], $subscription['auth']);

    $endpoint = $subscription['endpoint'];
    $origin = parse_url($endpoint, PHP_URL_SCHEME) . '://' . parse_url($endpoint, PHP_URL_HOST);
    $jwt = wp_build_vapid_jwt($origin, $vapid['subject'], $vapid['private_pem']);

    $headers = [
        'Content-Type: application/octet-stream',
        'Content-Encoding: aes128gcm',
        'TTL: 86400',
        'Authorization: vapid t=' . $jwt . ', k=' . $vapid['public_b64url'],
    ];

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $respBody = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // 404/410 表示這個訂閱已經失效（使用者清過瀏覽器資料、解除授權等），呼叫端可以把它從資料庫刪掉
    $expired = in_array($code, [404, 410], true);

    return ['ok' => $code >= 200 && $code < 300, 'code' => $code, 'body' => (string)$respBody, 'expired' => $expired];
}

// 發送「有賓客已報到但尚未安排座位」的推播，給所有有座位安排權限、且開啟過提醒的使用者
// 推播的任何失敗（設定、查詢、發送）都不能讓報到流程中斷：例外全部攔下，只記錄固定分類
function wp_notify_seat_needed(PDO $db, string $guestName): void {
    // 停用時：不查訂閱、不讀私鑰、不發送
    if (!wp_push_enabled()) return;

    try {
        $vapid = wp_vapid_config();

        $stmt = $db->query("
            SELECT ps.id AS sub_id, ps.endpoint, ps.p256dh, ps.auth, g.permissions, g.is_locked
            FROM push_subscriptions ps
            JOIN users u ON u.id = ps.user_id
            JOIN `groups` g ON g.id = u.group_id
            WHERE u.status = 'active'
        ");
        $rows = $stmt->fetchAll();
        if (!$rows) return;

        $payload = [
            'title' => '有賓客已報到但尚未安排座位',
            'body'  => $guestName . ' 已報到，請協助安排桌次',
            'url'   => '/wedding/pages/seat_queue.php',
        ];

        foreach ($rows as $row) {
            $perms = json_decode($row['permissions'], true) ?: [];
            $hasSeats = seat_edit_allowed($perms, $row['is_locked'] == 1); // G37：只通知能調整座位的人（座位安排＋編輯權限）
            if (!$hasSeats) continue;

            try {
                $result = wp_send_notification([
                    'endpoint' => $row['endpoint'],
                    'p256dh'   => $row['p256dh'],
                    'auth'     => $row['auth'],
                ], $payload, $vapid);

                if ($result['expired']) {
                    $db->prepare("DELETE FROM push_subscriptions WHERE id = ?")->execute([$row['sub_id']]);
                }
            } catch (Throwable $e) {
                wedding_log('PUSH_SEND', $e); // 不記錄原始訊息（可能含訂閱端點）
            }
        }
    } catch (Throwable $e) {
        wedding_log('PUSH_SEND', $e);
    }
}
