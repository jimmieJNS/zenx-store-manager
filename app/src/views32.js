// zenX Store Manager v3.2.0 — eMagicOne-style ribbon (Favorites, Store,
// Reports, Tools, Addons, Settings, Links) and every view that lives under
// those tabs. Loaded before app.js; functions here use app.js globals
// (state, $, esc, api, grids, ...) only when called, after app.js has run.
// Pure helpers at the top are unit-tested in node (test/views32.test.js).
'use strict';

// ---------- ribbon registry ----------
const RIBBON_TABS = ['Favorites', 'Store', 'Reports', 'Tools', 'Addons', 'Settings', 'Links'];
// id -> [label, icon, ribbon tab, kind]  kind: view | action
const VIEW_DEFS = {
  favorites: ['Favorites', '★', 'Favorites', 'view'],
  categories: ['Categories & Products', '▦', 'Store', 'view'],
  options: ['Product Options & Values', '⚙', 'Store', 'view'],
  producttypes: ['Product Types', '🗂', 'Store', 'view'],
  media: ['Media', '🖼', 'Store', 'view'],
  salemaker: ['SaleMaker', '🏷', 'Store', 'view'],
  manufacturers: ['Product Manufacturers', '🏭', 'Store', 'view'],
  featured: ['Featured Products', '⭐', 'Store', 'view'],
  specials: ['Special Products', '％', 'Store', 'view'],
  xsell: ['XSell / Cross-Sell', '⇄', 'Store', 'view'],
  customers: ['Customers', '👥', 'Store', 'view'],
  orders: ['Orders', '🧾', 'Store', 'view'],
  coupons: ['Discount Coupons', '🎟', 'Store', 'view'],
  emailtemplates: ['Email Templates', '✉', 'Store', 'view'],
  importexport: ['Import/Export', '⇅', 'Store', 'view'],
  storelanguage: ['Store Language', '🌐', 'Store', 'view'],
  shipping: ['Module Settings', '🚚', 'Store', 'view'],
  reports: ['Reports', '📊', 'Reports', 'view'],
  additionalreports: ['Additional Reports', '📈', 'Reports', 'view'],
  customreports: ['Custom Reports', '🧮', 'Reports', 'view'],
  reportsovertime: ['Reports over time', '📅', 'Reports', 'view'],
  backup: ['Database Backup/Restore', '💾', 'Tools', 'view'],
  autobackup: ['Automated Backup', '⏰', 'Tools', 'view'],
  diagnostics: ['Store Diagnostic', '🩺', 'Tools', 'view'],
  compatibility: ['Database Compatibility Test', '✔', 'Tools', 'view'],
  getdata: ['Get Data from Web', '⇩', 'Tools', 'action'],
  postdata: ['Post Changes to Web', '⇪', 'Tools', 'action'],
  pendingdata: ['Pending (Bridge) Data', '🕐', 'Tools', 'view'],
  clearchanges: ['Clear changes', '🧹', 'Tools', 'action'],
  raweditor: ['Raw Table Editor', '🗄', 'Tools', 'view'],
  customsql: ['Custom SQL', '⌨', 'Tools', 'view'],
  outgoingemail: ['Outgoing Email', '📤', 'Tools', 'view'],
  ftpqueue: ['FTP Tasks Queue', '📁', 'Tools', 'view'],
  programlog: ['Program Log Console', '📜', 'Tools', 'view'],
  importlog: ['Product Import Log', '📥', 'Tools', 'view'],
  sqllog: ['SQL Log Console', '🧾', 'Tools', 'view'],
  scheduledtasks: ['Show Scheduled Tasks', '🗓', 'Addons', 'view'],
  windowsscheduler: ['Open Windows Scheduler', '🪟', 'Addons', 'view'],
  activescheduled: ['Show Active Scheduled Tasks', '▶', 'Addons', 'view'],
  autoimport: ['Automated Product Import', '🔄', 'Addons', 'view'],
  ebay: ['eBay Integration', '🛒', 'Addons', 'view'],
  quickbooks: ['QuickBooks Integration', '📗', 'Addons', 'view'],
  books: ['zenX Books', '📚', 'Addons', 'view'],
  plugins: ['Plugins', '🧩', 'Addons', 'view'],
  locations: ['Locations & Taxes', '📍', 'Settings', 'view'],
  currencies: ['Currencies', '💱', 'Settings', 'view'],
  configuration: ['Store Configuration Advanced', '🛠', 'Settings', 'view'],
  users: ['Users & Permissions', '🔐', 'Settings', 'view'],
  theme: ['Theme', '🎨', 'Settings', 'view'],
  quickswitch: ['Quick Connection Switch', '🔀', 'Settings', 'view'],
  connwizard: ['Connection Wizard', '🧭', 'Settings', 'view'],
  preferences: ['Preferences', '⚙', 'Settings', 'view'],
  applanguage: ['Application Language', '🌐', 'Settings', 'view'],
  openstore: ['Open Store', '🏪', 'Links', 'action'],
  openadmin: ['Open Admin', '🔑', 'Links', 'action'],
  help: ['Help / FAQ', '❓', 'Links', 'view']
};
const ALL_VIEW_IDS = Object.keys(VIEW_DEFS).filter(id => VIEW_DEFS[id][3] === 'view');
const viewLabel = id => (VIEW_DEFS[id] ? VIEW_DEFS[id][0] : id);

// ---------- pure helpers (tested) ----------
function toggleFavorite(list, id) {
  const out = [...list];
  const i = out.indexOf(id);
  if (i >= 0) out.splice(i, 1); else out.push(id);
  return out;
}
function moveFavorite(list, id, dir) {
  const out = [...list];
  const i = out.indexOf(id), j = i + dir;
  if (i < 0 || j < 0 || j >= out.length) return out;
  [out[i], out[j]] = [out[j], out[i]];
  return out;
}

// Order-editor product picker: search the WHOLE pulled catalog (60k+
// products), not just the first rows rendered into a <select>. Exact
// id/model/barcode matches rank first; every search token must match.
function searchOrderProducts(products, query, limit) {
  const list = products || [];
  const q = String(query || '').trim().toLowerCase();
  const cap = Math.max(1, Math.min(200, limit || 50));
  if (!q) return { items: list.slice(0, cap), total: list.length };
  const tokens = q.split(/\s+/).filter(Boolean);
  const exact = [], starts = [], rest = [];
  for (const p of list) {
    const id = String(p.id ?? ''), model = String(p.model || '').toLowerCase(),
      barcode = String(p.barcode || '').toLowerCase();
    const hay = [id, model, p.name || '', p.manufacturer || '', barcode]
      .join(' ').toLowerCase();
    if (!tokens.every(t => hay.includes(t))) continue;
    if (id === q || model === q || barcode === q) exact.push(p);
    else if (model.startsWith(q) || String(p.name || '').toLowerCase().startsWith(q)) starts.push(p);
    else rest.push(p);
  }
  const all = exact.concat(starts, rest);
  return { items: all.slice(0, cap), total: all.length };
}
// Group a product's attribute rows by option for selector dropdowns.
function productAttributeGroups(attributes, productId) {
  const groups = new Map();
  for (const a of attributes || []) {
    if (String(a.products_id) !== String(productId)) continue;
    const option = String(a.option || 'Option');
    if (!groups.has(option)) groups.set(option, []);
    const vals = groups.get(option);
    if (!vals.some(x => String(x.value) === String(a.value) &&
        String(x.price) === String(a.price) && String(x.prefix || '+') === String(a.prefix || '+')))
      vals.push({ id: a.id, name: option, value: String(a.value || ''),
        price: +a.price || 0, prefix: a.prefix === '-' ? '-' : '+',
        sort_order: +a.sort_order || 0 });
  }
  return [...groups.entries()].map(([option, values]) => ({
    option, values: values.sort((x, y) => x.sort_order - y.sort_order ||
      x.value.localeCompare(y.value)) }));
}
function attributeAdjustment(selections) {
  return (selections || []).reduce((sum, a) =>
    sum + (a.prefix === '-' ? -(+a.price || 0) : (+a.price || 0)), 0);
}
function orderItemFromProduct(p, qty, selections) {
  const base = +p.price || 0, adj = attributeAdjustment(selections);
  return { products_id: p.id, name: p.name, model: p.model || '',
    qty: +qty || 1, price: Math.max(0, Math.round((base + adj) * 100) / 100),
    base_price: base,
    attributes: (selections || []).map(a => `${a.name}: ${a.value}`).join('; '),
    attrSelections: (selections || []).map(a => ({ name: a.name, value: a.value,
      price: +a.price || 0, prefix: a.prefix === '-' ? '-' : '+' })) };
}

// ---- critical-bug helpers (2026-12-24, pure/tested) ----
// Import numbers may use a decimal comma (semicolon CSVs from European
// Excel: "2,50"). A lone comma with no dot is a decimal separator;
// "1,234.56" keeps the comma as a thousands separator.
function parseImportNumber(v) {
  if (typeof v === 'number') return v;
  let s = String(v == null ? '' : v).trim().replace(/\s+/g, '');
  if (s === '') return NaN;
  if (/^-?\d+,\d+$/.test(s)) s = s.replace(',', '.');
  else s = s.replace(/,/g, '');
  return Number(s);
}
// Resolve an import categories cell to category IDs. Accepts IDs
// ("9|13"), names ("Flooring"), paths ("Flooring > Vinyl Plank"), or a
// mix, separated by | or ;. Names used to be stored raw and then
// intval'd to nothing on push — silently ignored. Unresolved tokens
// are reported, never dropped quietly.
function resolveCategoryImport(value, categories) {
  const cats = categories || [];
  const byId = new Map(cats.map(c => [String(c.id), c]));
  const byName = new Map(), byPath = new Map();
  for (const c of cats) {
    const n = String(c.name || '').trim().toLowerCase();
    if (n && !byName.has(n)) byName.set(n, c);
    const pth = String(c.path || c.name || '').trim().toLowerCase();
    if (pth && !byPath.has(pth)) byPath.set(pth, c);
  }
  const ids = [], unresolved = [];
  for (const raw of String(value == null ? '' : value).split(/[|;]/)) {
    const tok = raw.trim();
    if (!tok) continue;
    if (/^\d+$/.test(tok) && byId.has(tok)) { ids.push(tok); continue; }
    const hit = byPath.get(tok.toLowerCase()) || byName.get(tok.toLowerCase());
    if (hit) { ids.push(String(hit.id)); continue; }
    unresolved.push(tok);
  }
  return { ids: [...new Set(ids)], unresolved };
}
// Revenue excludes cancelled/refunded/void/failed/declined/chargeback
// and quote orders (mirrors the plugin's isRevenueStatusName).
function isRevenueOrder(o) {
  return !/cancel|refund|void|fail|declin|chargeback|quote/i
    .test(String((o && (o.status || o.status_name)) || ''));
}
// Address blocks for invoice/packing/credit documents, from
// detail.addresses or the raw order row's *_name/*_street_address...
function orderAddressBlocks(detail) {
  const o = (detail && detail.order) || {};
  const a = (detail && detail.addresses) || {};
  const fromRow = prefix => ({
    name: o[prefix + '_name'] || '', company: o[prefix + '_company'] || '',
    street_address: o[prefix + '_street_address'] || '',
    suburb: o[prefix + '_suburb'] || '', city: o[prefix + '_city'] || '',
    postcode: o[prefix + '_postcode'] || '', state: o[prefix + '_state'] || '',
    country: o[prefix + '_country'] || '' });
  const pick = (key, prefix) => {
    const x = a[key];
    return x && (x.name || x.street_address || x.city) ? x : fromRow(prefix);
  };
  return { customer: pick('customer', 'customers'),
    delivery: pick('delivery', 'delivery'), billing: pick('billing', 'billing') };
}
function formatAddressLines(addr) {
  if (!addr) return [];
  const cityLine = [addr.city, addr.state, addr.postcode].filter(Boolean).join(', ')
    .replace(/, ([^,]*)$/, ' $1');
  return [addr.name, addr.company, addr.street_address, addr.suburb,
    cityLine, addr.country].map(x => String(x || '').trim()).filter(Boolean);
}
// Sum of totals rows the order editor does not recompute (coupon,
// gift certificate, store credit, insurance, existing discount...).
// The plugin preserves those rows on edit; the editor total must
// include them or it disagrees with the store.
function preservedTotals(detail) {
  const managed = ['ot_subtotal', 'ot_shipping', 'ot_tax', 'ot_total'];
  return ((detail && detail.totals) || [])
    .filter(t => t.class && !managed.includes(t.class));
}
// One editor line -> order_create/order_update item, with full
// attribute fidelity. Editor price is the FINAL price; base price is
// adjusted by however much the user changed the final price, so
// attribute price adjustments are neither lost nor double-counted.
function orderItemForSave(i) {
  const finalPrice = +i.price || 0;
  let attributes, basePrice;
  if (i.attrSelections && i.attrSelections.length) {
    attributes = i.attrSelections;
    basePrice = i.base_price != null ? +i.base_price : finalPrice;
  } else if (i.attribute_rows && i.attribute_rows.length
      && String(i.attributes || '') === String(i.attributes_original || '')) {
    attributes = i.attribute_rows;
    const origFinal = i.final_price_original != null ? +i.final_price_original : finalPrice;
    basePrice = (+i.base_price || 0) + (finalPrice - origFinal);
  } else {
    attributes = i.attributes || '';
    basePrice = finalPrice;
  }
  return { products_id: i.products_id, orders_products_id: i.orders_products_id || 0,
    name: i.name, model: i.model, qty: +i.qty || 1,
    price: Math.max(0, Math.round(basePrice * 10000) / 10000),
    tax: +i.tax || 0, onetime_charges: +i.onetime_charges || 0,
    products_prid: i.products_prid || String(i.products_id || ''),
    attributes };
}

// Bucket orders by day/week/month for Reports over time.
function ordersOverTime(orders, bucket) {
  const map = new Map();
  for (const o of orders || []) {
    if (!isRevenueOrder(o)) continue;
    const d = String(o.date || '').slice(0, 10);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(d)) continue;
    let key = d;
    if (bucket === 'month') key = d.slice(0, 7);
    else if (bucket === 'week') {
      const dt = new Date(d + 'T12:00:00');
      const dow = (dt.getDay() + 6) % 7; // Monday start
      dt.setDate(dt.getDate() - dow);
      key = dt.toISOString().slice(0, 10);
    }
    const cur = map.get(key) || { period: key, orders: 0, total: 0 };
    cur.orders++; cur.total += +o.total || 0;
    map.set(key, cur);
  }
  return [...map.values()].sort((a, b) => a.period.localeCompare(b.period))
    .map(r => ({ ...r, total: Math.round(r.total * 100) / 100 }));
}
function additionalReports(stateLike) {
  const products = stateLike.products || [], orders = stateLike.orders || [],
    customers = stateLike.customers || [], coupons = stateLike.coupons || [];
  const pick = p => ({ id: p.id, model: p.model, name: p.name, quantity: p.quantity, price: p.price });
  const byCustomer = new Map();
  for (const o of orders) {
    if (!isRevenueOrder(o)) continue;
    const k = o.customer || o.email || ('#' + (o.customers_id || '?'));
    const cur = byCustomer.get(k) || { customer: k, email: o.email || '', orders: 0, total: 0 };
    cur.orders++; cur.total += +o.total || 0; byCustomer.set(k, cur);
  }
  return {
    low_stock: products.filter(p => +p.status && +p.quantity > 0 && +p.quantity <= 5).map(pick),
    out_of_stock: products.filter(p => +p.status && +p.quantity <= 0).map(pick),
    no_image: products.filter(p => !p.image).map(pick),
    no_price: products.filter(p => !(+p.price > 0) || +p.call_for_price).map(pick),
    inactive: products.filter(p => !+p.status).map(pick),
    top_customers: [...byCustomer.values()].sort((a, b) => b.total - a.total).slice(0, 25)
      .map(r => ({ ...r, total: Math.round(r.total * 100) / 100 })),
    coupon_usage: coupons.map(c => ({ code: c.code, name: c.name, amount: c.amount, type: c.type,
      uses_per_coupon: c.uses_per_coupon, uses_per_user: c.uses_per_user, active: c.active,
      expire_date: c.expire_date })),
    customers_total: customers.length
  };
}
// Custom report: filter rows by text / status / date range, project columns.
function customReport(rows, opts) {
  const o = opts || {};
  const q = String(o.text || '').trim().toLowerCase();
  return (rows || []).filter(r => {
    if (q && !Object.values(r).join(' ').toLowerCase().includes(q)) return false;
    if (o.status !== undefined && o.status !== '' && o.status !== null) {
      const v = r.status_id !== undefined ? r.status_id : r.status;
      if (String(v) !== String(o.status)) return false;
    }
    const d = String(r.date || r.created || r.date_added || '').slice(0, 10);
    if (o.from && d && d < o.from) return false;
    if (o.to && d && d > o.to) return false;
    return true;
  }).map(r => {
    if (!o.columns || !o.columns.length) return { ...r };
    const out = {};
    for (const c of o.columns) out[c] = r[c];
    return out;
  });
}
const SQL_WRITE_RE = /^\s*(insert|update|delete|replace|alter|create|drop|truncate|rename|grant|revoke)\b/i;
const SQL_DESTROY_RE = /^\s*(drop|truncate)\b/i;
function sqlKind(sql) {
  const s = String(sql || '').replace(/^\s*(--[^\n]*\n|\/\*[\s\S]*?\*\/\s*)+/, '');
  if (SQL_DESTROY_RE.test(s)) return 'destroy';
  if (SQL_WRITE_RE.test(s)) return 'write';
  return 'read';
}

// ---------- gaps build: clone / credit memo / visual query (pure, tested) ----------
// Suggest a free model for a clone: MODEL-COPY, MODEL-COPY2, ... (never
// silently reuse the original model — duplicate models break picking).
// ---- Security helpers (2026-12-24 Melio/SM hardening) ----
// A step-up code is exactly 6 digits (authenticator/TOTP). Anything
// else never leaves the app; the server verifies it regardless.
function isStepUpCode(code) {
  return /^\d{6}$/.test(String(code == null ? '' : code).replace(/\s+/g, ''));
}
function normalizeStepUpCode(code) {
  return String(code == null ? '' : code).replace(/\D/g, '');
}
// Warning text for the ping `security` block, '' when nothing to warn.
// Server decides expiring_soon (<=14 days); this only phrases it.
function tokenExpiryWarning(sec) {
  if (!sec || !sec.token_expiring_soon) return '';
  const days = sec.token_days_left;
  const when = sec.token_expires_at ? ' on ' + String(sec.token_expires_at).slice(0, 10) : '';
  const left = (days === null || days === undefined) ? ''
    : ' (' + days + ' day' + (days === 1 ? '' : 's') + ' left)';
  return '⚠ This device\'s access token expires' + when + left
    + ' — rotate it in Zen Cart admin (Tools → zenX Store Manager → Access Tokens)'
    + ' and paste the new token here before it stops connecting.';
}
function melioStepUpNotice(sec) {
  if (sec && sec.stepup_enrolled) {
    return 'Approving a Melio payment requires the 6-digit authenticator (step-up) code — verified on the store, no skip. One code approves one payment.';
  }
  return '⚠ No step-up authenticator is enrolled on the store yet, so Melio Approve will be refused. Enroll one in Zen Cart admin (Tools → zenX Store Manager → Security) first — there is no skip.';
}

function cloneModelSuggestion(model, existingModels) {
  const base = String(model || 'PRODUCT').trim() || 'PRODUCT';
  const taken = new Set((existingModels || []).map(m => String(m).toLowerCase()));
  let candidate = base + '-COPY';
  for (let n = 2; taken.has(candidate.toLowerCase()); n++)
    candidate = base + '-COPY' + n;
  return candidate;
}
// Plan an attribute paste against local rows (demo + preview counts).
// Attribute identity is option+value; replace drops target rows first.
function planAttributeCopy(sourceAttrs, targetAttrs, mode) {
  const key = a => String(a.option || '') + ':' + String(a.value || '');
  const have = new Set((targetAttrs || []).map(key));
  const add = [], skip = [];
  for (const a of sourceAttrs || []) {
    if (mode === 'merge' && have.has(key(a))) skip.push(a);
    else { add.push(a); have.add(key(a)); }
  }
  return { add, skip, removed: mode === 'merge' ? 0 : (targetAttrs || []).length };
}
// Credit memo math: every line and total negated, rounded to cents.
function creditMemoLines(detail) {
  const items = ((detail && detail.products) || []).map(i => ({
    qty: +i.qty || 0, name: i.name || '', model: i.model || '',
    attributes: i.attributes || '', price: -Math.abs(+i.price || 0),
    lineTotal: -Math.round(Math.abs((+i.qty || 0) * (+i.price || 0)) * 100) / 100
  }));
  const totals = ((detail && detail.totals) || []).map(t => ({
    title: t.title || '', value: -Math.abs(+t.value || 0)
  }));
  const creditDue = totals.length
    ? Math.abs(totals[totals.length - 1].value)
    : Math.abs(items.reduce((s, i) => s + i.lineTotal, 0));
  return { items, totals, creditDue: Math.round(creditDue * 100) / 100 };
}
const SQL_IDENT_RE = /^[A-Za-z_][A-Za-z0-9_]*$/;
const sqlIdent = name => {
  const n = String(name || '').trim();
  if (!SQL_IDENT_RE.test(n)) throw new Error('Bad table/field name: ' + n);
  return '`' + n + '`';
};
const sqlLiteral = v => {
  const s = String(v ?? '').trim();
  if (/^-?\d+(\.\d+)?$/.test(s)) return s;
  return "'" + s.replace(/\\/g, '\\\\').replace(/'/g, "''") + "'";
};
const VQB_OPS = ['=', '!=', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE',
  'IN', 'NOT IN', 'BETWEEN', 'IS NULL', 'IS NOT NULL'];
// Visual Query Builder -> one read-only SELECT. Identifiers are validated
// and backticked, values escaped, limit clamped — the result still runs
// through the guarded custom_sql action (read-only by default).
function buildVisualQuery(spec) {
  const s = spec || {};
  if (!s.table) throw new Error('Pick a table first');
  const fields = (s.fields || []).filter(Boolean);
  const select = fields.length ? fields.map(sqlIdent).join(', ') : '*';
  let sql = 'SELECT ' + (s.distinct ? 'DISTINCT ' : '') + select +
    '\nFROM ' + sqlIdent(s.table);
  const conds = (s.where || []).filter(w => w && w.field && VQB_OPS.includes(w.op));
  conds.forEach((w, ix) => {
    const join = ix === 0 ? 'WHERE' : (w.join === 'OR' ? 'OR' : 'AND');
    let cond;
    if (w.op === 'IS NULL' || w.op === 'IS NOT NULL') cond = sqlIdent(w.field) + ' ' + w.op;
    else if (w.op === 'IN' || w.op === 'NOT IN') {
      const vals = String(w.value ?? '').split(',').map(x => x.trim()).filter(x => x !== '');
      if (!vals.length) throw new Error('IN needs at least one value (comma separated)');
      cond = sqlIdent(w.field) + ' ' + w.op + ' (' + vals.map(sqlLiteral).join(', ') + ')';
    } else if (w.op === 'BETWEEN') {
      const parts = String(w.value ?? '').split(/\s+and\s+|,/i).map(x => x.trim()).filter(Boolean);
      if (parts.length !== 2) throw new Error('BETWEEN needs two values, e.g. 10 and 50');
      cond = sqlIdent(w.field) + ' BETWEEN ' + sqlLiteral(parts[0]) + ' AND ' + sqlLiteral(parts[1]);
    } else if (w.op === 'LIKE' || w.op === 'NOT LIKE') {
      const raw = String(w.value ?? '');
      const v = raw.includes('%') ? raw : '%' + raw + '%';
      cond = sqlIdent(w.field) + ' ' + w.op + ' ' + sqlLiteral(v);
    } else {
      if (String(w.value ?? '').trim() === '') throw new Error('A where value is empty');
      cond = sqlIdent(w.field) + ' ' + w.op + ' ' + sqlLiteral(w.value);
    }
    sql += '\n' + join + ' ' + cond;
  });
  if (s.orderBy) sql += '\nORDER BY ' + sqlIdent(s.orderBy) +
    (String(s.orderDir).toUpperCase() === 'DESC' ? ' DESC' : ' ASC');
  const limit = Math.max(1, Math.min(500, parseInt(s.limit, 10) || 100));
  sql += '\nLIMIT ' + limit;
  const offset = Math.max(0, parseInt(s.offset, 10) || 0);
  if (offset) sql += ' OFFSET ' + offset;
  return sql;
}
// Light SQL formatter: clause keywords on their own lines, AND/OR indented.
// Quoted strings are protected so formatting never changes meaning.
function formatSql(sql) {
  const strings = [];
  let s = String(sql || '').replace(/'(?:\\.|''|[^'\\])*'/g, m => {
    strings.push(m); return '\u0001' + (strings.length - 1) + '\u0002';
  });
  s = s.replace(/\s+/g, ' ').trim().replace(/;$/, '');
  s = s.replace(/\b(SELECT DISTINCT|SELECT|FROM|WHERE|GROUP BY|HAVING|ORDER BY|LIMIT|OFFSET|JOIN|LEFT JOIN|RIGHT JOIN|INNER JOIN|UNION ALL|UNION|INSERT INTO|VALUES|UPDATE|SET|DELETE FROM)\b/gi,
    m => '\n' + m.toUpperCase());
  s = s.replace(/\b(AND|OR)\b/gi, m => '\n  ' + m.toUpperCase());
  s = s.replace(/,\s*/g, ', ');
  s = s.split('\n').map(l => l.trimEnd()).filter(l => l.trim() !== '').join('\n').trim();
  return s.replace(/\u0001(\d+)\u0002/g, (m, i) => strings[+i]);
}
const SQL_KEYWORDS = ['SELECT', 'FROM', 'WHERE', 'AND', 'OR', 'ORDER BY', 'GROUP BY',
  'HAVING', 'LIMIT', 'OFFSET', 'JOIN', 'LEFT JOIN', 'ON', 'AS', 'DISTINCT', 'COUNT(*)',
  'SUM(', 'AVG(', 'MAX(', 'MIN(', 'LIKE', 'IN', 'IS NULL', 'IS NOT NULL', 'BETWEEN',
  'CASE WHEN', 'THEN', 'ELSE', 'END', 'NOW()', 'DATE(', 'COALESCE(', 'IFNULL('];
// Autocomplete for the SQL editor: completes the word at the cursor from
// keywords + known tables + known columns (schema fetched via the bridge).
function sqlAutocomplete(text, cursor, schema) {
  const before = String(text || '').slice(0, cursor == null ? String(text || '').length : cursor);
  const m = before.match(/([A-Za-z_][A-Za-z0-9_]*)$/);
  const prefix = m ? m[1] : '';
  if (prefix.length < 2) return { prefix, suggestions: [] };
  const sch = schema || {};
  const pool = [...SQL_KEYWORDS, ...(sch.tables || []),
    ...Object.values(sch.columnsByTable || {}).flat()];
  const seen = new Set(), out = [];
  for (const cand of pool) {
    const c = String(cand);
    if (c.toLowerCase().startsWith(prefix.toLowerCase()) &&
        c.toLowerCase() !== prefix.toLowerCase() && !seen.has(c.toLowerCase())) {
      seen.add(c.toLowerCase()); out.push(c);
    }
    if (out.length >= 12) break;
  }
  return { prefix, suggestions: out };
}
function nextRunFor(task, from) {
  const base = from ? new Date(from) : new Date();
  const [hh, mm] = String(task.time || '02:00').split(':').map(n => parseInt(n, 10) || 0);
  const next = new Date(base); next.setHours(hh, mm, 0, 0);
  const freq = task.frequency || 'daily';
  if (freq === 'hourly') { next.setMinutes(mm, 0, 0); if (next <= base) next.setHours(next.getHours() + 1); return next; }
  if (next <= base) next.setDate(next.getDate() + (freq === 'weekly' ? 7 : 1));
  if (freq === 'weekly' && task.weekday !== undefined && task.weekday !== '') {
    while (next.getDay() !== +task.weekday) next.setDate(next.getDate() + 1);
  }
  return next;
}
// A task is due when its most recent scheduled slot has passed and it has
// not run for that slot yet (catches up once after the app reopens).
function taskDue(task, now) {
  if (!task || !task.enabled) return false;
  const n = now ? new Date(now) : new Date();
  const lookback = task.frequency === 'hourly' ? 3600e3
    : task.frequency === 'weekly' ? 7 * 86400e3 : 86400e3;
  const slot = nextRunFor(task, new Date(n.getTime() - lookback));
  if (slot > n) return false;
  return !task.lastRun || new Date(task.lastRun) < slot;
}
const isSensitiveKey = k => /password|passwd|secret|token|api[_-]?key|private[_-]?key|hash/i.test(String(k || ''));

// ---------- local prefs / favorites / queues ----------
const lsGet = (k, dflt) => { try { const v = JSON.parse(localStorage.getItem(k)); return v === null ? dflt : v; } catch { return dflt; } };
const lsSet = (k, v) => { try { localStorage.setItem(k, JSON.stringify(v)); } catch {} };
const PREF_DEFAULTS = { pageSize: 500, confirmPush: true, adminPath: '', adminPaths: {}, appLanguage: 'en',
  theme: 'zenx-navy', resizeEnabled: true, resizeMaxW: 1200, resizeMaxH: 1200, resizeQuality: 85, resizeFormat: 'keep',
  convertWebpToJpg: false, // WebP kept as .webp unless the user opts in to JPG
  // Per-type desktop caps (v3.3.3): 0 = use the store's per-type
  // setting (Tools > zenX Store Manager > Overview > Image uploads
  // in Zen Cart admin). A size here can only shrink further.
  resizeCategoryMaxW: 0, resizeCategoryMaxH: 0, resizeCategoryQuality: 90,
  resizeManufacturerMaxW: 0, resizeManufacturerMaxH: 0, resizeManufacturerQuality: 90,
  resizeAttributeMaxW: 0, resizeAttributeMaxH: 0, resizeAttributeQuality: 90 };
const prefs = () => ({ ...PREF_DEFAULTS, ...lsGet('zenx-prefs-v1', {}) });
const savePrefs = patch => lsSet('zenx-prefs-v1', { ...prefs(), ...patch });
const prefConfirmPush = () => prefs().confirmPush !== false;
// Admin folder differs per store (many rename /admin). Remember it per
// store URL; never assume 'admin' — ask once, then remember.
function normalizeAdminPath(input, storeUrl) {
  let s = String(input || '').trim();
  if (!s) return '';
  try {
    const u = new URL(s);
    s = u.pathname;
    const basePath = storeUrl ? new URL(storeUrl).pathname.replace(/\/+$/, '') : '';
    if (basePath && s.startsWith(basePath + '/')) s = s.slice(basePath.length);
  } catch { /* plain folder name or path */ }
  s = s.replace(/^\/+|\/+$/g, '').replace(/\/index\.php$/i, '').replace(/^index\.php$/i, '');
  return s;
}
const adminPathKey = storeUrl => String(storeUrl || '').trim().replace(/\/+$/, '').toLowerCase();
function savedAdminPath(storeUrl) {
  const p = prefs();
  const byStore = (p.adminPaths && typeof p.adminPaths === 'object') ? p.adminPaths : {};
  const hit = byStore[adminPathKey(storeUrl)];
  if (hit) return hit;
  // Legacy single preference counts only when it isn't the old assumed
  // default — 'admin' was never confirmed by the user.
  const legacy = normalizeAdminPath(p.adminPath, storeUrl);
  return legacy && legacy !== 'admin' ? legacy : '';
}
function rememberAdminPath(storeUrl, path) {
  const p = prefs();
  const byStore = { ...((p.adminPaths && typeof p.adminPaths === 'object') ? p.adminPaths : {}) };
  byStore[adminPathKey(storeUrl)] = path;
  savePrefs({ adminPaths: byStore, adminPath: path });
}
const getFavorites = () => lsGet('zenx-favorites-v1', []).filter(id => VIEW_DEFS[id]);
const setFavorites = list => lsSet('zenx-favorites-v1', list);
function recordFtpQueue(entry) {
  const q = lsGet('zenx-ftp-queue-v1', []);
  q.unshift({ time: new Date().toISOString().slice(0, 16).replace('T', ' '), status: 'done', ...entry });
  lsSet('zenx-ftp-queue-v1', q.slice(0, 100));
}
const getScheduledTasks = () => lsGet('zenx-scheduled-tasks-v1', []);
const setScheduledTasks = t => lsSet('zenx-scheduled-tasks-v1', t);

// ---------- image diagnostics pure helpers (tested) ----------
// Mirror of the plugin scan rules, used for demo data and unit tests:
// _MED/_LRG variants and additional images (base_01...) of a referenced
// base are never "unused", placeholders are skipped, and a file whose
// filename is referenced in another folder is listed but not deletable
// (shared category filenames are never deleted).
function formatBytes(n) {
  const b = Number(n) || 0;
  if (b < 1024) return b + ' B';
  if (b < 1024 * 1024) return (b / 1024).toFixed(1) + ' KB';
  if (b < 1024 * 1024 * 1024) return (b / 1048576).toFixed(2) + ' MB';
  return (b / 1073741824).toFixed(2) + ' GB';
}
function imgDiagNormalize(v) {
  let s = String(v ?? '').trim().replace(/\\/g, '/');
  if (!s) return '';
  if (/^https?:\/\//i.test(s)) return s;
  s = s.replace(/^\/+/, '');
  if (/^images\//i.test(s)) s = s.slice(7);
  const parts = [];
  for (const seg of s.split('/')) {
    if (!seg || seg === '.') continue;
    if (seg === '..') return null;
    parts.push(seg);
  }
  return parts.join('/');
}
const IMG_PLACEHOLDER_STEMS = ['no_image', 'noimage', 'no_picture', 'nopicture',
  'placeholder', 'blank', 'pixel_trans', 'transparent', 'coming_soon',
  'image_coming_soon', 'default_image'];
function imgDiagIsPlaceholder(rel) {
  const stem = String(rel || '').split('/').pop().replace(/\.[^.]+$/, '').toLowerCase();
  return IMG_PLACEHOLDER_STEMS.includes(stem) || stem.startsWith('placeholder');
}
function classifyImageDiagnostics(input) {
  const inp = input || {};
  const files = (inp.files || []).map(f => ({
    path: imgDiagNormalize(f.path), size: Number(f.size) || 0,
    modified: f.modified || '' })).filter(f => f.path);
  const fileMap = new Map(files.map(f => [f.path.toLowerCase(), f]));
  const refs = new Map(), basenames = new Set(), stemsByDir = new Map();
  const addRef = rel => {
    if (!rel || /^https?:\/\//i.test(rel)) return;
    const lower = rel.toLowerCase();
    refs.set(lower, (refs.get(lower) || 0) + 1);
    basenames.add(lower.split('/').pop());
    const dir = lower.includes('/') ? lower.slice(0, lower.lastIndexOf('/')) : '';
    if (!stemsByDir.has(dir)) stemsByDir.set(dir, new Set());
    stemsByDir.get(dir).add(lower.split('/').pop().replace(/\.[^.]+$/, ''));
  };
  const groups = [['products', 'product'], ['categories', 'category'],
    ['manufacturers', 'manufacturer']];
  for (const [key] of groups) for (const r of inp[key] || []) addRef(imgDiagNormalize(r.image));
  // Additional-image counts per base (base_01...; _MED/_LRG excluded).
  const addCounts = new Map();
  for (const f of files) {
    const lower = f.path.toLowerCase();
    const dir = lower.includes('/') ? lower.slice(0, lower.lastIndexOf('/')) : '';
    const name = lower.split('/').pop();
    const stem = name.replace(/\.[^.]+$/, ''), ext = (name.match(/\.([^.]+)$/) || [])[1] || '';
    let pos = 0;
    while ((pos = stem.indexOf('_', pos)) !== -1) {
      const suffix = '_' + stem.slice(pos + 1);
      if (suffix !== '_med' && suffix !== '_lrg') {
        const k = dir + '|' + stem.slice(0, pos) + '|' + ext;
        addCounts.set(k, (addCounts.get(k) || 0) + 1);
      }
      pos++;
    }
  }
  const summary = { products_total: 0, products_ok: 0, products_no_image: 0,
    products_missing: 0, products_external: 0, categories_total: 0,
    categories_ok: 0, categories_no_image: 0, categories_missing: 0,
    manufacturers_total: 0, manufacturers_ok: 0, manufacturers_no_image: 0,
    manufacturers_missing: 0, files_total: files.length,
    files_bytes: files.reduce((s, f) => s + f.size, 0),
    unused_count: 0, unused_bytes: 0, unused_deletable_count: 0,
    unused_deletable_bytes: 0, protected_variant: 0,
    protected_additional: 0, protected_placeholder: 0, skipped_symlinks: 0 };
  const out = { summary, products: [], categories: [], manufacturers: [], unused: [] };
  for (const [key, type] of groups) {
    for (const r of inp[key] || []) {
      const rel = imgDiagNormalize(r.image);
      let flag, exists = false, size = 0;
      if (rel === '') flag = 'no_image';
      else if (rel === null) flag = 'missing';
      else if (/^https?:\/\//i.test(rel)) { flag = type === 'product' ? 'external' : 'ok'; exists = true; }
      else {
        const hit = fileMap.get(rel.toLowerCase());
        flag = hit ? 'ok' : 'missing'; exists = !!hit; size = hit ? hit.size : 0;
      }
      let additional = 0;
      if (rel && !/^https?:\/\//i.test(rel)) {
        const lower = rel.toLowerCase();
        const dir = lower.includes('/') ? lower.slice(0, lower.lastIndexOf('/')) : '';
        const name = lower.split('/').pop();
        additional = addCounts.get(dir + '|' + name.replace(/\.[^.]+$/, '')
          + '|' + ((name.match(/\.([^.]+)$/) || [])[1] || '')) || 0;
      }
      out[key].push({ type, id: r.id, model: r.model || '', name: r.name || '',
        status: r.status ?? null, image: rel ?? String(r.image || ''), flag,
        exists, size, additional_count: type === 'product' ? additional : 0,
        shared_count: rel ? (refs.get(rel.toLowerCase()) || 0) : 0 });
      summary[key + '_total']++;
      summary[key + '_' + flag]++;
    }
  }
  for (const f of files) {
    const lower = f.path.toLowerCase();
    if (refs.has(lower)) continue;
    if (imgDiagIsPlaceholder(f.path)) { summary.protected_placeholder++; continue; }
    const dir = lower.includes('/') ? lower.slice(0, lower.lastIndexOf('/')) : '';
    const stem = lower.split('/').pop().replace(/\.[^.]+$/, '');
    const stems = stemsByDir.get(dir) || new Set();
    if ((stem.endsWith('_med') && stems.has(stem.slice(0, -4)))
        || (stem.endsWith('_lrg') && stems.has(stem.slice(0, -4)))) {
      summary.protected_variant++; continue;
    }
    let additional = false, pos = 0;
    while ((pos = stem.indexOf('_', pos)) !== -1) {
      if (stems.has(stem.slice(0, pos))) { additional = true; break; }
      pos++;
    }
    if (additional) { summary.protected_additional++; continue; }
    const shared = basenames.has(lower.split('/').pop());
    out.unused.push({ type: 'unused', id: 0, model: '', name: f.path.split('/').pop(),
      status: null, image: f.path, flag: 'unused', exists: true, size: f.size,
      modified: f.modified, additional_count: 0, deletable: !shared,
      protected_reason: shared ? 'shared_filename' : '' });
    summary.unused_count++; summary.unused_bytes += f.size;
    if (!shared) { summary.unused_deletable_count++; summary.unused_deletable_bytes += f.size; }
  }
  out.unused.sort((a, b) => a.image.localeCompare(b.image));
  return out;
}
function imgDiagTiles(s) {
  const n = v => (Number(v) || 0).toLocaleString();
  return [
    { key: 'ok', label: 'Products with image', value: n(s.products_ok),
      sub: 'of ' + n(s.products_total) + ' products', cls: '' },
    { key: 'no_image', label: 'No image', value: n(s.products_no_image),
      sub: 'products with no picture set', cls: '' },
    { key: 'missing', label: 'Missing / broken', value: n(s.products_missing),
      sub: 'picture set, file not on server', cls: 'imgdiag-bad' },
    { key: 'unused', label: 'Unused files', value: n(s.unused_count),
      sub: formatBytes(s.unused_bytes) + ' not used by any product', cls: 'imgdiag-good' },
    { key: 'catman', label: 'Category / manufacturer missing',
      value: n((s.categories_missing || 0) + (s.manufacturers_missing || 0)),
      sub: n(s.categories_missing) + ' categories · ' + n(s.manufacturers_missing) + ' manufacturers',
      cls: (s.categories_missing || s.manufacturers_missing) ? 'imgdiag-bad' : '' }
  ];
}
function imgDiagExportRows(rows) {
  return (rows || []).map(r => ({ type: r.type || '', id: r.id ?? '',
    model: r.model || '', name: r.name || '', status: r.status ?? '',
    image: r.image || '', flag: r.flag || '', exists: r.exists ? 'yes' : 'no',
    size_bytes: r.size || 0, additional_count: r.additional_count || 0,
    shared_count: r.shared_count || 0, modified: r.modified || '',
    deletable: r.deletable === undefined ? '' : (r.deletable ? 'yes' : 'no') }));
}
function imgDiagSelectionTotals(selected) {
  const entries = selected instanceof Map ? [...selected.entries()]
    : Object.entries(selected || {});
  return { count: entries.length,
    bytes: entries.reduce((s, [, v]) => s + (Number(v) || 0), 0) };
}

// ---------- shared view helpers ----------
let currentRibbon = 'Store';
function viewHead(title, sub) {
  return `<div class="view-head"><div><h2>${esc(title)}</h2><p class="muted">${esc(sub || '')}</p></div></div>`;
}
function simpleTable(rows, cols) {
  if (!rows || !rows.length) return '<p class="muted">No rows yet — Connect / Pull, or load Demo data.</p>';
  const keys = cols || Object.keys(rows[0]);
  return '<div class="gridwrap"><table><thead><tr>' + keys.map(c => `<th>${esc(c)}</th>`).join('') +
    '</tr></thead><tbody>' + rows.map(r => '<tr>' + keys.map(c =>
      `<td>${isSensitiveKey(c) ? '••••••••' : esc(r[c] ?? '')}</td>`).join('') + '</tr>').join('') +
    '</tbody></table></div>';
}
function olderPluginMsg(feature) {
  return `${feature} needs the zenX Store Manager plugin v3.2.0 on the store — this store's plugin is older (or the action is unavailable). Update the plugin, then Connect / Pull again.`;
}
function isOlderPluginError(e) {
  return /unknown|404|not found|invalid action|no such|unsupported/i.test(String(e && e.message || e));
}
async function api32(action, opts) {
  try { return await api(action, opts); }
  catch (e) {
    if (isOlderPluginError(e)) throw new Error(olderPluginMsg(viewLabel(currentTab)));
    throw e;
  }
}
function lockNote(what) {
  return `<div class="lock-panel"><h2>${esc(what)}</h2>
    <p>Everything in zenX Store Manager is unlocked — no trial, no popup.</p></div>`;
}
function wireLockButtons(mount) {
  mount.querySelectorAll('[data-open-license]').forEach(b => b.onclick = openLicense);
}
function emptyMeta() {
  return { product_types: [], salemakers: [], languages: [], currencies: [], tax_classes: [],
    tax_rates: [], geo_zones: [], countries: [], order_statuses: [] };
}
// Order statuses arrive in two shapes: orders pull gives {id,name}, but
// catalog_meta gives raw orders_status rows {orders_status_id,
// orders_status_name}. The raw shape used to overwrite the good one, so
// every status dropdown rendered blank options (retched + Jimmie, Dec 19).
function normalizeOrderStatuses(rows) {
  const seen = new Set(), out = [];
  for (const r of rows || []) {
    const id = r.id ?? r.orders_status_id ?? r.status_id;
    const name = String(r.name ?? r.orders_status_name ?? r.status ?? '').trim();
    if (id === undefined || id === null || id === '' || !name) continue;
    if (seen.has(String(id))) continue;
    seen.add(String(id));
    out.push({ id: isNaN(+id) ? id : +id, name });
  }
  return out;
}
function normalizeMeta(r) {
  const m = emptyMeta();
  if (!r) return m;
  for (const k of Object.keys(m)) if (Array.isArray(r[k])) m[k] = r[k];
  // Tolerate alternate key spellings from the plugin.
  if (!m.product_types.length && Array.isArray(r.types)) m.product_types = r.types;
  if (!m.salemakers.length && Array.isArray(r.sale_makers)) m.salemakers = r.sale_makers;
  if (!m.order_statuses.length && Array.isArray(r.statuses)) m.order_statuses = r.statuses;
  m.order_statuses = normalizeOrderStatuses(m.order_statuses);
  return m;
}
async function refreshMeta() {
  if (state.demo) return state.meta;
  const r = await api32('catalog_meta');
  state.meta = normalizeMeta(r);
  if (state.meta.order_statuses.length) state.orderStatuses = state.meta.order_statuses;
  saveCache();
  return state.meta;
}
// Generic editable grid over a catalog_meta dataset (salemakers, currencies,
// languages, tax_rates, geo_zones) with create/delete via the generic
// create/delete actions and push via the generic update action.
function metaGridHtml(dataset, rows, opts) {
  const o = opts || {};
  if (!rows.length)
    return `<p class="muted">No ${esc(dataset.replace(/_/g, ' '))} pulled yet — Connect / Pull, or load Demo data.</p>` +
      (o.addLabel ? `<p><button class="primary" data-meta-add="${dataset}">＋ ${esc(o.addLabel)}</button></p>` : '');
  const cols = [...new Set(rows.flatMap(r => Object.keys(r)))];
  const pend = pendingMap(dataset);
  const head = cols.map(c => `<th>${esc(c)}</th>`).join('') + (o.readonly ? '' : '<th></th>');
  const body = rows.map(r => '<tr data-id="' + esc(r.id) + '" class="' +
    (pend.has(String(r.id)) ? 'changed' : '') + '">' + cols.map(c => {
      if (c === 'id' || o.readonly || isSensitiveKey(c))
        return `<td>${isSensitiveKey(c) ? '••••••••' : esc(r[c] ?? '')}</td>`;
      const t = typeof r[c] === 'number' ? 'number' : 'text';
      return `<td><input data-meta-f="${esc(c)}" type="${t}" step="any" value="${esc(r[c] ?? '')}"></td>`;
    }).join('') + (o.readonly ? '' :
      `<td><button class="danger" data-meta-del="${esc(r.id)}">Delete</button></td>`) + '</tr>').join('');
  return `<div class="toolbar">
      ${o.addLabel ? `<button data-meta-add="${dataset}">＋ ${esc(o.addLabel)}</button>` : ''}
      ${o.readonly ? '' : `<button class="primary" data-meta-push="${dataset}" ${pend.size ? '' : 'disabled'}>Push ${esc(dataset.replace(/_/g, ' '))}${pend.size ? ` (${pend.size})` : ''}</button>`}
      <span class="muted">${rows.length} row(s)${o.note ? ' · ' + esc(o.note) : ''}</span></div>
    <div class="gridwrap"><table><thead><tr>${head}</tr></thead><tbody>${body}</tbody></table></div>`;
}
function wireMetaGrid(mount, dataset, rowsFn, opts) {
  const o = opts || {};
  const rerender = () => { if (o.rerender) o.rerender(); };
  mount.querySelectorAll('[data-meta-f]').forEach(inp => inp.addEventListener('change', () => {
    const tr = inp.closest('tr');
    const row = rowsFn().find(r => String(r.id) === tr.dataset.id);
    if (!row) return;
    const f = inp.dataset.metaF;
    row[f] = inp.type === 'number' ? (inp.value === '' ? '' : +inp.value) : inp.value;
    pendingMap(dataset).set(String(row.id), row);
    tr.classList.add('changed'); renderBadge(); saveCache();
    const push = mount.querySelector(`[data-meta-push="${dataset}"]`);
    if (push) { push.disabled = false; push.textContent = `Push ${dataset.replace(/_/g, ' ')} (${pendingMap(dataset).size})`; }
  }));
  const push = mount.querySelector(`[data-meta-push="${dataset}"]`);
  if (push) push.onclick = async () => {
    const pend = pendingMap(dataset);
    const rows = [...pend.values()];
    if (!rows.length) return;
    if (state.demo) return status('Demo mode: connect a real store before pushing.');
    if (prefConfirmPush() && !confirm(`Push ${rows.length} changed ${dataset.replace(/_/g, ' ')} row(s) to the store?`)) return;
    try {
      const r = await api32('update', { method: 'POST', body: { dataset, items: rows } });
      if (r.errors && r.errors.length) throw new Error(r.errors.slice(0, 3).join('; '));
      rows.forEach(row => pend.delete(String(row.id)));
      renderBadge(); saveCache(); rerender();
      status(`Pushed ${r.updated ?? rows.length} ${dataset.replace(/_/g, ' ')} row(s).`);
    } catch (e) { status('Push failed (changes kept locally): ' + e.message); }
  };
  const add = mount.querySelector(`[data-meta-add="${dataset}"]`);
  if (add) add.onclick = async () => {
    const item = o.newItem ? o.newItem() : null;
    if (!item) return;
    try {
      if (state.demo) {
        const rows = rowsFn();
        item.id = rows.reduce((m, r) => Math.max(m, +r.id || 0), 0) + 1;
        rows.push(item); saveCache(); rerender();
        return status(`Demo: added locally (id ${item.id}). Connect a store to create it for real.`);
      }
      const r = await api32('create', { method: 'POST', body: { dataset, item } });
      await refreshMeta().catch(() => {});
      rerender();
      status(`Created on the store${r.id ? ` (id ${r.id})` : ''}.`);
    } catch (e) { status('Create failed: ' + e.message); }
  };
  mount.querySelectorAll('[data-meta-del]').forEach(b => b.onclick = async () => {
    const id = b.dataset.metaDel;
    if (!confirm(`Delete ${dataset.replace(/_/g, ' ')} #${id}${state.demo ? ' from demo data' : ' from the store'}? This cannot be undone.`)) return;
    try {
      if (!state.demo) {
        const r = await api32('delete', { method: 'POST', body: { dataset, ids: [+id || id] } });
        if (r.errors && r.errors.length) throw new Error(r.errors.slice(0, 3).join('; '));
      }
      const rows = rowsFn();
      const i = rows.findIndex(r => String(r.id) === String(id));
      if (i >= 0) rows.splice(i, 1);
      pendingMap(dataset).delete(String(id));
      renderBadge(); saveCache(); rerender();
      status(`Deleted #${id}${state.demo ? ' (demo)' : ''}.`);
    } catch (e) { status('Delete failed: ' + e.message); }
  });
}

// ---------- ribbon ----------
function ribbonButtonHtml(id) {
  const [label, icon] = VIEW_DEFS[id];
  const locked = typeof ZenxLicense !== 'undefined' && ZenxLicense.isProTab(id) &&
    typeof unlocked === 'function' && !unlocked();
  return `<button data-view="${id}" class="${currentTab === id ? 'active' : ''} ${locked ? 'locked' : ''}"
    title="${esc(label)}${locked ? ' (Pro)' : ''} — right-click to ${getFavorites().includes(id) ? 'remove from' : 'add to'} Favorites">
    <span class="ric">${icon}</span><span class="rlabel">${esc(label)}</span></button>`;
}
function buildRibbon() {
  const tabs = $('#ribbonTabs');
  tabs.innerHTML = RIBBON_TABS.map(t =>
    `<button role="tab" data-ribbon="${t}" class="${t === currentRibbon ? 'active' : ''}">${t}</button>`).join('');
  tabs.querySelectorAll('[data-ribbon]').forEach(b => b.onclick = () => {
    currentRibbon = b.dataset.ribbon;
    buildRibbon();
    if (currentRibbon === 'Favorites') switchTab('favorites', { keepRibbon: true });
  });
  const ids = Object.keys(VIEW_DEFS).filter(id => VIEW_DEFS[id][2] === currentRibbon && id !== 'favorites' && viewVisible(id));
  const host = $('#ribbonButtons');
  if (currentRibbon === 'Favorites') {
    const favs = getFavorites().filter(viewVisible);
    host.innerHTML = favs.length ? favs.map(ribbonButtonHtml).join('')
      : '<span class="ribbon-empty">No favorites yet — right-click any ribbon button and choose “Add to Favorites”.</span>';
  } else {
    host.innerHTML = ids.map(ribbonButtonHtml).join('');
  }
  host.querySelectorAll('[data-view]').forEach(b => {
    b.onclick = () => activateView(b.dataset.view);
    b.oncontextmenu = e => { e.preventDefault(); showRibbonMenu(b.dataset.view, e.clientX, e.clientY); };
  });
}
function activateView(id) {
  if (VIEW_DEFS[id][3] === 'action') return runAction(id);
  switchTab(id, { keepRibbon: currentRibbon === 'Favorites' });
}
function showRibbonMenu(id, x, y) {
  const menu = $('#ribbonMenu');
  const isFav = getFavorites().includes(id);
  menu.innerHTML = `<button id="rmToggle">${isFav ? 'Remove from Favorites' : 'Add to Favorites'}</button>
    <button id="rmOpen">Open ${esc(viewLabel(id))}</button>`;
  menu.hidden = false;
  menu.style.left = Math.min(x, window.innerWidth - 230) + 'px';
  menu.style.top = y + 'px';
  menu.querySelector('#rmToggle').onclick = () => {
    setFavorites(toggleFavorite(getFavorites(), id));
    menu.hidden = true; buildRibbon();
    if (currentTab === 'favorites') renderFavorites();
    status(isFav ? `Removed ${viewLabel(id)} from Favorites.` : `Pinned ${viewLabel(id)} to Favorites.`);
  };
  menu.querySelector('#rmOpen').onclick = () => { menu.hidden = true; activateView(id); };
  const close = e => { if (!menu.contains(e.target)) { menu.hidden = true; document.removeEventListener('click', close); } };
  setTimeout(() => document.addEventListener('click', close), 0);
}
function renderFavorites() {
  const mount = $('#tab-favorites');
  const favs = getFavorites();
  mount.innerHTML = viewHead('Favorites', 'Your pinned ribbon buttons. Right-click any ribbon button to add or remove a favorite.') +
    (favs.length ? '<div class="fav-grid">' + favs.map((id, i) => {
      const [label, icon, tab] = VIEW_DEFS[id];
      const locked = ZenxLicense.isProTab(id) && !unlocked();
      return `<div class="fav-card">
        <button class="fav-open" data-fav-open="${id}"><span class="ric">${icon}</span>
        <span>${esc(label)}${locked ? ' 🔒' : ''}</span><small>${esc(tab)}</small></button>
        <div class="fav-tools">
          <button data-fav-up="${id}" ${i === 0 ? 'disabled' : ''} title="Move up">↑</button>
          <button data-fav-down="${id}" ${i === favs.length - 1 ? 'disabled' : ''} title="Move down">↓</button>
          <button data-fav-remove="${id}" title="Remove from Favorites">✕ Remove</button>
        </div></div>`;
    }).join('') + '</div>'
    : `<div class="lock-panel"><div class="big">★</div><h2>No favorites yet</h2>
       <p>Right-click any button on the Store, Reports, Tools, Addons, Settings or Links ribbon
       and choose <b>Add to Favorites</b>. Your favorites stay pinned here, in your order,
       on this computer.</p></div>`);
  mount.querySelectorAll('[data-fav-open]').forEach(b => b.onclick = () => activateView(b.dataset.favOpen));
  mount.querySelectorAll('[data-fav-up]').forEach(b => b.onclick = () => { setFavorites(moveFavorite(getFavorites(), b.dataset.favUp, -1)); renderFavorites(); buildRibbon(); });
  mount.querySelectorAll('[data-fav-down]').forEach(b => b.onclick = () => { setFavorites(moveFavorite(getFavorites(), b.dataset.favDown, 1)); renderFavorites(); buildRibbon(); });
  mount.querySelectorAll('[data-fav-remove]').forEach(b => b.onclick = () => { setFavorites(toggleFavorite(getFavorites(), b.dataset.favRemove)); renderFavorites(); buildRibbon(); });
}

// ---------- ribbon actions (Tools / Links) ----------
async function runAction(id) {
  try {
    if (id === 'getdata') return await pullAll();
    if (id === 'postdata') return await postAllPending();
    if (id === 'clearchanges') return clearAllChanges();
    if (id === 'openstore' || id === 'openadmin') return openStoreLink(id === 'openadmin');
  } catch (e) { status('Failed: ' + e.message); }
}
async function postAllPending() {
  if (state.demo) return status('Demo mode: connect a real store before posting changes.');
  if (!totalPending()) return status('Nothing pending — make an edit first, then Post Changes to Web.');
  if (prefConfirmPush() && !confirm(`Post all ${totalPending()} pending change(s) to the store?`)) return;
  const notes = [];
  if (state.changed.size) {
    const cap = capFor('productsPush');
    const items = [...state.changed.values()].slice(0, cap);
    for (let i = 0; i < items.length; i += 200) {
      const r = await api('bulk_products', { method: 'POST', body: { items: items.slice(i, i + 200) } });
      if (r.errors && r.errors.length) throw new Error(r.errors.slice(0, 3).join('; '));
    }
    items.forEach(p => state.changed.delete(String(p.id)));
    notes.push(`${items.length} product(s)`);
  }
  for (const key of Object.keys(state.pending)) {
    const pend = state.pending[key];
    if (!pend.size) continue;
    const grid = Object.values(grids).find(g => g.pendingKey === key);
    const cap = capFor(key === 'orders' ? 'ordersPush' : key === 'customers' ? 'customersPush' : 'datasetPush');
    const rows = [...pend.values()].slice(0, cap);
    const editableKeys = grid ? grid.cols.filter(c => c.editable).map(c => c.k) : null;
    const items = rows.map(r => grid && grid.pickItem ? grid.pickItem(r)
      : editableKeys ? Object.fromEntries([['id', r.id], ...editableKeys.map(k => [k, r[k]])])
      : r);
    for (let i = 0; i < items.length; i += 200) {
      const r = await api32('update', { method: 'POST', body: { dataset: key, items: items.slice(i, i + 200) } });
      if (r.errors && r.errors.length) throw new Error(r.errors.slice(0, 3).join('; '));
    }
    rows.forEach(r => pend.delete(String(r.id)));
    notes.push(`${rows.length} ${key.replace(/_/g, ' ')}`);
  }
  saveCache(); renderAll();
  status(`Posted to web: ${notes.join(', ')}.` +
    (totalPending() ? ` ${totalPending()} still pending (free-edition push limit) — post again or go Pro.` : ''));
}
function clearAllChanges() {
  if (!totalPending()) return status('No pending changes to clear.');
  if (!confirm(`Clear all ${totalPending()} pending change(s)? They have not been posted to the store and will be lost. The pulled store data stays.`)) return;
  state.changed.clear(); state.pending = {};
  saveCache(); renderAll();
  status('Pending changes cleared. Pull again (Get Data from Web) to refresh from the store.');
}
function openStoreLink(admin) {
  const base = $('#storeUrl').value.trim().replace(/\/+$/, '');
  if (!base) return status('Enter your store URL at the top first, then use Links.');
  let path = '';
  if (admin) {
    path = savedAdminPath(base);
    if (!path) {
      const answer = prompt('What is the admin folder for this store?\n' +
        'Type the folder name (e.g. admin) or paste your full admin URL. ' +
        'It is remembered for this store — change it anytime in Settings → Preferences.', '');
      if (answer === null) return status('Open Admin cancelled — no admin folder set for this store yet.');
      path = normalizeAdminPath(answer, base);
      if (!path) return status('No admin folder entered. Set it in Settings → Preferences, then try Open Admin again.');
      rememberAdminPath(base, path);
    }
  }
  const url = admin ? base + '/' + path + '/' : base + '/';
  if (window.zenx.openExternal) window.zenx.openExternal(url).catch(e => status('Could not open browser: ' + e.message));
  else window.open(url, '_blank');
  status(`Opening ${admin ? 'store admin' : 'store'}: ${url}`);
}

// No Free edition, no trial, no popup, no promo banner — fully unlocked.
function applyPromo() {}
function wirePromo() {}

// ---------- theme ----------
// One list, three places to pick it: the 🎨 picker in the title bar,
// Settings → Theme, and Settings → Preferences. All save the same pref.
const THEMES = [['zenx-navy', 'zenX Navy', 'The classic zenX look — navy ribbon, amber accents.'],
  ['light', 'Light', 'Bright, plain, easy on a sunny shop counter.'],
  ['dark', 'Dark', 'Dark workspace for evenings and dim offices.']];
function applyTheme() {
  const cur = THEMES.some(([id]) => id === prefs().theme) ? prefs().theme : 'zenx-navy';
  document.body.dataset.theme = cur;
  const sel = document.querySelector('#themeSelect');
  if (sel && sel.value !== cur) sel.value = cur;
  const pf = document.querySelector('#pfTheme');
  if (pf && pf.value !== cur) pf.value = cur;
}
function setTheme(id) {
  if (!THEMES.some(([t]) => t === id)) id = 'zenx-navy';
  savePrefs({ theme: id });
  applyTheme();
  const label = (THEMES.find(([t]) => t === id) || [])[1] || id;
  status(`Theme set to ${label}.`);
  if (typeof currentTab !== 'undefined' && currentTab === 'theme') renderTheme();
}
function wireThemePicker() {
  const sel = document.querySelector('#themeSelect');
  if (sel && !sel.dataset.wired) {
    sel.dataset.wired = '1';
    sel.onchange = () => setTheme(sel.value);
  }
  applyTheme();
}

// ---------- Store: Product Types / SaleMaker / Store Language ----------
function renderProductTypes() {
  const mount = $('#tab-producttypes');
  mount.innerHTML = viewHead('Product Types', 'Zen Cart product types from the store (read-only here — add or change types in Zen Cart admin → Catalog → Product Types).') +
    simpleTable(state.meta.product_types) +
    '<p class="hint">The Store Manager API does not write product types, so this list is read-only. Everything else about a product — including its type id — is editable in the product inspector (all database fields).</p>';
}
function saleCatIds(value) {
  return String(value || '').split(',').map(v => v.trim()).filter(Boolean);
}
function saleCatNames(value) {
  const byId = new Map((state.categories || []).map(c => [String(c.id), c]));
  const ids = saleCatIds(value);
  if (!ids.length) return '(none)';
  const names = ids.slice(0, 3).map(id => {
    const c = byId.get(id);
    return c ? c.name : ('#' + id);
  });
  return names.join(', ') + (ids.length > 3 ? ` +${ids.length - 3} more` : '');
}
function saleCatDescendants(selectedIds) {
  const kids = new Map();
  for (const c of state.categories || []) {
    const p = String(c.parent_id || 0);
    if (!kids.has(p)) kids.set(p, []);
    kids.get(p).push(String(c.id));
  }
  const out = [];
  const seen = new Set();
  const walk = id => {
    if (seen.has(id)) return;
    seen.add(id); out.push(id);
    for (const k of kids.get(id) || []) walk(k);
  };
  selectedIds.forEach(walk);
  return out;
}
function openSaleCategoryPicker(row, onDone) {
  const selected = new Set(saleCatIds(row.sale_categories_selected ?? row.categories_selected));
  let dlg = $('#saleCatDialog');
  if (!dlg) {
    dlg = document.createElement('dialog');
    dlg.id = 'saleCatDialog';
    dlg.style.cssText = 'width:min(640px,92vw);max-height:86vh;border:1px solid #b9c6d6;border-radius:12px;padding:16px';
    document.body.appendChild(dlg);
  }
  const cats = [...(state.categories || [])].sort((a, b) =>
    String(a.path || a.name).localeCompare(String(b.path || b.name)));
  dlg.innerHTML = `<h3 style="margin:0 0 4px">Sale categories — ${esc(row.sale_name || row.name || '')}</h3>
    <p class="muted" style="margin:0 0 10px">Tick the categories this sale applies to. Subcategories are included automatically, like Zen Cart SaleMaker.</p>
    <input id="saleCatSearch" placeholder="Search categories…" style="width:100%;margin-bottom:8px">
    <div id="saleCatList" style="overflow:auto;max-height:46vh;border:1px solid #d4deea;border-radius:8px;padding:6px"></div>
    <p class="muted" id="saleCatCount"></p>
    <div style="display:flex;gap:8px;justify-content:flex-end">
      <button id="saleCatCancel">Cancel</button>
      <button class="primary" id="saleCatSave">Use these categories</button>
    </div>`;
  const list = dlg.querySelector('#saleCatList');
  const count = dlg.querySelector('#saleCatCount');
  const paint = () => {
    const q = dlg.querySelector('#saleCatSearch').value.trim().toLowerCase();
    const shown = cats.filter(c => !q
      || String(c.path || c.name).toLowerCase().includes(q)).slice(0, 400);
    list.innerHTML = shown.map(c => `<label style="display:flex;gap:8px;align-items:center;padding:3px 4px;font-weight:400">
      <input type="checkbox" data-sale-cat="${esc(c.id)}" ${selected.has(String(c.id)) ? 'checked' : ''} style="width:auto">
      <span>${esc(c.path || c.name)} <span class="muted">(#${esc(c.id)})</span></span></label>`).join('')
      || '<p class="muted">No categories match.</p>';
    list.querySelectorAll('[data-sale-cat]').forEach(cb => cb.onchange = () => {
      cb.checked ? selected.add(cb.dataset.saleCat) : selected.delete(cb.dataset.saleCat);
      count.textContent = `${selected.size} selected (${saleCatDescendants([...selected]).length} incl. subcategories)`;
    });
    count.textContent = `${selected.size} selected (${saleCatDescendants([...selected]).length} incl. subcategories)`;
  };
  dlg.querySelector('#saleCatSearch').addEventListener('input', paint);
  dlg.querySelector('#saleCatCancel').onclick = () => dlg.close();
  dlg.querySelector('#saleCatSave').onclick = () => {
    const ids = [...selected];
    // Zen Cart format: selected = plain comma list, all = comma-wrapped
    // expanded list including every subcategory.
    row.sale_categories_selected = ids.join(',');
    row.sale_categories_all = ids.length ? ',' + saleCatDescendants(ids).join(',') + ',' : '';
    dlg.close();
    onDone();
  };
  paint();
  dlg.showModal();
}
function renderSalemaker() {
  const mount = $('#tab-salemaker');
  mount.innerHTML = viewHead('SaleMaker', 'Category-wide sales. Deduction type: 0 = % off, 1 = $ off, 2 = new price. Dates YYYY-MM-DD. Use the Categories button to pick by name.') +
    '<div id="salemakerGrid"></div>';
  const host = mount.querySelector('#salemakerGrid');
  host.innerHTML = metaGridHtml('salemakers', state.meta.salemakers,
    { addLabel: 'Add sale', note: 'edit cells, then Push salemakers' });
  wireMetaGrid(host, 'salemakers', () => state.meta.salemakers, {
    rerender: renderSalemaker,
    newItem: () => {
      const name = prompt('New SaleMaker sale name:'); if (!name) return null;
      return { sale_name: name, sale_deduction_value: 10, sale_deduction_type: 0,
        sale_categories_selected: '', sale_categories_all: '',
        sale_date_start: new Date().toISOString().slice(0, 10), sale_date_end: '', sale_status: 1 };
    }
  });
  // Replace raw category-ID cells with a name button + picker.
  host.querySelectorAll('tbody tr').forEach(tr => {
    const row = (state.meta.salemakers || []).find(r => String(r.id) === tr.dataset.id);
    if (!row) return;
    for (const field of ['sale_categories_selected', 'sale_categories_all']) {
      const inp = tr.querySelector(`[data-meta-f="${field}"]`);
      if (!inp) continue;
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.title = 'Pick categories by name';
      btn.textContent = field === 'sale_categories_selected'
        ? '📂 ' + saleCatNames(row[field])
        : saleCatIds(row[field]).length + ' incl. subcats';
      btn.onclick = () => openSaleCategoryPicker(row, () => {
        pendingMap('salemakers').set(String(row.id), row);
        renderBadge(); saveCache(); renderSalemaker();
        status('Sale categories set locally — Push salemakers to save on the store.');
      });
      inp.replaceWith(btn);
    }
  });
}
function renderStoreLanguage() {
  const mount = $('#tab-storelanguage');
  mount.innerHTML = viewHead('Store Language', 'Languages installed on the store. The default language is set in Store Configuration Advanced (DEFAULT_LANGUAGE).') +
    '<div id="languageGrid"></div>';
  const host = mount.querySelector('#languageGrid');
  host.innerHTML = metaGridHtml('languages', state.meta.languages,
    { addLabel: 'Add language', note: 'edit cells, then Push languages' });
  wireMetaGrid(host, 'languages', () => state.meta.languages, {
    rerender: renderStoreLanguage,
    newItem: () => {
      const name = prompt('Language name (e.g. Français):'); if (!name) return null;
      const code = prompt('Language code (e.g. fr):', ''); if (!code) return null;
      return { name, code, image: 'icon.gif', directory: name.toLowerCase(), sort_order: 0 };
    }
  });
}

// ---------- Store: Email Templates ----------
let emailTplSelected = null;
async function loadEmailTemplates() {
  if (state.demo) return state.emailTemplates;
  const r = await api32('email_templates');
  state.emailTemplates = r.items || [];
  saveCache();
  return state.emailTemplates;
}
function renderEmailTemplates() {
  const mount = $('#tab-emailtemplates');
  const items = state.emailTemplates || [];
  if (!items.length) {
    mount.innerHTML = viewHead('Email Templates', 'The store email templates (HTML and text).') +
      `<p class="muted">${state.demo ? 'No demo templates.' : 'No templates pulled yet.'}</p>
       <p><button class="primary" id="etLoad">Load templates from store</button></p>`;
    const b = mount.querySelector('#etLoad');
    if (b) b.onclick = () => loadEmailTemplates().then(renderEmailTemplates)
      .catch(e => status('Could not load email templates: ' + e.message));
    return;
  }
  if (!items.some(t => String(t.id) === String(emailTplSelected))) emailTplSelected = items[0].id;
  const tpl = items.find(t => String(t.id) === String(emailTplSelected));
  mount.innerHTML = viewHead('Email Templates', 'Pick a template, edit it, preview it, save it (a backup is kept on the store), or send yourself a test.') + `
  <div class="et-layout">
    <div class="et-list">${items.map(t => `<button data-et="${esc(t.id)}" class="${String(t.id) === String(tpl.id) ? 'active' : ''}">
      <b>${esc(t.name || t.id)}</b><small>${esc(t.path || '')} · ${esc(t.type || '')}${t.modified ? ' · ' + esc(t.modified) : ''}${t.writable === false ? ' · read-only' : ''}</small></button>`).join('')}
      <button id="etRefresh">↻ Reload from store</button></div>
    <div class="et-main">
      <div class="toolbar"><strong>${esc(tpl.name || tpl.id)}</strong>
        <span class="muted">${esc(tpl.path || '')}</span>
        <button id="etSave" class="primary" ${tpl.writable === false ? 'disabled title="This template file is not writable on the store"' : ''}>Save template</button>
        <button id="etTest">Send test…</button></div>
      <div class="chips">${(tpl.placeholders || []).map(p =>
        `<button class="chip" data-et-ph="${esc(p)}" title="Insert at cursor">${esc(p)}</button>`).join('') ||
        '<span class="muted">No placeholders listed for this template.</span>'}</div>
      <textarea id="etContent" class="code" spellcheck="false" ${tpl.writable === false ? 'readonly' : ''}>${esc(tpl.content || '')}</textarea>
      <h3>Preview</h3>
      <div id="etPreview"></div>
    </div>
  </div>`;
  const ta = mount.querySelector('#etContent');
  const preview = () => {
    const host = mount.querySelector('#etPreview');
    if (String(tpl.type).toLowerCase().includes('text') || /\.txt$/i.test(tpl.path || ''))
      host.innerHTML = `<pre class="code-preview">${esc(ta.value)}</pre>`;
    else host.innerHTML = `<iframe class="et-frame" sandbox title="Email template preview"></iframe>`;
    const frame = host.querySelector('iframe');
    if (frame) frame.srcdoc = ta.value;
  };
  preview();
  ta.addEventListener('input', preview);
  mount.querySelectorAll('[data-et]').forEach(b => b.onclick = () => { emailTplSelected = b.dataset.et; renderEmailTemplates(); });
  mount.querySelectorAll('[data-et-ph]').forEach(b => b.onclick = () => {
    const ph = b.dataset.etPh;
    const start = ta.selectionStart || ta.value.length;
    ta.value = ta.value.slice(0, start) + ph + ta.value.slice(ta.selectionEnd || start);
    ta.focus(); ta.selectionStart = ta.selectionEnd = start + ph.length;
    preview();
  });
  mount.querySelector('#etRefresh').onclick = () => loadEmailTemplates().then(renderEmailTemplates)
    .catch(e => status('Could not load email templates: ' + e.message));
  mount.querySelector('#etSave').onclick = async () => {
    if (!confirm(`Save “${tpl.name || tpl.id}” to the store? The store keeps a backup of the current file.`)) return;
    if (state.demo) { tpl.content = ta.value; saveCache(); return status('Demo: template saved locally. Connect a store to save for real.'); }
    try {
      const r = await api32('email_template_save', { method: 'POST', body: { id: tpl.id, content: ta.value } });
      tpl.content = ta.value; saveCache();
      status(`Template saved.${r.backup ? ` Backup kept on the store: ${r.backup}` : ''}`);
    } catch (e) { status('Save failed: ' + e.message); }
  };
  mount.querySelector('#etTest').onclick = async () => {
    const to = prompt('Send a test of this template to (email address):', '');
    if (!to) return;
    const subject = prompt('Test subject:', `[Test] ${tpl.name || tpl.id}`);
    if (subject === null) return;
    if (!confirm(`Send a test email to ${to}? Nothing is sent until you confirm.`)) return;
    if (state.demo) return status(`Demo: test email to ${to} would be sent from the store. Nothing was sent.`);
    try {
      await api32('email_template_test', { method: 'POST', body: { id: tpl.id, to, subject, body: ta.value } });
      status(`Test email sent to ${to}.`);
    } catch (e) { status('Test email failed: ' + e.message); }
  };
}

// ---------- Store: Import/Export (central) ----------
const IE_DATASETS = {
  products: () => state.products, customers: () => state.customers,
  categories: () => state.categories, manufacturers: () => state.manufacturers,
  coupons: () => state.coupons, specials: () => state.specials, featured: () => state.featured,
  orders: () => state.orders, options: () => state.options, option_values: () => state.option_values
};
function renderImportExport() {
  const mount = $('#tab-importexport');
  mount.innerHTML = viewHead('Import/Export', 'One place to export any dataset, or import products and customers. Every grid also has its own Export/Import buttons.') + `
  <div class="addform">
    <label>Dataset<select id="ieDataset">${Object.keys(IE_DATASETS).map(k =>
      `<option value="${k}">${k.replace(/_/g, ' ')} (${IE_DATASETS[k]().length.toLocaleString()} rows)</option>`).join('')}</select></label>
    <label>Format<select id="ieFormat">${FORMAT_OPTS}</select></label>
    <button id="ieExport" class="primary">Export dataset</button>
  </div>
  <div class="addform">
    <strong>Import</strong>
    <button id="ieImportProducts">Import products…</button>
    <button id="ieImportCustomers">Import customers…</button>
    <span class="hint">Products match by id, then model. Customers match by id, then email. Imported changes stay local until you Push / Post Changes to Web.</span>
  </div>
  <p class="hint">Export and import are unlimited.</p>`;
  mount.querySelector('#ieExport').onclick = async () => {
    const key = mount.querySelector('#ieDataset').value;
    const rows = IE_DATASETS[key]();
    const cols = rows.length ? Object.keys(rows[0]).filter(c => !c.startsWith('_')) : [];
    await exportRows(rows, cols, mount.querySelector('#ieFormat').value, 'zenx-' + key.replace(/_/g, '-'), key);
  };
  mount.querySelector('#ieImportProducts').onclick = () =>
    importProducts().catch(e => status('Import failed: ' + e.message));
  mount.querySelector('#ieImportCustomers').onclick = async () => {
    try {
      const f = await importRows();
      if (!f) return;
      const cap = capFor('importRows');
      let matched = 0, changed = 0;
      for (const r of f.rows.slice(0, cap)) {
        const row = state.customers.find(c =>
          (r.id && String(c.id) === String(r.id)) || (r.email && c.email === r.email));
        if (!row) continue;
        matched++;
        let dirty = false;
        for (const k of ['firstname', 'lastname', 'telephone']) {
          if (r[k] !== undefined && r[k] !== '' && String(row[k] ?? '') !== String(r[k])) { row[k] = r[k]; dirty = true; }
        }
        if (r.newsletter !== undefined && r.newsletter !== '' && +row.newsletter !== parseInt(r.newsletter, 10)) {
          row.newsletter = parseInt(r.newsletter, 10); dirty = true;
        }
        if (dirty) { changed++; pendingMap('customers').set(String(row.id), row); }
      }
      renderAll(); saveCache();
      status(`Import ${f.name}: ${f.rows.length} rows, ${matched} matched, ${changed} changed locally. Push customers to save.`);
    } catch (e) { status('Import failed: ' + e.message); }
  };
}

// ---------- Store: Customers add form ----------
function renderCustomerAdd() {
  const host = $('#customerAddHost');
  if (!host || host.dataset.built) return;
  host.dataset.built = '1';
  host.innerHTML = `<div class="addform"><strong>Add customer:</strong>
    <label>First name<input id="cu-first"></label>
    <label>Last name<input id="cu-last"></label>
    <label>Email<input id="cu-email" type="email"></label>
    <label>Telephone<input id="cu-phone"></label>
    <label>Newsletter<select id="cu-news"><option value="0">No</option><option value="1">Yes</option></select></label>
    <button id="cu-add" class="primary">＋ Add Customer</button>
    <span class="hint">No password is set here — the customer can use “forgot password” on the store, or set one in Zen Cart admin.</span></div>`;
  host.querySelector('#cu-add').onclick = async () => {
    const item = { firstname: $('#cu-first').value.trim(), lastname: $('#cu-last').value.trim(),
      email: $('#cu-email').value.trim(), telephone: $('#cu-phone').value.trim(),
      newsletter: +$('#cu-news').value };
    // Full name typed in the first-name box: split it instead of
    // failing on the store for a missing last name.
    if (!item.lastname) {
      const m = item.firstname.match(/^(.*\S)\s+(\S+)$/);
      if (m) { item.firstname = m[1]; item.lastname = m[2]; }
    }
    if (!item.firstname || !item.email) return status('Enter at least a first name and an email for the new customer.');
    if (!confirm(`Add customer ${item.firstname} ${item.lastname} <${item.email}>${state.demo ? ' to demo data' : ' to the store'}?`)) return;
    try {
      await createItem('customers', item,
        { ...item, created: new Date().toISOString().slice(0, 10), group: 'Retail' },
        `customer ${item.firstname} ${item.lastname}`);
      ['cu-first', 'cu-last', 'cu-email', 'cu-phone'].forEach(id => $('#' + id).value = '');
    } catch (e) { status('Add customer failed: ' + e.message); }
  };
}

// ---------- Store: Orders tools (create / edit / delete / print / email / label) ----------
let orderWork = null; // {mode:'create'|'edit'|'detail', id, detail, items[], ...}
function selectedOrder() {
  const rows = grids.orders ? selectedRows(grids.orders) : [];
  return rows[0] || null;
}
function demoOrderDetail(order) {
  const p = state.products[0] || { id: 0, name: 'Demo product', model: 'DEMO', price: 0 };
  const p2 = state.products[2] || p;
  const items = [
    { products_id: p.id, name: p.name, model: p.model, qty: 2, price: +p.price, attributes: '' },
    { products_id: p2.id, name: p2.name, model: p2.model, qty: 1, price: +p2.price, attributes: 'Color: Honey Pecan' }
  ];
  const subtotal = items.reduce((s, i) => s + i.qty * i.price, 0);
  const demoAddr = { name: order.customer || 'Demo Customer', company: '',
    street_address: '7105 US-19', suburb: '', city: 'New Port Richey',
    postcode: '34652', state: 'FL', country: 'United States' };
  return {
    addresses: { customer: { ...demoAddr, email: order.email || '', telephone: '' },
      delivery: { ...demoAddr }, billing: { ...demoAddr } },
    order: { ...order },
    products: items,
    totals: [
      { title: 'Sub-Total:', value: subtotal },
      { title: 'Shipping:', value: 9.65 },
      { title: 'Total:', value: +(order.total || subtotal + 9.65) }
    ],
    history: [
      { date: order.date, status: 'Pending', comments: 'Order received (demo).' },
      { date: order.date, status: order.status || 'Pending', comments: '' }
    ]
  };
}
// order_detail returns raw Zen Cart rows (products_name, products_quantity,
// final_price, attributes as an array, customers_name, ...). The editor
// expects {name, model, qty, price, attributes:string}; without this map
// every real order opened with blank lines and $0.00 totals (Dec 19).
function normalizeOrderDetail(d) {
  if (!d) return d;
  const o = d.order || {};
  d.order = { ...o,
    id: o.id ?? o.orders_id,
    customers_id: o.customers_id ?? '',
    customer: o.customer ?? o.customers_name ?? '',
    email: o.email ?? o.customers_email_address ?? '',
    date: o.date ?? o.date_purchased ?? '',
    status_id: o.status_id ?? o.orders_status ?? 1,
    status: o.status ?? o.status_name ?? '',
    payment_method: o.payment_method ?? '',
    shipping_method: o.shipping_method ?? o.shipping_module ?? '',
    total: +(o.total ?? o.order_total ?? 0) || 0 };
  d.products = (d.products || []).map(i => {
    // Attribute rows are kept whole (price/prefix/weight/free/discounted/
    // onetime) so an edit round-trips them; the text form is display
    // only. The value column is products_options_values (plural) — the
    // singular key read before blanked every attribute value.
    const attrRows = Array.isArray(i.attributes) ? i.attributes : null;
    const attrText = attrRows
      ? attrRows.map(a => [a.products_options ?? a.option ?? a.name ?? '',
          a.products_options_values ?? a.products_options_value ?? a.value ?? '']
          .filter(Boolean).join(': ')).join('; ')
      : (i.attributes || '');
    const finalPrice = +(i.price ?? i.final_price ?? i.products_price ?? 0) || 0;
    return {
      ...i,
      products_id: i.products_id ?? i.id ?? 0,
      orders_products_id: i.orders_products_id ?? 0,
      name: i.name ?? i.products_name ?? '',
      model: i.model ?? i.products_model ?? '',
      qty: +(i.qty ?? i.products_quantity ?? 1) || 1,
      price: finalPrice,
      base_price: +(i.products_price ?? finalPrice) || 0,
      final_price_original: finalPrice,
      tax: +(i.tax ?? i.products_tax ?? 0) || 0,
      onetime_charges: +(i.onetime_charges ?? 0) || 0,
      products_prid: i.products_prid ?? String(i.products_id ?? i.id ?? ''),
      attribute_rows: attrRows,
      attributes: attrText,
      attributes_original: attrText };
  });
  d.totals = (d.totals || []).map(t => ({ ...t,
    title: t.title ?? '', value: +t.value || 0, class: t.class ?? '' }));
  d.history = (d.history || d.status_history || []).map(h => ({
    Date: h.Date ?? h.date ?? h.date_added ?? '',
    Status: h.Status ?? h.status ?? h.status_name ?? h.orders_status_id ?? '',
    Comments: h.Comments ?? h.comments ?? '' }));
  return d;
}
async function loadOrderDetail(id) {
  if (state.demo) {
    const order = state.orders.find(o => String(o.id) === String(id));
    if (!order) throw new Error('Order not found in demo data.');
    return normalizeOrderDetail(demoOrderDetail(order));
  }
  return normalizeOrderDetail(await api32('order_detail', { query: { id } }));
}
function orderItemsTotals(items, shippingCost, detail) {
  // One-time charges are part of the subtotal (Zen Cart core and the
  // plugin both count them); leaving them out showed a lower total in
  // the editor than the server saved.
  const subtotal = items.reduce((s, i) => s + (+i.qty || 0) * (+i.price || 0)
    + (+i.onetime_charges || 0), 0);
  const tax = items.reduce((s, i) => s + (+i.qty || 0) * (+i.price || 0) * (+i.tax || 0) / 100, 0);
  const preserved = preservedTotals(detail);
  const preservedSum = preserved.reduce((s, t) => s + (+t.value || 0), 0);
  return { subtotal, tax, shipping: +shippingCost || 0, preserved, preservedSum,
    total: subtotal + tax + (+shippingCost || 0) + preservedSum };
}
function renderOrderTools() {
  const host = $('#orderToolsHost');
  if (!host || host.dataset.built) return;
  host.dataset.built = '1';
  host.innerHTML = `<div class="toolbar order-tools">
      <button id="ordCreate" class="primary">＋ Create New Order</button>
      <button id="ordEdit">✎ Edit Order</button>
      <button id="ordDetails">Order Details</button>
      <button id="ordInvoice">🧾 Invoice</button>
      <button id="ordPacking">📦 Packing Slip</button>
      <button id="ordCredit">↩ Credit Memo</button>
      <button id="ordDocTpl">Doc templates…</button>
      <button id="ordEmail">✉ Send Email</button>
      <button id="ordLabel">🚚 Create Shipping Label</button>
      <button id="ordAddCustomer">＋ Add Customer</button>
      <button id="ordDelete" class="danger">Delete Order</button>
      <span class="hint">Tick one order in the grid for Edit / Details / Invoice / Packing Slip / Credit Memo / Email / Label / Delete.</span>
    </div>
    <div id="orderWorkHost"></div>`;
  const need = fn => async () => {
    const o = selectedOrder();
    if (!o) return status('Tick one order in the grid first.');
    try { await fn(o); } catch (e) { status('Failed: ' + e.message); }
  };
  host.querySelector('#ordCreate').onclick = () => openOrderEditor('create');
  host.querySelector('#ordEdit').onclick = need(o => openOrderEditor('edit', o));
  host.querySelector('#ordDetails').onclick = need(o => openOrderEditor('detail', o));
  host.querySelector('#ordInvoice').onclick = need(o => printOrder(o, 'invoice'));
  host.querySelector('#ordPacking').onclick = need(o => printOrder(o, 'packing'));
  host.querySelector('#ordCredit').onclick = need(o => printOrder(o, 'credit'));
  host.querySelector('#ordDocTpl').onclick = () => renderDocTemplates(host.querySelector('#orderWorkHost'));
  host.querySelector('#ordEmail').onclick = need(o => emailOrder(o));
  host.querySelector('#ordLabel').onclick = need(o => openShippingLabel(o.id));
  host.querySelector('#ordAddCustomer').onclick = () => switchTab('customers');
  host.querySelector('#ordDelete').onclick = need(o => deleteOrder(o));
}
async function deleteOrder(order) {
  const typed = prompt(`Delete order #${order.id} (${order.customer}, ${money(order.total)})?\nThis cannot be undone. Type DELETE to confirm:`);
  if (typed !== 'DELETE') return status('Delete cancelled — you must type DELETE exactly.');
  if (state.demo) {
    state.orders = state.orders.filter(o => String(o.id) !== String(order.id));
    renderAll(); saveCache();
    return status(`Demo: order #${order.id} deleted locally.`);
  }
  await api32('order_delete', { method: 'POST', body: { id: order.id, confirm: 'DELETE' } });
  await refreshDataset('orders').catch(() => {});
  renderAll(); saveCache();
  status(`Order #${order.id} deleted.`);
}
async function emailOrder(order) {
  const to = prompt(`Send email about order #${order.id} to:`, order.email || '');
  if (!to) return;
  const subject = prompt('Subject:', `Your order #${order.id}`);
  if (subject === null) return;
  const body = prompt('Message:', `Hello ${order.customer},\n\nAbout your order #${order.id}:\n`);
  if (body === null) return;
  if (!confirm(`Send this email to ${to}? Nothing is sent until you confirm.`)) return;
  if (state.demo) return status(`Demo: email to ${to} would be sent from the store. Nothing was sent.`);
  await api32('order_email', { method: 'POST', body: { id: order.id, to, subject, body } });
  status(`Email sent to ${to} about order #${order.id}.`);
}
// Flexible order-document templates (invoice / packing slip / credit
// memo): header line, footer and the default credit-memo reason are
// editable in Orders → Doc templates and saved on this computer.
const DOC_TPL_DEFAULTS = { header: '', footer: 'Thank you for your business.',
  creditReason: 'Returned / cancelled items', creditFooter:
  'This credit memo applies to the order above. Keep it with your records.' };
const docTemplates = () => ({ ...DOC_TPL_DEFAULTS, ...lsGet('zenx-doc-templates-v1', {}) });
function renderDocTemplates(host) {
  const t = docTemplates();
  host.innerHTML = `<div class="order-editor" id="docTplPanel">
    <h3 style="margin:0 0 8px">Order document templates</h3>
    <p class="hint">Used on Invoice, Packing Slip and Credit Memo printouts. Saved on this computer only.</p>
    <label class="insp-field">Header line (under store name — address / phone)
      <input id="dtHeader" value="${esc(t.header)}" placeholder="7105 US-19, New Port Richey, FL 34652 · 727-807-9516"></label>
    <label class="insp-field">Invoice / packing slip footer
      <input id="dtFooter" value="${esc(t.footer)}"></label>
    <label class="insp-field">Default credit memo reason
      <input id="dtCreditReason" value="${esc(t.creditReason)}"></label>
    <label class="insp-field">Credit memo footer
      <input id="dtCreditFooter" value="${esc(t.creditFooter)}"></label>
    <div class="toolbar"><button id="dtSave" class="primary">Save templates</button>
    <button id="dtClose">Close</button></div></div>`;
  host.querySelector('#dtSave').onclick = () => {
    lsSet('zenx-doc-templates-v1', {
      header: host.querySelector('#dtHeader').value.trim(),
      footer: host.querySelector('#dtFooter').value.trim(),
      creditReason: host.querySelector('#dtCreditReason').value.trim(),
      creditFooter: host.querySelector('#dtCreditFooter').value.trim() });
    status('Document templates saved on this computer.');
    host.innerHTML = '';
  };
  host.querySelector('#dtClose').onclick = () => { host.innerHTML = ''; };
  host.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
function orderDocHtml(detail, kind, opts) {
  const o = detail.order || {};
  const tpl = docTemplates();
  const isCredit = kind === 'credit';
  const credit = isCredit ? creditMemoLines(detail) : null;
  const items = isCredit ? credit.items : (detail.products || []);
  const totals = isCredit ? credit.totals : (detail.totals || []);
  const showPrices = kind === 'invoice' || isCredit;
  const title = isCredit ? 'Credit Memo' : kind === 'invoice' ? 'Invoice' : 'Packing Slip';
  const docMoney = v => (+v < 0 ? '-' : '') + money(Math.abs(+v || 0));
  const reason = (opts && opts.reason) || tpl.creditReason;
  const creditDate = (opts && opts.date) || new Date().toISOString().slice(0, 10);
  const addrs = orderAddressBlocks(detail);
  const addrBlock = (label, addr) => {
    const lines = formatAddressLines(addr);
    return lines.length
      ? `<div style="flex:1;min-width:200px"><b>${label}</b><br>${lines.map(esc).join('<br>')}</div>` : '';
  };
  const addrHtml = `<div style="display:flex;gap:24px;flex-wrap:wrap;margin-top:12px">`
    + addrBlock('Bill to', addrs.billing.name || addrs.billing.street_address ? addrs.billing : addrs.customer)
    + addrBlock('Ship to', addrs.delivery)
    + '</div>';
  return `<!doctype html><html><head><meta charset="utf-8"><title>${title} #${esc(o.id)}</title>
  <style>body{font:14px Arial,sans-serif;color:#16283f;margin:36px}h1{color:#17365d;margin:0 0 4px}
  table{border-collapse:collapse;width:100%;margin-top:16px}th{background:#17365d;color:#fff;text-align:left;padding:8px}
  td{padding:7px 8px;border-bottom:1px solid #d4deea}.r{text-align:right}.tot td{font-weight:700;border:none}
  .credit{color:#a11}</style></head><body>
  <h1>${title} — Order #${esc(o.id)}</h1>
  <p><b>${esc(state.storeName || 'Store')}</b>${tpl.header ? `<br>${esc(tpl.header)}` : ''}<br>
  Customer: <b>${esc(o.customer || '')}</b> ${esc(o.email || '')}<br>
  ${isCredit ? `Credit date: ${esc(creditDate)} · Original order date: ${esc(o.date || '')}<br>Reason: ${esc(reason)}`
    : `Date: ${esc(o.date || '')} · Status: ${esc(o.status || '')}`}
  ${showPrices && o.payment_method ? `<br>Payment: ${esc(o.payment_method)}` : ''}
  ${o.shipping_method ? `<br>Shipping: ${esc(o.shipping_method)}` : ''}</p>
  ${addrHtml}
  <table><thead><tr><th>Qty</th><th>Product</th><th>Model</th>${showPrices ? '<th class="r">Price</th><th class="r">Line total</th>' : ''}</tr></thead>
  <tbody>${items.map(i => `<tr><td>${esc(i.qty)}</td><td>${esc(i.name)}${i.attributes ? `<br><small>${esc(i.attributes)}</small>` : ''}</td>
    <td>${esc(i.model || '')}</td>${showPrices ? `<td class="r">${docMoney(i.price)}</td><td class="r">${docMoney(isCredit ? i.lineTotal : (+i.qty || 0) * (+i.price || 0))}</td>` : ''}</tr>`).join('')}</tbody></table>
  ${showPrices ? `<table class="tot">${totals.map(t => `<tr><td class="r">${esc(t.title)}</td><td class="r" style="width:130px">${docMoney(t.value)}</td></tr>`).join('')}
  ${isCredit ? `<tr><td class="r credit">Credit due to customer:</td><td class="r credit" style="width:130px">${docMoney(credit.creditDue)}</td></tr>` : ''}</table>` : ''}
  <p style="margin-top:28px">${esc(isCredit ? tpl.creditFooter : tpl.footer)}</p></body></html>`;
}
async function printOrder(order, kind) {
  let opts = {};
  if (kind === 'credit') {
    const reason = prompt(`Credit memo for order #${order.id} (${order.customer}, ${money(order.total)}).\nReason for the credit:`,
      docTemplates().creditReason);
    if (reason === null) return status('Credit memo cancelled.');
    opts = { reason: reason.trim() || docTemplates().creditReason,
      date: new Date().toISOString().slice(0, 10) };
  }
  const detail = await loadOrderDetail(order.id);
  const dlg = $('#printDialog');
  const title = kind === 'credit' ? 'Credit Memo' : kind === 'invoice' ? 'Invoice' : 'Packing Slip';
  $('#printTitle').textContent = `${title} — Order #${order.id}`;
  $('#printFrame').srcdoc = orderDocHtml(detail, kind, opts);
  if (!dlg.open) dlg.showModal();
  if (kind === 'credit')
    status(`Credit memo for order #${order.id} ready to print. Printing does not refund money or change the order — refund in your payment processor / books.`);
}
async function openOrderEditor(mode, order) {
  const host = $('#orderWorkHost');
  let detail = null, items = [];
  if (mode !== 'create') {
    detail = await loadOrderDetail(order.id);
    items = (detail.products || []).map(i => ({ ...i, qty: +i.qty || 1, price: +i.price || 0, attributes: i.attributes || '' }));
  }
  const shipTotal = detail ? ((detail.totals || []).find(t => t.class === 'ot_shipping') ||
    (detail.totals || []).find(t => /ship/i.test(t.title))) : null;
  orderWork = {
    mode, id: order ? order.id : null, detail, items,
    customer_id: order ? (order.customers_id || '') : '',
    shippingTitle: order ? (order.shipping_method || '') : 'Store Pickup',
    shippingCost: shipTotal ? +shipTotal.value || 0 : 0,
    payment: order ? (order.payment_method || '') : 'Quote Only',
    status_id: order ? order.status_id : 1,
    comments: '',
    addresses: (() => {
      const o = (detail && detail.order) || {};
      const block = prefix => ({
        name: o[prefix + '_name'] || '', company: o[prefix + '_company'] || '',
        street: o[prefix + '_street_address'] || '', suburb: o[prefix + '_suburb'] || '',
        city: o[prefix + '_city'] || '', postcode: o[prefix + '_postcode'] || '',
        state: o[prefix + '_state'] || '', country: o[prefix + '_country'] || '' });
      return { customer: block('customers'), delivery: block('delivery'),
        billing: block('billing') };
    })(),
    orderEmail: (detail && detail.order && (detail.order.customers_email_address || detail.order.email)) || '',
    orderTelephone: (detail && detail.order && detail.order.customers_telephone) || '',
    couponCode: (detail && detail.order && detail.order.coupon_code) || '',
    couponAmount: '', discountAmount: '', taxOverride: '',
    productQuery: '', productResults: null, productTotal: null,
    productCache: {}, attrCache: {}, attrGroups: [], attrProductId: ''
  };
  renderOrderEditor();
  host.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
function renderOrderEditor() {
  const host = $('#orderWorkHost');
  const w = orderWork;
  if (!host || !w) return;
  const readonly = w.mode === 'detail';
  const totals = orderItemsTotals(w.items, w.shippingCost, w.detail);
  // Coupon/discount/tax overrides replace their preserved rows in the preview.
  if (w.couponAmount !== '' && w.couponAmount != null) {
    totals.preserved = totals.preserved.filter(t => t.class !== 'ot_coupon');
    if (+w.couponAmount > 0) totals.preserved.push({ title: 'Coupon:', class: 'ot_coupon', value: -Math.abs(+w.couponAmount) });
  }
  if (w.discountAmount !== '' && w.discountAmount != null) {
    totals.preserved = totals.preserved.filter(t => t.class !== 'ot_discount');
    if (+w.discountAmount > 0) totals.preserved.push({ title: 'Discount:', class: 'ot_discount', value: -Math.abs(+w.discountAmount) });
  }
  if (w.taxOverride !== '' && w.taxOverride != null) totals.tax = Math.max(0, +w.taxOverride || 0);
  totals.total = Math.round((totals.subtotal + totals.shipping + totals.tax +
    totals.preserved.reduce((sum, t) => sum + (+t.value || 0), 0)) * 100) / 100;
  const statusOpts = normalizeOrderStatuses(state.orderStatuses.length ? state.orderStatuses : state.meta.order_statuses)
    .map(s => `<option value="${esc(s.id)}" ${String(s.id) === String(w.status_id) ? 'selected' : ''}>${esc(s.name)}</option>`).join('');
  host.innerHTML = `<div class="order-editor">
    <div class="toolbar"><strong>${w.mode === 'create' ? 'Create New Order' : w.mode === 'edit' ? `Edit Order #${esc(w.id)}` : `Order Details #${esc(w.id)}`}</strong>
      <button id="owClose">Close</button></div>
    ${w.detail ? `<p class="muted">${esc(w.detail.order.customer || '')} · ${esc(w.detail.order.email || '')} · ${esc(w.detail.order.date || '')} · ${esc(w.detail.order.status || '')}</p>` : ''}
    ${w.mode === 'create' ? `<div class="addform">
      <label>Customer<select id="owCustomer"><option value="">— new customer below —</option>
        ${state.customers.map(c => `<option value="${esc(c.id)}" ${String(c.id) === String(w.customer_id) ? 'selected' : ''}>${esc(c.firstname)} ${esc(c.lastname)} (${esc(c.email)})</option>`).join('')}</select></label>
      <label>New first name<input id="owFirst" value="${esc(w.newFirst || '')}"></label>
      <label>New last name<input id="owLast" value="${esc(w.newLast || '')}"></label>
      <label>New email<input id="owEmail" type="email" value="${esc(w.newEmail || '')}"></label>
      <label>New telephone<input id="owPhone" value="${esc(w.newPhone || '')}"></label></div>` : ''}
    ${readonly ? '' : `<div class="addform">
      <label>Search products<input id="owProductSearch" type="search" style="width:300px"
        placeholder="Model / SKU, name, manufacturer, barcode or ID"
        value="${esc(w.productQuery || '')}"></label>
      <label>Add product<select id="owProduct" style="width:380px"></select></label>
      <label>Qty<input id="owQty" type="number" value="1" min="0" step="any" style="width:70px"></label>
      <button id="owAdd">＋ Add product</button>
      <span id="owProductHint" class="muted"></span></div>
      <div id="owAttrs" class="addform"></div>`}
    <div class="gridwrap short"><table><thead><tr><th>Product</th><th>Model</th><th>Attributes</th>
      <th>Qty</th><th>Price $</th><th>Line total</th>${readonly ? '' : '<th></th>'}</tr></thead>
      <tbody>${w.items.map((i, ix) => `<tr data-ix="${ix}">
        <td class="name">${readonly ? esc(i.name) : `<input data-ow="name" value="${esc(i.name)}">`}</td>
        <td>${esc(i.model || '')}</td>
        <td>${readonly ? esc(i.attributes) : `<input data-ow="attributes" value="${esc(i.attributes)}" placeholder="Color: …">`}</td>
        <td>${readonly ? esc(i.qty) : `<input data-ow="qty" type="number" step="any" value="${esc(i.qty)}" style="width:70px">`}</td>
        <td>${readonly ? money(i.price) : `<input data-ow="price" type="number" step="0.01" value="${(+i.price).toFixed(2)}" style="width:90px">`}</td>
        <td>${money((+i.qty || 0) * (+i.price || 0))}</td>
        ${readonly ? '' : `<td><button data-ow-clone="${ix}">Clone</button> <button class="danger" data-ow-remove="${ix}">Remove</button></td>`}
      </tr>`).join('') || '<tr><td colspan="7" class="muted">No products yet — add one above.</td></tr>'}</tbody></table></div>
    <div class="addform">
      <label>Shipping title<input id="owShipTitle" value="${esc(w.shippingTitle)}" ${readonly ? 'disabled' : ''}></label>
      <label>Shipping $<input id="owShipCost" type="number" step="0.01" value="${(+w.shippingCost).toFixed(2)}" ${readonly ? 'disabled' : ''}></label>
      <label>Payment method<input id="owPayment" value="${esc(w.payment)}" ${readonly ? 'disabled' : ''}></label>
      <label>Status<select id="owStatus" ${readonly ? 'disabled' : ''}>${statusOpts}</select></label>
      <label style="flex:1">Comments<input id="owComments" value="${esc(w.comments)}" style="width:100%" ${readonly ? 'disabled' : ''}></label>
      ${w.mode === 'edit' ? '<label><input type="checkbox" id="owNotify"> Notify customer</label>' : ''}
    </div>
    <div class="addform">
      <label>Coupon code<input id="owCouponCode" value="${esc(w.couponCode || '')}" ${readonly ? 'disabled' : ''}></label>
      <label>Coupon $ off<input id="owCouponAmt" type="number" step="0.01" min="0" value="${esc(w.couponAmount ?? '')}" placeholder="keep" ${readonly ? 'disabled' : ''}></label>
      <label>Discount $ off<input id="owDiscountAmt" type="number" step="0.01" min="0" value="${esc(w.discountAmount ?? '')}" placeholder="keep" ${readonly ? 'disabled' : ''}></label>
      <label>Tax $ override<input id="owTaxOverride" type="number" step="0.01" min="0" value="${esc(w.taxOverride ?? '')}" placeholder="keep" ${readonly ? 'disabled' : ''}></label>
      <label>Order email<input id="owOrderEmail" type="email" value="${esc(w.orderEmail || '')}" ${readonly ? 'disabled' : ''}></label>
      <label>Order telephone<input id="owOrderPhone" value="${esc(w.orderTelephone || '')}" ${readonly ? 'disabled' : ''}></label>
      <span class="hint">Blank coupon/discount/tax = keep the order's current rows; 0 removes that row. Other totals (gift certificate, store credit…) are preserved.</span>
    </div>
    ${['customer', 'delivery', 'billing'].map(kind => `
    <h3>${kind === 'customer' ? 'Customer' : kind === 'delivery' ? 'Delivery' : 'Billing'} address</h3>
    <div class="addform">
      ${['name', 'company', 'street', 'suburb', 'city', 'postcode', 'state', 'country'].map(f => `
      <label>${f[0].toUpperCase() + f.slice(1)}<input data-ow-addr="${kind}:${f}"
        value="${esc((w.addresses && w.addresses[kind] && w.addresses[kind][f]) || '')}" ${readonly ? 'disabled' : ''}></label>`).join('')}
    </div>`).join('')}
    <p class="order-totals">Subtotal <b>${money(totals.subtotal)}</b> · Shipping <b>${money(totals.shipping)}</b>${totals.tax ? ` · Tax <b>${money(totals.tax)}</b>` : ''}${totals.preserved.map(t => ` · ${esc(String(t.title || t.class).replace(/:$/, ''))} <b>${money(t.value)}</b>`).join('')} · Total <b>${money(totals.total)}</b>${totals.preserved.length ? ' <span class="muted">(coupon/credit/discount rows are kept as-is on save)</span>' : ''}</p>
    ${w.detail && w.detail.history && w.detail.history.length ? `<h3>Status history</h3>` +
      simpleTable(w.detail.history) : ''}
    ${readonly ? '' : `<p><button id="owSave" class="primary">${w.mode === 'create' ? 'Create order' : 'Save order changes'}</button></p>`}
  </div>`;
  host.querySelector('#owClose').onclick = () => { orderWork = null; host.innerHTML = ''; };
  const sync = () => {
    const custSel = host.querySelector('#owCustomer');
    if (custSel) {
      w.customer_id = custSel.value;
      w.newFirst = host.querySelector('#owFirst').value;
      w.newLast = host.querySelector('#owLast').value;
      w.newEmail = host.querySelector('#owEmail').value;
      w.newPhone = host.querySelector('#owPhone').value;
    }
    w.shippingTitle = host.querySelector('#owShipTitle').value;
    w.shippingCost = +host.querySelector('#owShipCost').value || 0;
    w.payment = host.querySelector('#owPayment').value;
    w.status_id = host.querySelector('#owStatus').value;
    w.comments = host.querySelector('#owComments').value;
    const grab = id => { const el = host.querySelector('#' + id); return el ? el.value : ''; };
    w.couponCode = grab('owCouponCode');
    w.couponAmount = grab('owCouponAmt');
    w.discountAmount = grab('owDiscountAmt');
    w.taxOverride = grab('owTaxOverride');
    w.orderEmail = grab('owOrderEmail');
    w.orderTelephone = grab('owOrderPhone');
    host.querySelectorAll('[data-ow-addr]').forEach(inp => {
      const [kind, f] = inp.dataset.owAddr.split(':');
      if (!w.addresses) w.addresses = { customer: {}, delivery: {}, billing: {} };
      if (!w.addresses[kind]) w.addresses[kind] = {};
      w.addresses[kind][f] = inp.value;
    });
  };
  const coreAdjust = () => {
    const out = { addresses: w.addresses, coupon_code: w.couponCode,
      email: w.orderEmail, telephone: w.orderTelephone };
    if (w.couponAmount !== '' && w.couponAmount != null) out.coupon_amount = +w.couponAmount || 0;
    if (w.discountAmount !== '' && w.discountAmount != null) out.discount_amount = +w.discountAmount || 0;
    if (w.taxOverride !== '' && w.taxOverride != null) out.tax_override = +w.taxOverride || 0;
    return out;
  };
  host.querySelectorAll('[data-ow]').forEach(inp => inp.addEventListener('change', () => {
    const ix = +inp.closest('tr').dataset.ix, f = inp.dataset.ow;
    w.items[ix][f] = (f === 'qty' || f === 'price') ? +inp.value || 0 : inp.value;
    if (f === 'price' && w.items[ix].attrSelections)
      w.items[ix].base_price = Math.max(0, w.items[ix].price -
        attributeAdjustment(w.items[ix].attrSelections));
    if (f === 'attributes') { // manual text edit overrides the selectors
      w.items[ix].attrSelections = null;
      w.items[ix].base_price = w.items[ix].price;
    }
    sync(); renderOrderEditor();
  }));
  ['owShipCost', 'owCouponAmt', 'owDiscountAmt', 'owTaxOverride'].forEach(id => { const el = host.querySelector('#' + id); if (el) el.addEventListener('change', () => { sync(); renderOrderEditor(); }); });
  const prodSel = host.querySelector('#owProduct');
  const prodSearch = host.querySelector('#owProductSearch');
  const prodHint = host.querySelector('#owProductHint');
  const attrHost = host.querySelector('#owAttrs');
  const findProduct = id => w.productCache[String(id)] ||
    state.products.find(x => String(x.id) === String(id));
  const drawAttrSelectors = () => {
    if (!attrHost) return;
    const groups = w.attrGroups || [];
    attrHost.innerHTML = groups.length ? groups.map((g, gi) => `
      <label>${esc(g.option)}<select data-ow-attr="${gi}">
        ${g.values.map((val, vi) => `<option value="${vi}">${esc(val.value)}${
          val.price ? ` (${val.prefix}${money(val.price)})` : ''}</option>`).join('')}
      </select></label>`).join('') +
      '<span class="muted">Options are picked here — no need to type them in by hand. ' +
      'The line Attributes box stays editable afterwards.</span>' : '';
  };
  const loadAttrs = async id => {
    w.attrProductId = String(id || '');
    if (!id) { w.attrGroups = []; drawAttrSelectors(); return; }
    if (w.attrCache[String(id)]) { w.attrGroups = w.attrCache[String(id)]; drawAttrSelectors(); return; }
    let groups = productAttributeGroups(state.attributes, id);
    if (!groups.length && !state.demo) {
      try {
        const r = await api('product_attributes', { query: { id } });
        groups = productAttributeGroups(r.items || [], id);
      } catch (e) { /* older plugin: manual Attributes box still works */ }
    }
    if (String(w.attrProductId) !== String(id)) return; // selection moved on
    w.attrCache[String(id)] = groups;
    w.attrGroups = groups;
    drawAttrSelectors();
  };
  const drawProducts = (items, total) => {
    if (!prodSel) return;
    const keep = prodSel.value;
    items.forEach(p => { w.productCache[String(p.id)] = p; });
    prodSel.innerHTML = items.map(p => `<option value="${esc(p.id)}">${esc(p.model)} — ${esc(p.name)} (${money(p.price)})</option>`).join('') ||
      '<option value="">No products match — try model, name or barcode</option>';
    if (items.some(p => String(p.id) === keep)) prodSel.value = keep;
    if (prodHint) prodHint.textContent = w.productQuery
      ? `${total.toLocaleString()} match(es) in the whole catalog — showing ${items.length}. Keep typing to narrow it down.`
      : `Type to search all ${(state.products.length || total).toLocaleString()} pulled products by model, name, manufacturer or barcode.`;
    loadAttrs(prodSel.value);
  };
  if (prodSel) {
    const initial = searchOrderProducts(state.products, w.productQuery, 50);
    drawProducts(w.productResults || initial.items,
      w.productTotal != null ? w.productTotal : initial.total);
    prodSel.onchange = () => loadAttrs(prodSel.value);
  }
  if (prodSearch) {
    let searchTimer = null, searchSeq = 0;
    prodSearch.oninput = () => {
      w.productQuery = prodSearch.value;
      const q = prodSearch.value.trim();
      const local = searchOrderProducts(state.products, q, 50);
      w.productResults = local.items; w.productTotal = local.total;
      drawProducts(local.items, local.total);
      clearTimeout(searchTimer);
      if (state.demo || q.length < 2) return;
      const seq = ++searchSeq;
      // Server search too, so products not pulled yet are still findable
      // in a 10k-60k catalog without loading them all into the dropdown.
      searchTimer = setTimeout(async () => {
        try {
          const r = await api('product_search', { query: { q, limit: 50 } });
          if (seq !== searchSeq || !host.querySelector('#owProduct')) return;
          const merged = [...local.items];
          for (const p of r.items || [])
            if (!merged.some(x => String(x.id) === String(p.id))) merged.push(p);
          w.productResults = merged.slice(0, 50);
          w.productTotal = Math.max(local.total, (r.items || []).length);
          drawProducts(w.productResults, w.productTotal);
        } catch (e) { /* local results already shown */ }
      }, 300);
    };
  }
  const add = host.querySelector('#owAdd');
  if (add) add.onclick = () => {
    const p = findProduct(host.querySelector('#owProduct').value);
    if (!p) return status('Search for a product first, then add it to the order.');
    const selections = [];
    for (const [gi, g] of (w.attrGroups || []).entries()) {
      const sel = host.querySelector(`[data-ow-attr="${gi}"]`);
      const val = sel ? g.values[+sel.value] : null;
      if (!val || /please choose/i.test(val.value))
        return status(`Pick a ${g.option} for ${p.model || p.name} first.`);
      selections.push(val);
    }
    sync();
    w.items.push(orderItemFromProduct(p, host.querySelector('#owQty').value, selections));
    renderOrderEditor();
  };
  host.querySelectorAll('[data-ow-clone]').forEach(b => b.onclick = () => { sync(); w.items.push({ ...w.items[+b.dataset.owClone] }); renderOrderEditor(); });
  host.querySelectorAll('[data-ow-remove]').forEach(b => b.onclick = () => { sync(); w.items.splice(+b.dataset.owRemove, 1); renderOrderEditor(); });
  const save = host.querySelector('#owSave');
  if (save) save.onclick = async () => {
    sync();
    if (!w.items.length) return status('Add at least one product to the order.');
    const items = w.items.map(orderItemForSave);
    const totals2 = orderItemsTotals(w.items, w.shippingCost, w.detail);
    try {
      if (w.mode === 'create') {
        const customer_id = host.querySelector('#owCustomer').value;
        const customer = customer_id ? null : {
          firstname: host.querySelector('#owFirst').value.trim(),
          lastname: host.querySelector('#owLast').value.trim(),
          email: host.querySelector('#owEmail').value.trim(),
          telephone: host.querySelector('#owPhone').value.trim() };
        if (!customer_id && (!customer.firstname || !customer.email))
          return status('Pick an existing customer, or enter a new customer first name and email.');
        if (!confirm(`Create this order (${money(totals2.total)})${state.demo ? ' in demo data' : ' on the store'}?`)) return;
        if (state.demo) {
          const cust = customer_id ? state.customers.find(c => String(c.id) === customer_id) : customer;
          const id = state.orders.reduce((m, o) => Math.max(m, +o.id || 0), 0) + 1;
          const st = state.orderStatuses.find(s => String(s.id) === String(w.status_id));
          state.orders.unshift({ id, customer: `${cust.firstname} ${cust.lastname}`.trim(),
            email: cust.email, date: new Date().toISOString().slice(0, 10),
            status: st ? st.name : 'Pending', status_id: +w.status_id || 1,
            total: totals2.total.toFixed(2), currency: 'USD',
            payment_method: w.payment, shipping_method: w.shippingTitle,
            customers_id: customer_id || '' });
          orderWork = null; renderAll(); saveCache();
          return status(`Demo: order #${id} created locally (${money(totals2.total)}).`);
        }
        const r = await api32('order_create', { method: 'POST', body: {
          ...(customer_id ? { customer_id: +customer_id } : { customer }),
          items, shipping: { title: w.shippingTitle, cost: w.shippingCost },
          payment_method: w.payment, status: +w.status_id || w.status_id, comments: w.comments,
          ...coreAdjust() } });
        await refreshDataset('orders').catch(() => {});
        orderWork = null; renderAll(); saveCache();
        status(`Order created${r.id ? ` (#${r.id})` : ''} — ${money(totals2.total)}.`);
      } else {
        const notify = !!(host.querySelector('#owNotify') && host.querySelector('#owNotify').checked);
        if (!confirm(`Save changes to order #${w.id} (new total ${money(totals2.total)})${notify ? ' and notify the customer' : ''}?`)) return;
        if (state.demo) {
          const o = state.orders.find(x => String(x.id) === String(w.id));
          if (o) { o.total = totals2.total.toFixed(2); o.status_id = +w.status_id || o.status_id;
            const st = state.orderStatuses.find(s => String(s.id) === String(w.status_id));
            if (st) o.status = st.name; o.shipping_method = w.shippingTitle; o.payment_method = w.payment; }
          orderWork = null; renderAll(); saveCache();
          return status(`Demo: order #${w.id} updated locally (${money(totals2.total)}).`);
        }
        const r = await api32('order_update', { method: 'POST', body: { id: w.id, items,
          shipping: { title: w.shippingTitle, cost: w.shippingCost },
          payment_method: w.payment,
          status: +w.status_id || w.status_id, comments: w.comments, notify,
          ...coreAdjust() } });
        await refreshDataset('orders').catch(() => {});
        orderWork = null; renderAll(); saveCache();
        status(`Order #${w.id} saved (${money(r.total != null ? r.total : totals2.total)}).`
          + (notify ? (r.notified ? ' Customer emailed.' : ` Notify email FAILED${r.notify_error ? ': ' + r.notify_error : ''}.`) : ''));
      }
    } catch (e) { status('Order save failed: ' + e.message); }
  };
}

// ---------- shipping labels (Orders + USPS addon share this) ----------
function shippingLabelHtml(orderId) {
  return `<div class="order-editor" id="shipLabelBox">
    <div class="toolbar"><strong>Create Shipping Label${orderId ? ` — Order #${esc(orderId)}` : ''}</strong>
      <span class="muted" id="slStatus"></span></div>
    <div class="addform">
      <label>Order ID<input id="slOrder" type="number" value="${esc(orderId || '')}" style="width:110px"></label>
      <label>Weight (lb)<input id="slWeight" type="number" step="0.1" value="2" style="width:80px"></label>
      <label>Length (in)<input id="slL" type="number" step="0.1" value="12" style="width:70px"></label>
      <label>Width (in)<input id="slW" type="number" step="0.1" value="9" style="width:70px"></label>
      <label>Height (in)<input id="slH" type="number" step="0.1" value="4" style="width:70px"></label>
      <label>Package type<select id="slType"><option value="package">My box / package</option>
        <option value="thick_envelope">USPS Thick Envelope</option>
        <option value="flat_rate_envelope">USPS Flat Rate Envelope</option>
        <option value="flat_rate_legal_envelope">USPS Flat Rate Legal Envelope</option>
        <option value="flat_rate_padded_envelope">USPS Flat Rate Padded Envelope</option>
        <option value="small_flat_rate_box">USPS Small Flat Rate Box</option>
        <option value="medium_flat_rate_box">USPS Medium Flat Rate Box</option>
        <option value="large_flat_rate_box">USPS Large Flat Rate Box</option></select></label>
      <label><input type="checkbox" id="slNotify" checked> Email tracking</label>
      <label><input type="checkbox" id="slShipped" checked> Mark shipped</label>
      <button id="slRates" class="primary">Get Rates</button>
    </div>
    <div id="slResult"></div>
  </div>`;
}
function wireShippingLabel(mount) {
  const pkg = () => ({ weight: +mount.querySelector('#slWeight').value || 0,
    length: +mount.querySelector('#slL').value || 0, width: +mount.querySelector('#slW').value || 0,
    height: +mount.querySelector('#slH').value || 0, type: mount.querySelector('#slType').value });
  const orderId = () => mount.querySelector('#slOrder').value;
  const result = mount.querySelector('#slResult');
  const statusEl = mount.querySelector('#slStatus');
  (async () => {
    if (state.demo) { statusEl.textContent = state.shippingLabels ? state.shippingLabels.note : 'Demo labels.'; return; }
    try {
      const r = await api32('shipping_labels', { query: orderId() ? { order_id: orderId() } : {} });
      statusEl.textContent = r.available === false
        ? (r.note || 'Shipping labels are not available on this store — install/enable zenX Shipping Labels.')
        : `${(r.labels || []).length} existing label(s)${r.note ? ' · ' + r.note : ''}`;
      if (r.labels && r.labels.length) result.innerHTML = '<h3>Existing labels</h3>' + simpleTable(r.labels);
    } catch (e) { statusEl.textContent = e.message; }
  })();
  mount.querySelector('#slRates').onclick = async () => {
    if (!orderId()) return status('Enter an order ID for the shipping label.');
    let rates, shipTo = null, allowPickup = false;
    if (state.demo) {
      rates = [
        { service: 'USPS Ground Advantage', cost: 7.81, days: 4 },
        { service: 'USPS Priority Mail', cost: 11.40, days: 2 },
        { service: 'UPS Ground', cost: 14.25, days: 3 }
      ];
    } else {
      try {
        let r = await api32('shipping_label_rates', { method: 'POST',
          body: { order_id: +orderId(), package: pkg() } });
        if (r.pickup && !r.ok) {
          if (!confirm(r.error + '\n\nShip to the pickup address anyway?')) {
            result.innerHTML = `<div class="notice">${esc(r.error)}</div>`; return;
          }
          allowPickup = true;
          r = await api32('shipping_label_rates', { method: 'POST',
            body: { order_id: +orderId(), package: pkg(), allow_pickup: true } });
        }
        if (!r.ok || r.available === false) {
          result.innerHTML = `<div class="notice">${esc(r.error || r.note ||
            'Shipping labels are not available on this store — install/enable zenX Shipping Labels in Zen Cart admin, then try again.')}</div>`;
          return;
        }
        rates = r.rates || []; shipTo = r.ship_to || null;
        if (r.errors && r.errors.length) status(r.errors.join(' '));
      } catch (e) { result.innerHTML = `<div class="notice">${esc(e.message)}</div>`; return; }
    }
    if (!rates.length) { result.innerHTML = '<p class="muted">No rates returned for that package.</p>'; return; }
    result.innerHTML = '<h3>Rates' + (shipTo ? ` — ship to ${esc(shipTo.name || '')} ${esc(shipTo.city || '')}, ${esc(shipTo.state || '')} ${esc(shipTo.postcode || '')}` : '') + '</h3>' + rates.map((r, i) =>
      `<p><label><input type="radio" name="slService" value="${i}" ${i === 0 ? 'checked' : ''}>
       <b>${esc(r.service)}</b> — ${money(r.cost)}${r.days ? ` · ${esc(r.days)} day(s)` : ''}${r.requires_funded && r.balance != null && +r.balance < +r.cost ? ` · <b>balance ${money(r.balance)} too low</b>` : ''}</label></p>`).join('') +
      '<p><button id="slBuy" class="primary">Buy selected label…</button></p>';
    result.querySelector('#slBuy').onclick = async () => {
      const idx = +(result.querySelector('input[name="slService"]:checked') || {}).value;
      const rate = rates[idx];
      if (!rate) return status('Pick a service first.');
      const typed = prompt(`Buy the ${rate.service} label for order #${orderId()} for ${money(rate.cost)}? This charges your shipping account. Type BUY to confirm:`);
      if (typed !== 'BUY') return status('Label purchase cancelled — you must type BUY exactly.');
      if (state.demo) return status(`Demo: ${rate.service} label for order #${orderId()} would be bought. Nothing was charged.`);
      try {
        const r = await api32('shipping_label_buy', { method: 'POST',
          body: { order_id: +orderId(), package: pkg(), rate, confirm: 'BUY',
            allow_pickup: allowPickup,
            notify: mount.querySelector('#slNotify').checked,
            mark_shipped: mount.querySelector('#slShipped').checked,
            idem: 'sm-' + orderId() + '-' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8) } });
        if (!r.ok) return status('Label purchase failed: ' + (r.error || 'unknown error'));
        status(`Label bought — ${r.service || rate.service} ${money(r.cost ?? rate.cost)}${r.tracking ? ` — tracking ${r.tracking}` : ''}. Print/reprint in admin Orders > Edit labels panel.`);
        wireShippingLabel(mount);
      } catch (e) { status('Label purchase failed: ' + e.message); }
    };
  };
}
function openShippingLabel(orderId) {
  const host = $('#orderWorkHost');
  host.innerHTML = shippingLabelHtml(orderId);
  wireShippingLabel(host);
  host.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

// ---------- Reports: Additional / Custom / over time ----------
function reportSection(title, rows) {
  return `<div class="reportbox"><h3>${esc(title)} <span class="muted">(${rows.length})</span></h3>` +
    (rows.length ? simpleTable(rows.slice(0, 100)) : '<p class="muted">Nothing here — good.</p>') + '</div>';
}
function renderAdditionalReports() {
  const mount = $('#tab-additionalreports');
  if (!unlocked()) { mount.innerHTML = viewHead('Additional Reports', '') + lockNote('Additional Reports'); wireLockButtons(mount); return; }
  const r = additionalReports(state);
  mount.innerHTML = viewHead('Additional Reports', 'Computed from the data you pulled — pull again (Tools → Get Data from Web) to refresh.') +
    `<div class="toolbar"><button id="arExport">Export all (CSV)</button></div><div class="reportgrid">` +
    reportSection('Low stock (1–5 left)', r.low_stock) +
    reportSection('Out of stock', r.out_of_stock) +
    reportSection('No image', r.no_image) +
    reportSection('No price / call for price', r.no_price) +
    reportSection('Inactive products', r.inactive) +
    reportSection('Top customers (pulled orders)', r.top_customers) +
    reportSection('Coupon usage setup', r.coupon_usage) + '</div>';
  mount.querySelector('#arExport').onclick = () => {
    const rows = [];
    for (const [k, list] of Object.entries(r)) if (Array.isArray(list))
      for (const row of list) rows.push({ report: k, ...row });
    exportRows(rows, [...new Set(rows.flatMap(x => Object.keys(x)))], 'csv', 'zenx-additional-reports', 'reports');
  };
}
let customReportState = { dataset: 'orders', columns: null, rows: [] };
function renderCustomReports() {
  const mount = $('#tab-customreports');
  if (!unlocked()) { mount.innerHTML = viewHead('Custom Reports', '') + lockNote('Custom Reports'); wireLockButtons(mount); return; }
  const datasets = { orders: state.orders, products: state.products, customers: state.customers };
  const rows = datasets[customReportState.dataset] || [];
  const allCols = rows.length ? Object.keys(rows[0]).filter(c => !c.startsWith('_')) : [];
  if (!customReportState.columns) customReportState.columns = allCols.slice(0, 8);
  mount.innerHTML = viewHead('Custom Reports', 'Build a report from pulled orders, products or customers.') + `
  <div class="addform">
    <label>Dataset<select id="crDataset">${Object.keys(datasets).map(k =>
      `<option value="${k}" ${k === customReportState.dataset ? 'selected' : ''}>${k} (${datasets[k].length})</option>`).join('')}</select></label>
    <label>Filter text<input id="crText" placeholder="contains…"></label>
    <label>Status<input id="crStatus" placeholder="status id / 1 / 0" style="width:110px"></label>
    <label>From<input id="crFrom" type="date"></label>
    <label>To<input id="crTo" type="date"></label>
    <button id="crRun" class="primary">Run report</button>
    <button id="crExport">Export CSV</button>
  </div>
  <div class="chips">${allCols.map(c => `<label class="chip"><input type="checkbox" data-cr-col="${esc(c)}"
    ${customReportState.columns.includes(c) ? 'checked' : ''}> ${esc(c)}</label>`).join('') ||
    '<span class="muted">No rows pulled for this dataset yet.</span>'}</div>
  <div id="crResult"><p class="muted">Pick columns and filters, then Run report.</p></div>`;
  mount.querySelector('#crDataset').onchange = e => {
    customReportState = { dataset: e.target.value, columns: null, rows: [] };
    renderCustomReports();
  };
  const run = () => {
    const cols = [...mount.querySelectorAll('[data-cr-col]:checked')].map(c => c.dataset.crCol);
    customReportState.columns = cols;
    customReportState.rows = customReport(rows, {
      text: mount.querySelector('#crText').value,
      status: mount.querySelector('#crStatus').value.trim(),
      from: mount.querySelector('#crFrom').value,
      to: mount.querySelector('#crTo').value,
      columns: cols
    });
    mount.querySelector('#crResult').innerHTML =
      `<p class="muted">${customReportState.rows.length.toLocaleString()} row(s)</p>` +
      simpleTable(customReportState.rows.slice(0, 500), cols);
  };
  mount.querySelector('#crRun').onclick = run;
  mount.querySelector('#crExport').onclick = () => {
    if (!customReportState.rows.length) run();
    exportRows(customReportState.rows, customReportState.columns, 'csv',
      'zenx-custom-report-' + customReportState.dataset, 'report');
  };
}
function renderReportsOverTime() {
  const mount = $('#tab-reportsovertime');
  if (!unlocked()) { mount.innerHTML = viewHead('Reports over time', '') + lockNote('Reports over time'); wireLockButtons(mount); return; }
  mount.innerHTML = viewHead('Reports over time', 'Orders and sales by day, week or month, from pulled orders.') + `
  <div class="toolbar"><label>Group by <select id="rotBucket">
    <option value="day">Day</option><option value="week">Week (Mon)</option><option value="month">Month</option></select></label>
    <button id="rotExport">Export CSV</button></div>
  <div id="rotBody"></div>`;
  const draw = () => {
    const bucket = mount.querySelector('#rotBucket').value;
    const rows = ordersOverTime(state.orders, bucket);
    const max = Math.max(1, ...rows.map(r => r.total));
    mount.querySelector('#rotBody').innerHTML = rows.length ? `
      <div class="chart"><div class="bars">${rows.map(r =>
        `<div class="bar" style="height:${Math.max(2, r.total / max * 100)}%" title="${esc(r.period)}: ${money(r.total)} · ${r.orders} order(s)"></div>`).join('')}</div>
      <div class="barlabels">${rows.map(r => `<span>${esc(r.period.slice(5))}</span>`).join('')}</div></div>` +
      simpleTable(rows.map(r => ({ period: r.period, orders: r.orders, total: money(r.total) })))
      : '<p class="muted">No dated orders pulled yet — Connect / Pull or load Demo.</p>';
    return rows;
  };
  let rows = draw();
  mount.querySelector('#rotBucket').onchange = () => { rows = draw(); };
  mount.querySelector('#rotExport').onclick = () =>
    exportRows(rows, ['period', 'orders', 'total'], 'csv', 'zenx-reports-over-time', 'report');
}

// ---------- Tools ----------
function renderBackup() {
  const mount = $('#tab-backup');
  mount.innerHTML = viewHead('Database Backup/Restore', 'Back up the store database, download a backup, or restore one (Pro, typed confirmation).') + `
  <div class="addform">
    <label>Scope<select id="bkScope"><option value="full">Full database</option>
      <option value="catalog">Catalog only</option><option value="orders">Orders &amp; customers</option></select></label>
    <button id="bkNow" class="primary">Backup now</button>
    <button id="bkRefresh">↻ List backups</button>
    <span class="muted" id="bkStatus"></span>
  </div>
  <div id="bkList"><p class="muted">Loading backups…</p></div>
  <p class="hint">Restoring replaces store data with the backup — there is no undo. Restore asks you to type RESTORE.</p>`;
  const list = async () => {
    const host = mount.querySelector('#bkList');
    let items;
    if (state.demo) items = state.backups || [];
    else {
      try { items = (await api32('tools_backups')).items || []; }
      catch (e) { host.innerHTML = `<div class="notice">${esc(e.message)}</div>`; return; }
    }
    host.innerHTML = items.length ? '<div class="gridwrap"><table><thead><tr><th>File</th><th>Size</th><th>Modified</th><th></th></tr></thead><tbody>' +
      items.map(b => `<tr><td>${esc(b.file)}</td><td>${esc(fmtBytes(b.size))}</td><td>${esc(b.modified || '')}</td>
        <td><button data-bk-dl="${esc(b.file)}">Download</button>
        <button class="danger" data-bk-restore="${esc(b.file)}">Restore…</button></td></tr>`).join('') +
      '</tbody></table></div>'
      : '<p class="muted">No backups on the store yet — press Backup now.</p>';
    host.querySelectorAll('[data-bk-dl]').forEach(btn => btn.onclick = async () => {
      if (state.demo) return status('Demo: the backup file would download from the store.');
      try {
        const r = await api32('tools_backup_download', { query: { file: btn.dataset.bkDl } });
        // Plugin sends file/content_base64 (newer: filename/base64 too).
        // Reading only filename/base64 saved an empty file.
        const content = r.base64 || r.content_base64 || '';
        if (!content) throw new Error('Store returned an empty backup download — nothing saved.');
        const name = r.filename || r.file || btn.dataset.bkDl;
        const path = await window.zenx.saveFile({ defaultName: name,
          content, encoding: 'base64' });
        if (path) { recordFtpQueue({ file: name, target: path, status: 'downloaded' }); status(`Backup downloaded to ${path}.`); }
      } catch (e) { status('Download failed: ' + e.message); }
    });
    host.querySelectorAll('[data-bk-restore]').forEach(btn => btn.onclick = async () => {
      if (!unlocked()) return upgradeMsg('Database restore');
      const typed = prompt(`Restore backup “${btn.dataset.bkRestore}”?\nThis REPLACES current store data and cannot be undone.\nType RESTORE to confirm:`);
      if (typed !== 'RESTORE') return status('Restore cancelled — you must type RESTORE exactly.');
      if (state.demo) return status('Demo: the store database would be restored from that backup. Nothing changed.');
      try {
        await api32('tools_restore', { method: 'POST', body: { file: btn.dataset.bkRestore, confirm: 'RESTORE' } });
        status('Database restored. Use Tools → Get Data from Web to pull the restored store.');
      } catch (e) { status('Restore failed: ' + e.message); }
    });
  };
  mount.querySelector('#bkRefresh').onclick = list;
  mount.querySelector('#bkNow').onclick = async () => {
    const scope = mount.querySelector('#bkScope').value;
    if (!confirm(`Back up the store database now (${scope})?`)) return;
    if (state.demo) {
      state.backups = state.backups || [];
      state.backups.unshift({ file: `db_demo_manual_${new Date().toISOString().slice(0, 10)}.sql`,
        size: 52100000, modified: new Date().toISOString().slice(0, 16).replace('T', ' ') });
      saveCache(); list();
      return status('Demo: backup created locally in the list.');
    }
    try {
      mount.querySelector('#bkStatus').textContent = 'Backing up…';
      const r = await api32('tools_backup', { method: 'POST', body: { scope } });
      mount.querySelector('#bkStatus').textContent = '';
      status(`Backup created: ${r.file || r.filename || 'done'}${r.size ? ` (${fmtBytes(r.size)})` : ''}${r.table_count ? `, ${r.table_count} tables` : ''}.`);
      list();
    } catch (e) { mount.querySelector('#bkStatus').textContent = ''; status('Backup failed: ' + e.message); }
  };
  list();
}
const fmtBytes = n => {
  n = +n || 0;
  if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
  if (n >= 1024) return (n / 1024).toFixed(1) + ' KB';
  return n + ' B';
};
async function renderAutobackup() {
  const mount = $('#tab-autobackup');
  mount.innerHTML = viewHead('Automated Backup', 'Let the store back itself up on a schedule.') +
    '<div id="abBody"><p class="muted">Loading…</p></div>';
  let cfg = state.demo ? (state.autobackup || { enabled: false, frequency: 'daily', keep: 7 }) : null;
  if (!cfg) {
    try { cfg = await api32('tools_autobackup'); }
    catch (e) { mount.querySelector('#abBody').innerHTML = `<div class="notice">${esc(e.message)}</div>`; return; }
  }
  const body = mount.querySelector('#abBody');
  body.innerHTML = `<div class="addform">
      <label><input type="checkbox" id="abEnabled" ${cfg.enabled ? 'checked' : ''}> Enabled</label>
      <label>Frequency<select id="abFreq">${['hourly', 'daily', 'weekly', 'monthly'].map(f =>
        `<option value="${f}" ${cfg.frequency === f ? 'selected' : ''}>${f}</option>`).join('')}</select></label>
      <label>Keep last<input id="abKeep" type="number" min="1" max="100" value="${esc(cfg.keep || 7)}" style="width:80px"> backups</label>
      <button id="abSave" class="primary">Save automated backup</button>
      <button id="abRun">Run backup now</button></div>
    <p class="hint">${cfg.last_run ? `Last automated backup: <b>${esc(cfg.last_run)}</b>. ` : 'No automated backup has run yet. '}
    Automated backups run when something calls the store's backup runner on schedule —
    a server cron job hitting <code>tools_autobackup_run</code> with your access token,
    or a Scheduled Task in this app (Addons → Show Scheduled Tasks) while the app is open.
    Saving these settings alone does not create a server cron job.
    Keep at least a few backups, and download one now and then (Tools → Database Backup/Restore).</p>`;
  body.querySelector('#abSave').onclick = async () => {
    const next = { enabled: body.querySelector('#abEnabled').checked,
      frequency: body.querySelector('#abFreq').value,
      keep: parseInt(body.querySelector('#abKeep').value, 10) || 7 };
    if (!confirm(`Save automated backup: ${next.enabled ? 'on' : 'off'}, ${next.frequency}, keep ${next.keep}?`)) return;
    if (state.demo) { state.autobackup = next; saveCache(); return status('Demo: automated backup settings saved locally.'); }
    try {
      await api32('tools_autobackup', { method: 'POST', body: next });
      status('Automated backup settings saved on the store.');
      renderAutobackup();
    } catch (e) { status('Save failed: ' + e.message); }
  };
  body.querySelector('#abRun').onclick = async () => {
    if (!confirm('Run a full database backup on the store now?')) return;
    if (state.demo) return status('Demo: a full backup would run on the store now.');
    try {
      const r = await api32('tools_autobackup_run', { method: 'POST', body: { force: true } });
      status(r.ran ? `Backup created: ${r.file} (${fmtBytes(r.size)}).`
        : `Backup did not run: ${r.skipped || 'not due'}.`);
      renderAutobackup();
    } catch (e) { status('Backup failed: ' + e.message); }
  };
}
function diagRows(d) {
  const rows = [];
  const label = k => String(k).replace(/_/g, ' ');
  const fmt = v => {
    if (v === null || v === undefined || v === '') return '—';
    if (typeof v === 'boolean') return v ? 'yes ✔' : 'no ✘';
    if (typeof v === 'number') return v.toLocaleString();
    return String(v);
  };
  const walk = (prefix, obj) => {
    for (const [k, v] of Object.entries(obj || {})) {
      if (k === 'ok') continue;
      const name = prefix ? prefix + ' — ' + label(k) : label(k);
      if (k === 'disk_free_bytes' && typeof v === 'number') {
        rows.push({ check: 'disk free', value: (v / 1073741824).toFixed(1) + ' GB' });
      } else if (v && typeof v === 'object' && !Array.isArray(v)) {
        walk(name, v);
      } else if (Array.isArray(v)) {
        rows.push({ check: name, value: v.length ? v.map(fmt).join(', ') : 'none' });
      } else {
        rows.push({ check: name, value: fmt(v) });
      }
    }
  };
  walk('', d);
  return rows;
}
// ---------- Tools: Image diagnostics (in Store Diagnostic) ----------
// Summary tiles + paged table from the plugin's cached scan
// (image_diagnostics). The scan itself is chunked server-side, so a
// 55k-product store returns counts first and one page at a time.
// Delete-selected sends only ticked unused files; the server re-checks
// references at delete time and refuses anything referenced/shared.
let imgDiag = null;
function imgDiagReset() {
  imgDiag = { ran: false, demo: null, summary: null, scannedAt: '', cached: false,
    section: 'products', filter: 'all', q: '', limit: 50, offset: 0,
    total: 0, items: [], selected: new Map(), busy: false, error: '' };
}
imgDiagReset();
function imgDiagDemoData() {
  return classifyImageDiagnostics({ products: state.products || [],
    categories: state.categories || [], manufacturers: state.manufacturers || [],
    files: state.imageDiagnosticsFiles || [] });
}
async function imgDiagFetch(rescan) {
  if (state.demo) {
    const d = imgDiagDemoData();
    imgDiag.summary = d.summary;
    imgDiag.scannedAt = new Date().toLocaleString() + ' (demo)';
    imgDiag.cached = false;
    let rows = d[imgDiag.section] || [];
    if (imgDiag.filter !== 'all') rows = rows.filter(r => r.flag === imgDiag.filter);
    if (imgDiag.q) {
      const q = imgDiag.q.toLowerCase();
      rows = rows.filter(r => [r.id, r.model, r.name, r.image]
        .some(v => String(v ?? '').toLowerCase().includes(q)));
    }
    imgDiag.total = rows.length;
    imgDiag.items = rows.slice(imgDiag.offset, imgDiag.offset + imgDiag.limit);
    return;
  }
  const r = await api32('image_diagnostics', { query: {
    section: imgDiag.section, filter: imgDiag.filter, limit: imgDiag.limit,
    offset: imgDiag.offset, q: imgDiag.q, rescan: rescan ? 1 : 0 } });
  imgDiag.summary = r.summary;
  imgDiag.scannedAt = r.scanned_at + (r.cached ? ' (cached scan)' : '');
  imgDiag.cached = !!r.cached;
  imgDiag.total = r.total || 0;
  imgDiag.items = r.items || [];
}
function imgDiagFlagPill(r) {
  const map = { ok: ['on', 'ok'], missing: ['off', 'missing / broken'],
    no_image: ['', 'no image'], unused: ['on', 'unused'],
    external: ['', 'external URL'] };
  const [cls, label] = map[r.flag] || ['', r.flag || ''];
  return `<span class="pill ${cls}">${esc(label)}</span>`;
}
function renderImageDiagnostics(host) {
  if (!host) return;
  if (imgDiag.demo !== null && imgDiag.demo !== !!state.demo) imgDiagReset();
  imgDiag.demo = !!state.demo;
  const d = imgDiag;
  const sel = imgDiagSelectionTotals(d.selected);
  const sections = [['products', 'Products'], ['categories', 'Categories'],
    ['manufacturers', 'Manufacturers'], ['unused', 'Unused files']];
  let html = '<h2 class="section">🖼 Image diagnostics</h2>' +
    '<p class="muted">Checks every product, category and manufacturer picture against the files ' +
    'actually on the server, and lists image files nothing uses. The scan is read-only and ' +
    'cached on the store — Rescan after big uploads or deletes.</p>' +
    '<div class="toolbar">' +
    `<button id="imgDiagRun" class="primary" ${d.busy ? 'disabled' : ''}>${d.busy ? '⏳ Scanning…' : '▶ Run image diagnostics'}</button>` +
    `<button id="imgDiagRescan" ${d.busy || !d.ran ? 'disabled' : ''}>↻ Rescan</button>` +
    `<button id="imgDiagClear" ${d.busy || !d.ran ? 'disabled' : ''}>🧹 Clear results</button>` +
    (d.scannedAt ? `<span class="muted">Last scan: ${esc(d.scannedAt)}</span>` : '') +
    '</div>';
  if (d.error) html += `<div class="notice">${esc(d.error)}</div>`;
  if (d.ran && d.summary) {
    html += '<div class="cards">' + imgDiagTiles(d.summary).map(t =>
      `<div class="card ${t.cls}"><div class="k">${esc(t.label)}</div>` +
      `<div class="v">${esc(t.value)}</div><div class="sub">${esc(t.sub)}</div></div>`).join('') + '</div>';
    html += '<div class="toolbar" role="tablist">' + sections.map(([id, label]) =>
      `<button data-imgdiag-section="${id}" class="${d.section === id ? 'primary' : ''}">${label}</button>`).join('') +
      `<label><input type="checkbox" id="imgDiagMissingOnly" ${d.filter === 'missing' ? 'checked' : ''}> ` +
      '<span class="neg">Show missing / broken only</span></label>' +
      `<label><input type="checkbox" id="imgDiagNoImageOnly" ${d.filter === 'no_image' ? 'checked' : ''}> No image only</label>` +
      `<label><input type="checkbox" id="imgDiagUnusedOnly" ${d.section === 'unused' ? 'checked' : ''}> ` +
      'Show unused files only</label>' +
      `<input id="imgDiagQ" class="grow" placeholder="Search id, model, name or path…" value="${esc(d.q)}">` +
      '<button id="imgDiagSearch">Search</button></div>';
    const from = d.total === 0 ? 0 : d.offset + 1;
    const to = Math.min(d.total, d.offset + d.items.length);
    html += '<div class="toolbar">' +
      `<span class="muted">${from.toLocaleString()}–${to.toLocaleString()} of ${d.total.toLocaleString()}</span>` +
      `<button id="imgDiagPrev" ${d.offset <= 0 ? 'disabled' : ''}>‹ Prev</button>` +
      `<button id="imgDiagNext" ${d.offset + d.limit >= d.total ? 'disabled' : ''}>Next ›</button>` +
      `<label>Per page <select id="imgDiagLimit">${[25, 50, 100, 250, 500].map(n =>
        `<option value="${n}" ${d.limit === n ? 'selected' : ''}>${n}</option>`).join('')}</select></label>` +
      '<label>Export <select id="imgDiagFmt"><option value="csv">CSV</option>' +
      '<option value="xlsx">Excel .xlsx</option></select></label>' +
      '<button id="imgDiagExport">⬇ Export</button>' +
      (d.section === 'unused'
        ? `<button id="imgDiagDelete" class="danger" ${sel.count ? '' : 'disabled'}>` +
          `🗑 Delete selected unused (${sel.count} · ${formatBytes(sel.bytes)})</button>` : '') +
      '</div>';
    if (!d.items.length) {
      html += '<p class="muted">No rows match this filter.</p>';
    } else {
      const unusedSection = d.section === 'unused';
      html += '<div class="gridwrap"><table><thead><tr>' +
        (unusedSection ? '<th><input type="checkbox" id="imgDiagAll" title="Select all deletable on this page"></th>' : '') +
        '<th>ID</th><th>Model</th><th>Name</th><th>Image path</th><th>Status</th>' +
        '<th>Size</th><th>Extra</th><th></th></tr></thead><tbody>' +
        d.items.map((r, i) => {
          const extra = r.type === 'product' && r.additional_count
            ? '+' + r.additional_count + ' additional'
            : r.shared_count > 1 ? 'shared ×' + r.shared_count
            : r.protected_reason === 'shared_filename' ? 'shared filename — kept'
            : r.modified || '';
          const actions = r.type === 'product'
            ? `<button data-imgdiag-edit="${r.id}">Edit Product</button> ` +
              `<button data-imgdiag-replace="${i}">Replace / upload…</button>`
            : r.type === 'category' || r.type === 'manufacturer'
              ? `<button data-imgdiag-goto="${r.type}">Edit</button>` : '';
          return '<tr>' + (unusedSection
            ? `<td><input type="checkbox" data-imgdiag-pick="${esc(r.image)}" ` +
              `data-size="${r.size || 0}" ${d.selected.has(r.image) ? 'checked' : ''} ` +
              `${r.deletable ? '' : 'disabled title="Shared filename — never deleted"'}></td>` : '') +
            `<td>${r.id || ''}</td><td>${esc(r.model || '')}</td>` +
            `<td class="name">${esc(r.name || '')}</td><td>${esc(r.image || '—')}</td>` +
            `<td>${imgDiagFlagPill(r)}</td><td>${r.size ? formatBytes(r.size) : ''}</td>` +
            `<td class="muted">${esc(extra)}</td><td>${actions}</td></tr>`;
        }).join('') + '</tbody></table></div>';
    }
    if (d.section === 'unused') {
      html += '<p class="muted">Tick unused files, then Delete selected. Nothing is deleted ' +
        'without a tick, the store re-checks every file is still unreferenced before deleting, ' +
        'shared filenames are never deleted, and deletions are audit-logged.</p>';
    }
  }
  host.innerHTML = html;

  const rerender = () => renderImageDiagnostics(host);
  const load = async (rescan) => {
    d.busy = true; d.error = ''; rerender();
    try {
      await imgDiagFetch(rescan);
      d.ran = true;
      status('Image diagnostics: ' + (d.summary.products_missing || 0) + ' missing/broken, ' +
        (d.summary.products_no_image || 0) + ' with no image, ' +
        (d.summary.unused_count || 0) + ' unused file(s) (' +
        formatBytes(d.summary.unused_bytes) + ').');
    } catch (e) {
      d.error = 'Image diagnostics could not run: ' + e.message;
      status(d.error);
    }
    d.busy = false; rerender();
  };
  host.querySelector('#imgDiagRun').onclick = () => load(false);
  const rescanBtn = host.querySelector('#imgDiagRescan');
  if (rescanBtn) rescanBtn.onclick = () => { d.offset = 0; d.selected.clear(); load(true); };
  const clearBtn = host.querySelector('#imgDiagClear');
  if (clearBtn) clearBtn.onclick = () => {
    const demo = d.demo; imgDiagReset(); imgDiag.demo = demo; rerender();
    status('Image diagnostics results cleared (the store keeps its cached scan — Run shows it again).');
  };
  if (!d.ran) return;
  host.querySelectorAll('[data-imgdiag-section]').forEach(b => b.onclick = () => {
    d.section = b.dataset.imgdiagSection;
    if (d.section === 'unused') d.filter = 'all';
    d.offset = 0; load(false);
  });
  const missingOnly = host.querySelector('#imgDiagMissingOnly');
  if (missingOnly) missingOnly.onchange = () => {
    d.filter = missingOnly.checked ? 'missing' : 'all';
    if (missingOnly.checked && d.section === 'unused') d.section = 'products';
    d.offset = 0; load(false);
  };
  const noImageOnly = host.querySelector('#imgDiagNoImageOnly');
  if (noImageOnly) noImageOnly.onchange = () => {
    d.filter = noImageOnly.checked ? 'no_image' : 'all';
    if (noImageOnly.checked && d.section === 'unused') d.section = 'products';
    d.offset = 0; load(false);
  };
  const unusedOnly = host.querySelector('#imgDiagUnusedOnly');
  if (unusedOnly) unusedOnly.onchange = () => {
    d.section = unusedOnly.checked ? 'unused' : 'products';
    d.filter = 'all'; d.offset = 0; load(false);
  };
  const search = () => { d.q = host.querySelector('#imgDiagQ').value.trim(); d.offset = 0; load(false); };
  host.querySelector('#imgDiagSearch').onclick = search;
  host.querySelector('#imgDiagQ').onkeydown = e => { if (e.key === 'Enter') search(); };
  host.querySelector('#imgDiagPrev').onclick = () => { d.offset = Math.max(0, d.offset - d.limit); load(false); };
  host.querySelector('#imgDiagNext').onclick = () => { d.offset += d.limit; load(false); };
  host.querySelector('#imgDiagLimit').onchange = e => { d.limit = +e.target.value; d.offset = 0; load(false); };
  host.querySelector('#imgDiagExport').onclick = async () => {
    const fmt = host.querySelector('#imgDiagFmt').value;
    let rows = [];
    if (state.demo) {
      const all = imgDiagDemoData();
      rows = all[d.section] || [];
      if (d.filter !== 'all') rows = rows.filter(r => r.flag === d.filter);
    } else {
      // Page through the cached scan — never one giant payload.
      status('Exporting image diagnostics — paging through the scan…');
      for (let offset = 0; ; offset += 500) {
        const r = await api32('image_diagnostics', { query: {
          section: d.section, filter: d.filter, limit: 500, offset, q: d.q } });
        rows = rows.concat(r.items || []);
        if (rows.length >= (r.total || 0) || !(r.items || []).length) break;
      }
    }
    await exportRows(imgDiagExportRows(rows),
      ['type', 'id', 'model', 'name', 'status', 'image', 'flag', 'exists',
       'size_bytes', 'additional_count', 'shared_count', 'modified', 'deletable'],
      fmt, 'image-diagnostics-' + d.section, 'image_diagnostics');
  };
  host.querySelectorAll('[data-imgdiag-edit]').forEach(b => b.onclick = () => {
    const id = b.dataset.imgdiagEdit;
    if (!(state.products || []).some(p => String(p.id) === String(id))) {
      return status('Product #' + id + ' is not pulled yet — Connect / Pull first, then Edit Product.');
    }
    switchTab('categories');
    selectProduct(id);
  });
  host.querySelectorAll('[data-imgdiag-goto]').forEach(b => b.onclick = () =>
    switchTab(b.dataset.imgdiagGoto === 'category' ? 'categories' : 'manufacturers'));
  host.querySelectorAll('[data-imgdiag-replace]').forEach(b => b.onclick = async () => {
    const row = d.items[+b.dataset.imgdiagReplace];
    if (!row) return;
    const before = row.image;
    const uploaded = await uploadImageToProduct(
      { id: row.id, model: row.model, name: row.name }, 'media');
    if (!uploaded) return; // picker cancelled — nothing changed
    // Show the new picture on this row right away (a WebP pick keeps
    // its .webp name unless the convert-to-JPG setting is on).
    row.image = uploaded.path;
    if (row.flag === 'missing' || row.flag === 'no_image') row.flag = 'ok';
    if (state.demo) {
      const p = (state.products || []).find(x => String(x.id) === String(row.id));
      if (p && p.image && p.image !== before
          && !(state.imageDiagnosticsFiles || []).some(f => f.path === p.image)) {
        state.imageDiagnosticsFiles = state.imageDiagnosticsFiles || [];
        state.imageDiagnosticsFiles.push({ path: p.image, size: 0, modified: '' });
      }
      load(false);
    } else {
      rerender();
      status('Picture uploaded for product #' + row.id + ' → images/' + uploaded.path +
        (uploaded.convertedFromWebp ? ' (WebP converted to JPG)' : uploaded.convertedFromAvif ? ' (AVIF converted to JPG)' : '') +
        (uploaded.markedChanged
          ? ' — Push products is highlighted at the top; press it to save the product row.'
          : ' — picture is live on the store.') +
        ' Press Rescan to refresh the diagnostics counts.');
    }
  });
  host.querySelectorAll('[data-imgdiag-pick]').forEach(cb => cb.onchange = () => {
    if (cb.checked) d.selected.set(cb.dataset.imgdiagPick, +cb.dataset.size || 0);
    else d.selected.delete(cb.dataset.imgdiagPick);
    rerender();
  });
  const all = host.querySelector('#imgDiagAll');
  if (all) all.onchange = () => {
    for (const r of d.items) {
      if (!r.deletable) continue;
      if (all.checked) d.selected.set(r.image, r.size || 0);
      else d.selected.delete(r.image);
    }
    rerender();
  };
  const delBtn = host.querySelector('#imgDiagDelete');
  if (delBtn) delBtn.onclick = async () => {
    const paths = [...d.selected.keys()];
    const totals = imgDiagSelectionTotals(d.selected);
    if (!paths.length) return;
    if (!confirm('Delete ' + totals.count + ' unused image file(s) (' +
        formatBytes(totals.bytes) + ') from the store?\n\n' +
        'The store re-checks each file is still unreferenced before deleting; ' +
        'anything referenced or shared is kept. This cannot be undone.')) return;
    if (state.demo) {
      state.imageDiagnosticsFiles = (state.imageDiagnosticsFiles || [])
        .filter(f => !d.selected.has(f.path));
      d.selected.clear();
      status('Demo: ' + totals.count + ' unused file(s) removed locally.');
      return load(false);
    }
    d.busy = true; rerender();
    let deleted = 0, refused = [], deleteMsg = '';
    try {
      for (let i = 0; i < paths.length; i += 200) {
        const r = await api32('image_diagnostics_delete', { method: 'POST',
          body: { paths: paths.slice(i, i + 200), confirm: 'DELETE_UNUSED_IMAGES' } });
        deleted += r.deleted_count || 0;
        refused = refused.concat(r.refused || []);
        if (r.summary) d.summary = r.summary;
      }
      d.selected.clear();
      deleteMsg = 'Deleted ' + deleted + ' unused image(s)' +
        (refused.length ? '; kept ' + refused.length + ' (' +
          refused.map(x => x.path + ': ' + x.reason).join(', ') + ')' : '') + '.';
    } catch (e) {
      d.error = 'Delete failed: ' + e.message;
      status(d.error);
    }
    d.busy = false;
    await load(false);
    if (deleteMsg) status(deleteMsg);
  };
}

async function renderDiagnostics() {
  const mount = $('#tab-diagnostics');
  mount.innerHTML = viewHead('Store Diagnostic', 'Versions, sizes and writability checks from the store.') +
    '<div class="toolbar"><button id="dgRefresh">↻ Run diagnostic</button> <span id="dgWhen" class="muted"></span></div>' +
    '<div id="dgBody"><p class="muted">Loading…</p></div>' +
    '<div id="imgDiagBody"></div>';
  renderImageDiagnostics(mount.querySelector('#imgDiagBody'));
  let running = false;
  const run = async () => {
    if (running) return;
    running = true;
    const btn = mount.querySelector('#dgRefresh');
    const body = mount.querySelector('#dgBody');
    const when = mount.querySelector('#dgWhen');
    btn.disabled = true;
    btn.textContent = '⏳ Running diagnostic…';
    body.innerHTML = '<p class="muted">⏳ Running diagnostic — asking the store…</p>';
    status('Running store diagnostic…');
    let d = null, lastErr = null;
    // Socket hang ups happen on flaky connections: retry quietly twice.
    for (let attempt = 1; attempt <= 3 && !d; attempt++) {
      try {
        d = state.demo ? (state.diagnostics || {}) : await api32('diagnostics');
      } catch (e) {
        lastErr = e;
        if (attempt < 3 && /socket hang up|ECONNRESET|ETIMEDOUT|network|fetch/i.test(e.message || '')) {
          body.innerHTML = `<p class="muted">⏳ Connection hiccup — retrying (${attempt + 1} of 3)…</p>`;
          await new Promise(r => setTimeout(r, 900 * attempt));
        } else break;
      }
    }
    running = false;
    btn.disabled = false;
    btn.textContent = '↻ Run diagnostic';
    if (!d) {
      const plain = /socket hang up|ECONNRESET/i.test((lastErr && lastErr.message) || '')
        ? 'The connection to the store dropped while running the diagnostic (socket hang up). Nothing was changed on the store.'
        : 'The diagnostic could not run: ' + ((lastErr && lastErr.message) || 'unknown error');
      body.innerHTML = `<div class="notice"><p>${esc(plain)}</p>` +
        '<p><button id="dgRetry" class="primary">↻ Retry diagnostic</button></p></div>';
      body.querySelector('#dgRetry').onclick = run;
      status('Diagnostic did not finish — connection dropped. Press Retry diagnostic.');
      return;
    }
    state.diagnostics = d;
    const stamp = new Date().toLocaleString();
    when.textContent = 'Last run: ' + stamp;
    body.innerHTML = simpleTable(diagRows(d), ['check', 'value']);
    status('Store diagnostic finished — ' + stamp + '.');
  };
  mount.querySelector('#dgRefresh').onclick = run;
  run();
}
async function renderCompatibility() {
  const mount = $('#tab-compatibility');
  mount.innerHTML = viewHead('Database Compatibility Test', 'Checks the store database and server against what Store Manager needs.') +
    '<div class="toolbar"><button id="cpRefresh">↻ Run test</button></div><div id="cpBody"><p class="muted">Loading…</p></div>';
  const run = async () => {
    const body = mount.querySelector('#cpBody');
    let checks;
    if (state.demo) checks = (state.compatibility || {}).checks || [];
    else {
      try { checks = (await api32('compatibility')).checks || []; }
      catch (e) { body.innerHTML = `<div class="notice">${esc(e.message)}</div>`; return; }
    }
    body.innerHTML = checks.length ? '<div class="gridwrap"><table><thead><tr><th>Check</th><th>Result</th><th>Detail</th></tr></thead><tbody>' +
      checks.map(c => `<tr><td>${esc(c.name)}</td>
        <td>${c.ok ? '<span class="pill on">pass</span>' : '<span class="pill off">check</span>'}</td>
        <td>${esc(c.detail || '')}</td></tr>`).join('') + '</tbody></table></div>'
      : '<p class="muted">No checks returned.</p>';
  };
  mount.querySelector('#cpRefresh').onclick = run;
  run();
}
function renderPendingData() {
  const mount = $('#tab-pendingdata');
  const groups = [];
  if (state.changed.size) groups.push(['products', state.changed]);
  for (const k of Object.keys(state.pending)) if (state.pending[k].size) groups.push([k, state.pending[k]]);
  mount.innerHTML = viewHead('Pending (Bridge) Data', 'Edits made on this computer that have not been posted to the store yet. They survive closing the app.') +
    (groups.length ? groups.map(([k, map]) => `<div class="reportbox"><h3>${esc(k.replace(/_/g, ' '))}
        <span class="muted">(${map.size} pending)</span>
        <button style="float:right" data-pend-clear="${esc(k)}">Clear ${esc(k.replace(/_/g, ' '))}</button></h3>
        ${simpleTable([...map.values()].slice(0, 50).map(r => ({
          id: r.id, name: r.name || r.title || r.code || r.customer || '', model: r.model || '' })), ['id', 'name', 'model'])}
      </div>`).join('') +
      '<p><button id="pendPost" class="primary">Post Changes to Web</button> ' +
      '<button id="pendClearAll" class="danger">Clear all changes</button></p>'
    : '<div class="lock-panel"><div class="big">✔</div><h2>Nothing pending</h2><p>Every edit has been posted, or no edits have been made yet.</p></div>');
  mount.querySelectorAll('[data-pend-clear]').forEach(b => b.onclick = () => {
    const k = b.dataset.pendClear;
    if (!confirm(`Clear pending ${k.replace(/_/g, ' ')} changes? They will be lost.`)) return;
    if (k === 'products') state.changed.clear(); else delete state.pending[k];
    saveCache(); renderAll(); renderPendingData();
    status(`Pending ${k.replace(/_/g, ' ')} cleared. Pull to refresh those rows from the store.`);
  });
  const post = mount.querySelector('#pendPost');
  if (post) post.onclick = () => postAllPending().then(renderPendingData).catch(e => status('Failed: ' + e.message));
  const clearAll = mount.querySelector('#pendClearAll');
  if (clearAll) clearAll.onclick = () => { clearAllChanges(); renderPendingData(); };
}

// ---------- Tools: Raw Table Editor / Custom SQL / Logs / FTP queue ----------
let rawState = { table: '', columns: [], rows: [], pk: '' };
async function renderRawEditor() {
  const mount = $('#tab-raweditor');
  mount.innerHTML = viewHead('Raw Table Editor', 'Edit store database tables directly. Powerful and unforgiving — back up first (Tools → Database Backup/Restore). Masked/sensitive cells are read-only.') +
    '<div class="toolbar"><label>Table <select id="rawTable"></select></label>' +
    '<button id="rawLoad" class="primary">Load table</button>' +
    '<label>Page size <select id="rawPageSize"><option>50</option><option selected>200</option><option>500</option></select></label>' +
    '<button id="rawPrev">← Prev</button><button id="rawNext">Next →</button>' +
    '<span class="muted" id="rawInfo"></span></div>' +
    '<div class="toolbar"><button id="rawInsert">＋ Insert row…</button>' +
    '<button id="rawDdlToggle">Schema (DDL)…</button>' +
    '<span class="hint">Insert/delete/DDL ask for typed confirmation and are audit-logged. Back up first.</span></div>' +
    '<div id="rawDdl" hidden></div>' +
    '<div id="rawBody"><p class="muted">Pick a table and press Load table.</p></div>';
  const sel = mount.querySelector('#rawTable');
  let tables = [];
  if (state.demo) tables = state.rawTables || [];
  else {
    try { tables = (await api32('raw_tables')).items || []; }
    catch (e) { mount.querySelector('#rawBody').innerHTML = `<div class="notice">${esc(e.message)}</div>`; return; }
  }
  sel.innerHTML = tables.map(t => { const n = t.table || t.name; return `<option value="${esc(n)}">${esc(n)} (${esc(t.rows)} rows)</option>`; }).join('');
  if (rawState.table && tables.some(t => (t.table || t.name) === rawState.table)) sel.value = rawState.table;
  let rawOffset = 0;
  const loadRaw = async () => {
    const table = sel.value;
    const body = mount.querySelector('#rawBody');
    const pageSize = parseInt(mount.querySelector('#rawPageSize').value, 10) || 200;
    try {
      let data;
      if (state.demo) {
        data = (state.rawTableData || {})[table] ||
          { columns: ['id', 'name'], pk: 'id', rows: [{ id: 1, name: 'Demo row' }], total: 1 };
        data = { ...data, rows: (data.rows || []).slice(rawOffset, rawOffset + pageSize),
          total: data.total ?? (data.rows || []).length };
      } else data = await api32('raw_table', { query: { table, limit: pageSize, offset: rawOffset } });
      // Plugin returns column objects {name,type,key,...}; demo strings.
      const colNames = (data.columns || []).map(c => typeof c === 'string' ? c : c.name);
      const pkCol = (data.columns || []).find(c => typeof c === 'object' && c.key === 'PRI');
      rawState = { table, columns: colNames, rows: data.rows || data.items || [],
        total: data.total ?? (data.rows || []).length, offset: rawOffset, pageSize,
        pk: data.pk || (pkCol && pkCol.name) || colNames[0] || 'id' };
      mount.querySelector('#rawInfo').textContent =
        `rows ${rawState.total ? rawOffset + 1 : 0}–${rawOffset + rawState.rows.length} of ${rawState.total} · primary key: ${rawState.pk}`;
      body.innerHTML = '<div class="gridwrap"><table><thead><tr>' +
        rawState.columns.map(c => `<th>${esc(c)}</th>`).join('') + '<th></th></tr></thead><tbody>' +
        rawState.rows.map((r, ix) => `<tr data-ix="${ix}">` + rawState.columns.map(c => {
          const masked = isSensitiveKey(c) || r[c] === '••••••••';
          if (masked || c === rawState.pk) return `<td>${masked ? '••••••••' : esc(r[c] ?? '')}</td>`;
          return `<td><input data-raw-f="${esc(c)}" value="${esc(r[c] ?? '')}"></td>`;
        }).join('') + `<td><button data-raw-save="${ix}">Save row</button>
          <button class="danger" data-raw-del="${ix}">Delete</button></td></tr>`).join('') +
        '</tbody></table></div>';
      body.querySelectorAll('[data-raw-save]').forEach(btn => btn.onclick = async () => {
        const ix = +btn.dataset.rawSave;
        const tr = body.querySelector(`tr[data-ix="${ix}"]`);
        const row = rawState.rows[ix];
        const fields = {};
        tr.querySelectorAll('[data-raw-f]').forEach(inp => {
          if (String(row[inp.dataset.rawF] ?? '') !== inp.value) fields[inp.dataset.rawF] = inp.value;
        });
        if (!Object.keys(fields).length) return status('No changes in that row.');
        const typed = prompt(`Write directly to table “${table}” row ${rawState.pk}=${row[rawState.pk]}?\nFields: ${Object.keys(fields).join(', ')}\nType WRITE to confirm:`);
        if (typed !== 'WRITE') return status('Raw write cancelled — you must type WRITE exactly.');
        if (state.demo) { Object.assign(row, fields); return status('Demo: raw row updated locally.'); }
        try {
          await api32('raw_update', { method: 'POST',
            body: { table, pk: { [rawState.pk]: row[rawState.pk] }, fields, confirm: 'WRITE' } });
          Object.assign(row, fields);
          status(`Row ${rawState.pk}=${row[rawState.pk]} written to ${table}.`);
        } catch (e) { status('Raw write failed: ' + e.message); }
      });
      body.querySelectorAll('[data-raw-del]').forEach(btn => btn.onclick = async () => {
        const row = rawState.rows[+btn.dataset.rawDel];
        const typed = prompt(`Delete row ${rawState.pk}=${row[rawState.pk]} from “${table}” permanently?\nType DELETE_ROW to confirm:`);
        if (typed !== 'DELETE_ROW') return status('Raw delete cancelled.');
        if (state.demo) {
          rawState.rows.splice(+btn.dataset.rawDel, 1);
          btn.closest('tr').remove();
          return status('Demo: row deleted locally.');
        }
        try {
          await api32('raw_delete', { method: 'POST',
            body: { table, pk: { [rawState.pk]: row[rawState.pk] }, confirm: 'DELETE_ROW' } });
          status('Row deleted from ' + table + '.');
          loadRaw();
        } catch (e) { status('Raw delete failed: ' + e.message); }
      });
    } catch (e) { body.innerHTML = `<div class="notice">${esc(e.message)}</div>`; }
  };
  mount.querySelector('#rawLoad').onclick = () => { rawOffset = 0; loadRaw(); };
  mount.querySelector('#rawPrev').onclick = () => {
    rawOffset = Math.max(0, rawOffset - (parseInt(mount.querySelector('#rawPageSize').value, 10) || 200));
    loadRaw();
  };
  mount.querySelector('#rawNext').onclick = () => {
    rawOffset += parseInt(mount.querySelector('#rawPageSize').value, 10) || 200;
    loadRaw();
  };
  mount.querySelector('#rawInsert').onclick = async () => {
    const table = sel.value;
    if (!rawState.columns || rawState.table !== table)
      return status('Load the table first so its columns are known.');
    const values = {};
    for (const col of rawState.columns) {
      if (col === rawState.pk || isSensitiveKey(col)) continue;
      const v = prompt(`Insert into ${table} — value for ${col} (blank = default/skip):`, '');
      if (v === null) return status('Insert cancelled.');
      if (v !== '') values[col] = v;
    }
    if (!Object.keys(values).length) return status('Nothing to insert.');
    if (!confirm(`Insert a row into ${table}?\n${JSON.stringify(values)}`)) return;
    if (state.demo) return status('Demo: row would be inserted into ' + table + '.');
    try {
      const r = await api32('raw_insert', { method: 'POST', body: { table, values } });
      status(`Inserted into ${table}${r.id ? ' (id ' + r.id + ')' : ''}.`);
      loadRaw();
    } catch (e) { status('Raw insert failed: ' + e.message); }
  };
  mount.querySelector('#rawDdlToggle').onclick = () => {
    const host = mount.querySelector('#rawDdl');
    host.hidden = !host.hidden;
    if (host.hidden || host.dataset.built) return;
    host.dataset.built = '1';
    host.innerHTML = `<div class="addform">
      <label>Operation<select id="ddlOp">
        <option value="add_column">Add column</option>
        <option value="drop_column">Drop column</option>
        <option value="rename_column">Rename column</option>
        <option value="add_index">Add index</option>
        <option value="rename_table">Rename table</option></select></label>
      <label>Column<input id="ddlColumn"></label>
      <label>New name<input id="ddlNew"></label>
      <label>Type<select id="ddlType">${['varchar(255)', 'varchar(64)', 'text', 'int',
        'bigint', 'decimal(15,4)', 'float', 'tinyint', 'datetime', 'date']
        .map(t => `<option>${t}</option>`).join('')}</select></label>
      <label><input type="checkbox" id="ddlNullable" checked> Nullable</label>
      <label><input type="checkbox" id="ddlUnique"> Unique index</label>
      <button id="ddlRun" class="danger">Run DDL…</button>
      <span class="hint">Structured DDL only (no free-form SQL), typed DDL confirmation, audit-logged. Primary keys and Store Manager tables are protected.</span></div>`;
    host.querySelector('#ddlRun').onclick = async () => {
      const op = host.querySelector('#ddlOp').value;
      const table = sel.value;
      const typed = prompt(`Schema change on “${table}” (${op}). Back up first!\nType DDL to confirm:`);
      if (typed !== 'DDL') return status('DDL cancelled — type DDL exactly.');
      const body = { op, table, confirm: 'DDL',
        column: host.querySelector('#ddlColumn').value.trim(),
        new_column: host.querySelector('#ddlNew').value.trim(),
        new_table: host.querySelector('#ddlNew').value.trim(),
        type: host.querySelector('#ddlType').value,
        nullable: host.querySelector('#ddlNullable').checked,
        unique: host.querySelector('#ddlUnique').checked,
        columns: host.querySelector('#ddlColumn').value.split(',').map(x => x.trim()).filter(Boolean) };
      if (state.demo) return status('Demo: DDL would run on the store. Nothing changed.');
      try {
        const r = await api32('raw_ddl', { method: 'POST', body });
        status('DDL done: ' + r.sql);
        renderRawEditor();
      } catch (e) { status('DDL failed: ' + e.message); }
    };
  };
}
// ---------- Tools: Visual Query Builder + Custom SQL + MySQL help ----------
// Schema cache shared by the builder and editor autocomplete; filled from
// the token bridge (raw_tables / table_columns) or demo data. Read-only
// by default: builder SQL is a single SELECT and still runs through the
// guarded custom_sql action.
const sqlSchema = { tables: [], columnsByTable: {} };
let sqlLastResult = { rows: [], columns: [] };
const DEMO_TABLE_COLUMNS = {
  products: ['products_id', 'products_model', 'products_price', 'products_quantity',
    'products_status', 'products_image', 'manufacturers_id', 'products_date_added'],
  categories: ['categories_id', 'parent_id', 'categories_status', 'sort_order'],
  customers: ['customers_id', 'customers_firstname', 'customers_lastname',
    'customers_email_address', 'customers_telephone'],
  orders: ['orders_id', 'customers_id', 'customers_name', 'date_purchased',
    'orders_status', 'order_total', 'payment_method'],
  configuration: ['configuration_id', 'configuration_title', 'configuration_key',
    'configuration_value', 'configuration_group_id'],
  manufacturers: ['manufacturers_id', 'manufacturers_name', 'manufacturers_image']
};
async function loadSqlTables() {
  if (sqlSchema.tables.length) return sqlSchema.tables;
  let items = [];
  if (state.demo) items = state.rawTables || [];
  else items = (await api32('raw_tables')).items || [];
  sqlSchema.tables = items.map(t => t.table || t.name).filter(Boolean);
  return sqlSchema.tables;
}
async function loadSqlColumns(table) {
  if (sqlSchema.columnsByTable[table]) return sqlSchema.columnsByTable[table];
  let cols = [];
  if (state.demo) {
    const d = (state.rawTableData || {})[table];
    cols = (d && d.columns) || DEMO_TABLE_COLUMNS[table] || [];
    cols = cols.map(c => typeof c === 'string' ? { name: c, type: '' } : c);
  } else {
    try {
      const r = await api32('table_columns', { query: { table } });
      cols = r.columns || [];
    } catch (e) {
      // Older plugin: fall back to raw_table's column list.
      const r = await api32('raw_table', { query: { table, limit: 1, offset: 0 } });
      cols = (r.columns || []).map(c => typeof c === 'string' ? { name: c, type: '' } : c);
    }
  }
  sqlSchema.columnsByTable[table] = cols;
  return cols;
}
const MYSQL_HELP = [
  ['Count rows', 'SELECT COUNT(*) AS total FROM products'],
  ['Active products, newest first', 'SELECT products_id, products_model, products_price FROM products WHERE products_status = 1 ORDER BY products_date_added DESC LIMIT 50'],
  ['Products with no image', "SELECT products_id, products_model FROM products WHERE products_image IS NULL OR products_image = '' LIMIT 100"],
  ['Orders this month', 'SELECT COUNT(*) AS orders, SUM(order_total) AS sales FROM orders WHERE date_purchased >= DATE_FORMAT(NOW(), \'%Y-%m-01\')'],
  ['Top models by quantity sold', 'SELECT products_model, SUM(products_quantity) AS sold FROM orders_products GROUP BY products_model ORDER BY sold DESC LIMIT 25'],
  ['Find a setting', "SELECT configuration_key, configuration_value FROM configuration WHERE configuration_key LIKE '%SHIPPING%'"],
  ['Describe a table', 'DESCRIBE products'],
  ['Show tables', 'SHOW TABLES'],
  ['Explain a query (why is it slow?)', 'EXPLAIN SELECT * FROM products WHERE products_model = \'EXAMPLE\'']
];
function renderCustomSql() {
  const mount = $('#tab-customsql');
  mount.innerHTML = viewHead('Custom SQL & Visual Query Builder',
    'Build a query visually or write SQL. Read-only by default; writes need the checkbox and a typed confirmation. Back up first.');
  const panes = subTabs(mount, [['vqb', 'Visual Query Builder'],
    ['editor', 'SQL Editor'], ['help', 'MySQL Help']]);

  // ---- SQL editor pane (built first so the builder can hand SQL to it) ----
  panes.editor.innerHTML = `
  <textarea id="sqlText" class="code" spellcheck="false" placeholder="SELECT products_id, products_model FROM products LIMIT 20"></textarea>
  <div id="sqlSuggest" class="sql-suggest"></div>
  <div class="toolbar">
    <label><input type="checkbox" id="sqlWrite"> Allow write statements (INSERT / UPDATE / DELETE …)</label>
    <button id="sqlFormat">Format SQL</button>
    <button id="sqlRun" class="primary">Run SQL</button>
    <button id="sqlExport">Export results CSV</button>
    <label>Saved SQL<select id="sqlSaved"><option value="">— saved queries —</option></select></label>
    <button id="sqlLoadSaved">Load</button>
    <label>Save as<input id="sqlSaveName" placeholder="Low stock check"></label>
    <button id="sqlSave">Save query</button>
    <button id="sqlDeleteSaved" class="danger">Delete saved</button>
    <span class="hint">DROP / TRUNCATE ask you to type WRITE-DESTROY. Start typing for autocomplete (tables load from the store).</span>
  </div>
  <div id="sqlResult"></div>`;
  const sqlText = panes.editor.querySelector('#sqlText');
  const suggestBox = panes.editor.querySelector('#sqlSuggest');
  loadSqlTables().catch(() => {});
  sqlText.addEventListener('input', () => {
    const { prefix, suggestions } = sqlAutocomplete(sqlText.value,
      sqlText.selectionStart, sqlSchema);
    suggestBox.innerHTML = suggestions.map(s =>
      `<button type="button" data-suggest="${esc(s)}">${esc(s)}</button>`).join('');
    suggestBox.querySelectorAll('[data-suggest]').forEach(b => b.onclick = () => {
      const pos = sqlText.selectionStart;
      sqlText.value = sqlText.value.slice(0, pos - prefix.length) + b.dataset.suggest +
        sqlText.value.slice(pos);
      const np = pos - prefix.length + b.dataset.suggest.length;
      sqlText.focus(); sqlText.setSelectionRange(np, np);
      suggestBox.innerHTML = '';
      // Picking a table loads its columns for field autocomplete.
      if (sqlSchema.tables.includes(b.dataset.suggest))
        loadSqlColumns(b.dataset.suggest).catch(() => {});
    });
  });
  panes.editor.querySelector('#sqlFormat').onclick = () => {
    if (!sqlText.value.trim()) return status('Type a SQL statement first.');
    sqlText.value = formatSql(sqlText.value);
    status('SQL formatted (meaning unchanged).');
  };
  const runSql = async (sql, resultEl) => {
    const kind = sqlKind(sql);
    const write = panes.editor.querySelector('#sqlWrite').checked;
    if (kind !== 'read' && !write)
      return status('That is a write statement — tick “Allow write statements” first, or run a SELECT.');
    if (kind === 'write' || kind === 'destroy') {
      const need = kind === 'destroy' ? 'WRITE-DESTROY' : 'WRITE';
      const typed = prompt(`This ${kind === 'destroy' ? 'DESTROYS data (DROP/TRUNCATE)' : 'writes to the store database'}:\n${sql.slice(0, 300)}\n\nType ${need} to confirm:`);
      if (typed !== need) return status(`SQL cancelled — you must type ${need} exactly.`);
      if (state.demo) { resultEl.innerHTML = '<div class="notice">Demo: the statement would run on the store. Nothing changed.</div>'; return; }
      try {
        const r = await api32('custom_sql', { method: 'POST', body: { sql, write: true, confirm: need } });
        resultEl.innerHTML = `<div class="notice">Done — ${esc(r.affected ?? 0)} row(s) affected.</div>`;
      } catch (e) { resultEl.innerHTML = `<div class="notice">${esc(e.message)}</div>`; }
      return;
    }
    if (state.demo) {
      resultEl.innerHTML = '<p class="muted">Demo result:</p>' + simpleTable(
        state.products.slice(0, 5).map(p => ({ products_id: p.id, products_model: p.model, products_price: p.price })));
      return;
    }
    try {
      const r = await api32('custom_sql', { method: 'POST', body: { sql, write: false } });
      sqlLastResult = { rows: r.rows || [], columns: r.columns || [] };
      resultEl.innerHTML = `<p class="muted">${(r.rows || []).length} row(s)${r.truncated ? ' (truncated at 500)' : ''}</p>` +
        simpleTable(r.rows || [], r.columns);
    } catch (e) { resultEl.innerHTML = `<div class="notice">${esc(e.message)}</div>`; }
  };
  panes.editor.querySelector('#sqlRun').onclick = () => {
    const sql = sqlText.value.trim();
    if (!sql) return status('Type a SQL statement first.');
    runSql(sql, panes.editor.querySelector('#sqlResult'));
  };
  const refreshSavedSql = () => {
    const list = lsGet('zenx-saved-sql-v1', []);
    panes.editor.querySelector('#sqlSaved').innerHTML =
      '<option value="">— saved queries —</option>' +
      list.map((q, i) => `<option value="${i}">${esc(q.name)}</option>`).join('');
  };
  refreshSavedSql();
  panes.editor.querySelector('#sqlSave').onclick = () => {
    const name = panes.editor.querySelector('#sqlSaveName').value.trim();
    const sql = sqlText.value.trim();
    if (!name || !sql) return status('Name the query and type the SQL first.');
    const list = lsGet('zenx-saved-sql-v1', [])
      .filter(q => q.name.toLowerCase() !== name.toLowerCase());
    list.push({ name, sql });
    lsSet('zenx-saved-sql-v1', list);
    refreshSavedSql();
    status(`SQL query “${name}” saved to the library.`);
  };
  panes.editor.querySelector('#sqlLoadSaved').onclick = () => {
    const q = lsGet('zenx-saved-sql-v1', [])[+panes.editor.querySelector('#sqlSaved').value];
    if (!q) return status('Pick a saved query first.');
    sqlText.value = q.sql;
    status(`Loaded “${q.name}” — review, then Run SQL.`);
  };
  panes.editor.querySelector('#sqlDeleteSaved').onclick = () => {
    const list = lsGet('zenx-saved-sql-v1', []);
    const i = +panes.editor.querySelector('#sqlSaved').value;
    if (!list[i]) return status('Pick a saved query first.');
    list.splice(i, 1);
    lsSet('zenx-saved-sql-v1', list);
    refreshSavedSql();
  };
  panes.editor.querySelector('#sqlExport').onclick = () => {
    if (!sqlLastResult.rows.length) return status('Run a SELECT first, then export its results.');
    exportRows(sqlLastResult.rows,
      sqlLastResult.columns.length ? sqlLastResult.columns : Object.keys(sqlLastResult.rows[0]),
      'csv', 'zenx-sql-results', 'sql');
  };

  // ---- Visual Query Builder pane ----
  panes.vqb.innerHTML = `
  <div class="toolbar">
    <label>Table <select id="vqbTable"><option value="">Loading tables…</option></select></label>
    <button id="vqbLoadFields" class="primary">Load fields</button>
    <label><input type="checkbox" id="vqbDistinct"> DISTINCT</label>
    <span class="muted" id="vqbInfo"></span>
  </div>
  <div id="vqbFields"><p class="muted">Pick a table and press Load fields. Tick the fields to show (none ticked = all fields).</p></div>
  <h3 class="vqb-h">Where (filters)</h3>
  <div id="vqbWhere"></div>
  <div class="toolbar"><button id="vqbAddWhere">＋ Add filter</button></div>
  <div class="toolbar">
    <label>Order by <select id="vqbOrder"><option value="">(none)</option></select></label>
    <select id="vqbDir"><option>ASC</option><option>DESC</option></select>
    <label>Limit <input id="vqbLimit" type="number" min="1" max="500" value="100" style="width:80px"></label>
    <label>Offset <input id="vqbOffset" type="number" min="0" value="0" style="width:80px"></label>
  </div>
  <h3 class="vqb-h">Generated SQL (read-only SELECT)</h3>
  <pre id="vqbSql" class="code-preview">Pick a table to start.</pre>
  <div class="toolbar">
    <button id="vqbRun" class="primary">Run query</button>
    <button id="vqbToEditor">Copy to SQL Editor</button>
    <span class="hint">Runs read-only through the same guarded bridge as Custom SQL. Secret-named columns come back masked.</span>
  </div>
  <div id="vqbResult"></div>`;
  const vq = id => panes.vqb.querySelector(id);
  let vqbColumns = [];
  const fieldOptions = sel => '<option value="">(pick field)</option>' +
    vqbColumns.map(c => `<option value="${esc(c.name)}" ${c.name === sel ? 'selected' : ''}>${esc(c.name)}${c.type ? ' · ' + esc(c.type) : ''}</option>`).join('');
  const refreshVqbSql = () => {
    try {
      const spec = {
        table: vq('#vqbTable').value,
        distinct: vq('#vqbDistinct').checked,
        fields: [...panes.vqb.querySelectorAll('[data-vqb-field]:checked')].map(c => c.dataset.vqbField),
        where: [...panes.vqb.querySelectorAll('.vqb-where-row')].map(row => ({
          join: row.querySelector('[data-w-join]').value,
          field: row.querySelector('[data-w-field]').value,
          op: row.querySelector('[data-w-op]').value,
          value: row.querySelector('[data-w-value]').value
        })).filter(w => w.field),
        orderBy: vq('#vqbOrder').value, orderDir: vq('#vqbDir').value,
        limit: vq('#vqbLimit').value, offset: vq('#vqbOffset').value
      };
      vq('#vqbSql').textContent = spec.table ? buildVisualQuery(spec) : 'Pick a table to start.';
      vq('#vqbSql').dataset.error = '';
    } catch (e) {
      vq('#vqbSql').textContent = '⚠ ' + e.message;
      vq('#vqbSql').dataset.error = '1';
    }
  };
  const addWhereRow = () => {
    const row = document.createElement('div');
    row.className = 'toolbar vqb-where-row';
    row.innerHTML = `
      <select data-w-join><option>AND</option><option>OR</option></select>
      <select data-w-field>${fieldOptions('')}</select>
      <select data-w-op>${VQB_OPS.map(op => `<option>${esc(op)}</option>`).join('')}</select>
      <input data-w-value placeholder="value (IN: a, b, c · BETWEEN: 10 and 50)" style="flex:1;min-width:180px">
      <button type="button" data-w-remove class="danger">Remove</button>`;
    row.querySelector('[data-w-remove]').onclick = () => { row.remove(); refreshVqbSql(); };
    row.querySelectorAll('select,input').forEach(el =>
      el.addEventListener('input', refreshVqbSql));
    vq('#vqbWhere').appendChild(row);
    refreshVqbSql();
  };
  vq('#vqbAddWhere').onclick = addWhereRow;
  ['#vqbDistinct', '#vqbOrder', '#vqbDir', '#vqbLimit', '#vqbOffset'].forEach(id =>
    vq(id).addEventListener('input', refreshVqbSql));
  vq('#vqbLoadFields').onclick = async () => {
    const table = vq('#vqbTable').value;
    if (!table) return status('Pick a table first.');
    try {
      vqbColumns = await loadSqlColumns(table);
      vq('#vqbInfo').textContent = `${table}: ${vqbColumns.length} field(s)`;
      vq('#vqbFields').innerHTML =
        '<div class="toolbar"><button id="vqbAllFields">Tick all</button>' +
        '<button id="vqbNoFields">Tick none (= all)</button></div>' +
        '<div class="vqb-field-grid">' + vqbColumns.map(c =>
          `<label><input type="checkbox" data-vqb-field="${esc(c.name)}"> ${esc(c.name)}` +
          `${c.type ? ` <small class="muted">${esc(c.type)}</small>` : ''}` +
          `${c.secret ? ' <small class="muted">(masked)</small>' : ''}</label>`).join('') + '</div>';
      panes.vqb.querySelectorAll('[data-vqb-field]').forEach(c =>
        c.addEventListener('change', refreshVqbSql));
      vq('#vqbAllFields').onclick = () => {
        panes.vqb.querySelectorAll('[data-vqb-field]').forEach(c => c.checked = true);
        refreshVqbSql();
      };
      vq('#vqbNoFields').onclick = () => {
        panes.vqb.querySelectorAll('[data-vqb-field]').forEach(c => c.checked = false);
        refreshVqbSql();
      };
      vq('#vqbOrder').innerHTML = '<option value="">(none)</option>' +
        vqbColumns.map(c => `<option value="${esc(c.name)}">${esc(c.name)}</option>`).join('');
      panes.vqb.querySelectorAll('[data-w-field]').forEach(sel => {
        const keep = sel.value; sel.innerHTML = fieldOptions(keep);
      });
      refreshVqbSql();
    } catch (e) { status('Could not load fields: ' + e.message); }
  };
  vq('#vqbRun').onclick = () => {
    refreshVqbSql();
    if (vq('#vqbSql').dataset.error) return status('Fix the query first: ' + vq('#vqbSql').textContent);
    runSql(vq('#vqbSql').textContent, vq('#vqbResult'));
  };
  vq('#vqbToEditor').onclick = () => {
    refreshVqbSql();
    if (vq('#vqbSql').dataset.error) return status('Fix the query first.');
    sqlText.value = vq('#vqbSql').textContent;
    mount.querySelectorAll('.subtabs button')[1].click();
    status('Query copied to the SQL Editor — review it, then Run SQL.');
  };
  loadSqlTables().then(tables => {
    vq('#vqbTable').innerHTML = tables.length
      ? tables.map(t => `<option value="${esc(t)}">${esc(t)}</option>`).join('')
      : '<option value="">No tables — connect &amp; pull, or load Demo</option>';
    if (tables.includes('products')) vq('#vqbTable').value = 'products';
    refreshVqbSql();
  }).catch(e => { vq('#vqbTable').innerHTML = `<option value="">${esc(e.message)}</option>`; });

  // ---- MySQL help pane ----
  panes.help.innerHTML = '<p class="hint">Tap an example to load it into the SQL Editor. ' +
    'Read-only examples run as-is; nothing here writes. Full reference: dev.mysql.com/doc/refman/8.0/en/</p>' +
    MYSQL_HELP.map(([label, sql], i) =>
      `<div class="toolbar"><button data-help-sql="${i}">${esc(label)}</button>
       <code class="muted">${esc(sql)}</code></div>`).join('');
  panes.help.querySelectorAll('[data-help-sql]').forEach(b => b.onclick = () => {
    sqlText.value = MYSQL_HELP[+b.dataset.helpSql][1];
    mount.querySelectorAll('.subtabs button')[1].click();
    status('Example loaded in the SQL Editor — press Run SQL when ready.');
  });
}
function renderLogView(viewId, type, title, sub) {
  const mount = $('#tab-' + viewId);
  mount.innerHTML = viewHead(title, sub) +
    `<div class="toolbar"><button id="logRefresh-${viewId}">↻ Refresh</button></div><div id="logBody-${viewId}"><p class="muted">Loading…</p></div>`;
  const run = async () => {
    const body = mount.querySelector('#logBody-' + viewId);
    let items;
    if (state.demo) items = (state.logs || {})[type] || [];
    else {
      try {
        const r = await api32('logs', { query: { type } });
        if (r.available === false) {
          body.innerHTML = `<div class="notice">${esc(r.note || 'This log is not available on the store.')}</div>`;
          return;
        }
        items = r.items || [];
        if (r.note) body.dataset.note = r.note; else delete body.dataset.note;
      } catch (e) { body.innerHTML = `<div class="notice">${esc(e.message)}</div>`; return; }
    }
    if (!unlocked() && items.length > 50) items = items.slice(0, 50);
    body.innerHTML = (unlocked() ? '' : '<p class="hint">Free edition shows the latest 50 log lines — Pro shows everything the store returns.</p>') +
      (body.dataset.note ? `<div class="notice">${esc(body.dataset.note)}</div>` : '') +
      (items.length ? simpleTable(items.map(i => typeof i === 'string' ? { message: i } : i))
        : '<p class="muted">Log is empty.</p>');
  };
  mount.querySelector('#logRefresh-' + viewId).onclick = run;
  run();
}
async function renderFtpQueue() {
  const mount = $('#tab-ftpqueue');
  mount.innerHTML = viewHead('FTP Tasks Queue', 'Uploads and downloads Store Manager has done on this computer, merged with the store queue when available.') +
    '<div class="toolbar"><button id="ftpRefresh">↻ Refresh</button>' +
    '<button id="ftpClear">Clear local history</button></div><div id="ftpBody"><p class="muted">Loading…</p></div>';
  const run = async () => {
    const body = mount.querySelector('#ftpBody');
    const local = lsGet('zenx-ftp-queue-v1', []);
    let remote = [], note = '';
    if (state.demo) remote = state.ftpQueue || [];
    else {
      try { remote = (await api32('ftp_queue')).items || []; }
      catch (e) { note = e.message; }
    }
    const rows = [...local.map(r => ({ ...r, source: 'this computer' })),
      ...remote.map(r => ({ ...r, source: state.demo ? 'demo store' : 'store' }))];
    body.innerHTML = (note ? `<div class="notice">${esc(note)}</div>` : '') +
      (rows.length ? simpleTable(rows) : '<p class="muted">No file transfers yet. Uploads (media) and backup downloads will appear here.</p>');
  };
  mount.querySelector('#ftpRefresh').onclick = run;
  mount.querySelector('#ftpClear').onclick = () => {
    if (!confirm('Clear the local transfer history on this computer?')) return;
    lsSet('zenx-ftp-queue-v1', []); run();
  };
  run();
}

// ---------- Addons: scheduled tasks / auto import / integrations / USPS ----------
function scheduledTasksHtml(onlyActive) {
  const tasks = getScheduledTasks().filter(t => !onlyActive || t.enabled);
  if (!tasks.length)
    return `<p class="muted">${onlyActive ? 'No active scheduled tasks.' : 'No scheduled tasks yet.'}
      Add one below, or set up Automated Product Import / Automated Backup.</p>`;
  return '<div class="gridwrap"><table><thead><tr><th>Name</th><th>Type</th><th>Schedule</th><th>Enabled</th><th>Next run</th><th></th></tr></thead><tbody>' +
    tasks.map(t => `<tr><td>${esc(t.name)}</td><td>${esc(t.type)}</td>
      <td>${esc(t.frequency)} ${esc(t.time || '')}</td>
      <td><input type="checkbox" data-task-on="${esc(t.id)}" ${t.enabled ? 'checked' : ''}></td>
      <td>${t.enabled ? esc(nextRunFor(t).toLocaleString()) : '—'}</td>
      <td><button class="danger" data-task-del="${esc(t.id)}">Delete</button></td></tr>`).join('') +
    '</tbody></table></div>';
}
function renderScheduledTasks(onlyActive) {
  const viewId = onlyActive ? 'activescheduled' : 'scheduledtasks';
  const mount = $('#tab-' + viewId);
  mount.innerHTML = viewHead(onlyActive ? 'Show Active Scheduled Tasks' : 'Show Scheduled Tasks',
    'Tasks Store Manager runs on this computer: backup tasks run a real store backup, URL import tasks download and import, pull tasks pull fresh data. File-source imports cannot run unattended (the file must be picked) — those are reminders only. Runs while the app is open, or headlessly via Windows Task Scheduler / cron with --run-scheduled (Addons → Open Windows Scheduler).') +
    scheduledTasksHtml(onlyActive) + `
    <div class="addform"><strong>Add task:</strong>
      <label>Name<input id="stName" placeholder="Nightly product import"></label>
      <label>Type<select id="stType"><option value="import">Product import (URL runs; file = reminder)</option>
        <option value="backup">Database backup (runs Backup Now)</option><option value="pull">Pull store data</option>
        <option value="script">Automated script (Addons → Automated Scripts)</option></select></label>
      <label>Script name<input id="stScript" placeholder="for script tasks"></label>
      <label>Frequency<select id="stFreq"><option value="hourly">Hourly</option>
        <option value="daily" selected>Daily</option><option value="weekly">Weekly</option></select></label>
      <label>Time<input id="stTime" type="time" value="02:00"></label>
      <button id="stAdd" class="primary">＋ Add scheduled task</button></div>`;
  mount.querySelectorAll('[data-task-on]').forEach(cb => cb.onchange = () => {
    const tasks = getScheduledTasks();
    const t = tasks.find(x => String(x.id) === cb.dataset.taskOn);
    if (t) { t.enabled = cb.checked; setScheduledTasks(tasks); renderScheduledTasks(onlyActive); }
  });
  mount.querySelectorAll('[data-task-del]').forEach(b => b.onclick = () => {
    if (!confirm('Delete this scheduled task?')) return;
    setScheduledTasks(getScheduledTasks().filter(t => String(t.id) !== b.dataset.taskDel));
    renderScheduledTasks(onlyActive);
  });
  mount.querySelector('#stAdd').onclick = () => {
    const name = mount.querySelector('#stName').value.trim();
    if (!name) return status('Give the scheduled task a name first.');
    const tasks = getScheduledTasks();
    tasks.push({ id: Date.now(), name, type: mount.querySelector('#stType').value,
      scriptName: mount.querySelector('#stScript') ? mount.querySelector('#stScript').value.trim() : '',
      frequency: mount.querySelector('#stFreq').value, time: mount.querySelector('#stTime').value,
      enabled: true });
    setScheduledTasks(tasks);
    renderScheduledTasks(onlyActive);
    status(`Scheduled task “${name}” added.`);
  };
}
function renderWindowsScheduler() {
  const mount = $('#tab-windowsscheduler');
  const platform = (window.zenx && window.zenx.platform) || '';
  const isWin = platform === 'win32';
  mount.innerHTML = viewHead('Open Windows Scheduler',
    isWin ? 'Opens Windows Task Scheduler so you can schedule Store Manager or backup scripts with Windows itself.'
          : 'Windows Task Scheduler is only on Windows. On Linux/macOS use cron instead — a starter line is below.') +
    (isWin ? `<p><button id="wsOpen" class="primary">Open Windows Task Scheduler</button></p>
      <div class="addform"><strong>Run scheduled tasks automatically:</strong>
        <label>Daily at<input id="wsTime" type="time" value="02:00"></label>
        <button id="wsCreate" class="primary">Create Windows task</button></div>
      <p class="hint">Creates a Windows task that opens Store Manager headlessly
      (<code>--run-scheduled</code>), runs due scheduled tasks, logs to
      <code>scheduled.log</code> in the app data folder, then closes. Equivalent command:
      <code>schtasks /Create /TN "zenX Store Manager Scheduled Tasks" /TR "\"path\\zenX Store Manager.exe\" --run-scheduled" /SC DAILY /ST 02:00 /F</code></p>`
      : `<p class="hint">You are running on <b>${esc(platform || 'this system')}</b>. Add a cron job with
         <code>crontab -e</code>, for example a nightly backup reminder at 2:00 AM:</p>
         <pre class="code-preview">0 2 * * *  # zenX Store Manager: open the app / run your backup script here</pre>
         <p class="hint">Store-side automated backups (Tools → Automated Backup) run on the server and do not need this computer on.</p>`) +
    '<h3>Your Store Manager scheduled tasks</h3>' + scheduledTasksHtml(false);
  const create = mount.querySelector('#wsCreate');
  if (create) create.onclick = async () => {
    const time = mount.querySelector('#wsTime').value || '02:00';
    if (!confirm(`Create a Windows task that runs Store Manager scheduled tasks daily at ${time}?`)) return;
    try {
      const r = await window.zenx.createWindowsTask(time);
      status('Windows task created for ' + time + ' daily. ' + r);
    } catch (e) { status('Could not create Windows task: ' + e.message); }
  };
  const b = mount.querySelector('#wsOpen');
  if (b) b.onclick = async () => {
    try { await window.zenx.openScheduler(); status('Windows Task Scheduler opened.'); }
    catch (e) { status('Could not open Task Scheduler: ' + e.message); }
  };
}
function renderAutoImport() {
  const mount = $('#tab-autoimport');
  const cfg = lsGet('zenx-autoimport-v1', { source: 'file', url: '', format: 'csv', frequency: 'daily', time: '02:00', enabled: false });
  mount.innerHTML = viewHead('Automated Product Import',
    'Import a supplier product file on a schedule. Imported changes stay local until you Post Changes to Web, unless you run it and push.') + `
  <div class="addform">
    <label>Source<select id="aiSource"><option value="file" ${cfg.source === 'file' ? 'selected' : ''}>File on this computer</option>
      <option value="url" ${cfg.source === 'url' ? 'selected' : ''}>URL (https)</option></select></label>
    <label>URL<input id="aiUrl" value="${esc(cfg.url)}" placeholder="https://supplier.example/products.csv" style="width:320px"></label>
    <label>Format<select id="aiFormat">${['csv', 'xml', 'xlsx'].map(f =>
      `<option value="${f}" ${cfg.format === f ? 'selected' : ''}>${f.toUpperCase()}</option>`).join('')}</select></label>
    <label>Frequency<select id="aiFreq">${['hourly', 'daily', 'weekly'].map(f =>
      `<option value="${f}" ${cfg.frequency === f ? 'selected' : ''}>${f}</option>`).join('')}</select></label>
    <label>Time<input id="aiTime" type="time" value="${esc(cfg.time)}"></label>
    <label><input type="checkbox" id="aiEnabled" ${cfg.enabled ? 'checked' : ''}> Enabled</label>
    <button id="aiSave" class="primary">Save automated import</button>
    <button id="aiRun">Run now…</button>
  </div>
  <p class="hint">Mapping: the file uses the same columns as product Import (id, model, name, price, quantity,
  weight, status, free_shipping, call_for_price, image, categories as IDs/names/paths separated by |), matched by id first, then model.
  Status: <b>${cfg.enabled ? 'enabled' : 'not enabled'}</b> — scheduled runs happen while Store Manager is open
  (see Addons → Show Scheduled Tasks). “Run now” imports immediately through the normal import pipeline.</p>
  <div id="aiStatus"></div>`;
  const read = () => ({ source: mount.querySelector('#aiSource').value,
    url: mount.querySelector('#aiUrl').value.trim(), format: mount.querySelector('#aiFormat').value,
    frequency: mount.querySelector('#aiFreq').value, time: mount.querySelector('#aiTime').value,
    enabled: mount.querySelector('#aiEnabled').checked });
  mount.querySelector('#aiSave').onclick = () => {
    const next = read();
    lsSet('zenx-autoimport-v1', next);
    if (next.enabled) {
      const tasks = getScheduledTasks().filter(t => t.type !== 'import' || t.name !== 'Automated Product Import');
      tasks.push({ id: 'autoimport', name: 'Automated Product Import', type: 'import',
        frequency: next.frequency, time: next.time, enabled: true });
      setScheduledTasks(tasks);
    }
    renderAutoImport();
    status(next.enabled && next.source === 'file'
      ? 'Automated import saved, but a FILE source cannot run unattended — scheduled runs will only remind you. Switch Source to URL (https) for hands-free imports.'
      : `Automated product import ${next.enabled ? 'enabled' : 'saved (disabled)'}.`);
  };
  mount.querySelector('#aiRun').onclick = async () => {
    const next = read();
    lsSet('zenx-autoimport-v1', next);
    try {
      if (next.source === 'url') {
        if (!/^https:\/\//i.test(next.url)) return status('Enter an https URL for the import file, or switch Source to File.');
        if (!confirm(`Download and import products from ${next.url} now? Changes stay local until you push.`)) return;
        const text = await window.zenx.fetchText(next.url);
        const rows = next.format === 'xml' ? ZenxFormats.parseXml(text) : ZenxCsv.parseCsv(text);
        applyProductImportRows(rows, next.url);
      } else {
        await importProducts();
      }
      mount.querySelector('#aiStatus').innerHTML =
        `<div class="notice">Import run finished ${new Date().toLocaleTimeString()} — review highlighted products in Categories &amp; Products, then Push products.</div>`;
    } catch (e) { status('Automated import failed: ' + e.message); }
  };
}
function applyProductImportRows(rows, sourceName) {
  const cap = capFor('importRows');
  let matched = 0, changed = 0;
  const unresolvedCats = new Set();
  for (const r of rows.slice(0, cap)) {
    const p = state.products.find(x => (r.id && String(x.id) === String(r.id)) || (r.model && x.model === r.model));
    if (!p) continue;
    matched++;
    let dirty = false;
    for (const k of ['model', 'name', 'image'])
      if (r[k] !== undefined && r[k] !== '' && String(p[k] ?? '') !== String(r[k])) { p[k] = r[k]; dirty = true; }
    if (r.categories !== undefined && String(r.categories).trim() !== '') {
      const resolved = resolveCategoryImport(r.categories, state.categories);
      resolved.unresolved.forEach(c => unresolvedCats.add(c));
      const joined = resolved.ids.join('|');
      if (joined && String(p.categories ?? '') !== joined) { p.categories = joined; dirty = true; }
    }
    for (const k of ['price', 'weight', 'quantity']) {
      if (r[k] === undefined || r[k] === '') continue;
      const v = parseImportNumber(r[k]);
      if (!isNaN(v) && +p[k] !== v) { p[k] = v; dirty = true; }
    }
    for (const k of ['status', 'free_shipping', 'call_for_price'])
      if (r[k] !== undefined && r[k] !== '' && +p[k] !== parseInt(r[k], 10)) { p[k] = parseInt(r[k], 10); dirty = true; }
    if (dirty) { changed++; state.changed.set(String(p.id), p); }
  }
  renderProducts(); saveCache();
  status(`Import ${sourceName}: ${rows.length} rows, ${matched} matched, ${changed} changed locally. Review, then Push products.`
    + (unresolvedCats.size
      ? ` ⚠ Category name(s) not found and NOT applied: ${[...unresolvedCats].slice(0, 8).join(', ')}${unresolvedCats.size > 8 ? '…' : ''} — check the spelling against the category tree.`
      : ''));
  return { matched, changed, unresolvedCategories: [...unresolvedCats] };
}
const INTEGRATIONS = {
  ebay: { title: 'eBay Integration', fields: [['username', 'eBay username'], ['appId', 'App ID (Client ID)'],
    ['certId', 'Cert ID (Client Secret)', 'password'], ['environment', 'Environment (production/sandbox)']],
    note: 'Export File Exchange listings now; account settings are for future API sync. Nothing is listed on eBay until you upload the CSV.' },
  quickbooks: { title: 'QuickBooks Integration', fields: [['companyId', 'QuickBooks company / realm ID'],
    ['clientId', 'Client ID'], ['clientSecret', 'Client Secret', 'password'], ['environment', 'Environment (production/sandbox)']],
    note: 'Export IIF/CSV now; connection settings are for future Intuit API sync. Nothing is posted to QuickBooks until you import the file.' }
};

// Zen Books vs QuickBooks: if Zen Books is installed on the connected
// store, QuickBooks is hidden (Books is the accounting). If Zen Books is
// absent, QuickBooks shows and Books hides. Demo shows both, labeled.
function zenBooksInstalled() {
  if (state.demo) return null; // demo: show both
  const f = state.pluginFeatures;
  if (f && f.zen_books != null) return !!f.zen_books;
  if (state.books) return true;
  return null; // not connected / unknown: show both until detected
}
function viewVisible(id) {
  const zb = zenBooksInstalled();
  if (zb === true && id === 'quickbooks') return false;
  if (zb === false && id === 'books') return false;
  return true;
}

// ---------- eBay listing export (File Exchange-style CSV) ----------
function ebayRows(products, opts) {
  const o = opts || {};
  return (products || [])
    .filter(p => !o.activeOnly || +p.status === 1)
    .filter(p => !o.inStockOnly || +p.quantity > 0)
    .filter(p => !o.search || (String(p.name) + ' ' + String(p.model)).toLowerCase().includes(String(o.search).toLowerCase()))
    .map(p => ({
      '*Action(SiteID=US|Country=US|Currency=USD|Version=1193)': 'Add',
      '*Category': o.categoryId || '',
      '*Title': String(p.name || '').slice(0, 80),
      'SKU': p.model || '',
      '*StartPrice': (+p.price || 0).toFixed(2),
      '*Quantity': Math.max(0, parseInt(p.quantity, 10) || 0),
      '*Description': String(p.description || p.name || '').replace(/\s+/g, ' ').trim(),
      'PicURL': o.imageUrl ? o.imageUrl(p) : '',
      '*ConditionID': o.conditionId || '1000',
      '*Format': 'FixedPrice',
      '*Duration': 'GTC',
      'StoreCategory': o.storeCategory || '',
      'Brand': p.manufacturer || ''
    }));
}
async function renderEbay() {
  const mount = $('#tab-ebay');
  const saved = await loadIntegration('ebay');
  mount.innerHTML = viewHead('eBay Integration',
    'Export listings for eBay File Exchange from your pulled products. Full API sync comes later — nothing is listed on eBay from here yet; you upload the CSV in eBay Seller Hub → File Exchange.') +
    integrationStatusHtml('ebay', saved) +
    `<div class="addform">
      <label>Search filter<input id="ebSearch" placeholder="name or model contains…"></label>
      <label>eBay category ID (all rows)<input id="ebCat" placeholder="e.g. 159912 — set per category in File Exchange if blank"></label>
      <label>Condition ID<input id="ebCond" value="1000"></label>
      <label><input id="ebActive" type="checkbox" checked> Active products only</label>
      <label><input id="ebStock" type="checkbox"> In stock only (quantity &gt; 0)</label>
      <button id="ebPreview" class="primary">Preview listings</button>
      <button id="ebExport">⬇ Export eBay CSV</button>
    </div><div id="ebBody"><p class="muted">Press Preview listings.</p></div>` +
    integrationSettingsHtml('ebay', saved);
  wireIntegration(mount, 'ebay', saved, renderEbay);
  const rowsNow = () => ebayRows(state.products, {
    activeOnly: mount.querySelector('#ebActive').checked,
    inStockOnly: mount.querySelector('#ebStock').checked,
    search: mount.querySelector('#ebSearch').value.trim(),
    categoryId: mount.querySelector('#ebCat').value.trim(),
    conditionId: mount.querySelector('#ebCond').value.trim() || '1000',
    imageUrl: p => thumbUrl(p.image)
  });
  mount.querySelector('#ebPreview').onclick = () => {
    const rows = rowsNow();
    mount.querySelector('#ebBody').innerHTML =
      `<p><b>${rows.length.toLocaleString()}</b> listing(s) ready. First ${Math.min(25, rows.length)}:</p>` +
      simpleTable(rows.slice(0, 25).map(r => ({ title: r['*Title'], sku: r.SKU,
        price: r['*StartPrice'], qty: r['*Quantity'], category: r['*Category'] || '(set in eBay)' })),
        ['title', 'sku', 'price', 'qty', 'category']);
  };
  mount.querySelector('#ebExport').onclick = async () => {
    const rows = rowsNow();
    if (!rows.length) return status('Nothing to export — pull products or loosen the filter.');
    const path = await window.zenx.saveFile({ defaultName: 'ebay-listings.csv',
      content: ZenxCsv.toCsv(rows, Object.keys(rows[0])) });
    if (path) status(`Exported ${rows.length.toLocaleString()} eBay listing(s) to ${path}. Upload in eBay Seller Hub → File Exchange.`);
  };
}

// ---------- QuickBooks export (IIF Desktop / CSV Online) ----------
const QB_MAP_DEFAULTS = { salesAccount: 'Sales', arAccount: 'Accounts Receivable',
  depositAccount: 'Checking', incomeAccount: 'Sales', cogsAccount: 'Cost of Goods Sold',
  assetAccount: 'Inventory Asset' };
function qbDate(v) {
  const d = String(v || '').slice(0, 10).split('-');
  return d.length === 3 ? `${d[1]}/${d[2]}/${d[0]}` : '';
}
function qbName(c) {
  return (c.name || ((c.firstname || '') + ' ' + (c.lastname || ''))).trim() || ('Customer ' + c.id);
}
function qbIif(data, map) {
  const m = { ...QB_MAP_DEFAULTS, ...(map || {}) };
  const clean = v => String(v == null ? '' : v).replace(/[\t\r\n]+/g, ' ').trim();
  const lines = [];
  lines.push('!CUST\tNAME\tEMAIL\tPHONE\tBADDR1\tBADDR2\tBADDR3');
  for (const c of data.customers || [])
    lines.push(['CUST', clean(qbName(c)), clean(c.email), clean(c.telephone), '', '', ''].join('\t'));
  lines.push('!INVITEM\tNAME\tDESC\tPRICE\tACCNT\tCOGSACCNT\tASSETACCNT\tQNTY');
  for (const p of data.products || []) {
    if (!p.model && !p.name) continue;
    lines.push(['INVITEM', clean(p.model || p.name), clean(p.name),
      (+p.price || 0).toFixed(2), m.incomeAccount, m.cogsAccount, m.assetAccount,
      parseInt(p.quantity, 10) || 0].join('\t'));
  }
  lines.push('!TRNS\tTRNSTYPE\tDATE\tACCNT\tNAME\tAMOUNT\tDOCNUM\tMEMO');
  lines.push('!SPL\tTRNSTYPE\tDATE\tACCNT\tNAME\tAMOUNT\tMEMO');
  lines.push('!ENDTRNS');
  for (const o of data.orders || []) {
    if (/quote/i.test(o.payment_method || '') || /quote/i.test(o.status || '')) continue;
    const total = +o.total || 0;
    lines.push(['TRNS', 'INVOICE', qbDate(o.date), m.arAccount, clean(o.customer || ''),
      total.toFixed(2), o.id, 'Zen Cart order ' + o.id].join('\t'));
    lines.push(['SPL', 'INVOICE', qbDate(o.date), m.salesAccount, clean(o.customer || ''),
      (-total).toFixed(2), 'Zen Cart order ' + o.id].join('\t'));
    lines.push('ENDTRNS');
    if (o.payment_method) {
      lines.push(['TRNS', 'PAYMENT', qbDate(o.date), m.depositAccount, clean(o.customer || ''),
        total.toFixed(2), o.id, 'Payment ' + clean(o.payment_method) + ' order ' + o.id].join('\t'));
      lines.push(['SPL', 'PAYMENT', qbDate(o.date), m.arAccount, clean(o.customer || ''),
        (-total).toFixed(2), ''].join('\t'));
      lines.push('ENDTRNS');
    }
  }
  return lines.join('\r\n') + '\r\n';
}
function qbCsvRows(entity, data) {
  if (entity === 'customers') return (data.customers || []).map(c => ({
    'Customer': qbName(c), 'Email': c.email || '', 'Phone': c.telephone || '' }));
  if (entity === 'items') return (data.products || []).map(p => ({
    'Product/Service Name': p.model || p.name, 'Description': p.name || '',
    'Sales Price/Rate': (+p.price || 0).toFixed(2), 'Quantity on Hand': parseInt(p.quantity, 10) || 0 }));
  if (entity === 'payments') return (data.orders || [])
    .filter(o => o.payment_method && !/quote/i.test(o.payment_method))
    .map(o => ({ 'Customer': o.customer || '', 'Payment Date': String(o.date || '').slice(0, 10),
      'Amount': (+o.total || 0).toFixed(2), 'Payment Method': o.payment_method,
      'Reference No.': o.id, 'Memo': 'Zen Cart order ' + o.id }));
  return (data.orders || []).filter(o => !/quote/i.test(o.payment_method || ''))
    .map(o => ({ 'Customer': o.customer || '', 'Invoice No.': o.id,
      'Invoice Date': String(o.date || '').slice(0, 10), 'Amount': (+o.total || 0).toFixed(2),
      'Status': o.status || '', 'Memo': 'Zen Cart order ' + o.id }));
}
async function renderQuickbooks() {
  const mount = $('#tab-quickbooks');
  const saved = await loadIntegration('quickbooks');
  const map = { ...QB_MAP_DEFAULTS, ...lsGet('zenx-qb-mapping', {}) };
  const counts = { customers: state.customers.length, products: state.products.length,
    orders: state.orders.length };
  mount.innerHTML = viewHead('QuickBooks Integration',
    'For shops that use QuickBooks instead of Zen Books: export customers, items, invoices and payments from your pulled store data, then import into QuickBooks. Direct API sync needs your Intuit connection — export works now, no credentials needed.') +
    (state.demo ? '<div class="notice">Demo mode shows both zenX Books and QuickBooks. On a real store, QuickBooks hides automatically when Zen Books is installed.</div>' : '') +
    integrationStatusHtml('quickbooks', saved) +
    `<h2 class="section">Export</h2>
    <p class="muted">Pulled data: ${counts.customers.toLocaleString()} customers · ${counts.products.toLocaleString()} products/items · ${counts.orders.toLocaleString()} orders.
    Quote-only orders are skipped. Invoice lines export as one sales line per order (order totals).</p>
    <div class="addform">
      <label>Format<select id="qbFormat">
        <option value="iif">IIF — QuickBooks Desktop (customers + items + invoices + payments, one file)</option>
        <option value="customers">CSV — Customers (QuickBooks Online)</option>
        <option value="items">CSV — Products/Items (QuickBooks Online)</option>
        <option value="invoices">CSV — Invoices (QuickBooks Online)</option>
        <option value="payments">CSV — Payments (QuickBooks Online)</option>
      </select></label>
      ${Object.keys(QB_MAP_DEFAULTS).map(k =>
        `<label>${k.replace(/([A-Z])/g, ' $1').replace(/^./, c => c.toUpperCase())} account<input id="qbMap-${k}" value="${esc(map[k])}"></label>`).join('')}
      <button id="qbPreview" class="primary">Preview export</button>
      <button id="qbExport">⬇ Export for QuickBooks</button>
    </div><div id="qbBody"><p class="muted">Press Preview export.</p></div>` +
    integrationSettingsHtml('quickbooks', saved) +
    `<div class="notice"><b>zenX Books is built in</b> — if your store has Zen Books installed,
    this QuickBooks view hides itself and Addons → zenX Books is your accounting.
    <button id="qbBooks">Open zenX Books</button></div>`;
  wireIntegration(mount, 'quickbooks', saved, renderQuickbooks);
  const booksBtn = mount.querySelector('#qbBooks');
  if (booksBtn) booksBtn.onclick = () => switchTab('books');
  const mapNow = () => {
    const m = {};
    for (const k of Object.keys(QB_MAP_DEFAULTS)) m[k] = mount.querySelector('#qbMap-' + k).value.trim() || QB_MAP_DEFAULTS[k];
    lsSet('zenx-qb-mapping', m);
    return m;
  };
  const dataNow = () => ({ customers: state.customers, products: state.products, orders: state.orders });
  mount.querySelector('#qbPreview').onclick = () => {
    const fmt = mount.querySelector('#qbFormat').value;
    const body = mount.querySelector('#qbBody');
    if (fmt === 'iif') {
      const text = qbIif(dataNow(), mapNow());
      body.innerHTML = `<p><b>IIF preview</b> — ${text.split('\r\n').length.toLocaleString()} lines. First lines:</p>
        <pre class="code-preview">${esc(text.split('\r\n').slice(0, 18).join('\n'))}</pre>`;
    } else {
      const rows = qbCsvRows(fmt, dataNow());
      body.innerHTML = `<p><b>${rows.length.toLocaleString()}</b> ${fmt} row(s). First ${Math.min(25, rows.length)}:</p>` +
        (rows.length ? simpleTable(rows.slice(0, 25)) : '<p class="muted">Nothing pulled yet — Connect / Pull or load Demo.</p>');
    }
  };
  mount.querySelector('#qbExport').onclick = async () => {
    const fmt = mount.querySelector('#qbFormat').value;
    let opts;
    if (fmt === 'iif') opts = { defaultName: 'quickbooks-export.iif', content: qbIif(dataNow(), mapNow()) };
    else {
      const rows = qbCsvRows(fmt, dataNow());
      if (!rows.length) return status('Nothing to export — pull store data first.');
      opts = { defaultName: 'quickbooks-' + fmt + '.csv', content: ZenxCsv.toCsv(rows, Object.keys(rows[0])) };
    }
    const path = await window.zenx.saveFile(opts);
    if (path) status(`Exported for QuickBooks to ${path}. Import it in QuickBooks (Desktop: File → Utilities → Import → IIF; Online: Settings → Import data).`);
  };
}
async function loadIntegration(key) {
  try { return (await window.zenx.secretsGet('integration-' + key)) || {}; } catch { return {}; }
}
function integrationStatusHtml(key, saved) {
  const def = INTEGRATIONS[key];
  const hasCreds = def.fields.some(([f]) => saved[f]);
  return `<div class="notice"><b>Status: ${hasCreds
    ? 'Credentials saved on this computer — not connected yet (API sync pending verification)'
    : 'Not connected — export works without credentials; add credentials for future API sync'}</b></div>`;
}
function integrationSettingsHtml(key, saved) {
  const def = INTEGRATIONS[key];
  return `<h2 class="section">Connection settings</h2><div class="addform">${def.fields.map(([f, label, type]) =>
    `<label>${esc(label)}<input id="int-${f}" type="${type || 'text'}" value="${type === 'password' ? '' : esc(saved[f] || '')}"
      placeholder="${type === 'password' && saved[f] ? '•••••••• (saved — type to replace)' : ''}" autocomplete="off"></label>`).join('')}
    <button id="intSave" class="primary">Save connection settings</button>
    <button id="intClear" class="danger">Disconnect / clear</button></div>
  <p class="hint">Credentials are stored encrypted on this computer (operating-system keychain) when available,
  never sent anywhere except the service itself, and never shown again after saving.</p>`;
}
function wireIntegration(mount, key, saved, rerender) {
  const def = INTEGRATIONS[key];
  const save = mount.querySelector('#intSave');
  if (save) save.onclick = async () => {
    const next = { ...saved };
    for (const [f, , type] of def.fields) {
      const v = mount.querySelector('#int-' + f).value.trim();
      if (v || type !== 'password') next[f] = v;
    }
    try {
      const r = await window.zenx.secretsSet('integration-' + key, next);
      status(r && r.encrypted === false
        ? 'Saved for this session only — encrypted storage is not available on this computer, so credentials were not written to disk.'
        : `${def.title} settings saved encrypted on this computer. Status: not connected yet — API sync is still pending.`);
      rerender();
    } catch (e) { status('Save failed: ' + e.message); }
  };
  const clear = mount.querySelector('#intClear');
  if (clear) clear.onclick = async () => {
    if (!confirm(`Disconnect ${def.title} and clear its saved credentials on this computer?`)) return;
    try { await window.zenx.secretsSet('integration-' + key, {}); rerender(); status(`${def.title} disconnected.`); }
    catch (e) { status('Failed: ' + e.message); }
  };
}

async function renderIntegration(key) {
  const mount = $('#tab-' + key);
  const def = INTEGRATIONS[key];
  let saved = {};
  try { saved = (await window.zenx.secretsGet('integration-' + key)) || {}; } catch {}
  const hasCreds = def.fields.some(([f]) => saved[f]);
  mount.innerHTML = viewHead(def.title, def.note) + `
  <div class="notice"><b>Status: ${hasCreds ? 'Credentials saved on this computer — not connected yet (verification pending)' : 'Not connected — enter credentials to connect'}</b></div>
  <div class="addform">${def.fields.map(([f, label, type]) =>
    `<label>${esc(label)}<input id="int-${f}" type="${type || 'text'}" value="${type === 'password' ? '' : esc(saved[f] || '')}"
      placeholder="${type === 'password' && saved[f] ? '•••••••• (saved — type to replace)' : ''}" autocomplete="off"></label>`).join('')}
    <button id="intSave" class="primary">Save connection settings</button>
    <button id="intClear" class="danger">Disconnect / clear</button></div>
  <p class="hint">Credentials are stored encrypted on this computer (operating-system keychain) when available,
  never sent anywhere except the service itself, and never shown again after saving.</p>
  ${key === 'quickbooks' ? `<div class="notice"><b>zenX Books is built in</b> — accounts, bills, register and payroll
    already live in Store Manager (Addons → zenX Books), synced with your store orders.
    <button id="qbBooks">Open zenX Books</button></div>` : ''}`;
  const booksBtn = mount.querySelector('#qbBooks');
  if (booksBtn) booksBtn.onclick = () => switchTab('books');
  mount.querySelector('#intSave').onclick = async () => {
    const next = { ...saved };
    for (const [f, , type] of def.fields) {
      const v = mount.querySelector('#int-' + f).value.trim();
      if (v || type !== 'password') next[f] = v;
    }
    try {
      const r = await window.zenx.secretsSet('integration-' + key, next);
      status(r && r.encrypted === false
        ? 'Saved for this session only — encrypted storage is not available on this computer, so credentials were not written to disk.'
        : `${def.title} settings saved encrypted on this computer. Status: not connected yet — verification with the service is still pending.`);
      renderIntegration(key);
    } catch (e) { status('Save failed: ' + e.message); }
  };
  mount.querySelector('#intClear').onclick = async () => {
    if (!confirm(`Disconnect ${def.title} and clear its saved credentials on this computer?`)) return;
    try { await window.zenx.secretsSet('integration-' + key, {}); renderIntegration(key); status(`${def.title} disconnected.`); }
    catch (e) { status('Failed: ' + e.message); }
  };
}
// ---------- Settings ----------
function renderLocations() {
  const mount = $('#tab-locations');
  mount.innerHTML = viewHead('Locations & Taxes', 'Geo zones, tax rates, tax classes, countries and shipping zones.') +
    '<h2 class="section">Geo zones</h2><div id="locGeo"></div>' +
    '<h2 class="section">Tax rates</h2><div id="locTaxRates"></div>' +
    '<h2 class="section">Tax classes</h2>' + simpleTable(state.meta.tax_classes) +
    '<h2 class="section">Countries</h2>' + simpleTable(state.meta.countries) +
    '<h2 class="section">Zones</h2>' + simpleTable(state.zones, ['id', 'name', 'description']) +
    (state.zoneDetail.length ? '<h2 class="section">Zone detail</h2>' + simpleTable(state.zoneDetail) : '');
  const geo = mount.querySelector('#locGeo');
  geo.innerHTML = metaGridHtml('geo_zones', state.meta.geo_zones, { addLabel: 'Add geo zone' });
  wireMetaGrid(geo, 'geo_zones', () => state.meta.geo_zones, {
    rerender: renderLocations,
    newItem: () => { const name = prompt('New geo zone name:'); return name ? { name, description: '' } : null; }
  });
  const tr = mount.querySelector('#locTaxRates');
  tr.innerHTML = metaGridHtml('tax_rates', state.meta.tax_rates, { addLabel: 'Add tax rate' });
  wireMetaGrid(tr, 'tax_rates', () => state.meta.tax_rates, {
    rerender: renderLocations,
    newItem: () => {
      const desc = prompt('Tax rate description (e.g. FL TAX 7.0%):'); if (!desc) return null;
      const rate = prompt('Tax rate %:', '7'); if (rate === null) return null;
      return { zone_id: (state.meta.geo_zones[0] || {}).id || 1,
        tax_class_id: (state.meta.tax_classes[0] || {}).id || 1,
        tax_priority: 1, tax_rate: +rate || 0, tax_description: desc };
    }
  });
}
function renderCurrencies() {
  const mount = $('#tab-currencies');
  mount.innerHTML = viewHead('Currencies', 'Store currencies and exchange values. The default currency is set in Store Configuration Advanced (DEFAULT_CURRENCY).') +
    '<div id="currencyGrid"></div>';
  const host = mount.querySelector('#currencyGrid');
  host.innerHTML = metaGridHtml('currencies', state.meta.currencies, { addLabel: 'Add currency' });
  wireMetaGrid(host, 'currencies', () => state.meta.currencies, {
    rerender: renderCurrencies,
    newItem: () => {
      const code = prompt('Currency code (e.g. GBP):'); if (!code) return null;
      const title = prompt('Currency title:', code) || code;
      return { title, code: code.toUpperCase(), symbol_left: '', symbol_right: '',
        decimal_point: '.', thousands_point: ',', decimal_places: 2, value: 1 };
    }
  });
}
function renderTheme() {
  const mount = $('#tab-theme');
  const cur = prefs().theme;
  const themes = THEMES;
  mount.innerHTML = viewHead('Theme', 'Pick how Store Manager looks on this computer. Saved automatically.') +
    '<div class="fav-grid">' + themes.map(([id, label, desc]) =>
      `<div class="fav-card theme-${id}"><button class="fav-open" data-theme-pick="${id}">
        <span class="ric">🎨</span><span>${label}${cur === id ? ' ✔' : ''}</span><small>${desc}</small>
       </button></div>`).join('') + '</div>';
  mount.querySelectorAll('[data-theme-pick]').forEach(b => b.onclick = () => setTheme(b.dataset.themePick));
}
async function loadProfiles() {
  try {
    const r = await window.zenx.profilesLoad();
    if (r && Array.isArray(r.profiles)) return r;
  } catch {}
  return { profiles: lsGet('zenx-profiles-fallback-v1', []), encrypted: false };
}
async function saveProfiles(profiles) {
  const r = await window.zenx.profilesSave(profiles);
  if (r && r.encrypted === false) {
    lsSet('zenx-profiles-fallback-v1', profiles);
    return { encrypted: false };
  }
  lsSet('zenx-profiles-fallback-v1', []);
  return { encrypted: true };
}
async function renderQuickSwitch() {
  const mount = $('#tab-quickswitch');
  mount.innerHTML = viewHead('Quick Connection Switch',
    'Save store connections (name + URL + token) and switch between them. Tokens are stored encrypted on this computer when the operating system keychain is available.' +
    (unlocked() ? '' : ' Free edition keeps 1 store profile — Pro keeps as many as you need.')) +
    '<div id="qsBody"><p class="muted">Loading profiles…</p></div>';
  const { profiles, encrypted } = await loadProfiles();
  const body = mount.querySelector('#qsBody');
  body.innerHTML = (encrypted === false && profiles.length
      ? '<div class="notice">Encrypted storage is not available on this computer, so profile tokens are kept in app local storage. Treat this computer as trusted.</div>' : '') +
    (profiles.length ? '<div class="gridwrap"><table><thead><tr><th>Name</th><th>Store URL</th><th></th></tr></thead><tbody>' +
      profiles.map((p, i) => `<tr><td><b>${esc(p.name)}</b></td><td>${esc(p.storeUrl)}</td>
        <td><button class="primary" data-qs-switch="${i}">Switch &amp; Connect</button>
        <button class="danger" data-qs-del="${i}">Delete</button></td></tr>`).join('') +
      '</tbody></table></div>'
      : '<p class="muted">No saved profiles yet. Save the current connection below.</p>') + `
    <div class="addform"><strong>Save current connection:</strong>
      <label>Profile name<input id="qsName" placeholder="Main store"></label>
      <span class="hint">Uses the store URL and token at the top of the window.</span>
      <button id="qsSave" class="primary">Save profile</button></div>`;
  body.querySelector('#qsSave').onclick = async () => {
    const name = body.querySelector('#qsName').value.trim();
    const storeUrl = $('#storeUrl').value.trim(), token = $('#token').value.trim();
    if (!name) return status('Give the profile a name first.');
    if (!storeUrl || !token) return status('Enter the store URL and token at the top first, then save the profile.');
    const list = profiles.filter(p => p.name !== name);
    if (!unlocked() && list.length >= 1)
      return upgradeMsg('More than 1 store profile');
    list.push({ name, storeUrl, token, adminPath: savedAdminPath(storeUrl), allowInsecureCert: !!($('#allowInsecureCert') && $('#allowInsecureCert').checked) });
    const r = await saveProfiles(list);
    renderQuickSwitch();
    status(`Profile “${name}” saved${r.encrypted ? ' (token encrypted)' : ' (local storage — no keychain available)'}.`);
  };
  body.querySelectorAll('[data-qs-switch]').forEach(b => b.onclick = async () => {
    const p = profiles[+b.dataset.qsSwitch];
    if (!p) return;
    if (totalPending() && !confirm(`You have ${totalPending()} pending change(s) for the current store. Switching stores will discard them when the new store pulls. Continue?`)) return;
    $('#storeUrl').value = p.storeUrl;
    $('#token').value = p.token || '';
    if ($('#allowInsecureCert')) $('#allowInsecureCert').checked = !!p.allowInsecureCert;
    if (p.adminPath) rememberAdminPath(p.storeUrl, normalizeAdminPath(p.adminPath, p.storeUrl));
    status(`Switching to “${p.name}” (${p.storeUrl})…`);
    try { await pullAll(); } catch (e) { status('Connect failed: ' + e.message); }
  });
  body.querySelectorAll('[data-qs-del]').forEach(b => b.onclick = async () => {
    const p = profiles[+b.dataset.qsDel];
    if (!confirm(`Delete profile “${p.name}”? The store itself is not changed.`)) return;
    await saveProfiles(profiles.filter((_, i) => i !== +b.dataset.qsDel));
    renderQuickSwitch();
  });
}
function renderConnWizard() {
  const mount = $('#tab-connwizard');
  mount.innerHTML = viewHead('Connection Wizard', 'Connect Store Manager to your Zen Cart store in four steps.') + `
  <ol class="wizard">
    <li><b>Install the plugin.</b> In Zen Cart, install/enable the <b>zenX Store Manager</b> plugin
      (v3.2.0 for every view in this app). Older plugin versions still work for the core views —
      new views will tell you an update is needed.</li>
    <li><b>Store URL.</b> <input id="cwUrl" placeholder="https://yourstore.com" style="width:320px"
      value="${esc($('#storeUrl').value)}">
      <label title="Only for a home/test box with a self-signed or incomplete https certificate"><input type="checkbox" id="cwInsecure" ${$('#allowInsecureCert') && $('#allowInsecureCert').checked ? 'checked' : ''}> Local / self-signed certificate</label>
      <button id="cwTest">Test connection (ping)</button> <span class="muted" id="cwTestResult"></span></li>
    <li><b>Access token.</b> In Zen Cart admin go to <b>Tools → zenX Store Manager</b> and generate a token.
      Paste it here: <input id="cwToken" type="password" placeholder="Access token" style="width:320px" autocomplete="off">
      <br><span class="hint">Generating a new token invalidates the old one — update every computer that connects.</span></li>
    <li><b>Connect.</b> <button id="cwConnect" class="primary">Connect / Pull my store</button>
      <span class="hint">Your whole store pulls down for offline work. Nothing is changed on the store until you Push.</span></li>
  </ol>
  <p class="hint">Check the store URL before pushing — if you run a staging/test copy, make sure you are
  connected to the one you mean. The connected store name shows at the top-left and in the status bar.</p>`;
  mount.querySelector('#cwTest').onclick = async () => {
    const url = mount.querySelector('#cwUrl').value.trim();
    const out = mount.querySelector('#cwTestResult');
    if (!url) return status('Enter the store URL first.');
    out.textContent = 'Pinging…';
    try {
      const r = await window.zenx.api({ storeUrl: url, token: mount.querySelector('#cwToken').value.trim() || $('#token').value.trim(), allowInsecureCert: !!mount.querySelector('#cwInsecure').checked, action: 'ping' });
      out.textContent = `✔ Reached ${r.store || 'the store'}${r.features && r.features.store_manager_version ? ` (plugin v${r.features.store_manager_version})` : ''}.`;
    } catch (e) {
      out.textContent = '✘ ' + e.message + ' — check the URL, that the plugin is installed/enabled, and the token.';
    }
  };
  mount.querySelector('#cwConnect').onclick = async () => {
    $('#storeUrl').value = mount.querySelector('#cwUrl').value.trim();
    if ($('#allowInsecureCert')) $('#allowInsecureCert').checked = !!mount.querySelector('#cwInsecure').checked;
    const tok = mount.querySelector('#cwToken').value.trim();
    if (tok) $('#token').value = tok;
    try { await pullAll(); switchTab('categories'); }
    catch (e) { status('Connect failed: ' + e.message); }
  };
}
function renderPreferences() {
  const mount = $('#tab-preferences');
  const p = prefs();
  mount.innerHTML = viewHead('Preferences', 'Saved on this computer.') + `
  <div class="addform" style="align-items:start;flex-direction:column">
    <label>Theme <select id="pfTheme">${THEMES.map(([id, label]) =>
      `<option value="${id}" ${p.theme === id ? 'selected' : ''}>${label}</option>`).join('')}</select>
      <span class="hint">Also pickable anytime from the 🎨 picker at the top of the window or Settings → Theme. Applies right away.</span></label>
    <label>Product grid page size <input id="pfPageSize" type="number" min="50" max="5000" step="50" value="${esc(p.pageSize)}" style="width:110px"></label>
    <label><input type="checkbox" id="pfConfirm" ${p.confirmPush ? 'checked' : ''}> Ask for confirmation before pushing/posting changes</label>
    <label>Admin path (Links → Open Admin) <input id="pfAdminPath" value="${esc(savedAdminPath($('#storeUrl').value.trim()))}" placeholder="e.g. admin" style="width:220px">
      <span class="hint">The folder your Zen Cart admin lives in for the store at the top of the window — many stores rename it. You can paste the full admin URL. Blank = ask next time you Open Admin.</span></label>
    <label>Auto-resize uploads by default
      <span><input type="checkbox" id="pfResize" ${p.resizeEnabled ? 'checked' : ''}> enabled</span></label>
    <label><input type="checkbox" id="pfConvertWebp" ${p.convertWebpToJpg ? 'checked' : ''}> Convert WebP/AVIF uploads to JPG
      <span class="hint">Off by default — WebP pictures are kept as .webp and AVIF as .avif (resized in the same format when auto-resize applies; AVIF resizes on the server). Turn this on only if your store or theme cannot display WebP/AVIF; transparency is flattened on white.</span></label>
    <label>Products — max width <input id="pfResizeW" type="number" min="0" max="10000" step="50" value="${esc(p.resizeMaxW)}" style="width:90px">
      Max height <input id="pfResizeH" type="number" min="0" max="10000" step="50" value="${esc(p.resizeMaxH)}" style="width:90px">
      Quality <input id="pfResizeQ" type="number" min="10" max="100" value="${esc(p.resizeQuality)}" style="width:70px">
      Format <select id="pfResizeF">${['keep', 'jpeg', 'png', 'webp'].map(f =>
        `<option value="${f}" ${p.resizeFormat === f ? 'selected' : ''}>${f}</option>`).join('')}</select>
      <span class="hint">Product main + additional pictures. The store also caps uploads per type (Zen Cart admin → Tools → zenX Store Manager → Overview → Image uploads); the smaller of the two sizes wins, never upscaled.</span></label>
    <label>Categories — max width <input id="pfResizeCatW" type="number" min="0" max="10000" step="50" value="${esc(p.resizeCategoryMaxW)}" style="width:90px">
      Max height <input id="pfResizeCatH" type="number" min="0" max="10000" step="50" value="${esc(p.resizeCategoryMaxH)}" style="width:90px">
      Quality <input id="pfResizeCatQ" type="number" min="1" max="100" value="${esc(p.resizeCategoryQuality)}" style="width:70px">
      <span class="hint">0 = use the store's category setting. Use the arrows to step by 50px.</span></label>
    <label>Manufacturers — max width <input id="pfResizeManW" type="number" min="0" max="10000" step="50" value="${esc(p.resizeManufacturerMaxW)}" style="width:90px">
      Max height <input id="pfResizeManH" type="number" min="0" max="10000" step="50" value="${esc(p.resizeManufacturerMaxH)}" style="width:90px">
      Quality <input id="pfResizeManQ" type="number" min="1" max="100" value="${esc(p.resizeManufacturerQuality)}" style="width:70px">
      <span class="hint">0 = use the store's manufacturer setting (logo uploads in Zen Cart admin use it today; this app has no manufacturer image upload yet).</span></label>
    <label>Attributes — max width <input id="pfResizeAttrW" type="number" min="0" max="10000" step="50" value="${esc(p.resizeAttributeMaxW)}" style="width:90px">
      Max height <input id="pfResizeAttrH" type="number" min="0" max="10000" step="50" value="${esc(p.resizeAttributeMaxH)}" style="width:90px">
      Quality <input id="pfResizeAttrQ" type="number" min="1" max="100" value="${esc(p.resizeAttributeQuality)}" style="width:70px">
      <span class="hint">0 = use the store's attribute setting.</span></label>
    <label><input type="checkbox" id="pfNotifyDesktop" ${p.notifyDesktop !== false ? 'checked' : ''}> Desktop notifications (new orders, imports, scripts)
      <button type="button" id="pfNotifyPerm">Allow notifications</button></label>
    <label><input type="checkbox" id="pfNotifySound" ${p.notifySound !== false ? 'checked' : ''}> Notification sound</label>
    <label><input type="checkbox" id="pfNotifyOrders" ${p.notifyOrders !== false ? 'checked' : ''}> Alert on new orders while the app is open</label>
    <label>Gross-price tax % <input id="pfGrossTax" type="number" step="0.01" value="${esc(p.grossTaxPct || 7)}" style="width:80px">
      <span class="hint">Used for gross (tax-inclusive) prices in Price Manager / Mass Changer.</span></label>
    <button id="pfSave" class="primary">Save preferences</button>
  </div>`;
  mount.querySelector('#pfTheme').onchange = e => setTheme(e.target.value);
  const notifyPerm = mount.querySelector('#pfNotifyPerm');
  if (notifyPerm) notifyPerm.onclick = async () => {
    if (!window.Notification) return status('Desktop notifications are not available here.');
    const r = await Notification.requestPermission();
    status('Notification permission: ' + r);
    if (r === 'granted') new Notification('zenX Store Manager', { body: 'Notifications are on.' });
  };
  mount.querySelector('#pfSave').onclick = () => {
    savePrefs({
      theme: mount.querySelector('#pfTheme').value,
      pageSize: Math.max(50, parseInt(mount.querySelector('#pfPageSize').value, 10) || 500),
      confirmPush: mount.querySelector('#pfConfirm').checked,
      adminPath: normalizeAdminPath(mount.querySelector('#pfAdminPath').value, $('#storeUrl').value.trim()),
      resizeEnabled: mount.querySelector('#pfResize').checked,
      resizeMaxW: parseInt(mount.querySelector('#pfResizeW').value, 10) || 1200,
      resizeMaxH: parseInt(mount.querySelector('#pfResizeH').value, 10) || 1200,
      resizeQuality: parseInt(mount.querySelector('#pfResizeQ').value, 10) || 85,
      resizeFormat: mount.querySelector('#pfResizeF').value,
      convertWebpToJpg: mount.querySelector('#pfConvertWebp').checked,
      resizeCategoryMaxW: Math.max(0, parseInt(mount.querySelector('#pfResizeCatW').value, 10) || 0),
      resizeCategoryMaxH: Math.max(0, parseInt(mount.querySelector('#pfResizeCatH').value, 10) || 0),
      resizeCategoryQuality: Math.min(100, Math.max(1, parseInt(mount.querySelector('#pfResizeCatQ').value, 10) || 90)),
      resizeManufacturerMaxW: Math.max(0, parseInt(mount.querySelector('#pfResizeManW').value, 10) || 0),
      resizeManufacturerMaxH: Math.max(0, parseInt(mount.querySelector('#pfResizeManH').value, 10) || 0),
      resizeManufacturerQuality: Math.min(100, Math.max(1, parseInt(mount.querySelector('#pfResizeManQ').value, 10) || 90)),
      resizeAttributeMaxW: Math.max(0, parseInt(mount.querySelector('#pfResizeAttrW').value, 10) || 0),
      resizeAttributeMaxH: Math.max(0, parseInt(mount.querySelector('#pfResizeAttrH').value, 10) || 0),
      resizeAttributeQuality: Math.min(100, Math.max(1, parseInt(mount.querySelector('#pfResizeAttrQ').value, 10) || 90)),
      notifyDesktop: mount.querySelector('#pfNotifyDesktop').checked,
      notifySound: mount.querySelector('#pfNotifySound').checked,
      notifyOrders: mount.querySelector('#pfNotifyOrders').checked,
      grossTaxPct: parseFloat(mount.querySelector('#pfGrossTax').value) || 0
    });
    const storeUrl = $('#storeUrl').value.trim();
    if (storeUrl && prefs().adminPath) rememberAdminPath(storeUrl, prefs().adminPath);
    else if (storeUrl) {
      const byStore = { ...(prefs().adminPaths || {}) };
      delete byStore[adminPathKey(storeUrl)];
      savePrefs({ adminPaths: byStore });
    }
    if (typeof lastResizeOpts !== 'undefined')
      lastResizeOpts = { enabled: prefs().resizeEnabled, maxWidth: prefs().resizeMaxW,
        maxHeight: prefs().resizeMaxH, quality: prefs().resizeQuality, format: prefs().resizeFormat,
        convertWebpToJpg: prefs().convertWebpToJpg === true };
    applyTheme();
    applyFilter();
    status('Preferences saved.');
  };
}
function renderAppLanguage() {
  const mount = $('#tab-applanguage');
  const cur = prefs().appLanguage || 'en';
  mount.innerHTML = viewHead('Application Language', 'The language Store Manager itself uses on this computer.') + `
  <div class="addform"><label>Language <select id="alLang">
      <option value="en" ${cur === 'en' ? 'selected' : ''}>English</option>
      <option value="es" ${cur === 'es' ? 'selected' : ''}>Español</option>
      <option value="fr" ${cur === 'fr' ? 'selected' : ''}>Français</option>
      <option value="de" ${cur === 'de' ? 'selected' : ''}>Deutsch</option>
    </select></label>
    <button id="alSave" class="primary">Save language</button></div>
  <p class="hint">Ribbon and core view names translate right away (hover a ribbon button);
  the rest of the interface stays English for now — untranslated text is never hidden.
  This is separate from <b>Store Language</b> (Store tab), which manages the
  languages your shoppers see, and from multilingual product/category text
  (Categories &amp; Products → Category details / Product text).</p>`;
  mount.querySelector('#alSave').onclick = () => {
    savePrefs({ appLanguage: mount.querySelector('#alLang').value });
    if (window.ZenxCore) ZenxCore.init();
    buildRibbon();
    status('Application language saved — ribbon names updated.');
  };
}

// ---------- Settings: Users & Permissions ----------
let usersState = { users: [], profiles: [], loaded: false, profileId: null, pages: [], available: [] };
async function loadAdminUsers() {
  if (state.demo) {
    usersState.users = state.adminUsers || [];
    usersState.profiles = state.adminProfiles || [];
    usersState.loaded = true;
    return;
  }
  const [u, p] = await Promise.all([api32('admin_users'), api32('admin_profiles')]);
  usersState.users = u.items || [];
  usersState.profiles = p.items || [];
  usersState.loaded = true;
}
async function renderUsers() {
  const mount = $('#tab-users');
  mount.innerHTML = viewHead('Users & Permissions',
    'Zen Cart admin users, their profiles, and which admin pages each profile may open. Passwords are only ever set here — never shown, never stored on this computer.') +
    '<div id="usersBody"><p class="muted">Loading users…</p></div>';
  try { await loadAdminUsers(); }
  catch (e) {
    mount.querySelector('#usersBody').innerHTML = `<div class="notice">${esc(e.message)}</div>`;
    return;
  }
  const body = mount.querySelector('#usersBody');
  const profileOpts = sel => usersState.profiles.map(p =>
    `<option value="${esc(p.id)}" ${String(p.id) === String(sel) ? 'selected' : ''}>${esc(p.name)}</option>`).join('');
  body.innerHTML = `
  <h2 class="section">Admin users</h2>
  <div class="gridwrap"><table><thead><tr><th>ID</th><th>Name</th><th>Email</th><th>Profile</th><th>Last login</th><th></th></tr></thead>
  <tbody>${usersState.users.map(u => `<tr data-uid="${esc(u.id)}">
    <td>${esc(u.id)}</td>
    <td><input data-u="name" value="${esc(u.name)}"></td>
    <td><input data-u="email" value="${esc(u.email)}" style="min-width:200px"></td>
    <td><select data-u="profile_id">${profileOpts(u.profile_id)}</select></td>
    <td>${esc(u.last_login || 'never')}</td>
    <td><button data-u-save="${esc(u.id)}">Save</button>
        <button data-u-pass="${esc(u.id)}">Set password…</button>
        <button class="danger" data-u-del="${esc(u.id)}">Delete</button></td></tr>`).join('') ||
    '<tr><td colspan="6" class="muted">No admin users returned.</td></tr>'}</tbody></table></div>
  <div class="addform"><strong>Add admin user:</strong>
    <label>Name<input id="nuName"></label>
    <label>Email<input id="nuEmail" type="email"></label>
    <label>Profile<select id="nuProfile">${profileOpts(2)}</select></label>
    <label>Password<input id="nuPassword" type="password" autocomplete="new-password"></label>
    <button id="nuAdd" class="primary">＋ Add user</button></div>
  <h2 class="section">Profiles</h2>
  <div class="gridwrap short"><table><thead><tr><th>ID</th><th>Profile</th><th>Users</th><th></th></tr></thead>
  <tbody>${usersState.profiles.map(p => `<tr data-pid="${esc(p.id)}">
    <td>${esc(p.id)}</td>
    <td>${+p.id === 1 ? `<b>${esc(p.name)}</b> <span class="muted">(Superuser — locked)</span>`
      : `<input data-p="name" value="${esc(p.name)}">`}</td>
    <td>${esc(p.users ?? '')}</td>
    <td>${+p.id === 1 ? '' : `<button data-p-save="${esc(p.id)}">Rename</button>
        <button class="danger" data-p-del="${esc(p.id)}">Delete</button>`}
        <button data-p-pages="${esc(p.id)}">Page permissions…</button></td></tr>`).join('')}</tbody></table></div>
  <div class="addform"><strong>Add profile:</strong>
    <label>Name<input id="npName" placeholder="Warehouse"></label>
    <button id="npAdd" class="primary">＋ Add profile</button></div>
  <div id="profilePagesHost"></div>`;
  const saveUser = async (payload, label) => {
    if (!confirm(`${label}?\n${payload.password ? 'A new password will be set. ' : ''}This changes who can sign in to Zen Cart admin.`)) return false;
    if (state.demo) {
      if (payload.id) {
        const u = usersState.users.find(x => String(x.id) === String(payload.id));
        if (u) { u.name = payload.name; u.email = payload.email; u.profile_id = payload.profile_id;
          const prof = usersState.profiles.find(p => String(p.id) === String(payload.profile_id));
          u.profile_name = prof ? prof.name : u.profile_name; }
      } else {
        const id = usersState.users.reduce((m, u) => Math.max(m, +u.id || 0), 0) + 1;
        const prof = usersState.profiles.find(p => String(p.id) === String(payload.profile_id));
        usersState.users.push({ id, name: payload.name, email: payload.email,
          profile_id: payload.profile_id, profile_name: prof ? prof.name : '', last_login: '' });
      }
      state.adminUsers = usersState.users; saveCache();
      status('Demo: user saved locally. Passwords are never stored.');
      renderUsers();
      return true;
    }
    await api32('admin_user_save', { method: 'POST', body: payload });
    status('Admin user saved.');
    renderUsers();
    return true;
  };
  body.querySelectorAll('[data-u-save]').forEach(b => b.onclick = async () => {
    const tr = b.closest('tr');
    const payload = { id: +b.dataset.uSave,
      name: tr.querySelector('[data-u="name"]').value.trim(),
      email: tr.querySelector('[data-u="email"]').value.trim(),
      profile_id: +tr.querySelector('[data-u="profile_id"]').value };
    if (!payload.name || !payload.email) return status('Name and email are required.');
    try { await saveUser(payload, `Save admin user “${payload.name}”`); }
    catch (e) { status('Save failed: ' + e.message); }
  });
  body.querySelectorAll('[data-u-pass]').forEach(b => b.onclick = async () => {
    const u = usersState.users.find(x => String(x.id) === b.dataset.uPass);
    const pw = prompt(`Set a new password for ${u ? u.name : 'this user'} (typed here, sent to the store, never stored):`);
    if (!pw) return;
    try {
      await saveUser({ id: +b.dataset.uPass, name: u.name, email: u.email,
        profile_id: +u.profile_id, password: pw }, `Reset password for “${u.name}”`);
    } catch (e) { status('Password reset failed: ' + e.message); }
  });
  body.querySelectorAll('[data-u-del]').forEach(b => b.onclick = async () => {
    const u = usersState.users.find(x => String(x.id) === b.dataset.uDel);
    if (u && +u.profile_id === 1 && usersState.users.filter(x => +x.profile_id === 1).length <= 1)
      return status('That is the only Superuser — add another Superuser before deleting this one, or nobody could administer the store.');
    const typed = prompt(`Delete admin user “${u ? u.name : b.dataset.uDel}”? They will no longer be able to sign in. Type DELETE to confirm:`);
    if (typed !== 'DELETE') return status('Delete cancelled — you must type DELETE exactly.');
    try {
      if (state.demo) {
        usersState.users = usersState.users.filter(x => String(x.id) !== b.dataset.uDel);
        state.adminUsers = usersState.users; saveCache();
        status('Demo: admin user deleted locally.');
      } else {
        await api32('admin_user_delete', { method: 'POST', body: { id: +b.dataset.uDel, confirm: 'DELETE' } });
        status('Admin user deleted.');
      }
      renderUsers();
    } catch (e) { status('Delete failed: ' + e.message); }
  });
  body.querySelector('#nuAdd').onclick = async () => {
    const payload = { name: body.querySelector('#nuName').value.trim(),
      email: body.querySelector('#nuEmail').value.trim(),
      profile_id: +body.querySelector('#nuProfile').value,
      password: body.querySelector('#nuPassword').value };
    if (!payload.name || !payload.email) return status('Enter a name and email for the new admin user.');
    if (!payload.password) return status('Enter a starting password for the new admin user.');
    try { await saveUser(payload, `Add admin user “${payload.name}”`); }
    catch (e) { status('Add user failed: ' + e.message); }
    body.querySelector('#nuPassword').value = '';
  };
  body.querySelectorAll('[data-p-save]').forEach(b => b.onclick = async () => {
    const name = b.closest('tr').querySelector('[data-p="name"]').value.trim();
    if (!name) return status('Profile name cannot be empty.');
    try {
      if (state.demo) {
        const p = usersState.profiles.find(x => String(x.id) === b.dataset.pSave);
        if (p) p.name = name;
        state.adminProfiles = usersState.profiles; saveCache();
        status('Demo: profile renamed locally.');
      } else {
        await api32('admin_profile_save', { method: 'POST', body: { id: +b.dataset.pSave, name } });
        status('Profile renamed.');
      }
      renderUsers();
    } catch (e) { status('Rename failed: ' + e.message); }
  });
  body.querySelectorAll('[data-p-del]').forEach(b => b.onclick = async () => {
    const p = usersState.profiles.find(x => String(x.id) === b.dataset.pDel);
    if (p && +p.users > 0)
      return status(`Profile “${p.name}” still has ${p.users} user(s) — move them to another profile first.`);
    const typed = prompt(`Delete profile “${p ? p.name : ''}”? Type DELETE to confirm:`);
    if (typed !== 'DELETE') return status('Delete cancelled — you must type DELETE exactly.');
    try {
      if (state.demo) {
        usersState.profiles = usersState.profiles.filter(x => String(x.id) !== b.dataset.pDel);
        state.adminProfiles = usersState.profiles; saveCache();
        status('Demo: profile deleted locally.');
      } else {
        await api32('admin_profile_delete', { method: 'POST', body: { id: +b.dataset.pDel, confirm: 'DELETE' } });
        status('Profile deleted.');
      }
      renderUsers();
    } catch (e) { status('Delete failed: ' + e.message); }
  });
  body.querySelector('#npAdd').onclick = async () => {
    const name = body.querySelector('#npName').value.trim();
    if (!name) return status('Give the new profile a name first.');
    try {
      if (state.demo) {
        const id = usersState.profiles.reduce((m, p) => Math.max(m, +p.id || 0), 0) + 1;
        usersState.profiles.push({ id, name, users: 0 });
        state.adminProfiles = usersState.profiles; saveCache();
        status('Demo: profile added locally.');
      } else {
        await api32('admin_profile_save', { method: 'POST', body: { name } });
        status('Profile added.');
      }
      renderUsers();
    } catch (e) { status('Add profile failed: ' + e.message); }
  };
  body.querySelectorAll('[data-p-pages]').forEach(b => b.onclick = () =>
    renderProfilePages(+b.dataset.pPages).catch(e => status('Failed: ' + e.message)));
}
async function renderProfilePages(profileId) {
  const host = $('#profilePagesHost');
  const profile = usersState.profiles.find(p => String(p.id) === String(profileId));
  let pages, available;
  if (state.demo) {
    available = (state.adminProfilePages || {}).available || [];
    pages = ((state.adminProfilePages || {}).pagesByProfile || {})[profileId] || [];
  } else {
    const r = await api32('admin_profile_pages', { query: { profile_id: profileId } });
    pages = r.pages || [];
    available = r.available || [];
  }
  usersState.profileId = profileId;
  if (+profileId === 1) {
    host.innerHTML = `<div class="notice"><b>${esc(profile ? profile.name : 'Superuser')} — Superuser: all pages.</b>
      The Superuser profile always has access to every admin page and cannot be restricted.
      That safeguard keeps you from locking yourself out of your own store.</div>`;
    return;
  }
  host.innerHTML = `<h3>Page permissions — ${esc(profile ? profile.name : profileId)}</h3>
    <p class="hint">Tick the admin pages this profile may open, then Save page permissions.</p>
    <div class="chips">${available.map(a => {
      const key = a.page_key || a.key || a;
      const label = a.page_name || a.name || key;
      return `<label class="chip"><input type="checkbox" data-page-key="${esc(key)}"
        ${pages.includes(key) ? 'checked' : ''}> ${esc(label)}</label>`;
    }).join('') || '<span class="muted">No pages returned by the store.</span>'}</div>
    <p><button id="ppSave" class="primary">Save page permissions</button></p>`;
  host.querySelector('#ppSave').onclick = async () => {
    const selected = [...host.querySelectorAll('[data-page-key]:checked')].map(c => c.dataset.pageKey);
    if (!confirm(`Save page permissions for “${profile ? profile.name : profileId}” (${selected.length} page(s) allowed)?`)) return;
    if (state.demo) {
      state.adminProfilePages.pagesByProfile[profileId] = selected;
      saveCache();
      return status('Demo: page permissions saved locally.');
    }
    try {
      await api32('admin_profile_pages_save', { method: 'POST',
        body: { profile_id: profileId, pages: selected } });
      status('Page permissions saved.');
    } catch (e) { status('Save failed: ' + e.message); }
  };
  host.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

// ---------- Links: Help / FAQ (offline) ----------
const FAQ = [
  ['Products', 'How do I clone / copy-paste a product?',
   'Click the product, then Clone product in the inspector (or tick several and use Clone product(s) in the bulk bar). You pick the new model (a -COPY suggestion is filled in), the name, and whether the clone starts active or inactive — inactive is the safe default. The clone copies all product fields, descriptions in every language, meta tags, categories, attributes, quantity discounts, cross-sells, specials and featured rows. The picture reference is shared with the original, the barcode is cleared so two products never scan the same, and reviews/orders are never copied. Cloning writes to the store right away after you confirm — it is not a pending Push edit.'],
  ['Products', 'How do I copy attributes from one product to another, or clear them?',
   'Select the source product and press Copy attributes (inspector, bulk bar, or Store → Product Options & Values → Attributes). Then tick the target product(s) and press Paste attributes: REPLACE wipes each target\'s current attributes first, MERGE adds only missing option/value pairs. Clear attributes deletes every attribute row for the ticked/clicked product(s) and asks you to type CLEAR. Copy/paste/clear write to the store after confirmation and are audit-logged.'],
  ['Orders', 'How do I print a credit memo?',
   'Store → Orders: tick one order, press Credit Memo, enter the reason, and print. Lines and totals print as negative amounts with the credit due to the customer. Doc templates (next to it) edits the header line, invoice/packing footer, and credit memo reason/footer used on all three documents. Printing a credit memo does not refund money or change the order — refund in your payment processor and record it in your books.'],
  ['Tools', 'What is the Visual Query Builder?',
   'Tools → Custom SQL opens with the Visual Query Builder tab: pick a table, Load fields, tick the fields to show, add Where filters (field, operator, value), pick Order by and Limit, and the read-only SELECT is generated for you. Run query executes it through the guarded bridge (secret columns masked, 500-row cap), or Copy to SQL Editor to tweak it by hand. The SQL Editor tab has Format SQL and autocomplete for keywords, tables and fields; MySQL Help has tap-to-load example queries. Writes still need the checkbox plus a typed WRITE / WRITE-DESTROY confirmation.'],
  ['Tools', 'What does Image diagnostics check?',
   'Tools → Store Diagnostic → Image diagnostics scans the store (read-only, chunked so big catalogs are fine) and shows products with a picture, with no picture, and missing/broken (picture set but the file is not on the server), plus category/manufacturer pictures and image files nothing uses. Filter to missing/broken or unused only, jump to Edit Product, replace/upload a picture from the row, or export CSV/Excel. Unused files can be ticked and deleted — nothing deletes without a tick, the store re-checks each file is still unreferenced first, shared filenames (like a category picture used by many categories) are never deleted, and deletions are audit-logged. Results are cached on the store; press Rescan after big uploads.'],
  ['Scheduled tasks', 'Can scheduled tasks run when Store Manager is closed?',
   'Yes — launch the app with --run-scheduled (Windows Task Scheduler or cron): it connects with your saved store, runs due scheduled tasks headlessly, logs to scheduled.log in the app data folder, then quits. Addons → Open Windows Scheduler has a one-click “Create Windows task” button. Pending unpushed changes are never discarded by a scheduled run.'], 
  ['Connecting', 'How do I connect Store Manager to my store?',
   'Install/enable the zenX Store Manager plugin in Zen Cart, then in Zen Cart admin go to Tools → zenX Store Manager and generate an access token. In this app, enter your store URL (https://yourstore.com) and paste the token at the top, then press Connect / Pull. Settings → Connection Wizard walks you through it step by step.'],
  ['Connecting', 'What is the access token, and what happens if I regenerate it?',
   'The token is the key this app uses to talk to your store plugin — one named token per device or person, managed in Zen Cart admin → Tools → zenX Store Manager → Access Tokens. Generating an extra token does not disturb the others. Rotating a token replaces its secret and invalidates the old value immediately — it stops working at once, so have that device in hand to paste/scan the new value (shown once). Tokens can also expire (Security tab sets the lifetime; this app warns from 14 days out). Treat every token like a password, and revoke one right away if a device is lost.'],
  ['Connecting', 'It says too many failed token attempts — am I locked out?',
   'Failed token guesses are rate-limited on the store, per IP address and per presented token: after the configured number of failures (default 10 in 15 minutes) further attempts are refused for a lockout period that doubles on repeat. Blocked attempts do not extend the lockout, and a correct token after it clears the slate. If you locked yourself out with a mistyped token, wait out the minutes shown or clear lockouts in Zen Cart admin → Tools → zenX Store Manager → Security. Every failure and lockout is audit-logged there.'],
  ['Zen Books', 'Why does Melio Approve ask for a 6-digit code?',
   'Approving a Melio payment requires a step-up authenticator (TOTP) code, verified on the store — there is no skip, one code approves one payment, and until an authenticator is enrolled in Zen Cart admin → Tools → zenX Store Manager → Security, Approve is refused. This is separate from Melio\'s own sign-in MFA: it protects the approve action if a token or unlocked desktop is ever misused. Cancelling a draft needs no code.'],
  ['Connecting', 'It says the plugin is not installed, or a view says my plugin is older. What do I do?',
   'Core views work with older plugin versions. Newer views (Email Templates, SaleMaker, Users & Permissions, Tools, and so on) need the zenX Store Manager plugin v3.2.0 on the store. Update the plugin in Zen Cart, then Connect / Pull again. If nothing connects at all, check the store URL is https, the plugin is enabled, and the token is current.'],
  ['Connect fails with \'unable to verify the first certificate\' on my home/test box',
   'That is the https certificate on the test box (self-signed, or the chain is incomplete), not the plugin or token. Tick "Local / self-signed certificate" at the top of the window (or in Settings → Connection Wizard) and Connect again. Plain http:// is also accepted for localhost, .local names and private LAN addresses. Leave the box unticked for a live store — a live store should have a proper certificate.'],
  ['Connecting', 'What is Demo mode?',
   'Press Demo (top of the window) to click through every view with sample data — no store needed. Demo edits stay on this computer and pushes are disabled. It is the safe way to learn the app or show it to someone.'],
  ['Connecting', 'Staging vs live — how do I avoid pushing to the wrong store?',
   'Always check the store URL at the top of the window and the connected store name (top-left and status bar) before you Push or Post Changes to Web. If you keep a staging/test copy, save both as profiles in Settings → Quick Connection Switch with clear names like “LIVE store” and “Staging”, and double-check which one you switched to.'],
  ['Edition', 'Is there a Free edition, trial, or popup?',
   'No. zenX Store Manager is fully unlocked Pro for everyone — every view, unlimited push/bulk edit/import/export, multiple store profiles, no trial, no advertise popup, no limits. A license key is optional; existing keys still verify and show your name, and one key works on your multiple computers.'],
  ['Edition', 'Can I use my license key on more than one computer?',
   'Yes. One Pro license can be activated on your multiple computers (shop, office, home). Paste the same ZENX-PRO- key under the License button on each computer.'],
  ['Addons', 'QuickBooks or zenX Books — which do I get?',
   'If Zen Books is installed on your store, Addons shows zenX Books and QuickBooks hides itself. If Zen Books is not installed, Addons shows QuickBooks Integration instead: export customers, items, invoices and payments as an IIF file for QuickBooks Desktop or CSV files for QuickBooks Online, with account mapping. Direct QuickBooks API sync needs your Intuit connection and is not switched on yet — the export file is how data moves today.'],
  ['Addons', 'How do I list products on eBay?',
   'Addons → eBay Integration exports a File Exchange-style CSV (title, SKU/model, price, quantity, description, image URL, category) from your pulled products, with search/active/in-stock filters and a preview. Upload the CSV in eBay Seller Hub → File Exchange. Full eBay API sync comes later; nothing is listed until you upload.'],
  ['Working with data', 'What is the difference between Pull, Push, and pending changes?',
   'Get Data from Web (Connect / Pull) downloads your store to this computer for offline work. Edits you make are pending changes — they are saved locally, highlighted, and counted in the status bar, but the store does not see them yet. Push (per view) or Tools → Post Changes to Web sends pending changes to the store. Tools → Pending (Bridge) Data lists everything waiting, and Clear changes throws pending edits away. Pulling fresh data discards pending changes, so post first if you want to keep them.'],
  ['Working with data', 'How does the Categories & Products tree work?',
   'Store → Categories & Products shows the category tree on the left and products on the right. “All Products” at the top of the tree shows everything; click a category to work just that branch (including subcategories). Drag a product row onto a category to assign it, drag a category onto another to move it, and use ＋ / ✎ / ⏻ on a category to add a subcategory, rename, or switch it on/off. Right-click any ribbon button to pin it to Favorites.'],
  ['Working with data', 'What are “all database fields” in the product inspector?',
   'Click a product and the inspector on the right shows every database field for that product — the standard Zen Cart columns plus custom fields your store added — all editable. Change a value, then save from the inspector. That means no product setting is out of reach, even ones with no button elsewhere in the app.'],
  ['Working with data', 'Import/export formats — what files can I use?',
   'CSV, XML and Excel .xlsx, from any grid or from Store → Import/Export. Product imports match by id first, then model; columns include id, model, name, price, quantity, weight, status, free_shipping, call_for_price, image and categories (IDs, names or Parent > Child paths, separated by | or ; — semicolon CSV files are detected automatically). Customer imports match by id, then email. Imported changes stay local until you Push.'],
  ['Store tasks', 'How do email templates work? Is there a backup?',
   'Store → Email Templates lists the store email templates. Pick one, edit it (click a placeholder chip like $EMAIL_FIRST_NAME to insert it at the cursor), watch the preview, then Save — the store keeps a backup of the previous file and tells you its name. Send test… emails a test to an address you type, only after you confirm; nothing is ever auto-sent.'],
  ['Store tasks', 'How do I create an order or a customer by hand?',
   'Store → Orders → Create New Order: pick an existing customer or type a new one, add products from your pulled catalog with quantities and prices, set shipping, payment method, status and comments, and create it. Store → Customers has an Add Customer form; orders can also add a customer from the Orders toolbar. Existing orders can be edited (items, quantities, prices, attributes, totals recalculate live), emailed, printed as invoice or packing slip, or deleted with a typed DELETE confirmation.'],
  ['Store tasks', 'Shipping labels — what do I need, and when am I charged?',
   'Labels need zenX Shipping Labels installed and enabled on the store; if it is missing, the label section says so instead of failing silently. In Orders, enter the package weight and size, press Get Rates, pick a service, and buying asks you to type BUY — that is the moment your shipping account is charged. Nothing is bought without that confirmation.'],
  ['Store tasks', 'Backups and restore — how do I stay safe?',
   'Tools → Database Backup/Restore makes a backup on the store, lists backups, and downloads them. Restore replaces current store data with the backup and cannot be undone, so it asks you to type RESTORE. The same typed-confirmation pattern guards order/user/profile deletes (DELETE), raw table writes and custom SQL writes (WRITE, and WRITE-DESTROY for DROP/TRUNCATE). Back up before big imports, restores, raw edits or SQL writes.'],
  ['Store tasks', 'Users & Permissions — what are the safeguards?',
   'Settings → Users & Permissions (Pro) manages Zen Cart admin users and profiles. Passwords can be set or reset but are never shown or stored on this computer. Profile 1 (Superuser) always has all pages and cannot be restricted, and the app will not delete the only Superuser — both safeguards stop you locking yourself out of your own store. Deleting a user or profile needs a typed DELETE, and a profile with users must be emptied first.'],
  ['Troubleshooting', 'Linux: the AppImage will not start (FUSE error).',
   'Some Linux systems lack FUSE, which AppImages normally need. Run it with --appimage-extract-and-run, for example: ./zenX-Store-Manager-3.2.1-x86_64.AppImage --appimage-extract-and-run — or use the extracted tar.gz build instead. Your data and license are unaffected.'],
  ['Troubleshooting', 'Windows: SmartScreen or Avast warns about the unsigned exe.',
   'The Windows build is not code-signed yet, so SmartScreen may show “Windows protected your PC” and antivirus tools like Avast may scan it on first run. If you downloaded it from us, click More info → Run anyway in SmartScreen, and let the antivirus scan finish. Only do this for a file you got from a source you trust.'],
  ['Store tasks', 'Add/delete products, attributes, Price Manager, Mass Changer — where?',
   'Categories & Products has Add product / Delete product(s) / Category details / Product text (every language, meta tags, WYSIWYG description, category image upload that never overwrites a shared filename). Attributes has Add attribute (option values are linked automatically, never orphaned) and Extended editor (downloadable file, attribute image, one-time price, variant stock when your store has a Stock by Attributes table). Store → Price Manager sets quantity-break discounts and group-pricing percentages with a gross (tax-inclusive) calculator. Tools → Mass Changer previews every change first — percent, smart .99 rounding, special price, quantity ±%, any field — and applies as pending changes until you Push.'],
  ['Working with data', 'Import Wizard, Advanced Filters, Reports by Date, Automated Scripts?',
   'Store → Import Wizard maps your file columns to store fields (CSV/XML/XLSX, delimiter choice, saved setups, create-if-not-found for products/categories/manufacturers/options/values/attributes, quantity discounts, specials, and an error report you can download). Created rows write to the store right away; updates to existing products stay pending until Push. Advanced Filters builds saved AND/OR conditions over products/orders/customers/attributes. Reports by Date aggregates on the server (cancelled/refunded statuses excluded from revenue) and includes a report designer with saved designs. Addons → Automated Scripts runs saved step lists (SQL, backup, pull, import URL, export, notify) now or on a schedule; write SQL needs the admin role.'],
  ['Store tasks', 'Access Control, order addresses/coupon/tax, customer details?',
   'Settings → Access Control adds local app users (viewer/editor/admin) with a PIN lock — it guards this computer only; your store token still governs the store. The order editor edits customer/delivery/billing addresses, coupon code and amount, a discount, and a tax override (blank keeps the current row, 0 removes it; gift-certificate and other totals rows are preserved). Orders can be filtered by status/date/amount/payment, and Manage statuses renames/adds/deletes statuses (delete is refused while orders use one). Customers → Customer details shows addresses, group pricing and recent orders, and can email or delete the customer.'],
  ['Troubleshooting', 'A view is empty or numbers look old.',
   'Views show the data you last pulled. Press Tools → Get Data from Web (or Connect / Pull) to refresh, and check the status bar for pending changes you have not posted yet. If a single new view reports an older plugin, update the store plugin to v3.2.0.']
];
function renderHelp() {
  const mount = $('#tab-help');
  const cats = [...new Set(FAQ.map(f => f[0]))];
  mount.innerHTML = viewHead('Help / FAQ', 'Answers built into the app — works offline, no internet needed.') + `
  <div class="toolbar"><input id="faqSearch" class="grow" placeholder="Search help… (try: token, backup, Pro, AppImage)"></div>
  <div id="faqBody"></div>`;
  const draw = () => {
    const q = mount.querySelector('#faqSearch').value.trim().toLowerCase();
    const body = mount.querySelector('#faqBody');
    let html = '', shown = 0;
    for (const cat of cats) {
      const items = FAQ.filter(f => f[0] === cat &&
        (!q || (f[1] + ' ' + f[2]).toLowerCase().includes(q)));
      if (!items.length) continue;
      shown += items.length;
      html += `<h2 class="section">${esc(cat)}</h2>` + items.map(f =>
        `<details class="faq" ${q ? 'open' : ''}><summary>${esc(f[1])}</summary><p>${esc(f[2])}</p></details>`).join('');
    }
    body.innerHTML = shown ? html : '<p class="muted">No help topics match that search. Try fewer words.</p>';
  };
  mount.querySelector('#faqSearch').addEventListener('input', draw);
  draw();
}

async function runDueTasks() {
  const tasks = getScheduledTasks();
  let changed = false;
  for (const t of tasks) {
    if (!taskDue(t)) continue;
    t.lastRun = new Date().toISOString();
    changed = true;
    try {
      if (t.type === 'import') {
        const cfg = lsGet('zenx-autoimport-v1', {});
        if (cfg.source === 'url' && /^https:\/\//i.test(cfg.url || '') && !state.demo) {
          const text = await window.zenx.fetchText(cfg.url);
          const rows = cfg.format === 'xml' ? ZenxFormats.parseXml(text) : ZenxCsv.parseCsv(text);
          applyProductImportRows(rows, cfg.url);
          status(`Scheduled task “${t.name}” ran — review pending products, then Push.`);
        } else {
          status(`Scheduled task “${t.name}” is due — REMINDER ONLY: file imports cannot run unattended. Open Addons → Automated Product Import and press Run now, or switch the source to a URL so it runs by itself.`);
        }
      } else if (t.type === 'backup') {
        // Actually run the backup (this used to be a reminder only,
        // while the UI implied a backup had been scheduled).
        if (state.demo) {
          state.backups = state.backups || [];
          state.backups.unshift({ file: `db_demo_scheduled_${new Date().toISOString().slice(0, 10)}.sql`,
            size: 52100000, modified: new Date().toISOString().slice(0, 16).replace('T', ' ') });
          saveCache();
          status(`Scheduled task “${t.name}” ran — demo backup added to the list.`);
        } else {
          const r = await api32('tools_backup', { method: 'POST', body: { scope: 'full' } });
          status(`Scheduled task “${t.name}” ran — backup created: ${r.file || r.filename || 'done'}${r.size ? ` (${fmtBytes(r.size)})` : ''}.`);
        }
      } else if (t.type === 'script') {
        const script = window.ZenxCore
          ? ZenxCore.getScripts().find(x => x.name === (t.scriptName || t.name.replace(/^Script: /, '')))
          : null;
        if (!script) status(`Scheduled script “${t.name}” skipped — script not found (Addons → Automated Scripts).`);
        else {
          const log = await ZenxCore.runScript(script);
          status(`Scheduled script “${script.name}” ran: ${log.join(' · ')}`);
          ZenxCore.notify('Script finished', script.name);
        }
      } else if (t.type === 'pull') {
        if (state.demo || totalPending()) status(`Scheduled pull “${t.name}” skipped (${state.demo ? 'demo mode' : 'pending changes would be discarded'}).`);
        else { await pullAll(); status(`Scheduled task “${t.name}” pulled fresh store data.`); }
      }
    } catch (e) { status(`Scheduled task “${t.name}” failed: ${e.message}`); }
  }
  if (changed) setScheduledTasks(tasks);
}


// ---------- XSell / Cross-Sell ----------
let xsellRows = null;      // last search results (never the whole table)
let xsellQuery = '';
let xsellDemo = null;      // demo pairs, seeded from demo products
function xsellDemoSeed() {
  if (xsellDemo) return xsellDemo;
  const ps = (state.products || []).filter(p => +p.status);
  const pair = (i, a, b, sort) => ({ id: i, products_id: a.id, xsell_id: b.id, sort_order: sort,
    product_model: a.model, product_name: a.name, xsell_model: b.model, xsell_name: b.name });
  xsellDemo = [];
  if (ps.length >= 4) {
    xsellDemo.push(pair(1, ps[0], ps[2], 1), pair(2, ps[2], ps[0], 1),
      pair(3, ps[1], ps[3], 1), pair(4, ps[3], ps[1], 1), pair(5, ps[1], ps[4] || ps[0], 2));
  }
  return xsellDemo;
}
function xsellResolve(text) {
  const t = String(text || '').trim();
  if (!t) return null;
  const ps = state.products || [];
  return ps.find(p => String(p.id) === t)
    || ps.find(p => String(p.model || '').toLowerCase() === t.toLowerCase())
    || null;
}
async function xsellSearch(q) {
  xsellQuery = q;
  if (state.demo) {
    const needle = q.trim().toLowerCase();
    xsellRows = xsellDemoSeed().filter(r => !needle
      || [r.product_model, r.product_name, r.xsell_model, r.xsell_name,
          String(r.products_id), String(r.xsell_id)]
        .some(v => String(v || '').toLowerCase().includes(needle)));
    return { total: xsellRows.length, available: true };
  }
  const r = await api32('xsell', { query: { q, limit: 1000 } });
  xsellRows = r.items || [];
  return r;
}
function renderXsell() {
  const mount = $('#tab-xsell');
  if (!mount) return;
  const rows = xsellRows || [];
  const body = rows.map(r => `<tr>
      <td><strong>${esc(r.product_model || ('#' + r.products_id))}</strong><br><span class="muted">${esc(r.product_name || '')}</span></td>
      <td style="text-align:center">→</td>
      <td><strong>${esc(r.xsell_model || ('#' + r.xsell_id))}</strong><br><span class="muted">${esc(r.xsell_name || '')}</span></td>
      <td><input data-xsell-sort="${esc(r.id)}" type="number" step="1" value="${esc(r.sort_order)}" style="width:70px" title="Sort order — change and it saves right away"></td>
      <td><button class="danger" data-xsell-del="${esc(r.id)}"
        data-label="${esc((r.product_model || r.products_id) + ' → ' + (r.xsell_model || r.xsell_id))}">Delete</button></td>
    </tr>`).join('');
  mount.innerHTML = viewHead('XSell / Cross-Sell',
    '“Customers who bought this also bought…” pairs. Search by model, name or ID — pairs are searched on the store, never pulled whole. Add/delete saves right away.')
    + `<div class="toolbar">
        <input id="xsellSearch" placeholder="Search model, name or ID…" value="${esc(xsellQuery)}" style="flex:1;min-width:220px">
        <button class="primary" id="xsellSearchBtn">Search</button>
        <span class="muted" id="xsellCount">${xsellRows === null ? 'Search to load pairs.' : rows.length + ' pair(s) shown'}</span>
      </div>
      <div class="bulk">
        <strong>Add pair:</strong>
        <label>Product <input id="xsellFrom" placeholder="model or ID" style="width:150px"></label>
        <span>→</span>
        <label>Cross-sell <input id="xsellTo" placeholder="model or ID" style="width:150px"></label>
        <label>Sort <input id="xsellSort" type="number" step="1" value="0" style="width:70px"></label>
        <label><input id="xsellRecip" type="checkbox" checked style="width:auto"> Also add reverse pair</label>
        <button class="primary" id="xsellAddBtn">Add</button>
      </div>
      ${xsellRows === null ? '<p class="muted">Type a model (exact matches come first) and press Search, or search empty for the first 1,000 pairs.</p>'
        : rows.length ? `<div class="gridwrap tall"><table><thead><tr>
            <th>Product</th><th></th><th>Cross-sell product</th><th>Sort</th><th></th>
          </tr></thead><tbody>${body}</tbody></table></div>`
        : '<p class="muted">No cross-sell pairs match that search.</p>'}`;
  const doSearch = async () => {
    const q = mount.querySelector('#xsellSearch').value;
    try {
      const r = await xsellSearch(q);
      if (r.available === false)
        status('This store has no XSell table — install the Cross Sell (XSell) plugin on the store first.');
      renderXsell();
      const c = $('#xsellCount');
      if (c && r.total !== undefined && r.total > (xsellRows || []).length)
        c.textContent = `${(xsellRows || []).length} of ${Number(r.total).toLocaleString()} pair(s) shown — narrow the search`;
    } catch (e) { status('XSell search failed: ' + e.message); }
  };
  mount.querySelector('#xsellSearchBtn').onclick = doSearch;
  mount.querySelector('#xsellSearch').addEventListener('keydown', e => { if (e.key === 'Enter') doSearch(); });
  mount.querySelector('#xsellAddBtn').onclick = async () => {
    const from = xsellResolve(mount.querySelector('#xsellFrom').value);
    const to = xsellResolve(mount.querySelector('#xsellTo').value);
    if (!from) return status('Product not found — type an exact model or ID from the pulled products (Connect / Pull first).');
    if (!to) return status('Cross-sell product not found — type an exact model or ID from the pulled products.');
    if (String(from.id) === String(to.id)) return status('A product cannot cross-sell itself.');
    const sort = parseInt(mount.querySelector('#xsellSort').value || '0', 10) || 0;
    const reciprocal = mount.querySelector('#xsellRecip').checked;
    try {
      if (state.demo) {
        const rowsD = xsellDemoSeed();
        const exists = (a, b) => rowsD.some(r => String(r.products_id) === String(a) && String(r.xsell_id) === String(b));
        if (exists(from.id, to.id)) return status('That cross-sell pair already exists (demo).');
        let nextId = rowsD.reduce((m, r) => Math.max(m, +r.id || 0), 0) + 1;
        const mk = (a, b) => ({ id: nextId++, products_id: a.id, xsell_id: b.id, sort_order: sort,
          product_model: a.model, product_name: a.name, xsell_model: b.model, xsell_name: b.name });
        rowsD.push(mk(from, to));
        if (reciprocal && !exists(to.id, from.id)) rowsD.push(mk(to, from));
        status(`Demo: added ${from.model} → ${to.model}${reciprocal ? ' (and reverse)' : ''}.`);
      } else {
        await api32('create', { method: 'POST', body: { dataset: 'xsell',
          item: { products_id: +from.id, xsell_id: +to.id, sort_order: sort, reciprocal: reciprocal ? 1 : 0 } } });
        status(`Added cross-sell ${from.model} → ${to.model}${reciprocal ? ' (and reverse)' : ''}.`);
      }
      await xsellSearch(xsellQuery || from.model);
      renderXsell();
    } catch (e) { status('Add failed: ' + e.message); }
  };
  mount.querySelectorAll('[data-xsell-del]').forEach(b => b.onclick = async () => {
    if (!confirm(`Delete cross-sell pair ${b.dataset.label}${state.demo ? ' from demo data' : ' from the store'}? The reverse pair, if any, stays.`)) return;
    try {
      if (state.demo) {
        xsellDemo = xsellDemoSeed().filter(r => String(r.id) !== b.dataset.xsellDel);
      } else {
        const r = await api32('delete', { method: 'POST', body: { dataset: 'xsell', ids: [+b.dataset.xsellDel] } });
        if (r.errors && r.errors.length) throw new Error(r.errors.join('; '));
      }
      status(`Deleted cross-sell pair ${b.dataset.label}.`);
      await xsellSearch(xsellQuery);
      renderXsell();
    } catch (e) { status('Delete failed: ' + e.message); }
  });
  mount.querySelectorAll('[data-xsell-sort]').forEach(inp => inp.addEventListener('change', async () => {
    const id = inp.dataset.xsellSort;
    const sort = parseInt(inp.value || '0', 10) || 0;
    try {
      if (state.demo) {
        const row = xsellDemoSeed().find(r => String(r.id) === id);
        if (row) row.sort_order = sort;
      } else {
        const r = await api32('update', { method: 'POST', body: { dataset: 'xsell',
          items: [{ id: +id, sort_order: sort }] } });
        if (r.errors && r.errors.length) throw new Error(r.errors.join('; '));
      }
      const row = (xsellRows || []).find(r => String(r.id) === id);
      if (row) row.sort_order = sort;
      status('Sort order saved.');
    } catch (e) { status('Sort save failed: ' + e.message); }
  }));
}

// ---------- view dispatcher ----------
const VIEW_RENDERERS = {
  favorites: renderFavorites,
  producttypes: renderProductTypes,
  salemaker: renderSalemaker,
  storelanguage: renderStoreLanguage,
  emailtemplates: renderEmailTemplates,
  xsell: renderXsell,
  importexport: renderImportExport,
  customers: renderCustomerAdd,
  orders: renderOrderTools,
  additionalreports: renderAdditionalReports,
  customreports: renderCustomReports,
  reportsovertime: renderReportsOverTime,
  backup: renderBackup,
  autobackup: renderAutobackup,
  diagnostics: renderDiagnostics,
  compatibility: renderCompatibility,
  pendingdata: renderPendingData,
  raweditor: renderRawEditor,
  customsql: renderCustomSql,
  outgoingemail: () => renderLogView('outgoingemail', 'outgoing', 'Outgoing Email', 'Email the store has sent.'),
  ftpqueue: renderFtpQueue,
  programlog: () => renderLogView('programlog', 'program', 'Program Log Console', 'Store program log.'),
  importlog: () => renderLogView('importlog', 'import', 'Product Import Log', 'Product import activity on the store.'),
  sqllog: () => renderLogView('sqllog', 'sql', 'SQL Log Console', 'Database query log from the store.'),
  scheduledtasks: () => renderScheduledTasks(false),
  activescheduled: () => renderScheduledTasks(true),
  windowsscheduler: renderWindowsScheduler,
  autoimport: renderAutoImport,
  ebay: renderEbay,
  quickbooks: renderQuickbooks,
  locations: renderLocations,
  currencies: renderCurrencies,
  users: renderUsers,
  theme: renderTheme,
  quickswitch: renderQuickSwitch,
  connwizard: renderConnWizard,
  preferences: renderPreferences,
  applanguage: renderAppLanguage,
  help: renderHelp
};
// Views that should re-render when data changes under them (renderAll).
const DATA_VIEWS = ['favorites', 'producttypes', 'salemaker', 'storelanguage', 'locations',
  'currencies', 'additionalreports', 'reportsovertime', 'pendingdata'];
function renderView32(tab) {
  if (typeof ZenxLicense !== 'undefined' && ZenxLicense.isProTab(tab) &&
      typeof unlocked === 'function' && !unlocked()) return; // lock panel shows instead
  const fn = VIEW_RENDERERS[tab];
  if (fn) {
    try { const r = fn(); if (r && r.catch) r.catch(e => status('Failed: ' + e.message)); }
    catch (e) { status('Failed: ' + e.message); }
  }
}
function buildViews32() {
  wireThemePicker();
  buildRibbon();
  wirePromo();
  const printNow = $('#printNow');
  if (printNow) printNow.onclick = () => {
    const frame = $('#printFrame');
    if (frame && frame.contentWindow) frame.contentWindow.print();
  };
  setInterval(runDueTasks, 60000);
  const printClose = $('#printClose');
  if (printClose) printClose.onclick = () => $('#printDialog').close();
}

if (typeof module !== 'undefined') {
  module.exports = { RIBBON_TABS, VIEW_DEFS, ALL_VIEW_IDS, toggleFavorite, moveFavorite,
    searchOrderProducts, productAttributeGroups, attributeAdjustment, orderItemFromProduct,
    ordersOverTime, additionalReports, customReport, sqlKind, nextRunFor, taskDue, isSensitiveKey,
    parseImportNumber, resolveCategoryImport, isRevenueOrder, orderAddressBlocks,
    formatAddressLines, preservedTotals, orderItemForSave, orderDocHtml, normalizeOrderDetail,
    normalizeMeta, normalizeOrderStatuses, normalizeOrderDetail, THEMES, FAQ, diagRows, ebayRows, qbIif, qbCsvRows, normalizeAdminPath,
    cloneModelSuggestion, planAttributeCopy, creditMemoLines, buildVisualQuery, formatSql, sqlAutocomplete, VQB_OPS,
    isStepUpCode, normalizeStepUpCode, tokenExpiryWarning, melioStepUpNotice,
    formatBytes, classifyImageDiagnostics, imgDiagTiles, imgDiagExportRows, imgDiagSelectionTotals };
}
