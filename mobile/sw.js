/* zenX Mobile service worker: app shell cache only.
   Store API responses are never cached here (the app keeps its own
   read-only snapshot in localStorage with a stale banner).
   HTML/JS/CSS are network-first so fixes reach phones immediately;
   cache is only the offline fallback. */
const CACHE = 'zenx-mobile-v21';
const SHELL = ['./', 'index.html', 'style.css?v=21', 'app.js?v=21', 'demo.js?v=21',
  'manifest.webmanifest', 'icons/icon-192.png', 'icons/icon-512.png'];
self.addEventListener('install', e => {
  e.waitUntil(caches.open(CACHE).then(c => c.addAll(SHELL)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(keys =>
    Promise.all(keys.filter(k => k !== CACHE).map(k => caches.delete(k)))
  ).then(() => self.clients.claim()));
});
self.addEventListener('fetch', e => {
  const url = new URL(e.request.url);
  if (url.search.includes('zenx_store_manager_api')) return;
  if (e.request.method !== 'GET') return;
  const isCode = /\.(html|js|css)$/.test(url.pathname) || url.pathname.endsWith('/');
  if (isCode) {
    e.respondWith(fetch(e.request).then(res => {
      if (res.ok && url.origin === self.location.origin) {
        const copy = res.clone();
        caches.open(CACHE).then(c => c.put(e.request, copy));
      }
      return res;
    }).catch(() => caches.match(e.request, { ignoreSearch: true })
      .then(hit => hit || caches.match('index.html'))));
    return;
  }
  e.respondWith(
    caches.match(e.request, { ignoreSearch: true }).then(hit =>
      hit || fetch(e.request).then(res => {
        if (res.ok && url.origin === self.location.origin) {
          const copy = res.clone();
          caches.open(CACHE).then(c => c.put(e.request, copy));
        }
        return res;
      }).catch(() => caches.match('index.html'))
    )
  );
});

/* ---- Web Push: locked-phone new-order notifications ---- */
self.addEventListener('push', e => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch { d = { body: e.data ? e.data.text() : '' }; }
  const title = d.title || 'New order';
  e.waitUntil(self.registration.showNotification(title, {
    body: d.body || '',
    icon: 'icons/icon-192.png',
    badge: 'icons/icon-192.png',
    tag: d.tag || 'zenx-order',
    renotify: true,
    requireInteraction: true,
    silent: false,
    vibrate: [250, 120, 250, 120, 400],
    data: { orderId: d.order_id || 0, url: d.url || './' },
  }));
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const orderId = e.notification.data?.orderId || 0;
  const target = new URL(e.notification.data?.url || './', self.registration.scope).href;
  e.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
    for (const client of list) {
      if (client.url.startsWith(self.registration.scope) && 'focus' in client) {
        client.postMessage({ type: 'zenx-open-order', orderId });
        return client.focus();
      }
    }
    return clients.openWindow(target);
  }));
});
/* Remember store endpoint/token (sent by the app after subscribing) so a
   browser-rotated subscription can re-register while the app is closed. */
function pushConfigDb() {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open('zenx-mobile-push', 1);
    req.onupgradeneeded = () => req.result.createObjectStore('kv');
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
  });
}
async function pushConfigSet(value) {
  const db = await pushConfigDb();
  return new Promise((resolve, reject) => {
    const tx = db.transaction('kv', 'readwrite');
    tx.objectStore('kv').put(value, 'config');
    tx.oncomplete = resolve; tx.onerror = () => reject(tx.error);
  });
}
async function pushConfigGet() {
  const db = await pushConfigDb();
  return new Promise((resolve, reject) => {
    const req = db.transaction('kv').objectStore('kv').get('config');
    req.onsuccess = () => resolve(req.result || null);
    req.onerror = () => reject(req.error);
  });
}
self.addEventListener('message', e => {
  if (e.data?.type === 'zenx-push-config') {
    e.waitUntil(pushConfigSet({ apiUrl: e.data.apiUrl, token: e.data.token }).catch(() => {}));
  }
});
self.addEventListener('pushsubscriptionchange', e => {
  e.waitUntil((async () => {
    try {
      const key = e.oldSubscription?.options?.applicationServerKey;
      const sub = await self.registration.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: key || undefined,
      });
      const cfg = await pushConfigGet();
      if (cfg?.apiUrl && cfg?.token) {
        await fetch(cfg.apiUrl, { method: 'POST',
          headers: { 'Authorization': 'Bearer ' + cfg.token, 'Content-Type': 'application/json' },
          body: JSON.stringify({ subscription: sub.toJSON(), device_name: 'Mobile (rotated)' }) });
      }
    } catch {}
  })());
});
