# zenX Store Manager Mobile — instructions

Free mobile companion for zenX Store Manager. Manage your Zen Cart store
from your phone or tablet: orders, customers, products, barcode lookup
and reports. Fully unlocked — no trial, no popup, no license needed.

## Try it now (staging preview)

Open **https://yourstore.com/zenx-mobile/ (JNS live: https://jnsflooringandsupplies.com/zenx-mobile/)** on your
phone, tap **Try demo data** to click through with sample data, or
**Connect a store** and enter:

- Store URL: `https://staging.jnsflooringandsupplies.com`
- Access token: a Store Manager token for this phone
  (admin → Tools → zenX Store Manager → generate a named token, one per
  device/person; each can be revoked on its own).

## Install on your home screen

- **Android (Chrome):** open the page → ⋮ menu → **Install app** /
  **Add to Home screen**.
- **iPhone/iPad (Safari):** open the page → Share → **Add to Home Screen**.

It then opens full-screen like an app and keeps working read-only
offline from the last pulled data (with a stale-data banner).

## What it does

- **Home:** sales today / 7 days / 30 days / all time, 30-day sales
  chart, orders by status, top products, top customers, low stock.
- **Orders:** **＋ Create Order** (pick an existing customer or type a new one, search and tap products to add them, set qty/price, shipping, payment method and status, confirm the total — no payment is taken on the phone); list, filter by status, search; tap an order for items,
  totals, addresses, status history and shipping/tracking status.
  Update the status from the phone (confirm first; optional
  "email the customer" sends a status email through the store).
- **Customers:** search, tap-to-call / tap-to-email, recent orders.
- **Products:** search by ID, model/SKU, name or barcode; **📷 Scan**
  uses the phone camera as a barcode scanner (Chrome/Android and recent
  Safari, HTTPS + camera permission; manual entry always works).
  Product detail shows price, stock and status, and can set the exact
  stock quantity after a confirm. Prices are never changed from mobile.
- **Stores:** save multiple stores and switch between them.
- **Shipping:** order detail shows label/tracking status when zenX
  Shipping Labels is installed. Buying labels stays in admin/desktop.
- **Offline:** last pulled data stays readable with a banner; status and
  stock changes are blocked offline instead of queued, so nothing is
  applied twice or out of order.

## Security

- The access token is stored only on the phone (browser local storage)
  and sent only to your store over HTTPS. Anyone with the token can
  manage the store: keep the phone locked, and if it is lost,
  regenerate/revoke the token in admin → Tools → zenX Store Manager.
- Requires the zenX Store Manager plugin on the store (same plugin and
  token as the desktop app). Product/barcode search needs the updated
  plugin with the `product_search` endpoint.

## Hosting it for your real store

The app is plain static files (`index.html`, `app.js`, `demo.js`,
`style.css`, `sw.js`, `manifest.webmanifest`, `icons/`). Upload the
folder anywhere HTTPS — for example `yourstore.com/zenx-mobile/` on the
store itself (same origin, simplest), or any static host; the plugin
API sends CORS headers for the token-authenticated calls, so a
different origin works too. Nothing in the app contains store data or
secrets; each phone connects with its own saved token.

## Limits (v1)

- No label buying from mobile (status/tracking only).
- Orders can be created from mobile; customer creation happens inline on the Create Order form.
- Camera barcode scanning depends on browser support; typing the
  barcode/model always works.
- Orders/customers lists pull the most recent 500.

## Update Dec 16, 2026 (connect fix + Email Customer)
- Connect a store now opens the form from the welcome screen and Stores tab; connecting shows progress, errors show in the form with what to fix, and a store is only saved after a successful test.
- Top refresh button spins while reloading and confirms when updated; with no store connected it opens the connect form.
- Order detail and customer detail have an **Email Customer** button: pick a template (order update, question, pickup ready, shipping update, blank), edit, confirm, send from the store (audit-logged, noted on the order), or open in your mail app instead.
- If the phone still shows the old version: close the app fully and reopen; if needed remove the home-screen icon, open https://yourstore.com/zenx-mobile/ (JNS live: https://jnsflooringandsupplies.com/zenx-mobile/) in the browser, refresh once, then Add to Home Screen again.

## Update Dec 16, 2026 (new-order alert sound)
- While the app is open and connected, it checks for new orders every
  60 seconds. A new order plays a chime, vibrates the phone, and shows
  a **🔔 New order #… $…** banner — tap it to open the order. If you
  allow browser notifications, you also get a notification.
- **Turn it on:** Stores tab → **New-order alerts** → sound toggle on,
  then tap **▶ Test sound** once (phones only let an app make sound
  after you tap something). **Enable notifications** is optional.
- Existing orders never alert: the first pull after connecting just
  remembers the newest order number, and only orders that arrive after
  that chime. The setting and last-seen order are remembered per store.
- Try it without a real order: **Try demo data** → Stores tab →
  **🔔 Simulate a new order (test alert)**.
- Alerts only fire while the app is open (foreground or recently used);
  this is not a push-notification service, so a closed app stays quiet.

## Update Dec 18, 2026 (Mobile v10 — Create Order + version at top)
- The version now shows at the top next to **zenX Mobile** (v10), so you can tell at a glance whether the phone updated.
- **Orders → ＋ Create Order** places an order from the phone using the same plugin API as the desktop app.
- Update check: the app now asks the browser to check for a new version every time it opens or comes back to the front, and reloads itself once when a new version takes over. If the top still does not show the new version, close the app fully and reopen it.

## Update Dec 18, 2026 (Mobile v11 — stock, payment + shipping recording)

- Create Order now has a **shipping method drop-down** (Store Pickup, Vendor Pickup, UPS/FedEx/USPS, Freight, Local Delivery, Other) and records the shipping title, module code and cost on the order.
- **Amount paid** field: blank = paid in full, enter a deposit if partial, Quote Only / On Account = $0. The amount is recorded in the zenX Order Payments ledger (needs plugin v3.4.4) and `balance_due` is set.
- Shelf stock is decremented when the order is created (quotes and drop-ship/vendor items are not decremented).
- Payment method drop-down now also records the payment module code (in-store cash/card/Zelle) and an optional payment reference (check # / Zelle ref).

## Update Dec 18, 2026 (Mobile v12 — live shipping rates + Credit Card saving)
- Create Order: enter the ship-to ZIP (prefilled from an existing customer's address), pick UPS / FedEx / USPS / Freight, and the live rate from the store's zenX Shipping module fills in automatically. **Get shipping rates** lists every service — tap one to use it. A carrier order can no longer save with $0 shipping by accident (a real FREE-shipping $0 rate still works).
- Payment: choosing **Credit Card** (also Check / PayPal) now saves its module code on the order, so the admin Payment/Shipping column is no longer blank. Requires plugin v3.4.5 for live rates.

## Update Dec 18, 2026 (push notifications — locked phone) v13

- New orders now send a real **Web Push** from the store (Store Manager
  plugin v3.4.6+): your phone plays its notification tone and vibrates
  **even when the phone is locked and the app is closed**. Tap the
  notification to open the order.
- **Turn it on:** Stores tab → **Enable push notifications** → Allow.
  A test push is sent right away; **Send test push** re-checks any time.
  Lock the phone and listen for the tone.
- No tone? Phone Settings → Apps → this app (or Chrome) → Notifications
  on **with sound**; Do Not Disturb off or allow this app through;
  Battery → Unrestricted. Android controls the tone — pick it in the
  app's notification settings.
- Push is tied to the active store; switching stores re-subscribes.
  Existing orders never push — only orders after you enable it.


## v14

Create Order searches the whole catalog by model/SKU, name, manufacturer or barcode. Products with options show attribute selectors (with price adjustments) on the order line — no manual typing needed. Needs plugin v3.4.7 for the selectors.

## Swipe to delete (v15, orders added v16, touch fix v17)

Swipe left on an order (or tap the \u2039 on the row's right edge to reveal Delete), a customer, a saved store, a Create Order line, or a counted-this-session entry to reveal **Delete** (a long swipe asks right away). Confirm, and you get a few seconds to tap **Undo** before it is final — an order or customer is only deleted from the store after the Undo time runs out. Deleting an order is permanent after that; orders paid fully with store credit read **Store Credit** (not Gift Certificate/Coupon).

## v18 (2026-12-24)

Clone a product (inactive, own model, barcode cleared), copy/paste/clear
attributes, credit memo printing, image diagnostics summary card
(full table + delete stay on desktop), add/delete product, customer
addresses + pricing group, token-expiry warning banner, and all
orders/customers pulled (paged, no 1000 ceiling). Needs plugin v3.5.0
for the new actions; older plugins degrade with a clear error.

## v19 (2026-12-25) — product picture upload

Mobile had no image upload before v19 (image diagnostics summary only),
so the desktop WebP-to-JPG, per-type resize and Push-highlight changes
had nothing to apply to on the phone. Now: open a product → **Picture**
→ **Upload / replace main picture** or **Add additional picture**
(camera or gallery). The upload goes straight to the store through the
plugin API, so WebP converts to JPG and the store's Products size limit
(Tools → zenX Store Manager → Image uploads) applies exactly like
desktop/admin — and it is **live right away, no Push step** (mobile has
no Push products; saves write direct). Phone photos over ~7.5 MB are
shrunk on the phone first (max 2000px) to fit the plugin's 8 MB limit.
Needs plugin v3.5.1+ for WebP conversion, v3.5.3+ for per-type limits.

## v20 (2026-12-25) — WebP kept by default, store decides

Supersedes the v19 WebP wording above. Mobile no longer treats WebP
as always-converted-to-JPG: the server plugin decides whether WebP
is kept (the default) or converted to JPG, per the store setting,
and mobile never forces JPG for WebP. Pictures up to ~7.5 MB —
WebP included, and the file picker accepts WebP — are sent
untouched for the server to keep/convert/resize. The one exception
is the over-~7.5 MB shrink on the phone (max 2000px, to fit the
plugin's 8 MB limit): a WebP shrinks to WebP when the phone's
browser canvas can encode WebP, so the store setting still
decides; only when canvas cannot encode WebP does it shrink to
JPG, and the confirmation toast says so. The toast wording follows
the server's `converted_from_webp` flag — "WebP converted to JPG by
the store setting" only when the store actually converted, "kept
as WebP" when it did not.
