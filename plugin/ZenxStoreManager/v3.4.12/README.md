# zenX Store Manager (Zen Cart companion plugin) v3.4.12

Download: Zen Cart Plugins Library (zenX Store Manager, latest release). Support: https://www.zen-cart.com/threads/207564

Token-authenticated JSON API for the **zenX Store Manager Windows app**:
manage the whole store from the desktop — products, categories,
manufacturers, options/attributes, media and image uploads, coupons,
specials, featured products, orders, customers, shipping/payment/
order-total modules, store configuration, zones, sales reports,
installed-plugin detection, email templates, full order management,
database backup/restore, diagnostics, logs, a raw table browser with
guarded custom SQL, admin users & permissions, and an optional
**zenX Zen Books** add-on —
with offline bulk editing and CSV import/export. Customer passwords are
never exposed.

## Install
1. Copy `ZenxStoreManager/` into `zc_plugins/` so the path is
   `zc_plugins/ZenxStoreManager/v3.4.12/`.
2. Admin → Modules → Plugin Manager → install **zenX Store Manager**.
3. Admin → Tools → zenX Store Manager → name the token (one per device
   or person, e.g. "Office desktop", "Manager phone") → **Generate token**.
   Copy it (shown once, with a QR code for the mobile app) into the app
   with your store URL. The API starts disabled; generating a token
   enables it. Add as many named tokens as you need — each can be
   renamed or revoked on its own without disconnecting the others.

## Upgrade from v1.0.0 / v2.0.0 / v3.x
Copy the new version folder in (`zc_plugins/ZenxStoreManager/v3.4.12/`)
and run the Plugin Manager upgrade. Your access token, enabled state
and audit log are preserved — the desktop app keeps connecting with the
same token, no re-entry needed. The old version folder is removed
automatically (`removesOldVersions`). v3.3.1 adds named multi-token
support: the `zenx_store_manager_tokens` table (created on
install/upgrade/first API use) holds one SHA-256 hash per named token;
your existing token is migrated into it as "Existing token" (rename it
in Tools → zenX Store Manager) and keeps working, and generating a
token for another phone/desktop no longer invalidates it. The old
configuration hash is kept as an auth fallback until that token is
revoked. v3 added the `zenx_sm_books_map` sync-map table; v3.2.0 added
the `ZENX_SM_AUTOBACKUP_*` configuration keys.

## Uninstall
Plugin Manager uninstall removes the menu and settings and deletes all
token rows (API stops immediately, every token gone). The audit and
sync-map tables are kept. Purge:
`DROP TABLE IF EXISTS zenx_store_manager_log, zenx_sm_books_map, zenx_store_manager_tokens;`
(add your DB prefix).

## API
Endpoint: `index.php?main_page=zenx_store_manager_api&sm_action=<action>`
with header `Authorization: Bearer <token>`. All responses are JSON
`{ok:true,...}` (or `{ok:false,error:"..."}`).

Read (GET):
- `ping` — store name, plugin version, capability list, plus installed
  `plugins` summary and zenX `features` probes (null if detection fails)
- `plugins` — installed plugins/modules: `items[]`
  {id, name, version, status, type: zenX|third-party|core-module,
  source: plugin_control|shipping|payment|order_total|detected,
  author, description}, `summary` {total, enabled, zenx, third_party,
  core_modules}, `features` {zen_books, floorum, forum_pro,
  house_credit, abandoned_cart, adhesive_expiry, order_payments,
  store_manager_version, capabilities}. Core shipping/payment/
  order-total modules come from the `MODULE_*_INSTALLED` lists and are
  deduped against `plugin_control`; no configuration values or secrets
  are returned.
- `products?limit&offset` — incl. image, manufacturer_id, tax class,
  free-shipping / call-for-price / virtual flags, date added
- `categories`, `manufacturers`
- `orders?limit` — incl. status_id, payment/shipping method, plus the
  `statuses` list
- `customers` — incl. newsletter flag and pricing group (no passwords)
- `options`, `option_values`, `attributes?limit&offset`
- `media?limit&offset` — product images (empty-image products included)
- `coupons`, `specials`, `featured`
- `configuration` — every configuration row + groups; sensitive values
  masked (see Security)
- `modules?type=shipping|payment|order_total` — installed module codes
  plus their configuration rows
- `zones` — geo zones and their country/zone detail
- `reports` — summary, sales by day (30) / month (12), top products,
  low stock, orders by status, top customers, category counts
- `books` — zenX Zen Books add-on (see below); `{ok:true, available:false,
  error}` when zenX Zen Books is not installed
- `books_products?limit&offset` — {available, cost_available, total,
  items:[{id, model, name, price, cost (null when no products_cost
  column), quantity, status}]}

Write (POST, JSON body):
- `bulk_products {items:[...]}` — model, name, price, quantity, weight,
  status, categories, image, manufacturer_id (max 500 per push)
- `update {dataset, items:[{id,...}]}` — datasets: categories,
  manufacturers, options, option_values, attributes, media, coupons,
  specials, featured, configuration, orders (status_id + optional
  comment, recorded in order history as not customer-notified),
  customers, salemakers, currencies, languages, tax_rates, geo_zones.
  Whitelisted fields only, max 500 items; password/token columns are
  never writable.
- `create {dataset, item}` — coupons, options, option_values, specials,
  featured, categories, manufacturers, salemakers, currencies,
  languages, tax_rates, geo_zones, customers (creates the customer +
  address-book row with a random unknown password; duplicate email is
  refused). Returns the new `id`.
- `delete {dataset, ids:[...]}` — coupons, specials, featured,
  salemakers, currencies (not the store default), languages (not the
  default/only one), tax_rates, geo_zones (with their zone mappings),
  customers (refused when the customer has orders), option_values and
  options (the last two only when no product attribute uses them).
- `upload_media {filename, content_base64, product_id?,
  resize?:{max_width, max_height, quality, format}}` — writes an image
  into the flat catalog `images/` folder and optionally assigns it to a
  product. Optional server-side GD resize (second safety net; aspect
  preserved, never upscales, format jpg/png/gif/webp); without GD the
  original is stored and `resized:false` + `resize_note` returned.
  Response adds {resized, width, height, original_width,
  original_height, format}.
- `books_preview_orders {status_ids:[], account_id, limit}` — orders
  not yet posted to zenX Zen Books (empty status_ids = all statuses):
  {items:[{id, customers_id, customer, email, date, status_id, status,
  total, total_cents, payment_method, suggested_account_id}], count,
  total, total_cents, duplicates_skipped, counts:{matching, eligible,
  returned, duplicates_skipped}}. Suggestion: PayPal/cash payment
  methods match an account of that type/name, else account-name match,
  else the chosen account, else first active account.
- `books_post_orders {items:[{id, account_id}]}` or `{ids, account_id}`
  (max 500) — **record-only** uncleared deposits in the zenX Zen Books
  register (`source_ref` `zenx-sm-order-<id>`); idempotent — mapped or
  already-posted orders are skipped, never double-posted, and no money
  moves. Returns {posted, items:[{id, entry_id, account_id,
  amount_cents}], skipped, skipped_ids, total_cents, errors}.
- `books_create_bill {vendor_id|vendor_name, invoice_number, bill_date,
  due_date, amount, memo, category}` — creates the vendor when a new
  name is given, rejects a duplicate vendor+invoice, inserts bill +
  line. Returns {id, bill_id, vendor_id, vendor_created, amount_cents}.
- `books_sync_customers {ids?:[], mode:create|modify|both}` — store
  customers become zenX Zen Books contacts (default_category `Customer`,
  notes `zenX Store Manager customer #<id>`); modify updates
  name/phone/email for mapped customers; duplicates by map or email are
  skipped. Returns {created, updated, skipped, skipped_ids,
  items:[{customer_id, vendor_id, action}], errors}. Max 500.
- `books_update_costs {items:[{id, cost}]}` — only when a
  `products_cost` column exists; audit-logged. Returns {updated,
  errors}.

### v3.2.0 actions

Email templates:
- `email_templates` (GET) — templates actually present in webroot
  `email/` and/or `includes/email_templates/`, plus template-override
  `includes/templates/<tpl>/email[_templates]` and plugin catalog
  `email/` dirs when present. HTML/text/CSS only (images skipped,
  header/footer pieces are their own entries). Each item:
  {id (= path relative to catalog root), name, path, type
  html/text/css, kind template/header/footer/css, content, modified,
  writable, size, placeholders:[$EMAIL_... style tokens found]}.
  Also returns the searched `dirs`.
- `email_template_save {id, content}` — id must come from
  `email_templates` (arbitrary paths refused). The original is backed
  up first to `<file>.bak-YYYYMMDD-HHMMSS` beside the template (or the
  protected backups dir if that is not writable). Returns {ok, backup}.
- `email_template_test {id,to,subject,body}` — sends via `zen_mail()`
  when available, else `mail()`. Audit-logged.

Orders:
- `order_detail?id=` (GET) — full order row (card/secret fields
  stripped), products with attributes, totals, status history (with
  status names), and customer/delivery/billing addresses.
- `order_create {customer_id | customer:{firstname,lastname,email,
  telephone,address...}, delivery?, billing?, items:[{products_id,
  name, model, price, quantity, tax (percent), attributes?:[{name,
  value, price, prefix}]}], shipping:{title,cost}, discount?,
  payment_method, payment_module_code?, amount_paid?, payment_type?, payment_reference?, decrement_stock?, status, comments, currency, notify?}` — creates real
  `orders` / `orders_products` / `orders_products_attributes` /
  `orders_total` / `orders_status_history` rows. Money is computed
  server-side: line `final_price = price + attribute adjustments`,
  subtotal/tax/shipping/discount/total. A `customer:{...}` snapshot
  does not create a store account (customers_id 0) unless
  `customer_id` is given. Returns {id, subtotal, tax, shipping, total, amount_paid, balance_due, payment_recorded, stock_decremented}.
- `order_update {id, items?, shipping?, discount?, status?, comments?,
  notify?, payment_method?}` — replaces items/totals when items (or
  shipping) are given and recalculates; status/comments add history.
  Note: replacing items rebuilds attribute rows from the supplied
  items, so send attributes with the items to keep them.
- `order_delete {id, confirm:"DELETE"}` — deletes the order and its
  product/attribute/total/history (and coupon-redeem) rows, restocking
  shelf stock the order had decremented. Refused without the confirm
  string. Mobile v16 swipe-deletes orders through this (confirm + Undo
  in the app; the call only fires after the Undo window).
- Order payment labels: an order fully covered by store credit reads
  `Store Credit`, not core's `Gift Certificate/Coupon` (GV/DC) default
  for credit-covered orders, when it has an `ot_zenx_store_credit` /
  `ot_sc` total line and no `ot_gv` line.
- `order_email {id,to,subject,body}` — sends mail and records a
  customer-notified status-history note (subject only, not the body).

Catalog/tools:
- `catalog_meta` (GET) — {product_types, salemakers (salemaker_sales
  or salemakers table), languages, currencies, tax_classes, tax_rates,
  geo_zones, countries, order_statuses}; each is the table's rows
  (secrets masked) or [] when the table does not exist.
- `tools_backup {scope:"db"|"tables", tables?}` — writes a SQL dump
  (structure + data) into a protected backups directory
  (`admin/backups/zenx_store_manager/` when an admin dir exists, else
  `backups/zenx_store_manager/`, else the plugin sibling `backups/`),
  guarded by a deny-all `.htaccess` + `index.html`. Returns
  {ok, file, path, size, tables, table_count}. Dumps are complete
  backups, so they contain whatever the tables contain — treat the
  files as sensitive.
- `tools_backups` (GET) — list {file, size, modified} + `dir`.
- `tools_backup_download?file=` (GET) — base64 content, only when the
  file is under 20 MB; larger backups must be fetched via FTP/admin.
- `tools_restore {file, confirm:"RESTORE"}` — only listed backup
  files; a full pre-restore backup is taken first, then the dump's
  statements are executed. Returns counts + any errors. There is no
  rollback on MyISAM — the pre-restore backup is the safety net.
- `tools_autobackup` (GET, or POST {enabled,frequency,keep}) —
  settings in `ZENX_SM_AUTOBACKUP_ENABLED/FREQUENCY/KEEP/LAST_RUN`
  configuration keys. Execution needs a cron job hitting
  `index.php?main_page=zenx_store_manager_api&sm_action=tools_autobackup_run`
  with the `Authorization: Bearer <token>` header.
- `tools_autobackup_run` (GET/POST, token-auth) — cron entry point:
  no-ops when disabled or not due (unless {force:true}), otherwise
  creates a `zenx-sm-autobackup-*` dump and prunes to the keep count.
- `diagnostics` (GET) — PHP/Zen Cart/DB versions, product/category/
  customer/order counts, writable-dir checks (images, email dirs,
  backups), plugin tables, disk free, extensions, shipping-labels and
  zenX Zen Books presence. No secrets, no absolute paths.
- `compatibility` (GET) — {ok, checks:[{name, ok, detail, required}]}
  for required/optional tables and columns, custom zenX product
  columns, DB prefix and charset. Overall ok reflects required checks.
- `logs?type=program|import|sql|outgoing&limit=` (GET) — program =
  plugin audit log; import = audit rows for import/bulk/upload; sql =
  audit rows for SQL/raw/backup/restore; outgoing = `email_archive`
  to/subject/date only (never bodies), or {available:false}.
- `raw_tables` (GET) — every table with engine row-count estimate.
- `raw_table?table=&limit=&offset=` (GET) — column metadata + rows
  (max 500/page); values in secret-named columns
  (password/token/secret/key/cc_/…) are masked, as are sensitive
  `configuration` values.
- `raw_update {table, pk:{col:val}, fields:{}, confirm:"WRITE"}` —
  single-row update; secret columns and pk columns are refused; the
  pre-change row (secrets masked) is stored in the audit log.
- `custom_sql {sql, write:false, confirm}` — single statement only.
  Read mode (default): SELECT/SHOW/DESCRIBE/EXPLAIN only, 500-row cap,
  secret-named result columns masked, file access refused. Write mode
  requires confirm:"WRITE"; DROP/TRUNCATE and DELETE/UPDATE without
  WHERE require confirm:"WRITE-DESTROY". Privilege/user statements are
  always refused. Every call is audit-logged with string literals
  redacted.
- `shipping_labels?order_id=` (GET) — detects zenX Shipping Labels
  generically (plugin_control label plugins and/or `zenx_labels`-style
  tables) and returns existing labels for the order with safe fields
  only (never label PDF blobs). {available:false} when not installed.
- `shipping_label_rates {order_id, package:{weight,length,width,
  height,type}}` / `shipping_label_buy {..., confirm:"BUY"}` — since
  v3.4.8 these load the zenX Shipping Labels (v1.0.7+) manager and
  quote/buy real ShipStation labels through it (same payment-hold,
  PO Box, low-balance and exact-cost guards as the admin panel;
  pickup orders blocked with confirm-override). Without that plugin,
  an honest "install zenX Shipping Labels" error. Rates/purchases are
  never faked.
- `ftp_queue?limit=` (GET) — recent media-upload history from the
  audit log (the app tracks its own pending queue locally).

Admin users & permissions:
- `admin_users` (GET) — admin users {id, name, email, profile_id,
  profile_name, prev/last/next login dates when present}.
  `admin_pass`, `prev_pass*`, `reset_token` and MFA columns are never
  selected or returned.
- `admin_user_save {id? (omit=create), name, email, profile_id,
  password?}` — password only when provided (min 8 chars), hashed with
  `zen_encrypt_password()` when available else `password_hash()`;
  plaintext is never logged/stored/reported. Refuses demoting or
  disabling the last remaining superuser (profile 1).
- `admin_user_delete {id, confirm:"DELETE"}` — refuses deleting the
  last superuser.
- `admin_profiles` (GET) — profiles with user counts.
- `admin_profile_save {id?, name}` — create/rename (profile 1 may be
  renamed; its id and permissions never change).
- `admin_profile_delete {id, confirm:"DELETE"}` — refuses profile 1
  and profiles with users assigned.
- `admin_profile_pages?profile_id=` (GET) — assigned page_keys from
  `admin_pages_to_profiles` plus available pages from `admin_pages`
  when present.
- `admin_profile_pages_save {profile_id, pages:[page_key...]}` —
  replaces the page set; refuses profile 1 (superuser always has all
  pages) and unknown page_keys when `admin_pages` is present.
  All admin actions are audit-logged (without password material) and
  guard table existence with clear errors on older Zen Cart versions.

## zenX Zen Books add-on
When the zenX Zen Books plugin (`zenx_checks_*` tables, prefixed or not) is
installed, `books` returns {available:true, accounts:[{id, name,
bank_name, account_type, account_last4, opening_balance_cents,
balance_cents, opening_date, active, sort_order}], vendors:[active
vendors with open_cents; account_number/tax fields are never returned],
bills:[latest 500 with vendor_name and balance_cents], register:[latest
500], pay_runs:[latest 50, read-only, with employee_count/net_cents/
gross_cents], mapping:[zenx_sm_books_map rows], summary:
{accounts_total_cents (active accounts), open_bills_cents,
open_bills_count, uncleared_checks_count,
uncleared_checks_total_cents (absolute value),
uncleared_deposits_count, uncleared_deposits_total_cents,
upcoming_bills:[next 10 due], upcoming_bills_cents (due within 30
days), overdue_bills_cents, overdue_bills_count}}. All zenX Zen Books writes
are record-only bookkeeping, capped at 500, idempotent where noted,
and audit-logged; they never move money or print checks.

## External services
None. The desktop app talks only to your store over HTTPS.

## Security
- Tokens stored as SHA-256 hashes only (one named token per device/
  person, each independently revocable, last-used stamped, audit log
  records which token was used); Bearer authentication on every request.
- **Treat every token like an admin password.** A token grants
  whole-store API access — including guarded custom SQL, raw table
  writes, database backup/restore and admin-user management. Give
  each device/person its own named token, never share one, and revoke
  it immediately if a device is lost or a person leaves.
- **Sensitive configuration is masked and read-only:** any key matching
  `PASSWORD`, `SECRET`, `TOKEN`, `_KEY`, `APIKEY` or `PRIVATE`, and all
  `ZENX_STORE_MANAGER_*` keys, return `••••••` instead of the value and
  are rejected if an update tries to change them. The desktop app can
  never read or rotate your payment/shipping credentials or its own
  access token.
- Whitelisted fields per dataset; 500 items max per write; every write
  audit-logged (`zenx_store_manager_log`); `db_cache` cleared after
  catalog-affecting writes so edits show immediately.
- Image uploads: jpg/jpeg/png/gif/webp only, 8 MB max, filename
  sanitized, written flat into `images/` (subfolders in the supplied
  name are stripped — no path traversal). Optional GD resize validates
  the image actually decodes.
- zenX Zen Books: vendor account numbers and tax ids are never returned;
  order deposits are record-only and idempotent; every Books write is
  audit-logged.
- v3.2.0 tools: backup dumps live in a deny-all protected folder and
  downloads need the API token; restores take a pre-restore backup
  first and only accept listed backup files. Custom SQL is read-only
  unless confirmed (WRITE / WRITE-DESTROY), single-statement, with
  secret columns masked and literals redacted in the audit log. Raw
  table writes refuse secret columns. Admin password hashes are never
  returned, and the last superuser cannot be demoted, disabled or
  deleted. Destructive actions require explicit confirm strings
  (DELETE / RESTORE / BUY / WRITE).
- Optional tables/columns are checked before use, so the plugin works
  on a vanilla Zen Cart 2.2.2 as well as customized stores.
- Back up your database before bulk pushes.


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

## v3.4.6 — Web Push new-order notifications (Mobile)

Store Manager Mobile phones can subscribe to Web Push
(`push_config` / `push_subscribe` / `push_unsubscribe` / `push_test`).
The store generates its own VAPID keypair automatically (private key in
configuration under the plugin prefix, masked through the API), stores
one subscription row per phone, and sends a high-urgency encrypted push
(RFC 8291 aes128gcm) when checkout completes — plus a once-a-minute
catch-up sweep on storefront pages for POS/API/manual orders. Each order
pushes once only; expired subscriptions (404/410) are deleted. Requires
PHP OpenSSL + cURL and an HTTPS store. Uninstall deletes subscriptions
and the VAPID keys.


## v3.4.7 — order product search + attribute selectors

New `product_attributes?id=` action returns one product's option rows. Desktop v3.2.12 and Mobile v14 search the whole catalog (model/SKU, name, manufacturer, barcode, ID) in Create/Edit Order — no 2,000-product dropdown limit — and show option selectors with price adjustments when a product has attributes.

## v3.4.8 — shipping label bridge

`shipping_label_rates` / `shipping_label_buy` load the zenX Shipping
Labels (v1.0.7+) manager and quote/buy real ShipStation labels through
it, with the same payment-hold, PO Box, low-balance and exact-cost
guards as the admin labels panel; the audit log shows the Store
Manager token name. Pickup orders are blocked with a confirm-override
instead of quoting store-to-store. No schema/settings/token changes.

## v3.4.9 — store-credit payment label

`orders` / `order_detail`: an order fully covered by store credit now
reads `Store Credit` instead of core's `Gift Certificate/Coupon`
(GV/DC) default, when it has an `ot_zenx_store_credit` / `ot_sc`
total line and no `ot_gv` line. Mobile v16 swipe-deletes orders
through the existing `order_delete` action (confirm + Undo in the
app). No schema/settings/token changes.

## v3.4.11 — installed-plugin classification fix

MODULE_*_INSTALLED rows classify as zenX (zenx_/jns_ codes and modules shipped in a zenX plugin folder, e.g. jns_house_credit, ot_insurance), core (stock Zen Cart codes only) or third-party (everything else) instead of everything non-zenX reading as a core module.

## v3.4.10 — Elite-first shipping_quote

`shipping_quote` now prefers **zenX Elite Shipper** when it is
installed and enabled (the checkout engine on Elite stores), and
falls back to **zenX Shipping** otherwise; returned methods carry
`code:"zenxeliteshipper"` or `code:"zenxshipping"` accordingly.
Documentation version references corrected. No schema, settings or
token changes — upgrading preserves tokens and enabled state.

## v3.4.12 — admin layout only

Tools → zenX Store Manager rebuilt in tabs (Overview / Access Tokens /
Security & Help) with token search, expand/collapse sections, a sticky
generate bar, an unsaved-name warning, status cards/badges, and dark/light
support. Layout only: no API, settings, token or data changes.
