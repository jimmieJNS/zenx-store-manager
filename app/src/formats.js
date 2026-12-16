(function (root) {
  'use strict';
  // zenX Store Manager data formats: XML + Excel .xlsx, zero dependencies.
  // UMD like csv.js — browser global ZenxFormats, or require() in node tests.

  // ---------- shared helpers ----------
  function xmlEscape(v) {
    return String(v == null ? '' : v)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&apos;')
      .replace(/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/g, '');
  }
  function xmlUnescape(s) {
    return String(s == null ? '' : s)
      .replace(/<!\[CDATA\[([\s\S]*?)\]\]>/g, '$1')
      .replace(/&#x([0-9a-fA-F]+);/g, (_, h) => String.fromCodePoint(parseInt(h, 16)))
      .replace(/&#(\d+);/g, (_, d) => String.fromCodePoint(parseInt(d, 10)))
      .replace(/&quot;/g, '"').replace(/&apos;/g, "'")
      .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
  }
  function tagName(name) {
    let t = String(name == null ? 'field' : name).replace(/[^A-Za-z0-9_.-]/g, '_');
    if (!/^[A-Za-z_]/.test(t)) t = '_' + t;
    return t;
  }
  const enc = new TextEncoder();
  const dec = new TextDecoder('utf-8');

  function bytesToBase64(bytes) {
    const u8 = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
    if (typeof Buffer !== 'undefined') return Buffer.from(u8).toString('base64');
    let s = '';
    for (let i = 0; i < u8.length; i += 0x8000) s += String.fromCharCode.apply(null, u8.subarray(i, i + 0x8000));
    return btoa(s);
  }
  function base64ToBytes(b64) {
    if (typeof Buffer !== 'undefined') return new Uint8Array(Buffer.from(String(b64), 'base64'));
    const s = atob(String(b64)), u8 = new Uint8Array(s.length);
    for (let i = 0; i < s.length; i++) u8[i] = s.charCodeAt(i);
    return u8;
  }

  // ---------- XML ----------
  function toXml(rows, cols, rootName, itemName) {
    const rootTag = tagName(rootName || 'rows'), itemTag = tagName(itemName || 'row');
    const lines = ['<?xml version="1.0" encoding="UTF-8"?>', `<${rootTag}>`];
    for (const r of rows || []) {
      lines.push(`  <${itemTag}>`);
      for (const c of cols) lines.push(`    <${tagName(c)}>${xmlEscape(r[c])}</${tagName(c)}>`);
      lines.push(`  </${itemTag}>`);
    }
    lines.push(`</${rootTag}>`);
    return lines.join('\n') + '\n';
  }

  // Tiny element-tree parser, enough for flat row/field documents.
  function parseXmlTree(text) {
    const src = String(text).replace(/^\uFEFF/, '')
      .replace(/<!\[CDATA\[([\s\S]*?)\]\]>/g, (_, inner) => xmlEscape(inner))
      .replace(/<\?[\s\S]*?\?>/g, '').replace(/<!--[\s\S]*?-->/g, '')
      .replace(/<!DOCTYPE[^>]*>/gi, '');
    const rootNode = { tag: '#root', attrs: {}, children: [], text: '' };
    const stack = [rootNode];
    const re = /<(\/?)([A-Za-z_][\w:.-]*)((?:\s+[\w:.-]+\s*=\s*(?:"[^"]*"|'[^']*'))*)\s*(\/?)>|([^<]+)/g;
    let m;
    while ((m = re.exec(src))) {
      if (m[5] !== undefined) { stack[stack.length - 1].text += m[5]; continue; }
      const [, closing, tag, attrStr, selfClose] = m;
      if (closing) {
        for (let i = stack.length - 1; i > 0; i--) {
          if (stack[i].tag === tag) { stack.length = i; break; }
        }
        continue;
      }
      const node = { tag, attrs: {}, children: [], text: '' };
      const are = /([\w:.-]+)\s*=\s*(?:"([^"]*)"|'([^']*)')/g; let a;
      while ((a = are.exec(attrStr || ''))) node.attrs[a[1]] = xmlUnescape(a[2] !== undefined ? a[2] : a[3]);
      stack[stack.length - 1].children.push(node);
      if (!selfClose) stack.push(node);
    }
    return rootNode;
  }

  function parseXml(text) {
    const tree = parseXmlTree(text);
    const rootEl = tree.children[0];
    if (!rootEl) return [];
    // Rows are the root's element children; fields are each row's children (+ attrs).
    // If the root itself looks like a single row (only leaf children), return one row.
    const rowEls = rootEl.children;
    if (!rowEls.length) return [];
    const looksLikeSingleRow = rowEls.every(el => !el.children.length) &&
      new Set(rowEls.map(el => el.tag)).size === rowEls.length;
    const toRow = el => {
      const row = { ...el.attrs };
      for (const f of el.children) row[f.tag] = xmlUnescape(f.text).trim();
      return row;
    };
    return looksLikeSingleRow ? [toRow(rootEl)] : rowEls.map(toRow);
  }

  // ---------- CRC32 + ZIP ----------
  const CRC_TABLE = (() => {
    const t = new Int32Array(256);
    for (let n = 0; n < 256; n++) {
      let c = n;
      for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1;
      t[n] = c;
    }
    return t;
  })();
  function crc32(bytes) {
    let c = 0xFFFFFFFF;
    for (let i = 0; i < bytes.length; i++) c = CRC_TABLE[(c ^ bytes[i]) & 0xFF] ^ (c >>> 8);
    return (c ^ 0xFFFFFFFF) >>> 0;
  }

  // entries: [{name, data:Uint8Array, method?:0|8, compressed?:Uint8Array}]
  function zipWrite(entries) {
    const chunks = [], central = [];
    let offset = 0;
    // Fixed DOS date/time (2024-01-01 00:00) for reproducible files.
    const dosTime = 0, dosDate = ((2024 - 1980) << 9) | (1 << 5) | 1;
    for (const e of entries) {
      const nameBytes = enc.encode(e.name);
      const data = e.data, stored = e.compressed || data, method = e.compressed ? 8 : 0;
      const crc = crc32(data);
      const local = new DataView(new ArrayBuffer(30));
      local.setUint32(0, 0x04034b50, true);
      local.setUint16(4, 20, true);            // version needed
      local.setUint16(6, 0x0800, true);        // UTF-8 filename flag
      local.setUint16(8, method, true);
      local.setUint16(10, dosTime, true);
      local.setUint16(12, dosDate, true);
      local.setUint32(14, crc, true);
      local.setUint32(18, stored.length, true);
      local.setUint32(22, data.length, true);
      local.setUint16(26, nameBytes.length, true);
      local.setUint16(28, 0, true);
      chunks.push(new Uint8Array(local.buffer), nameBytes, stored);

      const cen = new DataView(new ArrayBuffer(46));
      cen.setUint32(0, 0x02014b50, true);
      cen.setUint16(4, 20, true);              // version made by
      cen.setUint16(6, 20, true);              // version needed
      cen.setUint16(8, 0x0800, true);
      cen.setUint16(10, method, true);
      cen.setUint16(12, dosTime, true);
      cen.setUint16(14, dosDate, true);
      cen.setUint32(16, crc, true);
      cen.setUint32(20, stored.length, true);
      cen.setUint32(24, data.length, true);
      cen.setUint16(28, nameBytes.length, true);
      cen.setUint32(42, offset, true);
      central.push(new Uint8Array(cen.buffer), nameBytes);
      offset += 30 + nameBytes.length + stored.length;
    }
    const centralSize = central.reduce((n, c) => n + c.length, 0);
    const end = new DataView(new ArrayBuffer(22));
    end.setUint32(0, 0x06054b50, true);
    end.setUint16(8, entries.length, true);
    end.setUint16(10, entries.length, true);
    end.setUint32(12, centralSize, true);
    end.setUint32(16, offset, true);
    const all = [...chunks, ...central, new Uint8Array(end.buffer)];
    const out = new Uint8Array(all.reduce((n, c) => n + c.length, 0));
    let p = 0;
    for (const c of all) { out.set(c, p); p += c.length; }
    return out;
  }

  function zipReadEntries(bytes) {
    const u8 = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
    const dv = new DataView(u8.buffer, u8.byteOffset, u8.byteLength);
    // Find End Of Central Directory (scan back past any comment).
    let eocd = -1;
    for (let i = u8.length - 22; i >= 0 && i >= u8.length - 22 - 65536; i--) {
      if (dv.getUint32(i, true) === 0x06054b50) { eocd = i; break; }
    }
    if (eocd < 0) throw new Error('Not a valid .xlsx/ZIP file (no central directory).');
    const count = dv.getUint16(eocd + 10, true);
    let p = dv.getUint32(eocd + 16, true);
    const entries = [];
    for (let i = 0; i < count; i++) {
      if (dv.getUint32(p, true) !== 0x02014b50) throw new Error('Corrupt ZIP central directory.');
      const method = dv.getUint16(p + 10, true);
      const compSize = dv.getUint32(p + 20, true);
      const nameLen = dv.getUint16(p + 28, true);
      const extraLen = dv.getUint16(p + 30, true);
      const commentLen = dv.getUint16(p + 32, true);
      const localOff = dv.getUint32(p + 42, true);
      const name = dec.decode(u8.subarray(p + 46, p + 46 + nameLen));
      // Data starts after the local header (its name/extra lengths may differ).
      const lNameLen = dv.getUint16(localOff + 26, true);
      const lExtraLen = dv.getUint16(localOff + 28, true);
      const dataStart = localOff + 30 + lNameLen + lExtraLen;
      entries.push({ name, method, data: u8.subarray(dataStart, dataStart + compSize) });
      p += 46 + nameLen + extraLen + commentLen;
    }
    return entries;
  }

  async function inflateRaw(bytes) {
    // Node (tests): zlib. Browser/Electron renderer: DecompressionStream.
    try {
      if (typeof require !== 'undefined') {
        const zlib = require('zlib');
        return new Uint8Array(zlib.inflateRawSync(Buffer.from(bytes)));
      }
    } catch (e) { /* fall through to DecompressionStream */ }
    if (typeof DecompressionStream !== 'undefined') {
      const stream = new Blob([bytes]).stream().pipeThrough(new DecompressionStream('deflate-raw'));
      return new Uint8Array(await new Response(stream).arrayBuffer());
    }
    throw new Error('Cannot decompress this .xlsx in this environment.');
  }

  // ---------- XLSX write ----------
  function colLetters(i) {
    let s = '';
    i += 1;
    while (i > 0) { const r = (i - 1) % 26; s = String.fromCharCode(65 + r) + s; i = Math.floor((i - 1) / 26); }
    return s;
  }
  function isNumericCell(v) {
    if (typeof v === 'number') return Number.isFinite(v);
    if (typeof v !== 'string') return false;
    // Keep leading-zero codes ("007") as text so model numbers survive.
    return /^-?(0|[1-9]\d*)(\.\d+)?$/.test(v.trim());
  }
  function sheetXml(rows, cols) {
    const cell = (v, r, c) => {
      const ref = colLetters(c) + r;
      if (v == null || v === '') return `<c r="${ref}"/>`;
      if (isNumericCell(v)) return `<c r="${ref}"><v>${String(v).trim()}</v></c>`;
      return `<c r="${ref}" t="inlineStr"><is><t xml:space="preserve">${xmlEscape(v)}</t></is></c>`;
    };
    const lines = ['<?xml version="1.0" encoding="UTF-8" standalone="yes"?>',
      '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'];
    lines.push('<row r="1">' + cols.map((c, i) => cell(c, 1, i)).join('') + '</row>');
    (rows || []).forEach((row, ri) => {
      lines.push(`<row r="${ri + 2}">` + cols.map((c, i) => cell(row[c], ri + 2, i)).join('') + '</row>');
    });
    lines.push('</sheetData></worksheet>');
    return lines.join('\n');
  }

  function toXlsx(rows, cols, opts) {
    const parts = {
      '[Content_Types].xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n' +
        '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' +
        '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' +
        '<Default Extension="xml" ContentType="application/xml"/>' +
        '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' +
        '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
      '_rels/.rels': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n' +
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' +
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
      'xl/workbook.xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n' +
        '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" ' +
        'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' +
        '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>',
      'xl/_rels/workbook.xml.rels': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n' +
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' +
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
      'xl/worksheets/sheet1.xml': sheetXml(rows, cols)
    };
    let zlib = null;
    if (opts && opts.compress) { try { if (typeof require !== 'undefined') zlib = require('zlib'); } catch (e) {} }
    const entries = Object.entries(parts).map(([name, text]) => {
      const data = enc.encode(text);
      const entry = { name, data };
      if (zlib) entry.compressed = new Uint8Array(zlib.deflateRawSync(Buffer.from(data)));
      return entry;
    });
    return zipWrite(entries);
  }

  // ---------- XLSX read ----------
  function colIndex(letters) {
    let n = 0;
    for (const ch of letters) n = n * 26 + (ch.charCodeAt(0) - 64);
    return n - 1;
  }
  function parseSharedStrings(xml) {
    const out = [];
    const re = /<si>([\s\S]*?)<\/si>/g; let m;
    while ((m = re.exec(xml))) {
      const texts = [...m[1].matchAll(/<t[^>]*>([\s\S]*?)<\/t>/g)].map(x => xmlUnescape(x[1]));
      out.push(texts.join(''));
    }
    return out;
  }
  function parseSheet(xml, shared) {
    const grid = [];
    const rowRe = /<row[^>]*>([\s\S]*?)<\/row>|<row[^>]*\/>/g; let rm;
    while ((rm = rowRe.exec(xml))) {
      const cells = [];
      const cellRe = /<c\s+([^>]*?)(?:\/>|>([\s\S]*?)<\/c>)/g; let cm;
      while ((cm = cellRe.exec(rm[1] || ''))) {
        const attrs = cm[1], inner = cm[2] || '';
        const ref = (attrs.match(/\br="([A-Z]+)\d+"/) || [])[1];
        const type = (attrs.match(/\bt="([^"]+)"/) || [])[1] || 'n';
        let value = '';
        if (type === 'inlineStr') {
          value = [...inner.matchAll(/<t[^>]*>([\s\S]*?)<\/t>/g)].map(x => xmlUnescape(x[1])).join('');
        } else {
          const v = (inner.match(/<v>([\s\S]*?)<\/v>/) || [])[1];
          if (v !== undefined) value = type === 's' ? (shared[parseInt(v, 10)] ?? '') : xmlUnescape(v);
        }
        cells[ref ? colIndex(ref) : cells.length] = value;
      }
      grid.push(cells);
    }
    if (!grid.length) return [];
    const heads = (grid[0] || []).map(h => String(h == null ? '' : h).trim());
    return grid.slice(1)
      .filter(r => r.some(v => v !== undefined && v !== ''))
      .map(r => Object.fromEntries(heads.map((h, i) => [h, r[i] == null ? '' : String(r[i])])));
  }

  async function parseXlsx(input) {
    const bytes = input instanceof Uint8Array ? input : new Uint8Array(input);
    const entries = zipReadEntries(bytes);
    const read = async name => {
      const e = entries.find(x => x.name === name);
      if (!e) return null;
      const raw = e.method === 8 ? await inflateRaw(e.data) : e.data;
      return dec.decode(raw);
    };
    const sharedXml = await read('xl/sharedStrings.xml');
    const shared = sharedXml ? parseSharedStrings(sharedXml) : [];
    let sheetName = 'xl/worksheets/sheet1.xml';
    if (!entries.some(e => e.name === sheetName)) {
      const any = entries.find(e => /^xl\/worksheets\/[^/]+\.xml$/.test(e.name));
      if (!any) throw new Error('No worksheet found in this .xlsx file.');
      sheetName = any.name;
    }
    return parseSheet(await read(sheetName), shared);
  }

  const api = { toXml, parseXml, toXlsx, parseXlsx, crc32, bytesToBase64, base64ToBytes,
    _internals: { zipWrite, zipReadEntries, tagName, xmlEscape } };
  if (typeof module !== 'undefined') module.exports = api; else root.ZenxFormats = api;
})(typeof window !== 'undefined' ? window : globalThis);
