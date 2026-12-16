# zenX Store Manager + Mobile

Desktop (Windows/Linux) + mobile PWA + Zen Cart companion plugin.
eMagicOne-style layout: Favorites · Store · Reports · Tools · Addons ·
Settings · Links. Categories & Products in one tree view, all product
database fields editable, orders/customers (create/edit/email), email
templates, SaleMaker, coupons, taxes, currencies, users & permissions,
backup/restore, diagnostics, raw table editor, guarded custom SQL,
scheduled tasks, eBay listing export, QuickBooks export (shown only
when Zen Books is not installed), zenX Books add-on, plugin detection,
bulk edit, CSV/XML/Excel import-export, offline pending edits.

**Fully unlocked Pro for everyone — no Free edition, no trial, no
popup, no limits.** License key entry is optional; nothing is gated.

Mobile: installable PWA in `mobile/` — orders (filter/status/email
customer), customers, product/barcode lookup, reports, multi-store.
Host it at `yourstore.com/zenx-mobile/` over HTTPS and connect with
the same token as desktop.

- `app/` Electron source (`npm install`, `npm test`, `npm run dist:win`,
  `npm run dist:linux`)
- `plugin/JnsStoreManager/v3.2.0/` encapsulated Zen Cart plugin
  (older versions kept for reference)
- `mobile/` PWA source
- `tools/license-keygen.js` optional license keys (public key only in
  the app; private key is never committed or shipped)
- Instructions: `zenx-store-manager-instructions.md` +
  `zenx-store-manager-mobile-instructions.md` in release packages

GPL-2.0. Zen Cart 2.2.0–2.2.2.
