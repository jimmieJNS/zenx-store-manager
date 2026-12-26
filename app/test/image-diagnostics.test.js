// Image diagnostics (2026-12-24): classification mirror of the plugin
// scan — ok/missing/no_image/external, _MED/_LRG variants, additional
// images, shared category filenames, placeholders, shared-basename
// non-deletable orphans — plus tiles/export/selection helpers and the
// demo dataset shape.
const assert = require('assert');
const V = require('../src/views32');
const demo = require('../src/demo').demoData();

const r = V.classifyImageDiagnostics({
  products: [
    { id: 1, model: 'SHARK', name: 'Shark', status: 1, image: 'gundlach/shark.jpg' },
    { id: 2, model: 'GONE', name: 'Gone', status: 1, image: 'gone.jpg' },
    { id: 3, model: 'NONE', name: 'None', status: 1, image: '' },
    { id: 4, model: 'EXT', name: 'Ext', status: 1, image: 'https://example.com/x.jpg' },
    { id: 5, model: 'BAD', name: 'Traversal', status: 1, image: '../secret.jpg' }
  ],
  categories: [
    { id: 10, name: 'Moldings A', status: 1, image: 'categories/Moldings.jpg' },
    { id: 11, name: 'Moldings B', status: 1, image: 'categories/Moldings.jpg' },
    { id: 12, name: 'Carpet', status: 1, image: 'categories/missing.jpg' }
  ],
  manufacturers: [
    { id: 3, name: 'Gundlach', image: 'manufacturers/gundlach.png' },
    { id: 5, name: 'Maxxi', image: '' }
  ],
  files: [
    { path: 'gundlach/shark.jpg', size: 100 },
    { path: 'gundlach/shark_01.jpg', size: 50 },
    { path: 'gundlach/shark_MED.jpg', size: 40 },
    { path: 'gundlach/shark_LRG.jpg', size: 60 },
    { path: 'categories/Moldings.jpg', size: 70 },
    { path: 'manufacturers/gundlach.png', size: 20 },
    { path: 'no_image.jpg', size: 10 },
    { path: 'orphan.jpg', size: 111 },
    { path: 'shark.jpg', size: 33 }
  ]
});
assert.strictEqual(r.summary.products_ok, 1);
assert.strictEqual(r.summary.products_missing, 2); // gone + traversal
assert.strictEqual(r.summary.products_no_image, 1);
assert.strictEqual(r.summary.products_external, 1);
assert.strictEqual(r.products[0].additional_count, 1);
assert.strictEqual(r.summary.categories_ok, 2);
assert.strictEqual(r.summary.categories_missing, 1);
assert.strictEqual(r.categories[0].shared_count, 2);
assert.strictEqual(r.summary.manufacturers_ok, 1);
assert.strictEqual(r.summary.manufacturers_no_image, 1);
assert.strictEqual(r.summary.protected_variant, 2);
assert.strictEqual(r.summary.protected_additional, 1);
assert.strictEqual(r.summary.protected_placeholder, 1);
assert.deepStrictEqual(r.unused.map(u => u.image), ['orphan.jpg', 'shark.jpg']);
assert.strictEqual(r.unused[0].deletable, true);
assert.strictEqual(r.unused[1].deletable, false); // shared filename, never deleted
assert.strictEqual(r.unused[1].protected_reason, 'shared_filename');
assert.strictEqual(r.summary.unused_bytes, 144);
assert.strictEqual(r.summary.unused_deletable_bytes, 111);

// Tiles + formatting + export + selection totals.
const tiles = V.imgDiagTiles(r.summary);
assert.strictEqual(tiles.length, 5);
assert.strictEqual(tiles[2].label, 'Missing / broken');
assert.strictEqual(tiles[2].cls, 'imgdiag-bad');
assert.strictEqual(V.formatBytes(500), '500 B');
assert.strictEqual(V.formatBytes(2048), '2.0 KB');
assert.strictEqual(V.formatBytes(3 * 1048576), '3.00 MB');
const rows = V.imgDiagExportRows(r.unused);
assert.strictEqual(rows[0].flag, 'unused');
assert.strictEqual(rows[0].deletable, 'yes');
assert.strictEqual(rows[1].deletable, 'no');
assert.deepStrictEqual(
  V.imgDiagSelectionTotals(new Map([['a.jpg', 100], ['b.jpg', 50]])),
  { count: 2, bytes: 150 });

// Demo dataset exercises every flag the UI shows.
const d = V.classifyImageDiagnostics({ products: demo.products,
  categories: demo.categories, manufacturers: demo.manufacturers,
  files: demo.imageDiagnosticsFiles });
assert.strictEqual(d.summary.products_ok, 4);
assert.strictEqual(d.summary.products_missing, 2);
assert.strictEqual(d.summary.products_no_image, 2);
assert.strictEqual(d.summary.categories_missing, 1);
assert.strictEqual(d.summary.manufacturers_missing, 1);
assert.strictEqual(d.summary.unused_count, 3);
assert.strictEqual(d.summary.unused_deletable_count, 2);
assert.ok(d.products.some(p => p.additional_count > 0));

// v3.3.2 regression: Replace/upload marks the pulled product changed so
// Push products highlights, and the diagnostics row shows the new path.
// v3.3.4: a WebP pick keeps its .webp name by default; only the
// Preferences opt-in arrives as .jpg.
const fs = require('fs');
const appSrc = fs.readFileSync(__dirname + '/../src/app.js', 'utf8');
const viewsSrc = fs.readFileSync(__dirname + '/../src/views32.js', 'utf8');
assert.ok(appSrc.includes('if (pulledProduct) markChanged(product);'),
  'real image upload must markChanged so Push products highlights');
assert.ok(viewsSrc.includes('row.image = uploaded.path;'),
  'diagnostics row must show the uploaded path');
// Preferences checkbox exists, defaults off, and every upload path
// carries the setting (product body + additional body in app.js,
// category/attribute via imageResizeRequest + demo naming in core.js).
assert.ok(viewsSrc.includes('id="pfConvertWebp"')
  && viewsSrc.includes('Convert WebP/AVIF uploads to JPG')
  && viewsSrc.includes('convertWebpToJpg: false'),
  'Preferences must offer the opt-in, off by default');
const coreSrc = fs.readFileSync(__dirname + '/../src/core.js', 'utf8');
assert.ok(appSrc.includes('convert_webp_to_jpg:')
  && appSrc.includes("prefs().convertWebpToJpg === true"),
  'product/additional/diagnostics uploads must pass the setting');
assert.ok(coreSrc.includes('webpUploadFilename(f.name, prefs().convertWebpToJpg)'),
  'category/attribute demo naming must follow the setting');
const H = require('../src/helpers');
// Diagnostics replace goes through uploadImageToProduct/readResizeOpts:
// resize-off/keep here, WebP kept unless the opt-in is on.
const diagPlan = H.planImageUpload('replace.webp', 900, 700,
  { enabled: false, format: 'keep' });
assert.strictEqual(diagPlan.action, 'original');
assert.strictEqual(diagPlan.filename, 'replace.webp');
assert.ok(!diagPlan.convertedFromWebp);
const diagPlanOptIn = H.planImageUpload('replace.webp', 900, 700,
  { enabled: false, format: 'keep', convertWebpToJpg: true });
assert.strictEqual(diagPlanOptIn.filename, 'replace.jpg');
assert.strictEqual(diagPlanOptIn.convertedFromWebp, true);

console.log('image-diagnostics.test.js: all assertions passed');
