// zenX Store Manager v3 — pure helpers (category tree, image resize math).
// UMD like csv.js — browser global ZenxHelpers, or require() in node tests.
(function (root) {
  'use strict';

  // Build a category tree from flat rows ({id, parent_id, name, sort_order}).
  // products: rows with `categories` as "id|id|id". Counts: direct products in
  // the category itself, total = direct + all descendants. Only real
  // top-level categories (parent_id 0) are roots, in sort order — Flooring
  // first on JNS. Orphaned categories (parent deleted/missing, e.g. the 14
  // Amerock collections whose parents are gone) and parent cycles go in a
  // separate `orphans` list so they never masquerade as top level above the
  // real roots (Dec 16, 2026: sort_order 0 put them over Flooring), while
  // still being reachable/editable. O(categories + links) — fine at 5k.
  function buildTree(categories, products) {
    const byId = new Map();
    for (const c of categories || []) {
      byId.set(String(c.id), { cat: c, id: String(c.id), children: [], direct: 0, total: 0 });
    }
    const roots = [];
    const orphans = [];
    for (const node of byId.values()) {
      const parentId = String(node.cat.parent_id || 0);
      const parent = parentId !== '0' ? byId.get(parentId) : null;
      if (parent && parent !== node) parent.children.push(node);
      else if (parentId === '0') roots.push(node);
      else { node.orphan = true; orphans.push(node); }
    }
    // Break cycles: any node unreachable from roots/orphans is an orphan.
    const seen = new Set();
    const walk = n => { if (seen.has(n.id)) return; seen.add(n.id); n.children.forEach(walk); };
    roots.forEach(walk); orphans.forEach(walk);
    for (const node of byId.values())
      if (!seen.has(node.id)) { node.orphan = true; orphans.push(node); walk(node); }
    const bySortName = (a, b) =>
      ((+a.cat.sort_order || 0) - (+b.cat.sort_order || 0)) ||
      String(a.cat.name || '').localeCompare(String(b.cat.name || ''));
    roots.sort(bySortName);
    orphans.sort((a, b) => String(a.cat.name || '').localeCompare(String(b.cat.name || '')));
    for (const node of byId.values()) node.children.sort(bySortName);
    for (const p of products || []) {
      for (const cid of new Set(String(p.categories || '').split('|').filter(Boolean))) {
        const node = byId.get(String(cid));
        if (node) node.direct++;
      }
    }
    const total = n => {
      if (n._counting) return 0; // parent cycle in source data
      n._counting = true;
      n.total = n.direct + n.children.reduce((s, c) => s + total(c), 0);
      n._counting = false;
      return n.total;
    };
    roots.forEach(total); orphans.forEach(total);
    return { roots, orphans, byId };
  }

  // All descendant category ids of `id` (not including itself), as strings.
  function descendantIds(byId, id) {
    const out = [];
    const start = byId.get(String(id));
    if (!start) return out;
    const stack = [...start.children];
    const guard = new Set();
    while (stack.length) {
      const n = stack.pop();
      if (guard.has(n.id)) continue;
      guard.add(n.id);
      out.push(n.id);
      stack.push(...n.children);
    }
    return out;
  }

  function isDescendant(byId, ancestorId, id) {
    return descendantIds(byId, ancestorId).includes(String(id));
  }

  // A category may move under newParentId (0 = top level) unless that is
  // itself or one of its own descendants (would create a cycle).
  function canReparent(byId, id, newParentId) {
    if (String(newParentId) === '0' || newParentId === '' || newParentId == null) return true;
    if (String(id) === String(newParentId)) return false;
    if (!byId.has(String(newParentId))) return false;
    return !isDescendant(byId, id, newParentId);
  }

  // Recompute "Parent > Child" path labels in place after a reparent/rename.
  function recomputePaths(categories) {
    const byId = new Map((categories || []).map(c => [String(c.id), c]));
    const pathOf = (c, guard) => {
      const parent = byId.get(String(c.parent_id || 0));
      if (!parent || parent === c || guard.has(String(c.id))) return c.name;
      guard.add(String(c.id));
      return pathOf(parent, guard) + ' > ' + c.name;
    };
    for (const c of categories || []) c.path = pathOf(c, new Set());
    return categories;
  }

  // Scale (w,h) down to fit maxW x maxH, preserving aspect; never upscale.
  // A max of 0/null means "no limit" on that side.
  function calcResize(w, h, maxW, maxH) {
    w = Math.max(1, Math.round(+w || 1));
    h = Math.max(1, Math.round(+h || 1));
    const mw = +maxW > 0 ? +maxW : Infinity;
    const mh = +maxH > 0 ? +maxH : Infinity;
    const scale = Math.min(1, mw / w, mh / h);
    return {
      width: Math.max(1, Math.round(w * scale)),
      height: Math.max(1, Math.round(h * scale)),
      scale,
      resized: scale < 1
    };
  }

  const FORMAT_MIME = { jpeg: 'image/jpeg', jpg: 'image/jpeg', png: 'image/png', webp: 'image/webp', avif: 'image/avif', gif: 'image/gif' };
  const FORMAT_EXT = { jpeg: 'jpg', jpg: 'jpg', png: 'png', webp: 'webp', avif: 'avif', gif: 'gif' };

  function formatFromFilename(name) {
    const ext = String(name || '').split('.').pop().toLowerCase();
    return FORMAT_MIME[ext] ? (ext === 'jpg' ? 'jpeg' : ext) : '';
  }
  function mimeForFormat(format) { return FORMAT_MIME[String(format || '').toLowerCase()] || 'image/jpeg'; }

  // "photo.PNG" + 'jpeg' -> "photo.jpg"; 'keep' leaves the name alone.
  function resizeFilename(name, format) {
    const f = String(format || 'keep').toLowerCase();
    if (f === 'keep' || !FORMAT_EXT[f]) return name;
    const base = String(name || 'image').replace(/\.[^.]+$/, '');
    return base + '.' + FORMAT_EXT[f];
  }

  // Decide what an upload should do. Returns {action:'original'|'convert', ...}
  // GIF + keep-format always uploads the original so animation survives.
  // WebP is KEPT as WebP by default (v3.3.4): it only converts to JPG
  // when opts.convertWebpToJpg is true (the Preferences checkbox, off
  // by default) — then transparency is flattened on white, quality 90,
  // whatever the resize/format settings say. A saved 'webp' output
  // format is allowed again. Kept WebP that needs resizing re-encodes
  // as WebP on the canvas (image/webp, opts.quality).
  function planImageUpload(filename, width, height, opts) {
    const o = opts || {};
    const format = String(o.format || 'keep').toLowerCase();
    const srcFormat = formatFromFilename(filename);
    const dims = calcResize(width, height, o.maxWidth, o.maxHeight);
    if ((srcFormat === 'webp' || srcFormat === 'avif')
        && o.convertWebpToJpg === true) {
      const useDims = o.enabled && dims.resized;
      return {
        action: 'convert',
        reason: srcFormat + '-to-jpg',
        width: useDims ? dims.width : width,
        height: useDims ? dims.height : height,
        filename: resizeFilename(filename, 'jpeg'),
        format: 'jpeg',
        mime: 'image/jpeg',
        flattenWhite: true,
        quality: 90,
        convertedFromWebp: srcFormat === 'webp',
        convertedFromAvif: srcFormat === 'avif'
      };
    }
    // AVIF kept (default, like WebP): upload the original bytes and
    // let the server resize in AVIF format — Chromium canvas cannot
    // encode image/avif, so a client re-encode would silently
    // become PNG. An explicit non-keep output format still converts
    // client-side (decode AVIF, encode jpeg/png/webp).
    if (srcFormat === 'avif' && (format === 'keep' || format === 'avif'))
      return { action: 'original', reason: 'avif-keep', width, height,
        filename, format: 'avif', convertedFromAvif: false };
    if (format === 'avif' && srcFormat !== 'avif')
      return { action: 'original', reason: 'avif-target-unsupported',
        width, height, filename, format: srcFormat };
    if (srcFormat === 'gif' && format === 'keep')
      return { action: 'original', reason: 'gif-keep', width, height, filename, format: 'gif' };
    if (!o.enabled && format === 'keep')
      return { action: 'original', reason: 'resize-off', width, height, filename, format: srcFormat };
    const outFormat = format === 'keep' ? (srcFormat || 'jpeg') : format;
    if (outFormat === srcFormat && (!o.enabled || !dims.resized))
      return { action: 'original', reason: 'already-fits', width, height, filename, format: srcFormat };
    return {
      action: 'convert',
      reason: dims.resized && o.enabled ? 'resize' : 'format-change',
      width: o.enabled ? dims.width : width,
      height: o.enabled ? dims.height : height,
      filename: resizeFilename(filename, outFormat),
      format: outFormat,
      mime: mimeForFormat(outFormat),
      flattenWhite: outFormat === 'jpeg',
      quality: o.quality || 90,
      // True only when a WebP source actually becomes JPG (the opt-in
      // above, or an explicit jpeg output format) — status wording
      // must never claim a conversion that did not happen.
      convertedFromWebp: srcFormat === 'webp' && outFormat === 'jpeg',
      convertedFromAvif: srcFormat === 'avif' && outFormat === 'jpeg'
    };
  }

  // "photo.webp" -> "photo.jpg"; anything else unchanged.
  function webpToJpgFilename(name) {
    return /\.(webp|avif)$/i.test(String(name || ''))
      ? String(name).replace(/\.(webp|avif)$/i, '.jpg') : name;
  }
  // Demo/local name for a raw-bytes upload path (category/attribute):
  // the .jpg name only when the convert-to-JPG setting is on, else the
  // WebP name is kept exactly as picked.
  function webpUploadFilename(name, convertWebpToJpg) {
    return convertWebpToJpg === true ? webpToJpgFilename(name) : name;
  }

  // Per-type image resize request fragment for upload_media /
  // additional_image_upload (v3.3.3, plugin v3.5.3 per-type server
  // settings). The store's per-type setting is the cap; a desktop
  // size here can only shrink further (smallest wins server-side).
  // Category/manufacturer/attribute desktop sizes default to 0 =
  // "use the store setting" so raising the store limit is never
  // silently overridden by a stale desktop default. Master
  // auto-resize OFF sends server_resize:'off' (that picture is
  // uncapped). convert_webp_to_jpg rides along in every case —
  // explicitly false by default — so the plugin keeps WebP as WebP
  // unless the user opted in to JPG conversion in Preferences.
  function imageResizeRequest(prefs, type) {
    const p = prefs || {};
    const t = ['products', 'categories', 'manufacturers', 'attributes']
      .includes(type) ? type : 'products';
    const convert = p.convertWebpToJpg === true;
    if (p.resizeEnabled === false)
      return { image_type: t, server_resize: 'off', convert_webp_to_jpg: convert, convert_avif_to_jpg: convert };
    const cap = (w, h, q, format) => {
      const mw = Math.max(0, parseInt(w, 10) || 0);
      const mh = Math.max(0, parseInt(h, 10) || 0);
      if (!mw && !mh) return { image_type: t, convert_webp_to_jpg: convert, convert_avif_to_jpg: convert };
      return { image_type: t, convert_webp_to_jpg: convert, convert_avif_to_jpg: convert,
        resize: { max_width: mw, max_height: mh,
        quality: Math.min(100, Math.max(1, parseInt(q, 10) || 90)),
        format: format || 'keep' } };
    };
    if (t === 'categories')
      return cap(p.resizeCategoryMaxW, p.resizeCategoryMaxH, p.resizeCategoryQuality);
    if (t === 'manufacturers')
      return cap(p.resizeManufacturerMaxW, p.resizeManufacturerMaxH, p.resizeManufacturerQuality);
    if (t === 'attributes')
      return cap(p.resizeAttributeMaxW, p.resizeAttributeMaxH, p.resizeAttributeQuality);
    return cap(p.resizeMaxW, p.resizeMaxH, p.resizeQuality, p.resizeFormat);
  }

  // eMagicOne-style view rules (Dec 15, 2026):
  //  Products      = ALL products, no category filter carried in.
  //  Categories    = category tree on the left + that category's products
  //                  (including subcategories) in the main grid to edit.
  //  Manufacturers = manufacturers only — no tree, no product grid/inspector.
  // Other views likewise drop the tree/inspector so each view shows its own
  // thing. productHost says which section the shared product panel lives in.
  function viewLayout(tab) {
    if (tab === 'products')
      return { showTree: true, showInspector: true, productHost: 'products', clearCategory: true };
    if (tab === 'categories')
      return { showTree: true, showInspector: true, productHost: 'categories', clearCategory: false };
    return { showTree: false, showInspector: false, productHost: null, clearCategory: false };
  }


  // Input kind for a MySQL column type (all-product-fields editor, v3.1.0).
  // tinyint is a number, not a checkbox: flags like products_is_free_shipping
  // hold 0..3, so a checkbox would lose values.
  function fieldKind(type) {
    const t = String(type || '').toLowerCase();
    if (/^(tinyint|smallint|mediumint|int|bigint|year)/.test(t)) return 'int';
    if (/^(decimal|numeric|float|double|real)/.test(t)) return 'decimal';
    if (/^(tinytext|text|mediumtext|longtext|blob|tinyblob|mediumblob|longblob|json)/.test(t)) return 'textarea';
    if (/^(datetime|timestamp)/.test(t)) return 'datetime';
    if (/^date/.test(t)) return 'date';
    return 'text';
  }

  // Coerce an edited field value for the API by column type. Empty string
  // stays '' (server maps it to NULL for nullable date/datetime columns);
  // the explicit null toggle sends null.
  function coerceFieldValue(type, raw, isNull) {
    if (isNull) return null;
    const kind = fieldKind(type);
    if (kind === 'int') { const n = parseInt(raw, 10); return Number.isNaN(n) ? 0 : n; }
    if (kind === 'decimal') { const n = parseFloat(raw); return Number.isNaN(n) ? 0 : n; }
    return String(raw ?? '');
  }

  // ---- installed-plugin classification (mirrors the Store Manager
  // plugin API v3.4.11; applied app-side too so lists from older
  // plugins / cache still label correctly) ----
  // Only stock Zen Cart module codes are core. zenx_/jns_ codes (incl.
  // _zenx_ infix like ot_zenx_store_credit, and legacy jns_ codes like
  // jns_house_credit) are zenX; any other installed module code is
  // third-party, never core just for being in MODULE_*_INSTALLED.
  const CORE_MODULES = {
    shipping: ['flat', 'freeoptions', 'freeshipper', 'item', 'perweightunit',
      'storepickup', 'table', 'ups', 'usps', 'zones'],
    payment: ['authorizenet', 'authorizenet_aim', 'authorizenet_echeck',
      'cod', 'freecharger', 'linkpoint_api', 'moneyorder', 'paypal',
      'paypalwpp', 'paypaldp', 'square'],
    order_total: ['ot_cod_fee', 'ot_coupon', 'ot_group_pricing', 'ot_gv',
      'ot_loworderfee', 'ot_shipping', 'ot_subtotal', 'ot_tax', 'ot_total']
  };
  function classifyPluginModule(code, kind) {
    const c = String(code || '').trim().toLowerCase().replace(/\.php$/, '');
    if (/(^|_)(zenx|jns)(_|$)/.test(c) || /^(zenx|jns)[a-z]/.test(c)) return 'zenX';
    if ((CORE_MODULES[kind] || []).includes(c)) return 'core-module';
    return 'third-party';
  }
  // jns_house_credit -> "zenX House Credit", ot_coupon -> "Coupon".
  // Admin label only; customer-facing module titles are untouched.
  function pluginModuleDisplayName(code, type) {
    let name = String(code || '').trim().toLowerCase().replace(/\.php$/, '');
    name = name.replace(/^ot_/, '').replace(/^(zenx|jns)_?/, '');
    name = name.replace(/[_-]+/g, ' ').replace(/\b\w/g, ch => ch.toUpperCase());
    if (type === 'zenX' && !/^zenx\b/i.test(name)) name = 'zenX ' + name;
    return name;
  }
  function normalizePluginList(items) {
    return (items || []).map(p => {
      const q = { ...p };
      // Cached lists from before the Jns->Zenx rename: show current keys.
      if (/^Jns[A-Z]/.test(String(q.id || ''))) q.id = 'Zenx' + String(q.id).slice(3);
      if (q.author === 'JNS Flooring' || q.author === 'JNS') q.author = 'zenX';
      const kind = ['shipping', 'payment', 'order_total'].includes(q.source) ? q.source : null;
      if (kind) {
        // Module row: trust a server zenX/third-party verdict (the
        // plugin can see which plugin folder ships the module file,
        // e.g. ot_insurance in ZenxShipping); fix the old blanket
        // "core-module" label and any missing type from the code.
        if (!q.type || q.type === 'core-module') {
          q.type = classifyPluginModule(q.id, kind);
        }
        const rawName = String(q.id || '').replace(/[_-]+/g, ' ')
          .replace(/\b\w/g, ch => ch.toUpperCase());
        if (!q.name || q.name === rawName) {
          q.name = pluginModuleDisplayName(q.id, q.type);
        }
      } else if (q.type !== 'zenX' &&
                 (/^(zenx|jns)/i.test(String(q.id || '')) ||
                  /\b(zenx|jns)\b/i.test(String(q.name || '')) ||
                  /(zenx|jns)/i.test(String(q.author || '')))) {
        q.type = 'zenX';
      }
      return q;
    });
  }

  const api = { buildTree, fieldKind, coerceFieldValue, descendantIds, isDescendant, canReparent, recomputePaths, viewLayout,
    calcResize, formatFromFilename, mimeForFormat, resizeFilename, planImageUpload,
    webpToJpgFilename, webpUploadFilename, imageResizeRequest,
    classifyPluginModule, pluginModuleDisplayName, normalizePluginList };
  if (typeof module !== 'undefined') module.exports = api; else root.ZenxHelpers = api;
})(typeof window !== 'undefined' ? window : globalThis);
