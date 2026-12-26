// zenX Store Manager v3.2.0 — eMagicOne-style whole-store desktop manager for Zen Cart.
// Ribbon tabs exactly: Favorites | Store | Reports | Tools | Addons | Settings | Links
// (views32.js). Category tree + product inspector (all database fields).
// Fully unlocked Pro for everyone — no Free edition, no trial, no popup (license.js,
// verified in the main process). Nothing reaches the store until a Push button
// is pressed. Demo data covers every view (and respects the edition); pulled
// data + pending edits persist locally for offline work.
const $ = s => document.querySelector(s);
// Electron does not support window.prompt(); route it to our modal dialog.
window.prompt = (message, value) => window.zenx.promptSync(message, value);
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const status = m => $('#status').textContent = m;
const money = v => '$' + Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const state = {
  products: [], categories: [], manufacturers: [], options: [], option_values: [],
  attributes: [], media: [], coupons: [], specials: [], featured: [],
  orders: [], orderStatuses: [], customers: [],
  configuration: [], configGroups: [],
  modules: { shipping: { installed: [], items: [] }, payment: { installed: [], items: [] }, order_total: { installed: [], items: [] } },
  zones: [], zoneDetail: [], reports: null,
  books: null,                 // zenX Books payload (action=books) or null
  melio: null,                 // zenX Melio Payouts payload (action=melio)
  security: null,              // ping security block (token expiry, step-up enrolled)
  checkComposer: null,         // zenX Check Composer payload (action=check_composer)
  meta: { product_types: [], salemakers: [], languages: [], currencies: [], tax_classes: [],
    tax_rates: [], geo_zones: [], countries: [], order_statuses: [] },
  emailTemplates: [], adminUsers: [], adminProfiles: [], adminProfilePages: null,
  diagnostics: null, compatibility: null, logs: null, backups: [], autobackup: null,
  rawTables: [], rawTableData: null, ftpQueue: [], shippingLabels: null,
  plugins: [], pluginSummary: null, pluginFeatures: null,
  license: { edition: 'free', name: '', expires: null },
  selectedProductId: null,
  changed: new Map(),          // products pending (v1 behaviour)
  pending: {},                 // dataset -> Map(id -> row) for every other tab
  demo: false, filtered: [], storeName: ''
};
const DATASETS = ['categories','manufacturers','options','option_values','attributes','media',
  'coupons','specials','featured','orders','customers','configuration'];
function pendingMap(key) { return state.pending[key] || (state.pending[key] = new Map()); }
function totalPending() {
  let n = state.changed.size;
  for (const k of Object.keys(state.pending)) n += state.pending[k].size;
  return n;
}
// Barcode arrives as `barcode` from plugin v3.4+; older caches/pulls may
// carry products_barcode/upc/ean or no field at all. Normalize in one place
// so the grid never shows a bare placeholder for a product that has one.
function normalizeBarcodes(rows) {
  for (const r of rows || [])
    r.barcode = String(r.barcode ?? r.products_barcode ?? r.upc ?? r.products_upc ?? r.ean ?? r.products_ean ?? '');
  return rows;
}
function cacheLacksBarcodes() {
  return state.products.length > 0 && !state.demo &&
    state.products.every(r => r.barcode === undefined && r.products_barcode === undefined);
}

// ---------- offline cache ----------
function cachePayload(includeBig) {
  const p = { demo: state.demo, storeName: state.storeName,
    categories: state.categories, manufacturers: state.manufacturers,
    options: state.options, option_values: state.option_values,
    coupons: state.coupons, specials: state.specials, featured: state.featured,
    orders: state.orders, orderStatuses: state.orderStatuses, customers: state.customers,
    configuration: state.configuration, configGroups: state.configGroups,
    modules: state.modules, zones: state.zones, zoneDetail: state.zoneDetail,
    reports: state.reports, books: state.books, melio: state.melio,
    checkComposer: state.checkComposer, meta: state.meta,
    emailTemplates: state.emailTemplates, adminUsers: state.adminUsers,
    adminProfiles: state.adminProfiles, adminProfilePages: state.adminProfilePages,
    diagnostics: state.diagnostics, compatibility: state.compatibility, logs: state.logs,
    backups: state.backups, autobackup: state.autobackup, rawTables: state.rawTables,
    rawTableData: state.rawTableData, ftpQueue: state.ftpQueue, shippingLabels: state.shippingLabels,
    plugins: state.plugins, pluginSummary: state.pluginSummary, pluginFeatures: state.pluginFeatures,
    changed: [...state.changed],
    pending: Object.fromEntries(Object.entries(state.pending).map(([k, m]) => [k, [...m]])) };
  if (includeBig) { p.products = state.products; p.attributes = state.attributes; p.media = state.media; }
  else { p.products = []; p.attributes = []; p.media = []; }
  return JSON.stringify(p);
}
function saveCache() {
  try { localStorage.setItem('zenx-cache-v2', cachePayload(true)); return; } catch {}
  // Quota: a 60k catalog is big — keep every other dataset + all pending edits.
  try { localStorage.setItem('zenx-cache-v2', cachePayload(false)); } catch {}
}
function relinkPending() {
  // Pending rows were serialized as copies; merge them back onto live rows.
  for (const [id, copy] of state.changed) {
    const row = state.products.find(p => String(p.id) === String(id));
    if (row) { Object.assign(row, copy); state.changed.set(id, row); }
  }
  for (const key of Object.keys(state.pending)) {
    const rows = datasetRows(key);
    for (const [id, copy] of state.pending[key]) {
      const row = rows.find(r => String(r.id) === String(id));
      if (row) { Object.assign(row, copy); state.pending[key].set(id, row); }
    }
  }
}
function datasetRows(key) {
  if (key === 'configuration') {
    // Configuration rows live in the main list AND in module sections.
    return [...state.configuration,
      ...state.modules.shipping.items, ...state.modules.payment.items, ...state.modules.order_total.items];
  }
  if (state.meta && Array.isArray(state.meta[key])) return state.meta[key];
  return state[key] || [];
}
function loadCache() {
  try {
    const c = JSON.parse(localStorage.getItem('zenx-cache-v2') || localStorage.getItem('zenx-cache') || 'null');
    if (!c) return;
    for (const k of ['products','categories','manufacturers','options','option_values','attributes','media',
      'coupons','specials','featured','orders','orderStatuses','customers','configuration','configGroups',
      'modules','zones','zoneDetail','reports','books','melio','checkComposer','plugins','pluginSummary','pluginFeatures','demo','storeName',
      'meta','emailTemplates','adminUsers','adminProfiles','adminProfilePages','diagnostics','compatibility',
      'logs','backups','autobackup','rawTables','rawTableData','ftpQueue','shippingLabels'])
      if (c[k] !== undefined) state[k] = c[k];
    state.changed = new Map(c.changed || []);
    state.pending = Object.fromEntries(Object.entries(c.pending || {}).map(([k, arr]) => [k, new Map(arr)]));
    state._staleBarcodeCache = cacheLacksBarcodes();
    normalizeBarcodes(state.products);
    state.orderStatuses = normalizeOrderStatuses(state.orderStatuses);
    if (state.meta) state.meta.order_statuses = normalizeOrderStatuses(state.meta.order_statuses);
    state.plugins = normalizePluginList(state.plugins);
    relinkPending();
  } catch {}
}

// ---------- API ----------
async function api(action, opts = {}) {
  return window.zenx.api({ storeUrl: $('#storeUrl').value.trim(), token: $('#token').value.trim(), allowInsecureCert: !!($('#allowInsecureCert') && $('#allowInsecureCert').checked), action, ...opts });
}
function thumbUrl(image) {
  if (!image) return '';
  if (/^https?:\/\//i.test(image) || image.startsWith('data:')) return image;
  const base = $('#storeUrl').value.trim().replace(/\/+$/, '');
  if (!base || state.demo) return '';
  return base + '/images/' + encodeURI(String(image).replace(/^\/+/, ''));
}
function thumbHtml(row) {
  const src = row._preview || thumbUrl(row.image);
  return src ? `<img class="thumb" src="${esc(src)}" alt="" loading="lazy" onerror="this.outerHTML='<div class=thumb-empty>no pic</div>'">`
             : '<div class="thumb-empty">no pic</div>';
}

// ---------- import / export (CSV / XML / Excel) ----------
const FORMAT_OPTS = '<option value="csv">CSV</option><option value="xml">XML</option><option value="xlsx">Excel .xlsx</option>';
async function exportRows(rows, cols, format, baseName, rootName) {
  if (!rows.length) return status('Nothing to export — connect or load demo first.');
  const cap = capFor('exportRows');
  let capNote = '';
  if (rows.length > cap) {
    capNote = ` Free edition exports the first ${cap} of ${rows.length.toLocaleString()} rows — Pro exports everything.`;
    rows = rows.slice(0, cap);
  }
  let opts;
  if (format === 'xml') opts = { defaultName: baseName + '.xml', content: ZenxFormats.toXml(rows, cols, rootName || baseName) };
  else if (format === 'xlsx') opts = { defaultName: baseName + '.xlsx', encoding: 'base64',
    content: ZenxFormats.bytesToBase64(ZenxFormats.toXlsx(rows, cols)) };
  else opts = { defaultName: baseName + '.csv', content: ZenxCsv.toCsv(rows, cols) };
  const path = await window.zenx.saveFile(opts);
  if (path) status(`Exported ${rows.length.toLocaleString()} row(s) to ${path}.${capNote}`);
}
async function importRows() {
  const f = await window.zenx.openFile();
  if (!f) return null;
  const ext = (f.name.split('.').pop() || '').toLowerCase();
  let rows;
  if (ext === 'xlsx') rows = await ZenxFormats.parseXlsx(ZenxFormats.base64ToBytes(f.contentBase64));
  else if (ext === 'xml') rows = ZenxFormats.parseXml(f.content);
  else rows = ZenxCsv.parseCsv(f.content);
  return { name: f.name, rows };
}
function coerce(col, value) {
  if (col.type === 'check') {
    const truthy = ['1','true','yes','y','on'].includes(String(value).trim().toLowerCase());
    return truthy ? (col.trueVal !== undefined ? col.trueVal : 1) : (col.falseVal !== undefined ? col.falseVal : 0);
  }
  if (col.type === 'number' || col.type === 'money') return value === '' ? '' : Number(value);
  return value;
}

// ---------- generic dataset grid ----------
// cfg: { key, title, rows(), cols[], dataset, pendingKey?, searchKeys?, cap?,
//        hint?, confirmText?, filter?(row), pickItem?(row), onEdit?(row,col),
//        extraToolbar?(el, grid), selectable? (default true), importable? (default true) }
// col: { k, label, type: text|number|money|date|check|select|img|readonly,
//        editable, options()|[], trueVal, falseVal, cls, disabledIf(row), maskIf(row) }
const grids = {};
function buildGrid(mount, cfg) {
  cfg.pendingKey = cfg.pendingKey || cfg.dataset;
  cfg.cap = cfg.cap || 500;
  cfg._search = '';
  const el = document.createElement('div');
  el.innerHTML = `
    <div class="toolbar">
      <input class="grow g-search" placeholder="Search ${esc(cfg.title.toLowerCase())}…">
      <span class="g-extra"></span>
      <select class="g-format" title="Export / import format">${FORMAT_OPTS}</select>
      <button class="g-export">Export</button>
      ${cfg.importable === false ? '' : '<button class="g-import">Import…</button>'}
      <button class="g-push primary" disabled>Push ${esc(cfg.title.toLowerCase())}</button>
      <span class="g-info muted"></span>
    </div>
    <div class="gridwrap ${cfg.short ? 'short' : ''}"><table>
      <thead><tr>${cfg.selectable === false ? '' : '<th><input type="checkbox" class="g-checkall"></th>'}${
        cfg.cols.map(c => `<th>${esc(c.label)}</th>`).join('') + (cfg.rowDelete ? '<th></th>' : '')}</tr></thead>
      <tbody></tbody></table></div>
    ${cfg.hint ? `<p class="hint">${cfg.hint}</p>` : ''}`;
  mount.appendChild(el);
  cfg.el = el;
  grids[cfg.key] = cfg;
  if (cfg.extraToolbar) cfg.extraToolbar(el.querySelector('.g-extra'), cfg);
  el.querySelector('.g-search').addEventListener('input', e => { cfg._search = e.target.value.trim().toLowerCase(); renderGrid(cfg); });
  el.querySelector('.g-export').onclick = () =>
    exportRows(cfg._filtered || [], cfg.cols.filter(c => c.type !== 'img').map(c => c.k),
      el.querySelector('.g-format').value, 'zenx-' + cfg.key.replace(/_/g, '-'), cfg.key);
  const imp = el.querySelector('.g-import');
  if (imp) imp.onclick = () => importIntoGrid(cfg).catch(e => status('Import failed: ' + e.message));
  el.querySelector('.g-push').onclick = () => pushDataset(cfg).catch(e => status('Push failed (changes kept locally): ' + e.message));
  const ca = el.querySelector('.g-checkall');
  if (ca) ca.onchange = () => el.querySelectorAll('tbody .sel').forEach(c => c.checked = ca.checked);
  return cfg;
}
function gridFiltered(cfg) {
  const rows = cfg.rows() || [];
  const keys = cfg.searchKeys || cfg.cols.map(c => c.k);
  return rows.filter(r =>
    (!cfg.filter || cfg.filter(r)) &&
    (!cfg._search || keys.map(k => r[k]).join(' ').toLowerCase().includes(cfg._search)));
}
function cellHtml(cfg, row, col) {
  const v = row[col.k];
  if (col.type === 'img') return `<td>${thumbHtml(row)}</td>`;
  if (!col.editable || col.type === 'readonly')
    return `<td class="${col.cls || ''}">${esc(v)}</td>`;
  const disabled = col.disabledIf && col.disabledIf(row);
  const shown = col.maskIf && col.maskIf(row) ? '••••••••' : v;
  if (col.type === 'check') {
    const on = String(v) === String(col.trueVal !== undefined ? col.trueVal : 1);
    return `<td><input type="checkbox" data-f="${col.k}" ${on ? 'checked' : ''} ${disabled ? 'disabled' : ''}></td>`;
  }
  if (col.type === 'select') {
    const opts = typeof col.options === 'function' ? col.options() : col.options;
    return `<td><select data-f="${col.k}" ${disabled ? 'disabled' : ''}>` +
      opts.map(o => `<option value="${esc(o.v)}" ${String(o.v) === String(v) ? 'selected' : ''}>${esc(o.label)}</option>`).join('') + '</select></td>';
  }
  const type = col.type === 'date' ? 'date' : (col.type === 'number' || col.type === 'money') ? 'number' : 'text';
  const step = col.type === 'money' ? ' step="0.01"' : col.type === 'number' ? ' step="any"' : '';
  const val = col.type === 'money' && v !== '' && v != null && !isNaN(v) ? Number(v).toFixed(2) : shown;
  return `<td class="${col.cls || ''}"><input data-f="${col.k}" type="${type}"${step} value="${esc(val)}" ${disabled ? 'disabled title="Sensitive setting — edit it in Zen Cart admin"' : ''}></td>`;
}
function renderGrid(cfg) {
  if (!cfg.el) return;
  const filtered = gridFiltered(cfg);
  cfg._filtered = filtered;
  const show = filtered.slice(0, cfg.cap);
  const pend = pendingMap(cfg.pendingKey);
  cfg.el.querySelector('.g-info').textContent =
    `${filtered.length.toLocaleString()} row(s)` + (filtered.length > cfg.cap ? ` — showing first ${cfg.cap}, refine search` : '');
  const push = cfg.el.querySelector('.g-push');
  push.disabled = !pend.size;
  push.textContent = `Push ${cfg.title.toLowerCase()}${pend.size ? ` (${pend.size})` : ''}`;
  cfg.el.querySelector('tbody').innerHTML = show.map(row =>
    `<tr data-id="${esc(row.id)}" class="${pend.has(String(row.id)) || pend.has(row.id) ? 'changed' : ''}">` +
    (cfg.selectable === false ? '' : '<td><input type="checkbox" class="sel"></td>') +
    cfg.cols.map(c => cellHtml(cfg, row, c)).join('') +
    (cfg.rowDelete ? `<td><button class="danger g-rowdel" title="Delete this ${esc(cfg.deleteLabel || 'row')}">🗑</button></td>` : '') +
    '</tr>').join('') ||
    `<tr><td colspan="${cfg.cols.length + 2}" class="muted">No rows — connect &amp; pull, or load Demo data.</td></tr>`;
  cfg.el.querySelectorAll('tbody [data-f]').forEach(inp => inp.addEventListener('change', () => {
    const tr = inp.closest('tr');
    const row = (cfg.rows() || []).find(r => String(r.id) === tr.dataset.id);
    if (!row) return;
    const col = cfg.cols.find(c => c.k === inp.dataset.f);
    row[col.k] = col.type === 'check'
      ? (inp.checked ? (col.trueVal !== undefined ? col.trueVal : 1) : (col.falseVal !== undefined ? col.falseVal : 0))
      : coerce(col, inp.value);
    if (cfg.onEdit) cfg.onEdit(row, col);
    tr.classList.add('changed');
    markPending(cfg, row);
  }));
  cfg.el.querySelectorAll('tbody .g-rowdel').forEach(b => b.onclick = () => {
    const row = (cfg.rows() || []).find(r => String(r.id) === b.closest('tr').dataset.id);
    if (row) deleteRow(cfg, row).catch(e => status('Delete failed: ' + e.message));
  });
  renderBadge();
}
function markPending(cfg, row) {
  pendingMap(cfg.pendingKey).set(String(row.id), row);
  // Keep every grid sharing this pending set (e.g. configuration + shipping) in sync.
  for (const g of Object.values(grids)) if (g.pendingKey === cfg.pendingKey && g !== cfg) renderGrid(g);
  const push = cfg.el && cfg.el.querySelector('.g-push');
  if (push) { const n = pendingMap(cfg.pendingKey).size; push.disabled = !n; push.textContent = `Push ${cfg.title.toLowerCase()} (${n})`; }
  renderBadge(); saveCache();
}
function selectedRows(cfg) {
  const rows = cfg.rows() || [];
  return [...cfg.el.querySelectorAll('tbody tr')]
    .filter(tr => { const c = tr.querySelector('.sel'); return c && c.checked; })
    .map(tr => rows.find(r => String(r.id) === tr.dataset.id)).filter(Boolean);
}
async function importIntoGrid(cfg) {
  const f = await importRows();
  if (!f) return;
  const rows = cfg.rows() || [];
  const editable = cfg.cols.filter(c => c.editable && c.type !== 'img');
  const cap = capFor('importRows');
  const importRowsList = f.rows.slice(0, cap);
  let matched = 0, changed = 0;
  for (const r of importRowsList) {
    const row = rows.find(x => r.id !== undefined && r.id !== '' && String(x.id) === String(r.id));
    if (!row) continue;
    matched++;
    let dirty = false;
    for (const col of editable) {
      if (r[col.k] === undefined || r[col.k] === '') continue;
      if (col.disabledIf && col.disabledIf(row)) continue;
      const v = coerce(col, r[col.k]);
      if (String(row[col.k]) !== String(v)) { row[col.k] = v; dirty = true; }
    }
    if (dirty) { changed++; pendingMap(cfg.pendingKey).set(String(row.id), row); }
  }
  renderGrid(cfg); renderBadge(); saveCache();
  status(`Import ${f.name}: ${f.rows.length} rows${f.rows.length > cap ? ` (free edition applies the first ${cap} — Pro imports everything)` : ''}, ${matched} matched by id, ${changed} changed locally. Review highlighted rows, then Push ${cfg.title.toLowerCase()}.`);
}
async function pushDataset(cfg) {
  const pend = pendingMap(cfg.pendingKey);
  const allRows = [...pend.values()];
  if (!allRows.length) return;
  if (state.demo) return status('Demo mode: connect a real store before pushing.');
  const cap = capFor(cfg.dataset === 'orders' ? 'ordersPush'
    : cfg.dataset === 'customers' ? 'customersPush' : 'datasetPush');
  const rows = allRows.slice(0, cap);
  const warn = cfg.confirmText ? `\n\n${cfg.confirmText}` : '';
  const capWarn = rows.length < allRows.length
    ? `\n\nFree edition pushes ${cap} at a time — the other ${allRows.length - rows.length} stay pending (Pro is unlimited).` : '';
  if (prefConfirmPush() && !confirm(`Push ${rows.length} changed ${cfg.title.toLowerCase()} row(s) to the store?${warn}${capWarn}`)) return;
  const editableKeys = cfg.cols.filter(c => c.editable).map(c => c.k);
  const items = rows.map(r => cfg.pickItem ? cfg.pickItem(r)
    : Object.fromEntries([['id', r.id], ...editableKeys.map(k => [k, r[k]])]));
  status(`Pushing ${cfg.title.toLowerCase()}…`);
  let done = 0; const errors = [];
  for (let i = 0; i < items.length; i += 200) {
    const r = await api('update', { method: 'POST', body: { dataset: cfg.dataset, items: items.slice(i, i + 200) } });
    done += r.updated || 0;
    if (r.errors) errors.push(...r.errors);
  }
  if (errors.length) throw new Error(errors.slice(0, 3).join('; '));
  rows.forEach(r => pend.delete(String(r.id)));
  for (const g of Object.values(grids)) if (g.pendingKey === cfg.pendingKey) renderGrid(g);
  renderBadge(); saveCache();
  status(`Pushed ${done} ${cfg.title.toLowerCase()} row(s) to the store.` +
    (pend.size ? ` ${pend.size} still pending (free-edition push limit) — push again or go Pro.` : ''));
}

// ---------- create / delete ----------
async function refreshDataset(name) {
  const simple = { categories: 'categories', manufacturers: 'manufacturers', options: 'options',
    option_values: 'option_values', coupons: 'coupons', specials: 'specials', featured: 'featured' };
  if (simple[name]) { state[name] = (await api(simple[name])).items; return; }
  if (name === 'customers') { state.customers = await pullPaged('customers', 'customers'); return; }
  if (name === 'orders') {
    state.orders = await pullPaged('orders', 'orders', page => {
      if (page.statuses) state.orderStatuses = normalizeOrderStatuses(page.statuses);
    });
    return;
  }
  if (['salemakers','currencies','languages','tax_rates','geo_zones'].includes(name)) {
    await refreshMeta(); return;
  }
  if (name === 'configuration') {
    const r = await api('configuration');
    state.configuration = r.items; if (r.groups) state.configGroups = r.groups; return;
  }
}
async function createItem(dataset, item, localRow, label) {
  if (state.demo) {
    const rows = state[dataset];
    localRow.id = rows.reduce((m, r) => Math.max(m, +r.id || 0), 0) + 1;
    rows.push(localRow);
    renderAll();
    status(`Demo: added ${label} locally (id ${localRow.id}). Connect a store to create it for real.`);
    return localRow.id;
  }
  const r = await api('create', { method: 'POST', body: { dataset, item } });
  await refreshDataset(dataset).catch(() => {});
  renderAll(); saveCache();
  status(`Created ${label} on the store${r.id ? ` (id ${r.id})` : ''}.`);
  return r.id;
}
function rowLabel(row) {
  return row.name || row.model || row.code
    || [row.option, row.value].filter(Boolean).join(': ')
    || ('#' + row.id);
}
async function deleteRow(cfg, row) {
  const label = cfg.deleteLabel || 'row';
  if (!confirm(`Delete ${label} “${rowLabel(row)}”${state.demo ? ' from demo data' : ' from the store'}? This cannot be undone.`)) return;
  if (!state.demo) {
    const r = await api('delete', { method: 'POST', body: { dataset: cfg.dataset, ids: [+row.id || row.id] } });
    if (r.errors && r.errors.length) throw new Error(r.errors.slice(0, 3).join('; '));
  }
  const rows = state[cfg.dataset];
  if (Array.isArray(rows)) {
    const i = rows.findIndex(r => String(r.id) === String(row.id));
    if (i >= 0) rows.splice(i, 1);
  }
  pendingMap(cfg.pendingKey).delete(String(row.id));
  renderGrid(cfg); renderBadge(); saveCache();
  status(`Deleted ${label} “${rowLabel(row)}”${state.demo ? ' (demo)' : ''}.`);
}
async function deleteSelected(cfg, dataset, label) {
  const rows = selectedRows(cfg);
  if (!rows.length) return status(`Tick at least one ${label} first.`);
  if (!confirm(`Delete ${rows.length} selected ${label}(s)${state.demo ? ' from demo data' : ' from the store'}? This cannot be undone.`)) return;
  const ids = rows.map(r => r.id);
  if (!state.demo) {
    const r = await api('delete', { method: 'POST', body: { dataset, ids } });
    if (r.errors && r.errors.length) return status('Delete failed: ' + r.errors.slice(0, 3).join('; '));
  }
  state[dataset] = state[dataset].filter(r => !ids.map(String).includes(String(r.id)));
  ids.forEach(id => pendingMap(cfg.pendingKey).delete(String(id)));
  renderAll(); saveCache();
  status(`Deleted ${ids.length} ${label}(s)${state.demo ? ' (demo)' : ''}.`);
}
function addButton(label, fn, cls) {
  const b = document.createElement('button');
  b.textContent = label; if (cls) b.className = cls;
  b.onclick = () => Promise.resolve(fn()).catch(e => status('Failed: ' + e.message));
  return b;
}

// ---------- tab construction ----------
const C = {
  id: { k: 'id', label: 'ID' },
  name: { k: 'name', label: 'Name', editable: true, cls: 'name' },
  status: { k: 'status', label: 'Active', type: 'check', editable: true },
  sort: { k: 'sort_order', label: 'Sort', type: 'number', editable: true },
  image: { k: 'image', label: 'Image path', editable: true, cls: 'wide' },
  img: { k: 'image', label: 'Image', type: 'img' }
};
const CONFIG_COLS = [
  { k: 'title', label: 'Setting', cls: 'wide' },
  { k: 'id', label: 'Key', cls: 'model' },
  { k: 'value', label: 'Value', editable: true, cls: 'wide',
    disabledIf: r => +r.sensitive === 1, maskIf: r => +r.sensitive === 1 },
  { k: 'group', label: 'Group' },
  { k: 'description', label: 'Description', cls: 'desc' }
];
const CONFIG_CONFIRM = 'These are live store settings. A wrong value can break checkout, shipping or email. Double-check before pushing.';
const configPick = r => ({ id: r.id, value: r.value });

function subTabs(mount, tabs) {
  const bar = document.createElement('div'); bar.className = 'subtabs';
  const panes = {};
  tabs.forEach(([key, label], i) => {
    const b = document.createElement('button');
    b.textContent = label; if (i === 0) b.classList.add('active');
    const pane = document.createElement('div');
    pane.hidden = i !== 0;
    b.onclick = () => {
      bar.querySelectorAll('button').forEach(x => x.classList.toggle('active', x === b));
      Object.values(panes).forEach(p => p.hidden = true);
      pane.hidden = false;
    };
    bar.appendChild(b); panes[key] = pane;
  });
  mount.appendChild(bar);
  tabs.forEach(([key]) => mount.appendChild(panes[key]));
  return panes;
}

function buildTabs() {
  // Categories — settings grid lives under "Edit categories" in the
  // Categories & Products view; the main area there is the selected
  // category's products (shared product panel, moved by switchTab).
  buildGrid($('#categoryGridHost'), {
    key: 'categories', title: 'Categories', dataset: 'categories', rows: () => state.categories,
    cols: [C.id, C.name, { k: 'path', label: 'Path' },
      { k: 'parent_id', label: 'Parent ID', type: 'number', editable: true }, C.status, C.sort, C.image],
    hint: 'Edit name, parent, active, sort order or image path, then Push categories. Renaming here renames it on the store.',
    extraToolbar: el => el.appendChild(addButton('＋ Add category', async () => {
      const name = prompt('New category name:'); if (!name) return;
      const parent = prompt('Parent category ID (0 = top level):', '0');
      await createItem('categories', { name, parent_id: parseInt(parent || 0, 10) },
        { name, path: name, parent_id: parseInt(parent || 0, 10), status: 1, sort_order: 0, image: '' }, 'category “' + name + '”');
    }))
  });
  // Manufacturers
  buildGrid($('#tab-manufacturers'), {
    key: 'manufacturers', rowDelete: true, deleteLabel: 'manufacturer', title: 'Manufacturers', dataset: 'manufacturers', rows: () => state.manufacturers,
    cols: [C.id, C.name, { k: 'product_count', label: 'Products' }, C.image, { k: 'url', label: 'URL', editable: true, cls: 'wide' }],
    hint: 'Manufacturers only. Edit names, logo image paths and URLs, then Push manufacturers. Products = how many pulled products carry this manufacturer.',
    extraToolbar: el => el.appendChild(addButton('＋ Add manufacturer', async () => {
      const name = prompt('New manufacturer name:'); if (!name) return;
      await createItem('manufacturers', { name }, { name, image: '', url: '' }, 'manufacturer “' + name + '”');
    }))
  });
  // Options / Values / Attributes
  const optPanes = subTabs($('#tab-options'), [['options', 'Options'], ['values', 'Option Values'], ['attributes', 'Attributes']]);
  const OPTION_TYPES = [[0, 'Dropdown'], [1, 'Text'], [2, 'Radio'], [3, 'Checkbox'], [4, 'File'], [5, 'Read-only']];
  buildGrid(optPanes.options, {
    key: 'options', rowDelete: true, deleteLabel: 'option', title: 'Options', dataset: 'options', rows: () => state.options,
    cols: [C.id, C.name, C.sort, { k: 'type_id', label: 'Type', type: 'select', editable: true,
      options: () => OPTION_TYPES.map(([v, label]) => ({ v, label })) }],
    hint: 'Option names (Color, Size…) and how shoppers pick: Dropdown, Text, Radio, Checkbox, File or Read-only. Change the type, then Push options.',
    extraToolbar: el => {
      el.appendChild(addButton('＋ Add option', async () => {
        const name = prompt('New option name (e.g. Color):'); if (!name) return;
        const t = prompt('Option type — 0 Dropdown, 1 Text, 2 Radio, 3 Checkbox, 4 File, 5 Read-only:', '0');
        if (t === null) return;
        const typeId = parseInt(t, 10);
        if (!(typeId >= 0 && typeId <= 5)) return status('Option type must be 0-5 — option not created.');
        await createItem('options', { name, type_id: typeId },
          { name, sort_order: 0, type_id: typeId, type: OPTION_TYPES[typeId][1] }, 'option “' + name + '”');
      }));
      el.appendChild(addButton('Delete selected', () => deleteSelected(grids.options, 'options', 'option'), 'danger'));
    }
  });
  buildGrid(optPanes.values, {
    key: 'option_values', rowDelete: true, deleteLabel: 'option value', title: 'Option values', dataset: 'option_values', rows: () => state.option_values,
    cols: [C.id, { k: 'option_id', label: 'Option', type: 'select', editable: true, cls: 'wide',
        options: () => [{ v: 0, label: '— not linked —' },
          ...state.options.map(o => ({ v: o.id, label: o.name }))] },
      { k: 'name', label: 'Value Name', editable: true, cls: 'name' }, C.sort],
    hint: 'The choices shoppers pick (Honey Pecan, 12x24…), each linked to its option. “— not linked —” values cannot be picked by any product — link them here, then Push option values. Search matches option name too.',
    searchKeys: ['id', 'option_name', 'name'],
    onEdit: (row, col) => {
      if (col.k === 'option_id') {
        const o = state.options.find(x => String(x.id) === String(row.option_id));
        row.option_name = o ? o.name : '';
        row.option_count = o ? 1 : 0;
      }
    },
    extraToolbar: el => {
      el.appendChild(addButton('＋ Add value', async () => {
        if (!state.options.length)
          return status('Add an option first (Options tab) — a value must belong to an option.');
        const list = state.options.map(o => `${o.id} = ${o.name}`).join('\n');
        const pick = prompt('Which option does this value belong to? Type its number:\n' + list,
          String(state.options[0].id));
        if (pick === null) return;
        const opt = state.options.find(o => String(o.id) === pick.trim());
        if (!opt) return status('No option with that number — value not created.');
        const name = prompt(`New ${opt.name} value (e.g. Honey Pecan):`); if (!name) return;
        await createItem('option_values', { name, option_id: +opt.id },
          { name, option_id: +opt.id, option_name: opt.name, option_count: 1, sort_order: 0 },
          'option value “' + name + '”');
      }));
      el.appendChild(addButton('Delete selected', () => deleteSelected(grids.option_values, 'option_values', 'option value'), 'danger'));
    }
  });
  buildGrid(optPanes.attributes, {
    key: 'attributes', rowDelete: true, deleteLabel: 'attribute', title: 'Attributes', dataset: 'attributes', rows: () => state.attributes,
    cols: [C.id, { k: 'products_id', label: 'Product ID' }, { k: 'model', label: 'Model' },
      { k: 'option', label: 'Option' }, { k: 'value', label: 'Value', cls: 'name' },
      { k: 'price', label: 'Price +/-', type: 'money', editable: true },
      { k: 'prefix', label: '+/-', editable: true },
      { k: 'weight', label: 'Weight +/-', type: 'number', editable: true },
      { k: 'weight_prefix', label: 'Wt +/-', editable: true }, C.sort],
    hint: 'Per-product option pricing. Edit price/weight adjustments and sort order, then Push attributes. Search by model to find a product’s attributes. Copy/Paste/Clear act on the whole product (all its attributes) and write to the store after confirmation — they are not Push edits.',
    extraToolbar: el => {
      const pickProduct = label => {
        const q = prompt(label + ' — product model or ID:');
        if (!q) return null;
        const hit = state.products.find(x => String(x.id) === q.trim() ||
          String(x.model).toLowerCase() === q.trim().toLowerCase());
        if (!hit) status('No pulled product with model/ID “' + q.trim() + '” — pull products first, or use the product inspector.');
        return hit || null;
      };
      el.appendChild(addButton('Copy attributes from product…', () => {
        const p = pickProduct('Copy attributes from'); if (p) copyAttributesFlow(p);
      }));
      el.appendChild(addButton('Paste attributes to product…', async () => {
        const p = pickProduct('Paste attributes to'); if (p) await pasteAttributesFlow([p]);
      }));
      el.appendChild(addButton('Clear all attributes for product…', async () => {
        const p = pickProduct('Clear all attributes for'); if (p) await clearAttributesFlow([p]);
      }, 'danger'));
    }
  });
  // Media
  const mediaResize = document.createElement('div');
  mediaResize.innerHTML = resizeControlsHtml('media');
  $('#tab-media').appendChild(mediaResize);
  buildGrid($('#tab-media'), {
    key: 'media', title: 'Media', dataset: 'media', rows: () => state.media,
    cols: [C.img, C.id, { k: 'model', label: 'Model' }, { k: 'name', label: 'Name', cls: 'name' },
      { k: 'manufacturer', label: 'Manufacturer' }, C.image, C.status],
    hint: 'Main product pictures. Edit an image path and Push media, upload a picture to the ticked product, or set one path on many ticked products at once. Additional (gallery) images live in the product inspector under Categories & Products.',
    extraToolbar: el => {
      el.appendChild(addButton('⬆ Upload image to ticked product…', async () => {
        const sel = selectedRows(grids.media);
        if (sel.length !== 1) return status('Tick exactly one product to upload its picture.');
        await uploadImageToProduct(sel[0], 'media');
      }));
      el.appendChild(addButton('Bulk set image path…', () => {
        const sel = selectedRows(grids.media);
        if (!sel.length) return status('Tick at least one product first.');
        const path = prompt(`Image path for ${sel.length} ticked product(s) (inside images/):`, sel[0].image || '');
        if (path === null) return;
        sel.forEach(r => { r.image = path; pendingMap('media').set(String(r.id), r); });
        renderGrid(grids.media); renderBadge(); saveCache();
        status(`Image path set on ${sel.length} product(s). Press Push media when ready.`);
      }));
    }
  });
  // Promotions: Coupons / Specials / Featured
  const promoPanes = { coupons: $('#tab-coupons'), specials: $('#tab-specials'),
    featured: $('#tab-featured') };
  const couponForm = document.createElement('div');
  couponForm.className = 'addform';
  couponForm.innerHTML = `<strong>Add coupon:</strong>
    <label>Code<input id="cp-code" placeholder="SAVE10"></label>
    <label>Name<input id="cp-name" placeholder="10% off"></label>
    <label>Amount<input id="cp-amount" type="number" step="0.01" placeholder="10"></label>
    <label>Type<select id="cp-type"><option value="P">% off (P)</option><option value="F">$ off (F)</option><option value="S">Free shipping (S)</option></select></label>
    <label>Minimum $<input id="cp-min" type="number" step="0.01" value="0"></label>
    <label>Starts<input id="cp-start" type="date"></label>
    <label>Expires<input id="cp-expire" type="date"></label>
    <label>Uses (0=∞)<input id="cp-uses" type="number" value="0"></label>
    <label>Per customer<input id="cp-peruser" type="number" value="1"></label>
    <label>Active<select id="cp-active"><option value="Y">Yes</option><option value="N">No</option></select></label>`;
  const cpBtn = addButton('＋ Create coupon', async () => {
    const item = { code: $('#cp-code').value.trim(), name: $('#cp-name').value.trim(),
      amount: $('#cp-amount').value || '0', type: $('#cp-type').value, minimum: $('#cp-min').value || '0',
      start_date: $('#cp-start').value, expire_date: $('#cp-expire').value,
      uses_per_coupon: parseInt($('#cp-uses').value || 0, 10),
      uses_per_user: parseInt($('#cp-peruser').value || 0, 10), active: $('#cp-active').value };
    if (!item.code) return status('Enter a coupon code first.');
    await createItem('coupons', item, { ...item, restrict_products: '', restrict_categories: '' }, 'coupon ' + item.code);
  }, 'primary');
  couponForm.appendChild(cpBtn);
  promoPanes.coupons.appendChild(couponForm);
  buildGrid(promoPanes.coupons, {
    key: 'coupons', rowDelete: true, deleteLabel: 'coupon', title: 'Coupons', dataset: 'coupons', rows: () => state.coupons,
    cols: [C.id, { k: 'code', label: 'Code', editable: true, cls: 'model' },
      { k: 'name', label: 'Name', editable: true, cls: 'name' },
      { k: 'amount', label: 'Amount', type: 'money', editable: true },
      { k: 'type', label: 'Type', type: 'select', editable: true,
        options: [{ v: 'P', label: '% off' }, { v: 'F', label: '$ off' }, { v: 'S', label: 'Free shipping' }] },
      { k: 'minimum', label: 'Minimum $', type: 'money', editable: true },
      { k: 'uses_per_coupon', label: 'Uses', type: 'number', editable: true },
      { k: 'uses_per_user', label: 'Per customer', type: 'number', editable: true },
      { k: 'start_date', label: 'Starts', type: 'date', editable: true },
      { k: 'expire_date', label: 'Expires', type: 'date', editable: true },
      { k: 'active', label: 'Active', type: 'check', editable: true, trueVal: 'Y', falseVal: 'N' },
      { k: 'restrict_categories', label: 'Restrict categories', editable: true },
      { k: 'restrict_products', label: 'Restrict products', editable: true }],
    hint: 'Type P = percent off, F = fixed $ off, S = free shipping. Restrict fields take comma-separated IDs (blank = everything).',
    extraToolbar: el => el.appendChild(addButton('Delete selected',
      () => deleteSelected(grids.coupons, 'coupons', 'coupon'), 'danger'))
  });
  buildGrid(promoPanes.specials, {
    key: 'specials', rowDelete: true, deleteLabel: 'special', title: 'Specials', dataset: 'specials', rows: () => state.specials,
    cols: [C.id, { k: 'products_id', label: 'Product ID' }, { k: 'model', label: 'Model' },
      { k: 'name', label: 'Name', cls: 'name' },
      { k: 'price', label: 'Special price $', type: 'money', editable: true },
      { k: 'expires_date', label: 'Expires', type: 'date', editable: true }, C.status],
    hint: 'Sale prices. Edit price/expiry/active and Push specials.',
    extraToolbar: el => {
      el.appendChild(addButton('＋ Add special by product ID', async () => {
        const pid = prompt('Product ID for the special:'); if (!pid) return;
        const price = prompt('Special price $:'); if (price === null) return;
        const p = state.products.find(x => String(x.id) === String(pid.trim()));
        await createItem('specials', { products_id: parseInt(pid, 10), price },
          { products_id: parseInt(pid, 10), model: p ? p.model : '', name: p ? p.name : '', price, expires_date: '', status: 1 },
          'special');
      }));
      el.appendChild(addButton('Delete selected', () => deleteSelected(grids.specials, 'specials', 'special'), 'danger'));
    }
  });
  buildGrid(promoPanes.featured, {
    key: 'featured', rowDelete: true, deleteLabel: 'featured product', title: 'Featured', dataset: 'featured', rows: () => state.featured,
    cols: [C.id, { k: 'products_id', label: 'Product ID' }, { k: 'model', label: 'Model' },
      { k: 'name', label: 'Name', cls: 'name' },
      { k: 'expires_date', label: 'Expires', type: 'date', editable: true }, C.status],
    hint: 'Featured products shown on the home page.',
    extraToolbar: el => {
      el.appendChild(addButton('＋ Feature product by ID', async () => {
        const pid = prompt('Product ID to feature:'); if (!pid) return;
        const p = state.products.find(x => String(x.id) === String(pid.trim()));
        await createItem('featured', { products_id: parseInt(pid, 10) },
          { products_id: parseInt(pid, 10), model: p ? p.model : '', name: p ? p.name : '', expires_date: '', status: 1 },
          'featured product');
      }));
      el.appendChild(addButton('Delete selected', () => deleteSelected(grids.featured, 'featured', 'featured product'), 'danger'));
    }
  });
  // Orders
  buildGrid($('#tab-orders'), {
    key: 'orders', title: 'Orders', dataset: 'orders', rows: () => state.orders,
    cols: [C.id, { k: 'customer', label: 'Customer', cls: 'name' }, { k: 'email', label: 'Email' },
      { k: 'date', label: 'Date' },
      { k: 'status_id', label: 'Status', type: 'select', editable: true,
        options: () => state.orderStatuses.map(s => ({ v: s.id, label: s.name })) },
      { k: 'total', label: 'Total' }, { k: 'currency', label: 'Currency' },
      { k: 'payment_method', label: 'Payment', cls: 'wide' },
      { k: 'shipping_method', label: 'Shipping', cls: 'wide' }],
    hint: 'Change a status, type a comment for the ticked order, tick “Email customer” if they should get a status email, then Push orders. Without the email tick, no email is sent. All orders are pulled (paged).',
    onEdit: row => {
      const s = state.orderStatuses.find(x => String(x.id) === String(row.status_id));
      if (s) row.status = s.name;
      const comment = $('#orderComment');
      if (comment && comment.value.trim()) row._comment = comment.value.trim();
      const notify = $('#orderNotify');
      row._notify = !!(notify && notify.checked);
    },
    pickItem: r => ({ id: r.id, status_id: r.status_id, comment: r._comment || '',
      notify: !!r._notify }),
    extraToolbar: el => {
      const inp = document.createElement('input');
      inp.id = 'orderComment'; inp.placeholder = 'Comment for ticked order…'; inp.style.minWidth = '240px';
      el.appendChild(inp);
      const nlab = document.createElement('label');
      nlab.innerHTML = '<input type="checkbox" id="orderNotify"> Email customer on push';
      el.appendChild(nlab);
      el.appendChild(addButton('Attach comment', () => {
        const sel = selectedRows(grids.orders);
        if (!sel.length) return status('Tick an order first, then attach the comment.');
        if (!inp.value.trim()) return status('Type a comment first.');
        const notify = $('#orderNotify');
        sel.forEach(r => { r._comment = inp.value.trim();
          r._notify = !!(notify && notify.checked); markPending(grids.orders, r); });
        renderGrid(grids.orders);
        status(`Comment attached to ${sel.length} order(s). Push orders to send it with the status update.`);
      }));
    }
  });
  // Customers
  buildGrid($('#tab-customers'), {
    key: 'customers', title: 'Customers', dataset: 'customers', rows: () => state.customers,
    cols: [C.id, { k: 'firstname', label: 'First name', editable: true },
      { k: 'lastname', label: 'Last name', editable: true },
      { k: 'email', label: 'Email', cls: 'wide' },
      { k: 'telephone', label: 'Telephone', editable: true },
      { k: 'newsletter', label: 'Newsletter', type: 'check', editable: true },
      { k: 'group', label: 'Group' }, { k: 'created', label: 'Joined' }],
    hint: 'Fix names, phone numbers and newsletter signup, then Push customers. No passwords are ever pulled. All customers are pulled (paged).'
  });
  // Configuration
  buildGrid($('#tab-configuration'), {
    key: 'configuration', title: 'Configuration', dataset: 'configuration', rows: () => state.configuration,
    cols: CONFIG_COLS, pickItem: configPick, confirmText: CONFIG_CONFIRM, cap: 1000,
    searchKeys: ['title', 'id', 'value', 'group', 'description'],
    filter: r => { const g = $('#configGroup'); return !g || !g.value || r.group === g.value; },
    hint: 'Every store setting, grouped like Zen Cart admin → Configuration. Sensitive values (passwords, keys) are masked and can only be changed in Zen Cart admin.',
    extraToolbar: el => {
      const sel = document.createElement('select');
      sel.id = 'configGroup';
      sel.onchange = () => renderGrid(grids.configuration);
      el.appendChild(sel);
    }
  });
  buildShipping();
  buildPlugins();
  buildBooks();
  buildReports();
}

function buildShipping() {
  const mount = $('#tab-shipping');
  const warn = document.createElement('div');
  warn.className = 'warn';
  warn.innerHTML = '<b>Careful:</b> these are your live shipping, payment and order-total settings. ' +
    'Edit values, then Push — you will be asked to confirm. Passwords and API keys are masked; change those in Zen Cart admin.';
  mount.appendChild(warn);
  const sections = [
    ['shipping', 'Shipping modules'], ['payment', 'Payment modules'], ['order_total', 'Order total modules']
  ];
  for (const [type, label] of sections) {
    const h = document.createElement('h2'); h.className = 'section'; h.textContent = label;
    const chips = document.createElement('div'); chips.className = 'chips'; chips.id = 'chips-' + type;
    mount.appendChild(h); mount.appendChild(chips);
    buildGrid(mount, {
      key: 'modules_' + type, title: label.replace(' modules', '') + ' settings',
      dataset: 'configuration', pendingKey: 'configuration',
      rows: () => state.modules[type].items, cols: CONFIG_COLS, pickItem: configPick,
      confirmText: CONFIG_CONFIRM, short: true, searchKeys: ['title', 'id', 'value', 'group']
    });
  }
  const h = document.createElement('h2'); h.className = 'section'; h.textContent = 'Zones & tax rates (read-only)';
  mount.appendChild(h);
  const z = document.createElement('div'); z.id = 'zonesWrap'; mount.appendChild(z);
}
function renderShippingMeta() {
  for (const type of ['shipping', 'payment', 'order_total']) {
    const el = $('#chips-' + type);
    if (el) el.innerHTML = (state.modules[type].installed || [])
      .map(c => `<span class="chip">${esc(c)}</span>`).join('') ||
      '<span class="muted">No modules pulled yet — connect or load demo.</span>';
  }
  const z = $('#zonesWrap');
  if (!z) return;
  const table = (rows, cols) => rows.length
    ? '<div class="gridwrap short"><table><thead><tr>' + cols.map(c => `<th>${esc(c)}</th>`).join('') +
      '</tr></thead><tbody>' + rows.map(r => '<tr>' + cols.map(c => `<td>${esc(r[c])}</td>`).join('') + '</tr>').join('') +
      '</tbody></table></div>' : '';
  z.innerHTML = table(state.zones, ['id', 'name', 'description']) +
    (state.zoneDetail.length ? '<h2 class="section">Zone detail</h2>' +
      table(state.zoneDetail, Object.keys(state.zoneDetail[0])) : '') ||
    '<p class="muted">No zones pulled yet — connect or load demo.</p>';
}

// ---------- reports ----------
function buildReports() {
  $('#tab-reports').innerHTML = `
    <div class="toolbar">
      <strong>Store reports</strong>
      <select id="reportFormat" title="Export format">${FORMAT_OPTS}</select>
      <button id="reportExportAll">Export all report tables</button>
      <span class="muted" id="reportInfo"></span>
    </div>
    <div id="reportBody"><p class="muted">Connect &amp; pull, or load Demo data, to see reports.</p></div>`;
  $('#reportExportAll').onclick = async () => {
    if (!unlocked()) return upgradeMsg('Report tables and export (free shows summary cards)');
    const r = state.reports;
    if (!r) return status('No report data yet — connect or load demo first.');
    const fmt = $('#reportFormat').value;
    // One combined file: every table stacked with a "report" column.
    const rows = [];
    for (const key of ['sales_by_day','sales_by_month','top_products','low_stock',
      'orders_by_status','top_customers','category_counts'])
      for (const row of r[key] || []) rows.push({ report: key, ...row });
    const cols = [...new Set(rows.flatMap(r2 => Object.keys(r2)))];
    await exportRows(rows, cols, fmt, 'zenx-reports', 'reports');
  };
}
function reportTable(title, rows, key) {
  if (!rows || !rows.length) return '';
  const cols = Object.keys(rows[0]);
  return `<div class="reportbox"><h3>${esc(title)}
    <button data-report="${key}" style="float:right">Export</button></h3>
    <div class="gridwrap"><table><thead><tr>${cols.map(c => `<th>${esc(c)}</th>`).join('')}</tr></thead>
    <tbody>${rows.map(r => '<tr>' + cols.map(c => `<td>${esc(r[c])}</td>`).join('') + '</tr>').join('')}</tbody>
    </table></div></div>`;
}
function renderReports() {
  const body = $('#reportBody');
  if (!body) return;
  const r = state.reports;
  if (!r) { body.innerHTML = '<p class="muted">Connect &amp; pull, or load Demo data, to see reports.</p>'; return; }
  $('#reportInfo').textContent = state.demo ? 'Demo numbers' : 'From your store';
  const summary = r.summary || {};
  const cards = Object.entries(summary).map(([k, v]) => {
    const isMoney = /sales|total|revenue|average/i.test(k) && !/orders|customers|products/i.test(k);
    return `<div class="card"><div class="v">${isMoney ? money(v) : esc(Number(v).toLocaleString ? Number(v).toLocaleString() : v)}</div>
      <div class="k">${esc(k.replace(/_/g, ' '))}</div></div>`;
  }).join('');
  const days = r.sales_by_day || [];
  const max = Math.max(1, ...days.map(d => +d.total || 0));
  const chart = days.length ? `<div class="chart"><h3 style="margin:0 0 10px;color:#17365d">Sales by day
      <button data-report="sales_by_day" style="float:right">Export</button></h3>
    <div class="bars">${days.map(d =>
      `<div class="bar" style="height:${Math.max(2, (+d.total || 0) / max * 100)}%" title="${esc(d.date)}: ${money(d.total)} · ${esc(d.orders)} order(s)"></div>`).join('')}</div>
    <div class="barlabels">${days.map(d => `<span>${esc(String(d.date).slice(5))}</span>`).join('')}</div></div>` : '';
  if (!unlocked()) {
    body.innerHTML = `<div class="cards">${cards}</div>
      <div class="lock-panel"><div class="big">🔒</div><h2>Full reports are a Pro feature</h2>
      <p>The free edition shows these summary cards. Pro adds sales charts, top products/customers,
      low stock and export.</p>
      <p><button class="primary" id="reportUpgradeBtn">Activate Pro — lifetime upgrade</button></p></div>`;
    const b = $('#reportUpgradeBtn'); if (b) b.onclick = openLicense;
    return;
  }
  body.innerHTML = `<div class="cards">${cards}</div>${chart}<div class="reportgrid">` +
    reportTable('Sales by month', r.sales_by_month, 'sales_by_month') +
    reportTable('Top products', r.top_products, 'top_products') +
    reportTable('Low stock', r.low_stock, 'low_stock') +
    reportTable('Orders by status', r.orders_by_status, 'orders_by_status') +
    reportTable('Top customers', r.top_customers, 'top_customers') +
    reportTable('Products per category', r.category_counts, 'category_counts') +
    '</div>';
  body.querySelectorAll('[data-report]').forEach(b => b.onclick = () => {
    const rows = state.reports[b.dataset.report] || [];
    exportRows(rows, rows.length ? Object.keys(rows[0]) : [], $('#reportFormat').value,
      'zenx-report-' + b.dataset.report.replace(/_/g, '-'), b.dataset.report);
  });
}

// ---------- products (v1 grid + image / free-shipping / call-for-price) ----------
function catName(id) { const c = state.categories.find(x => +x.id === +id); return c ? c.name : id; }
function markChanged(p) { state.changed.set(String(p.id), p); renderBadge(); saveCache(); }
function renderBadge() {
  const parts = [];
  if (state.changed.size) parts.push(`Products ${state.changed.size}`);
  for (const k of Object.keys(state.pending))
    if (state.pending[k].size) parts.push(`${k.replace(/_/g, ' ')} ${state.pending[k].size}`);
  $('#changedBadge').textContent = parts.length ? `${totalPending()} pending (${parts.join(' · ')})` : '';
  $('#pushBtn').disabled = !state.changed.size;
  document.querySelectorAll('.pCountAll').forEach(el =>
    el.textContent = state.products.length ? `(${state.products.length.toLocaleString()})` : '');
  updateStatusBar();
}
function applyFilter() {
  const q = $('#search').value.trim().toLowerCase(), st = $('#statusFilter').value, cat = $('#catFilter').value;
  treeSelected = cat || '';
  let catSet = null;
  if (cat) {
    const tree = ZenxHelpers.buildTree(state.categories, []);
    catSet = new Set([String(cat), ...ZenxHelpers.descendantIds(tree.byId, cat)]);
  }
  state.filtered = state.products.filter(p =>
    (!q || `${p.name} ${p.model} ${p.manufacturer} ${p.barcode || ''} ${p.id}`.toLowerCase().includes(q)) &&
    (st === '' || +p.status === +st) &&
    (!catSet || String(p.categories || '').split('|').some(id => catSet.has(id))));
  renderProducts();
  updateProductViewHead();
}
// Headings make the three catalog views unmistakable: Products = all,
// Categories = the picked category (e.g. Flooring) and its products.
function updateProductViewHead() {
  const title = $('#productViewTitle'), sub = $('#productViewSub');
  if (!title || !sub) return;
  const panelHead = document.querySelector('#productPanel .view-head');
  const catFilter = $('#catFilter');
  if (currentTab === 'categories') {
    if (panelHead) panelHead.style.display = 'none';
    if (catFilter) catFilter.style.display = '';
    const cat = state.categories.find(c => String(c.id) === String(treeSelected));
    const ct = $('#catViewTitle'), cs = $('#catViewSub');
    if (cat) {
      if (ct) ct.textContent = cat.path || cat.name;
      if (cs) cs.textContent = `${state.filtered.length.toLocaleString()} product(s) in ${cat.name} and its subcategories — edit them below, then Push products. Pick another category on the left to switch.`;
    } else {
      if (ct) ct.textContent = 'Categories & Products';
      if (cs) cs.textContent = state.categories.length
        ? `All ${state.products.length.toLocaleString()} product(s). Pick a category on the left to work one branch at a time.`
        : 'No categories yet — Connect / Pull or load Demo data.';
    }
    return;
  }
  if (panelHead) panelHead.style.display = '';
  if (catFilter) catFilter.style.display = 'none'; // Products = all; category picking lives in Categories
  title.textContent = 'All products';
  sub.textContent = `${state.products.length.toLocaleString()} product(s) in the store` +
    (state.filtered.length !== state.products.length ? ` — ${state.filtered.length.toLocaleString()} match your search/status filter` : '') +
    '. Use Categories to work one category at a time.';
}
function renderProducts() {
  const pageSize = prefs().pageSize || 500;
  const show = state.filtered.slice(0, pageSize);
  $('#rowInfo').textContent = `${state.filtered.length.toLocaleString()} products` +
    (state.filtered.length > pageSize ? ` — showing first ${pageSize}, refine search to edit the rest` : '');
  $('#grid tbody').innerHTML = show.map(p => `<tr data-id="${p.id}" draggable="true" title="Click to inspect · drag onto the category tree to assign"
    class="${state.changed.has(String(p.id)) ? 'changed' : ''} ${String(state.selectedProductId) === String(p.id) ? 'selected' : ''}">
    <td><input type="checkbox" class="sel"></td><td>${p.id}</td><td>${thumbHtml(p)}</td>
    <td class="model"><input data-f="model" value="${esc(p.model)}"></td>
    <td class="name"><input data-f="name" value="${esc(p.name)}"></td>
    <td class="barcode"><input data-f="barcode" value="${esc(p.barcode || '')}" placeholder="No barcode" title="${esc(p.barcode || 'No barcode')}" spellcheck="false"></td>
    <td>${esc(p.manufacturer)}</td>
    <td><input data-f="price" type="number" step="0.01" min="0" value="${(+p.price).toFixed(2)}"></td>
    <td><input data-f="quantity" type="number" step="any" value="${p.quantity}"></td>
    <td><input data-f="weight" type="number" step="0.01" min="0" value="${p.weight}"></td>
    <td><input data-f="status" type="checkbox" ${+p.status ? 'checked' : ''}></td>
    <td><select data-f="free_shipping" title="Shipping: Normal / Always free / Special / Never free">${[0,1,2,3].map(v => `<option value="${v}" ${+p.free_shipping === v ? 'selected' : ''}>${['Normal','Always free','Special','Never free'][v]}</option>`).join('')}</select></td>
    <td><input data-f="call_for_price" type="checkbox" ${+p.call_for_price ? 'checked' : ''}></td>
    <td title="${esc(p.categories)}">${esc(String(p.categories || '').split('|').filter(Boolean).map(catName).join(', '))}</td>
    <td>${esc(p.last_modified || '')}</td></tr>`).join('');
  document.querySelectorAll('#grid tbody input[data-f], #grid tbody select[data-f]').forEach(inp => inp.addEventListener('change', () => {
    const tr = inp.closest('tr'), p = state.products.find(x => String(x.id) === tr.dataset.id), f = inp.dataset.f;
    p[f] = f === 'free_shipping' ? +inp.value : ['status','call_for_price'].includes(f) ? (inp.checked ? 1 : 0)
      : ['price','weight','quantity'].includes(f) ? +inp.value || 0 : inp.value;
    tr.classList.add('changed'); markChanged(p);
    if (String(state.selectedProductId) === String(p.id)) renderInspector();
  }));
  document.querySelectorAll('#grid tbody tr').forEach(tr => {
    tr.addEventListener('click', () => selectProduct(tr.dataset.id));
    tr.addEventListener('dragstart', e => {
      const payload = JSON.stringify({ type: 'product', id: tr.dataset.id });
      e.dataTransfer.setData('application/x-zenx', payload);
      e.dataTransfer.setData('text/plain', payload);
      e.dataTransfer.effectAllowed = 'move';
    });
  });
  renderBadge();
}
function selectedProducts() {
  return [...document.querySelectorAll('#grid tbody tr')].filter(tr => tr.querySelector('.sel').checked)
    .map(tr => state.products.find(p => String(p.id) === tr.dataset.id));
}
function bulk(fn, label) {
  const allSel = selectedProducts();
  if (!allSel.length) return status('Tick at least one product first (or use the header checkbox for the 500 shown).');
  const cap = capFor('bulkEdit');
  const sel = allSel.slice(0, cap);
  sel.forEach(p => { fn(p); state.changed.set(String(p.id), p); });
  renderProducts(); saveCache();
  status(`${label} applied to ${sel.length} product(s)` +
    (sel.length < allSel.length
      ? ` — free edition bulk-edits ${cap} at a time, the other ${allSel.length - sel.length} were left alone (Pro is unlimited).`
      : '. Press Push products when ready.'));
}


// ---------- gaps build: product clone/copy-paste + attribute copy/clear ----------
// Clone and attribute writes go straight to the store through the token
// bridge (they create/delete rows, so they are not pending/Push edits) —
// every flow confirms first and says so. Demo mode does the same locally.
const attrClipboard = () => lsGet('zenx-attr-clipboard-v1', null);
function productAttrsLocal(id) {
  return state.attributes.filter(a => String(a.products_id) === String(id));
}
async function cloneOneProduct(p, model, name, statusVal) {
  if (state.demo) {
    const id = state.products.reduce((m, r) => Math.max(m, +r.id || 0), 0) + 1;
    const copy = { ...p, id, model, name: name || p.name, status: statusVal,
      barcode: '', date_added: new Date().toISOString().slice(0, 10),
      last_modified: new Date().toISOString().slice(0, 10) };
    state.products.push(copy);
    let attrId = state.attributes.reduce((m, r) => Math.max(m, +r.id || 0), 0);
    for (const a of productAttrsLocal(p.id))
      state.attributes.push({ ...a, id: ++attrId, products_id: id, model });
    for (const s of state.specials.filter(x => String(x.products_id) === String(p.id)))
      state.specials.push({ ...s, id: state.specials.reduce((m, r) => Math.max(m, +r.id || 0), 0) + 1,
        products_id: id, model, name: copy.name });
    for (const f of state.featured.filter(x => String(x.products_id) === String(p.id)))
      state.featured.push({ ...f, id: state.featured.reduce((m, r) => Math.max(m, +r.id || 0), 0) + 1,
        products_id: id, model, name: copy.name });
    state.media.push({ id, model, name: copy.name, image: copy.image,
      manufacturer: copy.manufacturer, status: statusVal });
    return { id, model, copied: { attributes: productAttrsLocal(id).length }, demo: true };
  }
  const r = await api('product_clone', { method: 'POST', body: {
    id: p.id, model, name: name || undefined, status: statusVal,
    copy_categories: true, copy_attributes: true, copy_meta: true,
    copy_specials: true, copy_featured: true } });
  const copy = { ...p, id: r.id, model: r.model, name: name || p.name,
    status: r.status, barcode: '' };
  state.products.push(copy);
  state.media.push({ id: r.id, model: r.model, name: copy.name, image: copy.image,
    manufacturer: copy.manufacturer, status: r.status });
  // Pull the clone's real attribute rows so the Attributes grid is honest.
  try {
    const attrs = await api('product_attributes', { query: { id: r.id } });
    for (const a of attrs.items || [])
      state.attributes.push({ ...a, model: r.model });
  } catch {}
  await refreshDataset('specials').catch(() => {});
  await refreshDataset('featured').catch(() => {});
  return r;
}
async function cloneProductFlow(p) {
  if (!p) return status('Select a product first.');
  const model = prompt(`Clone “${p.name}” (${p.model || 'no model'}) — new model/SKU for the copy:`,
    cloneModelSuggestion(p.model, state.products.map(x => x.model)));
  if (model === null) return;
  if (!model.trim()) return status('Clone cancelled — the copy needs its own model.');
  if (state.products.some(x => String(x.model).toLowerCase() === model.trim().toLowerCase()))
    return status(`Model “${model.trim()}” already exists in the pulled catalog — pick a different model.`);
  const name = prompt('Name for the copy:', p.name);
  if (name === null) return;
  const statusAnswer = prompt('Start the clone Active or Inactive? (inactive is safer — turn it on when ready)',
    'inactive');
  if (statusAnswer === null) return;
  const statusVal = /^a/i.test(statusAnswer.trim()) ? 1 : 0;
  if (!confirm(`Clone ${p.model || p.name} → ${model.trim()} (${statusVal ? 'ACTIVE' : 'inactive'})${state.demo ? ' in demo data' : ' on the store now'}?\n\n` +
    'Copies: all product fields, descriptions (every language), meta tags, categories, ' +
    'attributes, quantity discounts, cross-sells, specials and featured rows. ' +
    'Image reference is shared (same picture/gallery). Barcode is cleared. ' +
    'Reviews and orders are never copied.')) return;
  const r = await cloneOneProduct(p, model.trim(), name.trim(), statusVal);
  renderAll(); saveCache(); selectProduct(r.id);
  const c = r.copied || {};
  status(`${state.demo ? 'Demo: cloned' : 'Cloned'} ${p.model || p.name} → ${r.model} (new id ${r.id}, ` +
    `${statusVal ? 'active' : 'inactive'}; ${c.attributes ?? 0} attribute(s), ` +
    `${c.categories ?? '—'} categor${c.categories === 1 ? 'y' : 'ies'}, ` +
    `${c.specials ?? 0} special(s), ${c.featured ?? 0} featured).` +
    ((r.notes || []).length ? ' ' + r.notes.join('; ') + '.' : ''));
}
async function cloneSelectedFlow() {
  const sel = selectedProducts().filter(Boolean);
  if (!sel.length) {
    const p = selectedProduct();
    if (p) return cloneProductFlow(p);
    return status('Tick product(s) to clone, or click one product first.');
  }
  if (sel.length === 1) return cloneProductFlow(sel[0]);
  const suffix = prompt(`Clone ${sel.length} ticked products — suffix added to each model:`, '-COPY');
  if (suffix === null || !suffix.trim()) return status('Clone cancelled — a model suffix is required.');
  const statusAnswer = prompt('Start the clones Active or Inactive?', 'inactive');
  if (statusAnswer === null) return;
  const statusVal = /^a/i.test(statusAnswer.trim()) ? 1 : 0;
  if (!confirm(`Clone ${sel.length} products with suffix “${suffix.trim()}” (${statusVal ? 'ACTIVE' : 'inactive'})` +
    `${state.demo ? ' in demo data' : ' on the store now'}? Each copy gets descriptions, categories, attributes, meta, specials and featured rows; barcodes are cleared.`)) return;
  const done = [], failed = [];
  for (const p of sel) {
    try {
      const model = cloneModelSuggestion(String(p.model || 'PRODUCT') +
        (suffix.trim() === '-COPY' ? '' : suffix.trim()),
        state.products.map(x => x.model));
      const r = await cloneOneProduct(p, model, p.name, statusVal);
      done.push(r.model);
    } catch (e) { failed.push(`${p.model}: ${e.message}`); }
  }
  renderAll(); saveCache();
  status(`Cloned ${done.length} product(s): ${done.join(', ')}.` +
    (failed.length ? ` Failed: ${failed.join('; ')}` : ''));
}
function copyAttributesFlow(p) {
  if (!p) return status('Select a product first.');
  const local = productAttrsLocal(p.id);
  lsSet('zenx-attr-clipboard-v1', { sourceId: p.id, sourceModel: p.model || '',
    sourceName: p.name || '', count: local.length,
    demoAttrs: state.demo ? local.map(a => ({ ...a })) : null,
    copiedAt: new Date().toISOString() });
  status(`Copied attributes from ${p.model || p.name}` +
    (local.length ? ` (${local.length} in the pulled data)` : ' (count refreshes on paste)') +
    '. Now tick target product(s) — or click one — and press Paste attributes.');
  renderInspector();
}
async function pasteAttributesFlow(targets) {
  const clip = attrClipboard();
  if (!clip) return status('Nothing copied yet — select the source product and press Copy attributes first.');
  const list = (targets || []).filter(Boolean)
    .filter(p => String(p.id) !== String(clip.sourceId));
  if (!list.length)
    return status('Tick target product(s) (not the source), or click a target product, then Paste attributes.');
  const modeAnswer = prompt(
    `Paste attributes from ${clip.sourceModel || clip.sourceName} onto ${list.length} product(s): ` +
    `${list.map(p => p.model || p.name).slice(0, 6).join(', ')}${list.length > 6 ? '…' : ''}\n\n` +
    'Type REPLACE to wipe each target\'s current attributes first, or MERGE to add only missing option/value pairs:',
    'replace');
  if (modeAnswer === null) return;
  const mode = /^m/i.test(modeAnswer.trim()) ? 'merge' : 'replace';
  if (!confirm(`${mode === 'replace' ? 'REPLACE' : 'MERGE'} attributes on ${list.length} product(s)` +
    `${state.demo ? ' in demo data' : ' on the store now'}?` +
    (mode === 'replace' ? ' Their current attributes will be deleted first. This cannot be undone.' : ''))) return;
  if (state.demo) {
    const source = clip.demoAttrs || productAttrsLocal(clip.sourceId);
    let nextId = state.attributes.reduce((m, r) => Math.max(m, +r.id || 0), 0);
    let added = 0, removed = 0, skipped = 0;
    for (const p of list) {
      const plan = planAttributeCopy(source, productAttrsLocal(p.id), mode);
      if (mode === 'replace') {
        removed += productAttrsLocal(p.id).length;
        state.attributes = state.attributes.filter(a => String(a.products_id) !== String(p.id));
      }
      for (const a of plan.add) {
        state.attributes.push({ ...a, id: ++nextId, products_id: p.id, model: p.model });
        added++;
      }
      skipped += plan.skip.length;
    }
    renderAll(); saveCache();
    return status(`Demo: pasted attributes (${mode}) onto ${list.length} product(s) — ${added} added, ${removed} removed, ${skipped} skipped as duplicates.`);
  }
  const r = await api('attributes_copy', { method: 'POST', body: {
    source_id: clip.sourceId, target_ids: list.map(p => p.id), mode,
    confirm: 'COPY_ATTRIBUTES' } });
  // Refresh local attribute rows for the targets from the store.
  for (const p of list) {
    try {
      const attrs = await api('product_attributes', { query: { id: p.id } });
      state.attributes = state.attributes.filter(a => String(a.products_id) !== String(p.id));
      for (const a of attrs.items || []) state.attributes.push({ ...a, model: p.model });
    } catch {}
  }
  renderAll(); saveCache();
  const added = (r.results || []).reduce((s, x) => s + (x.added || 0), 0);
  const removed = (r.results || []).reduce((s, x) => s + (x.removed || 0), 0);
  const skipped = (r.results || []).reduce((s, x) => s + (x.skipped || 0), 0);
  status(`Pasted attributes (${mode}) from ${clip.sourceModel || clip.sourceName} onto ${list.length} product(s) — ` +
    `${added} added, ${removed} removed, ${skipped} skipped.` +
    ((r.errors || []).length ? ' Errors: ' + r.errors.join('; ') : ''));
}
async function clearAttributesFlow(targets) {
  const list = (targets || []).filter(Boolean);
  if (!list.length)
    return status('Tick product(s), or click one product, then Clear attributes.');
  const typed = prompt(
    `Clear ALL attributes from ${list.length} product(s): ` +
    `${list.map(p => p.model || p.name).slice(0, 6).join(', ')}${list.length > 6 ? '…' : ''}\n` +
    'This deletes their option/value rows (downloads too) and cannot be undone.\nType CLEAR to confirm:');
  if (typed !== 'CLEAR') return status('Clear cancelled — you must type CLEAR exactly.');
  if (state.demo) {
    const ids = new Set(list.map(p => String(p.id)));
    const before = state.attributes.length;
    state.attributes = state.attributes.filter(a => !ids.has(String(a.products_id)));
    renderAll(); saveCache();
    return status(`Demo: cleared ${before - state.attributes.length} attribute(s) from ${list.length} product(s).`);
  }
  const r = await api('attributes_clear', { method: 'POST', body: {
    product_ids: list.map(p => p.id), confirm: 'CLEAR_ATTRIBUTES' } });
  const ids = new Set(list.map(p => String(p.id)));
  state.attributes = state.attributes.filter(a => !ids.has(String(a.products_id)));
  renderAll(); saveCache();
  status(`Cleared ${r.removed} attribute(s) from ${list.length} product(s).` +
    ((r.errors || []).length ? ' Errors: ' + r.errors.join('; ') : ''));
}
const bulkTargetsOrSelected = () => {
  const sel = selectedProducts().filter(Boolean);
  return sel.length ? sel : [selectedProduct()].filter(Boolean);
};

// ---------- render everything ----------
function renderAll() {
  const opts = '<option value="">All categories</option>' +
    state.categories.map(c => `<option value="${c.id}">${esc(c.path || c.name)}</option>`).join('');
  const catFilter = $('#catFilter'), keepCat = catFilter.value;
  catFilter.innerHTML = opts; catFilter.value = keepCat;
  $('#bulkCat').innerHTML = state.categories.map(c => `<option value="${c.id}">${esc(c.path || c.name)}</option>`).join('');
  const groupSel = $('#configGroup');
  if (groupSel) {
    const groups = state.configGroups.length ? state.configGroups.map(g => g.title)
      : [...new Set(state.configuration.map(r => r.group).filter(Boolean))];
    const keep = groupSel.value;
    groupSel.innerHTML = '<option value="">All setting groups</option>' +
      groups.map(g => `<option value="${esc(g)}">${esc(g)}</option>`).join('');
    groupSel.value = keep;
  }
  const mCounts = new Map();
  for (const p of state.products)
    if (p.manufacturer_id) mCounts.set(String(p.manufacturer_id), (mCounts.get(String(p.manufacturer_id)) || 0) + 1);
  for (const m of state.manufacturers) m.product_count = mCounts.get(String(m.id)) || 0;
  applyFilter();
  for (const g of Object.values(grids)) renderGrid(g);
  renderShippingMeta();
  renderTree();
  renderInspector();
  renderPlugins();
  renderBooks();
  renderReports();
  renderBadge();
  if (DATA_VIEWS.includes(currentTab)) renderView32(currentTab);
  buildRibbon();
}

// ---------- new-order alert sound ----------
let lastSeenOrderId = null, orderAlertTimer = null;
function playOrderAlert() {
  if (localStorage.getItem('zenxOrderAlertSound') === 'off') return;
  try {
    const ctx = new (window.AudioContext || window.webkitAudioContext)();
    [880, 1174, 880].forEach((freq, i) => {
      const o = ctx.createOscillator(), g = ctx.createGain();
      o.frequency.value = freq; o.type = 'sine';
      g.gain.setValueAtTime(0.25, ctx.currentTime + i * 0.22);
      g.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + i * 0.22 + 0.2);
      o.connect(g); g.connect(ctx.destination);
      o.start(ctx.currentTime + i * 0.22); o.stop(ctx.currentTime + i * 0.22 + 0.21);
    });
  } catch {}
}
window.zenxTestOrderAlert = playOrderAlert;
function startOrderAlerts() {
  lastSeenOrderId = state.orders.reduce((m, o) => Math.max(m, Number(o.id) || 0), 0);
  if (orderAlertTimer) clearInterval(orderAlertTimer);
  orderAlertTimer = setInterval(async () => {
    if (state.demo || document.hidden && false) return;
    try {
      const r = await api('orders', { query: { limit: 20 } });
      const fresh = (r.items || []).filter(o => Number(o.id) > lastSeenOrderId);
      if (!fresh.length) return;
      lastSeenOrderId = Math.max(lastSeenOrderId, ...fresh.map(o => Number(o.id)));
      state.orders = [...fresh, ...state.orders.filter(o => !fresh.some(f => String(f.id) === String(o.id)))];
      playOrderAlert();
      const o = fresh[0];
      status(`🔔 New order #${o.id} — ${o.customer || ''} ${money(o.total)}`);
      if (window.Notification && Notification.permission === 'granted')
        new Notification(`New order #${o.id}`, { body: `${o.customer || ''} ${money(o.total)}` });
      if (currentTab === 'orders') renderView32('orders');
    } catch {}
  }, 60000);
}

// ---------- pull / demo / push products ----------
async function pullPaged(action, label, onFirstPage) {
  const items = []; let offset = 0, total = Infinity;
  const seen = new Set();
  while (offset < total) {
    const page = await api(action, { query: { limit: 1000, offset } });
    if (onFirstPage && offset === 0) onFirstPage(page);
    total = page.total != null ? page.total : Infinity;
    let fresh = 0;
    for (const it of page.items || []) {
      const key = it && it.id != null ? String(it.id) : null;
      if (key !== null && seen.has(key)) continue; // old plugin ignoring offset
      if (key !== null) seen.add(key);
      items.push(it); fresh++;
    }
    offset += (page.items || []).length;
    status(`Pulling ${label}… ${items.length.toLocaleString()}${isFinite(total) ? ` of ${Number(total).toLocaleString()}` : ''}`);
    if (!page.items || !page.items.length || !fresh) break;
    if (page.total == null && page.items.length < 1000) break;
  }
  return items;
}
async function pullAll() {
  if (totalPending() && !confirm(`You have ${totalPending()} pending change(s) that have not been pushed. Pulling fresh data will discard them. Continue?`)) return;
  status('Connecting…');
  const ping = await api('ping');
  state.storeName = ping.store || '';
  state.security = ping.security || null;
  if (ping.plugins) state.pluginSummary = ping.plugins;
  if (ping.features) state.pluginFeatures = ping.features;
  status(`Connected to ${ping.store}. Detecting installed plugins…`);
  const skipped = [];
  const grab = async (label, fn) => { try { await fn(); } catch (e) { skipped.push(label + ' (' + String(e && e.message || e).slice(0, 140) + ')'); } };
  let pluginsOk = false;
  await grab('plugin detection', async () => {
    const r = await api('plugins');
    state.plugins = normalizePluginList(r.items || []);
    if (r.summary) state.pluginSummary = r.summary;
    if (r.features) state.pluginFeatures = r.features;
    pluginsOk = true;
    const ps = pluginSummaryComputed();
    status(`Detected ${ps.total} plugins (${ps.zenx} zenX, ${ps.third_party} third-party, ${ps.core_modules} core modules). Pulling your whole store…`);
  });
  if (!pluginsOk) { state.plugins = []; }
  await grab('categories', async () => { state.categories = (await api('categories')).items; });
  state.products = normalizeBarcodes(await pullPaged('products', 'products'));
  state._staleBarcodeCache = false;
  await grab('manufacturers', async () => { state.manufacturers = (await api('manufacturers')).items; });
  await grab('options', async () => { state.options = (await api('options')).items; });
  await grab('option values', async () => { state.option_values = (await api('option_values')).items; });
  await grab('attributes', async () => { state.attributes = await pullPaged('attributes', 'attributes'); });
  await grab('media', async () => { state.media = await pullPaged('media', 'media'); });
  await grab('coupons', async () => { state.coupons = (await api('coupons')).items; });
  await grab('specials', async () => { state.specials = (await api('specials')).items; });
  await grab('featured', async () => { state.featured = (await api('featured')).items; });
  await grab('orders', async () => {
    state.orders = await pullPaged('orders', 'orders', page => {
      if (page.statuses) state.orderStatuses = normalizeOrderStatuses(page.statuses);
    });
  });
  await grab('customers', async () => { state.customers = await pullPaged('customers', 'customers'); });
  await grab('configuration', async () => {
    const r = await api('configuration');
    state.configuration = r.items; if (r.groups) state.configGroups = r.groups;
  });
  for (const type of ['shipping', 'payment', 'order_total'])
    await grab(type + ' modules', async () => {
      const r = await api('modules', { query: { type } });
      state.modules[type] = { installed: r.installed || [], items: r.items || [] };
    });
  await grab('zones', async () => {
    const r = await api('zones');
    state.zones = r.items || []; state.zoneDetail = r.detail || [];
  });
  await grab('reports', async () => { state.reports = await api('reports'); });
  state.meta = emptyMeta(); state.emailTemplates = [];
  await grab('catalog meta (SaleMaker, types, languages, currencies, taxes)', async () => {
    state.meta = normalizeMeta(await api('catalog_meta'));
    if (state.meta.order_statuses.length) state.orderStatuses = normalizeOrderStatuses(state.meta.order_statuses);
  });
  await grab('email templates', async () => {
    state.emailTemplates = (await api('email_templates')).items || [];
  });
  await grab('zenX Books', async () => { state.books = await api('books'); });
  await grab('Melio + Check Composer', async () => {
    try { state.melio = await api('melio'); }
    catch (e) { state.melio = { ok: true, available: false, error: 'Needs Store Manager plugin v3.4.14+ (' + e.message + ').' }; }
    try { state.checkComposer = await api('check_composer'); }
    catch (e) { state.checkComposer = { ok: true, available: false, error: 'Needs Store Manager plugin v3.4.14+ (' + e.message + ').' }; }
  });
  state.changed.clear(); state.pending = {}; state.demo = false;
  await window.zenx.saveProfile({ storeUrl: $('#storeUrl').value.trim(), token: $('#token').value.trim(), allowInsecureCert: !!($('#allowInsecureCert') && $('#allowInsecureCert').checked) });
  saveCache(); renderAll(); switchTab(currentTab); startOrderAlerts();
  const ps = pluginSummaryComputed();
  const booksNote = state.books
    ? (state.books.available === false ? ' Zen Books not installed on this store.'
       : ' Zen Books detected — see the zenX Books view.')
    : '';
  status(`Connected to ${ping.store}: ${state.products.length.toLocaleString()} products, ` +
    `${state.categories.length} categories, ${state.manufacturers.length} manufacturers, ` +
    `${state.orders.length} orders, ${state.configuration.length} settings. ` +
    (pluginsOk ? `Detected ${ps.total} plugins (${ps.zenx} zenX, ${ps.third_party} third-party).` : '') +
    booksNote + ' Saved for offline work.' +
    (skipped.length ? ` ⚠ Pull failed for: ${skipped.join('; ')}.` : '')
    + (tokenExpiryWarning(state.security) ? ' ' + tokenExpiryWarning(state.security) : ''));
}
function loadDemo() {
  const d = ZenxDemo.demoData();
  const keepLicense = state.license;
  Object.assign(state, d);
  state.license = keepLicense;
  if (!state.meta) state.meta = emptyMeta();
  state.demo = true; state.storeName = 'Demo store';
  state.changed.clear(); state.pending = {};
  state.selectedProductId = null;
  treeExpanded = new Set(['9', '13']);
  treeSelected = '';
  booksPreviewItems = []; booksProducts = []; booksProductsOffset = 0; booksProductsTotal = 0;
  booksCostsChanged.clear();
  saveCache(); renderAll(); switchTab(currentTab);
  const ps = pluginSummaryComputed();
  status(`Demo data loaded — category tree, inspector, media auto-resize, zenX Books and ${ps.total} detected plugins ` +
    `(${ps.zenx} zenX, ${ps.third_party} third-party). Demo respects your edition (${edition()}); ` +
    'pushes stay local. Connect a store to sync for real.');
}
async function pushProducts() {
  if (state.demo) return status('Demo mode: connect a real store before pushing.');
  const allItems = [...state.changed.values()];
  if (!allItems.length) return;
  const cap = capFor('productsPush');
  const items = allItems.slice(0, cap);
  if (prefConfirmPush() && !confirm(`Push ${items.length} changed product(s) to the store?` +
      (items.length < allItems.length
        ? `\n\nFree edition pushes ${cap} at a time — the other ${allItems.length - items.length} stay pending (Pro is unlimited).` : ''))) return;
  status('Pushing products…');
  let done = 0;
  for (let i = 0; i < items.length; i += 200) {
    const r = await api('bulk_products', { method: 'POST', body: { items: items.slice(i, i + 200) } });
    done += r.updated || 0;
    if (r.errors && r.errors.length) throw new Error(r.errors.slice(0, 3).join('; '));
  }
  items.forEach(p => state.changed.delete(String(p.id)));
  saveCache(); renderProducts();
  status(`Pushed ${done} product(s) to the store.` +
    (state.changed.size ? ` ${state.changed.size} still pending (free-edition push limit) — push again or go Pro.`
                        : ' Pull again anytime to refresh.'));
}
async function importProducts() {
  const f = await importRows();
  if (!f) return;
  let matched = 0, changed = 0;
  const cap = capFor('importRows');
  const unresolvedCats = new Set();
  for (const r of f.rows.slice(0, cap)) {
    const p = state.products.find(x => (r.id && String(x.id) === String(r.id)) || (r.model && x.model === r.model));
    if (!p) continue;
    matched++;
    let dirty = false;
    for (const k of ['model','name','image'])
      if (r[k] !== undefined && r[k] !== '' && String(p[k] ?? '') !== String(r[k])) { p[k] = r[k]; dirty = true; }
    if (r.categories !== undefined && String(r.categories).trim() !== '') {
      // IDs, names or "Parent > Child" paths, separated by | or ;
      const resolved = resolveCategoryImport(r.categories, state.categories);
      resolved.unresolved.forEach(c => unresolvedCats.add(c));
      const joined = resolved.ids.join('|');
      if (joined && String(p.categories ?? '') !== joined) { p.categories = joined; dirty = true; }
    }
    for (const k of ['price','weight','quantity']) {
      if (r[k] === undefined || r[k] === '') continue;
      const v = parseImportNumber(r[k]);
      if (!isNaN(v) && +p[k] !== v) { p[k] = v; dirty = true; }
    }
    for (const k of ['status','free_shipping','call_for_price'])
      if (r[k] !== undefined && r[k] !== '' && +p[k] !== parseInt(r[k], 10)) { p[k] = parseInt(r[k], 10); dirty = true; }
    if (dirty) { changed++; state.changed.set(String(p.id), p); }
  }
  renderProducts(); saveCache();
  status(`Import ${f.name}: ${f.rows.length} rows${f.rows.length > cap ? ` (free edition applies the first ${cap} — Pro imports everything)` : ''}, ${matched} matched, ${changed} changed locally. Review highlighted rows, then Push products.`
    + (unresolvedCats.size
      ? ` ⚠ Category name(s) not found and NOT applied: ${[...unresolvedCats].slice(0, 8).join(', ')}${unresolvedCats.size > 8 ? '…' : ''} — check the spelling against the category tree.`
      : ''));
}

// ---------- v3: licensing, view switching, category tree ----------
let currentTab = 'categories';
const ALL_TABS = ALL_VIEW_IDS;
const edition = () => (state.license && state.license.edition) || 'free';
const unlocked = () => ZenxLicense.isUnlocked(edition());
const capFor = action => ZenxLicense.capFor(action, edition());
function upgradeMsg(what) {
  status(`${what} is unlocked — everything in Store Manager is open.`);
  return false;
}
function licenseStatusText() {
  const l = state.license || { edition: 'free' };
  if (l.edition === 'pro')
    return `Pro edition${l.name ? ' — licensed to ' + l.name : ''}${l.expires ? ' (expires ' + l.expires + ')' : ' (lifetime)'}. Everything unlocked.`;
  return 'Pro edition — fully unlocked for everyone. No trial, no popup, no limits.';
}
function applyLicenseUi() {
  const l = state.license || { edition: 'free' };
  const badge = $('#editionBadge');
  if (badge) {
    badge.textContent = l.edition === 'pro' ? 'Pro' : 'Free';
    badge.className = l.edition === 'pro' ? 'pro' : '';
    badge.id = 'editionBadge';
    badge.title = licenseStatusText();
  }
  const ls = $('#licStatus'); if (ls) ls.textContent = licenseStatusText();
  buildRibbon();
  applyPromo();
  const mediaBox = $('#mediaResizeBox');
  if (mediaBox) mediaBox.outerHTML = resizeControlsHtml('media');
}
async function loadLicense() {
  try {
    const stored = await window.zenx.licenseLoad();
    state.license = ZenxLicense.computeEdition(stored);
  } catch { state.license = ZenxLicense.computeEdition(null); }
  applyLicenseUi();
}
function openLicense() {
  applyLicenseUi();
  const d = $('#licenseDialog');
  if (d && !d.open) d.showModal();
}
async function activateLicense() {
  const key = $('#licKey').value.trim();
  if (!key) { $('#licStatus').textContent = 'Paste your ZENX-PRO- license key first.'; return; }
  const v = await window.zenx.licenseVerify(key);
  if (!v.ok) { $('#licStatus').textContent = 'Not activated: ' + (v.error || 'invalid key'); return; }
  const stored = await window.zenx.licenseSave({ key });
  state.license = ZenxLicense.computeEdition(stored);
  $('#licKey').value = '';
  applyLicenseUi(); renderAll(); switchTab(currentTab);
  status(`Pro activated${state.license.name ? ' for ' + state.license.name : ''} — everything is unlocked.`);
}
async function removeLicense() {
  const stored = await window.zenx.licenseSave({ key: null });
  state.license = ZenxLicense.computeEdition(stored);
  applyLicenseUi(); renderAll(); switchTab(currentTab);
  status('License removed. ' + licenseStatusText());
}

function switchTab(tab, opts) {
  const entering = currentTab !== tab;
  currentTab = tab;
  if (!(opts && opts.keepRibbon) && VIEW_DEFS[tab]) currentRibbon = VIEW_DEFS[tab][2];
  buildRibbon();
  // View rules: Products = all products; Categories = tree + that category's
  // products; Manufacturers (and every other view) = just its own grid, no
  // tree/inspector. The shared product panel moves between the two hosts.
  const layout = ZenxHelpers.viewLayout(tab);
  const treePanel = $('#treePanel'), sidebar = $('#sidebar'), inspector = $('#inspector');
  if (treePanel) treePanel.hidden = !layout.showTree;
  if (sidebar) { sidebar.classList.toggle('no-tree', !layout.showTree); sidebar.hidden = !layout.showTree; }
  if (inspector) inspector.hidden = !layout.showInspector;
  if (layout.clearCategory) {
    treeSelected = '';
    const f = $('#catFilter'); if (f) f.value = '';
  }
  // Categories & Products is one merged view: All Products node + tree.
  // No forced category selection — All Products is a valid landing state.
  if (layout.productHost) {
    const host = $(layout.productHost === 'products' ? '#productsHost' : '#categoriesHost');
    const panel = $('#productPanel');
    if (host && panel && panel.parentElement !== host) host.appendChild(panel);
  }
  let lock = $('#tab-locked');
  if (ZenxLicense.isProTab(tab) && !unlocked()) {
    ALL_TABS.forEach(t => { const s = $('#tab-' + t); if (s) s.hidden = true; });
    if (!lock) {
      lock = document.createElement('section');
      lock.id = 'tab-locked';
      $('#main').appendChild(lock);
    }
    const label = viewLabel(tab);
    lock.innerHTML = `<div class="lock-panel"><div class="big">🔒</div>
      <h2>${esc(label)} is a Pro feature</h2>
      <p>The free edition covers products, the category tree, media, orders, customers and summaries.
      Pro unlocks ${esc(label)} and everything else — unlimited push, import and export included.</p>
      <p><button class="primary" id="lockUpgradeBtn">Activate Pro — lifetime upgrade</button></p></div>`;
    lock.hidden = false;
    $('#lockUpgradeBtn').onclick = openLicense;
    return;
  }
  if (lock) lock.hidden = true;
  ALL_TABS.forEach(t => { const s = $('#tab-' + t); if (s) s.hidden = t !== tab; });
  if (tab === 'categories') { applyFilter(); renderTree(); }
  if (entering && tab === 'plugins') refreshPlugins();
  renderView32(tab);
  if (entering && tab === 'categories') {
    // Land on the top level (Flooring first), not wherever the tree was
    // scrolled to last time; keep a deep selection visible instead.
    const treeEl = $('#catTree');
    const sel = treeSelected && treeEl
      ? treeEl.querySelector(`.tnode[data-cat-id="${treeSelected}"]`) : null;
    if (sel && treeCache && !treeCache.roots.some(n => n.id === String(treeSelected)))
      sel.scrollIntoView({ block: 'nearest' });
    else if (treeEl) treeEl.scrollTop = 0;
  }
  updateProductViewHead();
}
// Entering Categories with nothing picked selects the first top-level
// category (Flooring in the demo/store order) so its products show at once,
// eMagicOne-style, instead of an unfiltered grid.
function ensureCategorySelection() {
  const valid = treeSelected && state.categories.some(c => String(c.id) === String(treeSelected));
  if (valid || !state.categories.length) return;
  const tree = ZenxHelpers.buildTree(state.categories, state.products);
  const first = tree.roots[0];
  if (!first) return;
  treeSelected = first.id;
  treeExpanded.add(first.id);
  const f = $('#catFilter'); if (f) f.value = first.id;
}
function expandCategoryAncestors(id) {
  const byId = new Map(state.categories.map(c => [String(c.id), c]));
  const guard = new Set();
  let cur = byId.get(String(id));
  while (cur && !guard.has(String(cur.id))) {
    guard.add(String(cur.id));
    treeExpanded.add(String(cur.id));
    cur = byId.get(String(cur.parent_id || 0));
  }
}

function updateStatusBar() {
  const store = state.demo ? 'Demo store' : (state.storeName || 'Not connected');
  const sb = $('#sbStore'); if (sb) sb.textContent = store;
  const label = $('#storeLabel');
  if (label) label.textContent = state.demo ? 'Demo data — not a real store'
    : state.storeName ? state.storeName : 'Not connected';
  const counts = $('#sbCounts');
  if (counts) counts.textContent = state.products.length || state.categories.length
    ? `${state.products.length.toLocaleString()} products · ${state.categories.length.toLocaleString()} categories · ${state.orders.length} orders` +
      (state.plugins.length ? ` · ${state.plugins.length} plugins` : '')
    : '';
  const pend = $('#sbPending');
  if (pend) pend.textContent = totalPending() ? `${totalPending()} pending change(s)` : '';
  const pc = $('#pluginCount');
  if (pc) pc.textContent = state.plugins.length ? `(${state.plugins.length})` : '';
}

// ---------- category tree ----------
let treeExpanded = new Set();
let treeSelected = '';
let treeCache = null;
function treeNodeHtml(node, depth, flatLabel, ancestors) {
  ancestors = ancestors || new Set();
  if (ancestors.has(node.id)) return ''; // parent cycle guard
  ancestors = new Set(ancestors).add(node.id);
  const c = node.cat;
  const hasKids = node.children.length > 0;
  const expanded = treeExpanded.has(node.id);
  const count = node.total !== node.direct ? `${node.direct}/${node.total}` : `${node.direct}`;
  let html = `<div class="tnode ${treeSelected === node.id ? 'selected' : ''} ${+c.status ? '' : 'inactive'}"
      draggable="true" data-cat-id="${esc(node.id)}" role="treeitem"
      title="${esc(c.path || c.name)} — ${node.direct} product(s) here, ${node.total} including subcategories">
    <button class="toggle ${hasKids ? '' : 'leaf'}" data-toggle="${esc(node.id)}">${hasKids ? (expanded ? '▾' : '▸') : '·'}</button>
    <span class="tname">${esc(flatLabel || c.name)}</span>
    <span class="tcount">(${count})</span>
    <span class="tbtns">
      <button data-act="add" data-id="${esc(node.id)}" title="Add subcategory">＋</button>
      <button data-act="rename" data-id="${esc(node.id)}" title="Rename">✎</button>
      <button data-act="toggle" data-id="${esc(node.id)}" title="Activate / deactivate">⏻</button>
      <button data-act="delete" data-id="${esc(node.id)}" title="Delete category (must be empty)">🗑</button>
    </span></div>`;
  if (hasKids && expanded && !flatLabel)
    html += `<div class="tchildren">${node.children.map(k => treeNodeHtml(k, depth + 1, null, ancestors)).join('')}</div>`;
  return html;
}
function renderTree() {
  const el = $('#catTree');
  if (!el) return;
  if (!state.categories.length) {
    el.innerHTML = '<p class="muted">No categories yet — Connect / Pull or load Demo.</p>';
    treeCache = null;
    return;
  }
  treeCache = ZenxHelpers.buildTree(state.categories, state.products);
  const q = ($('#treeSearch').value || '').trim().toLowerCase();
  // Merged Categories & Products: "All Products" node at the top, then the
  // real top-level categories in store order. Also the drop target for
  // moving a category to the top level.
  const rootHtml =
    `<div class="tnode troot ${treeSelected === '' ? 'selected' : ''}" data-cat-id="" role="treeitem"
      title="All products. Drop a category here to move it to the top level.">
    <button class="toggle leaf">·</button><span class="tname">All Products</span>
    <span class="tcount">(${state.products.length.toLocaleString()})</span></div>`;
  if (q) {
    const matches = state.categories
      .filter(c => `${c.name} ${c.path || ''}`.toLowerCase().includes(q)).slice(0, 200);
    el.innerHTML = rootHtml + (matches.length
      ? matches.map(c => treeNodeHtml(treeCache.byId.get(String(c.id)), 0, c.path || c.name)).join('')
      : '<p class="muted">No categories match that search.</p>');
    return;
  }
  // Real top level first (Flooring, Cabinets, Cabinet Hardware, ...).
  // Categories whose parent was deleted sit in one collapsed group at the
  // bottom instead of pretending to be top level (14 Amerock collections
  // on JNS). Expand it to work on them; drag one onto a real category (or
  // set its Parent ID under Edit categories) to give it a home.
  let orphanHtml = '';
  if (treeCache.orphans.length) {
    const expanded = treeExpanded.has('__orphans__');
    const total = treeCache.orphans.reduce((sum, n) => sum + n.total, 0);
    orphanHtml = `<div class="tnode torphan" data-cat-id="__orphans__" role="treeitem"
        title="These categories' parent category is missing/deleted on the store, so they have no place in the tree. Expand to see them; drag one onto a real category or set its Parent ID to fix it.">
      <button class="toggle" data-toggle="__orphans__">${expanded ? '▾' : '▸'}</button>
      <span class="tname">⚠ Missing parent — needs fixing</span>
      <span class="tcount">(${treeCache.orphans.length} categories, ${total.toLocaleString()} products)</span></div>`
      + (expanded
        ? `<div class="tchildren">${treeCache.orphans.map(n => treeNodeHtml(n, 1)).join('')}</div>`
        : '');
  }
  el.innerHTML = rootHtml + treeCache.roots.map(n => treeNodeHtml(n, 0)).join('') + orphanHtml;
}
function markCategoryPending(cat) {
  pendingMap('categories').set(String(cat.id), cat);
  ZenxHelpers.recomputePaths(state.categories);
  renderAll();
}
async function addSubcategory(parentId) {
  const parent = state.categories.find(c => String(c.id) === String(parentId));
  const name = prompt(`New subcategory under “${parent ? parent.name : 'top level'}”:`);
  if (!name) return;
  treeExpanded.add(String(parentId));
  await createItem('categories', { name, parent_id: parseInt(parentId, 10) || 0 },
    { name, path: name, parent_id: parseInt(parentId, 10) || 0, status: 1, sort_order: 0, image: '' },
    'category “' + name + '”');
}
function renameCategory(id) {
  const cat = state.categories.find(c => String(c.id) === String(id));
  if (!cat) return;
  const name = prompt('Rename category:', cat.name);
  if (!name || name === cat.name) return;
  cat.name = name;
  markCategoryPending(cat);
  status(`Category renamed to “${name}” locally. Push categories to save it on the store.`);
}
function toggleCategory(id) {
  const cat = state.categories.find(c => String(c.id) === String(id));
  if (!cat) return;
  cat.status = +cat.status ? 0 : 1;
  markCategoryPending(cat);
  status(`Category “${cat.name}” ${cat.status ? 'activated' : 'deactivated'} locally. Push categories to save.`);
}
async function deleteCategory(id) {
  const cat = state.categories.find(c => String(c.id) === String(id));
  if (!cat) return;
  if (state.categories.some(c => String(c.parent_id) === String(id)))
    return status(`“${cat.name}” has subcategories — delete or move them first.`);
  if (!confirm(`Delete category “${cat.name}”${state.demo ? ' from demo data' : ' from the store'}? It must have no products. This cannot be undone.`)) return;
  if (!state.demo) {
    const r = await api('delete', { method: 'POST', body: { dataset: 'categories', ids: [id] } });
    if (r.errors && r.errors.length) return status('Delete failed: ' + r.errors.join('; '));
  }
  state.categories = state.categories.filter(c => String(c.id) !== String(id));
  if (String(treeSelected) === String(id)) treeSelected = null;
  renderAll(); saveCache();
  status(`Deleted category “${cat.name}”.`);
}
function assignProductToCategory(productId, categoryId) {
  const p = state.products.find(x => String(x.id) === String(productId));
  const cat = state.categories.find(c => String(c.id) === String(categoryId));
  if (!p || !cat) return;
  const set = new Set(String(p.categories || '').split('|').filter(Boolean));
  if (set.has(String(categoryId)))
    return status(`${p.model || p.name} is already in “${cat.name}”.`);
  set.add(String(categoryId));
  p.categories = [...set].join('|');
  markChanged(p);
  renderProducts(); renderTree(); renderInspector();
  status(`${p.model || p.name} assigned to “${cat.name}” locally. Press Push products to save.`);
}
function reparentCategory(id, newParentId) {
  const cat = state.categories.find(c => String(c.id) === String(id));
  if (!cat) return;
  if (String(cat.parent_id || 0) === String(newParentId || 0)) return;
  if (!treeCache) treeCache = ZenxHelpers.buildTree(state.categories, state.products);
  if (!ZenxHelpers.canReparent(treeCache.byId, id, newParentId))
    return status('That move would put a category inside itself or its own subcategory — not allowed.');
  const target = state.categories.find(c => String(c.id) === String(newParentId));
  if (!confirm(`Move category “${cat.name}” under “${target ? target.name : 'top level'}”? ` +
      'It stays a local pending change until you Push categories.')) return;
  cat.parent_id = parseInt(newParentId, 10) || 0;
  if (newParentId) treeExpanded.add(String(newParentId));
  markCategoryPending(cat);
  status(`Category “${cat.name}” moved under “${target ? target.name : 'top level'}” locally. Push categories to save.`);
}
function selectCategory(id) {
  // One merged Categories & Products view: All Products node or a category.
  if (!id) {
    treeSelected = '';
    const f = $('#catFilter'); if (f) f.value = '';
    switchTab('categories');
    status(`Showing all ${state.products.length.toLocaleString()} products.`);
    return;
  }
  treeSelected = String(id);
  expandCategoryAncestors(treeSelected);
  const filter = $('#catFilter');
  if (filter) filter.value = treeSelected;
  switchTab('categories');
  const cat = state.categories.find(c => String(c.id) === treeSelected);
  if (cat) status(`Showing products under “${cat.path || cat.name}” (including subcategories) — edit them in the grid.`);
}
function wireTree() {
  const el = $('#catTree');
  if (!el || el._wired) return;
  el._wired = true;
  el.addEventListener('click', e => {
    const toggle = e.target.closest('[data-toggle]');
    if (toggle) {
      const id = toggle.dataset.toggle;
      treeExpanded.has(id) ? treeExpanded.delete(id) : treeExpanded.add(id);
      renderTree();
      return;
    }
    const act = e.target.closest('[data-act]');
    if (act) {
      const id = act.dataset.id;
      if (act.dataset.act === 'add') addSubcategory(id).catch(err => status('Failed: ' + err.message));
      else if (act.dataset.act === 'rename') renameCategory(id);
      else if (act.dataset.act === 'toggle') toggleCategory(id);
      else if (act.dataset.act === 'delete') deleteCategory(id).catch(err => status('Failed: ' + err.message));
      return;
    }
    const node = e.target.closest('.tnode');
    if (node && node.dataset.catId === '__orphans__') {
      treeExpanded.has('__orphans__') ? treeExpanded.delete('__orphans__') : treeExpanded.add('__orphans__');
      renderTree();
      return;
    }
    if (node) selectCategory(node.dataset.catId);
  });
  el.addEventListener('contextmenu', e => {
    const node = e.target.closest('.tnode');
    if (!node || !node.dataset.catId || node.dataset.catId === '__orphans__') return;
    e.preventDefault();
    const cat = state.categories.find(c => String(c.id) === node.dataset.catId);
    const choice = prompt(`Category “${cat ? cat.name : ''}”\n1 = Add subcategory\n2 = Rename\n3 = Activate/deactivate\n4 = Delete (must be empty)`, '1');
    if (choice === '1') addSubcategory(node.dataset.catId).catch(err => status('Failed: ' + err.message));
    else if (choice === '2') renameCategory(node.dataset.catId);
    else if (choice === '3') toggleCategory(node.dataset.catId);
    else if (choice === '4') deleteCategory(node.dataset.catId).catch(err => status('Failed: ' + err.message));
  });
  el.addEventListener('dragstart', e => {
    const node = e.target.closest('.tnode');
    if (!node || !node.dataset.catId || node.dataset.catId === '__orphans__') return;
    const payload = JSON.stringify({ type: 'category', id: node.dataset.catId });
    e.dataTransfer.setData('application/x-zenx', payload);
    e.dataTransfer.setData('text/plain', payload);
    e.dataTransfer.effectAllowed = 'move';
  });
  el.addEventListener('dragover', e => {
    const node = e.target.closest('.tnode');
    if (!node) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    el.querySelectorAll('.tnode.dragover').forEach(n => { if (n !== node) n.classList.remove('dragover'); });
    node.classList.add('dragover');
  });
  el.addEventListener('dragleave', e => {
    const node = e.target.closest('.tnode');
    if (node) node.classList.remove('dragover');
  });
  el.addEventListener('drop', e => {
    const node = e.target.closest('.tnode');
    if (!node) return;
    e.preventDefault();
    node.classList.remove('dragover');
    let payload = null;
    try { payload = JSON.parse(e.dataTransfer.getData('application/x-zenx') || e.dataTransfer.getData('text/plain')); } catch {}
    if (!payload) return;
    if (!unlocked()) return upgradeMsg('Drag-and-drop category moves and product assignment');
    if (node.dataset.catId === '__orphans__')
      return status('That group is just categories with a missing parent — drop onto a real category instead.');
    if (payload.type === 'product') {
      if (!node.dataset.catId) return status('Drop the product on a category to assign it.');
      assignProductToCategory(payload.id, node.dataset.catId);
    } else if (payload.type === 'category') {
      reparentCategory(payload.id, node.dataset.catId || 0);
    }
  });
  $('#treeSearch').addEventListener('input', renderTree);
  $('#treeExpandBtn').onclick = () => {
    if (!treeCache) return;
    treeCache.roots.forEach(n => { treeExpanded.add(n.id); n.children.forEach(k => treeExpanded.add(k.id)); });
    renderTree();
  };
  $('#treeCollapseBtn').onclick = () => { treeExpanded.clear(); renderTree(); };
}


// ---------- product inspector + auto-resize upload ----------
let lastResizeOpts = { enabled: prefs().resizeEnabled, maxWidth: prefs().resizeMaxW,
  maxHeight: prefs().resizeMaxH, quality: prefs().resizeQuality, format: prefs().resizeFormat,
  convertWebpToJpg: prefs().convertWebpToJpg === true };
function resizeControlsHtml(prefix) {
  const o = lastResizeOpts, free = !unlocked();
  const dis = free ? 'disabled' : '';
  return `<div class="resize-box" id="${prefix}ResizeBox">
    <label class="rz-on"><input type="checkbox" id="${prefix}ResizeOn" ${o.enabled && !free ? 'checked' : ''} ${dis}>
      Auto-resize on upload</label>
    <div class="rz-grid" style="display:contents">
    <label>Max width <input type="number" id="${prefix}ResizeW" value="${o.maxWidth}" min="50" step="50" ${dis}></label>
    <label>Max height <input type="number" id="${prefix}ResizeH" value="${o.maxHeight}" min="50" step="50" ${dis}></label>
    <label>Quality <input type="number" id="${prefix}ResizeQ" value="${o.quality}" min="10" max="100" step="1" ${dis}></label>
    <label>Format <select id="${prefix}ResizeFmt" ${dis}>
      ${['keep','jpeg','png','webp'].map(f =>
        `<option value="${f}" ${o.format === f ? 'selected' : ''}>${f === 'keep' ? 'Keep original' : f.toUpperCase()}</option>`).join('')}
    </select></label></div>
    ${free ? '<span class="lock-note">🔒 Auto-resize is Pro — free uploads the original picture.</span>' : ''}
  </div>`;
}
function readResizeOpts(prefix) {
  // The WebP setting lives in Preferences, not in these resize
  // controls — read it fresh so every upload path (main, additional,
  // Media, diagnostics replace, demo) follows the saved choice.
  const convertWebpToJpg = prefs().convertWebpToJpg === true;
  if (!unlocked()) return { enabled: false, maxWidth: 1200, maxHeight: 1200, quality: 85, format: 'keep', convertWebpToJpg };
  const g = id => document.getElementById(prefix + id);
  const opts = {
    enabled: !!(g('ResizeOn') && g('ResizeOn').checked),
    maxWidth: Math.max(50, parseInt(g('ResizeW') && g('ResizeW').value, 10) || 1200),
    maxHeight: Math.max(50, parseInt(g('ResizeH') && g('ResizeH').value, 10) || 1200),
    quality: Math.min(100, Math.max(10, parseInt(g('ResizeQ') && g('ResizeQ').value, 10) || 85)),
    format: (g('ResizeFmt') && g('ResizeFmt').value) || 'keep',
    convertWebpToJpg
  };
  lastResizeOpts = opts;
  return opts;
}
const kbOfBase64 = b64 => Math.max(1, Math.round(String(b64 || '').length * 3 / 4 / 1024));
function mimeFromName(name) {
  return ZenxHelpers.mimeForFormat(ZenxHelpers.formatFromFilename(name) || 'jpeg');
}
// Decode, optionally scale down (never up) / convert format on a canvas.
// GIF + keep-format uploads the original so animation is preserved; a format
// change converts the first frame only.
async function processImage(f, opts) {
  const srcMime = mimeFromName(f.name);
  const dataUrl = `data:${srcMime};base64,${f.contentBase64}`;
  const img = await new Promise(resolve => {
    const i = new Image();
    i.onload = () => resolve(i);
    i.onerror = () => resolve(null);
    i.src = dataUrl;
  });
  const beforeKb = kbOfBase64(f.contentBase64);
  if (!img) return { filename: f.name, contentBase64: f.contentBase64, dataUrl,
    before: { w: 0, h: 0, kb: beforeKb }, after: { w: 0, h: 0, kb: beforeKb }, plan: { action: 'original' } };
  const plan = ZenxHelpers.planImageUpload(f.name, img.naturalWidth, img.naturalHeight, opts);
  const before = { w: img.naturalWidth, h: img.naturalHeight, kb: beforeKb };
  if (plan.action === 'original')
    return { filename: f.name, contentBase64: f.contentBase64, dataUrl, before, after: { ...before }, plan };
  const canvas = document.createElement('canvas');
  canvas.width = plan.width; canvas.height = plan.height;
  const ctx = canvas.getContext('2d');
  if (plan.flattenWhite) { ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, plan.width, plan.height); }
  ctx.drawImage(img, 0, 0, plan.width, plan.height);
  const outUrl = canvas.toDataURL(plan.mime, (plan.quality || opts.quality) / 100);
  const contentBase64 = outUrl.split(',')[1] || '';
  return { filename: plan.filename, contentBase64, dataUrl: outUrl, before,
    after: { w: plan.width, h: plan.height, kb: kbOfBase64(contentBase64) }, plan };
}
function imageSizeNote(proc) {
  const b = proc.before, a = proc.after;
  if (!b.w) return `${a.kb} KB`;
  return proc.plan.action === 'convert'
    ? `${b.w}×${b.h} (${b.kb} KB) → ${a.w}×${a.h} (${a.kb} KB)`
    : `${b.w}×${b.h} (${b.kb} KB, original)`;
}
async function uploadImageToProduct(row, prefix) {
  const f = await window.zenx.openImage();
  if (!f) return null;
  const opts = readResizeOpts(prefix);
  const proc = await processImage(f, opts);
  const gifNote = ZenxHelpers.formatFromFilename(f.name) === 'gif' && opts.format !== 'keep'
    ? ' GIF converted: first frame only, animation dropped.' : '';
  const webpNote = proc.plan && proc.plan.convertedFromWebp
    ? ' WebP converted to JPG.'
    : proc.plan && proc.plan.convertedFromAvif ? ' AVIF converted to JPG.' : '';
  const pulledProduct = state.products.find(x => String(x.id) === String(row.id)) || null;
  const product = pulledProduct || row;
  const mediaRow = state.media.find(x => String(x.id) === String(row.id));
  if (state.demo) {
    product.image = proc.filename; product._preview = proc.dataUrl;
    if (mediaRow && mediaRow !== product) { mediaRow.image = proc.filename; mediaRow._preview = proc.dataUrl; }
    if (mediaRow) pendingMap('media').set(String(mediaRow.id), mediaRow);
    markChanged(product);
    if (grids.media) renderGrid(grids.media);
    renderProducts(); renderInspector();
    status(`Demo: ${proc.filename} attached to ${product.model || product.name} locally — ${imageSizeNote(proc)}.${gifNote}${webpNote} Connect a store to upload for real.`);
    return { path: proc.filename, filename: proc.filename,
      convertedFromWebp: !!(proc.plan && proc.plan.convertedFromWebp), convertedFromAvif: !!(proc.plan && proc.plan.convertedFromAvif), demo: true };
  }
  status(`Uploading ${proc.filename} (${imageSizeNote(proc)})…`);
  const body = { filename: proc.filename, content_base64: proc.contentBase64, product_id: row.id,
    image_type: 'products', convert_webp_to_jpg: opts.convertWebpToJpg === true, convert_avif_to_jpg: opts.convertWebpToJpg === true };
  // Per-type store cap applies server-side too (smallest wins);
  // auto-resize OFF here means this picture is uncapped. A WebP pick
  // already converted to JPG here must not be turned back into WebP
  // by a saved 'webp' output format server-side.
  if (opts.enabled) body.resize = { max_width: opts.maxWidth, max_height: opts.maxHeight,
    quality: opts.quality,
    format: proc.plan && (proc.plan.convertedFromWebp || proc.plan.convertedFromAvif) ? 'jpeg' : opts.format };
  else body.server_resize = 'off';
  const r = await api('upload_media', { method: 'POST', body });
  recordFtpQueue({ file: proc.filename, target: 'images/' + (r.path || proc.filename), status: 'uploaded' });
  product.image = r.path || proc.filename; product._preview = proc.dataUrl;
  if (mediaRow && mediaRow !== product) { mediaRow.image = product.image; mediaRow._preview = proc.dataUrl; }
  // Upload already saved products_image on the store; keep all-fields in sync
  // so Save doesn't look like it still needs pressing.
  if (String(allFields.productId) === String(product.id) && allFields.tables)
    for (const t of allFields.tables) for (const f of t.fields)
      if (f.column === 'products_image') { f.value = product.image; allFields.edits.delete(t.table + '.' + f.column); }
  if (grids.media) renderGrid(grids.media);
  // v3.3.2: mark the pulled product changed so Push products highlights
  // after a picture replace (Image diagnostics / Media / inspector).
  // The picture itself is already uploaded and products_image already
  // saved by upload_media; Push re-sends the same row incl. the new
  // image path, which is harmless and matches the edit-then-Push flow
  // everywhere else. A product that was never pulled has no full row
  // to push, so it is not marked (its picture is still live).
  if (pulledProduct) markChanged(product);
  renderProducts(); renderInspector(); saveCache();
  const serverNote = r.resize_note ? ` Server: ${r.resize_note}`
    : r.resized ? ` Server resized to ${r.width}×${r.height}.` : '';
  status(`Uploaded ${proc.filename} → images/${product.image} for ${product.model || product.name} — ${imageSizeNote(proc)}.${gifNote}${webpNote}${serverNote}` +
    (pulledProduct ? ' Push products is highlighted — press it to save the product row.'
      : ' Picture is live on the store (product not pulled, so nothing to Push).'));
  return { path: product.image, filename: proc.filename,
    convertedFromWebp: !!(proc.plan && proc.plan.convertedFromWebp) ||
      !!r.converted_from_webp,
    convertedFromAvif: !!(proc.plan && proc.plan.convertedFromAvif) ||
      !!r.converted_from_avif, markedChanged: !!pulledProduct };
}


// ---------- additional images gallery (inspector) ----------
// Filename-matching gallery beside the main picture (basename_01, _02…).
// Uploads/deletes hit the store immediately, like the main picture upload.
let addImgs = { productId: null, items: null, loading: false, error: '' };
const demoAddImgs = new Map(); // productId -> [{filename,path,url,size,_preview}]

function demoAdditionalImages(p) {
  if (!demoAddImgs.has(String(p.id))) {
    const base = String(p.image || 'demo.jpg').replace(/\.[^.]+$/, '');
    const ext = (String(p.image || 'demo.jpg').match(/\.([^.]+)$/) || [])[1] || 'jpg';
    demoAddImgs.set(String(p.id), [1, 2].map(n => ({
      filename: `${base}_0${n}.${ext}`, path: `${base}_0${n}.${ext}`,
      url: '', size: 0, _preview: '' })));
  }
  return demoAddImgs.get(String(p.id));
}

function additionalImagesHtml(p) {
  const head = '<div class="addimgs"><h4>Additional images</h4>';
  if (!p.image)
    return head + '<p class="muted">Upload a main picture first — additional images sit beside it.</p></div>';
  if (String(addImgs.productId) !== String(p.id) || addImgs.loading)
    return head + '<p class="muted">Loading gallery…</p></div>';
  if (addImgs.error)
    return head + `<p class="muted">${esc(addImgs.error)}</p>
      <button id="addImgRetry">Retry</button></div>`;
  const items = addImgs.items || [];
  const tiles = items.map(it => {
    const src = it._preview || thumbUrl(it.path);
    return `<div class="addimg-tile">
      ${src ? `<img src="${esc(src)}" alt="" loading="lazy">` : '<div class="thumb-empty" style="height:64px">demo</div>'}
      <div class="addimg-name">${esc(it.filename)}${it.size ? ` · ${Math.max(1, Math.round(it.size / 1024))} KB` : ''}</div>
      <button data-addimg-del="${esc(it.filename)}" title="Delete this additional image">🗑</button>
    </div>`;
  }).join('');
  return head
    + (items.length ? `<div class="addimg-grid">${tiles}</div>`
                    : '<p class="muted">No additional images yet.</p>')
    + `<button id="addImgUpload" style="width:100%;margin-top:6px">⬆ Add additional images…</button>
       <p class="hint">Saved beside the main picture as _01, _02… and shown in the
       store gallery right away. Same picture type as the main image.</p></div>`;
}

async function loadAdditionalImages(p, force) {
  if (!force && String(addImgs.productId) === String(p.id)
      && (addImgs.items || addImgs.loading)) return;
  addImgs = { productId: p.id, items: null, loading: true, error: '' };
  try {
    if (state.demo) {
      addImgs.items = demoAdditionalImages(p);
    } else {
      const r = await api('additional_images', { query: { id: p.id } });
      if (String(addImgs.productId) !== String(p.id)) return;
      addImgs.items = r.items || [];
    }
    addImgs.loading = false;
  } catch (e) {
    addImgs.loading = false;
    addImgs.error = /unknown action/i.test(e.message)
      ? 'This store\'s plugin is older — update the zenX Store Manager plugin for additional images.'
      : 'Could not load additional images: ' + e.message;
  }
  if (String(state.selectedProductId) === String(p.id)) renderInspector();
}

async function uploadAdditionalImages(p) {
  const files = await window.zenx.openImages();
  if (!files || !files.length) return;
  const opts = readResizeOpts('insp');
  const mainExt = (String(p.image || '').match(/\.([^.]+)$/) || [])[1]?.toLowerCase() || 'jpg';
  let done = 0, convertedWebp = 0, convertedAvif = 0;
  for (const f of files) {
    // Additional images must match the main picture's type to be picked up
    // by filename-matching — convert when needed. That matching wins
    // over the WebP setting: a .webp main picture keeps .webp gallery
    // images even when convert-to-JPG is on, and a .jpg main picture
    // takes a WebP pick as JPG even when it is off.
    const srcExt = (f.name.match(/\.([^.]+)$/) || [])[1]?.toLowerCase() || '';
    const norm = e => e === 'jpeg' ? 'jpg' : e;
    let o = norm(srcExt) !== norm(mainExt)
      ? { ...opts, format: mainExt === 'jpg' ? 'jpeg' : mainExt } : opts;
    if ((norm(srcExt) === 'webp' && norm(mainExt) === 'webp'
        || norm(srcExt) === 'avif' && norm(mainExt) === 'avif')
        && o.convertWebpToJpg)
      o = { ...o, format: norm(mainExt), convertWebpToJpg: false };
    const proc = await processImage(f, o);
    if (proc.plan && proc.plan.convertedFromWebp) convertedWebp++;
    if (proc.plan && proc.plan.convertedFromAvif) convertedAvif++;
    if (state.demo) {
      const items = demoAdditionalImages(p);
      const base = String(p.image).replace(/\.[^.]+$/, '');
      let n = 1;
      while (items.some(it => it.filename === `${base}_${String(n).padStart(2, '0')}.${mainExt}`)) n++;
      const name = `${base}_${String(n).padStart(2, '0')}.${mainExt}`;
      items.push({ filename: name, path: name, url: '', size: kbOfBase64(proc.contentBase64) * 1024,
        _preview: proc.dataUrl });
      done++;
      continue;
    }
    status(`Uploading additional image ${done + 1} of ${files.length}: ${f.name}…`);
    const addBody = { id: p.id, filename: proc.filename,
      content_base64: proc.contentBase64, image_type: 'products',
      // A kept .webp must stay .webp server-side; anything already
      // converted here carries the saved setting through.
      convert_webp_to_jpg: /\.(webp|avif)$/i.test(proc.filename)
        ? false : o.convertWebpToJpg === true,
      convert_avif_to_jpg: /\.(webp|avif)$/i.test(proc.filename)
        ? false : o.convertWebpToJpg === true };
    // Same products cap as the main picture; format stays 'keep' —
    // the client already matched the main picture's type.
    if (opts.enabled) addBody.resize = { max_width: opts.maxWidth,
      max_height: opts.maxHeight, quality: opts.quality, format: 'keep' };
    else addBody.server_resize = 'off';
    const r = await api('additional_image_upload', { method: 'POST', body: addBody });
    addImgs.items = r.items || addImgs.items;
    if (r.converted_from_webp && !(proc.plan && proc.plan.convertedFromWebp)) convertedWebp++;
    if (r.converted_from_avif && !(proc.plan && proc.plan.convertedFromAvif)) convertedAvif++;
    done++;
  }
  if (state.demo) addImgs.items = demoAdditionalImages(p);
  renderInspector();
  const webpNote = (convertedWebp
    ? ` ${convertedWebp} WebP image(s) converted to JPG.` : '')
    + (convertedAvif
    ? ` ${convertedAvif} AVIF image(s) converted to JPG.` : '');
  status(state.demo
    ? `Demo: ${done} additional image(s) attached locally to ${p.model || p.name}.${webpNote} Connect a store to upload for real.`
    : `${done} additional image(s) uploaded for ${p.model || p.name} — live in the store gallery.${webpNote}`);
}

async function deleteAdditionalImage(p, filename) {
  if (!confirm(`Delete additional image “${filename}”${state.demo ? ' from demo data' : ' from the store'}? This cannot be undone.`)) return;
  if (state.demo) {
    const items = demoAdditionalImages(p);
    const i = items.findIndex(it => it.filename === filename);
    if (i >= 0) items.splice(i, 1);
    addImgs.items = items;
  } else {
    const r = await api('additional_image_delete', { method: 'POST',
      body: { id: p.id, filename } });
    addImgs.items = r.items || [];
  }
  renderInspector();
  status(`Deleted additional image ${filename}${state.demo ? ' (demo)' : ''}.`);
}

function wireAdditionalImages(p) {
  loadAdditionalImages(p);
  const up = $('#addImgUpload');
  if (up) up.onclick = () =>
    uploadAdditionalImages(p).catch(e => status('Additional image upload failed: ' + e.message));
  const retry = $('#addImgRetry');
  if (retry) retry.onclick = () => loadAdditionalImages(p, true);
  document.querySelectorAll('[data-addimg-del]').forEach(b => b.onclick = () =>
    deleteAdditionalImage(p, b.dataset.addimgDel)
      .catch(e => status('Delete failed: ' + e.message)));
}

function selectedProduct() {
  return state.products.find(p => String(p.id) === String(state.selectedProductId)) || null;
}
function renderInspector() {
  const body = $('#inspBody');
  if (!body) return;
  const p = selectedProduct();
  $('#inspId').textContent = p ? `#${p.id}` : '';
  if (!p) { body.innerHTML = '<p class="muted">Select a product row to inspect and edit it here.</p>'; return; }
  const src = p._preview || thumbUrl(p.image);
  const catIds = String(p.categories || '').split('|').filter(Boolean);
  body.innerHTML = `
    ${src ? `<img class="insp-thumb" src="${esc(src)}" alt="">` : '<div class="insp-nopic">no picture</div>'}
    <label class="insp-field">Model <input data-insp="model" value="${esc(p.model)}"></label>
    <label class="insp-field">Name <input data-insp="name" value="${esc(p.name)}"></label>
    <div class="insp-field">Manufacturer <span>${esc(p.manufacturer || '—')}</span></div>
    <div class="insp-row">
      <label class="insp-field">Price $ <input data-insp="price" type="number" step="0.01" min="0" value="${(+p.price).toFixed(2)}"></label>
      <label class="insp-field">Qty <input data-insp="quantity" type="number" step="any" value="${esc(p.quantity)}"></label>
      <label class="insp-field">Weight <input data-insp="weight" type="number" step="0.01" min="0" value="${esc(p.weight)}"></label>
    </div>
    <div class="insp-checks">
      <label><input type="checkbox" data-insp="status" ${+p.status ? 'checked' : ''}> Active</label>
      <label>Shipping <select data-insp="free_shipping" title="Normal / Always free / Special / Never free">${[0,1,2,3].map(v => `<option value="${v}" ${+p.free_shipping === v ? 'selected' : ''}>${['Normal','Always free','Special','Never free'][v]}</option>`).join('')}</select></label>
      <label><input type="checkbox" data-insp="call_for_price" ${+p.call_for_price ? 'checked' : ''}> Call for price</label>
    </div>
    <div class="insp-field">Categories
      <span>${catIds.length ? catIds.map(id =>
        `<span class="cat-chip">${esc(catName(id))}<button data-unassign="${esc(id)}" title="Remove from category">×</button></span>`).join('')
        : '<span class="muted">none</span>'}</span>
      <span style="display:flex;gap:6px">
        ${state.categories.length <= 1000
          ? `<select id="inspCatAdd" style="flex:1;min-width:0">${state.categories.map(c =>
              `<option value="${c.id}">${esc(c.path || c.name)}</option>`).join('')}</select>
             <button id="inspCatAddBtn">Add</button>`
          : '<span class="muted">Drag this product onto the category tree to assign it.</span>'}
      </span>
    </div>
    <div class="insp-field">Image path <span class="muted">${esc(p.image || '—')}</span></div>
    <div class="insp-tools">
      <button id="inspClone" class="primary">⧉ Clone product…</button>
      <div class="insp-attr-count">${productAttrsLocal(p.id).length} attribute(s) in pulled data${
        attrClipboard() ? ` · clipboard: ${esc(attrClipboard().sourceModel || attrClipboard().sourceName)}` : ''}</div>
      <button id="inspAttrCopy">Copy attributes</button>
      <button id="inspAttrPaste">Paste attributes here</button>
      <button id="inspAttrClear" class="danger">Clear all attributes…</button>
    </div>
    <button id="inspUpload" class="primary" style="width:100%">⬆ Upload picture…</button>
    ${resizeControlsHtml('insp')}
    ${additionalImagesHtml(p)}
    <p class="hint">Edits here sync to the grid and stay pending until Push products.</p>
    ${allFieldsHtml(p)}`;
  body.querySelectorAll('[data-insp]').forEach(inp => inp.addEventListener('change', () => {
    const f = inp.dataset.insp;
    p[f] = f === 'free_shipping' ? +inp.value : ['status','call_for_price'].includes(f) ? (inp.checked ? 1 : 0)
      : ['price','weight','quantity'].includes(f) ? +inp.value || 0 : inp.value;
    markChanged(p);
    renderProducts();
  }));
  body.querySelectorAll('[data-unassign]').forEach(b => b.onclick = () => {
    const remaining = catIds.filter(id => id !== b.dataset.unassign);
    if (!remaining.length && !confirm(
      `Remove ${p.model || p.name} from its LAST category (“${catName(b.dataset.unassign)}”)?\n`
      + 'It will belong to no category and shoppers will not find it by browsing. '
      + 'Push products saves the removal.')) return;
    p.categories = remaining.join('|');
    markChanged(p);
    renderProducts(); renderTree(); renderInspector();
    status(`${p.model || p.name} removed from “${catName(b.dataset.unassign)}” locally. Push products to save.`);
  });
  const addBtn = $('#inspCatAddBtn');
  if (addBtn) addBtn.onclick = () => assignProductToCategory(p.id, $('#inspCatAdd').value);
  $('#inspUpload').onclick = () =>
    uploadImageToProduct(p, 'insp').catch(e => status('Upload failed: ' + e.message));
  const inspWire = (id, fn) => { const b = $(id); if (b) b.onclick = () =>
    Promise.resolve(fn()).catch(e => status('Failed: ' + e.message)); };
  inspWire('#inspClone', () => cloneProductFlow(p));
  inspWire('#inspAttrCopy', () => copyAttributesFlow(p));
  inspWire('#inspAttrPaste', () => pasteAttributesFlow([p]));
  inspWire('#inspAttrClear', () => clearAttributesFlow([p]));
  wireAdditionalImages(p);
  wireAllFields(p);
}
// ---------- all product database fields (v3.1.0) ----------
// Every column of products + products_description +
// meta_tags_products_description, schema-discovered by the plugin (custom
// zenX columns included). Primary keys are shown read-only; everything else
// is editable. Loaded per product on selection; saved with its own button
// so a 60k-product pull stays lean.
let allFields = { productId: null, tables: null, edits: new Map(), loading: false, error: '', filter: '' };

function allFieldsHtml(p) {
  if (!unlocked())
    return `<div class="allfields"><h4>All database fields</h4>
      <p class="lock-note">🔒 Every product database field, editable — a Pro feature.
      Free is free for life; Pro is a one-time lifetime upgrade.</p></div>`;
  const head = `<div class="allfields"><h4>All database fields
    ${allFields.edits.size ? `<span class="af-count">${allFields.edits.size} changed</span>` : ''}</h4>`;
  if (String(allFields.productId) !== String(p.id) || allFields.loading)
    return head + '<p class="muted">Loading every field…</p></div>';
  if (allFields.error)
    return head + `<p class="muted">${esc(allFields.error)}</p>
      <button id="afRetry">Retry</button></div>`;
  if (!allFields.tables) return head + '<p class="muted">No fields loaded.</p></div>';
  const q = allFields.filter.trim().toLowerCase();
  let html = head + `<input id="afFilter" placeholder="Filter fields…" value="${esc(allFields.filter)}">`;
  for (const t of allFields.tables) {
    const fields = t.fields.filter(f => !q ||
      (t.table + '.' + f.column).toLowerCase().includes(q));
    if (!fields.length) continue;
    html += `<div class="af-table">${esc(t.table)}${t.row_exists ? '' : ' <span class="muted">(no row yet — saving creates it)</span>'}</div>`;
    for (const f of fields) {
      const key = t.table + '.' + f.column;
      const edit = allFields.edits.get(key);
      const val = edit ? edit.value : f.value;
      const isNull = edit ? edit.isNull : f.value === null;
      const kind = ZenxHelpers.fieldKind(f.type);
      const changedCls = edit ? ' af-changed' : '';
      const dis = f.editable ? '' : 'disabled';
      const input = kind === 'textarea'
        ? `<textarea data-af="${esc(key)}" rows="3" ${dis} ${isNull ? 'disabled' : ''}>${esc(isNull ? '' : val ?? '')}</textarea>`
        : `<input data-af="${esc(key)}" ${kind === 'int' || kind === 'decimal' ? 'type="number" step="any"' : 'type="text"'}
             value="${esc(isNull ? '' : val ?? '')}" placeholder="${isNull ? 'NULL' : ''}" ${dis} ${isNull ? 'disabled' : ''}>`;
      html += `<label class="af-field${changedCls}">
        <span class="af-name">${esc(f.column)} <small>${esc(f.type)}${f.key === 'PRI' ? ' · primary key' : ''}${f.null ? ' · nullable' : ''}</small></span>
        <span class="af-input">${input}
        ${f.null && f.editable ? `<label class="af-null" title="Set NULL"><input type="checkbox" data-afnull="${esc(key)}" ${isNull ? 'checked' : ''}> null</label>` : ''}
        </span></label>`;
    }
  }
  html += `<button id="afSave" class="primary" style="width:100%" ${allFields.edits.size ? '' : 'disabled'}>
      Save ${allFields.edits.size || ''} field change${allFields.edits.size === 1 ? '' : 's'} to store</button>
    <p class="hint">All-fields edits save straight to the database (audit-logged).
    Primary keys can't change — they'd orphan orders and categories.</p></div>`;
  return html;
}

async function loadAllFields(p) {
  if (!unlocked()) return;
  if (String(allFields.productId) === String(p.id) && (allFields.tables || allFields.loading)) return;
  allFields = { productId: p.id, tables: null, edits: new Map(), loading: true, error: '', filter: allFields.filter };
  try {
    const r = state.demo ? ZenxDemo.demoProductFields(p)
      : await api('product_fields', { query: { id: p.id } });
    if (String(allFields.productId) !== String(p.id)) return; // selection moved on
    allFields.tables = r.tables; allFields.loading = false;
  } catch (e) {
    allFields.loading = false;
    allFields.error = /unknown action/i.test(e.message)
      ? 'This store\'s plugin is older — update the zenX Store Manager plugin to v3.2.0 to edit all fields.'
      : 'Could not load fields: ' + e.message;
  }
  if (String(state.selectedProductId) === String(p.id)) renderInspector();
}

function wireAllFields(p) {
  if (!unlocked()) return;
  loadAllFields(p);
  const retry = $('#afRetry');
  if (retry) retry.onclick = () => { allFields.productId = null; allFields.error = ''; renderInspector(); };
  const filter = $('#afFilter');
  if (filter) filter.addEventListener('input', () => {
    allFields.filter = filter.value;
    const pos = filter.selectionStart;
    renderInspector();
    const f2 = $('#afFilter'); if (f2) { f2.focus(); f2.setSelectionRange(pos, pos); }
  });
  const findField = key => {
    for (const t of allFields.tables || [])
      for (const f of t.fields) if (t.table + '.' + f.column === key) return f;
    return null;
  };
  document.querySelectorAll('[data-af]').forEach(inp => {
    const record = () => {
      const f = findField(inp.dataset.af); if (!f) return;
      const value = ZenxHelpers.coerceFieldValue(f.type, inp.value, false);
      const orig = f.value === null ? null : ZenxHelpers.coerceFieldValue(f.type, f.value, false);
      if (String(value) === String(orig)) allFields.edits.delete(inp.dataset.af);
      else allFields.edits.set(inp.dataset.af,
        { table: f.table, column: f.column, type: f.type, value, isNull: false });
      // Light up Save as soon as they type — no need to tab out first.
      const save = $('#afSave');
      if (save) {
        save.disabled = !allFields.edits.size;
        save.textContent = `Save ${allFields.edits.size || ''} field change${allFields.edits.size === 1 ? '' : 's'} to store`;
      }
      const label = inp.closest('.af-field');
      if (label) label.classList.toggle('af-changed', allFields.edits.has(inp.dataset.af));
    };
    inp.addEventListener('input', record);
    inp.addEventListener('change', () => { record(); renderInspector(); });
  });
  document.querySelectorAll('[data-afnull]').forEach(cb => cb.addEventListener('change', () => {
    const f = findField(cb.dataset.afnull); if (!f) return;
    if (cb.checked && f.value !== null)
      allFields.edits.set(cb.dataset.afnull,
        { table: f.table, column: f.column, type: f.type, value: null, isNull: true });
    else if (!cb.checked && f.value === null)
      allFields.edits.set(cb.dataset.afnull,
        { table: f.table, column: f.column, type: f.type, value: '', isNull: false });
    else allFields.edits.delete(cb.dataset.afnull);
    renderInspector();
  }));
  const save = $('#afSave');
  if (save) save.onclick = () => saveAllFields(p).catch(e => status('Save fields failed: ' + e.message));
}

async function saveAllFields(p) {
  const fields = [...allFields.edits.values()].map(e =>
    ({ table: e.table, column: e.column, value: e.isNull ? null : e.value }));
  if (!fields.length) return;
  if (!confirm(`Save ${fields.length} database field change(s) for ${p.model || p.name} straight to the store?`)) return;
  if (state.demo) {
    for (const t of allFields.tables) for (const f of t.fields) {
      const e = allFields.edits.get(t.table + '.' + f.column);
      if (e) f.value = e.isNull ? null : e.value;
    }
    syncProductFromFields(p);
    allFields.edits.clear(); renderProducts(); renderInspector();
    return status(`Demo: ${fields.length} field(s) saved locally for ${p.model || p.name}. Connect a store to save for real.`);
  }
  const r = await api('product_fields_update', { method: 'POST', body: { id: p.id, fields } });
  for (const t of allFields.tables) for (const f of t.fields) {
    const e = allFields.edits.get(t.table + '.' + f.column);
    if (e) f.value = e.isNull ? null : e.value;
  }
  syncProductFromFields(p);
  allFields.edits.clear(); saveCache(); renderProducts(); renderInspector();
  status(`Saved ${r.updated} database field(s) for ${p.model || p.name}.`);
}

// Reflect all-fields edits of the common columns back into the grid row.
function syncProductFromFields(p) {
  const get = (table, column) => {
    for (const t of allFields.tables || []) if (t.table.endsWith(table))
      for (const f of t.fields) if (f.column === column) return f.value;
    return undefined;
  };
  const map = { products_model: 'model', products_price: 'price',
    products_quantity: 'quantity', products_weight: 'weight',
    products_status: 'status', products_image: 'image',
    manufacturers_id: 'manufacturer_id', products_tax_class_id: 'tax_class_id',
    product_is_call: 'call_for_price', product_is_always_free_shipping: 'free_shipping',
    products_is_free_shipping: 'free_shipping', products_virtual: 'virtual' };
  for (const [col, key] of Object.entries(map)) {
    const v = get('products', col);
    if (v !== undefined && v !== null) p[key] = ['model', 'image'].includes(key) ? String(v) : +v;
  }
  const name = get('products_description', 'products_name');
  if (name !== undefined && name !== null) p.name = String(name);
}

function selectProduct(id) {
  state.selectedProductId = id;
  document.querySelectorAll('#grid tbody tr').forEach(tr =>
    tr.classList.toggle('selected', String(tr.dataset.id) === String(id)));
  renderInspector();
}


// ---------- zenX Books ----------
let booksPanes = null;
let booksPreviewItems = [];
let booksProducts = [];
let booksProductsOffset = 0;
let booksProductsTotal = 0;
let booksCostAvailable = true;
const booksCostsChanged = new Map();
const moneyCents = c => (Number(c) < 0 ? '-' : '') + money(Math.abs(Number(c) || 0) / 100);
const booksData = () => state.books;
function booksTable(head, rowsHtml, emptyMsg) {
  return `<div class="gridwrap short"><table><thead><tr>${head.map(h => `<th>${esc(h)}</th>`).join('')}</tr></thead>
    <tbody>${rowsHtml || `<tr><td colspan="${head.length}" class="muted">${esc(emptyMsg || 'Nothing here yet.')}</td></tr>`}</tbody></table></div>`;
}
function recomputeBooksSummary(b) {
  const open = (b.bills || []).filter(x => x.status !== 'paid' && (x.balance_cents || 0) > 0);
  const checks = (b.register || []).filter(x => x.type === 'check' && x.status === 'uncleared');
  const deposits = (b.register || []).filter(x => x.type === 'deposit' && x.status === 'uncleared');
  const today = new Date().toISOString().slice(0, 10);
  const upcoming = open.filter(x => !x.due_date || x.due_date >= today)
    .sort((a, c) => String(a.due_date).localeCompare(String(c.due_date)));
  const overdue = open.filter(x => x.due_date && x.due_date < today);
  b.summary = {
    accounts_total_cents: (b.accounts || []).reduce((s, a) => s + (a.balance_cents || 0), 0),
    open_bills_cents: open.reduce((s, x) => s + (x.balance_cents || 0), 0),
    open_bills_count: open.length,
    uncleared_checks_count: checks.length,
    uncleared_checks_total_cents: checks.reduce((s, x) => s + Math.abs(x.amount_cents || 0), 0),
    uncleared_deposits_count: deposits.length,
    uncleared_deposits_total_cents: deposits.reduce((s, x) => s + Math.abs(x.amount_cents || 0), 0),
    upcoming_bills: upcoming.slice(0, 10).map(x => ({ id: x.id, vendor_name: x.vendor_name,
      invoice_number: x.invoice_number, due_date: x.due_date, balance_cents: x.balance_cents })),
    upcoming_bills_cents: upcoming.reduce((s, x) => s + (x.balance_cents || 0), 0),
    overdue_bills_cents: overdue.reduce((s, x) => s + (x.balance_cents || 0), 0),
    overdue_bills_count: overdue.length
  };
  return b.summary;
}
function buildBooks() {
  const mount = $('#tab-books');
  mount.innerHTML = `
    <div class="toolbar"><strong style="font-size:16px;color:#17365d">📚 zenX Books</strong>
      <span class="muted">Your QuickBooks-style books, inside your store — accounts, bills, register, payroll.</span>
      <span class="spacer" style="flex:1"></span>
      <select id="booksFormat" title="Export format">${FORMAT_OPTS}</select>
      <button id="booksRefresh">↻ Refresh books</button>
    </div>
    <div id="booksMsg"></div>
    <div id="booksCards" class="cards"></div>
    <div id="booksPanesWrap"></div>`;
  booksPanes = subTabs($('#booksPanesWrap'), [
    ['accounts', 'Accounts / Register'], ['vendors', 'Vendors'], ['bills', 'Bills'],
    ['orders', 'Orders → Books'], ['customers', 'Customers sync'],
    ['products', 'Products / Costs'], ['payroll', 'Payroll'], ['mapping', 'Mapping'],
    ['melio', 'Melio Payouts'], ['checks', 'Check Composer']
  ]);
  $('#booksRefresh').onclick = () => refreshBooks().catch(e => status('Books refresh failed: ' + e.message));
}
async function refreshBooks() {
  if (state.demo) { renderBooks(); renderMelio(); renderCheckComposer(); return status('Demo books — connect a store with Zen Books for live numbers.'); }
  state.books = await api('books');
  await refreshConnected();
  saveCache(); renderBooks();
  status(state.books && state.books.available === false
    ? 'Zen Books is not installed on this store yet.'
    : 'zenX Books refreshed from the store.');
}
function booksExport(kind) {
  const b = booksData(); if (!b) return;
  const fmt = $('#booksFormat').value;
  if (kind === 'bills') return exportRows((b.bills || []).map(x => ({ ...x,
    amount: (x.amount_cents || 0) / 100, paid: (x.amount_paid_cents || 0) / 100, balance: (x.balance_cents || 0) / 100 })),
    ['id','vendor_name','invoice_number','bill_date','due_date','amount','paid','balance','status','memo'], fmt, 'zenx-books-bills', 'bills');
  if (kind === 'register') return exportRows((b.register || []).map(x => ({ ...x, amount: (x.amount_cents || 0) / 100 })),
    ['id','account_id','entry_date','type','payee_or_source','memo','amount','check_number','status','source_ref'], fmt, 'zenx-books-register', 'register');
  if (kind === 'vendors') return exportRows((b.vendors || []).map(x => ({ ...x, open_balance: (x.open_cents || 0) / 100 })),
    ['id','name','email','phone','default_category','payee_type','open_balance'], fmt, 'zenx-books-vendors', 'vendors');
}
function renderBooks() {
  if (!booksPanes) return;
  const b = booksData();
  const msg = $('#booksMsg'), cards = $('#booksCards'), wrap = $('#booksPanesWrap');
  if (!b) {
    msg.innerHTML = '<div class="notice">No books loaded yet — Connect / Pull (Zen Books is detected automatically) or load Demo.</div>';
    cards.innerHTML = ''; wrap.hidden = true; return;
  }
  if (b.available === false) {
    msg.innerHTML = `<div class="warn"><strong>Zen Books is not installed on this store.</strong>
      ${esc(b.error || 'Install and enable the Zen Books plugin in Zen Cart admin, then Connect / Pull again.')}
      Your store data is unaffected — this tab lights up as soon as Zen Books is there.</div>`;
    cards.innerHTML = ''; wrap.hidden = true; return;
  }
  msg.innerHTML = state.demo ? '<div class="notice">Demo books — try the Orders → Books wizard, create a bill, edit product costs. Nothing leaves this computer.</div>' : '';
  wrap.hidden = false;
  const s = b.summary || {};
  const unclearedCount = s.uncleared_checks_count ?? s.uncleared_checks ?? 0;
  const unclearedCents = s.uncleared_checks_total_cents ?? s.uncleared_checks_cents ?? 0;
  const upcoming = Array.isArray(s.upcoming_bills) ? s.upcoming_bills : [];
  cards.innerHTML =
    (b.accounts || []).map(a => `<div class="card">
      <div class="v ${a.balance_cents < 0 ? 'neg' : ''}">${moneyCents(a.balance_cents)}</div>
      <div class="k">${esc(a.name)}</div>
      <div class="sub">${esc([a.bank_name, a.account_type, (a.account_last4 || a.last4) ? '••' + (a.account_last4 || a.last4) : ''].filter(Boolean).join(' · '))}</div>
    </div>`).join('') +
    `<div class="card"><div class="v">${moneyCents(s.accounts_total_cents)}</div><div class="k">All accounts</div></div>
     <div class="card"><div class="v">${moneyCents(s.open_bills_cents)}</div><div class="k">Open bills${s.open_bills_count != null ? ' (' + s.open_bills_count + ')' : ''}</div>
       <div class="sub">${s.overdue_bills_count ? s.overdue_bills_count + ' overdue · ' + moneyCents(s.overdue_bills_cents) : 'none overdue'}</div></div>
     <div class="card"><div class="v">${esc(unclearedCount)}</div><div class="k">Uncleared checks</div>
       <div class="sub">${moneyCents(unclearedCents)} outstanding</div></div>
     <div class="card"><div class="v">${moneyCents(s.upcoming_bills_cents ?? upcoming.reduce((t, x) => t + (x.balance_cents || 0), 0))}</div>
       <div class="k">Upcoming bills</div>
       <div class="sub">${upcoming.slice(0, 2).map(x => esc(x.vendor_name + ' ' + moneyCents(x.balance_cents) + (x.due_date ? ' due ' + x.due_date : ''))).join('<br>') || 'nothing due soon'}</div></div>`;
  renderBooksAccounts(b); renderBooksVendors(b); renderBooksBills(b);
  renderBooksOrders(b); renderBooksCustomers(b); renderBooksProducts(b);
  renderBooksPayroll(b); renderBooksMapping(b);
  renderMelio(); renderCheckComposer();
}
function renderBooksAccounts(b) {
  const pane = booksPanes.accounts;
  const keepFilter = pane.querySelector('#bkRegAccount') ? pane.querySelector('#bkRegAccount').value : '';
  const accountName = id => { const a = (b.accounts || []).find(x => String(x.id) === String(id)); return a ? a.name : id; };
  const register = (b.register || []).filter(r => !keepFilter || String(r.account_id) === keepFilter);
  pane.innerHTML = `<h2 class="section">Accounts</h2>` +
    booksTable(['Account','Bank','Type','Last 4','Opening','Balance','Next check'],
      (b.accounts || []).map(a => `<tr><td><strong>${esc(a.name)}</strong></td><td>${esc(a.bank_name)}</td>
        <td>${esc(a.account_type)}</td><td>${esc(a.account_last4 || a.last4 || '')}</td>
        <td class="num">${a.opening_balance_cents != null ? moneyCents(a.opening_balance_cents) : '—'}</td>
        <td class="num ${a.balance_cents < 0 ? 'neg' : ''}"><strong>${moneyCents(a.balance_cents)}</strong></td>
        <td>${esc(a.next_check_number ?? '—')}</td></tr>`).join(''), 'No accounts in Zen Books yet.') +
    `<h2 class="section">Register</h2>
     <div class="toolbar"><select id="bkRegAccount"><option value="">All accounts</option>
       ${(b.accounts || []).map(a => `<option value="${a.id}" ${String(a.id) === keepFilter ? 'selected' : ''}>${esc(a.name)}</option>`).join('')}
       </select><button data-books-export="register">Export register</button>
       <span class="muted">${register.length} entr${register.length === 1 ? 'y' : 'ies'}</span></div>` +
    booksTable(['Date','Account','Type','Payee / source','Memo','Amount','Check #','Status','Source'],
      register.map(r => `<tr><td>${esc(r.entry_date)}</td><td>${esc(accountName(r.account_id))}</td>
        <td>${esc(r.type)}</td><td>${esc(r.payee_or_source)}</td><td>${esc(r.memo)}</td>
        <td class="num ${r.amount_cents < 0 ? 'neg' : ''}">${moneyCents(r.amount_cents)}</td>
        <td>${esc(r.check_number || '')}</td><td>${esc(r.status)}</td><td class="muted">${esc(r.source_ref || '')}</td></tr>`).join(''),
      'No register entries yet — post some orders from the Orders → Books tab.');
  pane.querySelector('#bkRegAccount').onchange = () => renderBooksAccounts(b);
  pane.querySelector('[data-books-export]').onclick = () => booksExport('register');
}
function renderBooksVendors(b) {
  const pane = booksPanes.vendors;
  pane.innerHTML = `<div class="toolbar"><strong>Vendors</strong><span style="flex:1"></span>
      <button data-books-export="vendors">Export vendors</button></div>` +
    booksTable(['Vendor','Email','Phone','Default category','Type','Open balance'],
      (b.vendors || []).map(v => `<tr><td><strong>${esc(v.name)}</strong></td><td>${esc(v.email)}</td>
        <td>${esc(v.phone)}</td><td>${esc(v.default_category)}</td><td>${esc(v.payee_type || 'vendor')}</td>
        <td class="num">${moneyCents(v.open_cents)}</td></tr>`).join(''), 'No vendors yet — create a bill to add the first one.');
  pane.querySelector('[data-books-export]').onclick = () => booksExport('vendors');
}
function renderBooksBills(b) {
  const pane = booksPanes.bills;
  const today = new Date().toISOString().slice(0, 10);
  pane.innerHTML = `
    <div class="addform"><strong>Create bill:</strong>
      <label>Vendor <select id="bkBillVendor"><option value="">— new vendor below —</option>
        ${(b.vendors || []).map(v => `<option value="${v.id}">${esc(v.name)}</option>`).join('')}</select></label>
      <label>New vendor name <input id="bkBillVendorName" placeholder="e.g. Gundlach"></label>
      <label>Invoice # <input id="bkBillInvoice" placeholder="INV123"></label>
      <label>Bill date <input id="bkBillDate" type="date" value="${today}"></label>
      <label>Due date <input id="bkBillDue" type="date"></label>
      <label>Amount $ <input id="bkBillAmount" type="number" step="0.01" min="0" placeholder="0.00"></label>
      <label>Category <input id="bkBillCategory" placeholder="Inventory"></label>
      <label>Memo <input id="bkBillMemo" placeholder="What was it for?"></label>
      <button id="bkBillCreate" class="primary">＋ Create bill</button>
    </div>
    <div class="toolbar"><strong>Bills</strong><span style="flex:1"></span>
      <button data-books-export="bills">Export bills</button></div>` +
    booksTable(['Vendor','Invoice #','Bill date','Due','Amount','Paid','Balance','Status','Memo'],
      (b.bills || []).map(x => `<tr><td><strong>${esc(x.vendor_name)}</strong></td><td>${esc(x.invoice_number)}</td>
        <td>${esc(x.bill_date)}</td><td>${esc(x.due_date)}</td>
        <td class="num">${moneyCents(x.amount_cents)}</td><td class="num">${moneyCents(x.amount_paid_cents)}</td>
        <td class="num"><strong>${moneyCents(x.balance_cents)}</strong></td>
        <td><span class="pill ${x.status === 'paid' ? 'on' : x.status === 'overdue' ? 'off' : 'third'}">${esc(x.status)}</span></td>
        <td>${esc(x.memo)}</td></tr>`).join(''), 'No bills yet.');
  pane.querySelector('[data-books-export]').onclick = () => booksExport('bills');
  pane.querySelector('#bkBillCreate').onclick = () => createBill().catch(e => status('Create bill failed: ' + e.message));
}
async function createBill() {
  const b = booksData();
  const vendorId = $('#bkBillVendor').value;
  const vendorName = $('#bkBillVendorName').value.trim();
  const amount = parseFloat($('#bkBillAmount').value);
  if (!vendorId && !vendorName) return status('Pick a vendor or type a new vendor name.');
  if (!(amount > 0)) return status('Enter a bill amount over $0.');
  const payload = {
    ...(vendorId ? { vendor_id: parseInt(vendorId, 10) } : { vendor_name: vendorName }),
    invoice_number: $('#bkBillInvoice').value.trim(),
    bill_date: $('#bkBillDate').value, due_date: $('#bkBillDue').value,
    amount, memo: $('#bkBillMemo').value.trim(), category: $('#bkBillCategory').value.trim()
  };
  if (state.demo) {
    let vendor = vendorId ? b.vendors.find(v => String(v.id) === vendorId)
      : b.vendors.find(v => v.name.toLowerCase() === vendorName.toLowerCase());
    if (!vendor) {
      vendor = { id: Math.max(0, ...b.vendors.map(v => +v.id || 0)) + 1, name: vendorName,
        email: '', phone: '', default_category: payload.category || 'Inventory', open_cents: 0, payee_type: 'vendor' };
      b.vendors.push(vendor);
    }
    const cents = Math.round(amount * 100);
    b.bills.unshift({ id: Math.max(0, ...b.bills.map(x => +x.id || 0)) + 1, vendor_id: vendor.id,
      vendor_name: vendor.name, invoice_number: payload.invoice_number, bill_date: payload.bill_date,
      due_date: payload.due_date, amount_cents: cents, amount_paid_cents: 0, balance_cents: cents,
      status: 'open', memo: payload.memo });
    vendor.open_cents = (vendor.open_cents || 0) + cents;
    recomputeBooksSummary(b); saveCache(); renderBooks();
    return status(`Demo: bill ${payload.invoice_number || ''} for ${vendor.name} (${money(amount)}) added to the books.`);
  }
  const r = await api('books_create_bill', { method: 'POST', body: payload });
  status(`Bill created in Zen Books (id ${r.bill_id ?? r.id}${r.vendor_created ? ', new vendor added' : ''}). Refreshing…`);
  await refreshBooks().catch(() => {});
}
function renderBooksOrders(b) {
  const pane = booksPanes.orders;
  const accountOpts = sel => (b.accounts || []).map(a =>
    `<option value="${a.id}" ${String(a.id) === String(sel) ? 'selected' : ''}>${esc(a.name)}</option>`).join('');
  pane.innerHTML = `
    <div class="notice"><strong>Record-only:</strong> posting orders writes bookkeeping entries into Zen Books.
      It does not charge cards, move money, or change the orders themselves. Preview first — duplicates already in the books are skipped.</div>
    <div class="addform"><strong>1 · Choose</strong>
      <label>Deposit account <select id="bkOrderAccount">${accountOpts((b.accounts[0] || {}).id)}</select></label>
      <label>Limit <input id="bkOrderLimit" type="number" value="100" min="1" max="1000"></label>
      <span><strong>Order statuses:</strong><br>
      ${state.orderStatuses.length ? state.orderStatuses.map(s =>
        `<label style="flex-direction:row;align-items:center;gap:4px;margin-right:10px">
           <input type="checkbox" class="bk-status" value="${s.id}" ${/delivered|processing/i.test(s.name) ? 'checked' : ''}> ${esc(s.name)}</label>`).join('')
        : '<span class="muted">Pull orders first to list statuses (all statuses will be previewed).</span>'}
      </span>
      <button id="bkPreviewBtn" class="primary">2 · Preview (dry run)</button>
    </div>
    <div id="bkPreviewWrap"></div>`;
  pane.querySelector('#bkPreviewBtn').onclick = () =>
    previewBooksOrders().catch(e => status('Preview failed: ' + e.message));
  renderBooksPreview(b);
}
function renderBooksPreview(b) {
  const wrap = $('#bkPreviewWrap');
  if (!wrap) return;
  if (!booksPreviewItems.length) {
    wrap.innerHTML = '<p class="muted">No preview yet — choose an account and statuses, then Preview. Nothing is written until you post.</p>';
    return;
  }
  const accountOpts = sel => (b.accounts || []).map(a =>
    `<option value="${a.id}" ${String(a.id) === String(sel) ? 'selected' : ''}>${esc(a.name)}</option>`).join('');
  const total = booksPreviewItems.reduce((s, x) => s + (x.total_cents ?? Math.round((+x.total || 0) * 100)), 0);
  wrap.innerHTML = `<div class="toolbar"><strong>3 · Review &amp; post</strong>
      <span class="muted">${booksPreviewItems.length} order(s), ${moneyCents(total)} — untick any you do not want, fix the deposit account per order if needed.</span>
      <span style="flex:1"></span><button id="bkPostBtn" class="primary">Post selected to Books</button></div>` +
    booksTable(['Post','Order','Customer','Email','Date','Status','Total','Payment','Deposit to'],
      booksPreviewItems.map((x, i) => `<tr>
        <td><input type="checkbox" class="bk-post" data-i="${i}" checked></td>
        <td>#${esc(x.id)}</td><td>${esc(x.customer)}</td><td>${esc(x.email)}</td><td>${esc(x.date)}</td>
        <td>${esc(x.status)}</td><td class="num">${moneyCents(x.total_cents ?? Math.round((+x.total || 0) * 100))}</td>
        <td>${esc(x.payment_method)}</td>
        <td><select class="bk-post-account" data-i="${i}">${accountOpts(x.suggested_account_id ?? x.account_id)}</select></td></tr>`).join(''));
  wrap.querySelector('#bkPostBtn').onclick = () =>
    postBooksOrders().catch(e => status('Posting failed: ' + e.message));
}
async function previewBooksOrders() {
  const b = booksData();
  const accountId = parseInt($('#bkOrderAccount').value, 10) || null;
  const statusIds = [...document.querySelectorAll('.bk-status:checked')].map(c => parseInt(c.value, 10));
  const limit = Math.min(1000, Math.max(1, parseInt($('#bkOrderLimit').value, 10) || 100));
  let r;
  if (state.demo) {
    const posted = new Set((b.mapping || []).filter(m => m.entity_type === 'order').map(m => String(m.store_id)));
    const candidates = state.orders.filter(o => !statusIds.length || statusIds.includes(+o.status_id));
    const fresh = candidates.filter(o => !posted.has(String(o.id))).slice(0, limit);
    r = { items: fresh.map(o => ({ id: o.id, customers_id: o.customers_id, customer: o.customer,
        email: o.email, date: o.date, status: o.status, status_id: o.status_id, total: o.total,
        total_cents: Math.round((+o.total || 0) * 100), payment_method: o.payment_method,
        suggested_account_id: /paypal/i.test(o.payment_method || '') ? 2 : accountId })),
      count: fresh.length, duplicates_skipped: candidates.length - fresh.length };
    r.total_cents = r.items.reduce((s, x) => s + x.total_cents, 0);
    r.total = r.total_cents / 100;
  } else {
    r = await api('books_preview_orders', { method: 'POST',
      body: { status_ids: statusIds, account_id: accountId, limit } });
  }
  booksPreviewItems = r.items || [];
  renderBooksPreview(b);
  status(`Preview: ${r.count ?? booksPreviewItems.length} order(s) ready, ${moneyCents(r.total_cents ?? 0)} total` +
    `${r.duplicates_skipped ? `, ${r.duplicates_skipped} already in the books (skipped)` : ''}. Nothing written yet.`);
}
async function postBooksOrders() {
  const b = booksData();
  const items = [...document.querySelectorAll('.bk-post:checked')].map(c => {
    const i = +c.dataset.i;
    const sel = document.querySelector(`.bk-post-account[data-i="${i}"]`);
    return { id: booksPreviewItems[i].id, account_id: parseInt(sel.value, 10),
      _total_cents: booksPreviewItems[i].total_cents ?? Math.round((+booksPreviewItems[i].total || 0) * 100) };
  });
  if (!items.length) return status('Tick at least one previewed order to post.');
  const total = items.reduce((s, x) => s + x._total_cents, 0);
  if (!confirm(`Post ${items.length} order(s) (${moneyCents(total)}) into Zen Books?\n\n` +
      'Record-only: this writes bookkeeping entries. It does not charge cards or move money.')) return;
  if (state.demo) {
    let nextId = Math.max(0, ...(b.register || []).map(r => +r.id || 0)) + 1;
    for (const item of items) {
      const order = state.orders.find(o => String(o.id) === String(item.id)) || {};
      b.register.unshift({ id: nextId++, account_id: item.account_id,
        entry_date: new Date().toISOString().slice(0, 10), type: 'deposit',
        payee_or_source: `Order ${item.id}${order.customer ? ' — ' + order.customer : ''}`,
        memo: 'Store order payment', amount_cents: item._total_cents, check_number: '',
        status: 'uncleared', source_ref: 'order:' + item.id });
      const account = b.accounts.find(a => String(a.id) === String(item.account_id));
      if (account) account.balance_cents += item._total_cents;
      b.mapping.push({ entity_type: 'order', store_id: item.id, books_id: nextId - 1,
        last_sync: new Date().toISOString().slice(0, 16).replace('T', ' ') });
    }
    booksPreviewItems = [];
    recomputeBooksSummary(b); saveCache(); renderBooks();
    return status(`Demo: posted ${items.length} order(s), ${moneyCents(total)}, into the books register.`);
  }
  const r = await api('books_post_orders', { method: 'POST',
    body: { items: items.map(({ id, account_id }) => ({ id, account_id })) } });
  booksPreviewItems = [];
  status(`Posted ${r.posted ?? 0} order(s) to Zen Books (${moneyCents(r.total_cents ?? total)})` +
    `${r.skipped ? `, ${r.skipped} skipped as duplicates` : ''}` +
    `${r.errors && r.errors.length ? '. Errors: ' + r.errors.slice(0, 3).join('; ') : ''}. Refreshing…`);
  await refreshBooks().catch(() => {});
}
function renderBooksCustomers(b) {
  const pane = booksPanes.customers;
  pane.innerHTML = `
    <p class="hint">Sync store customers into Zen Books as customers/payees so deposits and invoices can be matched to people.
      Existing book records are matched, not duplicated (see the Mapping tab).</p>
    <div class="addform"><strong>Sync customers</strong>
      <label>Mode <select id="bkCustMode">
        <option value="create_and_update">Create new + update existing</option>
        <option value="create_only">Create new only</option>
        <option value="update_only">Update existing only</option>
      </select></label>
      <span class="muted">${state.customers.length.toLocaleString()} customer(s) pulled</span>
      <button id="bkCustSync" class="primary">Sync customers to Books</button>
      <span id="bkCustResult"></span>
    </div>`;
  pane.querySelector('#bkCustSync').onclick = () =>
    syncBooksCustomers().catch(e => status('Customer sync failed: ' + e.message));
}
async function syncBooksCustomers() {
  const b = booksData();
  const mode = $('#bkCustMode').value;
  const ids = state.customers.map(c => c.id);
  let r;
  if (state.demo) {
    const mapped = new Set((b.mapping || []).filter(m => m.entity_type === 'customer').map(m => String(m.store_id)));
    const fresh = state.customers.filter(c => !mapped.has(String(c.id)));
    const created = mode === 'update_only' ? 0 : fresh.length;
    const updated = mode === 'create_only' ? 0 : state.customers.length - fresh.length;
    if (mode !== 'update_only') fresh.forEach((c, i) => b.mapping.push({ entity_type: 'customer',
      store_id: c.id, books_id: 100 + i, last_sync: new Date().toISOString().slice(0, 16).replace('T', ' ') }));
    r = { created, updated, skipped: state.customers.length - created - updated };
    saveCache(); renderBooks();
  } else {
    r = await api('books_sync_customers', { method: 'POST', body: { ids, mode } });
    await refreshBooks().catch(() => {});
  }
  const text = `Customers synced: ${r.created ?? 0} created, ${r.updated ?? 0} updated, ${r.skipped ?? 0} skipped.`;
  const el = $('#bkCustResult'); if (el) el.textContent = text;
  status(text);
}
function renderBooksProducts(b) {
  const pane = booksPanes.products;
  pane.innerHTML = `
    <p class="hint">Product costs for margin reporting in Zen Books. Load a page, edit costs, then push — prices on the store are not touched.</p>
    <div class="toolbar">
      <button id="bkProdLoad" class="primary">Load products</button>
      <button id="bkProdPrev" ${booksProductsOffset <= 0 ? 'disabled' : ''}>← Prev 500</button>
      <button id="bkProdNext" ${booksProductsOffset + booksProducts.length >= booksProductsTotal ? 'disabled' : ''}>Next 500 →</button>
      <span class="muted">${booksProducts.length
        ? `${(booksProductsOffset + 1).toLocaleString()}–${(booksProductsOffset + booksProducts.length).toLocaleString()} of ${booksProductsTotal.toLocaleString()}`
        : 'not loaded'}${booksCostAvailable ? '' : ' · this store has no cost field — costs cannot be saved'}</span>
      <span style="flex:1"></span>
      <button id="bkProdPush" class="primary" ${booksCostsChanged.size ? '' : 'disabled'}>
        Push costs${booksCostsChanged.size ? ` (${booksCostsChanged.size})` : ''}</button>
    </div>` +
    booksTable(['ID','Model','Name','Price $','Cost $','Qty','Status'],
      booksProducts.map(p => `<tr><td>${esc(p.id)}</td><td>${esc(p.model)}</td>
        <td class="name">${esc(p.name)}</td><td class="num">${money(p.price)}</td>
        <td><input type="number" step="0.01" min="0" data-cost-id="${esc(p.id)}"
          value="${p.cost == null ? '' : (+p.cost).toFixed(2)}" style="width:100px"></td>
        <td>${esc(p.quantity)}</td><td>${+p.status ? 'Active' : 'Inactive'}</td></tr>`).join(''),
      'Press Load products to fetch prices and costs from the store.');
  pane.querySelector('#bkProdLoad').onclick = () => loadBooksProducts(0).catch(e => status('Load failed: ' + e.message));
  pane.querySelector('#bkProdPrev').onclick = () => loadBooksProducts(Math.max(0, booksProductsOffset - 500)).catch(e => status('Load failed: ' + e.message));
  pane.querySelector('#bkProdNext').onclick = () => loadBooksProducts(booksProductsOffset + 500).catch(e => status('Load failed: ' + e.message));
  pane.querySelector('#bkProdPush').onclick = () => pushBooksCosts().catch(e => status('Push costs failed: ' + e.message));
  pane.querySelectorAll('[data-cost-id]').forEach(inp => inp.addEventListener('change', () => {
    const row = booksProducts.find(p => String(p.id) === inp.dataset.costId);
    if (!row) return;
    row.cost = inp.value === '' ? null : +inp.value;
    booksCostsChanged.set(String(row.id), row);
    inp.closest('tr').classList.add('changed');
    const btn = pane.querySelector('#bkProdPush');
    btn.disabled = false; btn.textContent = `Push costs (${booksCostsChanged.size})`;
  }));
}
async function loadBooksProducts(offset) {
  if (state.demo) {
    booksProductsTotal = state.products.length;
    booksCostAvailable = true;
    booksProducts = state.products.slice(offset, offset + 500).map(p => ({
      id: p.id, model: p.model, name: p.name, price: p.price,
      cost: p._cost ?? Math.round(p.price * 0.65 * 100) / 100,
      quantity: p.quantity, status: p.status }));
  } else {
    const r = await api('books_products', { query: { limit: 500, offset } });
    booksProducts = r.items || [];
    booksProductsTotal = r.total ?? booksProducts.length;
    booksCostAvailable = r.cost_available !== false;
  }
  booksProductsOffset = offset;
  renderBooksProducts(booksData());
  status(`Loaded ${booksProducts.length} product cost row(s) for Zen Books.`);
}
async function pushBooksCosts() {
  const items = [...booksCostsChanged.values()].map(p => ({ id: p.id, cost: p.cost }));
  if (!items.length) return;
  if (!booksCostAvailable) return status('This store has no product cost field, so costs cannot be saved.');
  if (!confirm(`Push ${items.length} product cost(s) to Zen Books? Store prices are not changed.`)) return;
  if (state.demo) {
    items.forEach(item => {
      const p = state.products.find(x => String(x.id) === String(item.id));
      if (p) p._cost = item.cost;
    });
    booksCostsChanged.clear(); saveCache(); renderBooksProducts(booksData());
    return status(`Demo: ${items.length} product cost(s) saved locally.`);
  }
  const r = await api('books_update_costs', { method: 'POST', body: { items } });
  booksCostsChanged.clear();
  renderBooksProducts(booksData());
  status(`Pushed ${r.updated ?? items.length} product cost(s) to Zen Books` +
    `${r.errors && r.errors.length ? '. Errors: ' + r.errors.slice(0, 3).join('; ') : ''}.`);
}
function renderBooksPayroll(b) {
  const pane = booksPanes.payroll;
  const accountName = id => { const a = (b.accounts || []).find(x => String(x.id) === String(id)); return a ? a.name : (id ?? '—'); };
  pane.innerHTML = `<p class="hint">Pay runs from Zen Books (read-only here — run payroll in Zen Cart admin).</p>` +
    booksTable(['Pay date','Period','Frequency','Account','Employees','Gross','Net','Status'],
      (b.pay_runs || []).map(r => `<tr><td>${esc(r.pay_date)}</td>
        <td>${esc(r.period_start)} → ${esc(r.period_end)}</td><td>${esc(r.frequency || '')}</td>
        <td>${esc(accountName(r.account_id))}</td><td>${esc(r.employee_count ?? '—')}</td>
        <td class="num">${r.gross_cents != null ? moneyCents(r.gross_cents) : '—'}</td>
        <td class="num"><strong>${moneyCents(r.net_cents ?? r.total_net_cents ?? 0)}</strong></td>
        <td>${esc(r.status)}</td></tr>`).join(''), 'No pay runs yet.');
}
function renderBooksMapping(b) {
  const pane = booksPanes.mapping;
  pane.innerHTML = `<p class="hint">How store records line up with book records. This is what stops the same order or customer being posted twice.</p>` +
    booksTable(['Type','Store ID','Books ID','Last sync'],
      (b.mapping || []).map(m => `<tr><td>${esc(m.entity_type)}</td><td>${esc(m.store_id)}</td>
        <td>${esc(m.books_id)}</td><td>${esc(m.last_sync || '')}</td></tr>`).join(''),
      'Nothing mapped yet — post orders or sync customers first.');
}


// ---------- Zen Books-connected: Melio Payouts + Check Composer ----------
// Screens for the two standalone plugins that surface inside Zen Books.
// Data comes from the Store Manager plugin API (v3.4.14+ actions melio /
// check_composer). Approve is step-up gated: the 6-digit authenticator
// code is verified server-side in melio_status, no skip, and refused
// until enrolled in admin. Melio drafts/approve/cancel are LOCAL records only —
// nothing is sent to Melio from here, and the API key never leaves the
// store. Check Composer routing/account numbers are typed at print
// time, sent once to render the PDF, cleared from the form immediately,
// and never stored in state, cache or anywhere else.
async function refreshConnected() {
  if (state.demo) { renderMelio(); renderCheckComposer(); return; }
  const grab = async (action, key, label) => {
    try { state[key] = await api(action); }
    catch (e) {
      state[key] = { ok: true, available: false,
        error: label + ' needs Store Manager plugin v3.4.14 or newer on the store (' + e.message + ').' };
    }
  };
  await grab('melio', 'melio', 'Melio Payouts');
  await grab('check_composer', 'checkComposer', 'Check Composer');
  saveCache(); renderMelio(); renderCheckComposer();
}
function connectedUnavailable(pane, data, label) {
  if (!data) {
    pane.innerHTML = '<div class="notice">No ' + label + ' data yet — Connect / Pull or Refresh books.</div>';
    return true;
  }
  if (data.available === false) {
    pane.innerHTML = '<div class="warn"><strong>' + label + ' is not available on this store.</strong> '
      + esc(data.error || '') + '</div>';
    return true;
  }
  return false;
}
const pillFor = s => `<span class="pill ${['paid','cleared','approved'].includes(s) ? 'on'
  : ['failed','returned','cancelled','voided'].includes(s) ? 'off' : 'third'}">${esc(s)}</span>`;

function renderMelio() {
  if (!booksPanes || !booksPanes.melio) return;
  const pane = booksPanes.melio;
  const m = state.melio;
  if (connectedUnavailable(pane, m, 'zenX Melio Payouts')) return;
  const s = m.settings || {}, c = m.counts || {};
  const draftedBills = new Set((m.payments || [])
    .filter(p => ['draft','approved','sent','processing'].includes(p.status))
    .map(p => String(p.bill_id)));
  pane.innerHTML =
    `<div class="notice"><strong>Melio Payouts ${esc(m.version || '')}</strong> — pay Zen Books bills by ACH through Melio.
      Drafts here are <strong>local records only: nothing is sent</strong> until Melio API access is connected in
      Zen Cart admin (Tools → zenX Melio Payouts → Settings). The API key is entered there only and never shows here.</div>
     <div class="${state.security && state.security.stepup_enrolled ? 'notice' : 'warn'}">${esc(melioStepUpNotice(state.security))}</div>
     <div class="cards">
       <div class="card"><div class="v">${s.enabled === '1' ? 'On' : 'Off'}</div><div class="k">Melio enabled</div>
         <div class="sub">${esc(s.environment || 'sandbox')} · rail ${esc(s.default_rail || 'ach')}</div></div>
       <div class="card"><div class="v">${s.api_key_set ? 'Set' : 'Not set'}</div><div class="k">API key (admin only)</div>
         <div class="sub">webhook secret ${s.webhook_secret_set ? 'set' : 'not set'}</div></div>
       <div class="card"><div class="v">${esc(c.open_bills ?? (m.open_bills || []).length)}</div><div class="k">Open bills</div></div>
       <div class="card"><div class="v">${esc(c.draft || 0)} / ${esc(c.approved || 0)}</div><div class="k">Drafts / approved</div>
         <div class="sub">${esc(c.paid || 0)} paid · ${esc(c.failed || 0)} failed</div></div>
     </div>
     <h2 class="section">Open bills → save draft &amp; pause</h2>` +
    booksTable(['Vendor','Invoice #','Due','Balance','Rail',''],
      (m.open_bills || []).map(b => `<tr><td><strong>${esc(b.vendor_name)}</strong></td>
        <td>${esc(b.invoice_number)}</td><td>${esc(b.due_date || '')}</td>
        <td class="num"><strong>${moneyCents(b.balance_cents)}</strong></td>
        <td><select data-melio-rail="${esc(b.bill_id)}">
          ${['ach','fast_ach','rtp','check','wire'].map(r =>
            `<option value="${r}" ${r === (s.default_rail || 'ach') ? 'selected' : ''}>${r.replace('_',' ').toUpperCase()}</option>`).join('')}
          </select></td>
        <td>${draftedBills.has(String(b.bill_id))
          ? '<span class="muted">draft exists</span>'
          : `<button data-melio-draft="${esc(b.bill_id)}">Save draft &amp; pause</button>`}</td></tr>`).join(''),
      'No open bills in Zen Books.') +
    `<h2 class="section">Melio payments — paused drafts, resume here (Approve / Cancel)</h2>` +
    booksTable(['#','Vendor','Invoice #','Amount','Rail','Status','Created by',''],
      (m.payments || []).map(p => `<tr><td>${esc(p.payment_id)}</td>
        <td><strong>${esc(p.vendor_name)}</strong></td><td>${esc(p.invoice_number)}</td>
        <td class="num"><strong>${moneyCents(p.amount_cents)}</strong></td>
        <td>${esc(String(p.rail || '').replace('_',' ').toUpperCase())}</td>
        <td>${pillFor(p.status)}</td><td>${esc(p.created_by || '')}</td>
        <td>${p.status === 'draft'
            ? `<button data-melio-approve="${esc(p.payment_id)}">Approve (step-up code)</button>
               <button data-melio-cancel="${esc(p.payment_id)}">Cancel</button>`
            : p.status === 'approved'
            ? `<button data-melio-cancel="${esc(p.payment_id)}">Cancel</button>
               <span class="muted">approved — send stays in admin until Melio is connected</span>`
            : ''}</td></tr>`).join(''),
      'No paused Melio drafts — save one from an open bill above; it waits here until you Approve or Cancel. No bank numbers are stored.') +
    ((m.audit || []).length
      ? `<h2 class="section">Recent activity</h2>` + booksTable(['When','Who','Action','Detail'],
          m.audit.slice(0, 15).map(a => `<tr><td>${esc(a.created_at)}</td><td>${esc(a.admin_name)}</td>
            <td>${esc(a.action)}</td><td>${esc(a.detail)}</td></tr>`).join(''), '')
      : '');
  pane.querySelectorAll('[data-melio-draft]').forEach(btn => btn.onclick = () =>
    melioDraft(btn.dataset.melioDraft).catch(e => status('Melio draft failed: ' + e.message)));
  pane.querySelectorAll('[data-melio-approve]').forEach(btn => btn.onclick = () =>
    melioStatus(btn.dataset.melioApprove, 'approved').catch(e => status('Approve failed: ' + e.message)));
  pane.querySelectorAll('[data-melio-cancel]').forEach(btn => btn.onclick = () => {
    if (confirm('Cancel this local Melio draft? Nothing was sent to Melio.'))
      melioStatus(btn.dataset.melioCancel, 'cancelled').catch(e => status('Cancel failed: ' + e.message));
  });
}
async function melioDraft(billId) {
  const railSel = booksPanes.melio.querySelector(`[data-melio-rail="${billId}"]`);
  const rail = railSel ? railSel.value : 'ach';
  if (state.demo) {
    const m = state.melio, b = (m.open_bills || []).find(x => String(x.bill_id) === String(billId));
    if (!b) return status('Demo: bill not found.');
    const id = Math.max(0, ...(m.payments || []).map(p => +p.payment_id || 0)) + 1;
    m.payments.unshift({ payment_id: id, bill_id: b.bill_id, vendor_id: b.vendor_id,
      vendor_name: b.vendor_name, invoice_number: b.invoice_number,
      amount_cents: b.balance_cents, rail, status: 'draft', created_by: 'Demo' });
    m.counts.draft = (m.counts.draft || 0) + 1;
    saveCache(); renderMelio();
    return status('Demo: local Melio draft #' + id + ' created — nothing sent.');
  }
  const r = await api('melio_draft', { method: 'POST', body: { bill_id: +billId, rail } });
  status('Local Melio draft #' + r.payment_id + ' created — nothing sent to Melio. Refreshing…');
  await refreshConnected();
}
async function melioStatus(paymentId, newStatus) {
  // Step-up gate: approving always requires the 6-digit authenticator
  // code. This prompt is the UX half only — the store verifies the
  // code server-side (melio_status) and refuses without it, so a
  // modified client cannot skip it. Cancelling needs no code.
  let stepupCode = '';
  if (newStatus === 'approved') {
    const entered = prompt('Approve Melio payment #' + paymentId
      + ' — enter the 6-digit authenticator (step-up) code. There is no skip;'
      + ' one code approves one payment:');
    if (entered === null) return status('Approve cancelled — no code entered, nothing approved.');
    stepupCode = normalizeStepUpCode(entered);
    if (!isStepUpCode(stepupCode)) {
      return status('Approve refused: enter the current 6-digit authenticator code. Nothing was approved.');
    }
  }
  if (state.demo) {
    const p = (state.melio.payments || []).find(x => String(x.payment_id) === String(paymentId));
    if (p) p.status = newStatus;
    saveCache(); renderMelio();
    return status('Demo: Melio draft #' + paymentId + ' → ' + newStatus
      + (newStatus === 'approved' ? ' (demo step-up code accepted locally; a real store verifies it server-side)' : ' (local only)') + '.');
  }
  await api('melio_status', { method: 'POST',
    body: { payment_id: +paymentId, status: newStatus, stepup_code: stepupCode } });
  status('Melio draft #' + paymentId + ' → ' + newStatus + ' (local only, nothing sent). Refreshing…');
  await refreshConnected();
}

function renderCheckComposer() {
  if (!booksPanes || !booksPanes.checks) return;
  const pane = booksPanes.checks;
  const cc = state.checkComposer;
  if (connectedUnavailable(pane, cc, 'zenX Check Composer')) return;
  const s = cc.settings || {}, c = cc.counts || {};
  const today = new Date().toISOString().slice(0, 10);
  pane.innerHTML =
    `<div class="notice"><strong>Check Composer</strong> — print a remotely created check draft for a customer
      check payment, deposit it, and mark it cleared when funds actually clear (that releases the order).
      Routing/account numbers are typed at print time only and are <strong>never saved</strong> — not here, not on the store.</div>
     <div class="cards">
       <div class="card"><div class="v">${esc(c.awaiting || 0)}</div><div class="k">Awaiting check payment</div></div>
       <div class="card"><div class="v">${esc(c.printed || 0)}</div><div class="k">Printed, not deposited</div></div>
       <div class="card"><div class="v">${esc(c.deposited || 0)}</div><div class="k">Deposited, clearing</div></div>
       <div class="card"><div class="v">${esc(c.cleared || 0)}</div><div class="k">Cleared</div>
         <div class="sub">${esc(c.returned || 0)} returned · ${esc(c.voided || 0)} voided</div></div>
     </div>
     <h2 class="section">Queue — orders awaiting check payment</h2>` +
    booksTable(['Order','Customer','Total','Placed','Draft',''],
      (cc.awaiting || []).map(o => `<tr><td><strong>#${esc(o.orders_id)}</strong></td>
        <td>${esc(o.customers_name)}</td><td class="num"><strong>${money(o.order_total)}</strong></td>
        <td>${esc(String(o.date_purchased || '').slice(0, 10))}</td>
        <td>${o.draft_number ? '#' + esc(o.draft_number) + ' ' + pillFor(o.draft_status) : '<span class="muted">none yet</span>'}</td>
        <td><button data-cc-print-for="${esc(o.orders_id)}">Print draft…</button></td></tr>`).join(''),
      'No orders are awaiting check payment.') +
    ((cc.paused || []).length
      ? `<h2 class="section">Paused drafts — resume when ready</h2>
         <p class="hint">Saved during an interruption. Bank numbers were <strong>not</strong> saved — on resume retype check number/routing/account/fraction from the voided check and re-tick the confirmations.</p>` +
        booksTable(['Customer','Order','Payee','Amount','Saved',''],
          cc.paused.map(sv => `<tr><td><strong>${esc(sv.customer_name)}</strong></td>
            <td>${+sv.orders_id ? '#' + esc(sv.orders_id) : '—'}</td><td>${esc(sv.payee_name)}</td>
            <td class="num"><strong>${money(sv.amount)}</strong></td>
            <td>${esc(String(sv.last_modified || sv.date_added || '').slice(0, 16))}<div class="muted">${esc(sv.saved_by || '')}</div></td>
            <td><button data-cc-resume="${esc(sv.saved_id)}">Resume</button>
                <button data-cc-delpaused="${esc(sv.saved_id)}">Delete</button></td></tr>`).join(''), '')
      : '') +
    `<h2 class="section" id="ccPrintHead">Print draft</h2>
     <h3 class="section">Client / Payor</h3>
     <div class="addform">
       <label>Order # <input id="ccOrderId" type="number" min="0" placeholder="0 = manual"></label>
       <label>Name <input id="ccCustomer" list="ccClients" placeholder="Name on the voided check"></label>
       <datalist id="ccClients">${(cc.clients || []).map(x => `<option value="${esc(x.name)}">`).join('')}</datalist>
       <label>Address <input id="ccAddress" placeholder="Street address"></label>
       <label>City <input id="ccCity"></label>
       <label>State <input id="ccState"></label>
       <label>ZIP <input id="ccZip"></label>
       <label>Phone <input id="ccPhone"></label>
     </div>
     <h3 class="section">Bank</h3>
     <div class="addform">
       <label>Bank name <input id="ccBank" list="ccBanks" placeholder="Bank name"></label>
       <datalist id="ccBanks">${(cc.banks || []).map(x => `<option value="${esc(x.name)}">`).join('')}</datalist>
       <label>Address <input id="ccBankAddress"></label>
       <label>City <input id="ccBankCity"></label>
       <label>State <input id="ccBankState"></label>
       <label>ZIP <input id="ccBankZip"></label>
       <label>Phone <input id="ccBankPhone"></label>
       <label>Fraction number <input id="ccFraction" autocomplete="off" spellcheck="false" placeholder="e.g. 63-1234/5678 — top right of voided check, never saved"></label>
     </div>
     <h3 class="section">Check</h3>
     <div class="addform">
       <label>Payee <input id="ccPayee" value="${esc(s.payee_name || '')}" placeholder="Payable to"></label>
       <label>Check # <input id="ccCheckNumber" inputmode="numeric" autocomplete="off" spellcheck="false" placeholder="Top right of voided check — prints top right + MICR serial, never saved"></label>
       <label>Date <input id="ccDate" type="date" value="${today}"></label>
       <label>Amount $ <input id="ccAmount" type="number" step="0.01" min="0" placeholder="0.00"></label>
       <label>Memo <input id="ccMemo" placeholder="Order #…"></label>
       <label>Routing number <input id="ccRouting" inputmode="numeric" autocomplete="off" spellcheck="false" placeholder="9 digits — never saved"></label>
       <label>Account number <input id="ccAccount" type="password" inputmode="numeric" autocomplete="new-password" spellcheck="false" placeholder="Masked — never saved"></label>
       <label>Signature line (not required) <input id="ccSignature" value="${esc(s.signature_text || 'Authorized by account holder - no signature required')}"></label>
       <label>Indemnification <input id="ccIndemnification" value="${esc(s.indemnification_text || '')}"></label>
       <label><input type="checkbox" id="ccConfirmAuth"> Signed authorization received</label>
       <label><input type="checkbox" id="ccConfirmVoided"> Voided check / name match checked</label>
       <label><input type="checkbox" id="ccConfirmAmount"> Amount matches authorization</label>
       <label><input type="checkbox" id="ccConfirmDiff"> Amount differs from order total (intended)</label>
       <label><input type="checkbox" id="ccReprint"> Reprint (first draft destroyed)</label>
       <label>Reprint reason <input id="ccReprintReason" placeholder="e.g. printer jam"></label>
       <label><input type="checkbox" id="ccConfirmDestroyed"> First draft destroyed/voided</label>
       <button id="ccSavePaused">Save draft &amp; pause</button>
       <button id="ccPreview">Preview (sample numbers)</button>
       <button id="ccCalibration">Calibration sheet</button>
       <button id="ccPrint" class="primary">Print draft PDF</button>
     </div>
     <p class="hint">Interrupted by a customer? <strong>Save draft &amp; pause</strong> keeps this form on the store (never bank numbers) — resume it here or in Zen Cart admin. Print on blank check stock at 100% / Actual size. Run the calibration sheet first on a new printer.
       Preview uses sample bank numbers only. Bank fields clear as soon as you print.</p>
     <h2 class="section">Tracking</h2>` +
    booksTable(['Draft','Order','Customer','Payee','Amount','Status','Printed',''],
      (cc.drafts || []).map(d => `<tr><td><strong>#${esc(d.draft_number)}</strong></td>
        <td>${+d.orders_id ? '#' + esc(d.orders_id) : '—'}</td><td>${esc(d.customer_name)}</td>
        <td>${esc(d.payee_name)}</td><td class="num"><strong>${money(d.amount)}</strong></td>
        <td>${pillFor(d.status)}${d.status === 'deposited' && d.expected_clear_date
          ? '<div class="muted">expected clear ' + esc(d.expected_clear_date) + '</div>' : ''}</td>
        <td>${esc(String(d.printed_at || '').slice(0, 16))}<div class="muted">${esc(d.printed_by || '')}</div></td>
        <td>${d.status === 'printed'
            ? `<button data-cc-trans="deposit" data-cc-id="${esc(d.draft_id)}" data-cc-num="${esc(d.draft_number)}">Mark deposited</button>
               <button data-cc-trans="void" data-cc-id="${esc(d.draft_id)}" data-cc-num="${esc(d.draft_number)}">Void</button>`
            : d.status === 'deposited'
            ? `<button data-cc-trans="clear" data-cc-id="${esc(d.draft_id)}" data-cc-num="${esc(d.draft_number)}">Mark cleared</button>
               <button data-cc-trans="return" data-cc-id="${esc(d.draft_id)}" data-cc-num="${esc(d.draft_number)}">Mark returned</button>`
            : d.status === 'cleared'
            ? `<button data-cc-trans="return" data-cc-id="${esc(d.draft_id)}" data-cc-num="${esc(d.draft_number)}">Mark returned</button>`
            : ''}</td></tr>`).join(''),
      'No drafts printed yet.') +
    ((cc.recurring || []).length
      ? `<h2 class="section">Recurring schedules</h2>` + booksTable(['Client','Payee','Amount','Frequency','Next due','Active'],
          cc.recurring.map(r => `<tr><td>${esc(r.client_name)}</td><td>${esc(r.payee_name)}</td>
            <td class="num">${money(r.amount)}</td><td>${esc(r.frequency)}</td>
            <td>${esc(r.next_due || '')}</td><td>${+r.active ? 'yes' : 'no'}</td></tr>`).join(''), '')
      : '');
  pane.querySelectorAll('[data-cc-print-for]').forEach(btn => btn.onclick = () => {
    const o = (cc.awaiting || []).find(x => String(x.orders_id) === btn.dataset.ccPrintFor);
    if (!o) return;
    pane.querySelector('#ccOrderId').value = o.orders_id;
    pane.querySelector('#ccCustomer').value = o.customers_name || '';
    pane.querySelector('#ccAmount').value = Number(o.order_total || 0).toFixed(2);
    pane.querySelector('#ccMemo').value = 'Order #' + o.orders_id;
    if (o.draft_number) pane.querySelector('#ccReprint').checked = true;
    pane.querySelector('#ccPrintHead').scrollIntoView({ behavior: 'smooth' });
    status('Print form filled for order #' + o.orders_id + ' — type check number/routing/account/fraction from the voided check, tick confirmations, Print draft PDF.');
  });
  pane.querySelectorAll('[data-cc-resume]').forEach(btn => btn.onclick = () => {
    const sv = (cc.paused || []).find(x => String(x.saved_id) === btn.dataset.ccResume);
    if (!sv) return;
    pane.dataset.ccSavedId = sv.saved_id;
    pane.querySelector('#ccOrderId').value = sv.orders_id || 0;
    pane.querySelector('#ccCustomer').value = sv.customer_name || '';
    pane.querySelector('#ccAddress').value = String(sv.customer_address || '').replace(/\n/g, ', ');
    pane.querySelector('#ccCity').value = sv.customer_city || '';
    pane.querySelector('#ccState').value = sv.customer_state || '';
    pane.querySelector('#ccZip').value = sv.customer_postcode || '';
    pane.querySelector('#ccPhone').value = sv.customer_phone || '';
    pane.querySelector('#ccPayee').value = sv.payee_name || '';
    pane.querySelector('#ccAmount').value = Number(sv.amount || 0).toFixed(2);
    pane.querySelector('#ccMemo').value = sv.memo || '';
    pane.querySelector('#ccBank').value = sv.bank_name || '';
    pane.querySelector('#ccBankAddress').value = sv.bank_address || '';
    pane.querySelector('#ccBankCity').value = sv.bank_city || '';
    pane.querySelector('#ccBankState').value = sv.bank_state || '';
    pane.querySelector('#ccBankZip').value = sv.bank_postcode || '';
    pane.querySelector('#ccBankPhone').value = sv.bank_phone || '';
    if (sv.signature_text) pane.querySelector('#ccSignature').value = sv.signature_text;
    if (sv.indemnification_text) pane.querySelector('#ccIndemnification').value = sv.indemnification_text;
    if (sv.draft_date) pane.querySelector('#ccDate').value = sv.draft_date;
    pane.querySelector('#ccCheckNumber').value = '';
    pane.querySelector('#ccFraction').value = '';
    pane.querySelector('#ccRouting').value = '';
    pane.querySelector('#ccAccount').value = '';
    ['#ccConfirmAuth','#ccConfirmVoided','#ccConfirmAmount'].forEach(id => pane.querySelector(id).checked = false);
    pane.querySelector('#ccPrintHead').scrollIntoView({ behavior: 'smooth' });
    status('Resumed paused draft for ' + sv.customer_name + ' — retype check number/routing/account/fraction from the voided check and re-tick confirmations.');
  });
  pane.querySelectorAll('[data-cc-delpaused]').forEach(btn => btn.onclick = async () => {
    if (!confirm('Delete this paused draft?')) return;
    await api('check_print', { method: 'POST', body: { mode: 'delete_paused', saved_id: +btn.dataset.ccDelpaused } });
    status('Paused draft deleted.'); await refreshConnected();
  });
  pane.querySelector('#ccSavePaused').onclick = () =>
    checkPrint('save_paused').catch(e => status('Save draft failed: ' + e.message));
  pane.querySelector('#ccPreview').onclick = () =>
    checkPrint('preview').catch(e => status('Preview failed: ' + e.message));
  pane.querySelector('#ccCalibration').onclick = () =>
    checkPrint('calibration').catch(e => status('Calibration failed: ' + e.message));
  pane.querySelector('#ccPrint').onclick = () => {
    if (confirm('Print this draft now? A draft number will be claimed and the PDF saved for printing. Bank numbers are not saved.'))
      checkPrint('print').catch(e => status('Print failed: ' + e.message));
  };
  pane.querySelectorAll('[data-cc-trans]').forEach(btn => btn.onclick = () =>
    checkTransition(btn.dataset.ccId, btn.dataset.ccTrans, btn.dataset.ccNum)
      .catch(e => status('Tracking update failed: ' + e.message)));
}
async function checkPrint(mode) {
  const pane = booksPanes.checks;
  const val = id => pane.querySelector(id).value.trim();
  const tick = id => pane.querySelector(id).checked;
  const body = { mode, saved_id: +(pane.dataset.ccSavedId || 0),
    orders_id: +val('#ccOrderId') || 0,
    customer_name: val('#ccCustomer'), customer_address: val('#ccAddress'),
    customer_city: val('#ccCity'), customer_state: val('#ccState'),
    customer_postcode: val('#ccZip'), customer_phone: val('#ccPhone'),
    payee_name: val('#ccPayee'), amount: val('#ccAmount'), memo: val('#ccMemo'),
    bank_name: val('#ccBank'), bank_address: val('#ccBankAddress'),
    bank_city: val('#ccBankCity'), bank_state: val('#ccBankState'),
    bank_postcode: val('#ccBankZip'), bank_phone: val('#ccBankPhone'),
    customer_check_number: val('#ccCheckNumber'), fraction_number: val('#ccFraction'), draft_date: val('#ccDate'),
    signature_text: val('#ccSignature'), indemnification_text: val('#ccIndemnification'),
    confirm_authorization: tick('#ccConfirmAuth') ? 1 : 0,
    confirm_voided: tick('#ccConfirmVoided') ? 1 : 0,
    confirm_amount: tick('#ccConfirmAmount') ? 1 : 0,
    confirm_amount_diff: tick('#ccConfirmDiff') ? 1 : 0,
    reprint: tick('#ccReprint') ? 1 : 0,
    reprint_reason: val('#ccReprintReason'),
    confirm_destroyed: tick('#ccConfirmDestroyed') ? 1 : 0 };
  if (mode === 'print') {
    body.routing_number = val('#ccRouting');
    body.account_number = val('#ccAccount');
  }
  // Bank fields clear immediately, whatever happens next.
  pane.querySelector('#ccCheckNumber').value = '';
  pane.querySelector('#ccFraction').value = '';
  pane.querySelector('#ccRouting').value = '';
  pane.querySelector('#ccAccount').value = '';
  if (state.demo) {
    if (mode === 'print') {
      const cc = state.checkComposer;
      const num = Math.max(1000, ...(cc.drafts || []).map(d => +d.draft_number || 0)) + 1;
      cc.drafts.unshift({ draft_id: num, draft_number: num, orders_id: body.orders_id,
        customer_name: body.customer_name, payee_name: body.payee_name,
        amount: body.amount, status: 'printed', printed_at: new Date().toISOString().slice(0, 16).replace('T', ' '),
        printed_by: 'Demo' });
      cc.counts.printed = (cc.counts.printed || 0) + 1;
      saveCache(); renderCheckComposer();
      return status('Demo: draft #' + num + ' claimed (no PDF in demo — connect a store to print for real). Bank fields cleared.');
    }
    return status('Demo: ' + mode + ' PDF needs a connected store.');
  }
  const r = await api('check_print', { method: 'POST', body });
  if (mode === 'save_paused') {
    pane.dataset.ccSavedId = '';
    status('Paused draft saved for ' + (r.saved ? r.saved.customer_name : body.customer_name)
      + ' — bank numbers were NOT saved. Resume it from Paused drafts here or in Zen Cart admin.');
    await refreshConnected();
    return;
  }
  const path = await window.zenx.saveFile({ defaultName: r.filename,
    encoding: 'base64', content: r.pdf_base64 });
  status(path
    ? (mode === 'print'
        ? 'Draft #' + (r.draft ? r.draft.draft_number : '') + ' PDF saved to ' + path + ' — print it on blank check stock at 100%, then Mark deposited in Tracking.'
        : r.filename + ' saved to ' + path + '.')
    : 'Save cancelled — ' + (mode === 'print'
        ? 'the draft number was still claimed; use Tracking / reprint if the paper copy is lost.'
        : 'nothing printed.'));
  if (mode === 'print') await refreshConnected();
}
async function checkTransition(draftId, action, draftNumber) {
  const fields = {};
  if (action === 'deposit') {
    const channel = prompt('Deposit channel for draft #' + draftNumber + ' (e.g. branch, remote deposit):', 'branch');
    if (channel === null) return;
    fields.channel = channel;
  } else if (action === 'clear') {
    if (!confirm('Funds for draft #' + draftNumber + ' have CLEARED (not just deposited)? This releases the order.')) return;
  } else if (action === 'return') {
    const reason = prompt('Why was draft #' + draftNumber + ' returned by the bank?', '');
    if (reason === null) return;
    fields.reason = reason;
    const fee = prompt('Returned fee $:', '35.00');
    if (fee === null) return;
    fields.fee = fee;
  } else if (action === 'void') {
    if (!confirm('Void draft #' + draftNumber + '? Destroy the paper draft.')) return;
    const reason = prompt('Void reason:', '');
    if (reason === null) return;
    fields.reason = reason;
  }
  if (state.demo) {
    const d = (state.checkComposer.drafts || []).find(x => String(x.draft_id) === String(draftId));
    if (d) d.status = { deposit: 'deposited', clear: 'cleared', return: 'returned', void: 'voided' }[action] || d.status;
    saveCache(); renderCheckComposer();
    return status('Demo: draft #' + draftNumber + ' → ' + (d ? d.status : action) + '.');
  }
  const r = await api('check_transition', { method: 'POST',
    body: { draft_id: +draftId, action, ...fields } });
  status('Draft #' + draftNumber + ' marked ' + (r.draft ? r.draft.status : action) + '. Refreshing…');
  await refreshConnected();
  await refreshBooks().catch(() => {});
}

// ---------- plugins ----------
let pluginFilter = 'all';
let pluginSearch = '';
function pluginSummaryComputed() {
  // Recompute from the (normalized) list when we have it: older plugins
  // counted every installed module as a core module in their summary.
  if (!(state.plugins || []).length &&
      state.pluginSummary && state.pluginSummary.total != null) return state.pluginSummary;
  const items = state.plugins || [];
  const isEnabled = p => /enabled|active|on|1|true/i.test(String(p.status));
  return { total: items.length, enabled: items.filter(isEnabled).length,
    zenx: items.filter(p => p.type === 'zenX').length,
    third_party: items.filter(p => p.type === 'third-party').length,
    core_modules: items.filter(p => p.type === 'core-module').length };
}
function normalizePluginList(items) {
  // Rename-era keys + classification fix (helpers.js): jns_house_credit
  // and friends are zenX, only stock module codes are core, the rest
  // third-party — even when an older plugin labelled them all core.
  return ZenxHelpers.normalizePluginList(items);
}
let pluginsRefreshing = false;
async function refreshPlugins() {
  if (state.demo || pluginsRefreshing) return;
  if (!$('#storeUrl').value.trim() || !$('#token').value.trim()) return;
  pluginsRefreshing = true;
  try {
    const r = await api('plugins');
    state.plugins = normalizePluginList(r.items || []);
    if (r.summary) state.pluginSummary = r.summary;
    if (r.features) state.pluginFeatures = r.features;
    saveCache(); renderPlugins();
    const ps = pluginSummaryComputed();
    status(`Plugins refreshed: ${ps.total} detected (${ps.zenx} zenX, ${ps.third_party} third-party).`);
  } catch (e) { status('Plugin refresh failed: ' + e.message); }
  finally { pluginsRefreshing = false; }
}
function buildPlugins() {
  const mount = $('#tab-plugins');
  mount.innerHTML = `
    <div class="toolbar"><strong style="font-size:16px;color:#17365d">🧩 Installed plugins</strong>
      <span class="muted">Detected on connect — zenX, third-party and core modules.</span><button id="pluginRefresh">↻ Refresh</button></div>
    <div id="pluginCards" class="cards"></div>
    <div id="pluginFeatures" class="chips"></div>
    <div class="toolbar" id="pluginToolbar">
      ${[['all','All'],['zenX','zenX'],['third-party','Third-party'],['core-module','Core modules'],
         ['enabled','Enabled'],['disabled','Disabled']]
        .map(([k, label]) => `<button class="chip ${k === 'all' ? 'active' : ''}" data-plugin-filter="${k}">${label}</button>`).join('')}
      <input id="pluginSearch" class="grow" placeholder="Search plugins…" style="flex:1;min-width:180px">
      <select id="pluginFormat" title="Export format">${FORMAT_OPTS}</select>
      <button id="pluginExport">Export</button>
    </div>
    <div id="pluginBody"></div>`;
  mount.querySelectorAll('[data-plugin-filter]').forEach(btn => btn.onclick = () => {
    pluginFilter = btn.dataset.pluginFilter;
    mount.querySelectorAll('[data-plugin-filter]').forEach(x =>
      x.classList.toggle('active', x === btn));
    renderPlugins();
  });
  mount.querySelector('#pluginSearch').addEventListener('input', e => {
    pluginSearch = e.target.value.trim().toLowerCase();
    renderPlugins();
  });
  mount.querySelector('#pluginRefresh').onclick = () => refreshPlugins();
  mount.querySelector('#pluginExport').onclick = () => {
    if (!unlocked()) return upgradeMsg('The full plugin list and export');
    exportRows(filteredPlugins(), ['id','name','version','type','status','source','author','description'],
      $('#pluginFormat').value, 'zenx-plugins', 'plugins');
  };
}
function filteredPlugins() {
  const isEnabled = p => /enabled|active|on|1|true/i.test(String(p.status));
  return (state.plugins || []).filter(p =>
    (pluginFilter === 'all' ||
     (pluginFilter === 'enabled' && isEnabled(p)) ||
     (pluginFilter === 'disabled' && !isEnabled(p)) ||
     p.type === pluginFilter) &&
    (!pluginSearch || `${p.name} ${p.id} ${p.author || ''} ${p.description || ''}`.toLowerCase().includes(pluginSearch)));
}
function cleanPluginDesc(d) {
  // Descriptions can carry raw HTML/entities (e.g. AuthorizeNetAccept's
  // settings-button markup) — show plain text only, capped.
  let t = String(d ?? '')
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"')
    .replace(/&#0?39;|&apos;/g, "'").replace(/&amp;/g, '&')
    .replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
  return t.length > 220 ? t.slice(0, 217) + '…' : t;
}
function renderPlugins() {
  const cards = $('#pluginCards');
  if (!cards) return;
  const s = pluginSummaryComputed();
  const f = state.pluginFeatures || {};
  const booksDetected = f.zen_books != null ? !!f.zen_books
    : (state.books ? state.books.available !== false : false);
  cards.innerHTML = `
    <div class="card"><div class="v">${esc(s.total ?? 0)}</div><div class="k">Plugins detected</div></div>
    <div class="card"><div class="v">${esc(s.enabled ?? 0)}</div><div class="k">Enabled</div></div>
    <div class="card"><div class="v">${esc(s.zenx ?? 0)}</div><div class="k">zenX</div></div>
    <div class="card"><div class="v">${esc(s.third_party ?? 0)}</div><div class="k">Third-party</div></div>
    <div class="card"><div class="v">${esc(s.core_modules ?? 0)}</div><div class="k">Core modules</div></div>
    <div class="card"><div class="v">${booksDetected ? 'Yes' : 'No'}</div><div class="k">Zen Books detected</div>
      <div class="sub">${f.store_manager_version ? 'Store Manager plugin v' + esc(f.store_manager_version) : ''}</div></div>`;
  const featureLabels = { floorum: 'Floorum', forum_pro: 'Forum Pro', house_credit: 'House Credit',
    abandoned_cart: 'Abandoned Cart', adhesive_expiry: 'Adhesive Expiry', order_payments: 'Order Payments' };
  // Zen Books-connected plugins (Store Manager plugin v3.4.13+ reports
  // these; older plugins: derive from the detected plugin list).
  const booksLabels = { check_composer: 'Check Composer', melio_payouts: 'Melio Payouts',
    recurring_bills: 'Recurring Bills', payment_fee: 'Payment Fee' };
  const pluginNames = (state.plugins || []).map(p => `${p.name} ${p.id}`.toLowerCase()).join(' ');
  const booksVal = k => f[k] != null ? !!f[k]
    : pluginNames.includes(booksLabels[k].toLowerCase().replace(' payouts','')) ||
      pluginNames.includes(k.replace(/_/g, ''));
  const featChip = (label, on) =>
    `<span class="chip ${on ? 'chip-on' : 'chip-off'}">${on ? '✓' : '—'} ${label}</span>`;
  const caps = Array.isArray(f.capabilities) ? f.capabilities : [];
  $('#pluginFeatures').innerHTML =
    `<span class="chips-label">Zen Books connected:</span>` +
    Object.entries(booksLabels).map(([k, label]) => featChip(label, booksVal(k))).join('') +
    `<span class="chips-label">Also detected:</span>` +
    Object.entries(featureLabels).filter(([k]) => f[k] != null)
      .map(([k, label]) => featChip(label, !!f[k])).join('') +
    (caps.length
      ? `<details class="api-caps"><summary>API capabilities (${caps.length}) — show</summary>` +
        `<div class="chips api-chip-grid">${caps.map(c =>
          `<span class="chip chip-api">${esc(c)}</span>`).join('')}</div></details>` : '');
  const body = $('#pluginBody');
  if (!state.plugins.length) {
    body.innerHTML = '<p class="muted">No plugin list yet — Connect / Pull to detect what is installed, or load Demo. ' +
      'If your store plugin is older than v3, update it to enable detection.</p>';
    return;
  }
  if (!unlocked()) {
    body.innerHTML = `<div class="lock-panel"><div class="big">🔒</div>
      <h2>Full plugin list is a Pro feature</h2>
      <p>The free edition shows the summary above. Pro shows every plugin with version, source and export.</p>
      <p><button class="primary" id="pluginUpgradeBtn">Activate Pro — lifetime upgrade</button></p></div>`;
    $('#pluginUpgradeBtn').onclick = openLicense;
    return;
  }
  const rows = filteredPlugins();
  const typePill = t => t === 'zenX' ? '<span class="pill zenx">zenX</span>'
    : t === 'core-module' ? '<span class="pill core">core module</span>'
    : '<span class="pill third">third-party</span>';
  const statusPill = st => /enabled|active|on|1|true/i.test(String(st))
    ? '<span class="pill on">enabled</span>' : '<span class="pill off">disabled</span>';
  body.innerHTML = `<p class="muted">${rows.length} plugin(s) shown</p>` +
    booksTable(['Name','Version','Type','Status','Source','Author','Description'],
      rows.map(p => `<tr><td><strong>${esc(p.name)}</strong><br><span class="muted">${esc(p.id)}</span></td>
        <td>${esc(p.version || '—')}</td><td>${typePill(p.type)}</td><td>${statusPill(p.status)}</td>
        <td>${esc(p.source || '')}</td><td>${esc(p.author || '')}</td>
        <td class="desc">${esc(cleanPluginDesc(p.description))}</td></tr>`).join(''),
      'No plugins match that filter/search.');
}

// ---------- wiring ----------
$('#connectBtn').onclick = () => pullAll().catch(e => status('Connect failed: ' + e.message));
$('#demoBtn').onclick = loadDemo;
$('#pushBtn').onclick = () => pushProducts().catch(e => status('Push failed (changes kept locally): ' + e.message));
$('#exportBtn').onclick = () => exportRows(state.filtered,
  ['id','model','name','manufacturer','price','quantity','weight','status','free_shipping','call_for_price','image','categories','last_modified'],
  $('#productFormat').value, 'zenx-products', 'products');
$('#importBtn').onclick = () => importProducts().catch(e => status('Import failed: ' + e.message));
$('#checkAll').onchange = e => document.querySelectorAll('#grid tbody .sel').forEach(c => c.checked = e.target.checked);
['search','statusFilter'].forEach(id => $('#' + id).addEventListener('input', applyFilter));
$('#catFilter').addEventListener('input', () => {
  if ($('#catFilter').value) expandCategoryAncestors($('#catFilter').value);
  applyFilter(); renderTree();
});
$('#catEditToggle').onclick = () => {
  const wrap = $('#categoryEditWrap');
  wrap.hidden = !wrap.hidden;
  $('#catEditToggle').textContent = wrap.hidden ? 'Edit categories' : 'Hide category settings';
  if (!wrap.hidden && grids.categories) renderGrid(grids.categories);
};
$('#catAddSubBtn').onclick = () =>
  addSubcategory(treeSelected || 0).catch(e => status('Failed: ' + e.message));
$('#bulkPriceBtn').onclick = () => { const v = +$('#bulkPriceVal').value, m = $('#bulkPriceMode').value;
  if (isNaN(v) || $('#bulkPriceVal').value === '') return status('Enter a price value first.');
  bulk(p => p.price = Math.max(0, Math.round((m === 'pct' ? p.price * (1 + v / 100) : m === 'set' ? v : p.price + v) * 100) / 100), 'Price edit'); };
$('#bulkQtyBtn').onclick = () => bulk(p => p.quantity = +$('#bulkQty').value || 0, 'Quantity set');
$('#bulkOnBtn').onclick = () => bulk(p => p.status = 1, 'Activate');
$('#bulkOffBtn').onclick = () => bulk(p => p.status = 0, 'Deactivate');
$('#bulkFreeBtn').onclick = () => bulk(p => p.free_shipping = +p.free_shipping === 1 ? 0 : +p.free_shipping === 0 ? 1 : +p.free_shipping, 'Free-shipping toggle (Normal/Always only; Special/Never unchanged)');
$('#bulkCallBtn').onclick = () => bulk(p => p.call_for_price = p.call_for_price ? 0 : 1, 'Call-for-price toggle');
$('#bulkCatBtn').onclick = () => { const c = $('#bulkCat').value;
  if (!c) return status('No category to assign — pull categories first.');
  bulk(p => { const s = new Set(String(p.categories || '').split('|').filter(Boolean)); s.add(c); p.categories = [...s].join('|'); }, 'Category assign'); };
{ const wire = (id, fn) => { const b = $(id); if (b) b.onclick = () =>
    Promise.resolve(fn()).catch(e => status('Failed: ' + e.message)); };
  wire('#bulkCloneBtn', cloneSelectedFlow);
  wire('#bulkAttrCopyBtn', () => copyAttributesFlow(selectedProduct() || bulkTargetsOrSelected()[0]));
  wire('#bulkAttrPasteBtn', () => pasteAttributesFlow(bulkTargetsOrSelected()));
  wire('#bulkAttrClearBtn', () => clearAttributesFlow(bulkTargetsOrSelected())); }
const TABS = ALL_TABS;
$('#helpBtn').onclick = () => switchTab('help');
{ const lb = $('#licenseBtn'); if (lb) lb.onclick = openLicense; }
$('#licActivate').onclick = () => activateLicense().catch(e => { $('#licStatus').textContent = 'Activation failed: ' + e.message; });
$('#licRemove').onclick = () => removeLicense().catch(e => { $('#licStatus').textContent = 'Remove failed: ' + e.message; });
$('#licClose').onclick = () => $('#licenseDialog').close();
// Draggable section dividers: tree | grid | inspector widths, remembered.
function initSplitters() {
  const setup = (splitId, panelId, key, def, invert) => {
    const split = $('#' + splitId), panel = $('#' + panelId);
    if (!split || !panel) return;
    const saved = parseInt(localStorage.getItem(key) || '', 10);
    if (saved >= 160 && saved <= 900) panel.style.width = saved + 'px';
    split.addEventListener('pointerdown', e => {
      e.preventDefault();
      split.classList.add('dragging');
      const startX = e.clientX, startW = panel.getBoundingClientRect().width;
      const move = ev => {
        const delta = (ev.clientX - startX) * (invert ? -1 : 1);
        panel.style.width = Math.min(900, Math.max(160, startW + delta)) + 'px';
      };
      const up = () => {
        split.classList.remove('dragging');
        localStorage.setItem(key, String(Math.round(panel.getBoundingClientRect().width)));
        window.removeEventListener('pointermove', move);
        window.removeEventListener('pointerup', up);
      };
      window.addEventListener('pointermove', move);
      window.addEventListener('pointerup', up);
    });
    split.addEventListener('dblclick', () => {
      panel.style.width = def + 'px';
      localStorage.removeItem(key);
    });
  };
  setup('splitLeft', 'sidebar', 'zenxSidebarW', 272, false);
  setup('splitRight', 'inspector', 'zenxInspectorW', 296, true);
}
(async () => {
  initSplitters();
  buildTabs();
  buildViews32();
  if (window.ZenxCore) ZenxCore.init();
  wireTree();
  const p = await window.zenx.loadProfile();
  if (p.storeUrl) $('#storeUrl').value = p.storeUrl;
  if (p.token) $('#token').value = p.token;
  if ($('#allowInsecureCert')) $('#allowInsecureCert').checked = !!p.allowInsecureCert;
  loadCache();
  await loadLicense();
  renderAll();
  switchTab('categories');
  if (state.products.length || state.categories.length)
    status(`Offline ${state.demo ? 'demo ' : ''}store loaded: ${state.products.length.toLocaleString()} products, ` +
      `${state.categories.length} categories${totalPending() ? `, ${totalPending()} pending change(s)` : ''}. Connect to refresh.`);
  if (state._staleBarcodeCache && p.storeUrl && p.token && !totalPending()) {
    status('Offline cache predates barcodes — refreshing from the store so Barcode values show…');
    try { await pullAll(); } catch (e) { status('Barcode refresh failed (' + e.message + ') — press Connect / Pull to load barcode values.'); }
  } else if (state._staleBarcodeCache) {
    status('Offline cache predates barcodes — press Connect / Pull to load Barcode values.');
  }
  if (new URLSearchParams(location.search).get('runScheduled')) {
    // Headless scheduled run (Windows Task Scheduler / cron): never prompt,
    // connect with the saved profile, run due tasks, log, quit.
    window.confirm = () => false;
    try {
      if (!p.storeUrl || !p.token) throw new Error('No saved store connection — open the app once and Connect / Pull first.');
      if (!totalPending()) await pullAll();
      await runDueTasks();
      await window.zenx.scheduledDone('Due scheduled tasks ran. Status: '
        + ($('#status') ? $('#status').textContent : 'done'));
    } catch (e) {
      await window.zenx.scheduledDone('Scheduled run failed: ' + e.message).catch(() => {});
    }
  }
})();
