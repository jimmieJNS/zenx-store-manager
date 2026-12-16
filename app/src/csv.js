(function (root) {
  function parseCsv(text) {
    const rows = []; let row = [], field = '', quoted = false;
    text = String(text).replace(/^\uFEFF/, '');
    for (let i = 0; i < text.length; i++) {
      const c = text[i], n = text[i + 1];
      if (quoted) {
        if (c === '"' && n === '"') { field += '"'; i++; }
        else if (c === '"') quoted = false;
        else field += c;
      } else if (c === '"') quoted = true;
      else if (c === ',') { row.push(field); field = ''; }
      else if (c === '\n' || c === '\r') {
        if (c === '\r' && n === '\n') i++;
        row.push(field); field = '';
        if (row.length > 1 || row[0] !== '') rows.push(row);
        row = [];
      } else field += c;
    }
    row.push(field);
    if (row.length > 1 || row[0] !== '') rows.push(row);
    if (!rows.length) return [];
    const heads = rows[0].map(h => h.trim());
    return rows.slice(1).map(r => Object.fromEntries(heads.map((h, i) => [h, r[i] ?? ''])));
  }
  function toCsv(rows, cols) {
    const esc = v => { v = v == null ? '' : String(v); return /[",\n\r]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; };
    return [cols.join(','), ...rows.map(r => cols.map(c => esc(r[c])).join(','))].join('\r\n') + '\r\n';
  }
  const api = { parseCsv, toCsv };
  if (typeof module !== 'undefined') module.exports = api; else root.ZenxCsv = api;
})(typeof window !== 'undefined' ? window : globalThis);
