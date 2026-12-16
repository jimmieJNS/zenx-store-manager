# zenX Store Manager — instructions

See README.md for the full API list and security notes. Short version:

**New install:** copy `JnsStoreManager/` into `zc_plugins/`, install via
Admin → Modules → Plugin Manager, then Tools → zenX Store Manager →
Generate new access token, paste the token + store URL into the Windows
app, Connect & pull.

**Upgrading from v1.0.0 / v2.0.0 / v3.x:** copy in the `v3.2.0` folder
and run the Plugin Manager upgrade. Your token and enabled state carry
over — the app keeps working with the same token. v3.2.0 adds no new
tables (it adds `ZENX_SM_AUTOBACKUP_*` configuration keys) and gains:
email-template editing with timestamped backups, full order
detail/create/update/delete/email, catalog meta (product types,
salemakers, languages, currencies, tax classes/rates, geo zones,
countries, order statuses), generic create/update/delete for
salemakers/currencies/languages/tax rates/geo zones/customers,
database backup/list/download/restore plus cron-driven auto-backup,
diagnostics and compatibility checks, program/import/SQL/outgoing-mail
logs, a raw table browser and guarded custom SQL, shipping-label
detection (existing labels; rates/buy stay in the admin labels panel
unless a bridge class is present — never faked), an upload-history
queue, and admin users & permissions (users, profiles, profile page
permissions; password hashes are never exposed and the last superuser
is protected).

**Auto-backup cron:** enable it in the app (`tools_autobackup`), then
schedule a cron job that requests
`index.php?main_page=zenx_store_manager_api&action=tools_autobackup_run`
with the `Authorization: Bearer <token>` header (daily is fine; the
run enforces the configured frequency and prunes old auto-backups).

**Uninstall:** Plugin Manager uninstall stops the API and removes the
token/settings (including the auto-backup keys). The audit log and Zen
Books sync-map tables are kept; drop `zenx_store_manager_log` and
`zenx_sm_books_map` (with your DB prefix) to purge them. Backup files
in the protected backups folder are also kept — delete them manually
if you no longer want them.

**Security reminders:** sensitive configuration values (passwords, API
keys, tokens) are masked in the app and cannot be edited through it;
image uploads are jpg/jpeg/png/gif/webp up to 8 MB into `images/`;
database backups are complete dumps stored in a deny-all protected
folder — treat them as sensitive; custom SQL is read-only unless you
confirm a write; destructive actions require explicit confirm strings;
back up the database before bulk pushes.
