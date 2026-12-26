const assert = require('assert');
const H = require('../src/helpers');

// ---- category tree build + counts ----
const cats = [
  { id: 9, name: 'Flooring', parent_id: 0, sort_order: 1, status: 1 },
  { id: 13, name: 'Vinyl Plank', parent_id: 9, sort_order: 2, status: 1 },
  { id: 15, name: 'SPC', parent_id: 13, sort_order: 1, status: 1 },
  { id: 14, name: 'Carpet', parent_id: 9, sort_order: 3, status: 1 },
  { id: 1, name: 'Tools', parent_id: 0, sort_order: 4, status: 1 },
  { id: 99, name: 'Orphan', parent_id: 12345, sort_order: 5, status: 1 }
];
const products = [
  { id: 1, categories: '9|13|15' }, { id: 2, categories: '13' },
  { id: 3, categories: '1' }, { id: 4, categories: '' }, { id: 5, categories: '14|14' }
];
const tree = H.buildTree(cats, products);
assert.deepStrictEqual(tree.roots.map(n => n.id), ['9', '1']); // real top level only, sort order kept
assert.deepStrictEqual(tree.orphans.map(n => n.id), ['99']); // missing parent -> orphan group, never above roots
assert.strictEqual(tree.byId.get('15').direct, 1);
assert.strictEqual(tree.byId.get('13').direct, 2);
assert.strictEqual(tree.byId.get('13').total, 3); // 2 direct + 1 in SPC
assert.strictEqual(tree.byId.get('9').direct, 1);
assert.strictEqual(tree.byId.get('9').total, 5); // 1 + Vinyl(3) + Carpet(1... counted twice-listed product once per listing)
assert.deepStrictEqual(H.descendantIds(tree.byId, 9).sort(), ['13', '14', '15']);
assert.strictEqual(H.isDescendant(tree.byId, 9, 15), true);
assert.strictEqual(H.isDescendant(tree.byId, 13, 9), false);

// reparent rules: no self, no descendant (cycle), top level + sibling ok
assert.strictEqual(H.canReparent(tree.byId, 9, 15), false);
assert.strictEqual(H.canReparent(tree.byId, 9, 9), false);
assert.strictEqual(H.canReparent(tree.byId, 13, 0), true);
assert.strictEqual(H.canReparent(tree.byId, 14, 13), true);
assert.strictEqual(H.canReparent(tree.byId, 14, 424242), false);

// parent cycle in data does not hang or lose nodes
const cyclic = H.buildTree([
  { id: 1, name: 'A', parent_id: 2 }, { id: 2, name: 'B', parent_id: 1 }
], []);
assert.strictEqual(cyclic.byId.size, 2);
assert.strictEqual(cyclic.roots.length, 0);
assert.ok(cyclic.orphans.length >= 1); // cycle lands in orphans, not top level

// paths recompute after a move
const moved = JSON.parse(JSON.stringify(cats));
moved.find(c => c.id === 14).parent_id = 1;
H.recomputePaths(moved);
assert.strictEqual(moved.find(c => c.id === 14).path, 'Tools > Carpet');
assert.strictEqual(moved.find(c => c.id === 15).path, 'Flooring > Vinyl Plank > SPC');

// 5k categories stay fast / complete
const many = [{ id: 1, name: 'Root', parent_id: 0, sort_order: 0 }];
for (let i = 2; i <= 5000; i++)
  many.push({ id: i, name: 'Cat ' + i, parent_id: Math.max(1, Math.floor((i - 1) / 3)), sort_order: i % 7 });
const bigTree = H.buildTree(many, [{ id: 1, categories: '5000' }]);
assert.strictEqual(bigTree.byId.size, 5000);
assert.strictEqual(bigTree.byId.get('1').total, 1);

// ---- resize dimension math (scale down only) ----
assert.deepStrictEqual(H.calcResize(2400, 1200, 1200, 1200),
  { width: 1200, height: 600, scale: 0.5, resized: true });
assert.deepStrictEqual(H.calcResize(800, 600, 1200, 1200),
  { width: 800, height: 600, scale: 1, resized: false }); // never upscale
assert.strictEqual(H.calcResize(1000, 3000, 1200, 1200).height, 1200);
assert.strictEqual(H.calcResize(1000, 3000, 1200, 1200).width, 400);
assert.strictEqual(H.calcResize(2000, 1000, 0, 500).width, 1000); // 0 = no limit that side
assert.strictEqual(H.calcResize(3, 3, 1200, 1200).width, 3);

// ---- upload planning ----
const on = { enabled: true, maxWidth: 1200, maxHeight: 1200, quality: 85, format: 'keep' };
let plan = H.planImageUpload('photo.jpg', 3000, 2000, on);
assert.strictEqual(plan.action, 'convert');
assert.deepStrictEqual([plan.width, plan.height], [1200, 800]);
assert.strictEqual(plan.filename, 'photo.jpg');
assert.strictEqual(plan.flattenWhite, true);

plan = H.planImageUpload('photo.png', 800, 600, on); // already fits, keep format
assert.strictEqual(plan.action, 'original');

plan = H.planImageUpload('anim.gif', 3000, 2000, on); // gif + keep = original (animation)
assert.strictEqual(plan.action, 'original');
assert.strictEqual(plan.reason, 'gif-keep');

plan = H.planImageUpload('anim.gif', 3000, 2000, { ...on, format: 'jpeg' }); // first frame convert
assert.strictEqual(plan.action, 'convert');
assert.strictEqual(plan.filename, 'anim.jpg');

plan = H.planImageUpload('photo.PNG', 800, 600, { ...on, format: 'webp' }); // saved webp output allowed again (v3.3.4)
assert.strictEqual(plan.action, 'convert');
assert.strictEqual(plan.filename, 'photo.webp');
assert.strictEqual(plan.format, 'webp');
assert.strictEqual(plan.mime, 'image/webp');
assert.strictEqual(plan.flattenWhite, false);
assert.strictEqual(plan.convertedFromWebp, false);

plan = H.planImageUpload('photo.jpg', 3000, 2000, { ...on, enabled: false }); // resize off
assert.strictEqual(plan.action, 'original');

assert.strictEqual(H.resizeFilename('a.b.png', 'jpeg'), 'a.b.jpg');
assert.strictEqual(H.resizeFilename('photo.jpg', 'keep'), 'photo.jpg');
assert.strictEqual(H.formatFromFilename('x.JPEG'), 'jpeg');
assert.strictEqual(H.formatFromFilename('x.tiff'), '');

// ---- per-type resize request (v3.3.3) ----
const prefBase = { resizeEnabled: true, resizeMaxW: 1200, resizeMaxH: 1200,
  resizeQuality: 85, resizeFormat: 'keep',
  resizeCategoryMaxW: 0, resizeCategoryMaxH: 0, resizeCategoryQuality: 90,
  resizeManufacturerMaxW: 0, resizeManufacturerMaxH: 0, resizeManufacturerQuality: 90,
  resizeAttributeMaxW: 0, resizeAttributeMaxH: 0, resizeAttributeQuality: 90 };
// 0/0 = use the store's per-type setting (no client resize sent);
// convert_webp_to_jpg is always sent, explicitly false by default so
// the plugin keeps WebP as WebP (v3.3.4)
assert.deepStrictEqual(H.imageResizeRequest(prefBase, 'categories'),
  { image_type: 'categories', convert_webp_to_jpg: false, convert_avif_to_jpg: false });
assert.deepStrictEqual(H.imageResizeRequest(prefBase, 'attributes'),
  { image_type: 'attributes', convert_webp_to_jpg: false, convert_avif_to_jpg: false });
// a desktop size is sent as a further cap
assert.deepStrictEqual(H.imageResizeRequest(
  { ...prefBase, resizeCategoryMaxW: 800, resizeCategoryMaxH: 800 }, 'categories'),
  { image_type: 'categories', convert_webp_to_jpg: false, convert_avif_to_jpg: false, resize: { max_width: 800, max_height: 800, quality: 90, format: 'keep' } });
assert.deepStrictEqual(H.imageResizeRequest(
  { ...prefBase, resizeAttributeMaxW: 600 }, 'attributes'),
  { image_type: 'attributes', convert_webp_to_jpg: false, convert_avif_to_jpg: false, resize: { max_width: 600, max_height: 0, quality: 90, format: 'keep' } });
// master OFF uncaps that picture server-side too
assert.deepStrictEqual(H.imageResizeRequest(
  { ...prefBase, resizeEnabled: false }, 'categories'),
  { image_type: 'categories', server_resize: 'off', convert_webp_to_jpg: false, convert_avif_to_jpg: false });
// opt-in rides through every shape, resize off included
assert.deepStrictEqual(H.imageResizeRequest(
  { ...prefBase, convertWebpToJpg: true }, 'categories'),
  { image_type: 'categories', convert_webp_to_jpg: true, convert_avif_to_jpg: true });
assert.deepStrictEqual(H.imageResizeRequest(
  { ...prefBase, convertWebpToJpg: true, resizeEnabled: false }, 'attributes'),
  { image_type: 'attributes', server_resize: 'off', convert_webp_to_jpg: true, convert_avif_to_jpg: true });
// products keep the panel/prefs size + format; unknown type = products
assert.deepStrictEqual(H.imageResizeRequest(prefBase, 'products'),
  { image_type: 'products', convert_webp_to_jpg: false, convert_avif_to_jpg: false, resize: { max_width: 1200, max_height: 1200, quality: 85, format: 'keep' } });
assert.strictEqual(H.imageResizeRequest(prefBase, 'bogus').image_type, 'products');

// ---- view layout: Products=all, Categories=tree+its products, Manufacturers=only manufacturers ----
assert.deepStrictEqual(H.viewLayout('products'),
  { showTree: true, showInspector: true, productHost: 'products', clearCategory: true });
assert.deepStrictEqual(H.viewLayout('categories'),
  { showTree: true, showInspector: true, productHost: 'categories', clearCategory: false });
assert.deepStrictEqual(H.viewLayout('manufacturers'),
  { showTree: false, showInspector: false, productHost: null, clearCategory: false });
assert.strictEqual(H.viewLayout('orders').productHost, null);

// ---- all product fields (v3.1.0) ----
assert.strictEqual(H.fieldKind('int(11)'), 'int');
assert.strictEqual(H.fieldKind('tinyint(1)'), 'int'); // flags can hold 0..3
assert.strictEqual(H.fieldKind('decimal(15,4)'), 'decimal');
assert.strictEqual(H.fieldKind('text'), 'textarea');
assert.strictEqual(H.fieldKind('datetime'), 'datetime');
assert.strictEqual(H.fieldKind('date'), 'date');
assert.strictEqual(H.fieldKind('varchar(64)'), 'text');
assert.strictEqual(H.coerceFieldValue('int(11)', '42'), 42);
assert.strictEqual(H.coerceFieldValue('decimal(15,4)', '2.69'), 2.69);
assert.strictEqual(H.coerceFieldValue('varchar(64)', '101-SK'), '101-SK');
assert.strictEqual(H.coerceFieldValue('datetime', '', true), null);
assert.strictEqual(H.coerceFieldValue('int(11)', 'junk'), 0);

// ---- installed-plugin classification (House Credit was "core module") ----
assert.strictEqual(H.classifyPluginModule('jns_house_credit', 'payment'), 'zenX');
assert.strictEqual(H.classifyPluginModule('zenx_check', 'payment'), 'zenX');
assert.strictEqual(H.classifyPluginModule('zenxeliteshipper', 'shipping'), 'zenX');
assert.strictEqual(H.classifyPluginModule('ot_zenx_store_credit', 'order_total'), 'zenX');
assert.strictEqual(H.classifyPluginModule('flat', 'shipping'), 'core-module');
assert.strictEqual(H.classifyPluginModule('freeoptions', 'shipping'), 'core-module');
assert.strictEqual(H.classifyPluginModule('ot_coupon', 'order_total'), 'core-module');
assert.strictEqual(H.classifyPluginModule('ot_group_pricing', 'order_total'), 'core-module');
assert.strictEqual(H.classifyPluginModule('ot_shipping', 'order_total'), 'core-module');
assert.strictEqual(H.classifyPluginModule('ot_paymentmodulefee', 'order_total'), 'third-party');
assert.strictEqual(H.classifyPluginModule('paypalr', 'payment'), 'third-party');
assert.strictEqual(H.classifyPluginModule('posinstorecard', 'payment'), 'third-party');
assert.strictEqual(H.classifyPluginModule('zelle', 'payment'), 'third-party');
assert.strictEqual(H.pluginModuleDisplayName('jns_house_credit', 'zenX'), 'zenX House Credit');
assert.strictEqual(H.pluginModuleDisplayName('ot_coupon', 'core-module'), 'Coupon');
// Old-server list: everything non-zenX labelled core-module gets fixed;
// a server zenX verdict (ot_insurance ships in ZenxShipping) is trusted.
const norm = H.normalizePluginList([
  { id: 'jns_house_credit', name: 'Jns House Credit', type: 'core-module', source: 'payment', status: 1 },
  { id: 'ot_insurance', name: 'zenX Insurance', type: 'zenX', source: 'order_total', status: 1 },
  { id: 'ot_paymentmodulefee', name: 'Ot Paymentmodulefee', type: 'core-module', source: 'order_total', status: 1 },
  { id: 'flat', name: 'Flat', type: 'core-module', source: 'shipping', status: 1 },
  { id: 'JnsChecks', name: 'Zen Books', type: 'third-party', source: 'plugin_control', author: 'JNS', status: 1 }
]);
assert.deepStrictEqual(norm.map(p => [p.id, p.name, p.type]), [
  ['jns_house_credit', 'zenX House Credit', 'zenX'],
  ['ot_insurance', 'zenX Insurance', 'zenX'],
  ['ot_paymentmodulefee', 'Paymentmodulefee', 'third-party'],
  ['flat', 'Flat', 'core-module'],
  ['ZenxChecks', 'Zen Books', 'zenX']
]);

// WebP is kept by default (v3.3.4): no convertWebpToJpg = no JPG,
// whatever the resize/format setting (an explicit png format still
// converts to png, just never claims a JPG conversion).
for (const opts of [{ enabled: false, format: 'keep' },
                    { enabled: true, maxWidth: 1200, maxHeight: 1200, format: 'keep' },
                    { enabled: true, maxWidth: 1200, maxHeight: 1200, format: 'webp' },
                    { enabled: false, format: 'webp' }]) {
  const plan = H.planImageUpload('photo.webp', 800, 600, opts);
  assert.strictEqual(plan.action, 'original');
  assert.strictEqual(plan.filename, 'photo.webp');
  assert.strictEqual(plan.format, 'webp');
  assert.ok(!plan.convertedFromWebp);
}
const webpToPng = H.planImageUpload('photo.webp', 800, 600,
  { enabled: true, maxWidth: 1200, maxHeight: 1200, format: 'png' });
assert.deepStrictEqual([webpToPng.filename, webpToPng.convertedFromWebp], ['photo.png', false]);
// Kept WebP that needs resizing re-encodes as WebP at the set quality.
const bigWebp = H.planImageUpload('big.WEBP', 4000, 3000,
  { enabled: true, maxWidth: 1200, maxHeight: 1200, quality: 85, format: 'keep' });
assert.deepStrictEqual([bigWebp.action, bigWebp.width, bigWebp.height, bigWebp.filename],
  ['convert', 1200, 900, 'big.webp']);
assert.strictEqual(bigWebp.format, 'webp');
assert.strictEqual(bigWebp.mime, 'image/webp');
assert.strictEqual(bigWebp.flattenWhite, false);
assert.strictEqual(bigWebp.quality, 85);
assert.strictEqual(bigWebp.convertedFromWebp, false);
// Resize off = the original WebP bytes, however big.
assert.strictEqual(H.planImageUpload('big.webp', 4000, 3000,
  { enabled: false, format: 'keep' }).action, 'original');
// Opt-in converts to JPG under any resize/format setting.
for (const opts of [{ enabled: false, format: 'keep' },
                    { enabled: true, maxWidth: 1200, maxHeight: 1200, format: 'png' },
                    { enabled: true, maxWidth: 1200, maxHeight: 1200, format: 'webp' }]) {
  const plan = H.planImageUpload('photo.webp', 800, 600,
    { ...opts, convertWebpToJpg: true });
  assert.strictEqual(plan.action, 'convert');
  assert.strictEqual(plan.filename, 'photo.jpg');
  assert.strictEqual(plan.format, 'jpeg');
  assert.strictEqual(plan.mime, 'image/jpeg');
  assert.strictEqual(plan.flattenWhite, true);
  assert.strictEqual(plan.quality, 90);
  assert.strictEqual(plan.convertedFromWebp, true);
}
const bigWebpJpg = H.planImageUpload('big.WEBP', 4000, 3000,
  { enabled: true, maxWidth: 1200, maxHeight: 1200, format: 'keep', convertWebpToJpg: true });
assert.deepStrictEqual([bigWebpJpg.width, bigWebpJpg.height, bigWebpJpg.filename], [1200, 900, 'big.jpg']);
// An explicit jpeg output format is a real WebP->JPG conversion too.
assert.strictEqual(H.planImageUpload('photo.webp', 800, 600,
  { enabled: true, format: 'jpeg' }).convertedFromWebp, true);
// A saved 'webp' output preference stores WebP again.
assert.strictEqual(H.planImageUpload('a.png', 800, 600,
  { enabled: true, format: 'webp' }).filename, 'a.webp');
assert.strictEqual(H.webpToJpgFilename('x.webp'), 'x.jpg');
assert.strictEqual(H.webpToJpgFilename('x.png'), 'x.png');
// Demo/local naming follows the setting (category/attribute paths).
assert.strictEqual(H.webpUploadFilename('x.webp', false), 'x.webp');
assert.strictEqual(H.webpUploadFilename('x.webp'), 'x.webp');
assert.strictEqual(H.webpUploadFilename('x.webp', true), 'x.jpg');
assert.strictEqual(H.webpUploadFilename('x.png', true), 'x.png');


// AVIF kept like WebP (v3.3.5): original bytes, server resizes.
for (const opts of [{ enabled: true, maxWidth: 1200, maxHeight: 1200, format: 'keep' },
                    { enabled: false, format: 'keep' },
                    { enabled: true, maxWidth: 1200, maxHeight: 1200, format: 'avif' }]) {
  const plan = H.planImageUpload('photo.avif', 4000, 3000, opts);
  assert.strictEqual(plan.action, 'original');
  assert.strictEqual(plan.filename, 'photo.avif');
  assert.strictEqual(plan.format, 'avif');
  assert.ok(!plan.convertedFromAvif);
}
const avifJpg = H.planImageUpload('photo.AVIF', 4000, 3000,
  { enabled: true, maxWidth: 1200, maxHeight: 1200, format: 'keep', convertWebpToJpg: true });
assert.deepStrictEqual([avifJpg.action, avifJpg.width, avifJpg.filename, avifJpg.convertedFromAvif, avifJpg.convertedFromWebp],
  ['convert', 1200, 'photo.jpg', true, false]);
assert.strictEqual(H.planImageUpload('photo.avif', 800, 600,
  { enabled: true, format: 'jpeg' }).convertedFromAvif, true);
assert.strictEqual(H.webpUploadFilename('x.avif', false), 'x.avif');
assert.strictEqual(H.webpUploadFilename('x.avif', true), 'x.jpg');
assert.strictEqual(H.formatFromFilename('x.avif'), 'avif');
assert.strictEqual(H.mimeForFormat('avif'), 'image/avif');
// AVIF as output target for other formats is never canvas-encoded.
assert.strictEqual(H.planImageUpload('x.png', 800, 600,
  { enabled: true, format: 'avif' }).action, 'original');

console.log('helpers tests passed (tree counts/cycles/5k, resize math, upload planning, view layout, field kinds, plugin classification)');
