# zenX Store Manager + Mobile

Desktop (Windows/Linux) + mobile PWA + Zen Cart companion plugin.
eMagicOne-style layout: Favorites · Store · Reports · Tools · Addons ·
Settings · Links. Categories & Products in one tree view, all product
database fields editable, orders/customers (create/edit/email), email
templates, SaleMaker, coupons, taxes, currencies, users & permissions,
backup/restore, diagnostics (including Image Diagnostics), raw table
editor, guarded custom SQL, scheduled tasks, eBay listing export,
QuickBooks export (shown only when Zen Books is not installed),
zenX Books add-on, plugin detection, bulk edit, CSV/XML/Excel
import-export, offline pending edits.

**Fully unlocked Pro for everyone — no Free edition, no trial, no
popup, no limits.** License key entry is optional; nothing is gated.

Current: desktop **3.3.6**, plugin **v3.5.8**, mobile **v21**.

3.3.6 / v3.5.8 fix: the old "Free ship" checkbox was lying — Zen
Cart's shipping flag has four values (Normal / Always free / Special /
Never free), and a Never free product showed the box checked. Worse,
pushing any edit on a Never free product could flip it to Always free.
The grid and product panel now show a Shipping selector with all four
choices, and the plugin preserves all four values exactly on every
push, create, import and bulk change. If you used an earlier version,
check any never-free product you edited and pushed.

Also recent: WebP and AVIF pictures are kept as-is by default (a
setting converts them to JPG instead), with per-type auto-resize for
products, categories, manufacturers and attributes, and Image
Diagnostics (missing / no-image / unused lists) in the desktop app,
mobile and Zen Cart admin.

Mobile: installable PWA in `mobile/` — orders (filter/status/email
customer), customers, product/barcode lookup, reports, multi-store.
Host it at `yourstore.com/zenx-mobile/` over HTTPS and connect with
the same token as desktop.

- `app/` Electron source (`npm install`, `npm test`, `npm run dist:win`,
  `npm run dist:linux`)
- `plugin/ZenxStoreManager/v3.5.8/` encapsulated Zen Cart plugin
  (older versions kept for reference)
- `mobile/` PWA source
- Instructions: `zenx-store-manager-instructions.md` +
  `zenx-store-manager-mobile-instructions.md` in release packages

GPL-2.0. Zen Cart 2.0.0–2.2.3.
