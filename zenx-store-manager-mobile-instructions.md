# zenX Store Manager Mobile — instructions

Free mobile companion for zenX Store Manager. Manage your Zen Cart store
from your phone or tablet: orders, customers, products, barcode lookup
and reports. Fully unlocked — no trial, no popup, no license needed.

## Try it now (staging preview)

Open **https://yourstore.com/zenx-mobile/ (JNS live: https://jnsflooringandsupplies.com/zenx-mobile/)** on your
phone, tap **Try demo data** to click through with sample data, or
**Connect a store** and enter:

- Store URL: `https://staging.jnsflooringandsupplies.com`
- Access token: this phone's own named Store Manager token (admin →
  Tools → zenX Store Manager → name it e.g. "Gina phone" → Generate
  token, then scan the QR code it shows). Adding a token never
  disconnects the desktop or other phones.

## Install on your home screen

- **Android (Chrome):** open the page → ⋮ menu → **Install app** /
  **Add to Home screen**.
- **iPhone/iPad (Safari):** open the page → Share → **Add to Home Screen**.

It then opens full-screen like an app and keeps working read-only
offline from the last pulled data (with a stale-data banner).

## What it does

- **Home:** sales today / 7 days / 30 days / all time, 30-day sales
  chart, orders by status, top products, top customers, low stock.
- **Orders:** list, filter by status, search; tap an order for items,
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
  manage the store: keep the phone locked, and if it is lost, revoke
  that phone's token in admin → Tools → zenX Store Manager (other
  devices keep working).
- Requires the zenX Store Manager plugin on the store (same plugin as
  the desktop app; each device gets its own named token). Product/barcode search needs the updated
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
- No order/customer creation from mobile (desktop/admin does that).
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
