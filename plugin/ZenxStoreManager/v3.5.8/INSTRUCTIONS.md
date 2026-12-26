# zenX Store Manager — instructions (v3.5.4)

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

**Upgrading from v1.0.0 / v2.0.0 / v3.x:** copy in the `v3.5.4` folder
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
uploads are jpg/jpeg/png/gif/webp/avif up to 8 MB into `images/`; WebP/AVIF uploads are kept as .webp/.avif by default (resized in the same format over the type limits, byte-for-byte within them, never overwriting an existing filename), in the app, through this plugin's API, and in Zen Cart admin image fields — tick "Convert WebP/AVIF uploads to JPG" in Tools > zenX Store Manager > Overview > Image uploads if you want them converted instead (an explicit choice sent by the desktop app wins over that store setting for that upload). Image uploads also auto-resize per type — products (incl. additional), categories, manufacturers and attributes each have their own max width/height/quality (fresh-install defaults 1200/800/600/600 px, quality 90; upgrading keeps your previous single limit for every type until you edit one; aspect kept, never upscaled, PNG transparency kept, GIF untouched, existing images never changed); change them with the arrow number boxes in Tools > zenX Store Manager > Overview > Image uploads (0 = no limit, both 0 = resize off for that type). Database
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
surface inside Zen Books: **zenX Remote Check**, **zenX Melio
Payouts** and **zenX Recurring Bills** are detected by table probe
in `features()` / `plugins()` (plus **zenX Payment Fee** by
configuration key), and diagnostics reports them under
`zen_books_connected`. No schema, settings or token changes.

## v3.4.14 — Melio + Remote Check inside Store Manager desktop

Desktop v3.2.19 adds **Melio Payouts** and **Remote Check** sub-tabs
inside its zenX Books view, powered by new API actions
(`melio`, `melio_draft`, `melio_status`, `check_composer`,
`check_transition`, `check_print`). Each screen lights up only when its
plugin is installed on the store; otherwise it shows an install note.

- **Melio:** open Zen Books bills, local payment drafts, approve/cancel.
  Drafts are local records only — nothing is sent to Melio from the
  desktop. The Melio API key and webhook secret are never returned by
  the API (set / not-set only) and are still entered in Zen Cart admin
  Settings only.
- **Remote Check:** awaiting-check queue, print draft (with the same
  confirmations, ABA routing checksum, amount guard and one-live-draft
  reprint guard as admin), preview with sample numbers, calibration
  sheet, and Tracking transitions (deposited / cleared / returned /
  voided; cleared releases the order the same way admin does).
  Routing/account numbers are typed at print time in the desktop, sent
  once over the token-authenticated API to render the PDF, and never
  stored, logged or returned. The desktop saves the PDF where you pick
  and clears the bank fields immediately.

## v3.4.17 — Library review fixes (2026-12-22)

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

## Compatibility and changelog

- **v3.5.8 (2026-12-26):** free-shipping flag preserved exactly (0 normal, 1 always free, 2 special, 3 never free) on product update/create; invalid values refused. Fixes never-free products becoming always-free on Push. Desktop v3.3.6 selector. No schema/token changes.
- **v3.5.7 (2026-12-26):** AVIF uploads follow the WebP rule — kept as .avif by default (resized in AVIF format over the per-type cap when GD AVIF support exists, byte-for-byte within it, original stored unchanged without GD AVIF support), converted to JPG only when the Convert WebP/AVIF to JPG setting is on. Desktop v3.3.5 / Mobile v21 accept .avif.
- **v3.5.4 (2026-12-25):** WebP uploads are kept as WebP by default instead of being forced to JPG. New setting in Tools > zenX Store Manager > Overview > Image uploads ("Convert WebP/AVIF uploads to JPG" checkbox, unticked = keep), stored as ZENX_STORE_MANAGER_WEBP_CONVERT_TO_JPG and seeded 0 (keep) on install/upgrade only when missing, never overwriting an existing value; a missing key also reads as keep, so the new default applies even before the Plugin Manager upgrade is run, and removed on uninstall. When keeping, upload_media, additional_image_upload and the Zen Cart admin observer store WebP as .webp: resized down in WebP format (GD imagewebp at the type's quality, transparency kept, aspect preserved, never upscaled) only when over that type's per-type cap, byte-for-byte within the limits, -2/-3 collision suffix and never overwriting an existing file; a WebP additional image sits beside a WebP main picture, and beside a non-WebP main picture it is refused with the fix named instead of being stored where the gallery would never show it. When conversion is turned on, the previous behaviour returns exactly (JPG, white flatten, same limits/quality, collision suffix, refused without GD WebP support). A desktop upload may send convert_webp_to_jpg true/false explicitly, which wins over the store setting for that upload; no field (mobile, older clients) and the admin observer use the store setting. Existing images are never changed. No schema/token changes; upgrading preserves tokens/settings/data.
- **v3.5.3 (2026-12-25):** Per-type image resize settings. Products (main + additional), categories, manufacturers and attributes each have their own max width / max height / JPEG quality in Tools > zenX Store Manager > Overview > Image uploads (number boxes with up/down arrows; 0 = no limit on that side, both 0 = resize off for that type, WebP still converts). Fresh-install defaults: products 1200x1200, categories 800x800, manufacturers 600x600, attributes 600x600, quality 90. Upgrading from v3.5.2 seeds every type from the existing single setting, so limits do not change until a type is edited; banner/type/artist images follow the products values via the legacy keys. The admin observer, upload_media and additional_image_upload all apply the matching type (WebP-to-JPG included); a desktop client resize can only shrink further than the server cap (smallest wins, never upscale), and desktop auto-resize OFF sends server_resize off so that picture is uncapped. Existing images are never resized. Desktop v3.3.3 adds matching per-type Preferences. No schema/token changes; upgrading preserves tokens/settings/data. 
- **v3.5.2 (2026-12-25):** Zen Cart admin image uploads now auto-resize like the desktop app: product/category/manufacturer/attribute/banner/type/artist image uploads (including additional images) larger than 1200 x 1200 px are resized down in place by the plugin admin observer (aspect preserved, never upscaled, no core edits) - JPEG re-encodes at quality 90 with EXIF phone-photo rotation applied, PNG keeps its format and transparency (lossless), WebP still converts to JPG (white background, same limits/quality, -2/-3 suffix on collision, never overwrites), GIF is left untouched so animations survive (animated PNG and CMYK JPEG too), and images already within the limits are stored byte-for-byte as uploaded. Downloads/media are never resized. New settings in Tools > zenX Store Manager > Overview > Image uploads (max width / max height / JPEG quality, defaults 1200/1200/90; 0 = no limit on that side, both 0 = resize off with WebP still converting), stored as ZENX_STORE_MANAGER_IMAGE_* configuration keys and removed on uninstall; missing keys fall back to the defaults so resizing works even before the Plugin Manager upgrade is run. No API/schema/token changes; upgrading preserves tokens/settings/data.
- **v3.5.1 (2026-12-25):** WebP images auto-convert to JPG on upload (desktop v3.3.1 converts client-side; this plugin converts server-side as the safety net): upload_media and additional_image_upload store any .webp/WebP-bytes upload as .jpg (transparency flattened on white, quality 90, resize honoured), point the product/category/manufacturer/attribute image field at the .jpg, suffix -2/-3 on a filename collision and never overwrite an existing/shared file; without GD WebP support the upload is refused with a clear error and nothing is stored. A new admin observer does the same for Zen Cart admin product/category/manufacturer/attribute image uploads (no core edits; downloads/media untouched). Response adds converted_from_webp; diagnostics adds gd_webp. No schema/settings/token changes; upgrading preserves tokens/settings/data. Also fixes category create fataling on strict-mode stores (categories_description had no default; the insert now supplies it, so no orphan category row).
- **v3.5.0 (2026-12-24):** product_clone (full copy, inactive by default, barcode cleared, image reference shared), attributes_copy/attributes_clear (confirm-gated, downloads remapped), table_columns for the Visual Query Builder, image_diagnostics + image_diagnostics_delete (chunked/cached scan, fresh reference re-check at delete, shared-filename/placeholder/variant protection, bmz_cache clear, audit), failed-token rate limiting per IP + token fingerprint with lockout/backoff (429 + Retry-After), optional token expiry (default never - existing tokens keep working until rotated) and token rotation (old value invalid immediately), and a server-side authenticator (TOTP) step-up gate on Melio approve with no skip (refused until enrolled in admin Security; cancel needs no code; codes are replay-proof and guess-limited). Ping returns a security summary (expiry warning, step-up state). Desktop v3.3.0. Also in v3.5.0: critical-bug fixes - backup scopes full/catalog/orders (plus legacy db/tables) with filename/base64 download aliases and hourly auto-backup; orders/customers paging with offset + total (no 1000 ceiling; customers returns {total, items}); revenue reports exclude cancelled/refunded/void/failed/declined/chargeback/quote statuses; bulk product free-shipping (product_is_always_free_shipping), call-for-price, virtual and tax class actually save, fractional quantities survive, category validation before write and explicit-empty clears all category links; option type_id/type read and validated write, option values must link to an option (no orphans, relink/unlink on update); customer create splits a full name and accepts a single name; generic order update notify actually emails; order-edit attribute/download fidelity (weight/free/discounted/base-included/one-time, download entitlements remapped to new line ids, custom line columns carried). Missing core: add/delete product, add attribute + extended/downloadable attribute editor, attribute variant stock when a stock-by-attributes table exists, category description/meta/image upload (never silently overwrites a shared filename), multilingual product/category text, Price Manager quantity discounts + group pricing + gross price, import/export wizard, customer detail/addresses/group/email, order address/coupon/discount/tax editing + status management, Reports by Date with server aggregation + report designer, advanced filters, SQL library, raw editor pagination/insert/delete/DDL, Mass Changer with preview, automated scripts, local app access control, relevancy/multi-store search, WYSIWYG descriptions, partial UI language (ribbon/core labels, English fallback). Upgrading preserves existing tokens/settings/data; schema self-heals on first use.
- **v3.4.20 (2026-12-23):** Zen Cart **2.0.0 through 2.2.3**, PHP 8.0 or later (Zen Cart 2.2.x itself requires PHP 8.2+). Installer compatibility for Zen Cart 2.0.0/2.0.1 (ScriptedInstallHelpers arrived in 2.0.1 and the configuration-group signature changed in 2.1.0). No settings, data or feature changes.
