# zenX Store Manager — instructions (v3.4.15)

See README.md for the full API list and security notes. Download the
plugin from the Zen Cart Plugins Library listing once it is approved
there; the desktop/mobile apps are separate downloads from the
author's GitHub releases. Support:
https://www.zen-cart.com/threads/207564 — short version:

**New install:** copy `ZenxStoreManager/` into `zc_plugins/`, install via
Admin → Modules → Plugin Manager, then Tools → zenX Store Manager →
name a token (one per device/person, e.g. "Manager phone") → Generate
token, paste/scan the token + store URL into the app, Connect & pull.
Each token is shown once (with a mobile QR code) and can be renamed or
revoked on its own — adding a token never disconnects the others.

**Upgrading from v1.0.0 / v2.0.0 / v3.x:** copy in the `v3.4.15` folder
and run the Plugin Manager upgrade. Your tokens, enabled state and
settings carry over — the app keeps working with the same token (it is
migrated as the named token "Existing token"; rename it in admin).
Delete the old version folder yourself after upgrading; Zen Cart does
not remove it for you. v3.3.1 adds the
`zenx_store_manager_tokens` table for named multi-token support.
v3.2.0 added `ZENX_SM_AUTOBACKUP_*` configuration keys and gained:
email-template editing with timestamped backups, full order
detail/create/update/delete/email, catalog meta (product types,
salemakers, languages, currencies, tax classes/rates, geo zones,
countries, order statuses), generic create/update/delete for
salemakers/currencies/languages/tax rates/geo zones/customers,
database backup/list/download/restore plus cron-driven auto-backup,
diagnostics and compatibility checks, program/import/SQL/outgoing-mail
logs, a raw table browser and guarded custom SQL, shipping-label
detection and, since v3.4.8, a real rates/buy bridge through zenX
Shipping Labels v1.0.7+ (never faked), an upload-history
queue, and admin users & permissions (users, profiles, profile page
permissions; password hashes are never exposed and the last superuser
is protected).

**Auto-backup cron:** enable it in the app (`tools_autobackup`), then
schedule a cron job that requests
`index.php?main_page=zenx_store_manager_api&sm_action=tools_autobackup_run`
with the `Authorization: Bearer <token>` header (daily is fine; the
run enforces the configured frequency and prunes old auto-backups).

**Uninstall:** Plugin Manager uninstall removes everything the plugin
created in the database: the admin menu page, all its settings
(including the auto-backup and push VAPID keys) and settings group,
and all five tables — `zenx_store_manager_log`, `zenx_sm_books_map`,
`zenx_store_manager_tokens`, `zenx_store_manager_push_subscriptions`
and `zenx_store_manager_push_sent` (with your DB prefix). The API
stops and every token and phone subscription is gone. **Backup files
are not deleted** — dumps in the backups folder remain, because they
are your backups; delete that folder manually if unwanted.

**Security reminders:** treat every token like an admin password —
it is admin-level, whole-store API access (guarded custom SQL, raw
table writes, backup/restore, admin users), and a backup download
returns the full database to whoever holds the token. One named token
per device/person; revoke immediately if a device is lost (revoking
also stops that phone's push order alerts). Sensitive configuration
values (passwords, API keys, tokens) are masked and refused in the
configuration dataset and in custom SQL/raw writes, so the app's
normal screens never show or edit payment credentials — but that
masking does not stop a token holder who goes looking, so only hand
tokens to people/devices you would trust with an admin login. Image
uploads are jpg/jpeg/png/gif/webp up to 8 MB into `images/`. Database
backups are complete dumps in a folder guarded by a deny-all
`.htaccess` — **on nginx that file is ignored, so block the backups
folder in your server config or keep backups outside the web root**;
treat dumps as sensitive. A restore stops at the first failed
statement and reports it; the pre-restore backup stays on the server.
Custom SQL is read-only unless you confirm a write; destructive
actions require explicit confirm strings; back up the database before
bulk pushes. Credits: `admin/qrcode.js` is Kazuhiko Arase's QR Code
Generator (MIT License).


## v3.4.5 — shipping_quote + payment code saving
- New `shipping_quote` POST action {items:[{products_id,qty,price}], postcode, city?, state?, residential?}: live rates (quote only) from the store's shipping module — since v3.4.11, **zenX Elite Shipper is preferred when installed and enabled, falling back to zenX Shipping**. Returns methods[] {id,title,cost,code:"zenxeliteshipper"|"zenxshipping"} cheapest first, or ok:false with the module's error. Requires one of those modules installed; otherwise enter shipping manually.
- `order_create`/`order_update` always save `payment_module_code`: an explicit code wins, otherwise the tender label maps to the in-store/manual module (Credit Card → posinstorecard, Cash → posinstorecash, Zelle → posinstorezelle, Check → moneyorder, PayPal → paypalwpp). Never a gateway code — no gateway transaction exists for staff-created orders.
- `order_update` also saves `shipping_module_code`; `customers` now include default-address postcode/city/state.

## v3.4.4 — order stock + payment ledger

`order_create` decrements shelf stock like checkout/POS (quote orders and `ships_from_vendor` drop-ship products are not decremented; send `decrement_stock:false` to override). Send `amount_paid` (deposit or paid in full) and it is recorded in the zenX Order Payments ledger when that plugin is installed; `orders.balance_due` is always set to total − amount_paid. Editing an order's items adjusts stock by the quantity change (checkout orders included when `STOCK_LIMITED` is on); deleting an order that decremented restocks it. `notify:true` on order create/update emails the customer.

## v3.4.2 — MySQL 8.4 reserved-word fix

Optional-column SQL aliases are now backtick-quoted (`AS \`virtual\``).
`virtual` is a reserved word in MySQL 8.4, so the bare alias was a
fatal SQL error and no products loaded (reported by pilou2 on Zen Cart
3.0.0-dev, PHP 8.4, MySQL 8.4.13). No API, settings or data changes;
tokens and enabled state carry over on upgrade.

## v3.4.0 — Inventory Maintenance mobile scan-count

New API actions for the Store Manager mobile **Inventory** tab:
`inventory_lookup` (exact barcode/model/id, duplicate-aware, returns qty +
in-store/drop-ship state) and `inventory_qty` (set/add/subtract qty,
optional in-store flag, expected-qty guard, audit-logged; price never
touched). `products` now also returns `barcode`, and `bulk_products` can
update it (desktop barcode column/search). Upgrading preserves tokens and
enabled state; no new tables.

## Push notifications (v3.4.6+)

Nothing to configure in admin: install/upgrade the plugin, then on the
phone open Store Manager Mobile → Stores → **Enable push notifications**
→ Allow. New orders push to the phone (tone + vibration) even when it is
locked or the app is closed. Alerts go through the phone's push service
(Google, Mozilla, Apple or Microsoft) with the customer name and order
total encrypted, and your store owner's email as the VAPID contact —
only after a phone subscribes; nothing is sent to the plugin author.
Revoking a token removes that phone's subscription, disabling the API
stops all alerts, and Tools → zenX Store Manager → Access Tokens lists
subscribed phones with a Remove control.


## v3.4.7 — order product search + attribute selectors

New `product_attributes?id=` action returns one product's option rows. Desktop v3.2.12 and Mobile v14 search the whole catalog (model/SKU, name, manufacturer, barcode, ID) in Create/Edit Order — no 2,000-product dropdown limit — and show option selectors with price adjustments when a product has attributes.

## v3.4.8 — shipping label bridge

`shipping_label_rates` / `shipping_label_buy` load the zenX Shipping
Labels (v1.0.7+) manager and quote/buy real ShipStation labels through
it (same payment-hold, PO Box, low-balance and exact-cost guards as
the admin panel; audit shows the token name). Pickup orders are
blocked with confirm-override. No schema/settings/token changes.

## v3.4.9 — store-credit payment label

Orders fully covered by store credit read `Store Credit` instead of
core's `Gift Certificate/Coupon` default (when an
`ot_zenx_store_credit` / `ot_sc` total line exists and no `ot_gv`
line). Mobile v16 swipe-deletes orders via `order_delete`.
No schema/settings/token changes.

## v3.4.11 — installed-plugin classification fix

MODULE_*_INSTALLED rows classify as zenX (zenx_/jns_ codes and modules shipped in a zenX plugin folder, e.g. jns_house_credit, ot_insurance), core (stock Zen Cart codes only) or third-party (everything else) instead of everything non-zenX reading as a core module.

## v3.4.10 — Elite-first shipping_quote

`shipping_quote` prefers **zenX Elite Shipper** when installed and
enabled, falling back to **zenX Shipping**; method `code` is
`zenxeliteshipper` or `zenxshipping` accordingly. Documentation
version corrected. No schema/settings/token changes.

## v3.4.12 — admin layout only

Tools → zenX Store Manager is rebuilt in tabs (**Overview / Access Tokens /
Security & Help**), each section its own page: headings and help on the left,
fields on the right, token search, expand/collapse sections, a sticky
generate bar, an unsaved-name warning, status cards/badges, and dark/light
support. No API, settings, token or data changes — existing tokens and the
enabled state carry over on upgrade.


## v3.4.13 — Zen Books-connected plugin detection

Installed-plugin detection now knows the standalone plugins that
surface inside Zen Books: **zenX Check Composer**, **zenX Melio
Payouts** and **zenX Recurring Bills** are detected by table probe
in `features()` / `plugins()` (plus **zenX Payment Fee** by
configuration key), and diagnostics reports them under
`zen_books_connected`. No schema, settings or token changes.

## v3.4.14 — Melio + Check Composer inside Store Manager desktop

Desktop v3.2.19 adds **Melio Payouts** and **Check Composer** sub-tabs
inside its zenX Books view, powered by new API actions
(`melio`, `melio_draft`, `melio_status`, `check_composer`,
`check_transition`, `check_print`). Each screen lights up only when its
plugin is installed on the store; otherwise it shows an install note.

- **Melio:** open Zen Books bills, local payment drafts, approve/cancel.
  Drafts are local records only — nothing is sent to Melio from the
  desktop. The Melio API key and webhook secret are never returned by
  the API (set / not-set only) and are still entered in Zen Cart admin
  Settings only.
- **Check Composer:** awaiting-check queue, print draft (with the same
  confirmations, ABA routing checksum, amount guard and one-live-draft
  reprint guard as admin), preview with sample numbers, calibration
  sheet, and Tracking transitions (deposited / cleared / returned /
  voided; cleared releases the order the same way admin does).
  Routing/account numbers are typed at print time in the desktop, sent
  once over the token-authenticated API to render the PDF, and never
  stored, logged or returned. The desktop saves the PDF where you pick
  and clears the bank fields immediately.

## v3.4.15 — Library review fixes (2026-12-22)

Security and functional fixes from the Zen Cart Plugins Library review
of v3.4.12; upgrading preserves tokens, settings and data. Deletes of
currencies/languages/tax rates/geo zones/sales act on the right
records; shipping-only order edits keep attributes and discount lines;
item edits adjust stock (checkout orders included when `STOCK_LIMITED`
is on); price changes refresh price search/sorting; `notify` emails
the customer; restore/custom SQL report failures instead of dying;
credential masking widened and enforced in custom SQL/raw updates;
revoking a token stops that phone's push alerts and disabling the API
stops all alerts (subscribed phones are listed in admin with a Remove
control); backup names/folder hardened (see the nginx warning);
PHP 8.5 deprecations and admin array warnings fixed; token generation
redirects after POST; uninstall removes all five plugin tables, its
settings and settings group (backup files remain — delete manually).
