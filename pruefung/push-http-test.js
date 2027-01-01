// push.php über einen echten PHP-Server und die App in Chromium: node pruefung/push-http-test.js <datenordner>
// BASE = Adresse der App (PHP-Server). Chromium mit Desktop-Kennung, weil Mitteilungen auf dem iPhone
// nur in der Home-Bildschirm-App gehen, was sich hier nicht nachstellen lässt.
const { chromium } = require('playwright');
const fs = require('fs');
const BASE = process.env.BASE, DATA = process.argv[2];
let fails = 0; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) fails++; };
const readGuarded = f => { try { const r = fs.readFileSync(`${DATA}/${f}`, 'utf8'); return JSON.parse(r.slice(r.indexOf('\n') + 1)); } catch (e) { return null; } };
(async () => {
  const info = await (await fetch(BASE + 'push.php?info')).json();
  ok(info.available === true && /^[A-Za-z0-9_-]{80,}$/.test(info.key), 'push.php liefert den öffentlichen Schlüssel');
  const raw = await (await fetch(BASE + 'data/config.php')).text();
  ok(!raw.includes('private') && !raw.includes('cron_token'), 'Schlüssel-Datei ist von außen nicht lesbar');
  const bad = await fetch(BASE + 'push.php?cron=falsch');
  ok(bad.status === 403, 'Hintergrund-Aufruf mit falschem Kennwort abgelehnt');
  const token = readGuarded('config.php').cron_token;
  const good = await (await fetch(BASE + 'push.php?cron=' + token)).text();
  ok(/^OK \d+/.test(good), 'Hintergrund-Aufruf mit richtigem Kennwort: ' + good.trim());
  const rej = await fetch(BASE + 'push.php', { method: 'POST', body: JSON.stringify({ action: 'subscribe', id: 'x'.repeat(20), endpoint: 'https://evil.example/p', keys: {}, times: ['12:30', '20:30'] }) });
  ok(rej.status === 400, 'Unbekannter Mitteilungsdienst wird abgelehnt');

  const b = await chromium.launch({ channel: 'chromium' }); // vollwertiges Chromium: nur das kann Mitteilungen
  const ctx = await b.newContext({ viewport: { width: 420, height: 900 }, permissions: ['notifications'] });
  await ctx.addInitScript(() => localStorage.setItem('nuv.intro', '9'));
  // Die Anmeldung beim Mitteilungsdienst (Apple/Google) ist hier nicht erreichbar: nur diesen Schritt ersetzen.
  const ecdh = require('crypto').createECDH('prime256v1'); ecdh.generateKeys();
  const fake = { endpoint: 'https://web.push.apple.com/QTestGeraet', keys: { p256dh: ecdh.getPublicKey().toString('base64url'), auth: require('crypto').randomBytes(16).toString('base64url') } };
  await ctx.addInitScript(f => {
    let current = null;
    const mk = () => ({ endpoint: f.endpoint, toJSON: () => f, unsubscribe: async () => { current = null; return true; } });
    PushManager.prototype.getSubscription = async function () { return current; };
    PushManager.prototype.subscribe = async function (opt) { if (!opt || !opt.applicationServerKey || opt.applicationServerKey.length !== 65) throw new Error('Schlüssel fehlt'); current = mk(); return current; };
  }, fake);
  const p = await ctx.newPage();
  const errs = []; p.on('pageerror', e => errs.push(e.message));
  await p.goto(BASE); await p.click('[data-action=start]'); await p.evaluate(() => navigator.serviceWorker.ready);
  // Einrichtung: Schalter „Erinnerungen 2× am Tag“ ist vorausgewählt, „Los geht's“ schaltet sie ein
  await p.waitForFunction(() => /eingeschaltet|nicht|ging|Synology/.test(document.getElementById('toast')?.textContent || ''), null, { timeout: 30000 }).catch(() => {});
  const toast = await p.textContent('#toast').catch(() => '');
  if (/eingeschaltet/.test(toast)) {
    let devs = readGuarded('geraete.php') || {};
    ok(Object.keys(devs).length === 1 && Object.values(devs)[0].times.join() === '12:30,20:30', 'Einrichtung: Erinnerungen standardmäßig eingeschaltet (12:30 und 20:30)');
    ok(!(await p.textContent('#view')).includes('Soll dich die App 2× am Tag erinnern?'), 'Kein Hinweis auf „Heute“, weil schon eingeschaltet');
    await p.click('[data-tab=settings]');
    await p.fill('#push-1', '21:15'); await p.dispatchEvent('#push-1', 'change'); await p.waitForTimeout(500);
    devs = readGuarded('geraete.php') || {};
    const d = Object.values(devs)[0] || {};
    ok(Object.keys(devs).length === 1 && d.times[1] === '21:15' && /^https:\/\//.test(d.endpoint) && d.tz, 'Gerät auf der Synology angemeldet (mit Uhrzeiten und Zeitzone)');
    ok(await p.isVisible('[data-action=pushtest]') && await p.isVisible('[data-action=pushoff]'), 'Eingeschaltet: Test und Ausschalten sichtbar');
    await p.fill('#push-0', '11:45'); await p.dispatchEvent('#push-0', 'change'); await p.waitForTimeout(500);
    ok(Object.values(readGuarded('geraete.php'))[0].times[0] === '11:45', 'Uhrzeit ändern meldet sie der Synology');
    await p.$eval('[data-action=pushtest]', b => b.click()); await p.waitForTimeout(1500);
    ok(/Mitteilungsdienst|gesendet/.test(await p.textContent('#toast')), 'Test-Mitteilung: Synology versucht zu senden (' + (await p.textContent('#toast')) + ')');
    await p.click('[data-tab=today]');
    ok(!(await p.textContent('#view')).includes('Soll dich die App 2× am Tag erinnern?'), 'Hinweis verschwindet nach dem Einschalten');
    await p.evaluate(() => { const t = new Date(); const d = new Date(t - t.getTimezoneOffset() * 6e4).toISOString().slice(0, 10);
      const e = {}; e[d] = { pain: 3, meals: [{ time: '12:00', text: 'Suppe', amount: 'normal' }], mood: 1, sleep: 4 }; localStorage.setItem('nuv.entries', JSON.stringify(e)); });
    await p.reload(); await p.click('[data-action=section][data-v=emo]'); await p.waitForTimeout(700);
    await p.$eval('[data-k=stress][data-v="1"]', b => b.click()); await p.waitForTimeout(800);
    const today = await p.evaluate(() => { const t = new Date(); return new Date(t - t.getTimezoneOffset() * 6e4).toISOString().slice(0, 10); });
    ok(Object.values(readGuarded('geraete.php'))[0].done === today, 'Alle vier Bereiche erfasst: Synology weiß, dass die zweite Erinnerung entfällt');
    await p.click('[data-tab=settings]'); await p.$eval('[data-action=pushoff]', b => b.click()); await p.waitForTimeout(800);
    ok(Object.keys(readGuarded('geraete.php') || {}).length === 0 && await p.isVisible('[data-action=pushon]'), 'Ausschalten meldet das Gerät ab');
    // Nach einem Update (bisher aus): „Was ist neu“ bietet „Erinnerungen einschalten“ an
    await p.evaluate(() => { localStorage.setItem('nuv.seenVersion', '"1.0.0"'); localStorage.removeItem('nuv.pushAsk'); });
    await p.reload(); await p.waitForSelector('.sheet-wrap.show [data-push]', { timeout: 5000 }).catch(() => {});
    ok(await p.isVisible('.sheet [data-push]'), '„Was ist neu“: Knopf „Erinnerungen einschalten“');
    await p.click('.sheet [data-push]'); await p.waitForTimeout(1200);
    ok(Object.keys(readGuarded('geraete.php') || {}).length === 1, 'Ein Tipp im „Was ist neu“-Fenster schaltet sie ein');
    // Beim Öffnen: Sind die Erinnerungen aus, fragt ein Fenster (Später = morgen wieder, Nein danke = nie wieder)
    await p.click('[data-tab=settings]'); await p.$eval('[data-action=pushoff]', b => b.click()); await p.waitForTimeout(800);
    await p.evaluate(() => localStorage.removeItem('nuv.pushAsk'));
    await p.reload(); await p.waitForTimeout(1500);
    ok(await p.isVisible('.sheet [data-later]') && (await p.textContent('.sheet')).includes('Sollen wir dich erinnern?'), 'Beim Öffnen: Fenster „Sollen wir dich erinnern?“');
    await p.click('.sheet [data-later]'); await p.reload(); await p.waitForTimeout(1500);
    ok(!(await p.$('.sheet')), '„Später“: heute nicht noch einmal');
    await p.evaluate(() => localStorage.setItem('nuv.pushLater', '"2000-01-01"'));
    await p.reload(); await p.waitForTimeout(1500);
    ok(await p.isVisible('.sheet [data-push]'), 'Am nächsten Tag fragt es wieder');
    await p.click('.sheet [data-push]'); await p.waitForTimeout(1200);
    ok(Object.keys(readGuarded('geraete.php') || {}).length === 1, 'Ein Tipp im Fenster schaltet die Erinnerungen ein');
    await p.click('[data-tab=settings]'); await p.$eval('[data-action=pushoff]', b => b.click()); await p.waitForTimeout(800);
    await p.reload(); await p.waitForTimeout(1500);
    ok(!(await p.$('.sheet')), 'Selbst ausgeschaltet: kein Nachfragen');
  } else {
    ok(false, 'Einschalten: ' + toast);
  }
  ok(errs.length === 0, 'Keine JS-Fehler ' + JSON.stringify(errs));
  await b.close();
  console.log(fails ? `${fails} FEHLER` : 'ALLES OK');
  process.exit(fails ? 1 : 0);
})();
