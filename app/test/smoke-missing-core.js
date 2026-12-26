// Headless Electron smoke for missing-core desktop views (demo data).
// Run: cd app && xvfb-run -a ./node_modules/.bin/electron --no-sandbox --disable-gpu test/smoke-missing-core.js
// (profile:load console error is expected: this harness has no main-process IPC.)
const { app, BrowserWindow } = require('electron');
const path = require('path');
app.disableHardwareAcceleration();
const errors = [];
app.whenReady().then(async () => {
  const win = new BrowserWindow({ show: false, width: 1400, height: 900,
    webPreferences: { nodeIntegration: false, contextIsolation: true,
      preload: path.join(__dirname, '../src/preload.js') } });
  win.webContents.on('console-message', (e, level, message) => {
    if (level >= 2) errors.push(message);
  });
  await win.loadFile(path.join(__dirname, '../src/index.html'));
  await new Promise(r => setTimeout(r, 1500));
  const run = js => win.webContents.executeJavaScript(js, true);
  const results = await run(`(async () => {
    const out = [];
    const check = (label, cond) => out.push((cond ? 'PASS ' : 'FAIL ') + label);
    window.confirm = () => true;
    window.prompt = (msg, dflt) => dflt !== undefined ? dflt : 'TEST';
    check('ZenxCore loaded', !!window.ZenxCore);
    loadDemo();
    await new Promise(r => setTimeout(r, 800));
    check('demo products loaded', state.products.length > 0);
    const views = ['pricemanager','importwizard','masschanger','advancedfilters',
      'globalsearch','reportrange','scripts','accesscontrol'];
    for (const v of views) {
      try {
        switchTab(v);
        await new Promise(r => setTimeout(r, 250));
        const el = document.querySelector('#tab-' + v);
        check('view ' + v + ' renders', !!el && el.innerHTML.length > 200 && !el.hidden);
      } catch (e) { check('view ' + v + ' renders (' + e.message + ')', false); }
    }
    // Product bulk bar buttons injected
    switchTab('categories');
    await new Promise(r => setTimeout(r, 400));
    const bodyText = document.body.innerText;
    check('Add product button', bodyText.includes('Add product'));
    check('Category details button', bodyText.includes('Category details'));
    // Mass changer preview
    switchTab('masschanger');
    await new Promise(r => setTimeout(r, 300));
    const previewBtn = [...document.querySelectorAll('#tab-masschanger button')]
      .find(b => /preview/i.test(b.textContent));
    check('mass preview button exists', !!previewBtn);
    if (previewBtn) { previewBtn.click(); await new Promise(r => setTimeout(r, 300)); }
    check('mass preview produced rows or message',
      document.querySelector('#tab-masschanger').innerText.length > 300);
    // Advanced filters run
    switchTab('advancedfilters');
    await new Promise(r => setTimeout(r, 300));
    check('advanced filters renders conditions',
      document.querySelector('#tab-advancedfilters').innerText.includes('Advanced Filters'));
    // Reports by date demo fallback
    switchTab('reportrange');
    await new Promise(r => setTimeout(r, 500));
    check('reports by date renders',
      document.querySelector('#tab-reportrange').innerText.length > 200);
    // Order editor address/coupon fields (demo order)
    switchTab('orders');
    await new Promise(r => setTimeout(r, 400));
    if (typeof openOrderEditor === 'function' && state.orders.length) {
      await openOrderEditor('edit', state.orders[0]);
      await new Promise(r => setTimeout(r, 400));
      check('order editor coupon field', !!document.querySelector('#owCouponAmt'));
      check('order editor address fields',
        document.querySelectorAll('[data-ow-addr]').length === 24);
      check('order editor discount+tax fields',
        !!document.querySelector('#owDiscountAmt') && !!document.querySelector('#owTaxOverride'));
    } else check('order editor opens', false);
    // Raw editor + SQL library UI
    switchTab('raweditor');
    await new Promise(r => setTimeout(r, 400));
    check('raw editor pagination+insert+DDL',
      !!document.querySelector('#rawPrev') && !!document.querySelector('#rawInsert')
      && !!document.querySelector('#rawDdlToggle'));
    switchTab('customsql');
    await new Promise(r => setTimeout(r, 400));
    check('SQL saved library UI', !!document.querySelector('#sqlSaved')
      && !!document.querySelector('#sqlExport'));
    // Preferences notifications
    switchTab('preferences');
    await new Promise(r => setTimeout(r, 400));
    check('preferences notifications', !!document.querySelector('#pfNotifyDesktop')
      && !!document.querySelector('#pfGrossTax'));
    // App language options
    switchTab('applanguage');
    await new Promise(r => setTimeout(r, 300));
    const langSel = document.querySelector('#alLang');
    check('app language es/fr/de', !!langSel && langSel.options.length === 4);
    // Functional: script runner (demo notify), local reports, WYSIWYG
    const log = await ZenxCore.runScript({ name: 'smoke', steps: [{ kind: 'notify', message: 'hi' }] });
    check('script runner demo notify', Array.isArray(log) && log.length > 0);
    const rep = ZenxCore.localReportsRange('2000-01-01', '2999-01-01');
    check('local reports range', !!rep && !!rep.summary);
    check('wysiwyg html', ZenxCore.wysiwygHtml('<p>x</p>').includes('contenteditable'));
    check('access role default admin/no users', !!ZenxCore.currentRole());
    return out;
  })()`);
  results.forEach(r => console.log(r));
  const failed = results.filter(r => r.startsWith('FAIL')).length;
  console.log('console errors:', errors.length ? errors.slice(0, 10) : 'none');
  console.log(failed ? `SMOKE: ${failed} FAIL` : 'SMOKE: ALL PASS');
  app.exit(failed || errors.length ? 1 : 0);
}).catch(e => { console.error('SMOKE ERROR', e); app.exit(2); });
