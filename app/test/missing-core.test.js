// Missing-core build (2026-12-24): gross price, smart rounding, mass
// changer, advanced filters, import mapping, search relevancy, report
// designer, app access control, i18n fallback, script validation.
const assert = require('assert');
const C = require('../src/core');

// Gross/net round-trip.
assert.strictEqual(C.grossFromNet(100, 7), 107);
assert.strictEqual(C.netFromGross(107, 7), 100);
assert.strictEqual(C.netFromGross(10.7, 7), 10);
assert.strictEqual(C.grossFromNet(50, 0), 50);

// Smart rounding modes.
assert.strictEqual(C.smartRound(10.20, '99'), 10.99);
assert.strictEqual(C.smartRound(10.99, '99'), 10.99);
assert.strictEqual(C.smartRound(10.10, '95'), 10.95);
assert.strictEqual(C.smartRound(10.60, 'whole'), 11);
assert.strictEqual(C.smartRound(10.03, 'nickel'), 10.05);
assert.strictEqual(C.smartRound(10.06, 'dime'), 10.10);
assert.strictEqual(C.smartRound(10.13, 'quarter'), 10.25);
assert.strictEqual(C.smartRound(0, '99'), 0);

// Mass changer ops.
const p = { id: 1, model: 'A', name: 'Knife', price: 100, quantity: 10, status: 1 };
assert.strictEqual(C.massApply(p, { field: 'price', op: 'pct', value: 10 }), 110);
assert.strictEqual(C.massApply(p, { field: 'price', op: 'pct', value: -10 }), 90);
assert.strictEqual(C.massApply(p, { field: 'price', op: 'special_pct', value: 25 }), 75);
assert.strictEqual(C.massApply(p, { field: 'quantity', op: 'qty_pct', value: 50 }), 15);
assert.strictEqual(C.massApply(p, { field: 'quantity', op: 'qty_pct', value: -50 }), 5);
assert.strictEqual(C.massApply({ ...p, price: 10.20 }, { field: 'price', op: 'smart', value: 0, smartMode: '99' }), 10.99);
assert.strictEqual(C.massApply(p, { field: 'name', op: 'append', value: ' Pro' }), 'Knife Pro');
assert.strictEqual(C.massApply(p, { field: 'name', op: 'prepend', value: 'Pro ' }), 'Pro Knife');
assert.strictEqual(C.massApply(p, { field: 'status', op: 'toggle' }), 0);
assert.strictEqual(C.massApply(p, { field: 'price', op: 'set', value: 107, gross: true, taxPct: 7 }), 100);
const prev = C.massPreview([p, { ...p, id: 2, model: 'B', price: 100 }],
  { field: 'price', op: 'pct', value: 10 });
assert.strictEqual(prev.length, 2);
assert.strictEqual(prev[0].before, 100);
assert.strictEqual(prev[0].after, 110);

// Advanced filters: ops + AND/OR left-to-right.
const rows = [
  { id: 1, name: 'Red Knife', price: 50, status: 1 },
  { id: 2, name: 'Blue Knife', price: 150, status: 0 },
  { id: 3, name: 'Green Mat', price: 20, status: 1 }
];
assert.strictEqual(C.applyAdvancedFilter(rows,
  [{ field: 'price', op: '>', value: '40' }]).length, 2);
assert.strictEqual(C.applyAdvancedFilter(rows, [
  { field: 'status', op: '=', value: '1' },
  { join: 'AND', field: 'name', op: 'contains', value: 'knife' }]).length, 1);
assert.strictEqual(C.applyAdvancedFilter(rows, [
  { field: 'price', op: '>=', value: '10' },
  { join: 'AND', field: 'price', op: '<=', value: '60' }]).length, 2);
assert.strictEqual(C.applyAdvancedFilter(rows, [
  { field: 'name', op: 'starts', value: 'red' },
  { join: 'OR', field: 'price', op: '>=', value: '150' }]).length, 2);
assert.strictEqual(C.applyAdvancedFilter(rows,
  [{ field: 'barcode', op: 'empty', value: '' }]).length, 3);
assert.strictEqual(C.filterMatch({ a: 'y' }, { field: 'a', op: 'in', value: 'x,y|z' }), true);

// Import field guessing + mapping.
assert.strictEqual(C.guessImportField('SKU'), 'model');
assert.strictEqual(C.guessImportField('products_model'), 'model');
assert.strictEqual(C.guessImportField('Retail Price'), 'price');
assert.strictEqual(C.guessImportField('Qty'), 'quantity');
assert.strictEqual(C.guessImportField('Category Path'), 'categories');
assert.strictEqual(C.guessImportField('Image URL'), 'image');
assert.strictEqual(C.guessImportField('qty_discount_qty'), 'qty_discount_qty');
assert.strictEqual(C.guessImportField('Whatever'), 'ignore');
const mapped = C.mapImportRow(['A-1', 'Knife', '9.99'],
  { 0: 'model', 1: 'name', 2: 'price' });
assert.deepStrictEqual(mapped, { model: 'A-1', name: 'Knife', price: '9.99' });

// Search relevancy: exact model beats name contains beats description.
const exact = C.searchScore('knife', { id: 5, model: 'KNIFE', name: 'Other' });
const inName = C.searchScore('knife', { id: 6, model: 'X', name: 'Big Knife' });
const inDesc = C.searchScore('knife', { id: 7, model: 'Y', name: 'Mat', description: 'for knife work' });
assert.ok(exact > inName && inName > inDesc && inDesc > 0);
assert.strictEqual(C.searchScore('zzz', { id: 5, model: 'KNIFE', name: 'Other' }), 0);

// Report designer aggregation.
const designed = C.designReport([
  { status: 'Pending', total: 100 }, { status: 'Pending', total: 50 },
  { status: 'Shipped', total: 200 }
], { groupBy: 'status', metric: 'total' });
assert.strictEqual(designed[0].group, 'Shipped');
assert.strictEqual(designed[0].sum, 200);
assert.strictEqual(designed[1].group, 'Pending');
assert.strictEqual(designed[1].rows, 2);
assert.strictEqual(designed[1].sum, 150);
assert.strictEqual(designed[1].average, 75);

// Access control roles + PIN hashing (local lock only).
assert.strictEqual(C.roleAllows('viewer', 'viewer'), true);
assert.strictEqual(C.roleAllows('viewer', 'editor'), false);
assert.strictEqual(C.roleAllows('editor', 'editor'), true);
assert.strictEqual(C.roleAllows('editor', 'admin'), false);
assert.strictEqual(C.roleAllows('admin', 'admin'), true);
assert.strictEqual(C.actionNeedsRole('products'), 'viewer');
assert.strictEqual(C.actionNeedsRole('bulk_products'), 'editor');
assert.strictEqual(C.actionNeedsRole('custom_sql', { sql: 'UPDATE products SET x=1' }), 'admin');
assert.strictEqual(C.actionNeedsRole('raw_delete'), 'admin');
assert.strictEqual(C.actionNeedsRole('custom_sql', { sql: 'SELECT 1' }), 'viewer');
assert.notStrictEqual(C.hashPin('1234', 'salt'), C.hashPin('1235', 'salt'));
assert.strictEqual(C.hashPin('1234', 'salt'), C.hashPin('1234', 'salt'));

// i18n: known keys translate, unknown fall back to English/key.
assert.strictEqual(C.tr('Customers', 'es'), 'Clientes');
assert.strictEqual(C.tr('Customers', 'fr'), 'Clients');
assert.strictEqual(C.tr('Customers', 'de'), 'Kunden');
assert.strictEqual(C.tr('No Such Label', 'es'), 'No Such Label');
assert.strictEqual(C.tr('Customers', 'en'), 'Customers');

// Script validation.
assert.deepStrictEqual(C.validateScriptSteps(
  [ { kind: 'pull' }, { kind: 'notify', message: 'hi' } ]), []);
assert.ok(C.validateScriptSteps([{ kind: 'sql', sql: '' }]).length);
assert.ok(C.validateScriptSteps([{ kind: 'bogus' }]).length);
assert.deepStrictEqual(C.validateScriptSteps([]), []);

console.log('missing-core.test.js: all assertions passed');
