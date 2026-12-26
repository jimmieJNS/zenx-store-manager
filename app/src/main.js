const { app, BrowserWindow, ipcMain, dialog, safeStorage, shell, Menu } = require('electron');
const fs = require('fs');
const path = require('path');
const https = require('https');
const { verifyLicenseKey } = require('./license');
const http = require('http');

let win;
const RUN_SCHEDULED = process.argv.includes('--run-scheduled');
const SHOW_HELP = process.argv.includes('--help') || process.argv.includes('-h');
const profilePath = () => path.join(app.getPath('userData'), 'profile.json');

function createWindow() {
  win = new BrowserWindow({
    width: 1500, height: 950, minWidth: 1180, minHeight: 700,
    backgroundColor: '#0f2745', autoHideMenuBar: true, show: !RUN_SCHEDULED,
    title: 'zenX Store Manager', icon: path.join(__dirname, '..', 'build', 'icon.png'),
    webPreferences: { preload: path.join(__dirname, 'preload.js'), contextIsolation: true, nodeIntegration: false }
  });
  win.loadFile(path.join(__dirname, 'index.html'), RUN_SCHEDULED ? { query: { runScheduled: '1' } } : undefined);
  // Right-click copy/paste menu (Electron has none by default).
  win.webContents.on('context-menu', (_e, params) => {
    const items = [];
    if (params.isEditable) items.push(
      { role: 'cut', enabled: params.editFlags.canCut },
      { role: 'copy', enabled: params.editFlags.canCopy },
      { role: 'paste', enabled: params.editFlags.canPaste },
      { type: 'separator' },
      { role: 'selectAll' });
    else if (params.selectionText) items.push({ role: 'copy' }, { type: 'separator' }, { role: 'selectAll' });
    if (items.length) Menu.buildFromTemplate(items).popup({ window: win });
  });
  win.webContents.setWindowOpenHandler(({ url }) => { shell.openExternal(url); return { action: 'deny' }; });
}
app.whenReady().then(() => {
  if (SHOW_HELP) {
    console.log('zenX Store Manager\n  (no flags)        Open the app\n'
      + '  --run-scheduled   Run due scheduled tasks headlessly, log to scheduled.log in the app data folder, then quit\n'
      + '  --help            Show this help');
    app.quit();
    return;
  }
  createWindow();
  if (RUN_SCHEDULED) {
    // Safety net: never hang a scheduled run forever.
    setTimeout(() => { logScheduled('Timed out after 15 minutes — quitting.'); app.quit(); }, 15 * 60 * 1000);
  }
});
function logScheduled(message) {
  try {
    const file = path.join(app.getPath('userData'), 'scheduled.log');
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.appendFileSync(file, new Date().toISOString() + ' ' + message + '\n');
  } catch {}
  console.log('[scheduled] ' + message);
}
ipcMain.handle('scheduled:done', (_e, message) => {
  logScheduled(String(message || 'Done.'));
  if (RUN_SCHEDULED) setTimeout(() => app.quit(), 250);
  return true;
});
ipcMain.handle('scheduled:createWindowsTask', async (_e, time) => {
  if (process.platform !== 'win32') throw new Error('Windows Task Scheduler is only on Windows.');
  const t = /^\d{2}:\d{2}$/.test(String(time || '')) ? time : '02:00';
  const exe = process.execPath;
  const { execFile } = require('child_process');
  return new Promise((resolve, reject) => {
    execFile('schtasks.exe', ['/Create', '/TN', 'zenX Store Manager Scheduled Tasks',
      '/TR', '"' + exe + '" --run-scheduled', '/SC', 'DAILY', '/ST', t, '/F'],
      (err, stdout, stderr) => err ? reject(new Error(String(stderr || err.message).trim()))
        : resolve(String(stdout || 'Created.').trim()));
  });
});
// Electron has no window.prompt(); provide a modal input dialog instead.
// Renderer blocks on sendSync while this modal collects the value.
ipcMain.on('zenx:prompt', (event, message, value) => {
  const modal = new BrowserWindow({
    parent: win, modal: true, width: 460, height: 240, resizable: false,
    autoHideMenuBar: true, title: 'zenX Store Manager', backgroundColor: '#102a4c',
    webPreferences: { preload: path.join(__dirname, 'prompt-preload.js'), contextIsolation: true, nodeIntegration: false }
  });
  let answered = false;
  const finish = result => { if (!answered) { answered = true; event.returnValue = result; if (!modal.isDestroyed()) modal.close(); } };
  ipcMain.once('zenx:prompt-result', (_e, result) => finish(result));
  modal.on('closed', () => finish(null));
  modal.loadFile(path.join(__dirname, 'prompt.html'), { query: { message: String(message || ''), value: String(value || '') } });
});
app.on('window-all-closed', () => app.quit());

ipcMain.handle('profile:load', () => {
  try {
    const p = JSON.parse(fs.readFileSync(profilePath(), 'utf8'));
    if (p.tokenEnc && safeStorage.isEncryptionAvailable()) p.token = safeStorage.decryptString(Buffer.from(p.tokenEnc, 'base64'));
    delete p.tokenEnc; return p;
  } catch { return {}; }
});
ipcMain.handle('profile:save', (_e, p) => {
  const out = { storeUrl: p.storeUrl || '', allowInsecureCert: !!p.allowInsecureCert };
  if (p.token && safeStorage.isEncryptionAvailable()) out.tokenEnc = safeStorage.encryptString(p.token).toString('base64');
  fs.mkdirSync(path.dirname(profilePath()), { recursive: true });
  fs.writeFileSync(profilePath(), JSON.stringify(out), { mode: 0o600 });
  return true;
});

function isLocalHost(hostname) {
  const h = String(hostname || '').toLowerCase().replace(/^\[|\]$/g, '');
  if (h === 'localhost' || h === '::1' || h.endsWith('.local') || h.endsWith('.lan') ||
      h.endsWith('.home') || h.endsWith('.internal') || !h.includes('.')) return true;
  const m = h.match(/^(\d+)\.(\d+)\.(\d+)\.(\d+)$/);
  if (m) { const a = +m[1], b = +m[2];
    return a === 10 || a === 127 || (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168) || (a === 169 && b === 254); }
  return /^(fe[89ab]|f[cd])/.test(h); // link-local / unique-local IPv6
}
function apiRequest({ storeUrl, token, action, method = 'GET', body = null, query = {}, allowInsecureCert = false }) {
  return new Promise((resolve, reject) => {
    let base;
    try { base = new URL(storeUrl); } catch { return reject(new Error('Enter a valid store URL, like https://yourstore.com')); }
    if (base.protocol !== 'https:' && !(base.protocol === 'http:' && isLocalHost(base.hostname)))
      return reject(new Error('Use HTTPS for the store URL so the access token stays private. Plain http is allowed only for a local test box (localhost, .local, or a private LAN address).'));
    const url = new URL('index.php', base.href.endsWith('/') ? base.href : base.href + '/');
    url.searchParams.set('main_page', 'zenx_store_manager_api');
    // sm_action, not action: Zen Cart treats ?action= as a cart action
    // (cookie_usage redirect) and a CSRF trigger on POST.
    url.searchParams.set('sm_action', action);
    for (const [k, v] of Object.entries(query)) url.searchParams.set(k, String(v));
    const payload = body ? JSON.stringify(body) : null;
    const req = (url.protocol === 'https:' ? https : http).request(url, {
      method, timeout: 120000,
      // Opt-in only (checkbox at the top): home/test boxes often use a
      // self-signed cert or an incomplete chain ("unable to verify the
      // first certificate"). Never relax this for a live store by default.
      ...(url.protocol === 'https:' && allowInsecureCert ? { rejectUnauthorized: false } : {}),
      headers: { 'Authorization': 'Bearer ' + token, 'Accept': 'application/json',
        ...(payload ? { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(payload) } : {}) }
    }, res => {
      let data = ''; res.setEncoding('utf8');
      res.on('data', c => data += c);
      res.on('end', () => {
        let json; try { json = JSON.parse(data); } catch { return reject(new Error(`Store returned non-JSON (HTTP ${res.statusCode}). Is the zenX Store Manager plugin installed and enabled?`)); }
        if (res.statusCode >= 400 || json.ok === false) return reject(new Error(json.error || `HTTP ${res.statusCode}`));
        resolve(json);
      });
    });
    req.on('timeout', () => req.destroy(new Error('Store took too long to answer.')));
    req.on('error', err => {
      if (/certificate|self.signed|unable to verify|CERT/i.test(String(err && (err.code + ' ' + err.message))))
        return reject(new Error('Certificate problem (' + err.message + '). If this is your home/test box with a self-signed certificate, tick "Local / self-signed certificate" at the top of the window and Connect again. Do not tick it for a live store.'));
      reject(err);
    });
    if (payload) req.write(payload);
    req.end();
  });
}
ipcMain.handle('api', (_e, opts) => apiRequest(opts));

ipcMain.handle('file:save', async (_e, { defaultName, content, encoding }) => {
  const r = await dialog.showSaveDialog(win, { defaultPath: defaultName,
    filters: [
      { name: 'CSV', extensions: ['csv'] },
      { name: 'XML', extensions: ['xml'] },
      { name: 'Excel workbook', extensions: ['xlsx'] },
      { name: 'All files', extensions: ['*'] }
    ] });
  if (r.canceled) return null;
  if (encoding === 'base64') fs.writeFileSync(r.filePath, Buffer.from(content, 'base64'));
  else fs.writeFileSync(r.filePath, content, 'utf8');
  return r.filePath;
});
ipcMain.handle('file:open', async () => {
  const r = await dialog.showOpenDialog(win, { properties: ['openFile'],
    filters: [
      { name: 'Import (CSV, XML, Excel)', extensions: ['csv', 'xml', 'xlsx', 'txt'] },
      { name: 'All files', extensions: ['*'] }
    ] });
  if (r.canceled) return null;
  const buf = fs.readFileSync(r.filePaths[0]);
  return { name: path.basename(r.filePaths[0]), contentBase64: buf.toString('base64'),
    content: buf.toString('utf8') };
});
ipcMain.handle('file:openImage', async () => {
  const r = await dialog.showOpenDialog(win, { properties: ['openFile'],
    filters: [{ name: 'Images', extensions: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'] }] });
  if (r.canceled) return null;
  const buf = fs.readFileSync(r.filePaths[0]);
  if (buf.length > 25 * 1024 * 1024) throw new Error('That image is over 25 MB. Store Manager resizes before upload, but the original file itself is too large to open — please shrink it first.');
  return { name: path.basename(r.filePaths[0]), contentBase64: buf.toString('base64'), size: buf.length };
});

ipcMain.handle('file:openImages', async () => {
  const r = await dialog.showOpenDialog(win, { properties: ['openFile', 'multiSelections'],
    filters: [{ name: 'Images', extensions: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'] }] });
  if (r.canceled) return null;
  return r.filePaths.map(fp => {
    const buf = fs.readFileSync(fp);
    if (buf.length > 25 * 1024 * 1024) throw new Error(path.basename(fp) + ' is over 25 MB — please shrink it first.');
    return { name: path.basename(fp), contentBase64: buf.toString('base64'), size: buf.length };
  });
});

// ---------- licensing (optional key; app is fully unlocked) ----------
// Ed25519 public key for ZENX-PRO- license keys. The matching private key is
// held by JNS and never ships in the app.
const LICENSE_PUBLIC_KEY = `-----BEGIN PUBLIC KEY-----
MCowBQYDK2VwAyEAtdOG/ckmVX+RMfxhz5OHN6DvNdOeG7W4sOmI6hdd/1w=
-----END PUBLIC KEY-----`;
const licensePath = () => path.join(app.getPath('userData'), 'license.json');
function loadLicenseFile() {
  try { return JSON.parse(fs.readFileSync(licensePath(), 'utf8')); } catch { return {}; }
}
ipcMain.handle('license:verify', (_e, key) => verifyLicenseKey(key, LICENSE_PUBLIC_KEY));
ipcMain.handle('license:load', () => {
  const stored = loadLicenseFile();
  const { key: _k, ...rest } = stored;
  return { ...rest, hasKey: !!stored.key,
    verification: stored.key ? verifyLicenseKey(stored.key, LICENSE_PUBLIC_KEY) : null };
});
ipcMain.handle('license:save', (_e, patch) => {
  const next = { ...loadLicenseFile(), ...(patch || {}) };
  if (patch && patch.key === null) delete next.key;
  fs.mkdirSync(path.dirname(licensePath()), { recursive: true });
  fs.writeFileSync(licensePath(), JSON.stringify(next), { mode: 0o600 });
  const { key: _k2, ...rest2 } = next;
  return { ...rest2, hasKey: !!next.key,
    verification: next.key ? verifyLicenseKey(next.key, LICENSE_PUBLIC_KEY) : null };
});

// ---------- v3.2.0: links, scheduler, profiles, secrets, URL import ----------
ipcMain.handle('shell:openExternal', async (_e, url) => {
  const u = new URL(String(url || ''));
  if (u.protocol !== 'https:' && u.protocol !== 'http:')
    throw new Error('Only http/https links can be opened.');
  await shell.openExternal(u.href);
  return true;
});
ipcMain.handle('shell:openScheduler', async () => {
  if (process.platform !== 'win32')
    throw new Error('Windows Task Scheduler is only available on Windows.');
  const { spawn } = require('child_process');
  spawn('taskschd.msc', [], { detached: true, shell: true, stdio: 'ignore' }).unref();
  return true;
});
const profilesPath = () => path.join(app.getPath('userData'), 'profiles.json');
ipcMain.handle('profiles:load', () => {
  try {
    const p = JSON.parse(fs.readFileSync(profilesPath(), 'utf8'));
    const profiles = (p.profiles || []).map(pr => {
      const out = { name: pr.name || '', storeUrl: pr.storeUrl || '', token: '', allowInsecureCert: !!pr.allowInsecureCert };
      if (pr.tokenEnc && safeStorage.isEncryptionAvailable())
        out.token = safeStorage.decryptString(Buffer.from(pr.tokenEnc, 'base64'));
      return out;
    });
    return { profiles, encrypted: safeStorage.isEncryptionAvailable() };
  } catch { return { profiles: [], encrypted: safeStorage.isEncryptionAvailable() }; }
});
ipcMain.handle('profiles:save', (_e, profiles) => {
  const encrypted = safeStorage.isEncryptionAvailable();
  if (!encrypted) return { encrypted: false }; // renderer falls back to local storage with a warning
  const out = { profiles: (profiles || []).map(pr => ({
    name: pr.name || '', storeUrl: pr.storeUrl || '', allowInsecureCert: !!pr.allowInsecureCert,
    tokenEnc: pr.token ? safeStorage.encryptString(pr.token).toString('base64') : ''
  })) };
  fs.mkdirSync(path.dirname(profilesPath()), { recursive: true });
  fs.writeFileSync(profilesPath(), JSON.stringify(out), { mode: 0o600 });
  return { encrypted: true };
});
const secretsPath = () => path.join(app.getPath('userData'), 'secrets.json');
function loadSecretsFile() {
  try {
    const raw = JSON.parse(fs.readFileSync(secretsPath(), 'utf8'));
    const out = {};
    for (const [k, v] of Object.entries(raw)) {
      if (v && safeStorage.isEncryptionAvailable())
        out[k] = JSON.parse(safeStorage.decryptString(Buffer.from(v, 'base64')));
    }
    return out;
  } catch { return {}; }
}
ipcMain.handle('secrets:get', (_e, key) => loadSecretsFile()[key] || null);
ipcMain.handle('secrets:set', (_e, key, value) => {
  if (!safeStorage.isEncryptionAvailable()) return { encrypted: false };
  const all = loadSecretsFile();
  if (value && Object.keys(value).length) all[key] = value; else delete all[key];
  const out = {};
  for (const [k, v] of Object.entries(all))
    out[k] = safeStorage.encryptString(JSON.stringify(v)).toString('base64');
  fs.mkdirSync(path.dirname(secretsPath()), { recursive: true });
  fs.writeFileSync(secretsPath(), JSON.stringify(out), { mode: 0o600 });
  return { encrypted: true };
});
ipcMain.handle('fetch:text', (_e, url) => new Promise((resolve, reject) => {
  let u;
  try { u = new URL(String(url || '')); } catch { return reject(new Error('Enter a valid https URL.')); }
  if (u.protocol !== 'https:') return reject(new Error('Import URL must be https.'));
  const req = https.get(u, { timeout: 60000, headers: { 'User-Agent': 'zenX-Store-Manager/3.2.0' } }, res => {
    if (res.statusCode >= 300 && res.statusCode < 400 && res.headers.location)
      return reject(new Error('Import URL redirected — use the final https URL.'));
    if (res.statusCode !== 200) return reject(new Error(`Import URL returned HTTP ${res.statusCode}.`));
    let data = ''; res.setEncoding('utf8');
    res.on('data', c => { data += c; if (data.length > 25 * 1024 * 1024) req.destroy(new Error('Import file is over 25 MB.')); });
    res.on('end', () => resolve(data));
  });
  req.on('timeout', () => req.destroy(new Error('Import URL took too long to answer.')));
  req.on('error', reject);
}));
