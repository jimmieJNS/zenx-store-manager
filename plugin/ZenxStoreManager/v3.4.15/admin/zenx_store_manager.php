<?php
/** zenX Store Manager admin: enable API + manage named access tokens. */
require 'includes/application_top.php';
require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxStoreManager.php';
$manager = new ZenxStoreManager();
$manager->ensureSchema();
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
// Array-safe request reads: a value sent as an array reads as empty,
// never an "Array to string conversion" warning.
$str = static fn($v): string => is_string($v) ? $v : '';
$int = static fn($v): int => is_scalar($v) ? (int)$v : 0;
$newToken = null;
$newTokenName = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($str($_SESSION['securityToken'] ?? null), $str($_POST['securityToken'] ?? null))) {
        $messageStack->add_session('Security token mismatch.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER));
    }
    $action = $str($_POST['zenx_sm_action'] ?? null);
    $adminId = $int($_SESSION['admin_id'] ?? null);
    if ($action === 'enable') $manager->saveConfig('ENABLED', '1');
    if ($action === 'disable') $manager->saveConfig('ENABLED', '0');
    if ($action === 'generate') {
        $newTokenName = trim($str($_POST['zenx_sm_token_name'] ?? null));
        if ($newTokenName === '') $newTokenName = 'Unnamed token';
        $created = $manager->createToken($newTokenName, $adminId);
        $manager->log('token_generated', 'Admin ' . $adminId . ' created token "' . $newTokenName . '"');
        // Redirect after POST: reloading the result page must not
        // generate a second token. The plain token rides in the
        // session once (show-once flash) and is cleared on display.
        $_SESSION['zenx_sm_new_token'] = ['token' => $created, 'name' => $newTokenName];
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=tokens'));
    }
    if ($action === 'rename') {
        $name = trim($str($_POST['zenx_sm_token_name'] ?? null));
        if ($manager->renameToken($int($_POST['zenx_sm_token_id'] ?? null), $name)) {
            $manager->log('token_renamed', 'Admin ' . $adminId . ' renamed a token to "' . $name . '"');
        }
    }
    if ($action === 'revoke') {
        // Revoking also removes that token's push subscriptions, so a
        // lost phone stops receiving order alerts, not just API access.
        $revoked = $manager->revokeToken($int($_POST['zenx_sm_token_id'] ?? null));
        if ($revoked !== null) {
            // Belt and braces: if subscriptions are linked by token
            // name only (no token_id column), remove this token's
            // phones here too. With a token_id column the class
            // removes them by id inside revokeToken().
            global $db;
            $cols = $db->Execute("SHOW COLUMNS FROM " . DB_PREFIX
                . "zenx_store_manager_push_subscriptions LIKE 'token_id'");
            if ($cols->EOF) {
                $db->Execute("DELETE FROM " . DB_PREFIX
                    . "zenx_store_manager_push_subscriptions WHERE token_name='"
                    . zen_db_input($revoked) . "'");
            }
            $manager->log('token_revoked', 'Admin ' . $adminId . ' revoked token "' . $revoked . '"');
            $messageStack->add_session('Token "' . $revoked . '" revoked. That device stops connecting and its push order alerts stop too. Other tokens keep working.', 'success');
        }
    }
    if ($action === 'push_remove') {
        global $db;
        $subId = $int($_POST['zenx_sm_subscription_id'] ?? null);
        if ($subId > 0) {
            $db->Execute("DELETE FROM " . DB_PREFIX
                . "zenx_store_manager_push_subscriptions WHERE subscription_id=" . $subId);
            $manager->log('push_subscription_removed', 'Admin ' . $adminId . ' removed a push subscription');
            $messageStack->add_session('Phone removed — it will no longer receive push order alerts. Its access token (if any) is unchanged; revoke the token separately to cut off API access.', 'success');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=tokens'));
    }
}
// Show-once flash from the generate redirect above.
if (isset($_SESSION['zenx_sm_new_token']) && is_array($_SESSION['zenx_sm_new_token'])) {
    $newToken = $str($_SESSION['zenx_sm_new_token']['token'] ?? null);
    $newTokenName = $str($_SESSION['zenx_sm_new_token']['name'] ?? null);
    unset($_SESSION['zenx_sm_new_token']);
    if ($newToken === '') $newToken = null;
}
$enabled = (string)$manager->config('ENABLED', '0') === '1';
$pushPhones = [];
{
    global $db;
    $subs = $db->Execute("SELECT subscription_id, endpoint, device_name, token_name,"
        . " date_added, last_seen FROM " . DB_PREFIX
        . "zenx_store_manager_push_subscriptions ORDER BY subscription_id");
    while (!$subs->EOF) {
        $host = parse_url((string)$subs->fields['endpoint'], PHP_URL_HOST);
        $pushPhones[] = [
            'id' => (int)$subs->fields['subscription_id'],
            'host' => is_string($host) && $host !== '' ? $host : 'push service',
            'device' => (string)$subs->fields['device_name'],
            'token_name' => (string)$subs->fields['token_name'],
            'date_added' => (string)$subs->fields['date_added'],
            'last_seen' => $subs->fields['last_seen'] === null ? '' : (string)$subs->fields['last_seen'],
        ];
        $subs->MoveNext();
    }
}
$tokens = $manager->listTokens();
$hasToken = $tokens !== [];
$lastSync = (string)$manager->config('LAST_SYNC', '');
$tokenField = '<input type="hidden" name="securityToken" value="' . $e($_SESSION['securityToken'] ?? '') . '">';
// v3.4.12 layout only: tabs, each section its own page (Jimmie style).
$zenxSmTab = $str($_GET['tab'] ?? null);
if ($zenxSmTab === '') $zenxSmTab = 'overview';
if (!in_array($zenxSmTab, ['overview', 'tokens', 'security'], true)) $zenxSmTab = 'overview';
if ($newToken !== null) $zenxSmTab = 'tokens';
?>
<!doctype html><html><head><meta charset="utf-8"><title>zenX Store Manager</title>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
/* v3.4.12 layout only: tabs, cards, badges, sticky bars (Jimmie style) */
.zenx-sm{padding:18px 22px 90px}
.zenx-sm .zsm-sub{font-size:15px;max-width:980px}
.zenx-sm .zsm-tabs{display:flex;flex-wrap:wrap;gap:8px;margin:14px 0;position:sticky;top:0;z-index:30;padding:10px 0;background:#f4f6f9}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-tabs{background:#161b22}
.zenx-sm .zsm-tabs a{padding:11px 26px;font-size:16px;font-weight:700;border-radius:999px;border:2px solid #2b6cb0;color:#2b6cb0;background:#fff;text-decoration:none}
.zenx-sm .zsm-tabs a:hover{background:#e8f1fa;color:#1d4e79;text-decoration:none}
.zenx-sm .zsm-tabs a.active{background:#2b6cb0;color:#fff}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-tabs a{background:#1e242e;color:#8fc1f0;border-color:#8fc1f0}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-tabs a:hover{background:#27313f;color:#bcd9f7}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-tabs a.active{background:#2b6cb0;color:#fff;border-color:#2b6cb0}
.zenx-sm .zsm-chips{display:flex;flex-wrap:wrap;gap:8px;margin:10px 0}
.zenx-sm .zsm-chip{display:inline-block;padding:5px 14px;border-radius:999px;background:#e8eef5;color:#1b3a5c;font-size:13px;font-weight:700}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-chip{background:#31435a;color:#d6e7f8}
.zenx-sm .zsm-card{background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:16px 18px;margin:14px 0;color:#1c2733;box-shadow:0 1px 4px rgba(0,0,0,.06)}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-card{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zenx-sm .zsm-card h2,.zenx-sm .zsm-card h3{margin-top:0}
.zenx-sm .badge{display:inline-block;padding:3px 10px;border-radius:999px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;white-space:nowrap}
body.zenx-admin-skin.zenx-dark .zenx-sm .badge{background:#31435a;color:#d6e7f8}
.zenx-sm .badge.zsm-good{background:#dff2e2;color:#14532d}
.zenx-sm .badge.zsm-bad{background:#fbe0e0;color:#7f1d1d}
.zenx-sm .badge.zsm-warn{background:#fdf0d3;color:#713f12}
body.zenx-admin-skin.zenx-dark .zenx-sm .badge.zsm-good{background:#1d4028;color:#b7e4c7}
body.zenx-admin-skin.zenx-dark .zenx-sm .badge.zsm-bad{background:#4a2222;color:#f3c2c2}
body.zenx-admin-skin.zenx-dark .zenx-sm .badge.zsm-warn{background:#4a3a17;color:#f5dfae}
.zenx-sm .zsm-row{display:grid;grid-template-columns:minmax(220px,1fr) minmax(260px,1.4fr);gap:18px;align-items:start;padding:12px 0;border-bottom:1px solid #e3eaf2}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-row{border-bottom-color:#39434f}
.zenx-sm .zsm-row:last-child{border-bottom:0}
.zenx-sm .zsm-label{font-weight:700;font-size:15px}
.zenx-sm .zsm-help{font-size:13px;color:#5b6b7c;margin-top:4px}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-help{color:#a8b6c6}
.zenx-sm .zsm-toolbar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:10px 0}
.zenx-sm .zsm-toolbar input[type=search]{flex:1;min-width:220px;padding:9px 12px;font-size:15px;border-radius:8px;border:1px solid #b9c6d4}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-toolbar input[type=search]{background:#161b22;color:#e2e8f0;border-color:#39434f}
.zenx-sm table{width:100%;border-collapse:collapse}
.zenx-sm th,.zenx-sm td{padding:9px 10px;border-bottom:1px solid #e3eaf2;text-align:left;vertical-align:middle}
body.zenx-admin-skin.zenx-dark .zenx-sm th,body.zenx-admin-skin.zenx-dark .zenx-sm td{border-bottom-color:#39434f}
.zenx-sm .zsm-section{border:1px solid #dbe3ec;border-radius:12px;margin:12px 0;background:#fff;color:#1c2733}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-section{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zenx-sm .zsm-section>summary{cursor:pointer;font-size:17px;font-weight:700;padding:15px 18px;list-style:none}
.zenx-sm .zsm-section>summary::-webkit-details-marker{display:none}
.zenx-sm .zsm-section>summary:before{content:"▸ "}
.zenx-sm .zsm-section[open]>summary:before{content:"▾ "}
.zenx-sm .zsm-section .zsm-section-body{padding:0 18px 16px}
.zenx-sm .zsm-savebar{position:sticky;bottom:0;z-index:30;display:flex;flex-wrap:wrap;gap:10px;align-items:center;padding:12px 16px;margin-top:14px;background:#fff;border:1px solid #dbe3ec;border-radius:12px;box-shadow:0 -2px 10px rgba(0,0,0,.08)}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-savebar{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zenx-sm .zsm-unsaved{display:none;font-weight:700;color:#b45309}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-unsaved{color:#f5dfae}
.zenx-sm.zsm-dirty .zsm-unsaved{display:inline}
.zenx-sm .zsm-newtoken code{word-break:break-all}
@media(max-width:760px){.zenx-sm{padding:14px 12px 90px}.zenx-sm .zsm-row{grid-template-columns:1fr;gap:6px}.zenx-sm .zsm-tabs a{padding:9px 17px;font-size:15px}.zenx-sm table{display:block;overflow-x:auto}}
</style>
</head><body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zenx-sm" id="zenxStoreManagerAdmin">
<h1>zenX Store Manager</h1>
<p class="zsm-sub">Desktop API for the <strong>zenX Store Manager</strong> Windows app — the whole store from your
desktop: products, categories, manufacturers, options/attributes, media and image uploads,
coupons, specials, featured products, orders (including status updates), customers,
shipping/payment/order-total modules, store configuration, zones, sales reports,
email templates, database backup/restore, diagnostics, logs, admin users &amp;
permissions — with bulk edit and CSV import/export.</p>

<nav class="zsm-tabs">
<a href="<?php echo zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=overview'); ?>"<?php echo $zenxSmTab === 'overview' ? ' class="active"' : ''; ?>>Overview</a>
<a href="<?php echo zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=tokens'); ?>"<?php echo $zenxSmTab === 'tokens' ? ' class="active"' : ''; ?>>Access Tokens</a>
<a href="<?php echo zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=security'); ?>"<?php echo $zenxSmTab === 'security' ? ' class="active"' : ''; ?>>Security &amp; Help</a>
</nav>

<div class="zsm-chips">
<span class="zsm-chip">API: <?php echo $enabled && $hasToken ? 'Enabled — apps can connect' : 'Disabled'; ?></span>
<span class="zsm-chip"><?php echo count($tokens); ?> access token<?php echo count($tokens) === 1 ? '' : 's'; ?></span>
<?php if ($lastSync !== '') { ?><span class="zsm-chip">Last sync: <?php echo $e($lastSync); ?></span><?php } ?>
</div>

<?php if ($newToken !== null) { ?>
<div class="alert alert-warning zsm-newtoken"><strong>Copy the “<?php echo $e($newTokenName); ?>” access token now — it is shown only once.</strong><br>
<code style="font-size:16px"><?php echo $e($newToken); ?></code><br>
Paste it into the Windows app with your store URL (<?php echo $e(defined('HTTPS_SERVER') ? HTTPS_SERVER : ''); ?>).
Your other tokens keep working — generating this one did not change them.
<div style="margin-top:12px"><strong>Phone?</strong> Open zenX Store Manager Mobile → Stores → <em>Scan QR code</em> and point it here — store URL and token fill in for you.<br>
<span id="zenxSmQr" style="display:inline-block;background:#fff;padding:8px;margin-top:8px"></span></div>
<script><?php readfile(__DIR__ . '/qrcode.js'); ?></script>
<script>
(function () {
  var payload = 'zenxsm://connect?url=' + encodeURIComponent(<?php echo json_encode(defined('HTTPS_SERVER') ? HTTPS_SERVER : ''); ?>)
    + '&token=' + encodeURIComponent(<?php echo json_encode($newToken); ?>);
  var qr = qrcode(0, 'M'); qr.addData(payload); qr.make();
  document.getElementById('zenxSmQr').innerHTML = qr.createSvgTag(5, 8);
})();
</script></div>
<?php } ?>

<?php if ($zenxSmTab === 'overview') { ?>
<div class="zsm-card">
<h2>API status</h2>
<div class="zsm-row">
<div><div class="zsm-label">Status</div>
<div class="zsm-help">Apps can connect only while the API is enabled and at least one access token exists.</div></div>
<div><span class="badge <?php echo $enabled && $hasToken ? 'zsm-good' : 'zsm-bad'; ?>"><?php echo $enabled && $hasToken ? 'Enabled — apps can connect' : 'Disabled'; ?></span></div>
</div>
<div class="zsm-row">
<div><div class="zsm-label">Access tokens</div>
<div class="zsm-help">One token per device or person. Manage them on the Access Tokens tab.</div></div>
<div><span class="badge"><?php echo count($tokens); ?> token<?php echo count($tokens) === 1 ? '' : 's'; ?></span>
<a class="btn btn-default btn-sm" href="<?php echo zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=tokens'); ?>">Manage tokens</a></div>
</div>
<div class="zsm-row">
<div><div class="zsm-label">Last sync</div>
<div class="zsm-help">Last time the desktop app pushed or pulled.</div></div>
<div><?php echo $lastSync !== '' ? $e($lastSync) : '<span class="badge zsm-warn">Never</span>'; ?></div>
</div>
<div class="zsm-row">
<div><div class="zsm-label"><?php echo $enabled ? 'Disable API' : 'Enable API'; ?></div>
<div class="zsm-help"><?php echo $enabled
    ? 'Stops every app from connecting right away and stops push order alerts. Tokens and phone subscriptions are kept, so re-enabling reconnects the same devices.'
    : ($hasToken
        ? 'Lets apps connect again with their existing tokens.'
        : 'Generate an access token first — the API cannot be enabled without one.'); ?></div></div>
<div>
<?php if ($enabled) { ?>
<form method="post" style="display:inline"><?php echo $tokenField; ?>
<button class="btn btn-default" name="zenx_sm_action" value="disable">Disable API</button></form>
<?php } elseif ($hasToken) { ?>
<form method="post" style="display:inline"><?php echo $tokenField; ?>
<button class="btn btn-default" name="zenx_sm_action" value="enable">Enable API</button></form>
<?php } else { ?>
<a class="btn btn-primary" href="<?php echo zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=tokens'); ?>">Generate a token</a>
<?php } ?>
</div>
</div>
</div>

<details class="zsm-section" open>
<summary>Connecting an app</summary>
<div class="zsm-section-body">
<p>On the <strong>Access Tokens</strong> tab, name a token (one per device/person, e.g. “Manager phone”)
and choose <strong>Generate token</strong>. Paste or scan the token plus your store URL
(<?php echo $e(defined('HTTPS_SERVER') ? HTTPS_SERVER : ''); ?>) into the app, then Connect &amp; pull.
Each token is shown once (with a mobile QR code) and can be renamed or revoked on its own —
adding a token never disconnects the others.</p>
</div>
</details>
<?php } ?>

<?php if ($zenxSmTab === 'tokens') { ?>
<div class="zsm-card">
<h2>Access tokens</h2>
<p>One token per device or person (for example “Office desktop”, “Manager phone”).
Each token can be revoked on its own without disconnecting the others.
Tokens are shown only once, when generated — only a SHA-256 hash is stored.</p>

<div class="zsm-toolbar">
<input type="search" id="zenxSmTokenSearch" placeholder="Search tokens by name…" aria-label="Search tokens by name">
<button type="button" class="btn btn-default btn-sm" data-zsm-expand>Expand all</button>
<button type="button" class="btn btn-default btn-sm" data-zsm-collapse>Collapse all</button>
</div>

<?php if ($tokens === []) { ?>
<p><em>No tokens yet. Generate one below.</em></p>
<?php } else { ?>
<table class="table table-striped" id="zenxSmTokenTable">
<thead><tr><th>Name</th><th>Created</th><th>Last used</th><th colspan="2">Actions</th></tr></thead>
<tbody>
<?php foreach ($tokens as $t) { ?>
<tr data-zsm-token-name="<?php echo $e(strtolower((string)$t['name'])); ?>">
<td><strong><?php echo $e($t['name']); ?></strong></td>
<td><?php echo $e($t['date_added']); ?></td>
<td><?php echo $t['last_used'] !== '' ? $e($t['last_used']) : '—'; ?></td>
<td>
<form method="post" style="display:inline-flex;gap:4px"><?php echo $tokenField; ?>
<input type="hidden" name="zenx_sm_token_id" value="<?php echo (int)$t['id']; ?>">
<input type="text" name="zenx_sm_token_name" value="<?php echo $e($t['name']); ?>" maxlength="80" size="18" aria-label="Token name">
<button class="btn btn-default btn-sm" name="zenx_sm_action" value="rename">Rename</button></form>
</td>
<td>
<form method="post" style="display:inline" onsubmit="return confirm('Revoke the “<?php echo $e(addslashes($t['name'])); ?>” token? That device stops connecting and its push order alerts stop too.');"><?php echo $tokenField; ?>
<input type="hidden" name="zenx_sm_token_id" value="<?php echo (int)$t['id']; ?>">
<button class="btn btn-danger btn-sm" name="zenx_sm_action" value="revoke">Revoke</button></form>
</td>
</tr>
<?php } ?>
</tbody></table>
<p id="zenxSmTokenNoMatch" style="display:none"><em>No tokens match that search.</em></p>
<?php } ?>
</div>

<div class="zsm-card">
<h2>Phones receiving order alerts</h2>
<p>Phones subscribed to Web Push new-order alerts (customer name and order total).
Revoking a token above also removes that token's phone subscriptions, and disabling
the API stops all alerts. Use <strong>Remove</strong> here to stop one phone's alerts
without touching its access token.</p>
<?php if ($pushPhones === []) { ?>
<p><em>No phones are subscribed to order alerts.</em></p>
<?php } else { ?>
<table class="table table-striped">
<thead><tr><th>Device</th><th>Token</th><th>Push service</th><th>Subscribed</th><th>Last seen</th><th>Action</th></tr></thead>
<tbody>
<?php foreach ($pushPhones as $ph) { ?>
<tr>
<td><strong><?php echo $e($ph['device'] !== '' ? $ph['device'] : 'Phone'); ?></strong></td>
<td><?php echo $e($ph['token_name'] !== '' ? $ph['token_name'] : '—'); ?></td>
<td><?php echo $e($ph['host']); ?></td>
<td><?php echo $e($ph['date_added']); ?></td>
<td><?php echo $ph['last_seen'] !== '' ? $e($ph['last_seen']) : '—'; ?></td>
<td>
<form method="post" style="display:inline" onsubmit="return confirm('Stop order alerts to this phone? Its access token is not changed.');"><?php echo $tokenField; ?>
<input type="hidden" name="zenx_sm_subscription_id" value="<?php echo (int)$ph['id']; ?>">
<button class="btn btn-danger btn-sm" name="zenx_sm_action" value="push_remove">Remove</button></form>
</td>
</tr>
<?php } ?>
</tbody></table>
<?php } ?>
</div>

<details class="zsm-section" open>
<summary>Generate a new token</summary>
<div class="zsm-section-body">
<form method="post"><?php echo $tokenField; ?>
<div class="zsm-row">
<div><label class="zsm-label" for="zenxSmNewTokenName">New token name</label>
<div class="zsm-help">Name it for the device or person who will use it, so you know which one to revoke if a device is lost. The token itself is shown only once, right after you generate it.</div></div>
<div><input type="text" id="zenxSmNewTokenName" name="zenx_sm_token_name" maxlength="80" size="22"
placeholder="e.g. Manager phone"></div>
</div>
<div class="zsm-savebar">
<button class="btn btn-primary" name="zenx_sm_action" value="generate">Generate token</button>
<span class="zsm-unsaved">Unsaved changes — generate the token or your typed name will be lost.</span>
</div>
</form>
</div>
</details>

<details class="zsm-section">
<summary>About tokens</summary>
<div class="zsm-section-body">
<p>Treat every token like an admin password — it grants whole-store, admin-level API access,
including guarded custom SQL, raw table writes and database backup download (which returns the
full database to whoever holds the token). Give each device or person its own named token and
revoke it immediately if a device is lost; revoking also stops that device's push order alerts
and never disconnects the others. Only a SHA-256 hash of each token is stored, so a lost token
cannot be shown again — generate a new one instead.</p>
</div>
</details>
<?php } ?>

<?php if ($zenxSmTab === 'security') { ?>
<div class="zsm-toolbar">
<button type="button" class="btn btn-default btn-sm" data-zsm-expand>Expand all</button>
<button type="button" class="btn btn-default btn-sm" data-zsm-collapse>Collapse all</button>
</div>

<details class="zsm-section" open>
<summary>Security</summary>
<div class="zsm-section-body">
<p>Security: tokens are stored only as SHA-256 hashes and the API requires HTTPS from the app.
Sensitive configuration values (passwords, API keys, tokens — including this plugin's own
settings) are masked and refused in the configuration dataset, so the app's normal screens
never show or edit payment credentials, and customer/admin password hashes are not returned
by the normal datasets. Be clear about the limit of that protection, though: <strong>a token
is admin-level access</strong>. Whoever holds one can use the guarded custom SQL and raw-table
tools and can download a full database backup, so credentials in the database are reachable
by a token holder who goes looking. Give tokens only to people and devices you would trust
with an admin login, one named token each, and revoke immediately when a device is lost or a
person leaves — revoking also stops that device's push order alerts. Image uploads are
limited to jpg/jpeg/png/gif/webp up to 8 MB into the flat <code>images/</code> folder, and
every write is audit-logged with the token name used
(<code><?php echo $e(DB_PREFIX); ?>zenx_store_manager_log</code>). Back up your database before bulk pushes.</p>
<p>Order alerts: phones listed on the Access Tokens tab receive the customer name and order
total for each new order through their push service (Google, Mozilla, Apple or Microsoft).
Disabling the API stops the alerts; removing a phone there stops just that phone.</p>
</div>
</details>

<details class="zsm-section" open>
<summary>Connecting an app</summary>
<div class="zsm-section-body">
<div class="zsm-row">
<div><div class="zsm-label">Store URL</div>
<div class="zsm-help">Enter this in the app along with the token.</div></div>
<div><code><?php echo $e(defined('HTTPS_SERVER') ? HTTPS_SERVER : ''); ?></code></div>
</div>
<div class="zsm-row">
<div><div class="zsm-label">Desktop app</div>
<div class="zsm-help">Generate a token on the Access Tokens tab, paste it into the Windows app with the store URL, then Connect &amp; pull.</div></div>
<div><a class="btn btn-default btn-sm" href="<?php echo zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=tokens'); ?>">Access Tokens</a></div>
</div>
<div class="zsm-row">
<div><div class="zsm-label">Phone app</div>
<div class="zsm-help">Open zenX Store Manager Mobile → Stores → <em>Scan QR code</em> and point it at the QR code shown when a token is generated — store URL and token fill in for you.</div></div>
<div><span class="badge">QR code on generate</span></div>
</div>
</div>
</details>

<details class="zsm-section">
<summary>If a device is lost</summary>
<div class="zsm-section-body">
<p>Revoke that device's token on the Access Tokens tab right away. That device stops
connecting <em>and</em> its push order alerts stop — every other token keeps working. You can
also check the “Phones receiving order alerts” list on that tab and remove any phone you do
not recognise. Then generate a fresh token for the replacement device.</p>
</div>
</details>
<?php } ?>

</div>
<script>
(function () {
  var root = document.getElementById('zenxStoreManagerAdmin');
  if (!root) return;
  // Search: filter token rows by name.
  var search = document.getElementById('zenxSmTokenSearch');
  if (search) {
    search.addEventListener('input', function () {
      var q = search.value.trim().toLowerCase(), shown = 0;
      root.querySelectorAll('[data-zsm-token-name]').forEach(function (row) {
        var hit = q === '' || row.getAttribute('data-zsm-token-name').indexOf(q) !== -1;
        row.style.display = hit ? '' : 'none';
        if (hit) shown++;
      });
      var none = document.getElementById('zenxSmTokenNoMatch');
      if (none) none.style.display = shown === 0 ? '' : 'none';
    });
  }
  // Expand / collapse all sections on this tab.
  root.querySelectorAll('[data-zsm-expand]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      root.querySelectorAll('details.zsm-section').forEach(function (d) { d.open = true; });
    });
  });
  root.querySelectorAll('[data-zsm-collapse]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      root.querySelectorAll('details.zsm-section').forEach(function (d) { d.open = false; });
    });
  });
  // Unsaved warning: typed token names that have not been submitted.
  var dirty = false, submitting = false;
  root.querySelectorAll('input[name="zenx_sm_token_name"]').forEach(function (input) {
    input.addEventListener('input', function () {
      dirty = true;
      root.classList.add('zsm-dirty');
    });
  });
  root.querySelectorAll('form').forEach(function (form) {
    form.addEventListener('submit', function () { submitting = true; });
  });
  window.addEventListener('beforeunload', function (event) {
    if (dirty && !submitting) { event.preventDefault(); event.returnValue = ''; }
  });
})();
</script>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body></html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
