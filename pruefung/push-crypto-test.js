// Verschlüsselung und Signatur von push.php unabhängig prüfen (wie ein Mitteilungsdienst und das iPhone):
//   node pruefung/push-crypto-test.js
const crypto = require('crypto');
const { execFileSync } = require('child_process');
const path = require('path');
const b64u = b => Buffer.from(b).toString('base64url');
let fails = 0; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) fails++; };

// Schlüssel des „Geräts“
const ua = crypto.createECDH('prime256v1'); ua.generateKeys();
const authSecret = crypto.randomBytes(16);
const payload = JSON.stringify({ title: 'Ringtagebuch', body: 'Wie geht es dir bis jetzt? Trag kurz ein, was heute war. – äöü ✓', url: './' });
const php = `define('RT_TEST', 1); define('RT_DATA_DIR', sys_get_temp_dir()); require ${JSON.stringify(path.join(__dirname, '..', 'push.php'))};
$k = rt_ec_new(); $pem = ''; openssl_pkey_export($k, $pem); $v = ['private' => $pem, 'public' => rt_b64url(rt_ec_raw_public($k))];
echo json_encode(['body' => base64_encode(rt_encrypt($argv[1], $argv[2], $argv[3])), 'auth' => rt_vapid_auth('https://web.push.apple.com/QAbc', $v, 'https://raschket.synology.me')]);`;
const out = JSON.parse(execFileSync('php', ['-r', php, '--', payload, b64u(ua.getPublicKey()), b64u(authSecret)]).toString());

// Entschlüsseln nach RFC 8291 (aes128gcm)
const body = Buffer.from(out.body, 'base64');
const salt = body.subarray(0, 16), rs = body.readUInt32BE(16), idlen = body[20], asPub = body.subarray(21, 21 + idlen), ct = body.subarray(21 + idlen);
ok(rs === 4096 && idlen === 65, 'Kopf der verschlüsselten Nachricht');
const ecdh = ua.computeSecret(asPub);
const hkdf = (ikm, salt, info, len) => Buffer.from(crypto.hkdfSync('sha256', ikm, salt, info, len));
const ikm = hkdf(ecdh, authSecret, Buffer.concat([Buffer.from('WebPush: info\0'), ua.getPublicKey(), asPub]), 32);
const cek = hkdf(ikm, salt, Buffer.from('Content-Encoding: aes128gcm\0'), 16);
const nonce = hkdf(ikm, salt, Buffer.from('Content-Encoding: nonce\0'), 12);
const dec = crypto.createDecipheriv('aes-128-gcm', cek, nonce);
dec.setAuthTag(ct.subarray(ct.length - 16));
let plain = Buffer.concat([dec.update(ct.subarray(0, ct.length - 16)), dec.final()]);
ok(plain[plain.length - 1] === 2, 'Abschluss-Markierung des letzten Datensatzes');
plain = plain.subarray(0, plain.length - 1).toString('utf8');
ok(plain === payload, 'Entschlüsselt ergibt genau die Mitteilung (mit Umlauten)');

// VAPID-Signatur (RFC 8292) prüfen
const m = /^vapid t=([^.]+)\.([^.]+)\.([^,]+), k=(.+)$/.exec(out.auth);
ok(!!m, 'Anmeldung beim Mitteilungsdienst hat das richtige Format');
const claims = JSON.parse(Buffer.from(m[2], 'base64url'));
ok(claims.aud === 'https://web.push.apple.com' && claims.sub === 'https://raschket.synology.me' && claims.exp > Date.now() / 1000, 'Angaben in der Anmeldung (Dienst, Absender, Ablauf)');
const pub = Buffer.from(m[4], 'base64url');
const key = crypto.createPublicKey({ key: { kty: 'EC', crv: 'P-256', x: b64u(pub.subarray(1, 33)), y: b64u(pub.subarray(33)) }, format: 'jwk' });
ok(crypto.verify('sha256', Buffer.from(m[1] + '.' + m[2]), { key, dsaEncoding: 'ieee-p1363' }, Buffer.from(m[3], 'base64url')), 'Signatur ist gültig');
console.log(fails ? `${fails} FEHLER` : 'ALLES OK');
process.exit(fails ? 1 : 0);
