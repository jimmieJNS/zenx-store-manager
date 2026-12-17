/* zenX Store Manager Mobile — PWA companion.
   Talks to the zenX Store Manager plugin API (token auth) on each store.
   Free and fully unlocked, like the desktop app. No popup, no trial. */
'use strict';
const $ = s => document.querySelector(s);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c =>
  ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const money = (n, cur) => (cur && cur !== 'USD' ? cur + ' ' : '$') +
  Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const num = n => Number(n || 0).toLocaleString();
const LS = { profiles: 'zenxMobileProfiles', active: 'zenxMobileActive', cache: 'zenxMobileCache',
  alerts: 'zenxMobileAlerts', lastOrder: 'zenxMobileLastOrderId' };

let profiles = load(LS.profiles, []);          // [{id,name,url,token}]
let activeId = localStorage.getItem(LS.active) || '';
let demo = false;
let tab = 'dashboard';
let data = null;                                // {reports,orders,statuses,customers,products,store,fetchedAt}
let orderFilter = 'all', orderSearch = '', custSearch = '', prodSearch = '';
let scanStream = null, scanTimer = null;

function load(k, dflt) { try { return JSON.parse(localStorage.getItem(k)) ?? dflt; } catch { return dflt; } }
function save(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch {} }
const active = () => profiles.find(p => p.id === activeId) || null;
function toast(msg) { const t = $('#toast'); t.textContent = msg; t.classList.remove('hidden');
  clearTimeout(t._h); t._h = setTimeout(() => t.classList.add('hidden'), 3200); }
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
window.ZENX_MOBILE_ALERTS = { checkNewOrders, playChime, pollOrders, simulateDemoOrder,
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
  const [reports, orders, customers] = await Promise.all([
    api('reports'), api('orders', { query: { limit: 500 } }),
    api('customers', { query: { limit: 500 } })]);
  data = { store: ping.store || active().name, reports,
    orders: orders.items || [], statuses: orders.statuses || [],
    customers: customers.items || [], products: null, fetchedAt: Date.now() };
  save(LS.cache, { profileId: activeId, data });
  banner('');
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
  <p class="mut small">Pulled ${new Date(data.fetchedAt).toLocaleString()}${demo ? ' · demo' : ''}</p>`;
}
function viewOrders() {
  const chips = ['all', ...data.statuses.map(s => String(s.id))];
  const nameOf = id => id === 'all' ? 'All' : (data.statuses.find(s => String(s.id) === id)?.name || id);
  let list = data.orders.filter(o =>
    (orderFilter === 'all' || String(o.status_id) === orderFilter) &&
    (!orderSearch || (o.id + ' ' + o.customer + ' ' + o.email).toLowerCase().includes(orderSearch.toLowerCase())));
  return `<h2>Orders</h2>
  <input id="orderSearch" type="search" placeholder="Search order #, customer, email" value="${esc(orderSearch)}">
  <div class="chips">${chips.map(c => `<button class="chip ${orderFilter === c ? 'on' : ''}" data-filter="${c}">${esc(nameOf(c))}</button>`).join('')}</div>
  <ul class="list">${list.map(o => `<li><button class="link" data-order="${o.id}">
    <span class="row"><strong>#${o.id} · ${esc(o.customer)}</strong><strong>${money(o.total, o.currency)}</strong></span>
    <span class="row"><small class="mut">${esc(String(o.date).slice(0, 16))} · ${esc(o.payment_method)}</small>${statusPill(o.status)}</span>
  </button></li>`).join('') || '<li class="empty">No orders match.</li>'}</ul>`;
}
function viewCustomers() {
  let list = data.customers.filter(c => !custSearch ||
    (c.firstname + ' ' + c.lastname + ' ' + c.email + ' ' + c.telephone).toLowerCase().includes(custSearch.toLowerCase()));
  return `<h2>Customers</h2>
  <input id="custSearch" type="search" placeholder="Search name, email, phone" value="${esc(custSearch)}">
  <ul class="list">${list.map(c => `<li><button class="link" data-customer="${c.id}">
    <span class="row"><strong>${esc(c.firstname + ' ' + c.lastname)}</strong><small class="mut">#${c.id}</small></span>
    <small class="mut">${esc(c.email)}${c.telephone ? ' · ' + esc(c.telephone) : ''}</small>
  </button></li>`).join('') || '<li class="empty">No customers match.</li>'}</ul>`;
}
function viewProducts() {
  return `<h2>Products</h2>
  <div class="row" style="align-items:stretch;gap:8px">
    <input id="prodSearch" type="search" placeholder="Search ID, model/SKU, name, barcode" value="${esc(prodSearch)}" style="margin:0">
    <button class="btn amber" id="scanBtn" style="flex:0 0 auto">📷 Scan</button>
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
function viewStores() {
  return `<h2>Stores</h2>
  ${demo ? '<div class="card"><strong>Demo mode</strong><p class="mut">Sample data only. Connect a store below to manage it for real.</p><button class="btn ghost" id="simOrderBtn">🔔 Simulate a new order (test alert)</button></div>' : ''}
  <div class="card"><h3 style="margin-top:0">🔔 New-order alerts</h3>
    <label style="display:flex;gap:8px;align-items:center;font-weight:400">
      <input type="checkbox" id="alertSoundToggle" style="width:auto;margin:0" ${alertSettings.sound ? 'checked' : ''}>
      Play a sound when a new order comes in</label>
    <span class="row" style="margin-top:10px">
      <button class="btn ghost" id="testSoundBtn">▶ Test sound</button>
      <button class="btn ghost" id="notifyBtn">Enable notifications</button></span>
    <p class="mut small" id="notifyStatus"></p>
    <p class="mut small">While the app is open and connected it checks for new orders every 60 seconds. A new order chimes, vibrates, and shows a banner you can tap to open it. Tap <strong>Test sound</strong> once so the phone allows the app to make sound. Existing orders never alert — only orders that arrive after you connect.</p>
  </div>
  <ul class="list">${profiles.map(p => `<li>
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
       <button class="btn" id="emailCustomerBtn">✉️ Email Customer</button></p>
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
        await api('order_update', { body: { id, status_id: sid,
          comments: $('#statusComment').value.trim(), notify } });
        if (notify) {
          const email = d.addresses?.customer?.email;
          if (email) await api('order_email', { body: { id, to: email,
            subject: `Order #${id} update: ${sname}`,
            body: `Hi ${d.addresses.customer.name || ''},\n\nYour order #${id} is now: ${sname}.` +
              ($('#statusComment').value.trim() ? `\n\n${$('#statusComment').value.trim()}` : '') +
              `\n\nThank you for shopping with ${data.store}.` } });
        }
        toast('Order #' + id + ' → ' + sname);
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
  $('#emailCustomerBtn2').onclick = () => openEmailCompose({
    to: c.email, name: c.firstname + ' ' + c.lastname,
    orderId: mine[0]?.id || 0, statusName: mine[0]?.status || '' });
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
  <h3>Adjust stock</h3>
  <div class="row" style="align-items:stretch;gap:8px">
    <input id="qtyInput" type="number" inputmode="numeric" value="${p.quantity}" style="margin:0">
    <button class="btn" id="qtySave" style="flex:0 0 auto">Save qty</button>
  </div>
  <p class="mut small">Sets the exact stock quantity (price is never changed from mobile). Confirm before saving.</p>`);
  $('#qtySave').onclick = async () => {
    const q = parseInt($('#qtyInput').value, 10);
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
async function openScanner() {
  sheet(`<div class="row"><h2 style="margin:0">Scan barcode</h2><button class="btn ghost" data-close-sheet="1">Close</button></div>
  <video class="scan" id="scanVideo" playsinline muted autoplay></video>
  <p class="mut" id="scanMsg">Point the camera at a barcode…</p>
  <label>Or type it</label>
  <div class="row" style="align-items:stretch;gap:8px">
    <input id="scanManual" placeholder="Barcode / model / ID" style="margin:0">
    <button class="btn" id="scanGo" style="flex:0 0 auto">Look up</button></div>`);
  const go = v => { closeSheet(); tab = 'products'; prodSearch = v; render();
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
  else if (tab === 'stores') v.innerHTML = viewStores();
  // bind
  bindOrderButtons(v); bindProductButtons(v);
  v.querySelectorAll('[data-customer]').forEach(b => b.onclick = () => openCustomer(Number(b.dataset.customer)));
  v.querySelectorAll('[data-filter]').forEach(b => b.onclick = () => { orderFilter = b.dataset.filter; render(); });
  v.querySelectorAll('[data-goto]').forEach(b => b.onclick = () => { tab = b.dataset.goto; render(); });
  const os = $('#orderSearch'); if (os) os.oninput = () => { orderSearch = os.value;
    clearTimeout(os._t); os._t = setTimeout(() => { const p = os.selectionStart; render();
      const n = $('#orderSearch'); n.focus(); n.setSelectionRange(p, p); }, 250); };
  const cs = $('#custSearch'); if (cs) cs.oninput = () => { custSearch = cs.value;
    clearTimeout(cs._t); cs._t = setTimeout(() => { const p = cs.selectionStart; render();
      const n = $('#custSearch'); n.focus(); n.setSelectionRange(p, p); }, 250); };
  const ps = $('#prodSearch'); if (ps) ps.oninput = () => { prodSearch = ps.value;
    clearTimeout(prodTimer); prodTimer = setTimeout(() => searchProducts(ps.value), 350); };
  const sb = $('#scanBtn'); if (sb) sb.onclick = openScanner;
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
  const nb = $('#notifyBtn'), ns = $('#notifyStatus');
  if (ns) ns.textContent = !('Notification' in window) ? 'Browser notifications are not supported here — the in-app banner and chime still work.'
    : Notification.permission === 'granted' ? 'Browser notifications are on.'
    : Notification.permission === 'denied' ? 'Browser notifications are blocked in the browser settings — the in-app banner and chime still work.'
    : 'Browser notifications are off (optional — the in-app banner and chime work without them).';
  if (nb) nb.onclick = async () => {
    if (!('Notification' in window)) { toast('Notifications not supported in this browser'); return; }
    try {
      const perm = await Notification.requestPermission();
      toast(perm === 'granted' ? 'Notifications on' : 'Notifications ' + perm);
    } catch { toast('Could not ask for notification permission'); }
    render(); };
  v.querySelectorAll('[data-switch]').forEach(b => b.onclick = () => {
    activeId = b.dataset.switch; localStorage.setItem(LS.active, activeId);
    demo = false; data = null; tab = 'dashboard'; render(); refresh(); });
  v.querySelectorAll('[data-remove]').forEach(b => b.onclick = () => {
    const p = profiles.find(x => x.id === b.dataset.remove);
    if (!confirm('Remove saved store “' + (p?.name || '') + '” and its token from this phone?')) return;
    profiles = profiles.filter(x => x.id !== b.dataset.remove); save(LS.profiles, profiles);
    if (activeId === b.dataset.remove) { activeId = profiles[0]?.id || ''; localStorage.setItem(LS.active, activeId); data = null; }
    render(); if (active() && !demo) refresh(); });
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
if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js').catch(() => {});
if (active() && !demo) { loadCache(); render(); refresh(); } else render();
