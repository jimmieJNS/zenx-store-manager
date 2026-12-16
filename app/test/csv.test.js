const assert = require('assert');
const { parseCsv, toCsv } = require('../src/csv');
const rows = parseCsv('id,name,price\r\n1,"Knife, Shark ""Pro""",21.79\r\n2,Plain,3\r\n');
assert.deepStrictEqual(rows, [{ id: '1', name: 'Knife, Shark "Pro"', price: '21.79' }, { id: '2', name: 'Plain', price: '3' }]);
assert.strictEqual(parseCsv(toCsv(rows, ['id', 'name', 'price']))[0].name, 'Knife, Shark "Pro"');
console.log('csv tests passed');
