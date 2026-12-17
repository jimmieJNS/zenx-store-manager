# zenX Store Manager v3.2.1 — instructions

Windows + Linux desktop app + Zen Cart companion plugin. Manage your whole
Zen Cart store from your PC in an eMagicOne-style layout. Bulk edit,
import/export, work offline, push when ready. Nothing reaches the store
until you press Push.

## Install
1. Zen Cart admin → Plugins → Plugin Manager → upload/install
   `zenX-Store-Manager-Plugin-v3.3.0.zip` (encapsulated
   `JnsStoreManager/v3.3.0/`). Upgrading keeps your token and enabled state.
2. Tools → zenX Store Manager → name a token (one per device/person,
   e.g. "Jimmie desktop", "Gina phone") → Generate token (shown once,
   with a QR code for phones). Adding a token never disconnects the
   others; each token can be renamed or revoked on its own.
3. Run the app (no install): Windows
   `zenX-Store-Manager-3.2.1-portable.exe` (unsigned, so
   SmartScreen/Avast may warn: More info → Run anyway), or Linux
   `zenX-Store-Manager-3.2.1-x86_64.AppImage` (make it executable;
   needs FUSE, or run with `--appimage-extract-and-run`), or the
   Linux `.tar.gz` (extract, then run `zenx-store-manager` — no FUSE).
   App v3.2.1 needs plugin v3.2.0 for the new Tools/Email/Users actions;
   older plugins still work for the classic views.
4. Enter store URL (https) + token → Connect & pull. Check the URL —
   staging and live look alike, and Push writes to whichever you connected.
   Or Demo data to click through every tab first.

## Tabs (v3.2.0, eMagicOne layout)
Top ribbon tabs: **Favorites · Store · Reports · Tools · Addons ·
Settings · Links**. Right-click any ribbon button to pin it to Favorites;
reorder/remove pins on the Favorites tab (saved on this computer).

- **Store**: Categories & Products (ONE view — category tree with
  **All Products** at the top, then the real top-level categories;
  product grid + inspector, bulk edit, all database fields),
  Product Options & Values, Product Types, Media, SaleMaker,
  Product Manufacturers, Featured Products, Special Products, Customers
  (add/edit), Orders (create/edit/delete order, add customer, invoice &
  packing slip print, send email, status history, shipping label),
  Discount Coupons, Email Templates, Import/Export, Store Language.
- **Reports**: Reports, Additional Reports (low stock, no image/price,
  top customers…), Custom Reports (pick dataset/columns/filter, export),
  Reports over time (orders by day/week/month chart + table).
- **Tools**: Database Backup/Restore, Automated Backup (schedule +
  cron note), Store Diagnostic, Database Compatibility Test,
  Get Data from Web / Post Changes to Web / Pending (Bridge) Data /
  Clear changes, Raw Table Editor, Custom SQL, Outgoing Email,
  FTP Tasks Queue, Program / Product Import / SQL Log Consoles.
  Restore, Raw Table and Custom SQL are guarded: typed
  confirmations, pre-restore backup, read-only SQL by default,
  secret columns masked and never editable.
- **Addons**: Scheduled Tasks (show/active, Open Windows Scheduler;
  cron note on Linux), Automated Product Import, eBay Integration
  (File Exchange listing CSV export with preview/filter), zenX Books,
  Plugins list. **QuickBooks Integration shows only when Zen Books is
  NOT installed** on the connected store (export customers/items/
  invoices/payments as IIF for Desktop or CSV for Online, with account
  mapping; API sync needs your Intuit connection). Demo shows both,
  labeled. No fake syncs anywhere.
- **Settings**: Locations & Taxes, Currencies, Store Configuration
  Advanced, Users & Permissions, theme picker, Quick Connection Switch
  (store profiles), Connection Wizard, Preferences, Application Language.
- **Links**: Open Store, Open Admin, Help / FAQ (searchable, offline).
  A Help button also sits in the title bar.

## Email Templates
Store → Email Templates lists the templates your store actually uses
(`email/email_template_*.html`, overrides included). Edit with
placeholder chips (`$EMAIL_...`, click to insert), preview, Save —
the plugin keeps a timestamped `.bak` backup of the original on every
save. Send Test asks for an address and confirms first; nothing sends
on its own.

## Orders, customers, shipping labels
Create New Order picks an existing customer or adds one inline, adds
products with qty/price, shipping, payment method and status; totals
recalculate as you type. Edit Order loads items/attributes/totals/
history; add, clone or remove products, then save. Delete asks you to
type DELETE. Invoice and Packing Slip open printable views.
Create Shipping Label (in Orders)
shows existing labels from zenX Shipping Labels when that plugin is on
the store; buying a label always asks for typed confirmation first.
If the labels plugin isn't installed, the view says so — rates are
never faked.

## Users & Permissions
Settings → Users & Permissions: admin users (add/edit, assign profile,
set/reset password — masked, hashed on the store, never shown back),
permission profiles, and each profile's page checklist. The superuser
profile is locked to all pages, and the last superuser can't be
demoted or deleted, so you can't lock yourself out.

## Fully unlocked — no Free edition, no trial, no popup
zenX Store Manager is **open as Pro for everyone**: every view unlocked,
unlimited push / bulk edit / import / export, multiple store profiles,
Manufacturers, Options, Featured/Specials/Coupons, SaleMaker, Email
Templates, Users & Permissions, Locations & Taxes, Currencies,
backup restore, Raw Table Editor, Custom SQL, scheduled tasks, eBay
listing export, QuickBooks export (hidden when Zen Books is installed),
zenX Books, drag-and-drop, auto-resize uploads, all product database
fields, full reports and plugin list. No trial, no advertise popup,
no promo banner, no limits. Dangerous tools keep their typed
confirmations (RESTORE / DELETE / WRITE).
A license key is **optional** — existing `ZENX-PRO-…` keys still verify
offline (License button) and show your name, and one key works on your
multiple computers, but nothing is gated behind it.

## All product database fields
Select a product and scroll the inspector to **All database fields**:
every column of `products`, `products_description`, and
`meta_tags_products_description` — including custom zenX columns —
editable with type checks, NULL toggles, confirm-before-save and audit
logging. Primary keys (`products_id`, `language_id`) are read-only.

## zenX Books (Pro)
Addons → zenX Books: account balances, register, vendors, bills,
orders → Books deposits with dry-run preview (record-only — never
moves money), customers sync, product costs, payroll (read-only).
Needs Zen Books installed on the store.

## Safety
- Token stored on the PC encrypted; only its hash lives in Zen Cart.
- Passwords/API keys are masked everywhere and cannot be edited or
  read back from the app. Admin password hashes never leave the store.
- Every push, template save, backup/restore, SQL write and user change
  is audit-logged in the store (Tools → log consoles).
- Backups contain your whole database — treat backup files as
  sensitive. Restore makes a pre-restore backup first.
- Work offline anytime; pulled data and pending edits are saved on
  this computer (Tools → Pending (Bridge) Data shows what's waiting).

## Troubleshooting
- **Linux AppImage won't open / libfuse error**: run
  `./zenX-Store-Manager-3.2.1-x86_64.AppImage --appimage-extract-and-run`
  or use the `.tar.gz` build (no FUSE needed).
- **Windows SmartScreen/Avast warning**: the exe is unsigned —
  More info → Run anyway.
- **"Not authorized"**: that device's token was revoked, or the API is
  disabled. Check Tools → zenX Store Manager — generate that device its
  own named token; other devices keep working.
- **New views say plugin too old**: update the companion plugin to
  v3.3.0 in Plugin Manager (tokens are kept).
- In-app **Help / FAQ** (Links tab or title-bar Help) covers all of
  this offline.

## Mobile companion
zenX Store Manager Mobile is a free installable PWA (no trial, no popup)
for orders, customers, product/barcode lookup, reports and multi-store
switching. Host the `zenx-mobile/` folder on your store over HTTPS
(e.g. `https://yourstore.com/zenx-mobile/`), open it on your phone,
Add to Home Screen, and connect with the store URL + that phone's own
named access token (scan the QR code shown when you generate it). See `zenx-store-manager-mobile-instructions.md`.
