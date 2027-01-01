const CACHE = 'ringtagebuch-2.1.0'; // wird von werkzeug/paket.sh aus VERSION gesetzt
const FILES = ['./', 'index.html', 'style.css', 'app.js', 'manifest.json', 'icons.js', 'intro.js', 'icon.svg', 'icon-180.png', 'icon-192.png', 'icon-512.png'];

// Beim Installieren einer Version alle Dateien auf einmal frisch vom Server speichern (für offline).
self.addEventListener('install', e => {
  e.waitUntil(caches.open(CACHE).then(c => c.addAll(FILES.map(f => new Request(f, { cache: 'reload' })))).then(() => self.skipWaiting()));
});

// Sofort übernehmen. Alte Speicher danach löschen, ohne darauf zu warten.
self.addEventListener('activate', e => {
  e.waitUntil(self.clients.claim());
  setTimeout(() => caches.keys().then(keys => keys.filter(k => k !== CACHE).forEach(k => caches.delete(k))), 3000);
});
self.addEventListener('message', e => { if (e.data === 'skipWaiting') self.skipWaiting(); });

// Online: nicht eingreifen – der Browser lädt alles direkt und frisch von der DiskStation (die App fragt mit
// „no-cache“ nach). Nur offline kommt die beim Installieren gespeicherte Version.
// Grund: Greift der Offline-Speicher in jede Anfrage ein, konnte eine neue Version beim Update manchmal nicht
// übernehmen und das Öffnen der App blieb hängen (in Tests nachgestellt, siehe pruefung/update-test.js).
self.addEventListener('fetch', e => {
  const req = e.request;
  if (req.method !== 'GET' || self.navigator.onLine) return;
  const url = new URL(req.url);
  if (url.origin !== location.origin) return;
  e.respondWith(caches.match(req, { ignoreSearch: true })
    .then(r => r || (req.mode === 'navigate' ? caches.match('index.html') : fetch(req))));
});

// Mitteilungen von der DiskStation (Erinnerungen ans Tagebuch) – wie bei NununuMe
self.addEventListener('push', e => {
  let data = {};
  try { data = e.data ? e.data.json() : {}; } catch (err) { data = { body: e.data ? e.data.text() : '' }; }
  e.waitUntil(self.registration.showNotification(data.title || 'Ringtagebuch', {
    body: data.body || '', icon: 'icon-192.png', lang: 'de',
    tag: data.tag || 'erinnerung', renotify: true, data: { url: data.url || './' }
  }));
});
// Antippen öffnet die App bei „Heute“ (oder holt sie nach vorn, wenn sie schon offen ist)
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const target = new URL((e.notification.data && e.notification.data.url) || './', self.registration.scope).href;
  e.waitUntil((async () => {
    const list = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const c of list) {
      if (c.url.indexOf(self.registration.scope) === 0) { c.postMessage({ type: 'open-today' }); return c.focus(); }
    }
    return self.clients.openWindow(target);
  })());
});
