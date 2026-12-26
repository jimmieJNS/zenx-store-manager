// Gaps build (2026-12-24): product clone, attribute copy/clear,
// credit memo, Visual Query Builder + SQL format/autocomplete.
const assert = require('assert');
const V = require('../src/views32');

// Clone model suggestion never reuses an existing model.
assert.strictEqual(V.cloneModelSuggestion('ABC-1', []), 'ABC-1-COPY');
assert.strictEqual(V.cloneModelSuggestion('ABC-1', ['ABC-1-COPY']), 'ABC-1-COPY2');
assert.strictEqual(V.cloneModelSuggestion('ABC-1', ['abc-1-copy', 'ABC-1-COPY2']), 'ABC-1-COPY3');
assert.strictEqual(V.cloneModelSuggestion('', []), 'PRODUCT-COPY');

// Attribute copy planning: replace vs merge dedupe by option:value.
const src = [{ option: 'Color', value: 'Red' }, { option: 'Size', value: 'L' }];
const tgt = [{ option: 'Color', value: 'Red' }, { option: 'Finish', value: 'Matte' }];
let plan = V.planAttributeCopy(src, tgt, 'replace');
assert.strictEqual(plan.add.length, 2);
assert.strictEqual(plan.removed, 2);
assert.strictEqual(plan.skip.length, 0);
plan = V.planAttributeCopy(src, tgt, 'merge');
assert.deepStrictEqual(plan.add.map(a => a.value), ['L']);
assert.strictEqual(plan.skip.length, 1);
assert.strictEqual(plan.removed, 0);

// Credit memo negates lines + totals, credit due is positive.
const credit = V.creditMemoLines({
  products: [{ qty: 2, name: 'Knife', model: '101-SK', price: 21.79, attributes: '' },
             { qty: 1, name: 'Tape', model: '11024', price: 34.58, attributes: 'Color: Red' }],
  totals: [{ title: 'Sub-Total:', value: 78.16 }, { title: 'Total:', value: 87.81 }]
});
assert.strictEqual(credit.items[0].price, -21.79);
assert.strictEqual(credit.items[0].lineTotal, -43.58);
assert.strictEqual(credit.totals[1].value, -87.81);
assert.strictEqual(credit.creditDue, 87.81);
// No totals rows: credit due falls back to line sum.
assert.strictEqual(V.creditMemoLines({ products: [{ qty: 3, price: 10 }], totals: [] }).creditDue, 30);

// Visual Query Builder: fields/where/order/limit, escaping, clamping.
let sql = V.buildVisualQuery({ table: 'products',
  fields: ['products_id', 'products_model'],
  where: [{ field: 'products_status', op: '=', value: '1' },
          { join: 'AND', field: 'products_model', op: 'LIKE', value: 'ABC' }],
  orderBy: 'products_id', orderDir: 'DESC', limit: 50 });
assert.strictEqual(sql,
  "SELECT `products_id`, `products_model`\nFROM `products`\nWHERE `products_status` = 1\nAND `products_model` LIKE '%ABC%'\nORDER BY `products_id` DESC\nLIMIT 50");
sql = V.buildVisualQuery({ table: 'orders', fields: [], distinct: true,
  where: [{ field: 'orders_status', op: 'IN', value: '1, 2, 3' },
          { join: 'OR', field: 'customers_name', op: '=', value: "O'Brien" },
          { join: 'AND', field: 'order_total', op: 'BETWEEN', value: '10 and 50' },
          { join: 'AND', field: 'date_purchased', op: 'IS NOT NULL', value: '' }],
  limit: 9999, offset: 20 });
assert.ok(sql.startsWith('SELECT DISTINCT *\nFROM `orders`'));
assert.ok(sql.includes('`orders_status` IN (1, 2, 3)'));
assert.ok(sql.includes("`customers_name` = 'O''Brien'"));
assert.ok(sql.includes('`order_total` BETWEEN 10 AND 50'));
assert.ok(sql.includes('`date_purchased` IS NOT NULL'));
assert.ok(sql.endsWith('LIMIT 500 OFFSET 20'), 'limit clamped to 500: ' + sql);
assert.throws(() => V.buildVisualQuery({ table: 'products; DROP TABLE orders' }), /Bad table/);
assert.throws(() => V.buildVisualQuery({ table: 'products',
  where: [{ field: 'x', op: '=', value: '' }] }), /empty/);
assert.throws(() => V.buildVisualQuery({}), /Pick a table/);

// SQL formatter: clauses split, strings untouched.
assert.strictEqual(
  V.formatSql("select * from products where products_model='A AND B' and products_status=1 order by products_id limit 10"),
  "SELECT *\nFROM products\nWHERE products_model='A AND B'\n  AND products_status=1\nORDER BY products_id\nLIMIT 10");

// Autocomplete: keywords + tables + columns, prefix rules.
const schema = { tables: ['products', 'orders'],
  columnsByTable: { products: ['products_id', 'products_model'] } };
let ac = V.sqlAutocomplete('SELECT * FROM pro', 17, schema);
assert.strictEqual(ac.prefix, 'pro');
assert.ok(ac.suggestions.includes('products'));
ac = V.sqlAutocomplete('SELECT products_m', 17, schema);
assert.ok(ac.suggestions.includes('products_model'));
ac = V.sqlAutocomplete('SEL', 3, schema);
assert.ok(ac.suggestions.includes('SELECT'));
assert.deepStrictEqual(V.sqlAutocomplete('S', 1, schema).suggestions, []);

console.log('gaps.test.js: all assertions passed');
