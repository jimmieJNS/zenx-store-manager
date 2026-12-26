/* zenX Store Manager Mobile — PWA companion.
   Talks to the zenX Store Manager plugin API (token auth) on each store.
   Free and fully unlocked, like the desktop app. No popup, no trial. */
'use strict';
const APP_VERSION = 'v21';
const $ = s => document.querySelector(s);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c =>
  ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const money = (n, cur) => (Number(n) < 0 ? '-' : '') + (cur && cur !== 'USD' ? cur + ' ' : '$') +
  Math.abs(Number(n || 0)).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const num = n => Number(n || 0).toLocaleString();
const LS = { profiles: 'zenxMobileProfiles', active: 'zenxMobileActive', cache: 'zenxMobileCache',
  alerts: 'zenxMobileAlerts', lastOrder: 'zenxMobileLastOrderId' };

let profiles = load(LS.profiles, []);          // [{id,name,url,token}]
let activeId = localStorage.getItem(LS.active) || '';
let demo = false;
let tab = 'dashboard';
let imgDiagMobile = null; // image diagnostics summary (dashboard card)
let data = null;                                // {reports,orders,statuses,customers,products,store,fetchedAt}
let orderFilter = 'all', orderSearch = '', custSearch = '', prodSearch = '';
let scanStream = null, scanTimer = null;
let invSession = load('zenxMobileInvSession', []); // [{id,model,name,oldQty,newQty,mode,amount,time}]

function load(k, dflt) { try { return JSON.parse(localStorage.getItem(k)) ?? dflt; } catch { return dflt; } }
function save(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch {} }
const active = () => profiles.find(p => p.id === activeId) || null;
let pendingUndo = null; // {commit, timer} — commit runs when the Undo window expires
function flushPendingUndo() {
  if (!pendingUndo) return;
  const p = pendingUndo; pendingUndo = null; clearTimeout(p.timer);
  try { p.commit && p.commit(); } catch {}
}
function toast(msg) { flushPendingUndo();
  const t = $('#toast'); t.textContent = msg; t.classList.remove('hidden');
  clearTimeout(t._h); t._h = setTimeout(() => t.classList.add('hidden'), 3200); }
/* Delete with an Undo window: the row is already gone from the screen;
   undo() puts it back, commit() makes it permanent (e.g. the API call)
   after 6 seconds. Starting another toast/delete commits the previous. */
function toastUndo(msg, undo, commit) {
  flushPendingUndo();
  const t = $('#toast');
  t.innerHTML = '';
  const span = document.createElement('span'); span.textContent = msg + ' ';
  const btn = document.createElement('button');
  btn.className = 'undoBtn'; btn.textContent = 'Undo';
  t.append(span, btn); t.classList.remove('hidden');
  clearTimeout(t._h);
  const done = fn => { if (!pendingUndo) return;
    const p = pendingUndo; pendingUndo = null; clearTimeout(p.timer);
    t.classList.add('hidden'); fn && fn(); };
  btn.onclick = () => done(undo);
  pendingUndo = { commit, timer: setTimeout(() => done(commit), 6000) };
}

/* ---------------- Swipe-left to delete ----------------
   Rows marked data-swipe-kind/id/label slide left to reveal a red
   Delete button; a long swipe past the button asks right away.
   Vertical scrolling still works (touch-action: pan-y). Tapping
   Delete (or the long swipe) asks for confirmation, then the
   handler removes the row and offers Undo. */
function closeSwipes(except) {
  document.querySelectorAll('.swipeContent.open').forEach(c => {
    if (c !== except) { c.classList.remove('open'); c.style.transform = ''; } });
}
function bindSwipe(root, handler) {
  root.querySelectorAll('[data-swipe-kind]').forEach(el => {
    if (el.dataset.swipeBound) return; el.dataset.swipeBound = '1';
    const wrap = document.createElement(el.tagName === 'LI' ? 'li' : 'div');
    wrap.className = 'swipeWrap' + (el.classList.contains('coItem') ? ' swipeCo' : '');
    const content = document.createElement('div');
    content.className = 'swipeContent';
    const del = document.createElement('button');
    del.type = 'button';
    del.className = 'swipeDelete'; del.textContent = 'Delete';
    del.setAttribute('aria-label', 'Delete ' + (el.dataset.swipeLabel || 'item'));
    // Tap fallback: a small chevron on the right edge opens/closes the
    // Delete button for anyone whose swipe the phone keeps eating.
    const hint = document.createElement('button');
    hint.type = 'button'; hint.className = 'swipeHint'; hint.textContent = '\u2039';
    hint.setAttribute('aria-label', 'Show delete for ' + (el.dataset.swipeLabel || 'item'));
    el.parentNode.insertBefore(wrap, el);
    wrap.append(del, content); content.append(el, hint);
    /* Real thumbs swipe in an arc, so direction lock must be forgiving:
       horizontal wins unless the move is clearly vertical. Touch events
       drive touch (pointer events alone were unreliable on the phone:
       the browser kept cancelling / eating the gesture), pointer events
       drive mouse/pen. Vertical scrolling is left to the browser
       (touch-action: pan-y) and a cancel snaps back instead of opening. */
    let startX = 0, startY = 0, dx = 0, base = 0, mode = '', active = false, touchId = null;
    const setX = x => { content.style.transform = x ? `translateX(${x}px)` : ''; };
    const openRow = () => { content.classList.add('open'); setX(-88); };
    const closeRow = () => { content.classList.remove('open'); setX(0); };
    const begin = (x, y) => {
      delete content.dataset.suppressClick; // a new touch is a new tap
      closeSwipes(content);
      startX = x; startY = y; mode = ''; active = true;
      base = content.classList.contains('open') ? -88 : 0; dx = base;
      content.style.transition = 'none';
    };
    const move = (x, y, prevent) => {
      if (!active) return;
      const mx = x - startX, my = y - startY;
      if (!mode) {
        if (Math.abs(mx) > 6 && Math.abs(mx) >= Math.abs(my) * 0.7) mode = 'h';
        else if (Math.abs(my) > 16 && Math.abs(my) > Math.abs(mx) * 1.4) { mode = 'v'; return; }
        else return;
      }
      if (mode !== 'h') return;
      dx = Math.max(-170, Math.min(0, base + mx));
      setX(dx);
      if (prevent) prevent();
    };
    const end = cancelled => {
      if (!active) return; active = false; touchId = null;
      content.style.transition = '';
      if (mode !== 'h') return;
      content.dataset.suppressClick = '1';
      setTimeout(() => delete content.dataset.suppressClick, 400);
      if (cancelled) { base ? openRow() : closeRow(); return; }
      if (dx <= -125) { // long swipe: ask now
        closeRow();
        handler(el.dataset.swipeKind, el.dataset.swipeId, el.dataset.swipeLabel || '');
      } else if (dx <= -36) openRow();
      else closeRow();
    };
    // Touch (real phones)
    content.addEventListener('touchstart', e => {
      if (e.touches.length !== 1) return;
      touchId = e.touches[0].identifier;
      begin(e.touches[0].clientX, e.touches[0].clientY);
    }, { passive: true });
    content.addEventListener('touchmove', e => {
      const t = [...e.touches].find(t => t.identifier === touchId);
      if (t) move(t.clientX, t.clientY, () => { if (e.cancelable) e.preventDefault(); });
    }, { passive: false });
    content.addEventListener('touchend', e => {
      if ([...e.changedTouches].some(t => t.identifier === touchId)) end(false);
    });
    content.addEventListener('touchcancel', () => end(true));
    // Mouse / pen (touch is handled above; ignoring pointer-touch avoids
    // the same gesture being processed twice)
    content.addEventListener('pointerdown', e => {
      if (e.pointerType === 'touch') return;
      if (e.pointerType === 'mouse' && e.button !== 0) return;
      begin(e.clientX, e.clientY);
    });
    content.addEventListener('pointermove', e => {
      if (e.pointerType === 'touch') return;
      move(e.clientX, e.clientY, () => {
        try { content.setPointerCapture(e.pointerId); } catch {}
        if (e.cancelable) e.preventDefault();
      });
    });
    content.addEventListener('pointerup', e => { if (e.pointerType !== 'touch') end(false); });
    content.addEventListener('pointercancel', e => { if (e.pointerType !== 'touch') end(true); });
    content.addEventListener('click', e => {
      if (e.target === hint) return; // hint toggles below
      if (content.dataset.suppressClick) { e.preventDefault(); e.stopPropagation(); return; }
      if (content.classList.contains('open')) {
        e.preventDefault(); e.stopPropagation(); closeRow();
      }
    }, true);
    hint.onclick = e => {
      e.preventDefault(); e.stopPropagation();
      closeSwipes(content);
      content.classList.contains('open') ? closeRow() : openRow();
    };
    del.addEventListener('focus', openRow);
    del.onclick = () => {
      closeRow();
      handler(el.dataset.swipeKind, el.dataset.swipeId, el.dataset.swipeLabel || '');
    };
  });
}
/* Shared delete actions for the main lists (orders, customers, saved stores,
   inventory session). Create-order lines pass their own handler. */
function swipeDelete(kind, id, label) {
  if (kind === 'order') {
    const ix = data.orders.findIndex(o => String(o.id) === String(id));
    if (ix < 0) return;
    const o = data.orders[ix];
    if (!demo && !navigator.onLine) { toast('Offline — orders cannot be deleted until you reconnect.'); return; }
    if (!confirm(`Delete order #${o.id} — ${o.customer}, ${money(o.total, o.currency)} (${o.status}) from the store?\n\nYou get a few seconds to Undo after confirming. After that it is permanent.`)) return;
    const [gone] = data.orders.splice(ix, 1); render();
    if (!demo) save(LS.cache, { profileId: activeId, data });
    toastUndo(`Order #${o.id} deleted.`,
      () => { data.orders.splice(Math.min(ix, data.orders.length), 0, gone); render();
        if (!demo) save(LS.cache, { profileId: activeId, data }); },
      async () => {
        if (demo) return;
        try { await api('order_delete', { body: { id: Number(id), confirm: 'DELETE' } }); }
        catch (e) {
          data.orders.splice(Math.min(ix, data.orders.length), 0, gone); render();
          save(LS.cache, { profileId: activeId, data });
          toast('Could not delete order: ' + (e.message || e));
        }
      });
  } else if (kind === 'customer') {
    const ix = data.customers.findIndex(c => String(c.id) === String(id));
    if (ix < 0) return;
    if (!demo && !navigator.onLine) { toast('Offline — customers cannot be deleted until you reconnect.'); return; }
    if (!confirm(`Delete customer ${label} (#${id}) from the store?\n\nYou get a few seconds to Undo after confirming.`)) return;
    const [gone] = data.customers.splice(ix, 1); render();
    toastUndo(`Customer ${label} deleted.`,
      () => { data.customers.splice(Math.min(ix, data.customers.length), 0, gone); render(); },
      async () => {
        if (demo) return;
        try { await api('delete', { body: { dataset: 'customers', ids: [Number(id)] } }); }
        catch (e) {
          data.customers.splice(Math.min(ix, data.customers.length), 0, gone); render();
          toast('Could not delete customer: ' + (e.message || e));
        }
      });
  } else if (kind === 'store') {
    const p = profiles.find(x => x.id === id); if (!p) return;
    if (!confirm('Remove saved store “' + p.name + '” and its token from this phone?')) return;
    const snap = { profiles: profiles.slice(), activeId, data, demo };
    profiles = profiles.filter(x => x.id !== id); save(LS.profiles, profiles);
    if (activeId === id) { activeId = profiles[0]?.id || '';
      localStorage.setItem(LS.active, activeId); data = null; }
    render();
    toastUndo(`Store “${p.name}” removed.`,
      () => { profiles = snap.profiles; activeId = snap.activeId;
        data = snap.data; demo = snap.demo;
        save(LS.profiles, profiles); localStorage.setItem(LS.active, activeId); render(); },
      () => { if (active() && !demo && !data) refresh(); });
  } else if (kind === 'inv') {
    const ix = Number(id), gone = invSession[ix]; if (!gone) return;
    if (!confirm(`Remove ${label} from the counted-this-session list?\n\nThe saved quantity stays saved.`)) return;
    invSession.splice(ix, 1); save('zenxMobileInvSession', invSession); render();
    toastUndo(`${label} removed from session list.`,
      () => { invSession.splice(Math.min(ix, invSession.length), 0, gone);
        save('zenxMobileInvSession', invSession); render(); },
      null);
  }
}
function banner(msg) { const b = $('#banner');
  if (!msg) { b.classList.add('hidden'); b.textContent = ''; return; }
  b.textContent = msg; b.classList.remove('hidden'); }

/* ---------------- New-order alerts ----------------
   Polls orders every 60s while the app is open. The highest order ID seen
   is stored per store profile; the first pull for a store only sets that
   baseline (existing orders never alert). A newer order chimes (WebAudio,
   no sound file), vibrates, shows a tap-to-open banner, and posts a
   browser notification if permission was granted. */
let alertSettings = Object.assign({ sound: true }, load(LS.alerts, {}));
let audioCtx = null;
const alertStats = { chimes: 0, alerts: 0, polls: 0 };
function saveAlertSettings() { save(LS.alerts, alertSettings); }
function unlockAudio() {
  try {
    const AC = window.AudioContext || window.webkitAudioContext;
    if (!AC) return null;
    if (!audioCtx) audioCtx = new AC();
    if (audioCtx.state === 'suspended') audioCtx.resume();
    return audioCtx;
  } catch { return null; }
}
let userInteracted = false;
document.addEventListener('pointerdown', () => {
  userInteracted = true;
  if (alertSettings.sound) unlockAudio();
});
function playChime() {
  if (!alertSettings.sound) return false;
  const ctx = unlockAudio();
  if (!ctx) return false;
  try {
    const notes = [880, 1174.66, 1567.98];           // A5, D6, G6
    notes.forEach((freq, i) => {
      const t0 = ctx.currentTime + i * 0.16;
      const osc = ctx.createOscillator(), gain = ctx.createGain();
      osc.type = 'sine'; osc.frequency.value = freq;
      gain.gain.setValueAtTime(0.0001, t0);
      gain.gain.exponentialRampToValueAtTime(0.35, t0 + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, t0 + 0.55);
      osc.connect(gain).connect(ctx.destination);
      osc.start(t0); osc.stop(t0 + 0.6);
    });
    alertStats.chimes++;
    return true;
  } catch { return false; }
}
function showOrderAlert(order, extraCount) {
  const el = $('#orderAlert'); if (!el) return;
  el.innerHTML = `<button class="alertMain" id="orderAlertOpen">🔔 <strong>New order #${order.id}</strong>` +
    ` · ${esc(order.customer || '')} · ${money(order.total, order.currency)}` +
    (extraCount > 0 ? ` <small>(+${extraCount} more)</small>` : '') +
    `<br><small>Tap to open the order</small></button>` +
    `<button class="alertClose" id="orderAlertClose" aria-label="Dismiss">✕</button>`;
  el.classList.remove('hidden');
  $('#orderAlertOpen').onclick = () => { el.classList.add('hidden'); tab = 'orders'; render(); openOrder(order.id); };
  $('#orderAlertClose').onclick = () => el.classList.add('hidden');
}
function notifyNewOrder(order) {
  try {
    if ('Notification' in window && Notification.permission === 'granted') {
      const n = new Notification('New order #' + order.id, {
        body: (order.customer || '') + ' · ' + money(order.total, order.currency),
        tag: 'zenx-order-' + order.id, icon: 'icons/icon-192.png' });
      n.onclick = () => { window.focus(); n.close(); tab = 'orders'; render(); openOrder(order.id); };
    }
  } catch {}
}

/* ---------------- Web Push (locked phone) ----------------
   The store sends an encrypted push on each new order; the phone's own
   notification tone/vibration fires even when this app is closed.
   One push subscription per browser, tied to the active store: switching
   stores re-subscribes with that store's key. */
let pushState = { supported: 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window,
  subscribed: false, endpoint: '', busy: false, error: '' };
function b64uToBytes(b64u) {
  const pad = '='.repeat((4 - b64u.length % 4) % 4);
  const raw = atob((b64u + pad).replace(/-/g, '+').replace(/_/g, '/'));
  return Uint8Array.from(raw, c => c.charCodeAt(0));
}
async function currentPushSubscription() {
  if (!pushState.supported) return null;
  const reg = await navigator.serviceWorker.ready;
  return reg.pushManager.getSubscription();
}
async function refreshPushState() {
  try {
    const sub = await currentPushSubscription();
    pushState.subscribed = !!sub;
    pushState.endpoint = sub ? sub.endpoint : '';
  } catch { pushState.subscribed = false; pushState.endpoint = ''; }
  return pushState;
}
async function enablePush() {
  if (!pushState.supported) throw new Error('Push is not supported in this browser. Install the app to the Home screen and open it from there.');
  if (demo || !active()) throw new Error('Connect a store first, then enable push for that store.');
  const perm = await Notification.requestPermission();
  if (perm !== 'granted') throw new Error('Notifications are ' + perm + ' — allow them for this app in phone Settings.');
  const cfg = await api('push_config');
  if (!cfg.public_key) throw new Error('Store did not return a push key. Update the Store Manager plugin to v3.4.6+.');
  const reg = await navigator.serviceWorker.ready;
  let sub = await reg.pushManager.getSubscription();
  const wanted = b64uToBytes(cfg.public_key);
  const currentKey = sub?.options?.applicationServerKey
    ? new Uint8Array(sub.options.applicationServerKey) : null;
  const sameKey = currentKey && currentKey.length === wanted.length
    && currentKey.every((v, i) => v === wanted[i]);
  if (sub && !sameKey) { await sub.unsubscribe(); sub = null; }
  if (!sub) {
    sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: wanted });
  }
  await api('push_subscribe', { body: { subscription: sub.toJSON(),
    device_name: navigator.userAgent.includes('Android') ? 'Android phone' : 'Mobile' } });
  pushState.subscribed = true; pushState.endpoint = sub.endpoint; pushState.error = '';
  // Let the service worker re-register this subscription if the browser
  // rotates it while the app is closed.
  try {
    const p = active();
    reg.active?.postMessage({ type: 'zenx-push-config',
      apiUrl: p.url.replace(/\/?$/, '/') + 'index.php?main_page=zenx_store_manager_api&sm_action=push_subscribe',
      token: p.token });
  } catch {}
  return sub;
}
async function disablePush() {
  const sub = await currentPushSubscription();
  if (sub) {
    try { if (active() && !demo) await api('push_unsubscribe', { body: { endpoint: sub.endpoint } }); } catch {}
    await sub.unsubscribe();
  }
  pushState.subscribed = false; pushState.endpoint = '';
}
async function testPush() {
  const sub = await currentPushSubscription();
  if (!sub) throw new Error('Enable push notifications first.');
  return api('push_test', { body: { endpoint: sub.endpoint } });
}
/* If permission + subscription already exist, re-sync to the active store
   on open (covers store switches and rotated subscriptions). */
async function syncPushIfEnabled() {
  try {
    if (!pushState.supported || demo || !active()) return;
    if (Notification.permission !== 'granted') return;
    const sub = await currentPushSubscription();
    if (sub) await enablePush();
    else await refreshPushState();
  } catch (e) { pushState.error = e.message || ''; }
}
if ('serviceWorker' in navigator) {
  navigator.serviceWorker.addEventListener('message', e => {
    const d = e.data || {};
    if (d.type === 'zenx-open-order' && d.orderId) {
      tab = 'orders'; render(); openOrder(Number(d.orderId));
    }
  });
}
function alertNewOrders(fresh) {
  if (!fresh.length) return;
  alertStats.alerts += fresh.length;
  playChime();
  try { if (userInteracted && navigator.vibrate) navigator.vibrate([200, 100, 200]); } catch {}
  const latest = fresh[fresh.length - 1];
  showOrderAlert(latest, fresh.length - 1);
  notifyNewOrder(latest);
}
/* Returns the orders that alerted. First sight of a store = baseline only. */
function checkNewOrders(orders, profileKey) {
  if (!orders || !orders.length) return [];
  const seen = load(LS.lastOrder, {});
  const maxId = Math.max(...orders.map(o => Number(o.id) || 0));
  if (seen[profileKey] == null) {           // first connect: no alert storm
    seen[profileKey] = maxId; save(LS.lastOrder, seen);
    return [];
  }
  const fresh = orders.filter(o => Number(o.id) > seen[profileKey])
    .sort((a, b) => Number(a.id) - Number(b.id));
  if (maxId > seen[profileKey]) { seen[profileKey] = maxId; save(LS.lastOrder, seen); }
  if (fresh.length) alertNewOrders(fresh);
  return fresh;
}
const alertProfileKey = () => demo ? 'demo' : (activeId || 'none');
let polling = false;
async function pollOrders() {
  if (polling || !navigator.onLine) return;
  if (demo) { alertStats.polls++; if (data) checkNewOrders(data.orders, 'demo'); return; }
  if (!active()) return;
  polling = true; alertStats.polls++;
  try {
    const r = await api('orders', { query: { limit: 20 } });
    const items = r.items || [];
    const fresh = checkNewOrders(items, activeId);
    if (fresh.length && data) {
      const known = new Set(data.orders.map(o => Number(o.id)));
      data.orders = [...fresh.filter(o => !known.has(Number(o.id))).reverse(), ...data.orders];
      data.fetchedAt = Date.now();
      save(LS.cache, { profileId: activeId, data });
      const typing = /INPUT|TEXTAREA|SELECT/.test(document.activeElement?.tagName || '');
      if (!typing && $('#sheet').classList.contains('hidden') &&
          (tab === 'orders' || tab === 'dashboard')) render();
    }
  } catch { /* silent: next poll or manual refresh will surface errors */ }
  polling = false;
}
function simulateDemoOrder() {
  const orders = window.ZENX_DEMO.orders;
  const id = Math.max(...orders.map(o => o.id)) + 1;
  const order = { id, customers_id: 12, customer: 'Demo Contractor LLC',
    email: 'demo@example.com', date: new Date().toISOString().slice(0, 19).replace('T', ' '),
    status_id: 1, status: 'Pending', payment_method: 'Credit Card',
    shipping_method: 'UPS Ground', total: 96.16, currency: 'USD' };
  orders.unshift(order);
  if (data && demo) data.orders = orders;
  checkNewOrders(orders, 'demo');
  if (tab === 'orders') render();
  return order;
}
/* Exposed for the headless smoke test (and harmless in production). */
window.ZENX_MOBILE_ALERTS = { checkNewOrders, playChime, pollOrders, simulateDemoOrder, enablePush, disablePush, testPush, pushState: () => pushState,
  stats: alertStats, settings: () => alertSettings,
  setSound: on => { alertSettings.sound = !!on; saveAlertSettings(); } };

/* ---------------- API ---------------- */
async function api(action, opts = {}) {
  const p = opts.profile || active();
  if (!p) throw new Error('No store connected');
  const base = p.url.replace(/\/?$/, '/');
  const url = new URL('index.php', base);
  url.searchParams.set('main_page', 'zenx_store_manager_api');
  url.searchParams.set('sm_action', action);
  for (const [k, v] of Object.entries(opts.query || {})) url.searchParams.set(k, v);
  const res = await fetch(url, {
    method: opts.body ? 'POST' : 'GET',
    headers: { 'Authorization': 'Bearer ' + p.token, 'Accept': 'application/json',
      ...(opts.body ? { 'Content-Type': 'application/json' } : {}) },
    body: opts.body ? JSON.stringify(opts.body) : undefined
  });
  let json; try { json = await res.json(); } catch {
    throw new Error('Store returned non-JSON (HTTP ' + res.status + '). Is the zenX Store Manager plugin installed and enabled?'); }
  if (!res.ok || json.ok === false) throw new Error(json.error || ('HTTP ' + res.status));
  return json;
}

async function pullAll() {
  if (demo) {
    const d = window.ZENX_DEMO;
    data = { store: d.store, reports: d.reports, orders: d.orders, statuses: d.statuses,
      customers: d.customers, products: d.products, fetchedAt: Date.now() };
    banner('Demo mode — sample data, nothing is sent anywhere.');
    checkNewOrders(data.orders, 'demo');
    return;
  }
  const ping = await api('ping');
  const sec = ping.security || null;
  const expiryWarn = sec && sec.token_expiring_soon
    ? '⚠ This phone\'s access token expires'
      + (sec.token_expires_at ? ' on ' + String(sec.token_expires_at).slice(0, 10) : '')
      + (sec.token_days_left != null ? ' (' + sec.token_days_left + ' days left)' : '')
      + ' — rotate it in Zen Cart admin (Tools → zenX Store Manager → Access Tokens) and update this store\'s token before it stops connecting.'
    : '';
  // Page through ALL orders/customers (was a hard 500 ceiling).
  const pullPaged = async action => {
    const items = []; const seen = new Set(); let offset = 0, first = null;
    for (;;) {
      const page = await api(action, { query: { limit: 500, offset } });
      if (!first) first = page;
      let fresh = 0;
      for (const it of page.items || []) {
        if (it && it.id != null && seen.has(String(it.id))) continue;
        if (it && it.id != null) seen.add(String(it.id));
        items.push(it); fresh++;
      }
      offset += (page.items || []).length;
      if (!page.items || !page.items.length || !fresh) break;
      if (page.total != null && items.length >= page.total) break;
      if (page.total == null && page.items.length < 500) break;
    }
    return { items, statuses: (first && first.statuses) || [] };
  };
  const [reports, orders, customers] = await Promise.all([
    api('reports'), pullPaged('orders'), pullPaged('customers')]);
  data = { store: ping.store || active().name, reports,
    orders: orders.items || [], statuses: orders.statuses || [],
    customers: customers.items || [], products: null, fetchedAt: Date.now() };
  save(LS.cache, { profileId: activeId, data });
  banner(expiryWarn);
  checkNewOrders(data.orders, activeId);
}
function loadCache() {
  const c = load(LS.cache, null);
  if (c && c.profileId === activeId && c.data) {
    data = c.data;
    banner('Offline / last pulled ' + new Date(data.fetchedAt).toLocaleString() +
      ' — read-only until you reconnect. Changes are blocked offline.');
    return true;
  }
  return false;
}
async function refresh() {
  const btn = $('#refreshBtn');
  if (!demo && !active()) {
    tab = 'stores'; render();
    toast('No store connected yet — connect one below');
    return;
  }
  btn.disabled = true; btn.classList.add('spinning'); btn.textContent = '↻';
  try {
    await pullAll();
    toast(demo ? 'Demo data refreshed' : 'Updated ' + new Date().toLocaleTimeString());
  } catch (e) {
    if (!loadCache()) { banner('Could not reach the store: ' + e.message); toast('Refresh failed — see message at top'); }
    else toast('Offline — showing last pulled data');
  }
  btn.disabled = false; btn.classList.remove('spinning'); btn.textContent = '↻';
  render();
}

/* ---------------- Views ---------------- */
function statusPill(name) {
  const n = String(name || '').toLowerCase();
  const cls = /deliver|complete|shipped/.test(n) ? 'ok'
    : /cancel|refund|void/.test(n) ? 'bad'
    : /pending|processing|hold/.test(n) ? 'warn' : '';
  return `<span class="pill ${cls}">${esc(name || '—')}</span>`;
}
function chart(days) {
  const max = Math.max(1, ...days.map(d => d.total));
  const bars = days.map(d => {
    const h = Math.max(2, Math.round(d.total / max * 110));
    return `<div title="${esc(d.date)}: ${money(d.total)} (${d.orders} orders)" style="flex:1;display:flex;flex-direction:column;justify-content:flex-end;height:130px"><div style="background:var(--navy2);border-radius:3px 3px 0 0;height:${h}px"></div></div>`;
  }).join('');
  return `<div style="display:flex;gap:2px;align-items:flex-end">${bars}</div>
    <div class="row small mut"><span>${esc(days[0]?.date || '')}</span><span>Sales, last 30 days</span><span>${esc(days[days.length-1]?.date || '')}</span></div>`;
}
function imgDiagCardHtml() {
  const m = imgDiagMobile;
  if (!m) return '<p class="mut">Missing/broken product pictures and unused image files.</p>' +
    '<button id="imgDiagBtn" class="primary">Run image diagnostics</button>' +
    '<p class="mut small">First run scans the whole store on the server, then results are cached. Full table and delete are on desktop (Tools → Store Diagnostic).</p>';
  if (m.error) return '<p class="mut">' + esc(m.error) + '</p>' +
    '<button id="imgDiagBtn" class="primary">Retry</button>';
  const s = m.summary || {};
  const mb = ((Number(s.unused_bytes) || 0) / 1048576).toFixed(2);
  return '<table>' +
    '<tr><td>Products with image</td><td class="r">' + num(s.products_ok) + ' of ' + num(s.products_total) + '</td></tr>' +
    '<tr><td>No image</td><td class="r">' + num(s.products_no_image) + '</td></tr>' +
    '<tr><td>Missing / broken</td><td class="r">' + num(s.products_missing) + '</td></tr>' +
    '<tr><td>Category / manufacturer missing</td><td class="r">' +
      num((s.categories_missing || 0) + (s.manufacturers_missing || 0)) + '</td></tr>' +
    '<tr><td>Unused files</td><td class="r">' + num(s.unused_count) + ' (' + mb + ' MB)</td></tr>' +
    '</table><p class="mut small">Scanned ' + esc(m.scanned_at || '') +
    (m.cached ? ' (cached)' : '') + ' · full table + delete on desktop.</p>' +
    '<button id="imgDiagBtn">↻ Rescan</button>';
}
async function runImgDiagMobile(rescan) {
  const btn = $('#imgDiagBtn');
  if (btn) { btn.disabled = true; btn.textContent = '⏳ Scanning…'; }
  try {
    if (demo) {
      imgDiagMobile = window.ZENX_DEMO.imageDiagnostics;
    } else {
      if (!navigator.onLine) throw new Error('Offline — image diagnostics needs a connection.');
      imgDiagMobile = await api('image_diagnostics',
        { query: { section: 'summary', rescan: rescan ? 1 : 0 } });
    }
  } catch (e) {
    imgDiagMobile = { error: 'Image diagnostics could not run: ' + e.message };
  }
  render();
}
function viewDashboard() {
  const r = data.reports, s = r.summary || {};
  const week = (r.sales_by_day || []).slice(-7);
  const weekTotal = week.reduce((a, d) => a + d.total, 0);
  const weekOrders = week.reduce((a, d) => a + d.orders, 0);
  const monthTotal = (r.sales_by_day || []).reduce((a, d) => a + d.total, 0);
  return `<h2>${esc(data.store)}</h2>
  <div class="grid">
    <div class="stat"><small>Today</small><b>${money(s.revenue_today)}</b><small>${num(s.orders_today)} orders</small></div>
    <div class="stat"><small>Last 7 days</small><b>${money(weekTotal)}</b><small>${num(weekOrders)} orders</small></div>
    <div class="stat"><small>Last 30 days</small><b>${money(s.revenue_30d ?? monthTotal)}</b><small>${num(s.orders_30d)} orders</small></div>
    <div class="stat"><small>All time</small><b>${money(s.revenue_total)}</b><small>${num(s.orders_total)} orders · ${num(s.customers_total)} customers</small></div>
  </div>
  <div class="card">${chart(r.sales_by_day || [])}</div>
  <h3>Orders by status</h3><div class="card"><table>
    ${(r.orders_by_status || []).map(x => `<tr><td>${statusPill(x.status)}</td><td class="r">${num(x.orders)}</td><td class="r">${money(x.total)}</td></tr>`).join('') || '<tr><td class="mut">No orders yet</td></tr>'}
  </table></div>
  <h3>Top products</h3><div class="card"><table>
    ${(r.top_products || []).slice(0, 8).map(x => `<tr><td>${esc(x.name)}<br><small class="mut">${esc(x.model)}</small></td><td class="r">${num(x.qty)} sold</td><td class="r">${money(x.revenue)}</td></tr>`).join('') || '<tr><td class="mut">No sales yet</td></tr>'}
  </table></div>
  <h3>Top customers</h3><div class="card"><table>
    ${(r.top_customers || []).slice(0, 8).map(x => `<tr><td>${esc(x.name)}<br><small class="mut">${esc(x.email)}</small></td><td class="r">${num(x.orders)} orders</td><td class="r">${money(x.total)}</td></tr>`).join('') || '<tr><td class="mut">No customers yet</td></tr>'}
  </table></div>
  <div class="grid">
    <div class="stat"><small>Products active</small><b>${num(s.products_active)}</b><small>of ${num(s.products_total)}</small></div>
    <div class="stat"><small>Low / out of stock</small><b>${num(s.low_stock_count)} / ${num(s.out_of_stock_count)}</b><small>inventory ${money(s.inventory_value)}</small></div>
  </div>
  <h3>Image diagnostics</h3><div class="card" id="imgDiagCard">${imgDiagCardHtml()}</div>
  <p class="mut small">Pulled ${new Date(data.fetchedAt).toLocaleString()}${demo ? ' · demo' : ''}</p>`;
}
function viewOrders() {
  const chips = ['all', ...data.statuses.map(s => String(s.id))];
  const nameOf = id => id === 'all' ? 'All' : (data.statuses.find(s => String(s.id) === id)?.name || id);
  let list = data.orders.filter(o =>
    (orderFilter === 'all' || String(o.status_id) === orderFilter) &&
    (!orderSearch || (o.id + ' ' + o.customer + ' ' + o.email).toLowerCase().includes(orderSearch.toLowerCase())));
  return `<div class="row"><h2>Orders</h2><button class="btn amber createOrderBtn" id="createOrderBtn">＋ Create Order</button></div>
  <p class="mut small" style="margin:0 2px 6px">Swipe left on an order to delete it (or tap the \u2039 on its right edge).</p>
  <input id="orderSearch" type="search" placeholder="Search order #, customer, email" value="${esc(orderSearch)}">
  <div class="chips">${chips.map(c => `<button class="chip ${orderFilter === c ? 'on' : ''}" data-filter="${c}">${esc(nameOf(c))}</button>`).join('')}</div>
  <ul class="list">${list.map(o => `<li data-swipe-kind="order" data-swipe-id="${o.id}" data-swipe-label="${esc('#' + o.id + ' ' + o.customer)}"><button class="link" data-order="${o.id}">
    <span class="row"><strong>#${o.id} · ${esc(o.customer)}</strong><strong>${money(o.total, o.currency)}</strong></span>
    <span class="row"><small class="mut">${esc(String(o.date).slice(0, 16))} · ${esc(o.payment_method)}</small>${statusPill(o.status)}</span>
  </button></li>`).join('') || '<li class="empty">No orders match.</li>'}</ul>`;
}

/* ---------------- Create order (same order_create API as desktop) ---------------- */
let createOrderItems = [];
function openCreateOrder() {
  createOrderItems = [];
  const statuses = data?.statuses?.length ? data.statuses : [{ id: 1, name: 'Pending' }];
  sheet(`<div class="row"><h2 style="margin:0">＋ Create Order</h2><button class="btn ghost" data-close-sheet="1">Close</button></div>
  <h3>Customer</h3>
  <label>Search existing customers</label><input id="coCustSearch" type="search" placeholder="Name, email or phone">
  <label>Existing customer</label><select id="coCustomer"><option value="">— new customer below —</option></select>
  <div class="coGrid">
    <div><label>New first name</label><input id="coFirst" autocomplete="given-name"></div>
    <div><label>New last name</label><input id="coLast" autocomplete="family-name"></div>
  </div>
  <label>New email</label><input id="coEmail" type="email" autocomplete="email">
  <label>New telephone</label><input id="coPhone" type="tel" autocomplete="tel">
  <h3>Products</h3>
  <label>Search model / SKU, name or barcode</label>
  <input id="coProdSearch" type="search" placeholder="Type to search, then tap a product to add it">
  <div id="coProdResults"><p class="mut small">Search results appear here. Tap one to add it to the order.</p></div>
  <div id="coItems"></div>
  <h3>Shipping &amp; payment</h3>
  <label>Shipping method</label>
  <select id="coShipTitle">
    <option value="In-store Pickup" data-code="posinstore">Store Pickup</option>
    <option value="Vendor Pickup" data-code="zenxshipping">Vendor Pickup</option>
    <option value="UPS Ground" data-code="zenxshipping" data-carrier="ups">UPS Ground</option>
    <option value="FedEx Ground" data-code="zenxshipping" data-carrier="fedex">FedEx Ground</option>
    <option value="USPS Priority" data-code="zenxshipping" data-carrier="usps">USPS Priority</option>
    <option value="Freight / LTL" data-code="zenxshipping" data-carrier="freight">Freight / LTL</option>
    <option value="Local Delivery" data-code="">Local Delivery</option>
    <option value="__other" data-code="">Other…</option>
  </select>
  <input id="coShipOther" class="hidden" placeholder="Type shipping method" style="margin-top:6px">
  <div class="coGrid">
    <div><label>Ship-to ZIP</label><input id="coZip" inputmode="numeric" autocomplete="postal-code" placeholder="34652" maxlength="5"></div>
    <div><label>Ship-to city</label><input id="coCity" autocomplete="address-level2"></div>
  </div>
  <label>Ship-to state</label><input id="coState" autocomplete="address-level1" maxlength="2" placeholder="FL" style="text-transform:uppercase">
  <button class="btn block" id="coRates" type="button" style="margin:8px 0">Get shipping rates</button>
  <div id="coRateList"></div>
  <label>Shipping $</label><input id="coShipCost" type="number" inputmode="decimal" step="0.01" min="0" value="0.00">
  <p class="mut small" style="margin:4px 0">Pick UPS / FedEx / USPS / Freight and the live rate fills in from the store shipping module (needs the ZIP + products above). Tap a rate to use a different service, or type the charge yourself.</p>
  <label>Payment method</label>
  <select id="coPayment">
    <option value="Quote Only" data-code="" data-type="">Quote Only</option>
    <option value="In Store Cash Payment" data-code="posinstorecash" data-type="Cash">In Store Cash Payment</option>
    <option value="In Store Credit Card" data-code="posinstorecard" data-type="Credit Card">In Store Credit Card</option>
    <option value="Zelle" data-code="posinstorezelle" data-type="Zelle">Zelle</option>
    <option value="Check" data-code="moneyorder" data-type="Check">Check</option>
    <option value="Credit Card" data-code="posinstorecard" data-type="Credit Card">Credit Card</option>
    <option value="PayPal" data-code="paypalwpp" data-type="PayPal">PayPal</option>
    <option value="On Account" data-code="" data-type="">On Account</option>
  </select>
  <label>Amount paid $</label><input id="coAmountPaid" type="number" inputmode="decimal" step="0.01" min="0" placeholder="Blank = paid in full">
  <p class="mut small" style="margin:4px 0">Leave blank if paid in full. Enter a deposit amount if partial. Quote Only / On Account record $0 paid. Paid amounts go in the payment ledger; shelf stock is decremented (quotes and drop-ship items are not).</p>
  <label>Payment reference (check # / Zelle ref, optional)</label><input id="coPayRef">
  <label>Status</label><select id="coStatus">${statuses.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select>
  <label>Comments</label><textarea id="coComments" rows="2"></textarea>
  <p id="coTotals" style="font-size:17px"></p>
  <div id="coStatusMsg" class="hidden" role="status" style="margin:8px 0;padding:10px 12px;border-radius:10px"></div>
  <button class="btn amber block" id="coSubmit" style="font-size:18px;padding:15px">Create order</button>
  <p class="mut small">This creates a real order on the store${demo ? ' (demo: local only)' : ''}. You will be asked to confirm the total first. Shelf stock is decremented and the amount paid is recorded in the payment ledger. No payment is taken here.</p>`);
  const custSel = $('#coCustomer');
  const fillCustomers = q => {
    const keep = custSel.value;
    const list = (data?.customers || []).filter(c => !q ||
      (c.firstname + ' ' + c.lastname + ' ' + c.email + ' ' + (c.telephone || '')).toLowerCase().includes(q.toLowerCase())).slice(0, 200);
    custSel.innerHTML = '<option value="">— new customer below —</option>' + list.map(c =>
      `<option value="${c.id}">${esc(c.firstname + ' ' + c.lastname)} (${esc(c.email)})</option>`).join('');
    if ([...custSel.options].some(o => o.value === keep)) custSel.value = keep;
  };
  fillCustomers('');
  $('#coCustSearch').oninput = e => fillCustomers(e.target.value.trim());
  const totals = () => {
    const sub = createOrderItems.reduce((a, i) => a + (+i.qty || 0) * (+i.price || 0), 0);
    const ship = +$('#coShipCost').value || 0;
    $('#coTotals').innerHTML = `Subtotal <b>${money(sub)}</b> · Shipping <b>${money(ship)}</b> · Total <b>${money(sub + ship)}</b>`;
    return sub + ship;
  };
  const drawItems = () => {
    $('#coItems').innerHTML = createOrderItems.length ? createOrderItems.map((i, ix) => `
    <div class="coItem" data-swipe-kind="co" data-swipe-id="${ix}" data-swipe-label="${esc(i.name)}"><span class="row"><strong>${esc(i.name)}</strong><button class="btn ghost" data-co-remove="${ix}">Remove</button></span>
      <small class="mut">${esc(i.model || '')}</small>
      <div class="coGrid">
        <div><label>Qty</label><input data-co-qty="${ix}" type="number" inputmode="decimal" step="any" min="0" value="${esc(i.qty)}"></div>
        <div><label>Price $</label><input data-co-price="${ix}" type="number" inputmode="decimal" step="0.01" min="0" value="${(+i.price).toFixed(2)}"></div>
      </div>
      ${(i.attrGroups || []).map((g, gi) => `<label>${esc(g.option)}</label>
        <select data-co-attrsel="${ix}:${gi}">${g.values.map((val, vi) =>
          `<option value="${vi}" ${i.attrSel && i.attrSel[gi] === vi ? 'selected' : ''}>${esc(val.value)}${val.price ? ` (${val.prefix}${money(val.price)})` : ''}</option>`).join('')}</select>`).join('')}
      <label>Attributes / notes</label><input data-co-attr="${ix}" value="${esc(i.attributes || '')}" placeholder="Color: …">
      <p style="margin:4px 0">Line total <b>${money((+i.qty || 0) * (+i.price || 0))}</b></p></div>`).join('')
      : '<p class="mut">No products yet — search above and tap a product to add it.</p>';
    const removeCoItem = ix => {
      const gone = createOrderItems[ix]; if (!gone) return;
      if (!confirm(`Remove ${gone.name} from this order?`)) return;
      createOrderItems.splice(ix, 1); drawItems();
      toastUndo(`${gone.name} removed.`,
        () => { createOrderItems.splice(Math.min(ix, createOrderItems.length), 0, gone); drawItems(); },
        null);
    };
    bindSwipe($('#coItems'), (kind, id) => removeCoItem(Number(id)));
    $('#coItems').querySelectorAll('[data-co-remove]').forEach(b => b.onclick = () => removeCoItem(+b.dataset.coRemove));
    $('#coItems').querySelectorAll('[data-co-qty]').forEach(inp => inp.onchange = () => { createOrderItems[+inp.dataset.coQty].qty = +inp.value || 0; drawItems(); });
    $('#coItems').querySelectorAll('[data-co-price]').forEach(inp => inp.onchange = () => {
      const it = createOrderItems[+inp.dataset.coPrice];
      it.price = +inp.value || 0;
      if (it.attrSelections) it.base_price = Math.max(0, it.price -
        it.attrSelections.reduce((a, x) => a + (x.prefix === '-' ? -x.price : x.price), 0));
      drawItems(); });
    $('#coItems').querySelectorAll('[data-co-attrsel]').forEach(sel => sel.onchange = () => {
      const [ix, gi] = sel.dataset.coAttrsel.split(':').map(Number);
      const it = createOrderItems[ix];
      it.attrSel = it.attrSel || it.attrGroups.map(() => 0);
      it.attrSel[gi] = +sel.value;
      it.attrSelections = it.attrGroups.map((g, k) => g.values[it.attrSel[k] || 0])
        .filter(Boolean).map(v => ({ name: v.name, value: v.value, price: +v.price || 0, prefix: v.prefix }));
      it.attributes = it.attrSelections.map(a => `${a.name}: ${a.value}`).join('; ');
      it.price = Math.max(0, (it.base_price ?? it.price) +
        it.attrSelections.reduce((a, x) => a + (x.prefix === '-' ? -x.price : x.price), 0));
      drawItems(); });
    $('#coItems').querySelectorAll('[data-co-attr]').forEach(inp => inp.onchange = () => {
      const it = createOrderItems[+inp.dataset.coAttr];
      it.attributes = inp.value; it.attrSelections = null; it.base_price = it.price; });
    totals();
  };
  drawItems();
  $('#coShipCost').oninput = totals;
  let coQuoted = null; // {title, code, cost, forValue} from Get rates
  const carrierOf = () => $('#coShipTitle').options[$('#coShipTitle').selectedIndex]?.dataset?.carrier || '';
  const applyRate = (rate, forValue) => {
    coQuoted = { title: rate.title, code: rate.code || 'zenxshipping',
      cost: +rate.cost || 0, forValue: forValue ?? $('#coShipTitle').value };
    $('#coShipCost').value = coQuoted.cost.toFixed(2);
    totals();
    toast('Shipping: ' + rate.title + ' — ' + money(coQuoted.cost));
  };
  const getRates = async () => {
    const box = $('#coRateList');
    const zip = $('#coZip').value.replace(/\D/g, '').slice(0, 5);
    const items = createOrderItems.filter(i => (+i.qty || 0) > 0)
      .map(i => ({ products_id: i.products_id, qty: +i.qty, price: +i.price || 0 }));
    if (!items.length) { box.innerHTML = '<p class="mut">Add a product first, then get rates.</p>'; return; }
    if (zip.length !== 5) { box.innerHTML = '<p class="mut">Enter the 5-digit ship-to ZIP first.</p>'; $('#coZip').focus(); return; }
    if (demo) { box.innerHTML = '<p class="mut">Demo: no live rates — type the shipping charge.</p>'; return; }
    box.innerHTML = '<p class="mut">Getting live rates…</p>';
    try {
      const r = await api('shipping_quote', { body: { items, postcode: zip, carrier: carrierOf(),
        city: $('#coCity').value.trim(), state: $('#coState').value.trim().toUpperCase(),
        residential: true } });
      const methods = r.methods || [];
      if (!methods.length) { box.innerHTML = '<p class="mut">No rates came back for ZIP ' + esc(zip) + '.</p>'; return; }
      box.innerHTML = '<ul class="list">' + methods.map((m, ix) =>
        `<li><button class="link" data-co-rate="${ix}"><span class="row"><strong>${esc(m.title)}</strong><strong>${money(m.cost)}</strong></span></button></li>`).join('') + '</ul>';
      box.querySelectorAll('[data-co-rate]').forEach(b => b.onclick = () => applyRate(methods[+b.dataset.coRate]));
      const carrier = carrierOf();
      if (carrier) {
        const match = methods.find(m => {
          const t = m.title.toLowerCase();
          if (carrier === 'freight') return /freight|pallet|ltl/.test(t);
          return t.includes(carrier);
        });
        if (match) applyRate(match);
        else box.insertAdjacentHTML('afterbegin',
          '<p class="mut">No ' + esc(carrier.toUpperCase()) + ' rate for this ZIP/items — tap another rate above or type the charge.</p>');
      }
    } catch (err) {
      box.innerHTML = '<p class="mut">Rates failed: ' + esc(err.message) + ' — type the shipping charge yourself.</p>';
    }
  };
  $('#coRates').onclick = getRates;
  custSel.onchange = () => {
    const c = (data?.customers || []).find(x => String(x.id) === custSel.value);
    if (c) {
      if (c.postcode) $('#coZip').value = String(c.postcode).replace(/\D/g, '').slice(0, 5);
      if (c.city) $('#coCity').value = c.city;
      if (c.state) $('#coState').value = String(c.state).slice(0, 2).toUpperCase();
    }
  };
  $('#coShipTitle').onchange = e => {
    $('#coShipOther').classList.toggle('hidden', e.target.value !== '__other');
    coQuoted = null;
    if (carrierOf()) getRates();
    else if (/pickup/i.test(e.target.value)) { $('#coShipCost').value = '0.00'; totals(); }
  };
  let coTimer = null;
  $('#coProdSearch').oninput = e => {
    clearTimeout(coTimer);
    const q = e.target.value.trim();
    coTimer = setTimeout(async () => {
      const box = $('#coProdResults'); if (!box) return;
      if (!q) { box.innerHTML = '<p class="mut small">Search results appear here. Tap one to add it to the order.</p>'; return; }
      box.innerHTML = '<p class="mut">Searching…</p>';
      try {
        const items = demo
          ? (data.products || []).filter(x => (x.id + ' ' + x.model + ' ' + x.name + ' ' + (x.barcode || '')).toLowerCase().includes(q.toLowerCase()))
          : ((await api('product_search', { query: { q, limit: 30 } })).items || []);
        box.innerHTML = items.length ? `<ul class="list">${items.map(x => `<li><button class="link" data-co-add='${esc(JSON.stringify(x))}'>
          <span class="row"><strong>${esc(x.name)}</strong><strong>${x.call_for_price ? 'Call' : money(x.price)}</strong></span>
          <small class="mut">${esc(x.model || '')} · Qty ${num(x.quantity)} — tap to add</small></button></li>`).join('')}</ul>`
          : '<p class="mut">Nothing found for that search.</p>';
        box.querySelectorAll('[data-co-add]').forEach(b => b.onclick = async () => {
          const prod = JSON.parse(b.dataset.coAdd);
          let groups = [];
          if (!demo) {
            try {
              const r = await api('product_attributes', { query: { id: prod.id } });
              const byOption = new Map();
              for (const a of r.items || []) {
                if (!byOption.has(a.option)) byOption.set(a.option, []);
                byOption.get(a.option).push({ name: a.option, value: a.value,
                  price: +a.price || 0, prefix: a.prefix === '-' ? '-' : '+' });
              }
              groups = [...byOption.entries()].map(([option, values]) => ({ option, values }));
            } catch (e) { /* older plugin: Attributes text box still works */ }
          }
          const found = !groups.length && createOrderItems.find(i =>
            String(i.products_id) === String(prod.id) && !i.attrGroups?.length);
          if (found) found.qty = (+found.qty || 0) + 1;
          else {
            const item = { products_id: prod.id, name: prod.name, model: prod.model || '',
              qty: 1, price: +prod.price || 0, base_price: +prod.price || 0,
              attributes: '', attrGroups: groups, attrSel: groups.map(() => 0),
              attrSelections: null };
            if (groups.length) {
              item.attrSelections = groups.map(g => g.values[0])
                .map(v => ({ name: v.name, value: v.value, price: v.price, prefix: v.prefix }));
              item.attributes = item.attrSelections.map(a => `${a.name}: ${a.value}`).join('; ');
              item.price = Math.max(0, item.base_price +
                item.attrSelections.reduce((a, x) => a + (x.prefix === '-' ? -x.price : x.price), 0));
            }
            createOrderItems.push(item);
          }
          toast('Added ' + (prod.model || prod.name) +
            (groups.length ? ' — pick its options below' : ''));
          drawItems();
        });
      } catch (err) { box.innerHTML = `<p class="mut">Search failed: ${esc(err.message)}</p>`; }
    }, 350);
  };
  const msg = (text, err) => { const el = $('#coStatusMsg'); el.className = ''; el.textContent = text;
    el.style.background = err ? '#fbe3e1' : '#dff2e6'; el.style.color = err ? '#b3261e' : '#177245'; };
  $('#coSubmit').onclick = async () => {
    const customerId = custSel.value;
    const customer = customerId ? null : { firstname: $('#coFirst').value.trim(), lastname: $('#coLast').value.trim(),
      email: $('#coEmail').value.trim(), telephone: $('#coPhone').value.trim() };
    if (!customerId && (!customer.firstname || !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(customer.email)))
      return msg('Pick an existing customer, or enter a new customer first name and a valid email.', true);
    const items = createOrderItems.filter(i => (+i.qty || 0) > 0)
      .map(i => ({ products_id: i.products_id, name: i.name, model: i.model, qty: +i.qty,
        price: i.attrSelections?.length ? (i.base_price ?? (+i.price || 0)) : +i.price || 0,
        attributes: i.attrSelections?.length ? i.attrSelections : (i.attributes || '') }));
    if (!items.length) return msg('Add at least one product with a quantity above zero.', true);
    const total = totals();
    const paySel = $('#coPayment');
    const payOpt = paySel.options[paySel.selectedIndex];
    const shipSel = $('#coShipTitle');
    const shipOpt = shipSel.options[shipSel.selectedIndex];
    const quoted = (typeof coQuoted !== 'undefined' && coQuoted && coQuoted.forValue === shipSel.value)
      ? coQuoted : null;
    const shipTitle = quoted ? quoted.title
      : shipSel.value === '__other'
        ? ($('#coShipOther').value.trim() || 'Shipping') : shipSel.value;
    const shipCode = quoted ? quoted.code : (shipOpt?.dataset?.code || '');
    if (!demo && shipOpt?.dataset?.carrier && !quoted && (+$('#coShipCost').value || 0) <= 0)
      return msg('No shipping rate yet — tap Get shipping rates (ZIP + products), tap a rate, or type the shipping charge. A carrier order cannot save with $0 shipping by accident.', true);
    const noPay = ['Quote Only', 'On Account'].includes(paySel.value);
    const paidRaw = $('#coAmountPaid').value.trim();
    const amountPaid = noPay ? 0 : (paidRaw === '' ? total : (+paidRaw || 0));
    if (amountPaid > total + 0.005)
      return msg('Amount paid cannot be more than the order total (' + money(total) + ').', true);
    if (!confirm(`Create this order (${money(total)})${demo ? ' in demo data' : ' on the store'}?`
      + `\nShipping: ${shipTitle} ${money(+$('#coShipCost').value || 0)}`
      + `\nPayment: ${paySel.value} — ${money(amountPaid)} paid`
      + (amountPaid < total ? `, ${money(total - amountPaid)} balance due` : '')
      + `\nShelf stock will be decremented. No payment is taken here.`)) return;
    if (demo) {
      const cust = customerId ? data.customers.find(c => String(c.id) === customerId) : customer;
      const id = data.orders.reduce((m, o) => Math.max(m, +o.id || 0), 0) + 1;
      const st = statuses.find(x => String(x.id) === $('#coStatus').value);
      data.orders.unshift({ id, customers_id: customerId || '', customer: ((cust.firstname || '') + ' ' + (cust.lastname || '')).trim(),
        email: cust.email, date: new Date().toISOString().slice(0, 19).replace('T', ' '),
        status_id: +$('#coStatus').value || 1, status: st ? st.name : 'Pending',
        payment_method: paySel.value, shipping_method: shipTitle, total, currency: 'USD' });
      closeSheet(); tab = 'orders'; render(); toast('Demo: order #' + id + ' created locally');
      return;
    }
    if (!navigator.onLine) return msg('Offline — orders cannot be created until you reconnect.', true);
    const btn = $('#coSubmit'); btn.disabled = true; btn.textContent = '⏳ Creating…';
    try {
      const r = await api('order_create', { body: {
        ...(customerId ? { customer_id: +customerId } : { customer }),
        items, shipping: { title: shipTitle, code: shipCode, cost: +$('#coShipCost').value || 0 },
        payment_method: paySel.value,
        payment_module_code: payOpt?.dataset?.code || '',
        payment_type: payOpt?.dataset?.type || '',
        amount_paid: amountPaid,
        payment_reference: $('#coPayRef').value.trim(),
        status: +$('#coStatus').value || 1,
        comments: $('#coComments').value.trim() } });
      closeSheet(); tab = 'orders';
      toast('Order created' + (r.id ? ' #' + r.id : '') + ' — ' + money(total));
      await refresh();
      if (r.id) openOrder(Number(r.id));
    } catch (err) {
      msg('Create failed: ' + err.message, true);
      btn.disabled = false; btn.textContent = 'Create order';
    }
  };
}
function viewCustomers() {
  let list = data.customers.filter(c => !custSearch ||
    (c.firstname + ' ' + c.lastname + ' ' + c.email + ' ' + c.telephone).toLowerCase().includes(custSearch.toLowerCase()));
  return `<h2>Customers</h2>
  <p class="mut small" style="margin:0 2px 6px">Swipe left on a customer to delete.</p>
  <input id="custSearch" type="search" placeholder="Search name, email, phone" value="${esc(custSearch)}">
  <ul class="list">${list.map(c => `<li data-swipe-kind="customer" data-swipe-id="${c.id}" data-swipe-label="${esc(c.firstname + ' ' + c.lastname)}"><button class="link" data-customer="${c.id}">
    <span class="row"><strong>${esc(c.firstname + ' ' + c.lastname)}</strong><small class="mut">#${c.id}</small></span>
    <small class="mut">${esc(c.email)}${c.telephone ? ' · ' + esc(c.telephone) : ''}</small>
  </button></li>`).join('') || '<li class="empty">No customers match.</li>'}</ul>`;
}
function viewProducts() {
  return `<h2>Products</h2>
  <div class="row" style="align-items:stretch;gap:8px">
    <input id="prodSearch" type="search" placeholder="Search ID, model/SKU, name, barcode" value="${esc(prodSearch)}" style="margin:0">
    <button class="btn amber" id="scanBtn" style="flex:0 0 auto">📷 Scan</button>
    <button class="btn" id="addProductBtn" style="flex:0 0 auto">＋ Add product</button>
  </div>
  <div id="prodResults"><p class="mut">${demo ? 'Demo products below — search or tap one.' : 'Search the catalog, or scan a barcode. Camera scanning needs HTTPS and permission; manual entry always works.'}</p>
  ${demo ? productList(data.products) : ''}</div>`;
}
function productList(items) {
  return `<ul class="list">${items.map(p => `<li><button class="link" data-product='${esc(JSON.stringify(p))}'>
    <span class="row"><strong>${esc(p.name)}</strong><strong>${p.call_for_price ? 'Call' : money(p.price)}</strong></span>
    <span class="row"><small class="mut">${esc(p.model)} · ${esc(p.manufacturer || '')}</small>
    <span class="pill ${p.quantity > 5 ? 'ok' : p.quantity > 0 ? 'warn' : 'bad'}">Qty ${num(p.quantity)}</span></span>
  </button></li>`).join('') || '<li class="empty">Nothing found.</li>'}</ul>`;
}

/* ---------------- Inventory Maintenance (scan -> qty -> next scan) ---------------- */
function viewInventory() {
  return `<h2>Inventory Maintenance</h2>
  <div class="card">
    <p style="margin-top:0">Scan a barcode, enter the quantity, save — then scan the next one.</p>
    <button class="btn amber block" id="invScanBtn" style="font-size:19px;padding:16px">📷 Scan barcode</button>
    <label>Or type barcode / model</label>
    <div class="row" style="align-items:stretch;gap:8px">
      <input id="invManual" placeholder="Barcode / model / ID" style="margin:0" autocomplete="off">
      <button class="btn" id="invGo" style="flex:0 0 auto">Look up</button>
    </div>
    <p class="mut small">Camera scanning needs Chrome on Android (or recent Safari) over HTTPS with camera permission. Typing always works. Prices are never changed here.</p>
  </div>
  <h3>Counted this session (${invSession.length})</h3>
  ${invSession.length ? `<ul class="list">${invSession.map((x, ix) => `<li data-swipe-kind="inv" data-swipe-id="${ix}" data-swipe-label="${esc(x.model)}">
      <span class="row"><strong>${esc(x.model)}</strong><span class="pill ok">Qty ${num(x.oldQty)} → ${num(x.newQty)}</span></span>
      <small class="mut">${esc(x.name)} · ${esc(x.mode)} ${num(x.amount)} · ${esc(x.time)}</small>
    </li>`).join('')}</ul>
    <button class="btn ghost block" id="invClear">Clear session list</button>`
    : '<p class="mut">Nothing counted yet. Tap Scan barcode to start.</p>'}`;
}
async function inventoryLookup(code) {
  code = String(code || '').trim();
  if (!code) return;
  if (demo) {
    const items = data.products.filter(p => String(p.barcode || '') === code || p.model === code || String(p.id) === code);
    return inventoryFound(code, items);
  }
  if (!navigator.onLine) { toast('Offline — inventory counting needs a connection so counts save right away.'); return; }
  sheet('<p class="mut">Looking up ' + esc(code) + '…</p>');
  try {
    const r = await api('inventory_lookup', { query: { code } });
    inventoryFound(code, r.items || []);
  } catch (e) {
    // Older plugin without inventory endpoints: exact-filter product search.
    try {
      const r = await api('product_search', { query: { q: code, limit: 50 } });
      const items = (r.items || []).filter(p => String(p.barcode || '') === code || p.model === code || String(p.id) === code);
      inventoryFound(code, items);
    } catch (e2) {
      sheet(`<h2>Lookup failed</h2><p>${esc(e2.message)}</p>
        <p class="mut small">Inventory counting needs the updated Store Manager plugin (v3.4.0+) on the store.</p>
        <button class="btn block" id="invRetry">Try again</button>
        <button class="btn ghost block" data-close-sheet="1">Close</button>`);
      $('#invRetry').onclick = () => openInventoryScanner();
    }
  }
}
function inventoryFound(code, items) {
  if (!items.length) {
    sheet(`<h2>Not found</h2><p>No product with barcode/model <strong>${esc(code)}</strong>.</p>
      <p class="mut small">If the barcode is not assigned yet, find the product in Products or in admin Inventory Maintenance and add the barcode there, then scan again.</p>
      <button class="btn amber block" id="invAgain">📷 Scan next</button>
      <button class="btn ghost block" data-close-sheet="1">Close</button>`);
    $('#invAgain').onclick = () => openInventoryScanner();
    return;
  }
  if (items.length > 1) {
    sheet(`<h2>Which product?</h2><p class="mut">${items.length} products share barcode/model ${esc(code)} — tap the right one.</p>
      <ul class="list">${items.map(p => `<li><button class="link" data-inv-pick='${esc(JSON.stringify(p))}'>
        <span class="row"><strong>${esc(p.name)}</strong><span class="pill">Qty ${num(p.quantity)}</span></span>
        <small class="mut">${esc(p.model)} · ${esc(p.manufacturer || '')}${p.barcode ? ' · ' + esc(p.barcode) : ''}</small>
      </button></li>`).join('')}</ul>
      <button class="btn ghost block" data-close-sheet="1">Cancel</button>`);
    document.querySelectorAll('[data-inv-pick]').forEach(b => b.onclick = () => {
      try { openInventoryCount(JSON.parse(b.dataset.invPick)); } catch {} });
    return;
  }
  openInventoryCount(items[0]);
}
function openInventoryCount(p) {
  const img = p.image && active() ? active().url.replace(/\/?$/, '/') + 'images/' + p.image : '';
  sheet(`<div class="row"><h2 style="margin:0">Count stock</h2><button class="btn ghost" data-close-sheet="1">Close</button></div>
  ${img ? `<img class="thumb" style="width:110px;height:110px" src="${esc(img)}" alt="">` : ''}
  <h3 style="margin-bottom:2px">${esc(p.name)}</h3>
  <p class="mut" style="margin-top:0">Model <strong>${esc(p.model)}</strong>${p.barcode ? ' · Barcode ' + esc(p.barcode) : ''}
    ${p.manufacturer ? ' · ' + esc(p.manufacturer) : ''}<br>
    Current qty <strong style="font-size:20px">${num(p.quantity)}</strong>
    ${p.in_store ? ' · <span class="pill ok">In Store</span>' : p.shipping_tag ? ' · <span class="pill warn">Ships from Vendor</span>' : ''}</p>
  <div class="chips" id="invModes">
    <button class="chip on" data-mode="set">Set qty to</button>
    <button class="chip" data-mode="add">Add</button>
    <button class="chip" data-mode="sub">Subtract</button>
  </div>
  <div class="row" style="align-items:stretch;gap:8px">
    <button class="btn ghost" id="invMinus" style="flex:0 0 56px;font-size:24px">−</button>
    <input id="invQty" type="number" inputmode="decimal" min="0" step="any" value="${p.quantity}" style="margin:0;font-size:26px;text-align:center">
    <button class="btn ghost" id="invPlus" style="flex:0 0 56px;font-size:24px">+</button>
  </div>
  <label style="display:flex;gap:8px;align-items:center;font-weight:400;margin:12px 0">
    <input type="checkbox" id="invInStore" style="width:auto;margin:0" ${p.in_store ? 'checked' : ''}>
    In Store (on the shelf here)</label>
  <button class="btn amber block" id="invSaveNext" style="font-size:18px;padding:15px">Save &amp; scan next</button>
  <button class="btn block" id="invSaveDone">Save &amp; done</button>
  <p class="mut small">Set = exact count on the shelf. Add/Subtract adjust the current qty. Qty never goes below 0.</p>`);
  let mode = 'set';
  document.querySelectorAll('#invModes .chip').forEach(c => c.onclick = () => {
    mode = c.dataset.mode;
    document.querySelectorAll('#invModes .chip').forEach(x => x.classList.toggle('on', x === c));
    const q = $('#invQty');
    q.value = mode === 'set' ? p.quantity : '';
    q.placeholder = mode === 'set' ? '' : 'How many?';
    q.focus(); q.select();
  });
  $('#invMinus').onclick = () => { const q = $('#invQty'); q.value = Math.max(0, (parseFloat(q.value) || 0) - 1); };
  $('#invPlus').onclick = () => { const q = $('#invQty'); q.value = (parseFloat(q.value) || 0) + 1; };
  const save = async next => {
    const amount = parseFloat($('#invQty').value);
    if (Number.isNaN(amount) || amount < 0) { toast('Enter a quantity'); $('#invQty').focus(); return; }
    const inStore = $('#invInStore').checked;
    const newQty = mode === 'set' ? amount : mode === 'add' ? Number(p.quantity) + amount : Math.max(0, Number(p.quantity) - amount);
    if (demo) {
      p.quantity = newQty;
      invSession.unshift({ id: p.id, model: p.model, name: p.name, oldQty: newQty === amount && mode === 'set' ? p.quantity : p.quantity,
        newQty, mode, amount, time: new Date().toLocaleTimeString() });
      save('zenxMobileInvSession', invSession);
      toast('Demo: ' + p.model + ' qty → ' + newQty);
      if (next) openInventoryScanner(); else { closeSheet(); tab = 'inventory'; render(); }
      return;
    }
    if (!navigator.onLine) { toast('Offline — counts are blocked until you reconnect, so nothing is lost or doubled.'); return; }
    const btn = next ? $('#invSaveNext') : $('#invSaveDone');
    btn.disabled = true; btn.textContent = '⏳ Saving…';
    try {
      let r;
      try {
        r = await api('inventory_qty', { body: { id: p.id, mode, amount, in_store: inStore, expected_qty: Number(p.quantity) } });
      } catch (e) {
        if (!/unknown action/i.test(e.message)) throw e;
        await api('bulk_products', { body: { items: [{ id: p.id, quantity: newQty }] } });
        r = { quantity: newQty, old_quantity: Number(p.quantity) };
      }
      invSession.unshift({ id: p.id, model: p.model, name: p.name,
        oldQty: r.old_quantity ?? Number(p.quantity), newQty: r.quantity ?? newQty,
        mode, amount, time: new Date().toLocaleTimeString() });
      invSession = invSession.slice(0, 200);
      save('zenxMobileInvSession', invSession);
      if (navigator.vibrate) navigator.vibrate(60);
      toast(p.model + ' qty → ' + (r.quantity ?? newQty));
      if (next) openInventoryScanner();
      else { closeSheet(); tab = 'inventory'; render(); }
    } catch (e) {
      toast('Save failed: ' + e.message);
      btn.disabled = false; btn.textContent = next ? 'Save & scan next' : 'Save & done';
    }
  };
  $('#invSaveNext').onclick = () => save(true);
  $('#invSaveDone').onclick = () => save(false);
  setTimeout(() => { const q = $('#invQty'); if (q) { q.focus(); q.select(); } }, 60);
}
function openInventoryScanner() { openScanner(code => inventoryLookup(code), 'Scan barcode — Inventory'); }

function viewStores() {
  return `<h2>Stores</h2>
  ${demo ? '<div class="card"><strong>Demo mode</strong><p class="mut">Sample data only. Connect a store below to manage it for real.</p><button class="btn ghost" id="simOrderBtn">🔔 Simulate a new order (test alert)</button></div>' : ''}
  <div class="card"><h3 style="margin-top:0">🔔 New-order alerts</h3>
    <label style="display:flex;gap:8px;align-items:center;font-weight:400">
      <input type="checkbox" id="alertSoundToggle" style="width:auto;margin:0" ${alertSettings.sound ? 'checked' : ''}>
      Play a sound when a new order comes in</label>
    <span class="row" style="margin-top:10px">
      <button class="btn ghost" id="testSoundBtn">▶ Test sound</button>
      <button class="btn ghost" id="notifyBtn">Enable push notifications</button>
      <button class="btn ghost" id="testPushBtn">Send test push</button></span>
    <p class="mut small" id="notifyStatus"></p>
    <p class="mut small"><strong>Push works with the phone locked and the app closed:</strong> the store sends a push on each new order and your phone plays its notification tone and vibrates. Tap the notification to open the order. If you hear nothing, check phone Settings → Apps → this app/Chrome → Notifications are on with sound, Do Not Disturb is off (or this app is allowed through), and battery is set to Unrestricted. While the app is open it also checks every 60 seconds and chimes in-app. Existing orders never alert.</p>
  </div>
  <ul class="list">${profiles.map(p => `<li data-swipe-kind="store" data-swipe-id="${p.id}" data-swipe-label="${esc(p.name)}">
    <span class="row"><strong>${esc(p.name)}</strong>${p.id === activeId && !demo ? '<span class="pill ok">Active</span>' : ''}</span>
    <small class="mut">${esc(p.url)}</small>
    <span class="row" style="margin-top:8px">
      <button class="btn ${p.id === activeId && !demo ? 'ghost' : ''}" data-switch="${p.id}">Switch to this store</button>
      <button class="btn ghost" data-remove="${p.id}">Remove</button></span>
  </li>`).join('') || '<li class="empty">No stores saved yet.</li>'}</ul>
  <div class="card"><h3 style="margin-top:0">Connect a store</h3>
    <label>Store name</label><input id="fName" placeholder="My Store">
    <label>Store URL (https)</label><input id="fUrl" type="url" inputmode="url" placeholder="https://yourstore.com">
    <label>Access token</label><input id="fToken" type="password" autocomplete="off" placeholder="From admin → Tools → zenX Store Manager">
    <div id="connectStatus" class="hidden" role="status" style="margin:8px 0;padding:10px 12px;border-radius:10px;font-size:14.5px"></div>
    <button class="btn amber block" id="scanQrBtn">📷 Scan QR code from admin</button>
    <button class="btn block" id="connectBtn">Connect &amp; pull</button>
    <button class="btn ghost block" id="demoBtn">${demo ? 'Exit demo' : 'Try demo data'}</button>
    <p class="mut small">The token is stored only on this phone/browser (local storage), never sent anywhere except your store over HTTPS. Anyone with the token can manage the store — keep your phone locked, and revoke/regenerate the token in admin if the phone is lost.</p>
    <p class="mut small"><strong>Install:</strong> Android Chrome → ⋮ → Add to Home screen / Install app. iPhone Safari → Share → Add to Home Screen.</p>
  </div>`;
}
function viewConnect() {
  return `<div class="card" style="margin-top:22px"><h2 style="margin-top:0">zenX Store Manager Mobile</h2>
  <p>Orders, customers, products, barcode lookup and reports for your Zen Cart store — free and fully unlocked.</p>
  <button class="btn block" data-goto="stores">Connect a store</button>
  <button class="btn ghost block" id="demoBtn2">Try demo data</button></div>`;
}

/* ---------------- Sheets (detail) ---------------- */
function sheet(html) { const s = $('#sheet');
  s.innerHTML = `<div class="panel">${html}</div>`; s.classList.remove('hidden');
  s.querySelectorAll('[data-close-sheet]').forEach(b => b.onclick = () => closeSheet());
  s.onclick = e => { if (e.target === s) closeSheet(); }; }
function closeSheet() { stopScan(); $('#sheet').classList.add('hidden'); $('#sheet').innerHTML = ''; }
const addrHtml = a => a ? `<p style="margin:4px 0">${esc(a.name)}${a.company ? '<br>' + esc(a.company) : ''}<br>${esc(a.street_address)}${a.suburb ? '<br>' + esc(a.suburb) : ''}<br>${esc(a.city)}, ${esc(a.state)} ${esc(a.postcode)}<br>${esc(a.country)}</p>` : '';

function openEmailCompose({ to, name, orderId, statusName }) {
  const store = data?.store || 'our store';
  const templates = {
    update: { label: 'Order update', subject: orderId ? `Update on your order #${orderId}` : 'Update from ' + store,
      body: `Hi ${name || ''},\n\nA quick update on your order${orderId ? ' #' + orderId : ''}${statusName ? ': it is now ' + statusName : ''}.\n\nReply to this email if you have any questions.\n\nThank you,\n${store}` },
    question: { label: 'Question about your order', subject: orderId ? `Question about your order #${orderId}` : 'Question about your order',
      body: `Hi ${name || ''},\n\nWe have a question about your order${orderId ? ' #' + orderId : ''}:\n\n\n\nPlease reply to this email or call us.\n\nThank you,\n${store}` },
    pickup: { label: 'Pickup ready', subject: orderId ? `Your order #${orderId} is ready for pickup` : 'Your order is ready for pickup',
      body: `Hi ${name || ''},\n\nYour order${orderId ? ' #' + orderId : ''} is ready for pickup.\n\nPlease bring your order number when you come in.\n\nThank you,\n${store}` },
    shipping: { label: 'Shipping update', subject: orderId ? `Shipping update for order #${orderId}` : 'Shipping update',
      body: `Hi ${name || ''},\n\nA shipping update on your order${orderId ? ' #' + orderId : ''}:\n\n\n\nReply to this email if you have any questions.\n\nThank you,\n${store}` },
    blank: { label: 'Blank message', subject: orderId ? `About your order #${orderId}` : '', body: `Hi ${name || ''},\n\n\n\nThank you,\n${store}` }
  };
  sheet(`<div class="row"><h2 style="margin:0">✉️ Email customer</h2><button class="btn ghost" data-close-sheet="1">Close</button></div>
  <label>Template</label>
  <select id="emTemplate">${Object.entries(templates).map(([k, t]) => `<option value="${k}">${esc(t.label)}</option>`).join('')}</select>
  <label>To</label><input id="emTo" type="email" value="${esc(to || '')}" placeholder="customer@email.com">
  <label>Subject</label><input id="emSubject" value="${esc(templates.update.subject)}">
  <label>Message</label><textarea id="emBody" rows="9">${esc(templates.update.body)}</textarea>
  <div id="emStatus" class="hidden" role="status" style="margin:8px 0;padding:10px 12px;border-radius:10px;font-size:14.5px"></div>
  <button class="btn block" id="emSend">Send email</button>
  <a class="btn ghost block" id="emMailto" href="#">Open in my mail app instead</a>
  <p class="mut small">Sends from the store through the Store Manager plugin and is audit-logged. You will be asked to confirm before it sends.</p>`);
  const status = (msg, err) => { const el = $('#emStatus');
    el.className = ''; el.textContent = msg;
    el.style.background = err ? '#fbe3e1' : '#e3edf8'; el.style.color = err ? '#b3261e' : '#0b2a4a'; };
  const mailto = () => { $('#emMailto').href = 'mailto:' + encodeURIComponent($('#emTo').value.trim()) +
    '?subject=' + encodeURIComponent($('#emSubject').value) + '&body=' + encodeURIComponent($('#emBody').value); };
  mailto();
  $('#emTemplate').onchange = e => { const t = templates[e.target.value];
    $('#emSubject').value = t.subject; $('#emBody').value = t.body; mailto(); };
  ['emTo', 'emSubject', 'emBody'].forEach(id => $('#' + id).oninput = mailto);
  $('#emSend').onclick = async () => {
    const toV = $('#emTo').value.trim(), subj = $('#emSubject').value.trim(), body = $('#emBody').value.trim();
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(toV)) { status('Enter a valid customer email address.', true); return; }
    if (!subj) { status('Enter a subject.', true); return; }
    if (!body) { status('Write a message first.', true); return; }
    if (!demo && !orderId) { status('No order on file for this customer yet — use “Open in my mail app instead”, or email from an order so it is logged on the order.', true); return; }
    if (!confirm(`Send this email to ${toV}?\n\nSubject: ${subj}`)) return;
    if (demo) { toast('Demo: email would send to ' + toV); closeSheet(); return; }
    if (!navigator.onLine) { status('Offline — email cannot send until you reconnect. Use “Open in my mail app” instead.', true); return; }
    const btn = $('#emSend'); btn.disabled = true; btn.textContent = '⏳ Sending…';
    try {
      await api('order_email', { body: { id: orderId || 0, to: toV, subject: subj, body } });
      toast('Email sent to ' + toV); closeSheet();
    } catch (e) {
      status('Send failed: ' + e.message + ' — try “Open in my mail app instead”.', true);
      btn.disabled = false; btn.textContent = 'Send email';
    }
  };
}
/* ---------------- Gaps: credit memo + product clone/attributes ----------------
   Same token bridge as desktop. Clone/copy/clear write to the store after
   confirmation; credit memo is print-only (never refunds or edits). */
function printCreditMemo(id, d) {
  const reason = prompt(`Credit memo for order #${id}. Reason for the credit:`,
    'Returned / cancelled items');
  if (reason === null) return;
  const o = d.order || {};
  const neg = n => money(-Math.abs(Number(n) || 0), o.currency);
  const items = (d.products || []).map(p => {
    const qty = Number(p.products_quantity) || 0;
    const price = Number(p.final_price ?? p.products_price) || 0;
    const attrs = (p.attributes || []).map(a =>
      (a.products_options || a.name || '') + ': ' + (a.products_options_values || a.value || ''))
      .filter(x => x !== ': ').join('; ');
    return `<tr><td>${qty}</td><td>${esc(p.products_name)}${attrs ? `<br><small>${esc(attrs)}</small>` : ''}</td>` +
      `<td>${esc(p.products_model || '')}</td><td class="r">${neg(price)}</td>` +
      `<td class="r">${neg(qty * price)}</td></tr>`;
  }).join('');
  const totals = (d.totals || []).map(t =>
    `<tr><td class="r">${esc(t.title)}</td><td class="r" style="width:130px">${neg(t.value)}</td></tr>`).join('');
  const creditDue = Math.abs(Number((d.totals || []).slice(-1)[0]?.value) ||
    Number(o.order_total) || 0);
  const html = `<!doctype html><html><head><meta charset="utf-8"><title>Credit Memo #${id}</title>
  <style>body{font:14px Arial,sans-serif;color:#16283f;margin:36px}h1{color:#17365d;margin:0 0 4px}
  table{border-collapse:collapse;width:100%;margin-top:16px}th{background:#17365d;color:#fff;text-align:left;padding:8px}
  td{padding:7px 8px;border-bottom:1px solid #d4deea}.r{text-align:right}.tot td{font-weight:700;border:none}
  .credit{color:#a11}</style></head><body>
  <h1>Credit Memo — Order #${id}</h1>
  <p><b>${esc(data?.store || 'Store')}</b><br>
  Customer: <b>${esc(o.customers_name || d.addresses?.customer?.name || '')}</b>
  ${esc(o.customers_email_address || d.addresses?.customer?.email || '')}<br>
  ${(() => { const blk = (label, a) => {
      if (!a) return '';
      const lines = [a.name, a.company, a.street_address, a.suburb,
        [a.city, a.state, a.postcode].filter(Boolean).join(', '), a.country]
        .map(x => String(x || '').trim()).filter(Boolean);
      return lines.length ? `<b>${label}:</b> ${lines.map(esc).join(', ')}<br>` : '';
    };
    return blk('Bill to', d.addresses?.billing) + blk('Ship to', d.addresses?.delivery); })()}
  Credit date: ${new Date().toISOString().slice(0, 10)} · Original order date: ${esc(String(o.date_purchased || '').slice(0, 16))}<br>
  Reason: ${esc(reason.trim() || 'Returned / cancelled items')}
  ${o.payment_method ? `<br>Payment: ${esc(o.payment_method)}` : ''}</p>
  <table><thead><tr><th>Qty</th><th>Product</th><th>Model</th><th class="r">Price</th><th class="r">Line total</th></tr></thead>
  <tbody>${items}</tbody></table>
  <table class="tot">${totals}
  <tr><td class="r credit">Credit due to customer:</td><td class="r credit" style="width:130px">${money(creditDue, o.currency)}</td></tr></table>
  <p style="margin-top:28px">This credit memo applies to the order above. Keep it with your records.</p>
  </body></html>`;
  const w = window.open('', '_blank');
  if (!w) { toast('Allow pop-ups to print the credit memo.'); return; }
  w.document.write(html); w.document.close(); w.focus();
  setTimeout(() => { try { w.print(); } catch {} }, 300);
  toast('Credit memo ready — printing does not refund money or change the order.');
}
const mobileAttrClip = () => load('zenxMobileAttrClip', null);
async function mobileCloneProduct(p) {
  const model = prompt(`Clone “${p.name}” (${p.model || 'no model'}) — new model/SKU:`,
    (p.model || 'PRODUCT') + '-COPY');
  if (model === null || !model.trim()) return;
  const name = prompt('Name for the copy:', p.name);
  if (name === null) return;
  if (!confirm(`Clone ${p.model} → ${model.trim()} (starts INACTIVE)${demo ? ' in demo data' : ' on the store now'}?\n` +
    'Copies descriptions, categories, attributes, meta, specials and featured rows. ' +
    'Picture reference is shared; barcode is cleared.')) return;
  if (demo) {
    const copy = { ...p, id: Math.max(...data.products.map(x => +x.id || 0)) + 1,
      model: model.trim(), name: name.trim() || p.name, status: 0, barcode: '' };
    data.products.push(copy);
    toast('Demo: cloned to ' + copy.model + ' (inactive)');
    closeSheet(); render(); return;
  }
  if (!navigator.onLine) { toast('Offline — cloning is blocked until you reconnect.'); return; }
  try {
    const r = await api('product_clone', { body: { id: p.id, model: model.trim(),
      name: name.trim() || undefined, status: 0, copy_categories: true,
      copy_attributes: true, copy_meta: true, copy_specials: true, copy_featured: true } });
    toast(`Cloned → ${r.model} (id ${r.id}, inactive, ${r.copied?.attributes ?? 0} attributes)`);
    closeSheet();
  } catch (e) { toast('Clone failed: ' + e.message); }
}
function mobileCopyAttributes(p) {
  save('zenxMobileAttrClip', { sourceId: p.id, sourceModel: p.model || '', sourceName: p.name || '' });
  toast(`Copied attributes from ${p.model || p.name}. Open the target product and tap Paste attributes.`);
}
async function mobilePasteAttributes(p) {
  const clip = mobileAttrClip();
  if (!clip) { toast('Nothing copied yet — open the source product and tap Copy attributes.'); return; }
  if (String(clip.sourceId) === String(p.id)) { toast('That is the source product — open a different target.'); return; }
  const modeAnswer = prompt(`Paste attributes from ${clip.sourceModel || clip.sourceName} onto ${p.model || p.name}.\n` +
    'Type REPLACE to wipe its current attributes first, or MERGE to add only missing pairs:', 'replace');
  if (modeAnswer === null) return;
  const mode = /^m/i.test(modeAnswer.trim()) ? 'merge' : 'replace';
  if (!confirm(`${mode.toUpperCase()} attributes on ${p.model || p.name}${demo ? ' in demo data' : ' on the store now'}?` +
    (mode === 'replace' ? ' Current attributes will be deleted first.' : ''))) return;
  if (demo) { toast(`Demo: attributes would paste (${mode}) onto ${p.model}`); closeSheet(); return; }
  if (!navigator.onLine) { toast('Offline — paste is blocked until you reconnect.'); return; }
  try {
    const r = await api('attributes_copy', { body: { source_id: clip.sourceId,
      target_ids: [p.id], mode, confirm: 'COPY_ATTRIBUTES' } });
    const x = (r.results || [])[0] || {};
    toast(`Pasted (${mode}): ${x.added || 0} added, ${x.removed || 0} removed, ${x.skipped || 0} skipped`);
    closeSheet();
  } catch (e) { toast('Paste failed: ' + e.message); }
}
async function mobileClearAttributes(p) {
  const typed = prompt(`Clear ALL attributes from ${p.model || p.name}? This cannot be undone.\nType CLEAR to confirm:`);
  if (typed !== 'CLEAR') { toast('Clear cancelled — type CLEAR exactly.'); return; }
  if (demo) { toast('Demo: attributes would clear from ' + (p.model || p.name)); closeSheet(); return; }
  if (!navigator.onLine) { toast('Offline — clear is blocked until you reconnect.'); return; }
  try {
    const r = await api('attributes_clear', { body: { product_ids: [p.id], confirm: 'CLEAR_ATTRIBUTES' } });
    toast(`Cleared ${r.removed} attribute(s) from ${p.model || p.name}`);
    closeSheet();
  } catch (e) { toast('Clear failed: ' + e.message); }
}
async function mobileAddProduct() {
  const name = prompt('New product name:');
  if (!name || !name.trim()) return;
  const model = prompt('Model / SKU (must be unique):', '');
  if (model === null) return;
  const price = prompt('Price $ (blank = call for price):', '');
  if (price === null) return;
  const qty = prompt('Stock quantity:', '0');
  if (qty === null) return;
  const callForPrice = price.trim() === '';
  if (!confirm(`Add “${name.trim()}” (${model.trim() || 'no model'}) at ${callForPrice ? 'call for price' : money(parseFloat(price) || 0)}${demo ? ' in demo data' : ' on the store now'}? It starts ACTIVE.`)) return;
  if (demo) {
    data.products.push({ id: Math.max(0, ...data.products.map(x => +x.id || 0)) + 1,
      name: name.trim(), model: model.trim(), price: parseFloat(price) || 0,
      quantity: parseFloat(qty) || 0, status: 1, call_for_price: callForPrice ? 1 : 0,
      manufacturer: '', barcode: '', image: '' });
    toast('Demo: product added'); render(); return;
  }
  if (!navigator.onLine) { toast('Offline — adding is blocked until you reconnect.'); return; }
  try {
    const r = await api('create', { body: { dataset: 'products', item: {
      name: name.trim(), model: model.trim(), price: parseFloat(price) || 0,
      quantity: parseFloat(qty) || 0, status: 1, call_for_price: callForPrice ? 1 : 0 } } });
    toast(`Added ${model.trim() || name.trim()} (id ${r.id})`);
  } catch (e) { toast('Add failed: ' + e.message); }
}
async function mobileDeleteProduct(p) {
  const typed = prompt(`Delete “${p.name}” (${p.model || 'no model'}) permanently? Order history is kept.\nType DELETE to confirm:`);
  if (typed !== 'DELETE') { toast('Delete cancelled — type DELETE exactly.'); return; }
  if (demo) {
    data.products = data.products.filter(x => String(x.id) !== String(p.id));
    toast('Demo: product deleted'); closeSheet(); render(); return;
  }
  if (!navigator.onLine) { toast('Offline — delete is blocked until you reconnect.'); return; }
  try {
    await api('delete', { body: { dataset: 'products', ids: [Number(p.id)] } });
    toast('Deleted ' + (p.model || p.name)); closeSheet();
  } catch (e) { toast('Delete failed: ' + e.message); }
}
async function openOrder(id) {
  sheet('<p class="mut">Loading order #' + id + '…</p>');
  try {
    const d = demo ? window.ZENX_DEMO.orderDetail(id) : await api('order_detail', { query: { id } });
    const o = d.order;
    let labelsHtml = '';
    try {
      const l = demo ? window.ZENX_DEMO.labels : await api('shipping_labels', { query: { order_id: id } });
      if (l.available && (l.labels || []).length) {
        labelsHtml = `<h3>Shipping / tracking</h3><table>${l.labels.map(x =>
          `<tr><td>${esc(x.carrier || '')} ${esc(x.service || '')}<br><small class="mut">${esc(x.tracking_number || '')}</small></td>
           <td class="r">${statusPill(x.status || 'created')}${x.cost ? '<br>' + money(x.cost) : ''}</td></tr>`).join('')}</table>
           <p class="mut small">Labels are bought in admin / desktop — mobile shows status and tracking only.</p>`;
      } else if (!l.available) labelsHtml = '<p class="mut small">zenX Shipping Labels is not installed on this store.</p>';
    } catch {}
    const statuses = data?.statuses?.length ? data.statuses : window.ZENX_DEMO.statuses;
    sheet(`<div class="row"><h2 style="margin:0">Order #${id}</h2><button class="btn ghost" data-close-sheet="1">Close</button></div>
    <p>${statusPill(o.status_name)} <span class="mut">${esc(String(o.date_purchased || '').slice(0, 16))} · ${esc(o.payment_method || '')} · ${esc(o.shipping_method || '')}</span></p>
    <h3>Items</h3><table>${(d.products || []).map(p =>
      `<tr><td>${esc(p.products_name)}<br><small class="mut">${esc(p.products_model)}${(p.attributes || []).map(a => ' · ' + esc(a.products_options || a.name || '') + ': ' + esc(a.products_options_values || a.value || '')).join('')}</small></td>
       <td class="r">×${num(p.products_quantity)}</td><td class="r">${money(p.final_price * p.products_quantity, o.currency)}</td></tr>`).join('')}</table>
    <table>${(d.totals || []).map(t => `<tr><td>${esc(String(t.title).replace(/:$/, ''))}</td><td class="r">${esc(t.text || money(t.value, o.currency))}</td></tr>`).join('')}</table>
    <h3>Customer</h3>${addrHtml(d.addresses?.customer)}
    <p>${d.addresses?.customer?.telephone ? `<a class="btn ghost" href="tel:${esc(d.addresses.customer.telephone)}">📞 Call</a> ` : ''}
       <button class="btn" id="emailCustomerBtn">✉️ Email Customer</button>
       <button class="btn ghost" id="creditMemoBtn">↩ Credit Memo</button></p>
    <h3>Delivery</h3>${addrHtml(d.addresses?.delivery)}
    <h3>Billing</h3>${addrHtml(d.addresses?.billing)}
    ${labelsHtml}
    <h3>Update status</h3>
    <label>New status</label>
    <select id="newStatus">${statuses.map(s => `<option value="${s.id}" ${String(s.id) === String(o.orders_status) ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select>
    <label>Comment (optional)</label><textarea id="statusComment" rows="2" placeholder="Shown in status history"></textarea>
    <label style="display:flex;gap:8px;align-items:center;font-weight:400"><input type="checkbox" id="notifyCust" style="width:auto;margin:0"> Email the customer about this update</label>
    <button class="btn block" id="saveStatus">Save status</button>
    <h3>Status history</h3><table>${(d.history || []).slice().reverse().map(h =>
      `<tr><td>${statusPill(h.status_name || h.orders_status_id)}<br><small class="mut">${esc(String(h.date_added).slice(0, 16))}${Number(h.customer_notified) ? ' · customer notified' : ''}</small>${h.comments ? '<br>' + esc(h.comments) : ''}</td></tr>`).join('') || '<tr><td class="mut">No history</td></tr>'}</table>`);
    $('#creditMemoBtn').onclick = () => printCreditMemo(id, d);
    $('#emailCustomerBtn').onclick = () => openEmailCompose({
      to: d.addresses?.customer?.email || o.customers_email_address || '',
      name: d.addresses?.customer?.name || '', orderId: id, statusName: o.status_name });
    $('#saveStatus').onclick = async () => {
      const sid = Number($('#newStatus').value);
      const sname = statuses.find(s => Number(s.id) === sid)?.name || sid;
      const notify = $('#notifyCust').checked;
      if (!confirm(`Change order #${id} to “${sname}”${notify ? ' and email the customer' : ''}?`)) return;
      if (demo) { toast('Demo: status would change to ' + sname); closeSheet(); return; }
      if (!navigator.onLine) { toast('Offline — status changes are blocked until you reconnect.'); return; }
      try {
        // The store sends the notify email itself (order_update
        // notify) — sending a second order_email here double-emailed.
        const r = await api('order_update', { body: { id, status_id: sid,
          comments: $('#statusComment').value.trim(), notify } });
        toast('Order #' + id + ' → ' + sname
          + (notify ? (r.notified ? ' · customer emailed'
            : ' · EMAIL FAILED' + (r.notify_error ? ': ' + r.notify_error : '')) : ''));
        closeSheet(); refresh();
      } catch (e) { toast('Failed: ' + e.message); }
    };
  } catch (e) { sheet(`<p>Could not load order: ${esc(e.message)}</p><button class="btn block" data-close-sheet="1">Close</button>`); }
}
function openCustomer(id) {
  const c = data.customers.find(x => x.id === id); if (!c) return;
  const mine = data.orders.filter(o => o.customers_id === id);
  const spent = mine.reduce((a, o) => a + o.total, 0);
  sheet(`<div class="row"><h2 style="margin:0">${esc(c.firstname + ' ' + c.lastname)}</h2><button class="btn ghost" data-close-sheet="1">Close</button></div>
  <p class="mut">Customer #${c.id}${c.created ? ' · since ' + esc(String(c.created).slice(0, 10)) : ''} · ${mine.length} recent orders · ${money(spent)}</p>
  <p>${c.telephone ? `<a class="btn ghost" href="tel:${esc(c.telephone)}">📞 ${esc(c.telephone)}</a> ` : ''}
     <button class="btn" id="emailCustomerBtn2">✉️ Email Customer</button></p>
  <p class="mut small">${esc(c.email)}</p>
  <h3>Recent orders</h3>
  <ul class="list">${mine.map(o => `<li><button class="link" data-order="${o.id}">
    <span class="row"><strong>#${o.id}</strong><strong>${money(o.total, o.currency)}</strong></span>
    <span class="row"><small class="mut">${esc(String(o.date).slice(0, 10))}</small>${statusPill(o.status)}</span></button></li>`).join('') || '<li class="empty">No recent orders in the pulled list.</li>'}</ul>`);
  bindOrderButtons($('#sheet'));
  if (!demo && navigator.onLine) {
    api('customer_detail', { query: { id } }).then(d => {
      const host = $('#sheet'); if (!host) return;
      const group = (d.groups || []).find(g => String(g.id) === String(d.customer.group_pricing));
      const extra = document.createElement('div');
      extra.innerHTML = `<h3>Addresses &amp; group</h3>
        <p class="mut small">Group pricing: ${group ? esc(group.name) + ' (' + esc(group.percent) + '% off)' : 'none'}</p>` +
        ((d.addresses || []).map(a => `<p class="mut small">${esc([a.firstname, a.lastname].filter(Boolean).join(' '))}<br>
          ${esc(a.street || '')}${a.suburb ? ', ' + esc(a.suburb) : ''}<br>
          ${esc(a.city || '')} ${esc(a.state || '')} ${esc(a.postcode || '')} ${esc(a.country || '')}
          ${String(a.id) === String(d.customer.default_address_id) ? ' · <b>default</b>' : ''}</p>`).join('')
          || '<p class="mut small">No addresses on file.</p>');
      host.appendChild(extra);
    }).catch(() => {});
  }
  $('#emailCustomerBtn2').onclick = () => openEmailCompose({
    to: c.email, name: c.firstname + ' ' + c.lastname,
    orderId: mine[0]?.id || 0, statusName: mine[0]?.status || '' });
}

/* ---------------- Product picture upload (v19, WebP v20) ----------------
   Mobile had NO image upload before v19 (diagnostics summary only),
   so WebP/resize/Push-highlight desktop changes had nothing to apply
   to here. Uploads go straight to the store via the plugin API
   (upload_media / additional_image_upload, image_type:'products').
   The SERVER plugin decides whether WebP is kept (the default) or
   converted to JPG, per the store setting, and applies the per-type
   Products resize cap (Tools > zenX Store Manager > Image uploads)
   exactly like desktop/admin — mobile must not force JPG for WebP.
   There is no Push step on mobile: the picture is live as soon as
   the upload returns. Originals up to ~7.5 MB are sent untouched
   (WebP included) for the server to keep/convert/resize; bigger
   pictures are shrunk on the phone first (max 2000px) so they fit
   the plugin's 8 MB limit. A shrunk WebP is re-encoded as WebP when
   the phone's canvas supports it, so the server still decides; only
   when canvas cannot encode WebP does the shrink fall back to JPEG,
   and the toast says so. Other formats shrink to JPEG as before. */
function fileToBase64(file) {
  return new Promise((resolve, reject) => {
    const r = new FileReader();
    r.onload = () => resolve(String(r.result).split(',')[1] || '');
    r.onerror = () => reject(new Error('Could not read that picture'));
    r.readAsDataURL(file);
  });
}
async function prepareMobileImage(file) {
  const ext = (file.name.split('.').pop() || '').toLowerCase();
  const isWebp = ext === 'webp' || file.type === 'image/webp';
  const isAvif = ext === 'avif' || file.type === 'image/avif';
  const okExt = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'].includes(ext);
  // AVIF kept like WebP (v21): send untouched up to the plugin's
  // 8 MB limit — canvas cannot encode AVIF, the server resizes it.
  if (okExt && file.size <= (isAvif ? 7.9 : 7.5) * 1024 * 1024) {
    // Untouched — WebP included — so the server plugin decides
    // keep-vs-convert. Mobile never forces JPG here.
    return { filename: file.name, content_base64: await fileToBase64(file),
      shrunk: false, webp: isWebp, avif: isAvif, shrunkNote: '' };
  }
  // Too big for the 8 MB plugin limit (or HEIC/other phone format):
  // decode on the phone and re-encode, max 2000px. A WebP source
  // shrinks to WebP if canvas can encode it (the server then still
  // decides keep-vs-convert); otherwise it falls back to JPEG and
  // shrunkNote makes the toast say so. Other formats shrink to JPEG.
  let bmp;
  try { bmp = await createImageBitmap(file); }
  catch { throw new Error('That picture type is not supported — use JPG, PNG, GIF, WebP or AVIF'); }
  const scale = Math.min(1, 2000 / Math.max(bmp.width, bmp.height));
  const w = Math.max(1, Math.round(bmp.width * scale));
  const h = Math.max(1, Math.round(bmp.height * scale));
  const canvas = document.createElement('canvas'); canvas.width = w; canvas.height = h;
  const ctx = canvas.getContext('2d');
  ctx.drawImage(bmp, 0, 0, w, h);
  if (bmp.close) bmp.close();
  let blob = null, outExt = 'jpg', shrunkNote = '';
  if (isAvif) shrunkNote = 'shrunk on phone to JPG (over the 8 MB limit; canvas cannot encode AVIF)';
  if (isWebp) {
    blob = await new Promise(res => canvas.toBlob(res, 'image/webp', 0.9));
    // Browsers without WebP encoding silently return PNG instead.
    if (blob && blob.type === 'image/webp') outExt = 'webp';
    else {
      blob = null;
      shrunkNote = 'shrunk on phone to JPG (this browser cannot encode WebP)';
    }
  }
  if (!blob) {
    // JPEG has no transparency: flatten onto white behind the image.
    ctx.globalCompositeOperation = 'destination-over';
    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, w, h);
    blob = await new Promise(res => canvas.toBlob(res, 'image/jpeg', 0.9));
  }
  if (!blob) throw new Error('Could not prepare that picture');
  const base = file.name.replace(/\.[^.]*$/, '') || 'picture';
  return { filename: base + '.' + outExt, content_base64: await fileToBase64(blob),
    shrunk: true, webp: outExt === 'webp', avif: false, shrunkNote };
}
async function mobileUploadPicture(p, file, additional) {
  if (!file) return;
  const label = additional ? 'additional picture' : 'main picture';
  if (!confirm(`Upload ${file.name} (${(file.size / 1048576).toFixed(1)} MB) as the ${label} for ${p.model || p.name}?` +
    (additional ? '' : ' It replaces the current main picture on the store right away — no Push step.') +
    ' The store decides whether WebP/AVIF is kept or converted to JPG, and the store Products size limit applies.')) return;
  if (demo) { toast(`Demo: ${label} would upload (${file.name})`); return; }
  if (!navigator.onLine) { toast('Offline — picture upload needs a connection.'); return; }
  toast('Uploading picture…');
  try {
    const prep = await prepareMobileImage(file);
    const r = additional
      ? await api('additional_image_upload', { body: { id: p.id, product_id: p.id,
          filename: prep.filename, content_base64: prep.content_base64, image_type: 'products' } })
      : await api('upload_media', { body: { filename: prep.filename,
          content_base64: prep.content_base64, product_id: p.id, image_type: 'products' } });
    const bits = [];
    // Wording follows the server's converted_from_webp flag: only
    // claim a conversion when the store actually did one, and say
    // "kept as WebP" when a WebP upload came back unconverted.
    const storedName = String(r.image || r.path || r.filename || '');
    if (r.converted_from_webp) bits.push('WebP converted to JPG by the store setting');
    else if (r.converted_from_avif) bits.push('AVIF converted to JPG by the store setting');
    else if (prep.webp && !/\.jpe?g($|\?)/i.test(storedName)) bits.push('kept as WebP');
    else if (prep.avif && !/\.jpe?g($|\?)/i.test(storedName)) bits.push('kept as AVIF');
    if (r.resized) bits.push(`resized to ${r.width}×${r.height}`);
    if (prep.shrunkNote) bits.push(prep.shrunkNote);
    else if (prep.shrunk) bits.push('shrunk on phone to fit upload limit');
    if (!additional && (r.image || r.path || r.filename)) p.image = r.image || r.path || r.filename;
    toast(`Picture live now${bits.length ? ' — ' + bits.join(', ') : ''}. No Push needed.`);
    openProduct(p);
  } catch (e) { toast('Upload failed: ' + e.message); }
}

function openProduct(p) {
  const img = p.image && active() ? active().url.replace(/\/?$/, '/') + 'images/' + p.image : '';
  sheet(`<div class="row"><h2 style="margin:0">${esc(p.name)}</h2><button class="btn ghost" data-close-sheet="1">Close</button></div>
  ${img ? `<img class="thumb" style="width:120px;height:120px" src="${esc(img)}" alt="">` : ''}
  <table>
    <tr><td class="mut">Model / SKU</td><td>${esc(p.model)}</td></tr>
    <tr><td class="mut">Product ID</td><td>${p.id}</td></tr>
    ${p.barcode ? `<tr><td class="mut">Barcode</td><td>${esc(p.barcode)}</td></tr>` : ''}
    <tr><td class="mut">Manufacturer</td><td>${esc(p.manufacturer || '—')}</td></tr>
    <tr><td class="mut">Price</td><td>${p.call_for_price ? 'Call for price' : money(p.price)}</td></tr>
    <tr><td class="mut">Stock qty</td><td><strong>${num(p.quantity)}</strong></td></tr>
    <tr><td class="mut">Status</td><td>${p.status ? 'Active' : 'Inactive'}</td></tr>
  </table>
  <h3>Picture</h3>
  <p class="mut small">${p.image ? esc(p.image) : 'No picture set.'} Upload from camera or gallery — the store decides whether WebP/AVIF is kept or converted to JPG, the store Products size limit applies, and it is live right away (no Push step on mobile).</p>
  <p><label class="btn" for="prodPicMain">⬆ Upload / replace main picture</label>
     <input id="prodPicMain" type="file" accept="image/jpeg,image/png,image/gif,image/webp,image/avif,.jpg,.jpeg,.png,.gif,.webp,.avif" style="display:none"></p>
  <p><label class="btn ghost" for="prodPicAdd">⬆ Add additional picture</label>
     <input id="prodPicAdd" type="file" accept="image/jpeg,image/png,image/gif,image/webp,image/avif,.jpg,.jpeg,.png,.gif,.webp,.avif" style="display:none"></p>
  <h3>Adjust stock</h3>
  <div class="row" style="align-items:stretch;gap:8px">
    <input id="qtyInput" type="number" inputmode="decimal" step="any" value="${p.quantity}" style="margin:0">
    <button class="btn" id="qtySave" style="flex:0 0 auto">Save qty</button>
  </div>
  <p class="mut small">Sets the exact stock quantity (price is never changed from mobile). Confirm before saving.</p>
  <h3>Clone &amp; attributes</h3>
  <p><button class="btn" id="prodCloneBtn">⧉ Clone product…</button>
     <button class="btn ghost" id="prodAttrCopyBtn">Copy attributes</button></p>
  <p><button class="btn ghost" id="prodAttrPasteBtn">Paste attributes here</button>
     <button class="btn ghost" id="prodAttrClearBtn">Clear all attributes…</button></p>
  <p class="mut small">${mobileAttrClip() ? 'Attribute clipboard: ' + esc(mobileAttrClip().sourceModel || mobileAttrClip().sourceName) + '. ' : ''}Clone starts inactive with its own model; barcode cleared. Copy/paste/clear write to the store after confirmation.</p>
  <h3>Delete</h3>
  <p><button class="btn ghost" id="prodDeleteBtn">🗑 Delete this product…</button></p>
  <p class="mut small">Deletes the product, its descriptions, attributes and category links. Order history is kept.</p>`);
  $('#prodPicMain').onchange = e => { mobileUploadPicture(p, e.target.files[0], false); e.target.value = ''; };
  $('#prodPicAdd').onchange = e => { mobileUploadPicture(p, e.target.files[0], true); e.target.value = ''; };
  $('#prodCloneBtn').onclick = () => mobileCloneProduct(p);
  $('#prodDeleteBtn').onclick = () => mobileDeleteProduct(p);
  $('#prodAttrCopyBtn').onclick = () => mobileCopyAttributes(p);
  $('#prodAttrPasteBtn').onclick = () => mobilePasteAttributes(p);
  $('#prodAttrClearBtn').onclick = () => mobileClearAttributes(p);
  $('#qtySave').onclick = async () => {
    const q = parseFloat($('#qtyInput').value);
    if (Number.isNaN(q)) { toast('Enter a quantity'); return; }
    if (!confirm(`Set stock for ${p.model} to ${q} (was ${p.quantity})?`)) return;
    if (demo) { p.quantity = q; toast('Demo: qty set to ' + q); closeSheet(); render(); return; }
    if (!navigator.onLine) { toast('Offline — stock changes are blocked until you reconnect.'); return; }
    try {
      await api('bulk_products', { body: { items: [{ id: p.id, quantity: q }] } });
      toast(p.model + ' qty → ' + q); closeSheet();
    } catch (e) { toast('Failed: ' + e.message); }
  };
}

/* ---------------- Product search + scanner ---------------- */
let prodTimer = null;
async function searchProducts(q) {
  const box = $('#prodResults'); if (!box) return;
  q = q.trim();
  if (!q) { box.innerHTML = demo ? productList(data.products) : '<p class="mut">Type to search, or scan a barcode.</p>'; bindProductButtons(box); return; }
  if (demo) {
    const hit = data.products.filter(p => (p.id + ' ' + p.model + ' ' + p.name + ' ' + (p.barcode || '')).toLowerCase().includes(q.toLowerCase()));
    box.innerHTML = productList(hit); bindProductButtons(box); return;
  }
  box.innerHTML = '<p class="mut">Searching…</p>';
  try {
    const r = await api('product_search', { query: { q, limit: 50 } });
    box.innerHTML = productList(r.items || []); bindProductButtons(box);
  } catch (e) {
    box.innerHTML = `<p class="mut">Search failed: ${esc(e.message)}<br><small>Product search needs the updated Store Manager plugin on the store.</small></p>`;
  }
}
function stopScan() {
  if (scanTimer) { clearInterval(scanTimer); scanTimer = null; }
  if (scanStream) { scanStream.getTracks().forEach(t => t.stop()); scanStream = null; }
}
async function openScanner(onCode, title) {
  sheet(`<div class="row"><h2 style="margin:0">${esc(title || 'Scan barcode')}</h2><button class="btn ghost" data-close-sheet="1">Close</button></div>
  <video class="scan" id="scanVideo" playsinline muted autoplay></video>
  <p class="mut" id="scanMsg">Point the camera at a barcode…</p>
  <label>Or type it</label>
  <div class="row" style="align-items:stretch;gap:8px">
    <input id="scanManual" placeholder="Barcode / model / ID" style="margin:0">
    <button class="btn" id="scanGo" style="flex:0 0 auto">Look up</button></div>`);
  const go = v => { closeSheet();
    if (onCode) { onCode(v); return; }
    tab = 'products'; prodSearch = v; render();
    setTimeout(() => searchProducts(v), 50); };
  $('#scanGo').onclick = () => { const v = $('#scanManual').value.trim(); if (v) go(v); };
  if (!('BarcodeDetector' in window) || !navigator.mediaDevices?.getUserMedia) {
    $('#scanMsg').textContent = 'Camera barcode scanning is not supported in this browser (needs Chrome/Android or a recent Safari over HTTPS). Type the barcode instead.';
    return;
  }
  try {
    scanStream = await rearCameraStream();
    const video = $('#scanVideo'); video.srcObject = scanStream;
    await video.play().catch(() => {});
    setTimeout(() => { if (video && !video.videoWidth && $('#scanMsg'))
      $('#scanMsg').textContent = 'Camera is not showing a picture. Tap Allow if asked, close other camera apps, then Close and try again.'; }, 3500);
    const detector = new BarcodeDetector();
    scanTimer = setInterval(async () => {
      try {
        const codes = await detector.detect(video);
        if (codes.length) { const v = codes[0].rawValue; stopScan(); toast('Scanned ' + v); go(v); }
      } catch {}
    }, 350);
  } catch (e) {
    $('#scanMsg').textContent = 'Camera unavailable (' + e.message + '). Allow camera permission and use HTTPS, or type the barcode.';
  }
}

async function rearCameraStream() {
  // Some phones hand back the selfie camera for a plain request — ask exact,
  // then pick a rear-labelled device, then fall back to any camera.
  try { return await navigator.mediaDevices.getUserMedia({ video: { facingMode: { exact: 'environment' } }, audio: false }); } catch {}
  try {
    const devices = await navigator.mediaDevices.enumerateDevices();
    const rear = devices.find(d => d.kind === 'videoinput' && /back|rear|environment/i.test(d.label));
    if (rear) return await navigator.mediaDevices.getUserMedia({ video: { deviceId: { exact: rear.deviceId } }, audio: false });
  } catch {}
  return navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false });
}
async function openQrScanner() {
  sheet(`<div class="row"><h2 style="margin:0">Scan connect QR</h2><button class="btn ghost" data-close-sheet="1">Close</button></div>
  <video class="scan" id="scanVideo" playsinline muted autoplay></video>
  <p class="mut" id="scanMsg">In your store admin: Tools → zenX Store Manager → Generate token, then point the camera at the QR code…</p>`);
  if (!('BarcodeDetector' in window) || !navigator.mediaDevices?.getUserMedia) {
    $('#scanMsg').textContent = 'Camera scanning is not supported in this browser (needs Chrome/Android or a recent Safari over HTTPS). Paste the token instead.';
    return;
  }
  try {
    scanStream = await rearCameraStream();
    const video = $('#scanVideo'); video.srcObject = scanStream;
    await video.play().catch(() => {});
    setTimeout(() => { if (video && !video.videoWidth && $('#scanMsg'))
      $('#scanMsg').textContent = 'Camera is not showing a picture. Tap Allow if asked, close other camera apps, then Close and try again.'; }, 3500);
    const detector = new BarcodeDetector({ formats: ['qr_code'] });
    scanTimer = setInterval(async () => {
      try {
        const codes = await detector.detect(video);
        if (!codes.length) return;
        const raw = codes[0].rawValue || '';
        const m = raw.match(/^zenxsm:\/\/connect\?(.+)$/);
        if (!m) { $('#scanMsg').textContent = 'That QR is not a zenX connect code — try the one in admin.'; return; }
        const q = new URLSearchParams(m[1]);
        stopScan(); closeSheet();
        if (q.get('url')) $('#fUrl').value = q.get('url');
        if (q.get('token')) $('#fToken').value = q.get('token');
        if (!$('#fName').value) $('#fName').value = (q.get('url') || '').replace(/^https?:\/\//, '').replace(/\/$/, '');
        toast('QR scanned — tap Connect & pull');
      } catch {}
    }, 350);
  } catch (e) {
    $('#scanMsg').textContent = 'Camera unavailable (' + e.message + '). Allow camera permission and use HTTPS, or paste the token.';
  }
}

/* ---------------- Render / events ---------------- */
function bindOrderButtons(root) {
  root.querySelectorAll('[data-order]').forEach(b => b.onclick = () => openOrder(Number(b.dataset.order)));
}
function bindProductButtons(root) {
  root.querySelectorAll('[data-product]').forEach(b => b.onclick = () => {
    try { openProduct(JSON.parse(b.dataset.product)); } catch {} });
}
function render() {
  document.querySelectorAll('#tabbar .tab').forEach(t =>
    t.classList.toggle('active', t.dataset.tab === tab));
  $('#storeName').textContent = demo ? 'Demo Store' : (data?.store || active()?.name || 'Store Manager');
  const v = $('#view');
  if (tab === 'stores') v.innerHTML = viewStores();
  else if (!demo && !active()) { v.innerHTML = viewConnect(); }
  else if (!data) { v.innerHTML = '<p class="empty">Loading…</p>'; }
  else if (tab === 'dashboard') v.innerHTML = viewDashboard();
  else if (tab === 'orders') v.innerHTML = viewOrders();
  else if (tab === 'customers') v.innerHTML = viewCustomers();
  else if (tab === 'products') v.innerHTML = viewProducts();
  else if (tab === 'inventory') v.innerHTML = viewInventory();
  else if (tab === 'stores') v.innerHTML = viewStores();
  // bind
  bindOrderButtons(v); bindProductButtons(v); bindSwipe(v, swipeDelete);
  v.querySelectorAll('[data-customer]').forEach(b => b.onclick = () => openCustomer(Number(b.dataset.customer)));
  v.querySelectorAll('[data-filter]').forEach(b => b.onclick = () => { orderFilter = b.dataset.filter; render(); });
  v.querySelectorAll('[data-goto]').forEach(b => b.onclick = () => { tab = b.dataset.goto; render(); });
  const idb = $('#imgDiagBtn'); if (idb) idb.onclick = () => runImgDiagMobile(!!imgDiagMobile && !imgDiagMobile.error);
  const os = $('#orderSearch'); if (os) os.oninput = () => { orderSearch = os.value;
    clearTimeout(os._t); os._t = setTimeout(() => { const p = os.selectionStart; render();
      const n = $('#orderSearch'); n.focus(); n.setSelectionRange(p, p); }, 250); };
  const cs = $('#custSearch'); if (cs) cs.oninput = () => { custSearch = cs.value;
    clearTimeout(cs._t); cs._t = setTimeout(() => { const p = cs.selectionStart; render();
      const n = $('#custSearch'); n.focus(); n.setSelectionRange(p, p); }, 250); };
  const ps = $('#prodSearch'); if (ps) ps.oninput = () => { prodSearch = ps.value;
    clearTimeout(prodTimer); prodTimer = setTimeout(() => searchProducts(ps.value), 350); };
  const cob = $('#createOrderBtn'); if (cob) cob.onclick = openCreateOrder;
  const sb = $('#scanBtn'); if (sb) sb.onclick = () => openScanner();
  const apb = $('#addProductBtn'); if (apb) apb.onclick = mobileAddProduct;
  const isb = $('#invScanBtn'); if (isb) isb.onclick = openInventoryScanner;
  const ig = $('#invGo'); if (ig) ig.onclick = () => inventoryLookup($('#invManual').value);
  const im = $('#invManual'); if (im) im.onkeydown = e => { if (e.key === 'Enter') inventoryLookup(im.value); };
  const ic = $('#invClear'); if (ic) ic.onclick = () => {
    if (!confirm('Clear the counted-this-session list? Saved quantities stay saved.')) return;
    invSession = []; save('zenxMobileInvSession', invSession); render(); };
  const cb = $('#connectBtn'); if (cb) cb.onclick = connectStore;
  const qb = $('#scanQrBtn'); if (qb) qb.onclick = openQrScanner;
  const db = $('#demoBtn'); if (db) db.onclick = toggleDemo;
  const db2 = $('#demoBtn2'); if (db2) db2.onclick = toggleDemo;
  const sim = $('#simOrderBtn'); if (sim) sim.onclick = () => simulateDemoOrder();
  const ast = $('#alertSoundToggle'); if (ast) ast.onchange = () => {
    alertSettings.sound = ast.checked; saveAlertSettings();
    if (ast.checked) { unlockAudio(); playChime(); }
    toast('New-order sound ' + (ast.checked ? 'on' : 'off')); };
  const tsb = $('#testSoundBtn'); if (tsb) tsb.onclick = () => {
    if (!alertSettings.sound) { toast('Sound is off — turn it on above first'); return; }
    unlockAudio();
    toast(playChime() ? '🔔 That is the new-order chime' : 'Sound not available in this browser'); };
  const nb = $('#notifyBtn'), ns = $('#notifyStatus'), tpb = $('#testPushBtn');
  const paintPush = () => {
    if (!ns) return;
    ns.textContent = !pushState.supported
      ? 'Push is not supported in this browser — install the app to the Home screen, open it from there, then enable push. The in-app chime still works while open.'
      : Notification.permission === 'denied'
      ? 'Notifications are blocked — allow them for this app in phone Settings, then tap Enable push notifications.'
      : pushState.subscribed
      ? '✅ Push notifications are ON for this phone' + (active() && !demo ? ' (' + active().name + ')' : '') + ' — new orders will sound even with the phone locked. Tap Send test push, then lock the phone to check the tone.'
      : 'Push notifications are off — tap Enable push notifications so new orders sound with the phone locked.';
    if (nb) nb.textContent = pushState.subscribed ? 'Turn push off' : 'Enable push notifications';
  };
  paintPush();
  refreshPushState().then(paintPush);
  if (nb) nb.onclick = async () => {
    nb.disabled = true;
    try {
      if (pushState.subscribed) { await disablePush(); toast('Push notifications off'); }
      else { await enablePush(); toast('✅ Push on — sending a test push'); await testPush(); }
    } catch (e) { toast(e.message || 'Could not enable push'); }
    nb.disabled = false; paintPush();
  };
  if (tpb) tpb.onclick = async () => {
    tpb.disabled = true;
    try { await testPush(); toast('Test push sent — lock the phone and listen'); }
    catch (e) { toast(e.message || 'Test push failed'); }
    tpb.disabled = false;
  };
  v.querySelectorAll('[data-switch]').forEach(b => b.onclick = () => {
    activeId = b.dataset.switch; localStorage.setItem(LS.active, activeId);
    demo = false; data = null; tab = 'dashboard'; render(); refresh(); });
  v.querySelectorAll('[data-remove]').forEach(b => b.onclick = () =>
    swipeDelete('store', b.dataset.remove, ''));
}
function connectStatus(msg, kind) {
  const el = $('#connectStatus'); if (!el) return;
  if (!msg) { el.className = 'hidden'; el.textContent = ''; return; }
  el.className = ''; el.textContent = msg;
  el.style.background = kind === 'error' ? '#fbe3e1' : kind === 'ok' ? '#dff2e6' : '#e3edf8';
  el.style.color = kind === 'error' ? '#b3261e' : kind === 'ok' ? '#177245' : '#0b2a4a';
  el.scrollIntoView({ block: 'nearest' });
}
async function connectStore() {
  const btn = $('#connectBtn');
  const name = $('#fName').value.trim() || 'My Store';
  let url = $('#fUrl').value.trim();
  const token = $('#fToken').value.trim();
  if (!url) { connectStatus('Enter the store URL, like https://yourstore.com', 'error'); $('#fUrl').focus(); return; }
  if (!token) { connectStatus('Enter the access token from admin → Tools → zenX Store Manager.', 'error'); $('#fToken').focus(); return; }
  if (!/^https?:\/\//i.test(url)) url = 'https://' + url;
  if (!/^https:\/\//i.test(url) && !/localhost|127\.0\.0\.1/.test(url)) {
    connectStatus('Use an https:// store URL so the token stays private.', 'error'); return; }
  url = url.replace(/\/?$/, '/');
  const profile = { id: 's' + Date.now(), name, url, token };
  btn.disabled = true; btn.textContent = '⏳ Connecting…';
  connectStatus('Connecting to ' + url + ' …');
  try {
    const ping = await api('ping', { profile });
    profiles = profiles.filter(p => p.url !== url);
    profiles.push(profile); save(LS.profiles, profiles);
    activeId = profile.id; localStorage.setItem(LS.active, activeId);
    demo = false; data = null;
    connectStatus('Connected to ' + (ping.store || name) + ' — pulling orders…', 'ok');
    tab = 'dashboard'; render();
    await refresh();
    if (data) toast('Connected to ' + data.store);
  } catch (e) {
    const hint = /401|unauthor|invalid token/i.test(e.message)
      ? ' Check the token — copy it again from admin → Tools → zenX Store Manager (regenerating it invalidates the old one).'
      : /failed to fetch|network|load failed/i.test(e.message)
      ? ' Check the URL and your connection, and that the Store Manager plugin is installed on that store.'
      : '';
    connectStatus('Could not connect: ' + e.message + hint + ' Fix it above and tap Connect again — nothing was saved.', 'error');
    toast('Connect failed — see message in the form');
  } finally {
    const b = $('#connectBtn');
    if (b) { b.disabled = false; b.textContent = 'Connect & pull'; }
  }
}
function toggleDemo() {
  demo = !demo; data = null;
  if (demo) { tab = 'dashboard'; refresh(); }
  else { banner(''); if (active()) refresh(); else render(); }
}
document.querySelectorAll('#tabbar .tab').forEach(t => t.onclick = () => { tab = t.dataset.tab; render(); });
$('#refreshBtn').onclick = refresh;
window.addEventListener('online', () => { if (active() && !demo) refresh(); });
window.addEventListener('offline', () => loadCache() || banner('You are offline.'));
setInterval(pollOrders, 60000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) pollOrders(); });
const appVersionEl = $('#appVersion'); if (appVersionEl) appVersionEl.textContent = APP_VERSION;
if ('serviceWorker' in navigator) {
  const hadController = !!navigator.serviceWorker.controller;
  let swReloaded = false;
  navigator.serviceWorker.addEventListener('controllerchange', () => {
    if (hadController && !swReloaded) { swReloaded = true; location.reload(); }
  });
  navigator.serviceWorker.register('sw.js', { updateViaCache: 'none' })
    .then(reg => { reg.update().catch(() => {});
      document.addEventListener('visibilitychange', () => { if (!document.hidden) reg.update().catch(() => {}); });
    }).catch(() => {});
}
syncPushIfEnabled();
const deepOrder = Number(new URLSearchParams(location.search).get('order') || 0);
if (active() && !demo) { loadCache(); render(); refresh().then(() => {
  if (deepOrder > 0) { tab = 'orders'; render(); openOrder(deepOrder); }
}); } else render();
