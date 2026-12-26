// Critical bugs 2026-12-24 (desktop side): semicolon CSV, category
// names import, fractional qty, invoice addresses, revenue statuses,
// order attribute fidelity / preserved totals / payment+notify payload
// helpers. Plugin side: plugin/test-critical-bugs-harness.php.
const assert = require('assert');
const { parseCsv, detectDelimiter } = require('../src/csv');
const V = require('../src/views32');

// --- semicolon / tab / pipe CSV ---
assert.strictEqual(detectDelimiter('id;name;price\n1;A;2'), ';');
assert.strictEqual(detectDelimiter('id,name,price\n1,A,2'), ',');
assert.strictEqual(detectDelimiter('id\tname\tprice'), '\t');
assert.deepStrictEqual(parseCsv('id;name;price\r\n1;"Knife; Shark";21,79\r\n2;Plain;3'),
  [{ id: '1', name: 'Knife; Shark', price: '21,79' }, { id: '2', name: 'Plain', price: '3' }]);
assert.deepStrictEqual(parseCsv('id\tname\n1\tA'), [{ id: '1', name: 'A' }]);
// Quoted commas do not fool detection.
assert.strictEqual(detectDelimiter('id;name\n1;"a,b,c"'), ';');

// --- decimal-comma import numbers ---
assert.strictEqual(V.parseImportNumber('21,79'), 21.79);
assert.strictEqual(V.parseImportNumber('1,234.56'), 1234.56);
assert.strictEqual(V.parseImportNumber('12.5'), 12.5);
assert.ok(isNaN(V.parseImportNumber('abc')));

// --- category names / paths / ids import ---
const cats = [
  { id: 9, name: 'Flooring', path: 'Flooring' },
  { id: 13, name: 'Vinyl Plank', path: 'Flooring > Vinyl Plank' },
  { id: 20, name: 'Cabinets', path: 'Cabinets' }];
assert.deepStrictEqual(V.resolveCategoryImport('9|13', cats),
  { ids: ['9', '13'], unresolved: [] });
assert.deepStrictEqual(V.resolveCategoryImport('Flooring', cats).ids, ['9']);
assert.deepStrictEqual(V.resolveCategoryImport('Flooring > Vinyl Plank', cats).ids, ['13']);
assert.deepStrictEqual(V.resolveCategoryImport('flooring; Cabinets', cats).ids, ['9', '20']);
assert.deepStrictEqual(V.resolveCategoryImport('Flooring|Nope', cats),
  { ids: ['9'], unresolved: ['Nope'] });
assert.deepStrictEqual(V.resolveCategoryImport('', cats), { ids: [], unresolved: [] });

// --- revenue excludes cancelled/refunded/quote ---
assert.strictEqual(V.isRevenueOrder({ status: 'Cancelled' }), false);
assert.strictEqual(V.isRevenueOrder({ status: 'Refunded' }), false);
assert.strictEqual(V.isRevenueOrder({ status: 'Quote' }), false);
assert.strictEqual(V.isRevenueOrder({ status: 'Delivered' }), true);
const overTime = V.ordersOverTime([
  { date: '2026-12-14', total: 100, status: 'Delivered' },
  { date: '2026-12-14', total: 999, status: 'Cancelled' },
  { date: '2026-12-14', total: 50, status: 'Refunded' }], 'day');
assert.deepStrictEqual(overTime, [{ period: '2026-12-14', orders: 1, total: 100 }]);
const addl = V.additionalReports({ products: [], customers: [], coupons: [], orders: [
  { customer: 'Sam', total: 100, status: 'Delivered' },
  { customer: 'Sam', total: 900, status: 'Cancelled' }] });
assert.strictEqual(addl.top_customers[0].total, 100);

// --- order detail normalization: attribute values + fidelity ---
const detail = V.normalizeOrderDetail({
  order: { orders_id: 500, customers_name: 'Sam Builder',
    customers_email_address: 'sam@example.com', orders_status: 2,
    status_name: 'Processing', payment_method: 'Credit Card',
    billing_name: 'Sam Builder', billing_street_address: '1 Main St',
    billing_city: 'Hudson', billing_state: 'FL', billing_postcode: '34667',
    billing_country: 'United States',
    delivery_name: 'Sam Builder', delivery_street_address: '2 Job Site Rd',
    delivery_city: 'Brooksville', delivery_state: 'FL',
    delivery_postcode: '34601', delivery_country: 'United States',
    order_total: 92 },
  products: [{ orders_products_id: 50, products_id: 101,
    products_name: 'Widget', products_model: 'A-1', products_price: 90,
    final_price: 100, products_quantity: 2.5, products_tax: 7,
    onetime_charges: 5, products_prid: '101',
    attributes: [{ products_options: 'Color',
      products_options_values: 'Honey Pecan', options_values_price: 10,
      price_prefix: '+', products_attributes_weight: 2.5,
      attributes_discounted: 0, attributes_price_onetime: 3 }] }],
  totals: [
    { title: 'Sub-Total:', value: 250, class: 'ot_subtotal' },
    { title: 'Coupon SAVE10:', value: -10, class: 'ot_coupon' },
    { title: 'Tax:', value: 17.5, class: 'ot_tax' },
    { title: 'Total:', value: 257.5, class: 'ot_total' }],
  history: [] });
assert.strictEqual(detail.products[0].attributes, 'Color: Honey Pecan');
assert.strictEqual(detail.products[0].qty, 2.5);
assert.strictEqual(detail.products[0].tax, 7);
assert.strictEqual(detail.products[0].attribute_rows[0].attributes_discounted, 0);
assert.deepStrictEqual(V.preservedTotals(detail).map(t => t.class), ['ot_coupon']);

// --- order item save: base price neither lost nor double-counted ---
const item = V.orderItemForSave(detail.products[0]);
assert.strictEqual(item.price, 90); // base, attribute +10 reapplies server-side
assert.strictEqual(item.qty, 2.5);
assert.strictEqual(item.attributes[0].products_options_values, 'Honey Pecan');
const edited = V.orderItemForSave({ ...detail.products[0], price: 110 });
assert.strictEqual(edited.price, 100); // +10 user edit lands on base

// --- invoice / packing addresses ---
global.state = { storeName: 'Test Store' };
global.esc = v => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;');
global.money = v => '$' + (+v || 0).toFixed(2);
global.lsGet = (k, d) => d;
const invoice = V.orderDocHtml(detail, 'invoice');
assert.ok(invoice.includes('Bill to') && invoice.includes('1 Main St')
  && invoice.includes('Hudson'), 'invoice bill-to address');
assert.ok(invoice.includes('Ship to') && invoice.includes('2 Job Site Rd')
  && invoice.includes('Brooksville'), 'invoice ship-to address');
const packing = V.orderDocHtml(detail, 'packing');
assert.ok(packing.includes('Ship to') && packing.includes('2 Job Site Rd'),
  'packing ship-to address');
assert.ok(!packing.includes('Coupon SAVE10'), 'packing hides prices/totals');

console.log('critical-bugs tests passed');
