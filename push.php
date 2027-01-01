<?php
/*
 * Ringtagebuch – Mitteilungen (Web Push, RFC 8030/8291/8292) ohne Zusatzbibliotheken.
 * Aufbau und Verschlüsselung wie bei NununuMe. Gespeichert wird NUR, welches Gerät zu welchen Uhrzeiten
 * erinnert werden will (Geräte-Kennung, Mitteilungsadresse, Uhrzeiten, Zeitzone, „heute schon alles erfasst“).
 * Tagebuch-Einträge erreichen die DiskStation nie.
 *
 *   GET  push.php?info            → { available, key }  (öffentlicher VAPID-Schlüssel)
 *   POST push.php  {action: subscribe|unsubscribe|done|test, id, …}
 *   GET  push.php?cron=<token>    → fällige Erinnerungen senden (Hintergrund-Aufgabe alle 5 Minuten)
 */

const RT_GUARD = "<?php http_response_code(404); exit; ?>\n";
const RT_MAX_DEVICES = 10;
const RT_WINDOW_MIN = 180; // verpasste Erinnerung (z. B. DiskStation war aus) höchstens 3 Stunden später nachholen

function rt_dir()
{
    return defined('RT_DATA_DIR') ? RT_DATA_DIR : __DIR__ . '/data';
}
function rt_path($name)
{
    return rt_dir() . '/' . $name;
}
function rt_read($name)
{
    $raw = @file_get_contents(rt_path($name));
    if ($raw === false) {
        return [];
    }
    $pos = strpos($raw, "\n");
    $data = json_decode($pos === false ? '' : substr($raw, $pos + 1), true);
    return is_array($data) ? $data : [];
}
function rt_write($name, array $data)
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    // Dateien enden auf .php und beginnen mit einem Schutzkopf: sie werden nie als Text ausgeliefert
    $tmp = rt_dir() . '/tmp-' . bin2hex(random_bytes(6)) . '.php';
    if (@file_put_contents($tmp, RT_GUARD . $json) === false) {
        return false;
    }
    if (!@rename($tmp, rt_path($name))) {
        @unlink($tmp);
        return false;
    }
    return true;
}
function rt_lock()
{
    $l = @fopen(rt_path('lock.php'), 'c');
    if ($l) {
        flock($l, LOCK_EX);
    }
    return $l;
}
function rt_unlock($l)
{
    if ($l) {
        flock($l, LOCK_UN);
        fclose($l);
    }
}

/* ---------- Verschlüsselung und Signatur (wie NununuMe) ---------- */

function rt_b64url($bin)
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}
function rt_b64url_dec($s)
{
    $s = strtr((string) $s, '-_', '+/');
    $d = base64_decode($s . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    return $d === false ? '' : $d;
}
function rt_available()
{
    return function_exists('openssl_pkey_derive') && function_exists('hash_hkdf')
        && in_array('aes-128-gcm', openssl_get_cipher_methods(), true)
        && (function_exists('curl_init') || (ini_get('allow_url_fopen') && in_array('https', stream_get_wrappers(), true)));
}
function rt_ec_new()
{
    return @openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
}
function rt_ec_raw_public($key)
{
    $d = openssl_pkey_get_details($key);
    if (!$d || empty($d['ec']['x']) || empty($d['ec']['y'])) {
        return null;
    }
    return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
}
function rt_ec_pub_pem($raw65)
{
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw65;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}
function rt_der_to_raw($der)
{
    $pos = 2;
    if (ord($der[1]) & 0x80) {
        $pos += ord($der[1]) & 0x7f;
    }
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $pos++;
        $len = ord($der[$pos]);
        $pos++;
        $out .= str_pad(ltrim(substr($der, $pos, $len), "\0"), 32, "\0", STR_PAD_LEFT);
        $pos += $len;
    }
    return $out;
}
/** Schlüssel und Hintergrund-Kennwort beim ersten Aufruf erzeugen (in data/config.php) */
function rt_config()
{
    $cfg = rt_read('config.php');
    if (!empty($cfg['vapid']['private']) && !empty($cfg['cron_token'])) {
        return $cfg;
    }
    $l = rt_lock();
    $cfg = rt_read('config.php');
    if (empty($cfg['vapid']['private']) && rt_available()) {
        $key = rt_ec_new();
        $pem = '';
        if ($key && openssl_pkey_export($key, $pem) && ($pub = rt_ec_raw_public($key))) {
            $cfg['vapid'] = ['private' => $pem, 'public' => rt_b64url($pub)];
        }
    }
    if (empty($cfg['cron_token'])) {
        $cfg['cron_token'] = rt_b64url(random_bytes(24));
    }
    rt_write('config.php', $cfg);
    rt_unlock($l);
    return $cfg;
}
function rt_encrypt($payload, $p256dh, $auth)
{
    $ua = rt_b64url_dec($p256dh);
    $secret = rt_b64url_dec($auth);
    if (strlen($ua) !== 65 || $ua[0] !== "\x04" || strlen($secret) < 16) {
        return null;
    }
    $eph = rt_ec_new();
    $as = $eph ? rt_ec_raw_public($eph) : null;
    $uaKey = openssl_pkey_get_public(rt_ec_pub_pem($ua));
    if (!$as || !$uaKey) {
        return null;
    }
    $ecdh = openssl_pkey_derive($uaKey, $eph, 32);
    if ($ecdh === false) {
        return null;
    }
    $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $ua . $as, $secret);
    $salt = random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $tag = '';
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    return $ct === false ? null : $salt . pack('N', 4096) . chr(65) . $as . $ct . $tag;
}
function rt_vapid_auth($endpoint, array $vapid, $sub)
{
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    $h = rt_b64url(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $c = rt_b64url(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $sub], JSON_UNESCAPED_SLASHES));
    $der = '';
    $priv = openssl_pkey_get_private($vapid['private']);
    if (!$priv || !openssl_sign($h . '.' . $c, $der, $priv, OPENSSL_ALGO_SHA256)) {
        return null;
    }
    return 'vapid t=' . $h . '.' . $c . '.' . rt_b64url(rt_der_to_raw($der)) . ', k=' . $vapid['public'];
}
/** Nur echte Mitteilungsdienste anschreiben (Apple, Google/Android, Mozilla, Microsoft) */
function rt_endpoint_ok($url)
{
    if (!is_string($url) || strlen($url) > 1000 || strpos($url, 'https://') !== 0) {
        return false;
    }
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    return (bool) preg_match('/(^|\.)(fcm\.googleapis\.com|android\.googleapis\.com|push\.apple\.com|push\.services\.mozilla\.com|notify\.windows\.com)$/', $host);
}
/** Eine Mitteilung senden. Rückgabe: HTTP-Status des Mitteilungsdienstes (0 = Fehler) */
function rt_send(array $dev, array $msg, array $cfg)
{
    if (isset($GLOBALS['rt_sender'])) { // für die Tests
        return call_user_func($GLOBALS['rt_sender'], $dev, $msg);
    }
    if (!rt_endpoint_ok($dev['endpoint']) || empty($cfg['vapid'])) {
        return 0;
    }
    $body = rt_encrypt(json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $dev['p256dh'], $dev['auth']);
    $sub = !empty($dev['base']) ? $dev['base'] : 'mailto:ringtagebuch@localhost';
    $auth = rt_vapid_auth($dev['endpoint'], $cfg['vapid'], $sub);
    if ($body === null || $auth === null) {
        return 0;
    }
    $headers = ['Authorization: ' . $auth, 'Content-Encoding: aes128gcm', 'Content-Type: application/octet-stream',
        'TTL: ' . (RT_WINDOW_MIN * 60), 'Urgency: normal', 'Topic: ringtagebuch'];
    if (function_exists('curl_init')) {
        $ch = curl_init($dev['endpoint']);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'content' => $body, 'timeout' => 10, 'ignore_errors' => true,
        'header' => implode("\r\n", $headers) . "\r\nContent-Length: " . strlen($body)]]);
    @file_get_contents($dev['endpoint'], false, $ctx);
    return !empty($http_response_header[0]) && preg_match('~\s(\d{3})\s~', $http_response_header[0], $m) ? (int) $m[1] : 0;
}

/* ---------- Geräte und fällige Erinnerungen ---------- */

const RT_TEXTS = [
    ['title' => 'Ringtagebuch', 'body' => 'Wie geht es dir bis jetzt? Trag kurz ein, was heute war.'],
    ['title' => 'Ringtagebuch', 'body' => 'Zeit fürs Tagebuch – wie war dein Tag?'],
];
function rt_hm($hm)
{
    return is_string($hm) && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $hm, $m) ? (int) $m[1] * 60 + (int) $m[2] : null;
}
function rt_tz($tz)
{
    try {
        return new DateTimeZone(is_string($tz) && $tz !== '' ? $tz : 'Europe/Berlin');
    } catch (Exception $e) {
        return new DateTimeZone('Europe/Berlin');
    }
}
/** Alle Geräte durchgehen und fällige Erinnerungen senden. $now: Unix-Zeit (für Tests änderbar) */
function rt_run_due($now = null)
{
    $now = $now ?: time();
    $cfg = rt_config();
    $l = rt_lock();
    $devs = rt_read('geraete.php');
    $sent = 0;
    foreach ($devs as $id => &$d) {
        $local = (new DateTime('@' . $now))->setTimezone(rt_tz(isset($d['tz']) ? $d['tz'] : ''));
        $today = $local->format('Y-m-d');
        $min = (int) $local->format('G') * 60 + (int) $local->format('i');
        foreach ($d['times'] as $i => $t) {
            $tm = rt_hm($t);
            if ($tm === null || $min < $tm || $min >= $tm + RT_WINDOW_MIN) {
                continue;
            }
            if (isset($d['sent'][$i]) && $d['sent'][$i] === $today) {
                continue;
            }
            $d['sent'][$i] = $today;
            if (isset($d['done']) && $d['done'] === $today) {
                continue; // heute schon alles erfasst: nicht stören
            }
            $code = rt_send($d, RT_TEXTS[$i] + ['url' => './', 'tag' => 'erinnerung'], $cfg);
            if ($code === 404 || $code === 410) {
                $d['gone'] = true; // Gerät hat Mitteilungen abbestellt oder die App gelöscht
            } elseif ($code >= 200 && $code < 300) {
                $sent++;
            }
        }
    }
    unset($d);
    $devs = array_filter($devs, function ($d) {
        return empty($d['gone']);
    });
    rt_write('geraete.php', $devs);
    rt_unlock($l);
    return $sent;
}
function rt_times($in)
{
    $t = isset($in['times']) && is_array($in['times']) ? array_values($in['times']) : [];
    if (count($t) !== 2 || rt_hm($t[0]) === null || rt_hm($t[1]) === null) {
        return null;
    }
    return [$t[0], $t[1]];
}
function rt_id($in)
{
    return isset($in['id']) && is_string($in['id']) && preg_match('/^[A-Za-z0-9_-]{16,64}$/', $in['id']) ? $in['id'] : null;
}
/** Anfrage aus der App bearbeiten. Rückgabe: [HTTP-Status, Antwort] */
function rt_handle(array $in, $base)
{
    $action = isset($in['action']) ? $in['action'] : '';
    $id = rt_id($in);
    if (!$id) {
        return [400, ['error' => 'Ungültige Geräte-Kennung.']];
    }
    $cfg = rt_config();
    $l = rt_lock();
    $devs = rt_read('geraete.php');
    $res = [200, ['ok' => true]];
    if ($action === 'subscribe') {
        $endpoint = isset($in['endpoint']) ? $in['endpoint'] : '';
        $p256dh = isset($in['keys']['p256dh']) && is_string($in['keys']['p256dh']) ? $in['keys']['p256dh'] : '';
        $auth = isset($in['keys']['auth']) && is_string($in['keys']['auth']) ? $in['keys']['auth'] : '';
        $times = rt_times($in);
        if (!rt_endpoint_ok($endpoint) && !isset($GLOBALS['rt_sender'])) {
            $res = [400, ['error' => 'Dieser Browser nutzt einen unbekannten Mitteilungsdienst.']];
        } elseif (strlen(rt_b64url_dec($p256dh)) !== 65 || strlen(rt_b64url_dec($auth)) < 16) {
            $res = [400, ['error' => 'Die Anmeldedaten des Geräts sind unvollständig.']];
        } elseif (!$times) {
            $res = [400, ['error' => 'Bitte zwei gültige Uhrzeiten angeben.']];
        } else {
            $old = isset($devs[$id]) ? $devs[$id] : [];
            unset($devs[$id]);
            $devs[$id] = [
                'endpoint' => $endpoint, 'p256dh' => $p256dh, 'auth' => $auth, 'times' => $times,
                'tz' => rt_tz(isset($in['tz']) ? $in['tz'] : '')->getName(),
                'base' => $base, 'sent' => isset($old['sent']) ? $old['sent'] : [], 'done' => isset($old['done']) ? $old['done'] : '',
                'created' => isset($old['created']) ? $old['created'] : time(),
            ];
            // Eine Uhrzeit, die heute schon vorbei ist, nicht sofort nachholen (erst ab morgen)
            $local = (new DateTime('now'))->setTimezone(rt_tz($devs[$id]['tz']));
            foreach ($times as $i => $t) {
                if (!isset($old['times'][$i]) || $old['times'][$i] !== $t) {
                    $min = (int) $local->format('G') * 60 + (int) $local->format('i');
                    $devs[$id]['sent'][$i] = $min >= rt_hm($t) ? $local->format('Y-m-d') : '';
                }
            }
            $devs = array_slice($devs, -RT_MAX_DEVICES, null, true);
        }
    } elseif ($action === 'unsubscribe') {
        unset($devs[$id]);
    } elseif ($action === 'done') {
        $date = isset($in['date']) && is_string($in['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $in['date']) ? $in['date'] : '';
        if (isset($devs[$id]) && $date) {
            $devs[$id]['done'] = $date;
        }
    } elseif ($action === 'test') {
        if (!isset($devs[$id])) {
            $res = [404, ['error' => 'Dieses Gerät ist nicht angemeldet.']];
        } else {
            $code = rt_send($devs[$id], ['title' => 'Ringtagebuch', 'body' => 'So sehen deine Erinnerungen aus. ✓', 'url' => './', 'tag' => 'test'], $cfg);
            $res = $code >= 200 && $code < 300 ? [200, ['ok' => true]] : [502, ['error' => 'Der Mitteilungsdienst hat nicht angenommen (' . $code . ').']];
        }
    } else {
        $res = [400, ['error' => 'Unbekannte Aktion.']];
    }
    rt_write('geraete.php', $devs);
    rt_unlock($l);
    return $res;
}

/* ---------- Aufruf über das Netz ---------- */

if (!defined('RT_TEST')) {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (!is_dir(rt_dir())) {
        @mkdir(rt_dir(), 0770);
    }
    if (isset($_GET['cron'])) {
        header('Content-Type: text/plain; charset=utf-8');
        $cfg = rt_config();
        if (!hash_equals((string) $cfg['cron_token'], (string) $_GET['cron'])) {
            http_response_code(403);
            exit("FEHLER falsches Kennwort\n");
        }
        echo 'OK ' . rt_run_due() . "\n";
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $cfg = rt_config();
        $ok = rt_available() && !empty($cfg['vapid']['public']) && is_writable(rt_dir());
        echo json_encode(['available' => $ok, 'key' => $ok ? $cfg['vapid']['public'] : null]);
        exit;
    }
    $in = json_decode((string) file_get_contents('php://input', false, null, 0, 20000), true);
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $host = isset($_SERVER['HTTP_HOST']) ? preg_replace('/[^A-Za-z0-9.:-]/', '', $_SERVER['HTTP_HOST']) : '';
    [$code, $out] = rt_handle(is_array($in) ? $in : [], $https && $host !== '' ? 'https://' . $host : '');
    http_response_code($code);
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
}
