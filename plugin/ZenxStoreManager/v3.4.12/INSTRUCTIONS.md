# zenX Store Manager — instructions (v3.4.12)

See README.md for the full API list and security notes. Short version:

**New install:** copy `ZenxStoreManager/` into `zc_plugins/`, install via
Admin → Modules → Plugin Manager, then Tools → zenX Store Manager →
name a token (one per device/person, e.g. "Manager phone") → Generate
token, paste/scan the token + store URL into the app, Connect & pull.
Each token is shown once (with a mobile QR code) and can be renamed or
revoked on its own — adding a token never disconnects the others.

**Upgrading from v1.0.0 / v2.0.0 / v3.x:** copy in the `v3.4.12` folder
and run the Plugin Manager upgrade. Your token and enabled state carry
over — the app keeps working with the same token (it is migrated as the
named token "Existing token"; rename it in admin). v3.3.1 adds the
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

**Uninstall:** Plugin Manager uninstall stops the API, deletes every
token, and removes the settings (including the auto-backup keys). The
audit log and zenX Zen Books sync-map tables are kept; drop
`zenx_store_manager_log`, `zenx_sm_books_map` and
`zenx_store_manager_tokens` (with your DB prefix) to purge them. Backup files
in the protected backups folder are also kept — delete them manually
if you no longer want them.

**Security reminders:** treat every token like an admin password —
it grants whole-store API access (guarded custom SQL, raw table
writes, backup/restore, admin users); one named token per
device/person, revoke immediately if a device is lost. Sensitive
configuration values (passwords, API
keys, tokens) are masked in the app and cannot be edited through it;
image uploads are jpg/jpeg/png/gif/webp up to 8 MB into `images/`;
database backups are complete dumps stored in a deny-all protected
folder — treat them as sensitive; custom SQL is read-only unless you
confirm a write; destructive actions require explicit confirm strings;
back up the database before bulk pushes.


## v3.4.5 — shipping_quote + payment code saving
- New `shipping_quote` POST action {items:[{products_id,qty,price}], postcode, city?, state?, residential?}: live rates (quote only) from the store's shipping module — since v3.4.11, **zenX Elite Shipper is preferred when installed and enabled, falling back to zenX Shipping**. Returns methods[] {id,title,cost,code:"zenxeliteshipper"|"zenxshipping"} cheapest first, or ok:false with the module's error. Requires one of those modules installed; otherwise enter shipping manually.
- `order_create`/`order_update` always save `payment_module_code`: an explicit code wins, otherwise the tender label maps to the in-store/manual module (Credit Card → posinstorecard, Cash → posinstorecash, Zelle → posinstorezelle, Check → moneyorder, PayPal → paypalwpp). Never a gateway code — no gateway transaction exists for staff-created orders.
- `order_update` also saves `shipping_module_code`; `customers` now include default-address postcode/city/state.

## v3.4.4 — order stock + payment ledger

`order_create` decrements shelf stock like checkout/POS (quote orders and `ships_from_vendor` drop-ship products are not decremented; send `decrement_stock:false` to override). Send `amount_paid` (deposit or paid in full) and it is recorded in the zenX Order Payments ledger when that plugin is installed; `orders.balance_due` is always set to total − amount_paid. Editing an order's items adjusts stock by the quantity change; deleting an order that decremented restocks it.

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
locked or the app is closed.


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
