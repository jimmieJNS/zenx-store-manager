const assert = require('assert');
const F = require('../src/formats');

(async () => {
  const cols = ['id', 'model', 'name', 'price', 'note'];
  const rows = [
    { id: 101, model: '101-SK', name: 'Shark Knife & "Pro" <Deluxe>', price: '21.79', note: "it's 5 > 3" },
    { id: 102, model: '007', name: 'Café Ünïcode — plank', price: '2.69', note: '' },
    { id: 103, model: '11024', name: 'Seam Tape', price: '34.58', note: 'line1' }
  ];

  // XML round-trip
  const xml = F.toXml(rows, cols, 'products');
  assert.ok(xml.startsWith('<?xml'));
  assert.ok(xml.includes('<products>') && xml.includes('<row>'));
  const back = F.parseXml(xml);
  assert.strictEqual(back.length, 3);
  assert.strictEqual(back[0].name, 'Shark Knife & "Pro" <Deluxe>');
  assert.strictEqual(back[0].note, "it's 5 > 3");
  assert.strictEqual(back[1].model, '007');
  assert.strictEqual(back[1].name, 'Café Ünïcode — plank');
  assert.strictEqual(back[2].price, '34.58');

  // XML from another tool (attributes + CDATA)
  const foreign = F.parseXml('<catalog><item sku="A1"><name><![CDATA[Tom & Jerry]]></name><price>9.99</price></item>' +
    '<item sku="B2"><name>Plain</name><price>1.00</price></item></catalog>');
  assert.deepStrictEqual(foreign, [
    { sku: 'A1', name: 'Tom & Jerry', price: '9.99' },
    { sku: 'B2', name: 'Plain', price: '1.00' }]);

  // XLSX write (store method) -> parse round-trip
  const xlsx = F.toXlsx(rows, cols);
  assert.strictEqual(xlsx[0], 0x50); assert.strictEqual(xlsx[1], 0x4B); // PK
  const names = F._internals.zipReadEntries(xlsx).map(e => e.name);
  for (const n of ['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/worksheets/sheet1.xml'])
    assert.ok(names.includes(n), 'missing part ' + n);
  const xback = await F.parseXlsx(xlsx);
  assert.strictEqual(xback.length, 3);
  assert.strictEqual(xback[0].id, '101');
  assert.strictEqual(xback[0].model, '101-SK');
  assert.strictEqual(xback[0].name, 'Shark Knife & "Pro" <Deluxe>');
  assert.strictEqual(xback[0].price, '21.79');
  assert.strictEqual(xback[1].model, '007'); // leading zeros preserved (text cell)
  assert.strictEqual(xback[1].name, 'Café Ünïcode — plank');

  // XLSX deflated (method 8) -> parse via zlib inflateRawSync path
  const xlsxZ = F.toXlsx(rows, cols, { compress: true });
  assert.ok(F._internals.zipReadEntries(xlsxZ).every(e => e.method === 8));
  const zback = await F.parseXlsx(xlsxZ);
  assert.deepStrictEqual(zback, xback);

  // Empty + base64 helpers
  assert.deepStrictEqual(await F.parseXlsx(F.toXlsx([], cols)), []);
  assert.deepStrictEqual(F.parseXml(F.toXml([], cols, 'products')), []);
  assert.deepStrictEqual([...F.base64ToBytes(F.bytesToBase64(xlsx))], [...xlsx]);

  // CRC32 known vector
  assert.strictEqual(F.crc32(new TextEncoder().encode('123456789')), 0xCBF43926);

  console.log('formats tests passed (xml + xlsx round-trips, deflate path, crc32)');
})().catch(e => { console.error(e); process.exit(1); });
