// v3.2.0 ribbon/views pure-helper tests + demo coverage for every new view.
const assert = require('assert');
const V = require('../src/views32');
const Demo = require('../src/demo');
const L = require('../src/license');

// Ribbon tabs exactly as specified, in order.
assert.deepStrictEqual(V.RIBBON_TABS,
  ['Favorites', 'Store', 'Reports', 'Tools', 'Addons', 'Settings', 'Links']);

// Every required ribbon button exists under the right tab.
const expect = {
  Store: ['Categories & Products', 'Product Options & Values', 'Product Types', 'Media',
    'SaleMaker', 'Product Manufacturers', 'Featured Products', 'Special Products', 'Customers',
    'Orders', 'Discount Coupons', 'Email Templates', 'Import/Export', 'Store Language'],
  Reports: ['Reports', 'Additional Reports', 'Custom Reports', 'Reports over time'],
  Tools: ['Database Backup/Restore', 'Automated Backup', 'Store Diagnostic',
    'Database Compatibility Test', 'Get Data from Web', 'Post Changes to Web',
    'Pending (Bridge) Data', 'Clear changes', 'Raw Table Editor', 'Custom SQL',
    'Outgoing Email', 'FTP Tasks Queue', 'Program Log Console', 'Product Import Log', 'SQL Log Console'],
  Addons: ['Show Scheduled Tasks', 'Open Windows Scheduler', 'Show Active Scheduled Tasks',
    'Automated Product Import', 'eBay Integration', 'QuickBooks Integration', 'zenX Books'],
  Settings: ['Locations & Taxes', 'Currencies', 'Store Configuration Advanced',
    'Users & Permissions', 'Theme', 'Quick Connection Switch', 'Connection Wizard',
    'Preferences', 'Application Language'],
  Links: ['Open Store', 'Open Admin', 'Help / FAQ']
};
for (const [tab, labels] of Object.entries(expect)) {
  const have = Object.values(V.VIEW_DEFS).filter(d => d[2] === tab).map(d => d[0]);
  for (const label of labels) assert.ok(have.includes(label), `${tab} missing ${label}`);
}
// ICEcat + USPS Shipping Management removed (labels cover USPS).
assert.ok(!V.VIEW_DEFS.icecat && !V.VIEW_DEFS.usps, 'icecat/usps views must be gone');
// Fully unlocked: nothing is gated.
for (const id of ['users', 'raweditor', 'customsql', 'locations', 'currencies', 'books',
  'categories', 'orders', 'customers', 'backup', 'diagnostics', 'help', 'favorites'])
  assert.strictEqual(L.isProTab(id), false, id + ' must not be gated');

// Favorites toggle/reorder.
assert.deepStrictEqual(V.toggleFavorite([], 'orders'), ['orders']);
assert.deepStrictEqual(V.toggleFavorite(['orders', 'books'], 'orders'), ['books']);
assert.deepStrictEqual(V.moveFavorite(['a', 'b', 'c'], 'b', -1), ['b', 'a', 'c']);
assert.deepStrictEqual(V.moveFavorite(['a', 'b'], 'a', -1), ['a', 'b']);

// Reports over time buckets.
const orders = [
  { date: '2026-12-14', total: '10.00' }, { date: '2026-12-14', total: 5 },
  { date: '2026-12-15', total: '7.50' }, { date: '2026-11-02', total: '3' },
  { date: 'junk', total: '99' }
];
assert.deepStrictEqual(V.ordersOverTime(orders, 'day'), [
  { period: '2026-11-02', orders: 1, total: 3 },
  { period: '2026-12-14', orders: 2, total: 15 },
  { period: '2026-12-15', orders: 1, total: 7.5 }
]);
assert.deepStrictEqual(V.ordersOverTime(orders, 'month').map(r => r.period),
  ['2026-11', '2026-12']);
assert.strictEqual(V.ordersOverTime(orders, 'week')[0].period, '2026-11-02'); // Monday

// Additional + custom reports.
const d = Demo.demoData();
const add = V.additionalReports(d);
assert.ok(add.no_image.length >= 1 && add.inactive.length === 1);
assert.ok(add.top_customers.length >= 1 && add.coupon_usage.length === d.coupons.length);
const cr = V.customReport(d.orders, { text: 'sam', columns: ['id', 'customer'] });
assert.strictEqual(cr.length, 1);
assert.deepStrictEqual(Object.keys(cr[0]), ['id', 'customer']);
assert.strictEqual(V.customReport(d.products, { status: 0 }).length, 1);
assert.strictEqual(V.customReport(d.orders, { from: '2026-12-15' }).length, 2);

// SQL classification.
assert.strictEqual(V.sqlKind('SELECT * FROM products'), 'read');
assert.strictEqual(V.sqlKind('  update products set x=1'), 'write');
assert.strictEqual(V.sqlKind('DROP TABLE products'), 'destroy');
assert.strictEqual(V.sqlKind('-- note\nDELETE FROM orders'), 'write');
assert.strictEqual(V.isSensitiveKey('admin_pass'), false); // 'pass' alone is not flagged
assert.strictEqual(V.isSensitiveKey('SMTP_PASSWORD'), true);
assert.strictEqual(V.isSensitiveKey('api_key'), true);

// Scheduled next run.
const next = V.nextRunFor({ frequency: 'daily', time: '02:00' }, new Date('2026-12-16T10:00:00'));
assert.strictEqual(next.getDate(), 17);

// catalog_meta normalization tolerates missing/alt keys.
const meta = V.normalizeMeta({ salemakers: [{ id: 1 }], types: [{ id: 2 }] });
assert.strictEqual(meta.salemakers.length, 1);
assert.strictEqual(meta.product_types.length, 1);
assert.deepStrictEqual(meta.currencies, []);

// Demo data covers every new view.
for (const k of ['meta', 'emailTemplates', 'adminUsers', 'adminProfiles', 'adminProfilePages',
  'diagnostics', 'compatibility', 'logs', 'backups', 'autobackup', 'rawTables',
  'rawTableData', 'ftpQueue', 'shippingLabels'])
  assert.ok(d[k] !== undefined, 'demo missing ' + k);
for (const k of ['product_types', 'salemakers', 'languages', 'currencies', 'tax_classes',
  'tax_rates', 'geo_zones', 'countries', 'order_statuses'])
  assert.ok(d.meta[k].length >= 1, 'demo meta missing ' + k);
assert.ok(d.emailTemplates.every(t => t.content && Array.isArray(t.placeholders)));
assert.ok(d.adminUsers.every(u => !('password' in u) && !('hash' in u)));
assert.ok(d.compatibility.checks.length >= 3);
for (const t of ['program', 'import', 'sql', 'outgoing']) assert.ok(d.logs[t].length >= 1);

// FAQ covers the required topics, offline.
const faqText = V.FAQ.map(f => f[1] + ' ' + f[2]).join(' ').toLowerCase();
for (const topic of ['token', 'fully unlocked', 'multiple computers', 'no trial', 'no advertise popup', 'staging',
  'pending', 'all products', 'database fields', 'email templates', 'backup',
  'create an order', 'shipping labels', 'restore', 'superuser', 'appimage',
  '--appimage-extract-and-run', 'smartscreen', 'run anyway', 'demo mode', 'invalidates'])
  assert.ok(faqText.includes(topic), 'FAQ missing topic: ' + topic);

assert.strictEqual(V.taskDue({ enabled: true, frequency: 'daily', time: '02:00' },
  new Date('2026-12-16T03:00:00')), true);
assert.strictEqual(V.taskDue({ enabled: true, frequency: 'daily', time: '02:00',
  lastRun: '2026-12-16T02:01:00' }, new Date('2026-12-16T03:00:00')), false);
assert.strictEqual(V.taskDue({ enabled: false, frequency: 'daily', time: '02:00' },
  new Date('2026-12-16T03:00:00')), false);

// Diagnostic rows flatten nested JSON into readable rows (no raw JSON).
const drows = V.diagRows({ ok: true, plugin_version: '3.2.0', php_version: '8.3.37',
  counts: { products: 60578, orders: 22806 },
  writable_dirs: { images: { exists: true, writable: false } },
  extensions: { gd: true, zip: false },
  disk_free_bytes: 21474836480,
  shipping_labels: { available: true, plugin: 'zenX Shipping Labels', tables: ['a', 'b'] } });
const dtext = drows.map(r => r.check + '=' + r.value).join('|');
assert.ok(!dtext.includes('{'), 'diag rows must not contain raw JSON');
assert.ok(dtext.includes('counts — products=60,578'), dtext);
assert.ok(dtext.includes('writable dirs — images — writable=no ✘'), dtext);
assert.ok(dtext.includes('extensions — gd=yes ✔'), dtext);
assert.ok(dtext.includes('disk free=20.0 GB'), dtext);
assert.ok(dtext.includes('shipping labels — tables=a, b'), dtext);

// eBay export rows + QuickBooks IIF/CSV builders.
const er = V.ebayRows([{ name: 'x'.repeat(100), model: 'M1', price: 9.5, quantity: 3, status: 1, manufacturer: 'Acme' },
  { name: 'Inactive', model: 'M2', price: 1, quantity: 0, status: 0 }],
  { activeOnly: true, categoryId: '123', imageUrl: () => 'https://example.com/a.jpg' });
assert.strictEqual(er.length, 1);
assert.strictEqual(er[0]['*Title'].length, 80);
assert.strictEqual(er[0].SKU, 'M1');
assert.strictEqual(er[0]['*StartPrice'], '9.50');
assert.strictEqual(er[0].PicURL, 'https://example.com/a.jpg');
const iif = V.qbIif({ customers: [{ id: 1, firstname: 'Sam', lastname: 'Builder', email: 's@x.com' }],
  products: [{ model: 'M1', name: 'Widget', price: 9.5, quantity: 3 }],
  orders: [{ id: 22804, customer: 'Sam Builder', date: '2026-12-15', total: '657.29', payment_method: 'Credit Card' },
           { id: 22801, customer: 'Quote Only', date: '2026-12-13', total: '727.10', payment_method: 'Quote Only' }] },
  { salesAccount: 'Sales' });
assert.ok(iif.includes('!CUST') && iif.includes('Sam Builder'));
assert.ok(iif.includes('INVITEM\tM1\tWidget\t9.50'));
assert.ok(iif.includes('TRNS\tINVOICE\t12/15/2026'));
assert.ok(iif.includes('TRNS\tPAYMENT'));
assert.ok(!iif.includes('22801'), 'quote-only orders skipped in IIF');
assert.strictEqual(V.qbCsvRows('invoices', { orders: [{ id: 1, customer: 'A', date: '2026-12-15', total: 10, payment_method: 'Card' }] }).length, 1);
assert.strictEqual(V.qbCsvRows('customers', { customers: [{ id: 2, firstname: 'Jo', lastname: 'Lee' }] })[0].Customer, 'Jo Lee');

// Open Admin path: folder name, slashes, full URL, subfolder store.
assert.strictEqual(V.normalizeAdminPath('Jimmies_Admin', 'https://shop.example.com'), 'Jimmies_Admin');
assert.strictEqual(V.normalizeAdminPath('/my-admin/', 'https://shop.example.com'), 'my-admin');
assert.strictEqual(V.normalizeAdminPath('https://shop.example.com/Jimmies_Admin/index.php', 'https://shop.example.com'), 'Jimmies_Admin');
assert.strictEqual(V.normalizeAdminPath('https://shop.example.com/store/secret-admin/', 'https://shop.example.com/store'), 'secret-admin');
assert.strictEqual(V.normalizeAdminPath('', 'https://shop.example.com'), '');
assert.strictEqual(V.normalizeAdminPath('admin', 'https://shop.example.com'), 'admin');
// Demo option values carry their option name.
const demo = Demo.demoData();
assert.ok(demo.option_values.every(v => v.option_name), 'demo values have option names');
assert.strictEqual(demo.option_values.filter(v => v.name === '- Please Choose -').length, 2);

console.log('views32 tests passed (ribbon, favorites, reports, SQL guard, demo coverage, FAQ)');
