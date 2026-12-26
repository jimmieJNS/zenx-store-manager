(function (root) {
  // Delimiter auto-detection: European Excel exports use ';' (and some
  // suppliers use tab or |). Counting only ',' made a semicolon CSV
  // import as one giant column that matched nothing. Count candidate
  // delimiters on the first non-empty line, outside quotes; the most
  // frequent wins (comma wins ties, so plain CSV is unchanged).
  function detectDelimiter(text) {
    const src = String(text == null ? '' : text).replace(/^\uFEFF/, '');
    const line = (src.split(/\r\n|\r|\n/).find(l => l.trim() !== '') || '');
    const counts = { ',': 0, ';': 0, '\t': 0, '|': 0 };
    let quoted = false;
    for (let i = 0; i < line.length; i++) {
      const c = line[i];
      if (c === '"') {
        if (quoted && line[i + 1] === '"') i++;
        else quoted = !quoted;
      } else if (!quoted && Object.prototype.hasOwnProperty.call(counts, c)) counts[c]++;
    }
    let best = ',', bestCount = counts[','];
    for (const d of [';', '\t', '|']) {
      if (counts[d] > bestCount) { best = d; bestCount = counts[d]; }
    }
    return best;
  }
  function parseCsv(text, delimiter) {
    const delim = delimiter || detectDelimiter(text);
    const rows = []; let row = [], field = '', quoted = false;
    text = String(text).replace(/^\uFEFF/, '');
    for (let i = 0; i < text.length; i++) {
      const c = text[i], n = text[i + 1];
      if (quoted) {
        if (c === '"' && n === '"') { field += '"'; i++; }
        else if (c === '"') quoted = false;
        else field += c;
      } else if (c === '"') quoted = true;
      else if (c === delim) { row.push(field); field = ''; }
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
  const api = { parseCsv, toCsv, detectDelimiter };
  if (typeof module !== 'undefined') module.exports = api; else root.ZenxCsv = api;
})(typeof window !== 'undefined' ? window : globalThis);
