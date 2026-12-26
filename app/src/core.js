// zenX Store Manager — missing-core build 2026-12-24 (eMagicOne parity).
// Pure helpers are unit-tested in node (test/missing-core.test.js); the UI
// half uses app.js/views32.js globals only when called. Loaded after
// views32.js, before app.js, so it can register its ribbon views.
'use strict';

// ---------- pure helpers ----------
const coreNum = v => { const n = Number(String(v ?? '').replace(',', '.')); return isNaN(n) ? 0 : n; };
const coreRound2 = v => Math.round((+v || 0) * 100) / 100;
// Gross (tax-inclusive) <-> net price.
function grossFromNet(net, taxPct) { return coreRound2((+net || 0) * (1 + (+taxPct || 0) / 100)); }
function netFromGross(gross, taxPct) {
  const d = 1 + (+taxPct || 0) / 100;
  return d === 0 ? 0 : coreRound2((+gross || 0) / d);
}
// Smart price rounding: .99 / .95 / whole / nearest 0.05 etc.
function smartRound(price, mode) {
  const p = +price || 0;
  if (p <= 0) return 0;
  switch (mode) {
    case '99': return Math.max(0.99, Math.ceil(p) - 0.01);
    case '95': return Math.max(0.95, Math.ceil(p) - 0.05);
    case 'whole': return Math.round(p);
    case 'nickel': return coreRound2(Math.round(p / 0.05) * 0.05);
    case 'dime': return coreRound2(Math.round(p / 0.10) * 0.10);
    case 'quarter': return coreRound2(Math.round(p / 0.25) * 0.25);
    default: return coreRound2(p);
  }
}
// Mass changer: one field change spec -> new value for a row.
// spec: {field, op: set|add|pct|qty_pct|special_pct|smart|append|prepend|clear|toggle, value, smartMode, taxPct, gross}
function massApply(row, spec) {
  const cur = row ? row[spec.field] : undefined;
  const v = spec.value;
  switch (spec.op) {
    case 'set': {
      if (spec.gross && spec.field === 'price') return netFromGross(coreNum(v), spec.taxPct);
      return ['price', 'quantity', 'weight'].includes(spec.field) ? coreNum(v) : v;
    }
    case 'add': return coreRound2(coreNum(cur) + coreNum(v));
    case 'pct': return coreRound2(coreNum(cur) * (1 + coreNum(v) / 100));
    case 'qty_pct': return Math.round(coreNum(cur) * (1 + coreNum(v) / 100) * 1000) / 1000;
    case 'special_pct': return coreRound2(coreNum(row.price) * (1 - coreNum(v) / 100));
    case 'smart': return smartRound(coreNum(cur) * (1 + coreNum(v) / 100), spec.smartMode || '99');
    case 'append': return String(cur ?? '') + String(v ?? '');
    case 'prepend': return String(v ?? '') + String(cur ?? '');
    case 'clear': return ['price', 'quantity', 'weight'].includes(spec.field) ? 0 : '';
    case 'toggle': return +cur ? 0 : 1;
    default: return cur;
  }
}
function massPreview(rows, spec) {
  return (rows || []).map(r => ({ id: r.id, model: r.model || '', name: r.name || '',
    field: spec.field, before: r[spec.field], after: massApply(r, spec) }))
    .filter(x => String(x.before ?? '') !== String(x.after ?? ''));
}
// Advanced filter builder: conditions [{field, op, value, join}] AND/OR left-to-right.
const FILTER_OPS = ['=', '!=', '>', '>=', '<', '<=', 'contains', 'starts', 'empty', 'not_empty', 'in'];
function filterMatch(row, cond) {
  const raw = row ? row[cond.field] : undefined;
  const val = cond.value;
  const numRaw = coreNum(raw), numVal = coreNum(val);
  const bothNum = raw !== '' && raw != null && val !== '' && val != null &&
    !isNaN(Number(raw)) && !isNaN(Number(String(val).replace(',', '.')));
  switch (cond.op) {
    case '=': return bothNum ? numRaw === numVal : String(raw ?? '') === String(val ?? '');
    case '!=': return bothNum ? numRaw !== numVal : String(raw ?? '') !== String(val ?? '');
    case '>': return bothNum ? numRaw > numVal : String(raw ?? '') > String(val ?? '');
    case '>=': return bothNum ? numRaw >= numVal : String(raw ?? '') >= String(val ?? '');
    case '<': return bothNum ? numRaw < numVal : String(raw ?? '') < String(val ?? '');
    case '<=': return bothNum ? numRaw <= numVal : String(raw ?? '') <= String(val ?? '');
    case 'contains': return String(raw ?? '').toLowerCase().includes(String(val ?? '').toLowerCase());
    case 'starts': return String(raw ?? '').toLowerCase().startsWith(String(val ?? '').toLowerCase());
    case 'empty': return raw === '' || raw == null || +raw === 0 && String(raw) === '0' && cond.field !== 'status';
    case 'not_empty': return !(raw === '' || raw == null);
    case 'in': return String(val ?? '').split(/[|,;]/).map(x => x.trim())
      .includes(String(raw ?? ''));
    default: return true;
  }
}
function applyAdvancedFilter(rows, conditions) {
  const conds = (conditions || []).filter(c => c && c.field);
  if (!conds.length) return [...(rows || [])];
  return (rows || []).filter(row => {
    let result = filterMatch(row, conds[0]);
    for (let i = 1; i < conds.length; i++) {
      const hit = filterMatch(row, conds[i]);
      result = conds[i].join === 'OR' ? (result || hit) : (result && hit);
    }
    return result;
  });
}
// Import wizard mapping: guess target field for a source header.
const IMPORT_FIELDS = ['id', 'model', 'name', 'description', 'price', 'quantity', 'weight',
  'status', 'image', 'categories', 'manufacturer', 'barcode', 'tax_class_id',
  'free_shipping', 'call_for_price', 'virtual', 'url', 'special_price',
  'attribute_option', 'attribute_value', 'attribute_price', 'qty_discount_qty',
  'qty_discount_price', 'ignore'];
function guessImportField(header) {
  const h = String(header || '').trim().toLowerCase().replace(/[\s-]+/g, '_');
  const aliases = {
    sku: 'model', item_number: 'model', part_number: 'model', products_model: 'model',
    products_id: 'id', product_id: 'id', title: 'name', products_name: 'name',
    products_description: 'description', desc: 'description', retail_price: 'price',
    products_price: 'price', qty: 'quantity', stock: 'quantity', inventory: 'quantity',
    products_quantity: 'quantity', products_weight: 'weight', active: 'status',
    products_status: 'status', picture: 'image', photo: 'image', products_image: 'image', image_url: 'image',
    image_path: 'image', qty_on_hand: 'quantity', on_hand: 'quantity',
    category: 'categories', category_path: 'categories', brand: 'manufacturer',
    manufacturers_name: 'manufacturer', upc: 'barcode', ean: 'barcode', gtin: 'barcode',
    products_barcode: 'barcode', sale_price: 'special_price', option: 'attribute_option',
    option_name: 'attribute_option', value: 'attribute_value', option_value: 'attribute_value',
    attribute_price_adjustment: 'attribute_price', products_url: 'url'
  };
  if (aliases[h]) return aliases[h];
  return IMPORT_FIELDS.includes(h) ? h : 'ignore';
}
function mapImportRow(row, mapping) {
  const out = {};
  for (const [src, target] of Object.entries(mapping || {})) {
    if (!target || target === 'ignore') continue;
    if (row[src] !== undefined && row[src] !== '') out[target] = row[src];
  }
  return out;
}
// Relevancy score (mirror of plugin searchScore).
function searchScore(q, row) {
  q = String(q || '').trim().toLowerCase();
  if (!q) return 0;
  let score = 0;
  const model = String(row.model || '').toLowerCase();
  const name = String(row.name || '').toLowerCase();
  const barcode = String(row.barcode || '').toLowerCase();
  const desc = String(row.description || '').replace(/<[^>]*>/g, '').toLowerCase();
  const man = String(row.manufacturer || '').toLowerCase();
  if (String(row.id ?? '') === q) score += 100;
  if (model === q) score += 90; else if (model.startsWith(q)) score += 60;
  else if (model.includes(q)) score += 40;
  if (barcode && barcode === q) score += 85; else if (barcode && barcode.includes(q)) score += 35;
  if (name.startsWith(q)) score += 50; else if (name.includes(q)) score += 30;
  for (const w of q.split(/\s+/)) {
    if (!w) continue;
    if (name.includes(w)) score += 8;
    if (desc.includes(w)) score += 3;
    if (man.includes(w)) score += 5;
  }
  if (+row.status) score += 2;
  return score;
}
// Report designer: group rows by a field, sum/count a metric.
function designReport(rows, spec) {
  const groupBy = spec.groupBy || '';
  const metric = spec.metric || 'total';
  const groups = new Map();
  for (const r of rows || []) {
    const key = groupBy ? String(r[groupBy] ?? '(blank)') : 'All';
    if (!groups.has(key)) groups.set(key, { group: key, rows: 0, sum: 0, min: null, max: null });
    const g = groups.get(key);
    const v = coreNum(r[metric]);
    g.rows++; g.sum = coreRound2(g.sum + v);
    g.min = g.min === null ? v : Math.min(g.min, v);
    g.max = g.max === null ? v : Math.max(g.max, v);
  }
  const out = [...groups.values()].map(g => ({ ...g,
    average: g.rows ? coreRound2(g.sum / g.rows) : 0 }));
  out.sort((a, b) => spec.sort === 'group' ? String(a.group).localeCompare(String(b.group))
    : b.sum - a.sum);
  return spec.limit ? out.slice(0, +spec.limit) : out;
}
// App-level access control (local lock; server token still governs the store).
function hashPin(pin, salt) {
  // FNV-1a + djb2 mix — a local screen lock, not a credential store.
  let h1 = 0x811c9dc5, h2 = 5381;
  const s = String(salt || '') + ':' + String(pin || '');
  for (let i = 0; i < s.length; i++) {
    h1 ^= s.charCodeAt(i); h1 = Math.imul(h1, 0x01000193) >>> 0;
    h2 = ((h2 << 5) + h2 + s.charCodeAt(i)) >>> 0;
  }
  return h1.toString(16).padStart(8, '0') + h2.toString(16).padStart(8, '0');
}
const ROLE_RANK = { viewer: 1, editor: 2, admin: 3 };
function roleAllows(role, need) { return (ROLE_RANK[role] || 0) >= (ROLE_RANK[need] || 99); }
const WRITE_ACTIONS = ['bulk_products', 'update', 'create', 'delete', 'upload_media',
  'additional_image_upload', 'additional_image_delete', 'order_create', 'order_update',
  'order_delete', 'order_email', 'product_clone', 'attributes_copy', 'attributes_clear',
  'category_save', 'qty_discount_save', 'group_pricing', 'customer_save', 'customer_email',
  'order_status_save', 'order_status_delete', 'attribute_save', 'attribute_stock',
  'raw_insert', 'raw_delete', 'raw_ddl', 'raw_update', 'custom_sql', 'tools_restore',
  'image_diagnostics_delete', 'product_fields_update', 'product_text'];
function actionNeedsRole(action, body) {
  if (action === 'custom_sql') {
    const sql = String((body && body.sql) || '').trim();
    return /^(select|show|describe|desc|explain)\b/i.test(sql) ? 'viewer' : 'admin';
  }
  if (['raw_ddl', 'raw_delete', 'tools_restore', 'admin_user_save', 'admin_user_delete',
       'admin_profile_save', 'admin_profile_delete'].includes(action)) return 'admin';
  if (WRITE_ACTIONS.includes(action)) return 'editor';
  if (action === 'delete') return 'editor';
  return 'viewer';
}
// Multilingual UI strings for ribbon + core views (fallback English).
const I18N = {
  es: { 'Categories & Products': 'Categorías y productos', 'Customers': 'Clientes',
    'Orders': 'Pedidos', 'Price Manager': 'Gestor de precios',
    'Import Wizard': 'Asistente de importación', 'Mass Changer': 'Cambio masivo',
    'Advanced Filters': 'Filtros avanzados', 'Reports by Date': 'Informes por fecha',
    'Access Control': 'Control de acceso', 'Automated Scripts': 'Scripts automáticos',
    'Global Search': 'Búsqueda global', 'Preferences': 'Preferencias',
    'Import/Export': 'Importar/Exportar', 'Reports': 'Informes', 'Help / FAQ': 'Ayuda' },
  fr: { 'Categories & Products': 'Catégories et produits', 'Customers': 'Clients',
    'Orders': 'Commandes', 'Price Manager': 'Gestionnaire de prix',
    'Import Wizard': "Assistant d'importation", 'Mass Changer': 'Modification en masse',
    'Advanced Filters': 'Filtres avancés', 'Reports by Date': 'Rapports par date',
    'Access Control': "Contrôle d'accès", 'Automated Scripts': 'Scripts automatisés',
    'Global Search': 'Recherche globale', 'Preferences': 'Préférences',
    'Import/Export': 'Import/Export', 'Reports': 'Rapports', 'Help / FAQ': 'Aide' },
  de: { 'Categories & Products': 'Kategorien & Produkte', 'Customers': 'Kunden',
    'Orders': 'Bestellungen', 'Price Manager': 'Preismanager',
    'Import Wizard': 'Import-Assistent', 'Mass Changer': 'Massenänderung',
    'Advanced Filters': 'Erweiterte Filter', 'Reports by Date': 'Berichte nach Datum',
    'Access Control': 'Zugriffskontrolle', 'Automated Scripts': 'Automatisierte Skripte',
    'Global Search': 'Globale Suche', 'Preferences': 'Einstellungen',
    'Import/Export': 'Import/Export', 'Reports': 'Berichte', 'Help / FAQ': 'Hilfe' }
};
function tr(label, lang) {
  const dict = I18N[lang];
  return dict && dict[label] ? dict[label] : label;
}
// Script steps validation (automated script execution).
function validateScriptSteps(steps) {
  const kinds = ['sql', 'backup', 'pull', 'import_url', 'export_products', 'notify'];
  const errors = [];
  (steps || []).forEach((st, i) => {
    if (!kinds.includes(st.kind)) errors.push(`Step ${i + 1}: unknown kind ${st.kind}`);
    if (st.kind === 'sql' && !String(st.sql || '').trim()) errors.push(`Step ${i + 1}: SQL is empty`);
    if (st.kind === 'import_url' && !/^https:\/\//i.test(st.url || ''))
      errors.push(`Step ${i + 1}: import URL must be https`);
  });
  return errors;
}

if (typeof module !== 'undefined') {
  module.exports = { grossFromNet, netFromGross, smartRound, massApply, massPreview,
    FILTER_OPS, filterMatch, applyAdvancedFilter, IMPORT_FIELDS, guessImportField,
    mapImportRow, searchScore, designReport, hashPin, roleAllows, actionNeedsRole,
    I18N, tr, validateScriptSteps, coreNum, coreRound2 };
}

// ---------- UI (browser only; globals from app.js/views32.js) ----------
const ZenxCore = (() => {
  if (typeof document === 'undefined') return {};
  const coreState = { qtyDiscounts: null, groups: null, wizard: null,
    massPreviewRows: [], filterRows: [], reportRows: [], user: null };
  // Demo seeds for core-only datasets (kept local, labelled demo).
  function demoSeed() {
    if (!state._coreDemo) {
      state._coreDemo = {
        qtyDiscounts: [
          { id: 1, products_id: 101, qty: 6, price: 19.99 },
          { id: 2, products_id: 101, qty: 12, price: 17.99 },
          { id: 3, products_id: 105, qty: 10, price: 10.99 }],
        groups: [{ id: 1, name: 'Wholesale', percentage: 10 },
          { id: 2, name: 'Installer', percentage: 5 }],
        addresses: {}, categoryTexts: {}, productTexts: {}
      };
    }
    return state._coreDemo;
  }
  const taxRateFor = p => {
    const rates = (state.meta && state.meta.tax_rates) || [];
    const hit = rates.find(r => String(r.tax_class_id ?? r.class_id ?? '') === String(p.tax_class_id ?? ''));
    return hit ? coreNum(hit.rate ?? hit.tax_rate) : coreNum(prefs().grossTaxPct || 7);
  };
  function notify(title, body) {
    const p = prefs();
    if (p.notifyDesktop === false) return;
    try {
      if (window.Notification && Notification.permission === 'granted')
        new Notification(title, { body: body || '' });
    } catch {}
    if (p.notifySound !== false && typeof playOrderAlert === 'function') playOrderAlert();
  }
  // ----- access control -----
  const getUsers = () => lsGet('zenx-app-users-v1', []);
  const setUsers = u => lsSet('zenx-app-users-v1', u);
  function currentRole() {
    const users = getUsers();
    if (!users.length) return 'admin'; // not set up = full access, as before
    return coreState.user ? coreState.user.role : 'viewer';
  }
  function guardApi() {
    if (!window.zenx || window.zenx._coreGuarded) return;
    const orig = window.zenx.api.bind(window.zenx);
    try {
      window.zenx.api = opts => {
        const need = actionNeedsRole(opts.action, opts.body);
        if (!roleAllows(currentRole(), need)) {
          return Promise.reject(new Error(
            `Access control: ${coreState.user ? coreState.user.name : 'not signed in'} `
            + `(${currentRole()}) cannot run ${opts.action} — needs ${need}. `
            + 'Sign in under Settings → Access Control.'));
        }
        return orig(opts);
      };
      window.zenx._coreGuarded = true;
    } catch { /* contextBridge object may be frozen; UI checks still apply */ }
  }
  function requireRole(need, what) {
    if (roleAllows(currentRole(), need)) return true;
    status(`Access control: ${what} needs the ${need} role (you are ${currentRole()}). `
      + 'Settings → Access Control to sign in.');
    return false;
  }
  function renderAccessControl() {
    const mount = $('#tab-accesscontrol');
    const users = getUsers();
    mount.innerHTML = viewHead('Access Control',
      'App-level sign-in for this computer: viewer (read-only), editor (edit/push), admin (raw/DDL/restore/users). This locks Store Manager here; the store token still governs the store itself.') + `
      <p class="hint">Signed in: <b>${esc(coreState.user ? coreState.user.name + ' (' + coreState.user.role + ')' : users.length ? 'nobody — viewer (read-only)' : 'not set up — full access')}</b>
      ${coreState.user ? '<button id="acSignOut">Sign out</button>' : ''}</p>
      <div class="addform"><strong>Sign in:</strong>
        <label>Name<input id="acName"></label>
        <label>PIN<input id="acPin" type="password" inputmode="numeric"></label>
        <button id="acSignIn" class="primary">Sign in</button></div>
      <div class="addform"><strong>${users.length ? 'Add user (admin only)' : 'Create the first admin user'}:</strong>
        <label>Name<input id="acNewName"></label>
        <label>Role<select id="acNewRole"><option>admin</option><option>editor</option><option>viewer</option></select></label>
        <label>PIN (4+ digits)<input id="acNewPin" type="password" inputmode="numeric"></label>
        <button id="acAdd" class="primary">Add user</button></div>
      ${users.length ? simpleTable(users.map(u => ({ name: u.name, role: u.role,
        created: u.created || '' })), ['name', 'role', 'created'])
        + '<div class="toolbar">' + users.map((u, i) =>
          `<button class="danger" data-ac-del="${i}">Delete ${esc(u.name)}</button>`).join('') + '</div>' : ''}
      <p class="hint">Forgot the admin PIN? Delete the app users in the program data (localStorage key zenx-app-users-v1) — store data is not affected.</p>`;
    const signOut = mount.querySelector('#acSignOut');
    if (signOut) signOut.onclick = () => { coreState.user = null; renderAccessControl(); status('Signed out — viewer (read-only).'); };
    mount.querySelector('#acSignIn').onclick = () => {
      const name = mount.querySelector('#acName').value.trim();
      const pin = mount.querySelector('#acPin').value;
      const u = getUsers().find(x => x.name.toLowerCase() === name.toLowerCase());
      if (!u || u.pinHash !== hashPin(pin, u.salt)) return status('Name or PIN not recognised.');
      coreState.user = { name: u.name, role: u.role };
      renderAccessControl(); status(`Signed in as ${u.name} (${u.role}).`);
    };
    mount.querySelector('#acAdd').onclick = () => {
      if (getUsers().length && !requireRole('admin', 'Adding users')) return;
      const name = mount.querySelector('#acNewName').value.trim();
      const pin = mount.querySelector('#acNewPin').value;
      if (!name || pin.length < 4) return status('Enter a name and a PIN of 4+ characters.');
      if (getUsers().some(u => u.name.toLowerCase() === name.toLowerCase()))
        return status('That name already exists.');
      const salt = Math.random().toString(36).slice(2, 10);
      const list = [...getUsers(), { name, role: mount.querySelector('#acNewRole').value,
        salt, pinHash: hashPin(pin, salt), created: new Date().toISOString().slice(0, 10) }];
      setUsers(list);
      if (!coreState.user) coreState.user = { name, role: list[list.length - 1].role };
      renderAccessControl(); status(`User ${name} added.`);
    };
    mount.querySelectorAll('[data-ac-del]').forEach(b => b.onclick = () => {
      if (!requireRole('admin', 'Deleting users')) return;
      const list = getUsers();
      const gone = list.splice(+b.dataset.acDel, 1)[0];
      setUsers(list);
      if (coreState.user && gone && coreState.user.name === gone.name) coreState.user = null;
      renderAccessControl(); status('User deleted.');
    });
  }
  // ----- WYSIWYG editor (contenteditable + toolbar, HTML source toggle) -----
  function wysiwygHtml(id, value) {
    return `<div class="wysiwyg"><div class="toolbar wysi-tools">
      ${[['bold', 'B'], ['italic', 'I'], ['underline', 'U'], ['insertUnorderedList', '• List'],
         ['insertOrderedList', '1. List'], ['createLink', 'Link'], ['removeFormat', 'Clear format']]
        .map(([cmd, label]) => `<button type="button" data-wysi="${cmd}" data-wysi-for="${id}">${label}</button>`).join('')}
      <button type="button" data-wysi-src="${id}">HTML source</button></div>
      <div id="${id}" class="wysi-body" contenteditable="true">${value || ''}</div>
      <textarea id="${id}-src" class="code" hidden>${esc(value || '')}</textarea></div>`;
  }
  function wireWysiwyg(root) {
    root.querySelectorAll('[data-wysi]').forEach(b => b.onclick = () => {
      const cmd = b.dataset.wysi;
      if (cmd === 'createLink') {
        const url = prompt('Link URL (https://…):');
        if (!url) return;
        document.execCommand('createLink', false, url);
      } else document.execCommand(cmd, false, null);
    });
    root.querySelectorAll('[data-wysi-src]').forEach(b => b.onclick = () => {
      const body = root.querySelector('#' + b.dataset.wysiSrc);
      const src = root.querySelector('#' + b.dataset.wysiSrc + '-src');
      if (src.hidden) { src.value = body.innerHTML; src.hidden = false; body.hidden = true; }
      else { body.innerHTML = src.value; src.hidden = true; body.hidden = false; }
    });
  }
  function wysiwygValue(root, id) {
    const body = root.querySelector('#' + id);
    const src = root.querySelector('#' + id + '-src');
    return src && !src.hidden ? src.value : (body ? body.innerHTML : '');
  }
  // ----- generic dialog -----
  function openDialog(title, html) {
    let dlg = $('#coreDialog');
    if (!dlg) {
      dlg = document.createElement('dialog');
      dlg.id = 'coreDialog';
      dlg.innerHTML = '<div class="lic-body"><div class="toolbar"><strong id="coreDialogTitle"></strong>'
        + '<span style="flex:1"></span><button id="coreDialogClose">Close</button></div>'
        + '<div id="coreDialogBody"></div></div>';
      document.body.appendChild(dlg);
      dlg.querySelector('#coreDialogClose').onclick = () => dlg.close();
    }
    dlg.querySelector('#coreDialogTitle').textContent = title;
    const body = dlg.querySelector('#coreDialogBody');
    body.innerHTML = html;
    if (!dlg.open) dlg.showModal();
    return body;
  }
  // ----- add / delete product -----
  async function addProductFlow() {
    if (!requireRole('editor', 'Adding a product')) return;
    const body = openDialog('Add product', `
      <div class="addform" style="flex-direction:column;align-items:stretch">
      <label>Name<input id="apName" style="width:100%"></label>
      <label>Model / SKU<input id="apModel"></label>
      <label>Price $<input id="apPrice" type="number" step="0.01" min="0" value="0">
        Gross (incl. tax %) <input id="apTax" type="number" step="0.01" value="${esc(prefs().grossTaxPct || 7)}" style="width:70px">
        <span id="apGross" class="muted"></span></label>
      <label>Quantity<input id="apQty" type="number" step="any" value="0">
        Weight<input id="apWeight" type="number" step="0.01" value="0"></label>
      <label>Manufacturer<select id="apMan"><option value="0">— none —</option>
        ${state.manufacturers.map(m => `<option value="${m.id}">${esc(m.name)}</option>`).join('')}</select></label>
      <label>Category<select id="apCat"><option value="0">— none —</option>
        ${state.categories.map(c => `<option value="${c.id}">${esc(c.path || c.name)}</option>`).join('')}</select></label>
      <label>Barcode<input id="apBarcode"> Image path<input id="apImage"></label>
      <label><input type="checkbox" id="apStatus" checked> Active
        <select id="apFree"><option value="0">Normal shipping</option><option value="1">Always free shipping</option><option value="2">Special shipping</option><option value="3">Never free shipping</option></select>
        <input type="checkbox" id="apCall"> Call for price
        <input type="checkbox" id="apVirtual"> Virtual/download</label>
      <label>Description (WYSIWYG)</label>${wysiwygHtml('apDesc', '')}
      <div class="toolbar"><button id="apCreate" class="primary">Create product</button></div>
      <p class="hint">Creates on the store right away${state.demo ? ' (demo: locally)' : ''}. Duplicate models are refused.</p></div>`);
    wireWysiwyg(body);
    const updGross = () => {
      body.querySelector('#apGross').textContent =
        '= ' + money(grossFromNet(coreNum(body.querySelector('#apPrice').value),
          coreNum(body.querySelector('#apTax').value))) + ' gross';
    };
    body.querySelector('#apPrice').oninput = updGross;
    body.querySelector('#apTax').oninput = updGross; updGross();
    body.querySelector('#apCreate').onclick = async () => {
      const item = { name: body.querySelector('#apName').value.trim(),
        model: body.querySelector('#apModel').value.trim(),
        price: coreNum(body.querySelector('#apPrice').value),
        quantity: coreNum(body.querySelector('#apQty').value),
        weight: coreNum(body.querySelector('#apWeight').value),
        manufacturer_id: +body.querySelector('#apMan').value,
        categories: +body.querySelector('#apCat').value ? [+body.querySelector('#apCat').value] : [],
        barcode: body.querySelector('#apBarcode').value.trim(),
        image: body.querySelector('#apImage').value.trim(),
        status: body.querySelector('#apStatus').checked ? 1 : 0,
        free_shipping: +body.querySelector('#apFree').value || 0,
        call_for_price: body.querySelector('#apCall').checked ? 1 : 0,
        virtual: body.querySelector('#apVirtual').checked ? 1 : 0,
        description: wysiwygValue(body, 'apDesc') };
      if (!item.name) return status('Give the new product a name first.');
      try {
        if (state.demo) {
          item.id = state.products.reduce((m, r) => Math.max(m, +r.id || 0), 0) + 1;
          const man = state.manufacturers.find(m => +m.id === item.manufacturer_id);
          state.products.push({ ...item, manufacturer: man ? man.name : '',
            categories: item.categories.join('|'), tax_class_id: 1,
            date_added: new Date().toISOString().slice(0, 10), last_modified: '' });
          demoSeed().productTexts[item.id] = [{ language_id: 1, name: item.name,
            description: item.description, url: '' }];
        } else {
          const r = await api32('create', { method: 'POST',
            body: { dataset: 'products', item } });
          item.id = r.id;
          await pullAll().catch(() => {});
        }
        $('#coreDialog').close();
        renderAll(); saveCache();
        status(`Product “${item.name}” created${item.id ? ' (id ' + item.id + ')' : ''}.`);
        notify('Product created', item.name);
      } catch (e) { status('Add product failed: ' + e.message); }
    };
  }
  async function deleteProductsFlow(rows) {
    if (!requireRole('editor', 'Deleting products')) return;
    const sel = rows && rows.length ? rows : selectedProducts();
    if (!sel.length) return status('Tick at least one product to delete (or click one first).');
    const names = sel.slice(0, 8).map(p => p.model || p.name).join(', ');
    if (!confirm(`Delete ${sel.length} product(s)${state.demo ? ' from demo data' : ' from the store'}?\n${names}${sel.length > 8 ? '…' : ''}\n\nDescriptions, categories, attributes, specials and quantity discounts go too. Past orders keep their lines. This cannot be undone.`)) return;
    try {
      if (!state.demo) {
        const r = await api32('delete', { method: 'POST',
          body: { dataset: 'products', ids: sel.map(p => +p.id) } });
        if (r.errors && r.errors.length) return status('Delete failed: ' + r.errors.slice(0, 3).join('; '));
      }
      const ids = new Set(sel.map(p => String(p.id)));
      state.products = state.products.filter(p => !ids.has(String(p.id)));
      state.attributes = state.attributes.filter(a => !ids.has(String(a.products_id)));
      ids.forEach(id => state.changed.delete(id));
      if (ids.has(String(state.selectedProductId))) state.selectedProductId = null;
      renderAll(); saveCache();
      status(`Deleted ${sel.length} product(s).`);
    } catch (e) { status('Delete failed: ' + e.message); }
  }
  // ----- category detail: description/meta/image upload, all languages -----
  async function categoryDetailFlow(cat) {
    const target = cat || state.categories.find(c => String(c.id) === String(treeSelected));
    if (!target) return status('Pick a category in the tree first.');
    let detail;
    try {
      if (state.demo) {
        const seed = demoSeed();
        detail = seed.categoryTexts[target.id] || {
          id: target.id, parent_id: target.parent_id, sort_order: target.sort_order,
          status: target.status, image: target.image || '',
          languages: [{ id: 1, name: 'English', code: 'en' }, { id: 2, name: 'Español', code: 'es' }],
          texts: [{ language_id: 1, name: target.name, description: '' }],
          meta: [{ language_id: 1, title: '', keywords: '', description: '' }] };
      } else detail = await api32('category_detail', { query: { id: target.id } });
    } catch (e) { return status('Category detail failed: ' + e.message); }
    const langs = detail.languages && detail.languages.length ? detail.languages
      : [{ id: 1, name: 'Default', code: '' }];
    const textFor = lid => (detail.texts || []).find(t => +t.language_id === +lid) || {};
    const metaFor = lid => (detail.meta || []).find(t => +t.language_id === +lid) || {};
    const body = openDialog('Category: ' + (target.path || target.name), `
      <div class="addform">
        <label>Image path<input id="cdImage" value="${esc(detail.image || '')}" style="width:280px"></label>
        <button id="cdUpload">⬆ Upload category image…</button>
        <label>Sort<input id="cdSort" type="number" value="${esc(detail.sort_order || 0)}" style="width:80px"></label>
        <label><input type="checkbox" id="cdStatus" ${+detail.status ? 'checked' : ''}> Active</label>
      </div>
      <p class="hint">Category picture filenames are shared — an upload with an existing name is saved under a new distinct name, never over another category's picture.</p>
      ${langs.map(l => `<fieldset><legend>${esc(l.name)}${l.code ? ' (' + esc(l.code) + ')' : ''}</legend>
        <label class="insp-field">Name<input id="cdName-${l.id}" value="${esc(textFor(l.id).name || '')}"></label>
        <label>Description (WYSIWYG)</label>${wysiwygHtml('cdDesc-' + l.id, textFor(l.id).description || '')}
        <label class="insp-field">Meta title<input id="cdMetaTitle-${l.id}" value="${esc(metaFor(l.id).title || '')}"></label>
        <label class="insp-field">Meta keywords<input id="cdMetaKw-${l.id}" value="${esc(metaFor(l.id).keywords || '')}"></label>
        <label class="insp-field">Meta description<input id="cdMetaDesc-${l.id}" value="${esc(metaFor(l.id).description || '')}"></label>
      </fieldset>`).join('')}
      <div class="toolbar"><button id="cdSave" class="primary">Save category</button></div>`);
    wireWysiwyg(body);
    body.querySelector('#cdUpload').onclick = async () => {
      if (!requireRole('editor', 'Uploading a category image')) return;
      try {
        const f = await window.zenx.openImage();
        if (!f) return;
        if (state.demo) {
          const demoName = window.ZenxHelpers
            ? ZenxHelpers.webpUploadFilename(f.name, prefs().convertWebpToJpg) : f.name;
          body.querySelector('#cdImage').value = 'categories/' + demoName;
          return status('Demo: image path set to categories/' + demoName + (demoName !== f.name ? ' (WebP/AVIF converted to JPG)' : '') + ' — Save category to keep it.');
        }
        const r = await api32('upload_media', { method: 'POST', body: {
          filename: f.name, content_base64: f.contentBase64,
          subdir: 'categories', category_id: +target.id,
          ...ZenxHelpers.imageResizeRequest(prefs(), 'categories') } });
        body.querySelector('#cdImage').value = r.path;
        target.image = r.path;
        status('Category image uploaded: ' + r.path + (r.converted_from_webp ? ' (WebP converted to JPG)' : r.converted_from_avif ? ' (AVIF converted to JPG)' : '')
          + (r.resized ? ` Resized to ${r.width}×${r.height}.` : ''));
      } catch (e) { status('Upload failed: ' + e.message); }
    };
    body.querySelector('#cdSave').onclick = async () => {
      if (!requireRole('editor', 'Saving a category')) return;
      const payload = { id: +target.id,
        image: body.querySelector('#cdImage').value.trim(),
        sort_order: +body.querySelector('#cdSort').value || 0,
        status: body.querySelector('#cdStatus').checked ? 1 : 0,
        texts: langs.map(l => ({ language_id: l.id,
          name: body.querySelector('#cdName-' + l.id).value.trim(),
          description: wysiwygValue(body, 'cdDesc-' + l.id) })),
        meta: langs.map(l => ({ language_id: l.id,
          title: body.querySelector('#cdMetaTitle-' + l.id).value.trim(),
          keywords: body.querySelector('#cdMetaKw-' + l.id).value.trim(),
          description: body.querySelector('#cdMetaDesc-' + l.id).value.trim() })) };
      try {
        if (state.demo) {
          demoSeed().categoryTexts[target.id] = { ...detail, ...payload, languages: langs };
          const main = payload.texts[0];
          if (main && main.name) target.name = main.name;
          target.image = payload.image; target.status = payload.status;
          target.sort_order = payload.sort_order;
        } else await api32('category_save', { method: 'POST', body: payload });
        $('#coreDialog').close();
        renderAll(); saveCache();
        status('Category saved.');
      } catch (e) { status('Save category failed: ' + e.message); }
    };
  }
  // ----- product text (multilingual + WYSIWYG) -----
  async function productTextFlow(p) {
    const prod = p || selectedProduct();
    if (!prod) return status('Click a product first.');
    let detail;
    try {
      if (state.demo) {
        detail = { languages: [{ id: 1, name: 'English', code: 'en' },
            { id: 2, name: 'Español', code: 'es' }],
          texts: demoSeed().productTexts[prod.id]
            || [{ language_id: 1, name: prod.name, description: '', url: '' }],
          meta: [] };
      } else detail = await api32('product_text', { query: { id: prod.id } });
    } catch (e) { return status('Product text failed: ' + e.message); }
    const langs = detail.languages && detail.languages.length ? detail.languages
      : [{ id: 1, name: 'Default', code: '' }];
    const textFor = lid => (detail.texts || []).find(t => +t.language_id === +lid) || {};
    const metaFor = lid => (detail.meta || []).find(t => +t.language_id === +lid) || {};
    const body = openDialog('Product text: ' + (prod.model || prod.name), `
      ${langs.map(l => `<fieldset><legend>${esc(l.name)}${l.code ? ' (' + esc(l.code) + ')' : ''}</legend>
        <label class="insp-field">Name<input id="ptName-${l.id}" value="${esc(textFor(l.id).name || '')}"></label>
        <label>Description (WYSIWYG)</label>${wysiwygHtml('ptDesc-' + l.id, textFor(l.id).description || '')}
        <label class="insp-field">URL<input id="ptUrl-${l.id}" value="${esc(textFor(l.id).url || '')}"></label>
        <label class="insp-field">Meta title<input id="ptMetaTitle-${l.id}" value="${esc(metaFor(l.id).title || '')}"></label>
        <label class="insp-field">Meta keywords<input id="ptMetaKw-${l.id}" value="${esc(metaFor(l.id).keywords || '')}"></label>
        <label class="insp-field">Meta description<input id="ptMetaDesc-${l.id}" value="${esc(metaFor(l.id).description || '')}"></label>
      </fieldset>`).join('')}
      <div class="toolbar"><button id="ptSave" class="primary">Save product text</button></div>`);
    wireWysiwyg(body);
    body.querySelector('#ptSave').onclick = async () => {
      if (!requireRole('editor', 'Saving product text')) return;
      const payload = { id: +prod.id, action: 'save',
        texts: langs.map(l => ({ language_id: l.id,
          name: body.querySelector('#ptName-' + l.id).value.trim(),
          description: wysiwygValue(body, 'ptDesc-' + l.id),
          url: body.querySelector('#ptUrl-' + l.id).value.trim() })),
        meta: langs.map(l => ({ language_id: l.id,
          title: body.querySelector('#ptMetaTitle-' + l.id).value.trim(),
          keywords: body.querySelector('#ptMetaKw-' + l.id).value.trim(),
          description: body.querySelector('#ptMetaDesc-' + l.id).value.trim() })) };
      try {
        if (state.demo) {
          demoSeed().productTexts[prod.id] = payload.texts;
          if (payload.texts[0] && payload.texts[0].name) prod.name = payload.texts[0].name;
        } else await api32('product_text', { method: 'POST', body: payload });
        $('#coreDialog').close();
        renderAll(); saveCache();
        status('Product text saved.');
      } catch (e) { status('Save product text failed: ' + e.message); }
    };
  }
  // ----- customer detail dialog -----
  async function customerDetailFlow(cust) {
    const sel = cust || (grids.customers ? selectedRows(grids.customers)[0] : null);
    if (!sel) return status('Tick a customer first.');
    let detail;
    try {
      if (state.demo) {
        const seed = demoSeed();
        detail = seed.addresses[sel.id] || {
          customer: { customers_firstname: sel.firstname, customers_lastname: sel.lastname,
            customers_email_address: sel.email, customers_telephone: sel.telephone || '',
            customers_newsletter: sel.newsletter || 0, customers_group_pricing: 0,
            customers_default_address_id: 1 },
          addresses: [{ address_book_id: 1, entry_firstname: sel.firstname,
            entry_lastname: sel.lastname, entry_company: '', entry_street_address: '7105 US-19',
            entry_suburb: '', entry_city: 'New Port Richey', entry_postcode: '34652',
            entry_state: 'FL', entry_country_id: 223, entry_zone_id: 0 }],
          orders: state.orders.filter(o => o.email === sel.email)
            .map(o => ({ id: o.id, date: o.date, status_id: o.status_id, total: o.total,
              currency: o.currency || 'USD', payment_method: o.payment_method || '' })),
          groups: seed.groups };
      } else detail = await api32('customer_detail', { query: { id: sel.id } });
    } catch (e) { return status('Customer detail failed: ' + e.message); }
    const c = detail.customer || {};
    const groups = detail.groups || [];
    const addrHtml = (a, i) => `<fieldset><legend>Address ${i + 1}${+a.address_book_id === +c.customers_default_address_id ? ' (default)' : ''}</legend>
      <input type="hidden" data-addr-id="${i}" value="${esc(a.address_book_id || '')}">
      <div class="addform">
      <label>First<input data-addr="entry_firstname" data-i="${i}" value="${esc(a.entry_firstname || '')}"></label>
      <label>Last<input data-addr="entry_lastname" data-i="${i}" value="${esc(a.entry_lastname || '')}"></label>
      <label>Company<input data-addr="entry_company" data-i="${i}" value="${esc(a.entry_company || '')}"></label>
      <label>Street<input data-addr="entry_street_address" data-i="${i}" value="${esc(a.entry_street_address || '')}" style="width:240px"></label>
      <label>Suburb<input data-addr="entry_suburb" data-i="${i}" value="${esc(a.entry_suburb || '')}"></label>
      <label>City<input data-addr="entry_city" data-i="${i}" value="${esc(a.entry_city || '')}"></label>
      <label>State<input data-addr="entry_state" data-i="${i}" value="${esc(a.entry_state || '')}" style="width:70px"></label>
      <label>Postcode<input data-addr="entry_postcode" data-i="${i}" value="${esc(a.entry_postcode || '')}" style="width:90px"></label>
      <label>Country ID<input data-addr="entry_country_id" data-i="${i}" type="number" value="${esc(a.entry_country_id || 0)}" style="width:80px"></label>
      <label><input type="checkbox" data-addr-default="${i}" ${+a.address_book_id === +c.customers_default_address_id ? 'checked' : ''}> Default</label>
      <label><input type="checkbox" data-addr-delete="${i}"> Delete</label>
      </div></fieldset>`;
    const body = openDialog(`Customer #${sel.id}: ${sel.firstname || ''} ${sel.lastname || ''}`, `
      <div class="addform">
        <label>First name<input id="cuFirst" value="${esc(c.customers_firstname || sel.firstname || '')}"></label>
        <label>Last name<input id="cuLast" value="${esc(c.customers_lastname || sel.lastname || '')}"></label>
        <label>Email<input id="cuEmail" type="email" value="${esc(c.customers_email_address || sel.email || '')}" style="width:240px"></label>
        <label>Telephone<input id="cuPhone" value="${esc(c.customers_telephone || '')}"></label>
        <label>Group pricing<select id="cuGroup"><option value="0">— none —</option>
          ${groups.map(g => `<option value="${g.id}" ${+g.id === +c.customers_group_pricing ? 'selected' : ''}>${esc(g.name)} (${esc(g.percentage)}%)</option>`).join('')}</select></label>
        <label><input type="checkbox" id="cuNews" ${+c.customers_newsletter ? 'checked' : ''}> Newsletter</label>
      </div>
      <div id="cuAddresses">${(detail.addresses || []).map(addrHtml).join('') || '<p class="muted">No addresses.</p>'}</div>
      <div class="toolbar"><button id="cuAddAddr">＋ Add address</button>
        <button id="cuSave" class="primary">Save customer</button>
        <button id="cuEmailBtn">✉ Email customer…</button>
        <button id="cuDelete" class="danger">Delete customer</button></div>
      <h3>Orders (${(detail.orders || []).length})</h3>
      ${simpleTable((detail.orders || []).map(o => ({ id: o.id, date: o.date,
        status_id: o.status_id, total: money(o.total), payment: o.payment_method })),
        ['id', 'date', 'status_id', 'total', 'payment'])}`);
    let addrCount = (detail.addresses || []).length;
    body.querySelector('#cuAddAddr').onclick = () => {
      const host = body.querySelector('#cuAddresses');
      const div = document.createElement('div');
      div.innerHTML = addrHtml({ address_book_id: '', entry_firstname: sel.firstname || '',
        entry_lastname: sel.lastname || '' }, addrCount++);
      host.appendChild(div.firstElementChild);
    };
    body.querySelector('#cuSave').onclick = async () => {
      if (!requireRole('editor', 'Saving a customer')) return;
      const addresses = [];
      body.querySelectorAll('[data-addr-id]').forEach(inp => {
        const i = inp.dataset.addrId;
        const a = { address_book_id: +inp.value || 0 };
        body.querySelectorAll(`[data-addr][data-i="${i}"]`).forEach(f => {
          a[f.dataset.addr] = f.dataset.addr === 'entry_country_id' ? +f.value || 0 : f.value.trim();
        });
        const def = body.querySelector(`[data-addr-default="${i}"]`);
        const del = body.querySelector(`[data-addr-delete="${i}"]`);
        a.default = !!(def && def.checked);
        a.delete = !!(del && del.checked);
        addresses.push(a);
      });
      const payload = { id: +sel.id,
        firstname: body.querySelector('#cuFirst').value.trim(),
        lastname: body.querySelector('#cuLast').value.trim(),
        email: body.querySelector('#cuEmail').value.trim(),
        telephone: body.querySelector('#cuPhone').value.trim(),
        newsletter: body.querySelector('#cuNews').checked ? 1 : 0,
        group_pricing: +body.querySelector('#cuGroup').value,
        addresses };
      try {
        if (state.demo) {
          Object.assign(sel, { firstname: payload.firstname, lastname: payload.lastname,
            email: payload.email, telephone: payload.telephone, newsletter: payload.newsletter });
          demoSeed().addresses[sel.id] = { customer: { ...c,
            customers_firstname: payload.firstname, customers_lastname: payload.lastname,
            customers_email_address: payload.email, customers_telephone: payload.telephone,
            customers_newsletter: payload.newsletter,
            customers_group_pricing: payload.group_pricing },
            addresses: addresses.filter(a => !a.delete)
              .map((a, i) => ({ ...a, address_book_id: a.address_book_id || 100 + i })),
            orders: detail.orders, groups };
        } else await api32('customer_save', { method: 'POST', body: payload });
        $('#coreDialog').close();
        renderAll(); saveCache();
        status('Customer saved.');
      } catch (e) { status('Save customer failed: ' + e.message); }
    };
    body.querySelector('#cuEmailBtn').onclick = async () => {
      if (!requireRole('editor', 'Emailing a customer')) return;
      const subject = prompt('Email subject:');
      if (!subject) return;
      const text = prompt('Message:');
      if (!text) return;
      try {
        if (state.demo) status(`Demo: email to ${sel.email} would be sent (“${subject}”).`);
        else {
          await api32('customer_email', { method: 'POST',
            body: { id: +sel.id, subject, body: text } });
          status('Email sent to ' + sel.email + '.');
        }
      } catch (e) { status('Email failed: ' + e.message); }
    };
    body.querySelector('#cuDelete').onclick = async () => {
      if (!requireRole('editor', 'Deleting a customer')) return;
      if (!confirm(`Delete customer ${sel.firstname} ${sel.lastname} <${sel.email}>? Customers with orders are refused by the store.`)) return;
      try {
        if (!state.demo) {
          const r = await api32('delete', { method: 'POST',
            body: { dataset: 'customers', ids: [+sel.id] } });
          if (r.errors && r.errors.length) return status('Delete failed: ' + r.errors.join('; '));
        }
        state.customers = state.customers.filter(x => String(x.id) !== String(sel.id));
        $('#coreDialog').close();
        renderAll(); saveCache();
        status('Customer deleted.');
      } catch (e) { status('Delete failed: ' + e.message); }
    };
  }
  async function deleteCustomersFlow() {
    if (!requireRole('editor', 'Deleting customers')) return;
    const sel = grids.customers ? selectedRows(grids.customers) : [];
    if (!sel.length) return status('Tick at least one customer first.');
    if (!confirm(`Delete ${sel.length} customer(s)? Customers with orders are refused.`)) return;
    try {
      if (!state.demo) {
        const r = await api32('delete', { method: 'POST',
          body: { dataset: 'customers', ids: sel.map(c => +c.id) } });
        if (r.errors && r.errors.length) return status('Delete: ' + r.errors.slice(0, 3).join('; '));
      }
      const ids = new Set(sel.map(c => String(c.id)));
      state.customers = state.customers.filter(c => !ids.has(String(c.id)));
      renderAll(); saveCache();
      status(`Deleted ${sel.length} customer(s).`);
    } catch (e) { status('Delete failed: ' + e.message); }
  }
  // ----- add attribute + extended attribute editor -----
  async function addAttributeFlow() {
    if (!requireRole('editor', 'Adding an attribute')) return;
    const prod = selectedProduct();
    const body = openDialog('Add attribute', `
      <div class="addform" style="flex-direction:column;align-items:stretch">
      <label>Product<select id="aaProduct">${state.products.slice(0, 2000).map(p =>
        `<option value="${p.id}" ${prod && +p.id === +prod.id ? 'selected' : ''}>${esc(p.model)} — ${esc(p.name)}</option>`).join('')}</select></label>
      <label>Option<select id="aaOption">${state.options.map(o =>
        `<option value="${o.id}">${esc(o.name)}</option>`).join('')}</select></label>
      <label>Value<select id="aaValue"></select></label>
      <label>Price adjustment <select id="aaPrefix"><option>+</option><option>-</option></select>
        <input id="aaPrice" type="number" step="0.01" min="0" value="0">
        Weight <select id="aaWPrefix"><option>+</option><option>-</option></select>
        <input id="aaWeight" type="number" step="0.01" min="0" value="0"></label>
      <label>One-time price $<input id="aaOnetime" type="number" step="0.01" min="0" value="0">
        Sort<input id="aaSort" type="number" value="0" style="width:80px"></label>
      <label><input type="checkbox" id="aaFree"> Free when product is free
        <input type="checkbox" id="aaDiscounted" checked> Discounted with product
        <input type="checkbox" id="aaBase" checked> Included in base price</label>
      <label>Attribute image path<input id="aaImage"></label>
      <label>Download filename (downloadable)<input id="aaDlFile">
        Max days<input id="aaDlDays" type="number" value="0" style="width:80px">
        Max downloads<input id="aaDlCount" type="number" value="0" style="width:80px"></label>
      <div class="toolbar"><button id="aaCreate" class="primary">Add attribute</button></div>
      <p class="hint">The value is linked to the option automatically if it was not already.</p></div>`);
    const fillValues = () => {
      const oid = body.querySelector('#aaOption').value;
      const vals = state.option_values.filter(v => String(v.option_id) === String(oid));
      body.querySelector('#aaValue').innerHTML = vals.length
        ? vals.map(v => `<option value="${v.id}">${esc(v.name)}</option>`).join('')
        : '<option value="">— no values linked to this option —</option>';
    };
    body.querySelector('#aaOption').onchange = fillValues; fillValues();
    body.querySelector('#aaCreate').onclick = async () => {
      const item = { products_id: +body.querySelector('#aaProduct').value,
        options_id: +body.querySelector('#aaOption').value,
        options_values_id: +body.querySelector('#aaValue').value,
        price: coreNum(body.querySelector('#aaPrice').value),
        prefix: body.querySelector('#aaPrefix').value,
        weight: coreNum(body.querySelector('#aaWeight').value),
        weight_prefix: body.querySelector('#aaWPrefix').value,
        onetime_price: coreNum(body.querySelector('#aaOnetime').value),
        sort_order: +body.querySelector('#aaSort').value || 0,
        is_free: body.querySelector('#aaFree').checked ? 1 : 0,
        discounted: body.querySelector('#aaDiscounted').checked ? 1 : 0,
        base_included: body.querySelector('#aaBase').checked ? 1 : 0,
        image: body.querySelector('#aaImage').value.trim(),
        download_filename: body.querySelector('#aaDlFile').value.trim(),
        download_maxdays: +body.querySelector('#aaDlDays').value || 0,
        download_maxcount: +body.querySelector('#aaDlCount').value || 0 };
      if (!item.options_values_id) return status('Pick a value first (add one under Option Values).');
      try {
        if (state.demo) {
          const p = state.products.find(x => +x.id === item.products_id);
          const o = state.options.find(x => +x.id === item.options_id);
          const v = state.option_values.find(x => +x.id === item.options_values_id);
          if (state.attributes.some(a => +a.products_id === item.products_id
              && String(a.option) === (o && o.name) && String(a.value) === (v && v.name)))
            return status('That product already has this option value.');
          state.attributes.push({ id: state.attributes.reduce((m, r) => Math.max(m, +r.id || 0), 0) + 1,
            products_id: item.products_id, model: p ? p.model : '', option: o ? o.name : '',
            value: v ? v.name : '', price: item.price, prefix: item.prefix,
            weight: item.weight, weight_prefix: item.weight_prefix, sort_order: item.sort_order,
            options_id: item.options_id, options_values_id: item.options_values_id });
        } else {
          await api32('create', { method: 'POST', body: { dataset: 'attributes', item } });
          state.attributes = await pullPaged('attributes', 'attributes').catch(() => state.attributes);
        }
        $('#coreDialog').close();
        renderAll(); saveCache();
        status('Attribute added.');
      } catch (e) { status('Add attribute failed: ' + e.message); }
    };
  }
  async function attributeDetailFlow(attr) {
    const sel = attr || (grids.attributes ? selectedRows(grids.attributes)[0] : null);
    if (!sel) return status('Tick an attribute first.');
    let detail = { row: {}, download: null, columns: [], stock_table: null };
    try {
      if (!state.demo) detail = await api32('attribute_detail', { query: { id: sel.id } });
    } catch (e) { return status('Attribute detail failed: ' + e.message); }
    const r = detail.row || {};
    const dl = detail.download || {};
    const body = openDialog(`Attribute #${sel.id}: ${sel.option || ''} ${sel.value || ''}`, `
      <div class="addform">
        <label>Price <select id="adPrefix"><option ${sel.prefix !== '-' ? 'selected' : ''}>+</option><option ${sel.prefix === '-' ? 'selected' : ''}>-</option></select>
          <input id="adPrice" type="number" step="0.01" min="0" value="${esc(sel.price || 0)}"></label>
        <label>Weight <select id="adWPrefix"><option ${sel.weight_prefix !== '-' ? 'selected' : ''}>+</option><option ${sel.weight_prefix === '-' ? 'selected' : ''}>-</option></select>
          <input id="adWeight" type="number" step="0.01" min="0" value="${esc(sel.weight || 0)}"></label>
        <label>One-time $<input id="adOnetime" type="number" step="0.01" min="0" value="${esc(r.attributes_price_onetime || 0)}"></label>
        <label>Sort<input id="adSort" type="number" value="${esc(sel.sort_order || 0)}" style="width:80px"></label>
        <label><input type="checkbox" id="adFree" ${+r.product_attribute_is_free ? 'checked' : ''}> Free
          <input type="checkbox" id="adDiscounted" ${r.attributes_discounted === undefined || +r.attributes_discounted ? 'checked' : ''}> Discounted
          <input type="checkbox" id="adBase" ${r.attributes_price_base_included === undefined || +r.attributes_price_base_included ? 'checked' : ''}> Base included</label>
        <label>Attribute image<input id="adImage" value="${esc(r.attributes_image || '')}">
          <button id="adUpload">⬆ Upload…</button></label>
      </div>
      <fieldset><legend>Downloadable</legend><div class="addform">
        <label>Filename<input id="adDlFile" value="${esc(dl.products_attributes_filename || '')}"></label>
        <label>Max days<input id="adDlDays" type="number" value="${esc(dl.products_attributes_maxdays || 0)}" style="width:80px"></label>
        <label>Max downloads<input id="adDlCount" type="number" value="${esc(dl.products_attributes_maxcount || 0)}" style="width:80px"></label>
      </div><p class="hint">Blank filename removes the download.</p></fieldset>
      <fieldset><legend>Variant stock</legend><div id="adStock"><p class="muted">Loading…</p></div></fieldset>
      ${detail.columns && detail.columns.length
        ? '<p class="hint">Attribute columns on this store: ' + esc(detail.columns.join(', ')) + '</p>' : ''}
      <div class="toolbar"><button id="adSave" class="primary">Save attribute</button></div>`);
    // Variant stock pane
    (async () => {
      const host = body.querySelector('#adStock');
      if (state.demo) {
        host.innerHTML = '<p class="muted">Demo: no variant-stock table — product quantity applies. '
          + 'On a store with Stock by Attributes, per-variant quantities appear and save here.</p>';
        return;
      }
      try {
        const stock = await api32('attribute_stock', { query: { products_id: sel.products_id } });
        if (!stock.available) { host.innerHTML = '<p class="muted">' + esc(stock.note || '') + '</p>'; return; }
        host.innerHTML = simpleTable(stock.items || [])
          + `<div class="addform"><label>Variant key (attribute ids)<input id="adStockKey" placeholder="e.g. ${esc(sel.id)}"></label>
             <label>Quantity<input id="adStockQty" type="number" step="any" value="0"></label>
             <button id="adStockSave">Save variant stock</button></div>`;
        host.querySelector('#adStockSave').onclick = async () => {
          if (!requireRole('editor', 'Saving variant stock')) return;
          try {
            await api32('attribute_stock', { method: 'POST', body: { action: 'save',
              products_id: +sel.products_id,
              stock_attributes: host.querySelector('#adStockKey').value.trim(),
              quantity: coreNum(host.querySelector('#adStockQty').value) } });
            status('Variant stock saved.');
          } catch (e) { status('Variant stock failed: ' + e.message); }
        };
      } catch (e) { host.innerHTML = '<p class="muted">' + esc(e.message) + '</p>'; }
    })();
    body.querySelector('#adUpload').onclick = async () => {
      if (!requireRole('editor', 'Uploading an attribute image')) return;
      try {
        const f = await window.zenx.openImage();
        if (!f) return;
        if (state.demo) {
          const demoName = window.ZenxHelpers
            ? ZenxHelpers.webpUploadFilename(f.name, prefs().convertWebpToJpg) : f.name;
          body.querySelector('#adImage').value = 'attributes/' + demoName;
          return status('Demo: image path set to attributes/' + demoName
            + (demoName !== f.name ? ' (WebP/AVIF converted to JPG)' : '') + ' — Save attribute to keep it.');
        }
        const up = await api32('upload_media', { method: 'POST', body: {
          filename: f.name, content_base64: f.contentBase64,
          subdir: 'attributes', attribute_id: +sel.id,
          ...ZenxHelpers.imageResizeRequest(prefs(), 'attributes') } });
        body.querySelector('#adImage').value = up.path;
        status('Attribute image uploaded: ' + up.path + (up.converted_from_webp ? ' (WebP converted to JPG)' : up.converted_from_avif ? ' (AVIF converted to JPG)' : '')
          + (up.resized ? ` Resized to ${up.width}×${up.height}.` : ''));
      } catch (e) { status('Upload failed: ' + e.message); }
    };
    body.querySelector('#adSave').onclick = async () => {
      if (!requireRole('editor', 'Saving an attribute')) return;
      const payload = { id: +sel.id,
        price: coreNum(body.querySelector('#adPrice').value),
        prefix: body.querySelector('#adPrefix').value,
        weight: coreNum(body.querySelector('#adWeight').value),
        weight_prefix: body.querySelector('#adWPrefix').value,
        onetime_price: coreNum(body.querySelector('#adOnetime').value),
        sort_order: +body.querySelector('#adSort').value || 0,
        is_free: body.querySelector('#adFree').checked ? 1 : 0,
        discounted: body.querySelector('#adDiscounted').checked ? 1 : 0,
        base_included: body.querySelector('#adBase').checked ? 1 : 0,
        image: body.querySelector('#adImage').value.trim(),
        download_filename: body.querySelector('#adDlFile').value.trim(),
        download_maxdays: +body.querySelector('#adDlDays').value || 0,
        download_maxcount: +body.querySelector('#adDlCount').value || 0 };
      try {
        if (state.demo) Object.assign(sel, { price: payload.price, prefix: payload.prefix,
          weight: payload.weight, weight_prefix: payload.weight_prefix,
          sort_order: payload.sort_order });
        else await api32('attribute_save', { method: 'POST', body: payload });
        $('#coreDialog').close();
        renderAll(); saveCache();
        status('Attribute saved.');
      } catch (e) { status('Save attribute failed: ' + e.message); }
    };
  }
  // ----- Price Manager (qty discounts + group pricing + gross) -----
  async function loadPriceManager() {
    if (state.demo) {
      coreState.qtyDiscounts = demoSeed().qtyDiscounts;
      coreState.groups = demoSeed().groups;
      return;
    }
    const r = await api32('qty_discounts');
    coreState.qtyDiscounts = r.items || [];
    coreState.groups = r.groups || [];
    coreState.qtyAvailable = r.available !== false;
    coreState.qtyNote = r.note || '';
  }
  async function renderPriceManager() {
    const mount = $('#tab-pricemanager');
    mount.innerHTML = viewHead('Price Manager',
      'Quantity-break discounts, group pricing percentages, specials and gross (tax-inclusive) prices.') +
      '<p class="muted">Loading…</p>';
    try { await loadPriceManager(); }
    catch (e) { mount.innerHTML = viewHead('Price Manager', '') + '<p class="muted">' + esc(e.message) + '</p>'; return; }
    const prod = selectedProduct();
    const discounts = coreState.qtyDiscounts || [];
    const nameOf = pid => { const p = state.products.find(x => +x.id === +pid);
      return p ? (p.model + ' — ' + p.name) : ('#' + pid); };
    mount.innerHTML = viewHead('Price Manager',
      'Quantity-break discounts, group pricing percentages, specials and gross (tax-inclusive) prices.') + `
      ${coreState.qtyAvailable === false ? '<p class="warn">' + esc(coreState.qtyNote) + '</p>' : ''}
      <h3>Quantity discounts</h3>
      <div class="addform">
        <label>Product<select id="pmProduct">${state.products.slice(0, 2000).map(p =>
          `<option value="${p.id}" ${prod && +p.id === +prod.id ? 'selected' : ''}>${esc(p.model)} — ${esc(p.name)} (${money(p.price)})</option>`).join('')}</select></label>
        <label>Buy qty<input id="pmQty" type="number" step="any" min="0" value="6" style="width:90px"></label>
        <label>Unit price $<input id="pmPrice" type="number" step="0.01" min="0" value="0"></label>
        <label>or % off<input id="pmPct" type="number" step="0.01" placeholder="10" style="width:80px"></label>
        <button id="pmAdd" class="primary">＋ Add quantity break</button>
      </div>
      <div class="gridwrap"><table><thead><tr><th>Product</th><th>Buy qty</th><th>Unit price</th><th>Gross</th><th></th></tr></thead>
      <tbody>${discounts.map(d => { const p = state.products.find(x => +x.id === +d.products_id);
        return `<tr><td>${esc(nameOf(d.products_id))}</td><td>${esc(d.qty)}</td>
        <td>${money(d.price)}</td><td>${money(grossFromNet(d.price, p ? taxRateFor(p) : prefs().grossTaxPct || 7))}</td>
        <td><button class="danger" data-pm-del="${d.id}">Delete</button></td></tr>`; }).join('')
        || '<tr><td colspan="5" class="muted">No quantity breaks yet.</td></tr>'}</tbody></table></div>
      <h3>Group pricing</h3>
      <div class="addform">
        <label>Group name<input id="pmGroupName"></label>
        <label>Discount %<input id="pmGroupPct" type="number" step="0.01" value="10" style="width:90px"></label>
        <button id="pmGroupAdd" class="primary">＋ Add group</button>
        <span class="hint">Assign a customer to a group in Customers → Customer details.</span>
      </div>
      <div class="gridwrap"><table><thead><tr><th>Group</th><th>Discount %</th><th></th></tr></thead>
      <tbody>${(coreState.groups || []).map(g => `<tr><td>${esc(g.name)}</td><td>${esc(g.percentage)}%</td>
        <td><button class="danger" data-pm-group-del="${g.id}">Delete</button></td></tr>`).join('')
        || '<tr><td colspan="3" class="muted">No pricing groups.</td></tr>'}</tbody></table></div>
      <h3>Gross price calculator</h3>
      <div class="addform">
        <label>Net $<input id="pmNet" type="number" step="0.01" value="100"></label>
        <label>Tax %<input id="pmTax" type="number" step="0.01" value="${esc(prefs().grossTaxPct || 7)}" style="width:80px"></label>
        <span id="pmGrossOut"></span>
        <label>Gross $<input id="pmGross" type="number" step="0.01" value="107"></label>
        <span id="pmNetOut"></span>
        <button id="pmSaveTax">Remember tax %</button>
      </div>
      <p class="hint">Specials live under Store → Special Products; SaleMaker under Store → SaleMaker. Mass price changes with smart rounding: Store → Mass Changer.</p>`;
    const calc = () => {
      const tax = coreNum(mount.querySelector('#pmTax').value);
      mount.querySelector('#pmGrossOut').textContent =
        '= ' + money(grossFromNet(coreNum(mount.querySelector('#pmNet').value), tax)) + ' gross';
      mount.querySelector('#pmNetOut').textContent =
        '= ' + money(netFromGross(coreNum(mount.querySelector('#pmGross').value), tax)) + ' net';
    };
    ['#pmNet', '#pmTax', '#pmGross'].forEach(id => mount.querySelector(id).oninput = calc);
    calc();
    mount.querySelector('#pmSaveTax').onclick = () => {
      savePrefs({ grossTaxPct: coreNum(mount.querySelector('#pmTax').value) });
      status('Gross tax % remembered.');
    };
    mount.querySelector('#pmAdd').onclick = async () => {
      if (!requireRole('editor', 'Adding a quantity break')) return;
      const pid = +mount.querySelector('#pmProduct').value;
      const p = state.products.find(x => +x.id === pid);
      let price = coreNum(mount.querySelector('#pmPrice').value);
      const pct = mount.querySelector('#pmPct').value;
      if (pct !== '' && p) price = coreRound2(p.price * (1 - coreNum(pct) / 100));
      const payload = { products_id: pid, qty: coreNum(mount.querySelector('#pmQty').value), price };
      try {
        if (state.demo) demoSeed().qtyDiscounts.push({ id: Date.now(), ...payload });
        else await api32('qty_discount_save', { method: 'POST', body: payload });
        status('Quantity break added.');
        renderPriceManager();
      } catch (e) { status('Add break failed: ' + e.message); }
    };
    mount.querySelectorAll('[data-pm-del]').forEach(b => b.onclick = async () => {
      if (!requireRole('editor', 'Deleting a quantity break')) return;
      try {
        if (state.demo) demoSeed().qtyDiscounts =
          demoSeed().qtyDiscounts.filter(d => String(d.id) !== b.dataset.pmDel);
        else await api32('qty_discount_save', { method: 'POST',
          body: { action: 'delete', id: +b.dataset.pmDel } });
        renderPriceManager();
      } catch (e) { status('Delete failed: ' + e.message); }
    });
    mount.querySelector('#pmGroupAdd').onclick = async () => {
      if (!requireRole('editor', 'Adding a pricing group')) return;
      const name = mount.querySelector('#pmGroupName').value.trim();
      const percentage = coreNum(mount.querySelector('#pmGroupPct').value);
      if (!name) return status('Give the group a name.');
      try {
        if (state.demo) demoSeed().groups.push({ id: Date.now(), name, percentage });
        else await api32('group_pricing', { method: 'POST',
          body: { action: 'save', name, percentage } });
        renderPriceManager();
      } catch (e) { status('Add group failed: ' + e.message); }
    };
    mount.querySelectorAll('[data-pm-group-del]').forEach(b => b.onclick = async () => {
      if (!requireRole('editor', 'Deleting a pricing group')) return;
      try {
        if (state.demo) demoSeed().groups =
          demoSeed().groups.filter(g => String(g.id) !== b.dataset.pmGroupDel);
        else await api32('group_pricing', { method: 'POST',
          body: { action: 'delete', id: +b.dataset.pmGroupDel } });
        renderPriceManager();
      } catch (e) { status('Delete group failed: ' + e.message); }
    });
  }
  // ----- Mass Changer -----
  const MASS_FIELDS = ['price', 'quantity', 'weight', 'name', 'model', 'image', 'barcode',
    'status', 'free_shipping', 'call_for_price', 'virtual', 'manufacturer_id',
    'tax_class_id', 'description'];
  function renderMassChanger() {
    const mount = $('#tab-masschanger');
    mount.innerHTML = viewHead('Mass Changer',
      'Change one field on many products at once — preview first, nothing saves until you apply and Push.') + `
      <div class="addform">
        <label>Scope<select id="mcScope">
          <option value="filtered">Filtered products (${state.filtered.length})</option>
          <option value="selected">Ticked products</option>
          <option value="all">All products (${state.products.length})</option>
          <option value="category">Category…</option></select></label>
        <label>Category<select id="mcCat">${state.categories.map(c =>
          `<option value="${c.id}">${esc(c.path || c.name)}</option>`).join('')}</select></label>
        <label>Field<select id="mcField">${MASS_FIELDS.map(f =>
          `<option value="${f}">${f}</option>`).join('')}</select></label>
        <label>Change<select id="mcOp">
          <option value="pct">Price/number % change</option>
          <option value="smart">% change + smart rounding (.99…)</option>
          <option value="special_pct">Special price = % off price</option>
          <option value="qty_pct">Quantity ±%</option>
          <option value="add">Add amount</option>
          <option value="set">Set to</option>
          <option value="append">Append text</option>
          <option value="prepend">Prepend text</option>
          <option value="toggle">Toggle on/off</option>
          <option value="clear">Clear</option></select></label>
        <label>Value<input id="mcValue" placeholder="10"></label>
        <label>Smart<select id="mcSmart"><option value="99">.99</option><option value="95">.95</option>
          <option value="whole">whole $</option><option value="nickel">nearest 5¢</option>
          <option value="dime">nearest 10¢</option><option value="quarter">nearest 25¢</option></select></label>
        <label><input type="checkbox" id="mcGross"> Value is gross (incl. tax)
          tax %<input id="mcTax" type="number" step="0.01" value="${esc(prefs().grossTaxPct || 7)}" style="width:70px"></label>
        <button id="mcPreview" class="primary">Preview changes</button>
        <button id="mcApply" disabled>Apply preview (pending, then Push)</button>
        <button id="mcSpecials" disabled>Create specials from preview</button>
      </div>
      <p class="hint">All product fields are available, plus description. “Special price” previews the sale price; creating specials writes them to the store after confirmation.</p>
      <div id="mcResult"><p class="muted">Pick a scope and change, then Preview.</p></div>`;
    const scopeRows = () => {
      const scope = mount.querySelector('#mcScope').value;
      if (scope === 'all') return state.products;
      if (scope === 'selected') return selectedProducts();
      if (scope === 'category') {
        const cat = mount.querySelector('#mcCat').value;
        return state.products.filter(p => String(p.categories || '').split('|').includes(String(cat)));
      }
      return state.filtered.length ? state.filtered : state.products;
    };
    const spec = () => ({ field: mount.querySelector('#mcField').value,
      op: mount.querySelector('#mcOp').value,
      value: mount.querySelector('#mcValue').value,
      smartMode: mount.querySelector('#mcSmart').value,
      gross: mount.querySelector('#mcGross').checked,
      taxPct: coreNum(mount.querySelector('#mcTax').value) });
    mount.querySelector('#mcPreview').onclick = () => {
      const rows = scopeRows();
      if (!rows.length) return status('No products in that scope — tick/filter some first.');
      const s = spec();
      if (s.op === 'special_pct') s.field = 'special_price';
      coreState.massSpec = s;
      coreState.massPreviewRows = massPreview(rows.map(r =>
        s.field === 'special_price' ? { ...r, special_price: r.price } : r), s);
      const preview = coreState.massPreviewRows;
      mount.querySelector('#mcResult').innerHTML =
        `<p><b>${preview.length}</b> of ${rows.length} product(s) would change (${esc(s.field)}).</p>`
        + simpleTable(preview.slice(0, 500).map(x => ({ id: x.id, model: x.model,
            name: x.name, before: x.before, after: x.after })),
            ['id', 'model', 'name', 'before', 'after'])
        + (preview.length > 500 ? '<p class="muted">Showing first 500.</p>' : '');
      mount.querySelector('#mcApply').disabled = !preview.length || s.field === 'special_price';
      mount.querySelector('#mcSpecials').disabled = !preview.length || s.field !== 'special_price';
    };
    mount.querySelector('#mcApply').onclick = () => {
      if (!requireRole('editor', 'Mass changing products')) return;
      const s = coreState.massSpec;
      let n = 0;
      for (const x of coreState.massPreviewRows) {
        const p = state.products.find(r => String(r.id) === String(x.id));
        if (!p) continue;
        p[s.field] = x.after;
        state.changed.set(String(p.id), p);
        n++;
      }
      renderBadge(); saveCache();
      status(`Mass change applied locally to ${n} product(s). Press Push products to save.`);
      notify('Mass change ready to push', n + ' products');
    };
    mount.querySelector('#mcSpecials').onclick = async () => {
      if (!requireRole('editor', 'Creating specials')) return;
      const rows = coreState.massPreviewRows;
      if (!confirm(`Create/update specials for ${rows.length} product(s) on the store?`)) return;
      let done = 0; const errors = [];
      for (const x of rows) {
        try {
          if (state.demo) {
            const ex = state.specials.find(sp => +sp.products_id === +x.id);
            if (ex) ex.price = x.after;
            else state.specials.push({ id: Date.now() + done, products_id: x.id,
              model: x.model, name: x.name, price: x.after, expires_date: '', status: 1 });
          } else {
            const ex = state.specials.find(sp => +sp.products_id === +x.id);
            if (ex) {
              await api32('update', { method: 'POST', body: { dataset: 'specials',
                items: [{ id: ex.id, price: x.after, status: 1 }] } });
              ex.price = x.after;
            } else {
              await api32('create', { method: 'POST', body: { dataset: 'specials',
                item: { products_id: +x.id, price: x.after } } });
            }
          }
          done++;
        } catch (e) { errors.push(x.model + ': ' + e.message); }
      }
      renderAll(); saveCache();
      status(`Specials: ${done} saved${errors.length ? '; errors: ' + errors.slice(0, 3).join('; ') : ''}.`);
    };
  }
  // ----- Advanced Filters (builder + saved) -----
  function renderAdvancedFilters() {
    const mount = $('#tab-advancedfilters');
    const saved = lsGet('zenx-saved-filters-v1', []);
    const datasets = { products: state.products, orders: state.orders,
      customers: state.customers, attributes: state.attributes };
    mount.innerHTML = viewHead('Advanced Filters',
      'Build AND/OR conditions over pulled data, save the filter, export or jump to the products.') + `
      <div class="addform">
        <label>Dataset<select id="afDataset">${Object.keys(datasets).map(k =>
          `<option value="${k}">${k} (${datasets[k].length})</option>`).join('')}</select></label>
        <label>Saved<select id="afSaved"><option value="">— saved filters —</option>
          ${saved.map((f, i) => `<option value="${i}">${esc(f.name)} (${esc(f.dataset)})</option>`).join('')}</select></label>
        <button id="afLoad">Load</button><button id="afDeleteSaved" class="danger">Delete saved</button>
      </div>
      <div id="afConds"></div>
      <div class="toolbar"><button id="afAdd">＋ Add condition</button>
        <button id="afRun" class="primary">Run filter</button>
        <label>Save as<input id="afName" placeholder="Low stock active"></label>
        <button id="afSave">Save filter</button>
        <button id="afExport">Export results CSV</button>
        <button id="afToProducts">Show in product grid</button></div>
      <div id="afResult"><p class="muted">Add conditions, then Run filter.</p></div>`;
    const fieldsFor = () => {
      const rows = datasets[mount.querySelector('#afDataset').value] || [];
      return rows.length ? Object.keys(rows[0]).filter(k => !k.startsWith('_'))
        : ['id', 'name', 'model', 'price', 'quantity', 'status'];
    };
    const condRow = (cond = {}) => {
      const div = document.createElement('div');
      div.className = 'addform af-cond';
      div.innerHTML = `<label>Join<select class="af-join"><option ${cond.join !== 'OR' ? 'selected' : ''}>AND</option><option ${cond.join === 'OR' ? 'selected' : ''}>OR</option></select></label>
        <label>Field<select class="af-field">${fieldsFor().map(f =>
          `<option value="${esc(f)}" ${cond.field === f ? 'selected' : ''}>${esc(f)}</option>`).join('')}</select></label>
        <label>Op<select class="af-op">${FILTER_OPS.map(op =>
          `<option value="${op}" ${cond.op === op ? 'selected' : ''}>${op}</option>`).join('')}</select></label>
        <label>Value<input class="af-value" value="${esc(cond.value ?? '')}"></label>
        <button class="danger af-remove">Remove</button>`;
      div.querySelector('.af-remove').onclick = () => div.remove();
      return div;
    };
    const host = mount.querySelector('#afConds');
    host.appendChild(condRow({ field: 'status', op: '=', value: '1' }));
    mount.querySelector('#afDataset').onchange = () => {
      host.innerHTML = ''; host.appendChild(condRow());
    };
    mount.querySelector('#afAdd').onclick = () => host.appendChild(condRow());
    const readConds = () => [...host.querySelectorAll('.af-cond')].map(div => ({
      join: div.querySelector('.af-join').value,
      field: div.querySelector('.af-field').value,
      op: div.querySelector('.af-op').value,
      value: div.querySelector('.af-value').value }));
    mount.querySelector('#afRun').onclick = () => {
      const dataset = mount.querySelector('#afDataset').value;
      coreState.filterRows = applyAdvancedFilter(datasets[dataset], readConds());
      coreState.filterDataset = dataset;
      const cols = coreState.filterRows.length
        ? Object.keys(coreState.filterRows[0]).filter(k => !k.startsWith('_')).slice(0, 10) : [];
      mount.querySelector('#afResult').innerHTML =
        `<p><b>${coreState.filterRows.length}</b> row(s) match.</p>`
        + simpleTable(coreState.filterRows.slice(0, 500), cols);
    };
    mount.querySelector('#afSave').onclick = () => {
      const name = mount.querySelector('#afName').value.trim();
      if (!name) return status('Name the filter first.');
      const list = lsGet('zenx-saved-filters-v1', [])
        .filter(f => f.name.toLowerCase() !== name.toLowerCase());
      list.push({ name, dataset: mount.querySelector('#afDataset').value,
        conditions: readConds() });
      lsSet('zenx-saved-filters-v1', list);
      renderAdvancedFilters();
      status(`Filter “${name}” saved.`);
    };
    mount.querySelector('#afLoad').onclick = () => {
      const f = lsGet('zenx-saved-filters-v1', [])[+mount.querySelector('#afSaved').value];
      if (!f) return status('Pick a saved filter first.');
      mount.querySelector('#afDataset').value = f.dataset;
      host.innerHTML = '';
      (f.conditions.length ? f.conditions : [{}]).forEach(c => host.appendChild(condRow(c)));
      mount.querySelector('#afRun').click();
    };
    mount.querySelector('#afDeleteSaved').onclick = () => {
      const list = lsGet('zenx-saved-filters-v1', []);
      const i = +mount.querySelector('#afSaved').value;
      if (!list[i]) return status('Pick a saved filter first.');
      list.splice(i, 1);
      lsSet('zenx-saved-filters-v1', list);
      renderAdvancedFilters();
    };
    mount.querySelector('#afExport').onclick = () => {
      if (!coreState.filterRows.length) mount.querySelector('#afRun').click();
      const cols = coreState.filterRows.length
        ? Object.keys(coreState.filterRows[0]).filter(k => !k.startsWith('_')) : [];
      exportRows(coreState.filterRows, cols, 'csv', 'zenx-filter-results', 'filter');
    };
    mount.querySelector('#afToProducts').onclick = () => {
      if (coreState.filterDataset !== 'products')
        return status('Run a products filter first.');
      state.filtered = coreState.filterRows;
      switchTab('categories');
      renderProducts();
      status(`Product grid shows ${state.filtered.length} filtered product(s).`);
    };
  }
  // ----- Global Search (relevancy, description, multi-store) -----
  function renderGlobalSearch() {
    const mount = $('#tab-globalsearch');
    mount.innerHTML = viewHead('Global Search',
      'Relevancy-ranked search over name, model, barcode, manufacturer and description — this store, or every saved store profile.') + `
      <div class="addform">
        <label style="flex:1">Search<input id="gsQuery" style="width:100%" placeholder="model, name, barcode, words from the description…"></label>
        <label><input type="checkbox" id="gsAllStores"> All saved stores</label>
        <button id="gsRun" class="primary">Search</button>
      </div>
      <div id="gsResult"><p class="muted">Type a search and press Search (Enter works too).</p></div>`;
    const run = async () => {
      const q = mount.querySelector('#gsQuery').value.trim();
      if (!q) return status('Type a search first.');
      const host = mount.querySelector('#gsResult');
      host.innerHTML = '<p class="muted">Searching…</p>';
      const sections = [];
      const draw = (label, items) => {
        sections.push(`<h3>${esc(label)} (${items.length})</h3>`
          + simpleTable(items.map(p => ({ score: p.score, id: p.id, model: p.model,
              name: p.name, manufacturer: p.manufacturer, price: money(p.price),
              qty: p.quantity, status: +p.status ? 'active' : 'inactive' })),
              ['score', 'id', 'model', 'name', 'manufacturer', 'price', 'qty', 'status']));
      };
      try {
        if (state.demo) {
          const items = state.products.map(p => ({ ...p, score: searchScore(q, p) }))
            .filter(p => p.score > 2).sort((a, b) => b.score - a.score);
          draw('Demo store', items);
        } else if (mount.querySelector('#gsAllStores').checked) {
          const { profiles } = await loadProfiles();
          if (!profiles.length) {
            host.innerHTML = '<p class="muted">No saved store profiles — save some under Settings → Quick Connection Switch, or untick All saved stores.</p>';
            return;
          }
          for (const profile of profiles) {
            try {
              const r = await window.zenx.api({ storeUrl: profile.storeUrl,
                token: profile.token, allowInsecureCert: !!profile.allowInsecureCert,
                action: 'product_search', query: { q, limit: 50 } });
              draw(profile.name + ' (' + profile.storeUrl + ')', r.items || []);
            } catch (e) {
              sections.push(`<h3>${esc(profile.name)}</h3><p class="muted">Search failed: ${esc(e.message)}</p>`);
            }
          }
        } else {
          const r = await api32('product_search', { query: { q, limit: 100 } });
          draw(state.storeName || 'This store', r.items || []);
        }
        host.innerHTML = sections.join('') || '<p class="muted">No matches.</p>';
      } catch (e) { host.innerHTML = '<p class="muted">Search failed: ' + esc(e.message) + '</p>'; }
    };
    mount.querySelector('#gsRun').onclick = run;
    mount.querySelector('#gsQuery').addEventListener('keydown', e => {
      if (e.key === 'Enter') run();
    });
  }
  // ----- Import / Export Wizard -----
  function renderImportWizard() {
    const mount = $('#tab-importwizard');
    const configs = lsGet('zenx-import-configs-v1', []);
    mount.innerHTML = viewHead('Import / Export Wizard',
      'Map columns, pick the delimiter, create missing products/categories/manufacturers/options, save the setup, and get an error report.') + `
      <div class="addform">
        <button id="iwPick" class="primary">Pick import file… (CSV / XML / Excel)</button>
        <label>Delimiter<select id="iwDelim"><option value="">auto-detect</option>
          <option value=",">comma</option><option value=";">semicolon</option>
          <option value="\\t">tab</option><option value="|">pipe</option></select></label>
        <label>Saved setup<select id="iwConfig"><option value="">— saved setups —</option>
          ${configs.map((c, i) => `<option value="${i}">${esc(c.name)}</option>`).join('')}</select></label>
        <button id="iwLoadConfig">Load setup</button>
      </div>
      <div id="iwBody"><p class="muted">Pick a file to map its columns.</p></div>
      <h3>Export with field selection</h3>
      <div class="addform">
        <label>Dataset<select id="iwExpDataset">
          ${['products', 'customers', 'orders', 'categories', 'manufacturers', 'attributes']
            .map(k => `<option value="${k}">${k}</option>`).join('')}</select></label>
        <label>Format<select id="iwExpFormat">${FORMAT_OPTS}</select></label>
        <button id="iwExport" class="primary">Export selected fields</button>
      </div>
      <div id="iwExpFields" class="chips"></div>`;
    const expFields = () => {
      const rows = state[mount.querySelector('#iwExpDataset').value] || [];
      const cols = rows.length ? Object.keys(rows[0]).filter(k => !k.startsWith('_')) : [];
      mount.querySelector('#iwExpFields').innerHTML = cols.map(c =>
        `<label class="chip"><input type="checkbox" data-exp-field="${esc(c)}" checked> ${esc(c)}</label>`).join('')
        || '<span class="muted">No rows pulled for this dataset.</span>';
    };
    mount.querySelector('#iwExpDataset').onchange = expFields; expFields();
    mount.querySelector('#iwExport').onclick = () => {
      const key = mount.querySelector('#iwExpDataset').value;
      const cols = [...mount.querySelectorAll('[data-exp-field]:checked')]
        .map(c => c.dataset.expField);
      if (!cols.length) return status('Tick at least one field to export.');
      exportRows(state[key] || [], cols, mount.querySelector('#iwExpFormat').value,
        'zenx-' + key, key);
    };
    mount.querySelector('#iwPick').onclick = async () => {
      try {
        const f = await window.zenx.openFile();
        if (!f) return;
        const ext = (f.name.split('.').pop() || '').toLowerCase();
        let rows;
        if (ext === 'xlsx') rows = await ZenxFormats.parseXlsx(ZenxFormats.base64ToBytes(f.contentBase64));
        else if (ext === 'xml') rows = ZenxFormats.parseXml(f.content);
        else {
          const delim = mount.querySelector('#iwDelim').value;
          rows = ZenxCsv.parseCsv(f.content, delim === '\\t' ? '\t' : delim || undefined);
        }
        if (!rows.length) return status('That file has no data rows.');
        coreState.wizard = { name: f.name, rows, headers: Object.keys(rows[0]) };
        drawWizardMapping(mount);
      } catch (e) { status('Import file failed: ' + e.message); }
    };
    mount.querySelector('#iwLoadConfig').onclick = () => {
      const cfg = lsGet('zenx-import-configs-v1', [])[+mount.querySelector('#iwConfig').value];
      if (!cfg) return status('Pick a saved setup first.');
      if (!coreState.wizard) return status('Pick the import file first, then load the setup.');
      coreState.wizard.savedMapping = cfg.mapping;
      coreState.wizard.savedOptions = cfg.options;
      drawWizardMapping(mount);
      status(`Setup “${cfg.name}” loaded.`);
    };
  }
  function drawWizardMapping(mount) {
    const wiz = coreState.wizard;
    const body = mount.querySelector('#iwBody');
    const mapping = {};
    wiz.headers.forEach(h => {
      mapping[h] = (wiz.savedMapping && wiz.savedMapping[h]) || guessImportField(h);
    });
    const opts = wiz.savedOptions || {};
    body.innerHTML = `
      <p><b>${esc(wiz.name)}</b> — ${wiz.rows.length.toLocaleString()} row(s). Map each column:</p>
      <div class="gridwrap"><table><thead><tr><th>File column</th><th>Example</th><th>Store field</th></tr></thead>
      <tbody>${wiz.headers.map(h => `<tr><td>${esc(h)}</td>
        <td>${esc(String(wiz.rows[0][h] ?? '').slice(0, 60))}</td>
        <td><select data-map="${esc(h)}">${IMPORT_FIELDS.map(f =>
          `<option value="${f}" ${mapping[h] === f ? 'selected' : ''}>${f}</option>`).join('')}</select></td></tr>`).join('')}
      </tbody></table></div>
      <div class="addform">
        <label><input type="checkbox" id="iwCreateProducts" ${opts.createProducts !== false ? 'checked' : ''}> Create products not found (by id/model)</label>
        <label><input type="checkbox" id="iwCreateCats" ${opts.createCats ? 'checked' : ''}> Create categories not found</label>
        <label><input type="checkbox" id="iwCreateMans" ${opts.createMans ? 'checked' : ''}> Create manufacturers not found</label>
        <label><input type="checkbox" id="iwCreateAttrs" ${opts.createAttrs ? 'checked' : ''}> Create options/values/attributes from attribute columns</label>
        <label><input type="checkbox" id="iwUpdateExisting" ${opts.updateExisting !== false ? 'checked' : ''}> Update existing products (pending, then Push)</label>
      </div>
      <div class="toolbar">
        <button id="iwRun" class="primary">Run import</button>
        <label>Save setup as<input id="iwConfigName" placeholder="Supplier price list"></label>
        <button id="iwSaveConfig">Save setup</button>
        <button id="iwErrorReport" disabled>Download error report</button>
      </div>
      <div id="iwResult"></div>`;
    const readMapping = () => Object.fromEntries(
      [...body.querySelectorAll('[data-map]')].map(sel => [sel.dataset.map, sel.value]));
    const readOptions = () => ({
      createProducts: body.querySelector('#iwCreateProducts').checked,
      createCats: body.querySelector('#iwCreateCats').checked,
      createMans: body.querySelector('#iwCreateMans').checked,
      createAttrs: body.querySelector('#iwCreateAttrs').checked,
      updateExisting: body.querySelector('#iwUpdateExisting').checked });
    body.querySelector('#iwSaveConfig').onclick = () => {
      const name = body.querySelector('#iwConfigName').value.trim();
      if (!name) return status('Name the setup first.');
      const list = lsGet('zenx-import-configs-v1', [])
        .filter(c => c.name.toLowerCase() !== name.toLowerCase());
      list.push({ name, mapping: readMapping(), options: readOptions() });
      lsSet('zenx-import-configs-v1', list);
      status(`Import setup “${name}” saved.`);
      renderImportWizard();
      coreState.wizard = wiz;
      drawWizardMapping($('#tab-importwizard'));
    };
    body.querySelector('#iwRun').onclick = async () => {
      if (!requireRole('editor', 'Running an import')) return;
      const result = await runWizardImport(wiz.rows, readMapping(), readOptions());
      coreState.wizardErrors = result.errors;
      body.querySelector('#iwResult').innerHTML =
        `<p>Matched/updated <b>${result.updated}</b> · created <b>${result.created}</b> · `
        + `attributes <b>${result.attributes}</b> · errors <b>${result.errors.length}</b>.</p>`
        + (result.errors.length ? simpleTable(result.errors.slice(0, 100),
            ['row', 'model', 'error']) : '<p class="muted">No errors.</p>')
        + '<p class="hint">Updated products are pending — review, then Push products. Created products/attributes are already on the store.</p>';
      body.querySelector('#iwErrorReport').disabled = !result.errors.length;
      renderAll(); saveCache();
      notify('Import finished', `${result.updated} updated, ${result.created} created, ${result.errors.length} errors`);
    };
    body.querySelector('#iwErrorReport').onclick = () => {
      exportRows(coreState.wizardErrors || [], ['row', 'model', 'error'], 'csv',
        'zenx-import-errors', 'errors');
    };
  }
  async function runWizardImport(rows, mapping, opts) {
    const errors = [];
    let updated = 0, created = 0, attributes = 0;
    const catCache = new Map(state.categories.map(c => [c.name.toLowerCase(), c.id]));
    const manCache = new Map(state.manufacturers.map(m => [m.name.toLowerCase(), m.id]));
    for (let i = 0; i < rows.length; i++) {
      const r = mapImportRow(rows[i], mapping);
      try {
        if (!r.model && !r.id && !r.name) throw new Error('No id, model or name');
        // Manufacturer create-if-not-found
        let manufacturerId = 0;
        if (r.manufacturer) {
          const key = String(r.manufacturer).trim().toLowerCase();
          if (manCache.has(key)) manufacturerId = manCache.get(key);
          else if (opts.createMans) {
            if (state.demo) {
              manufacturerId = state.manufacturers.reduce((m, x) => Math.max(m, +x.id || 0), 0) + 1;
              state.manufacturers.push({ id: manufacturerId, name: String(r.manufacturer).trim(), image: '', url: '' });
            } else {
              const res = await api32('create', { method: 'POST', body: {
                dataset: 'manufacturers', item: { name: String(r.manufacturer).trim() } } });
              manufacturerId = res.id;
              state.manufacturers.push({ id: manufacturerId, name: String(r.manufacturer).trim(), image: '', url: '' });
            }
            manCache.set(key, manufacturerId);
          }
        }
        // Categories (ids, names, Parent > Child), create-if-not-found by leaf name
        let categoryIds = [];
        if (r.categories) {
          const resolved = resolveCategoryImport(r.categories, state.categories);
          categoryIds = resolved.ids.map(Number);
          for (const missing of resolved.unresolved) {
            const leaf = missing.split('>').pop().trim();
            if (opts.createCats && leaf && !catCache.has(leaf.toLowerCase())) {
              let cid;
              if (state.demo) {
                cid = state.categories.reduce((m, x) => Math.max(m, +x.id || 0), 0) + 1;
                state.categories.push({ id: cid, name: leaf, path: leaf, parent_id: 0,
                  status: 1, sort_order: 0, image: '' });
              } else {
                const res = await api32('create', { method: 'POST', body: {
                  dataset: 'categories', item: { name: leaf, parent_id: 0 } } });
                cid = res.id;
                state.categories.push({ id: cid, name: leaf, path: leaf, parent_id: 0,
                  status: 1, sort_order: 0, image: '' });
              }
              catCache.set(leaf.toLowerCase(), cid);
              categoryIds.push(cid);
            } else if (leaf && catCache.has(leaf.toLowerCase())) {
              categoryIds.push(catCache.get(leaf.toLowerCase()));
            } else {
              errors.push({ row: i + 2, model: r.model || '', error: 'Category not found: ' + missing });
            }
          }
        }
        let product = state.products.find(p =>
          (r.id && String(p.id) === String(r.id)) || (r.model && p.model === r.model));
        const fields = {};
        if (r.price !== undefined) fields.price = parseImportNumber(r.price);
        if (r.quantity !== undefined) fields.quantity = parseImportNumber(r.quantity);
        if (r.weight !== undefined) fields.weight = parseImportNumber(r.weight);
        if (r.status !== undefined) fields.status = parseInt(r.status, 10) ? 1 : 0;
        if (r.name) fields.name = r.name;
        if (r.image) fields.image = r.image;
        if (r.barcode) fields.barcode = r.barcode;
        if (r.free_shipping !== undefined) { const v = parseInt(r.free_shipping, 10); fields.free_shipping = [0,1,2,3].includes(v) ? v : 0; }
        if (r.call_for_price !== undefined) fields.call_for_price = parseInt(r.call_for_price, 10) ? 1 : 0;
        if (r.virtual !== undefined) fields.virtual = parseInt(r.virtual, 10) ? 1 : 0;
        if (manufacturerId) fields.manufacturer_id = manufacturerId;
        if (categoryIds.length) fields.categories = categoryIds.join('|');
        if (r.description) fields.description = r.description;
        if (!product) {
          if (!opts.createProducts) throw new Error('Product not found and create is off');
          const item = { name: r.name || r.model, model: r.model || '',
            price: fields.price || 0, quantity: fields.quantity || 0,
            weight: fields.weight || 0, status: fields.status ?? 1,
            image: fields.image || '', barcode: fields.barcode || '',
            manufacturer_id: manufacturerId, categories: categoryIds,
            description: r.description || '', url: r.url || '',
            free_shipping: fields.free_shipping || 0,
            call_for_price: fields.call_for_price || 0, virtual: fields.virtual || 0 };
          if (state.demo) {
            item.id = state.products.reduce((m, x) => Math.max(m, +x.id || 0), 0) + 1;
            const man = state.manufacturers.find(m => +m.id === manufacturerId);
            product = { ...item, manufacturer: man ? man.name : '',
              categories: categoryIds.join('|'), tax_class_id: 1,
              date_added: new Date().toISOString().slice(0, 10), last_modified: '' };
            state.products.push(product);
          } else {
            const res = await api32('create', { method: 'POST',
              body: { dataset: 'products', item } });
            product = { ...item, id: res.id, manufacturer: r.manufacturer || '',
              categories: categoryIds.join('|'), tax_class_id: 1,
              date_added: '', last_modified: '' };
            state.products.push(product);
          }
          created++;
        } else if (opts.updateExisting) {
          Object.assign(product, fields);
          state.changed.set(String(product.id), product);
          updated++;
        }
        // Quantity discount columns
        if (product && r.qty_discount_qty && r.qty_discount_price !== undefined) {
          const payload = { products_id: +product.id,
            qty: parseImportNumber(r.qty_discount_qty),
            price: parseImportNumber(r.qty_discount_price) };
          if (state.demo) demoSeed().qtyDiscounts.push({ id: Date.now() + i, ...payload });
          else await api32('qty_discount_save', { method: 'POST', body: payload });
        }
        // Special price column
        if (product && r.special_price !== undefined && r.special_price !== '') {
          const price = parseImportNumber(r.special_price);
          if (state.demo) {
            const ex = state.specials.find(sp => +sp.products_id === +product.id);
            if (ex) ex.price = price;
            else state.specials.push({ id: Date.now() + i, products_id: product.id,
              model: product.model, name: product.name, price, expires_date: '', status: 1 });
          } else {
            const ex = state.specials.find(sp => +sp.products_id === +product.id);
            if (ex) await api32('update', { method: 'POST', body: { dataset: 'specials',
              items: [{ id: ex.id, price, status: 1 }] } });
            else await api32('create', { method: 'POST', body: { dataset: 'specials',
              item: { products_id: +product.id, price } } });
          }
        }
        // Attribute columns (option/value by name, create if allowed)
        if (product && r.attribute_option && r.attribute_value) {
          let option = state.options.find(o =>
            o.name.toLowerCase() === String(r.attribute_option).trim().toLowerCase());
          if (!option && opts.createAttrs) {
            if (state.demo) {
              option = { id: state.options.reduce((m, x) => Math.max(m, +x.id || 0), 0) + 1,
                name: String(r.attribute_option).trim(), sort_order: 0, type_id: 0, type: 'Dropdown' };
              state.options.push(option);
            } else {
              const res = await api32('create', { method: 'POST', body: {
                dataset: 'options', item: { name: String(r.attribute_option).trim(), type_id: 0 } } });
              option = { id: res.id, name: String(r.attribute_option).trim(), sort_order: 0, type_id: 0 };
              state.options.push(option);
            }
          }
          if (!option) throw new Error('Option not found: ' + r.attribute_option);
          let value = state.option_values.find(v => +v.option_id === +option.id
            && v.name.toLowerCase() === String(r.attribute_value).trim().toLowerCase());
          if (!value && opts.createAttrs) {
            if (state.demo) {
              value = { id: state.option_values.reduce((m, x) => Math.max(m, +x.id || 0), 0) + 1,
                name: String(r.attribute_value).trim(), option_id: option.id,
                option_name: option.name, option_count: 1, sort_order: 0 };
              state.option_values.push(value);
            } else {
              const res = await api32('create', { method: 'POST', body: {
                dataset: 'option_values',
                item: { name: String(r.attribute_value).trim(), option_id: +option.id } } });
              value = { id: res.id, name: String(r.attribute_value).trim(),
                option_id: option.id, option_name: option.name, sort_order: 0 };
              state.option_values.push(value);
            }
          }
          if (!value) throw new Error('Option value not found: ' + r.attribute_value);
          const attrItem = { products_id: +product.id, options_id: +option.id,
            options_values_id: +value.id,
            price: r.attribute_price !== undefined ? Math.abs(parseImportNumber(r.attribute_price)) : 0,
            prefix: r.attribute_price !== undefined && parseImportNumber(r.attribute_price) < 0 ? '-' : '+' };
          if (state.demo) {
            if (!state.attributes.some(a => +a.products_id === +product.id
                && String(a.option) === option.name && String(a.value) === value.name)) {
              state.attributes.push({ id: Date.now() + i, products_id: product.id,
                model: product.model, option: option.name, value: value.name,
                price: attrItem.price, prefix: attrItem.prefix, weight: 0,
                weight_prefix: '+', sort_order: 0 });
              attributes++;
            }
          } else {
            await api32('create', { method: 'POST',
              body: { dataset: 'attributes', item: attrItem } });
            attributes++;
          }
        }
      } catch (e) {
        errors.push({ row: i + 2, model: r.model || '', error: e.message });
      }
    }
    return { updated, created, attributes, errors };
  }
  // ----- Reports by date + designer -----
  const NAMED_REPORTS = [
    ['sales_by_day', 'Sales by day'], ['sales_by_month', 'Sales by month'],
    ['orders_by_status', 'Orders by status'], ['top_customers', 'Top customers'],
    ['top_products', 'Top products'], ['sales_by_category', 'Sales by category'],
    ['sales_by_manufacturer', 'Sales by manufacturer'],
    ['sales_by_payment', 'Sales by payment method'],
    ['sales_by_shipping', 'Sales by shipping method'],
    ['sales_by_state', 'Sales by state'], ['sales_by_country', 'Sales by country']];
  function localReportsRange(from, to) {
    // Demo / older-plugin fallback: same shapes, from pulled orders.
    const statusName = id => { const s = state.orderStatuses.find(x => +x.id === +id);
      return s ? s.name : String(id); };
    const inRange = state.orders.filter(o => {
      const d = String(o.date || '').slice(0, 10);
      return d >= from && d <= to;
    });
    const rev = inRange.filter(o => !/cancel|refund|void|fail|declin|chargeback|quote/i
      .test(statusName(o.status_id)));
    const bucket = (rows, keyFn, label) => {
      const map = new Map();
      for (const o of rows) {
        const k = keyFn(o);
        if (!map.has(k)) map.set(k, { [label]: k, orders: 0, total: 0 });
        const g = map.get(k); g.orders++; g.total = coreRound2(g.total + coreNum(o.total));
      }
      return [...map.values()].sort((a, b) => b.total - a.total);
    };
    const revenue = rev.reduce((s, o) => s + coreNum(o.total), 0);
    return { from, to,
      summary: { orders: rev.length, revenue: coreRound2(revenue), tax: 0,
        average_order: rev.length ? coreRound2(revenue / rev.length) : 0,
        excluded_orders: inRange.length - rev.length },
      sales_by_day: bucket(rev, o => String(o.date).slice(0, 10), 'period')
        .sort((a, b) => String(a.period).localeCompare(String(b.period))),
      sales_by_month: bucket(rev, o => String(o.date).slice(0, 7), 'period')
        .sort((a, b) => String(a.period).localeCompare(String(b.period))),
      orders_by_status: bucket(inRange, o => statusName(o.status_id), 'status'),
      top_customers: bucket(rev, o => o.customer || o.email || '(blank)', 'name'),
      top_products: [], sales_by_category: [], sales_by_manufacturer: [],
      sales_by_payment: bucket(rev, o => o.payment_method || '(blank)', 'name'),
      sales_by_shipping: bucket(rev, o => o.shipping_method || '(blank)', 'name'),
      sales_by_state: [], sales_by_country: [] };
  }
  function renderReportRange() {
    const mount = $('#tab-reportrange');
    const today = new Date().toISOString().slice(0, 10);
    const monthAgo = new Date(Date.now() - 30 * 86400e3).toISOString().slice(0, 10);
    const designs = lsGet('zenx-report-designs-v1', []);
    mount.innerHTML = viewHead('Reports by Date',
      'Date-range reports aggregated on the server (cancelled-like statuses excluded from revenue), plus a report designer over pulled data.') + `
      <div class="addform">
        <label>From<input id="rrFrom" type="date" value="${monthAgo}"></label>
        <label>To<input id="rrTo" type="date" value="${today}"></label>
        <label>Report<select id="rrReport">${NAMED_REPORTS.map(([k, label]) =>
          `<option value="${k}">${label}</option>`).join('')}</select></label>
        <button id="rrRun" class="primary">Run report</button>
        <button id="rrExport">Export CSV</button>
        <span id="rrSummary" class="muted"></span>
      </div>
      <div id="rrResult"><p class="muted">Pick dates and a report, then Run.</p></div>
      <h3>Report designer (pulled data)</h3>
      <div class="addform">
        <label>Dataset<select id="rdDataset">
          ${['orders', 'products', 'customers'].map(k =>
            `<option value="${k}">${k} (${state[k].length})</option>`).join('')}</select></label>
        <label>Group by<select id="rdGroup"></select></label>
        <label>Metric<select id="rdMetric"></select></label>
        <label>Saved design<select id="rdSaved"><option value="">— saved designs —</option>
          ${designs.map((d, i) => `<option value="${i}">${esc(d.name)}</option>`).join('')}</select></label>
        <button id="rdLoad">Load</button>
        <button id="rdRun" class="primary">Run design</button>
        <label>Save as<input id="rdName" placeholder="Sales by payment"></label>
        <button id="rdSave">Save design</button>
        <button id="rdExport">Export design CSV</button>
      </div>
      <div id="rdResult"></div>`;
    const fillDesigner = () => {
      const rows = state[mount.querySelector('#rdDataset').value] || [];
      const cols = rows.length ? Object.keys(rows[0]).filter(k => !k.startsWith('_')) : [];
      mount.querySelector('#rdGroup').innerHTML =
        '<option value="">(no grouping)</option>' + cols.map(c =>
          `<option value="${esc(c)}">${esc(c)}</option>`).join('');
      mount.querySelector('#rdMetric').innerHTML = cols.map(c =>
        `<option value="${esc(c)}" ${['total', 'price'].includes(c) ? 'selected' : ''}>${esc(c)}</option>`).join('');
    };
    mount.querySelector('#rdDataset').onchange = fillDesigner; fillDesigner();
    mount.querySelector('#rrRun').onclick = async () => {
      const from = mount.querySelector('#rrFrom').value;
      const to = mount.querySelector('#rrTo').value;
      const key = mount.querySelector('#rrReport').value;
      try {
        let data;
        if (state.demo) data = localReportsRange(from, to);
        else {
          try { data = await api32('reports_range', { method: 'POST', body: { from, to } }); }
          catch (e) {
            if (!/unknown action|older/i.test(e.message)) throw e;
            data = localReportsRange(from, to);
            status('Older plugin: report computed from pulled orders instead of the server.');
          }
        }
        coreState.reportData = data;
        coreState.reportRows = data[key] || [];
        const s = data.summary || {};
        mount.querySelector('#rrSummary').textContent =
          `${s.orders || 0} revenue orders · ${money(s.revenue)} · avg ${money(s.average_order)}`
          + (s.tax ? ` · tax ${money(s.tax)}` : '')
          + (s.excluded_orders ? ` · ${s.excluded_orders} excluded (cancelled-like)` : '');
        const rows = coreState.reportRows;
        const max = Math.max(1, ...rows.map(r => coreNum(r.total ?? r.revenue)));
        mount.querySelector('#rrResult').innerHTML = rows.length
          ? '<div class="chart"><div class="bars">' + rows.slice(0, 60).map(r =>
              `<div class="bar" style="height:${Math.max(2, coreNum(r.total ?? r.revenue) / max * 100)}%" title="${esc(r.period || r.status || r.name || r.id || '')}: ${money(r.total ?? r.revenue)}"></div>`).join('')
            + '</div></div>' + simpleTable(rows)
          : '<p class="muted">No rows in that range.</p>';
      } catch (e) { status('Report failed: ' + e.message); }
    };
    mount.querySelector('#rrReport').onchange = () => {
      if (coreState.reportData) mount.querySelector('#rrRun').click();
    };
    mount.querySelector('#rrExport').onclick = () => {
      if (!coreState.reportRows.length) return status('Run the report first.');
      exportRows(coreState.reportRows, Object.keys(coreState.reportRows[0]), 'csv',
        'zenx-report-' + mount.querySelector('#rrReport').value, 'report');
    };
    mount.querySelector('#rdRun').onclick = () => {
      const dataset = mount.querySelector('#rdDataset').value;
      coreState.designRows = designReport(state[dataset], {
        groupBy: mount.querySelector('#rdGroup').value,
        metric: mount.querySelector('#rdMetric').value });
      mount.querySelector('#rdResult').innerHTML =
        simpleTable(coreState.designRows, ['group', 'rows', 'sum', 'average', 'min', 'max']);
    };
    mount.querySelector('#rdSave').onclick = () => {
      const name = mount.querySelector('#rdName').value.trim();
      if (!name) return status('Name the design first.');
      const list = lsGet('zenx-report-designs-v1', [])
        .filter(d => d.name.toLowerCase() !== name.toLowerCase());
      list.push({ name, dataset: mount.querySelector('#rdDataset').value,
        groupBy: mount.querySelector('#rdGroup').value,
        metric: mount.querySelector('#rdMetric').value });
      lsSet('zenx-report-designs-v1', list);
      renderReportRange();
      status(`Report design “${name}” saved.`);
    };
    mount.querySelector('#rdLoad').onclick = () => {
      const d = lsGet('zenx-report-designs-v1', [])[+mount.querySelector('#rdSaved').value];
      if (!d) return status('Pick a saved design first.');
      mount.querySelector('#rdDataset').value = d.dataset;
      fillDesigner();
      mount.querySelector('#rdGroup').value = d.groupBy;
      mount.querySelector('#rdMetric').value = d.metric;
      mount.querySelector('#rdRun').click();
    };
    mount.querySelector('#rdExport').onclick = () => {
      if (!coreState.designRows || !coreState.designRows.length)
        return status('Run the design first.');
      exportRows(coreState.designRows, ['group', 'rows', 'sum', 'average', 'min', 'max'],
        'csv', 'zenx-report-design', 'report');
    };
  }
  // ----- Automated scripts -----
  const getScripts = () => lsGet('zenx-scripts-v1', []);
  const setScripts = s => lsSet('zenx-scripts-v1', s);
  async function runScript(script) {
    const errors = validateScriptSteps(script.steps);
    if (errors.length) throw new Error(errors.join('; '));
    const log = [];
    for (const [i, step] of script.steps.entries()) {
      const label = `Step ${i + 1} (${step.kind})`;
      if (step.kind === 'sql') {
        const write = !/^\s*(select|show|describe|desc|explain)\b/i.test(step.sql);
        if (write && !roleAllows(currentRole(), 'admin'))
          throw new Error(label + ': write SQL needs the admin role');
        if (state.demo) { log.push(label + ': demo — SQL not run'); continue; }
        const r = await api32('custom_sql', { method: 'POST', body: {
          sql: step.sql, write, confirm: write ? 'WRITE' : undefined } });
        log.push(label + ': ' + (r.message || ((r.rows || []).length + ' row(s)')));
      } else if (step.kind === 'backup') {
        if (state.demo) { log.push(label + ': demo backup noted'); continue; }
        const r = await api32('tools_backup', { method: 'POST', body: { scope: 'full' } });
        log.push(label + ': backup ' + (r.file || r.filename || 'created'));
      } else if (step.kind === 'pull') {
        if (state.demo || totalPending()) log.push(label + ': pull skipped (demo/pending)');
        else { await pullAll(); log.push(label + ': pulled fresh data'); }
      } else if (step.kind === 'import_url') {
        const text = await window.zenx.fetchText(step.url);
        const rows = ZenxCsv.parseCsv(text);
        const mapping = {};
        if (rows.length) Object.keys(rows[0]).forEach(h => mapping[h] = guessImportField(h));
        const result = await runWizardImport(rows, mapping,
          { createProducts: !!step.create, createCats: false, createMans: false,
            createAttrs: false, updateExisting: true });
        log.push(label + `: import ${result.updated} updated, ${result.created} created, ${result.errors.length} errors (pending — Push to save updates)`);
      } else if (step.kind === 'export_products') {
        await exportRows(state.products,
          ['id', 'model', 'name', 'price', 'quantity', 'status', 'categories'],
          'csv', 'zenx-script-products', 'products');
        log.push(label + ': products exported');
      } else if (step.kind === 'notify') {
        notify(script.name, step.message || 'Script step reached');
        log.push(label + ': notified');
      }
    }
    return log;
  }
  function renderScripts() {
    const mount = $('#tab-scripts');
    const scripts = getScripts();
    mount.innerHTML = viewHead('Automated Scripts',
      'Saved step lists (SQL, backup, pull, URL import, export, notify) that run now or on a schedule.') + `
      <div class="gridwrap"><table><thead><tr><th>Name</th><th>Steps</th><th></th></tr></thead>
      <tbody>${scripts.map((s, i) => `<tr><td>${esc(s.name)}</td>
        <td>${esc(s.steps.map(st => st.kind).join(' → '))}</td>
        <td><button data-script-run="${i}" class="primary">Run now</button>
        <button data-script-schedule="${i}">Schedule daily 02:00</button>
        <button class="danger" data-script-del="${i}">Delete</button></td></tr>`).join('')
        || '<tr><td colspan="3" class="muted">No scripts yet — build one below.</td></tr>'}</tbody></table></div>
      <h3>New script</h3>
      <div class="addform"><label>Name<input id="scName" placeholder="Nightly tidy-up"></label></div>
      <div id="scSteps"></div>
      <div class="toolbar"><button id="scAddStep">＋ Add step</button>
        <button id="scSave" class="primary">Save script</button></div>
      <div id="scLog"></div>
      <p class="hint">Write SQL steps need the admin role and run through the same guarded Custom SQL endpoint. Scheduled scripts run with the other scheduled tasks while the app is open or via --run-scheduled.</p>`;
    const stepsHost = mount.querySelector('#scSteps');
    const stepRow = () => {
      const div = document.createElement('div');
      div.className = 'addform sc-step';
      div.innerHTML = `<label>Step<select class="sc-kind">
          <option value="sql">SQL</option><option value="backup">Backup</option>
          <option value="pull">Pull data</option><option value="import_url">Import from URL</option>
          <option value="export_products">Export products CSV</option>
          <option value="notify">Notify</option></select></label>
        <label style="flex:1">SQL / URL / message<input class="sc-arg" style="width:100%"></label>
        <label><input type="checkbox" class="sc-create"> create missing (import)</label>
        <button class="danger sc-remove">Remove</button>`;
      div.querySelector('.sc-remove').onclick = () => div.remove();
      return div;
    };
    stepsHost.appendChild(stepRow());
    mount.querySelector('#scAddStep').onclick = () => stepsHost.appendChild(stepRow());
    mount.querySelector('#scSave').onclick = () => {
      const name = mount.querySelector('#scName').value.trim();
      if (!name) return status('Name the script first.');
      const steps = [...stepsHost.querySelectorAll('.sc-step')].map(div => {
        const kind = div.querySelector('.sc-kind').value;
        const arg = div.querySelector('.sc-arg').value.trim();
        return { kind, sql: kind === 'sql' ? arg : undefined,
          url: kind === 'import_url' ? arg : undefined,
          message: kind === 'notify' ? arg : undefined,
          create: div.querySelector('.sc-create').checked };
      });
      const errors = validateScriptSteps(steps);
      if (errors.length) return status(errors.join('; '));
      const list = getScripts().filter(s => s.name.toLowerCase() !== name.toLowerCase());
      list.push({ name, steps });
      setScripts(list);
      renderScripts();
      status(`Script “${name}” saved.`);
    };
    mount.querySelectorAll('[data-script-run]').forEach(b => b.onclick = async () => {
      const script = getScripts()[+b.dataset.scriptRun];
      if (!script) return;
      if (!confirm(`Run script “${script.name}” now?`)) return;
      try {
        const log = await runScript(script);
        mount.querySelector('#scLog').innerHTML = '<h3>Run log</h3>'
          + log.map(l => '<p>' + esc(l) + '</p>').join('');
        status(`Script “${script.name}” finished.`);
        notify('Script finished', script.name);
      } catch (e) { status('Script failed: ' + e.message); }
    });
    mount.querySelectorAll('[data-script-schedule]').forEach(b => b.onclick = () => {
      const script = getScripts()[+b.dataset.scriptSchedule];
      if (!script) return;
      const tasks = getScheduledTasks();
      tasks.push({ id: Date.now(), name: 'Script: ' + script.name, type: 'script',
        scriptName: script.name, frequency: 'daily', time: '02:00', enabled: true });
      setScheduledTasks(tasks);
      status(`Script “${script.name}” scheduled daily at 02:00 (Addons → Scheduled Tasks).`);
    });
    mount.querySelectorAll('[data-script-del]').forEach(b => b.onclick = () => {
      const list = getScripts();
      list.splice(+b.dataset.scriptDel, 1);
      setScripts(list);
      renderScripts();
    });
  }
  // ----- order filters + status management (injected into Orders view) -----
  function injectOrderTools() {
    const host = $('#orderToolsHost');
    if (!host || host.querySelector('#coreOrderBar')) return;
    const bar = document.createElement('div');
    bar.id = 'coreOrderBar';
    bar.className = 'addform';
    bar.innerHTML = `<strong>Filter orders:</strong>
      <label>Status<select id="ofStatus"><option value="">all</option>
        ${state.orderStatuses.map(s => `<option value="${s.id}">${esc(s.name)}</option>`).join('')}</select></label>
      <label>From<input id="ofFrom" type="date"></label>
      <label>To<input id="ofTo" type="date"></label>
      <label>Min $<input id="ofMin" type="number" step="0.01" style="width:90px"></label>
      <label>Max $<input id="ofMax" type="number" step="0.01" style="width:90px"></label>
      <label>Payment contains<input id="ofPay" style="width:130px"></label>
      <button id="ofApply" class="primary">Apply filter</button>
      <button id="ofClear">Clear</button>
      <span style="flex:1"></span>
      <button id="ofStatuses">Manage order statuses…</button>
      <span id="ofCount" class="muted"></span>`;
    host.appendChild(bar);
    const apply = () => {
      const grid = grids.orders;
      if (!grid) return;
      const st = bar.querySelector('#ofStatus').value;
      const from = bar.querySelector('#ofFrom').value;
      const to = bar.querySelector('#ofTo').value;
      const min = bar.querySelector('#ofMin').value;
      const max = bar.querySelector('#ofMax').value;
      const pay = bar.querySelector('#ofPay').value.trim().toLowerCase();
      grid.cfg.filter = o => {
        const d = String(o.date || '').slice(0, 10);
        return (!st || String(o.status_id) === st)
          && (!from || d >= from) && (!to || d <= to)
          && (min === '' || coreNum(o.total) >= coreNum(min))
          && (max === '' || coreNum(o.total) <= coreNum(max))
          && (!pay || String(o.payment_method || '').toLowerCase().includes(pay));
      };
      renderGrid(grid);
      const shown = state.orders.filter(grid.cfg.filter).length;
      bar.querySelector('#ofCount').textContent = shown + ' order(s) match';
    };
    bar.querySelector('#ofApply').onclick = apply;
    bar.querySelector('#ofClear').onclick = () => {
      ['#ofStatus', '#ofFrom', '#ofTo', '#ofMin', '#ofMax', '#ofPay']
        .forEach(id => bar.querySelector(id).value = '');
      apply();
    };
    bar.querySelector('#ofStatuses').onclick = orderStatusesFlow;
  }
  async function orderStatusesFlow() {
    const body = openDialog('Order statuses', `
      <div class="gridwrap"><table><thead><tr><th>ID</th><th>Name</th><th>Orders</th><th></th></tr></thead>
      <tbody>${state.orderStatuses.map(s => `<tr><td>${s.id}</td>
        <td><input data-status-name="${s.id}" value="${esc(s.name)}"></td>
        <td>${state.orders.filter(o => String(o.status_id) === String(s.id)).length}</td>
        <td><button data-status-save="${s.id}">Save</button>
        <button class="danger" data-status-del="${s.id}">Delete</button></td></tr>`).join('')}
      </tbody></table></div>
      <div class="addform"><label>New status<input id="osNewName"></label>
      <button id="osAdd" class="primary">＋ Add status</button></div>
      <p class="hint">Renaming a status to include Cancelled/Refunded/Void/Quote also excludes it from revenue reports. Statuses in use cannot be deleted.</p>`);
    const save = async (id, name) => {
      if (!requireRole('editor', 'Managing order statuses')) return;
      if (state.demo) {
        const ex = state.orderStatuses.find(s => String(s.id) === String(id));
        if (ex) ex.name = name;
        else state.orderStatuses.push({ id, name });
      } else {
        const r = await api32('order_status_save', { method: 'POST', body: { id, name } });
        id = r.id;
        const ex = state.orderStatuses.find(s => String(s.id) === String(id));
        if (ex) ex.name = name; else state.orderStatuses.push({ id, name });
      }
      renderAll(); saveCache();
      status('Order status saved.');
      orderStatusesFlow();
    };
    body.querySelectorAll('[data-status-save]').forEach(b => b.onclick = () => {
      const name = body.querySelector(`[data-status-name="${b.dataset.statusSave}"]`).value.trim();
      if (name) save(+b.dataset.statusSave, name).catch(e => status(e.message));
    });
    body.querySelectorAll('[data-status-del]').forEach(b => b.onclick = async () => {
      if (!requireRole('editor', 'Deleting an order status')) return;
      if (!confirm('Delete this order status?')) return;
      try {
        if (!state.demo) await api32('order_status_delete', { method: 'POST',
          body: { id: +b.dataset.statusDel } });
        state.orderStatuses = state.orderStatuses
          .filter(s => String(s.id) !== b.dataset.statusDel);
        renderAll(); saveCache();
        orderStatusesFlow();
      } catch (e) { status('Delete status failed: ' + e.message); }
    });
    body.querySelector('#osAdd').onclick = () => {
      const name = body.querySelector('#osNewName').value.trim();
      if (!name) return status('Name the new status first.');
      const id = state.demo
        ? state.orderStatuses.reduce((m, s) => Math.max(m, +s.id || 0), 0) + 1 : 0;
      save(id, name).catch(e => status(e.message));
    };
  }
  // ----- init: register views + inject buttons -----
  function registerViews() {
    const defs = {
      pricemanager: ['Price Manager', '💲', 'Store', 'view'],
      importwizard: ['Import Wizard', '🧙', 'Store', 'view'],
      masschanger: ['Mass Changer', '🔀', 'Store', 'view'],
      advancedfilters: ['Advanced Filters', '🔎', 'Store', 'view'],
      globalsearch: ['Global Search', '🌍', 'Store', 'view'],
      reportrange: ['Reports by Date', '🗓', 'Reports', 'view'],
      scripts: ['Automated Scripts', '🤖', 'Addons', 'view'],
      accesscontrol: ['Access Control', '🛡', 'Settings', 'view']
    };
    for (const [id, def] of Object.entries(defs)) {
      if (!VIEW_DEFS[id]) {
        VIEW_DEFS[id] = def;
        if (!ALL_VIEW_IDS.includes(id)) ALL_VIEW_IDS.push(id);
      }
      if (!document.querySelector('#tab-' + id)) {
        const section = document.createElement('section');
        section.id = 'tab-' + id;
        section.hidden = true;
        $('#main').appendChild(section);
      }
    }
    Object.assign(VIEW_RENDERERS, {
      pricemanager: renderPriceManager,
      importwizard: renderImportWizard,
      masschanger: renderMassChanger,
      advancedfilters: renderAdvancedFilters,
      globalsearch: renderGlobalSearch,
      reportrange: renderReportRange,
      scripts: renderScripts,
      accesscontrol: renderAccessControl
    });
  }
  function addBtn(host, label, fn, cls) {
    if (!host) return null;
    const b = document.createElement('button');
    b.textContent = label;
    if (cls) b.className = cls;
    b.onclick = () => Promise.resolve(fn()).catch(e => status('Failed: ' + e.message));
    host.appendChild(b);
    return b;
  }
  function injectButtons() {
    // Product toolbar: add/delete/category detail/product text
    const bulk = document.querySelector('#productPanel .bulk');
    if (bulk && !bulk.querySelector('#coreAddProduct')) {
      const sep = document.createElement('span'); sep.className = 'bulk-sep';
      bulk.appendChild(sep);
      const add = addBtn(bulk, '＋ Add product', addProductFlow, 'primary');
      add.id = 'coreAddProduct';
      addBtn(bulk, '🗑 Delete product(s)', () => deleteProductsFlow(), 'danger');
      addBtn(bulk, 'Category details…', () => categoryDetailFlow());
      addBtn(bulk, 'Product text / WYSIWYG…', () => productTextFlow());
    }
    // Customers grid toolbar
    const custExtra = document.querySelector('#tab-customers .g-extra');
    if (custExtra && !custExtra.querySelector('#coreCustDetail')) {
      const b = addBtn(custExtra, 'Customer details…', () => customerDetailFlow());
      b.id = 'coreCustDetail';
      addBtn(custExtra, 'Delete selected', deleteCustomersFlow, 'danger');
    }
    // Attributes grid toolbar (third pane in options view)
    const attrGrid = grids.attributes;
    if (attrGrid && attrGrid.el && !attrGrid.el.querySelector('#coreAddAttr')) {
      const extra = attrGrid.el.querySelector('.g-extra');
      const b = addBtn(extra, '＋ Add attribute', addAttributeFlow, 'primary');
      if (b) b.id = 'coreAddAttr';
      addBtn(extra, 'Extended editor…', () => attributeDetailFlow());
    }
    injectOrderTools();
  }
  function applyLanguage() {
    const lang = prefs().appLanguage || 'en';
    if (lang === 'en') return;
    document.querySelectorAll('#ribbonButtons button').forEach(b => {
      const label = b.textContent.replace(/^[^\w]+/, '').trim();
      const translated = tr(label, lang);
      if (translated !== label) b.title = translated;
    });
  }
  function init() {
    registerViews();
    guardApi();
    // Buttons depend on grids built by app.js; retry briefly.
    let tries = 0;
    const tick = () => {
      injectButtons();
      if (++tries < 20 && !document.querySelector('#coreAddProduct'))
        setTimeout(tick, 250);
    };
    tick();
    applyLanguage();
    if (typeof buildRibbon === 'function') buildRibbon();
  }
  return { init, addProductFlow, deleteProductsFlow, categoryDetailFlow,
    productTextFlow, customerDetailFlow, addAttributeFlow, attributeDetailFlow,
    renderPriceManager, renderImportWizard, renderMassChanger,
    renderAdvancedFilters, renderGlobalSearch, renderReportRange,
    renderScripts, renderAccessControl, runScript, getScripts, notify,
    currentRole, requireRole, wysiwygHtml, wireWysiwyg, wysiwygValue,
    localReportsRange, runWizardImport };
})();
if (typeof window !== 'undefined') window.ZenxCore = ZenxCore;
