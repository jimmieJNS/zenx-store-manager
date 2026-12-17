<?php
/** zenX Store Manager admin: enable API + generate desktop access token. */
require 'includes/application_top.php';
require_once dirname(__DIR__) . '/catalog/includes/classes/JnsStoreManager.php';
$manager = new JnsStoreManager();
$manager->ensureSchema();
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$newToken = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)($_POST['securityToken'] ?? ''))) {
        $messageStack->add_session('Security token mismatch.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER));
    }
    $action = (string)($_POST['zenx_sm_action'] ?? '');
    if ($action === 'enable') $manager->saveConfig('ENABLED', '1');
    if ($action === 'disable') $manager->saveConfig('ENABLED', '0');
    if ($action === 'generate') {
        $newToken = bin2hex(random_bytes(24));
        $manager->saveConfig('TOKEN_HASH', hash('sha256', $newToken));
        $manager->saveConfig('ENABLED', '1');
        $manager->log('token_generated', 'Admin ' . (int)($_SESSION['admin_id'] ?? 0));
    }
    if ($action === 'revoke') {
        $manager->saveConfig('TOKEN_HASH', '');
        $manager->saveConfig('ENABLED', '0');
        $manager->log('token_revoked', 'Admin ' . (int)($_SESSION['admin_id'] ?? 0));
    }
}
$enabled = (string)$manager->config('ENABLED', '0') === '1';
$hasToken = (string)$manager->config('TOKEN_HASH', '') !== '';
$lastSync = (string)$manager->config('LAST_SYNC', '');
$tokenField = '<input type="hidden" name="securityToken" value="' . $e($_SESSION['securityToken'] ?? '') . '">';
?>
<!doctype html><html><head><meta charset="utf-8"><title>zenX Store Manager</title>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?></head><body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid"><h1>zenX Store Manager</h1>
<p>Desktop API for the <strong>zenX Store Manager</strong> Windows app — the whole store from your
desktop: products, categories, manufacturers, options/attributes, media and image uploads,
coupons, specials, featured products, orders (including status updates), customers,
shipping/payment/order-total modules, store configuration, zones, sales reports,
email templates, database backup/restore, diagnostics, logs, admin users &amp;
permissions — with bulk edit and CSV import/export.</p>
<p>Status: <strong><?php echo $enabled && $hasToken ? 'Enabled — desktop app can connect' : 'Disabled'; ?></strong>
<?php if ($lastSync !== '') echo ' · Last sync: ' . $e($lastSync); ?></p>
<?php if ($newToken !== null) { ?>
<div class="alert alert-warning"><strong>Copy this access token now — it is shown only once.</strong><br>
<code style="font-size:16px"><?php echo $e($newToken); ?></code><br>
Paste it into the Windows app with your store URL (<?php echo $e(defined('HTTPS_SERVER') ? HTTPS_SERVER : ''); ?>).
Generating a new token immediately invalidates the old one.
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
<form method="post" style="display:inline"><?php echo $tokenField; ?>
<button class="btn btn-primary" name="zenx_sm_action" value="generate">Generate new access token</button></form>
<?php if ($enabled) { ?>
<form method="post" style="display:inline"><?php echo $tokenField; ?>
<button class="btn btn-default" name="zenx_sm_action" value="disable">Disable API</button></form>
<?php } elseif ($hasToken) { ?>
<form method="post" style="display:inline"><?php echo $tokenField; ?>
<button class="btn btn-default" name="zenx_sm_action" value="enable">Enable API</button></form>
<?php } ?>
<form method="post" style="display:inline" onsubmit="return confirm('Revoke the token? The desktop app will stop connecting.');"><?php echo $tokenField; ?>
<button class="btn btn-danger" name="zenx_sm_action" value="revoke">Revoke token</button></form>
<p style="margin-top:16px">Security: the token is stored only as a SHA-256 hash, the API requires HTTPS from the app,
customer passwords are never exposed, sensitive configuration values (passwords, API keys,
tokens — including this plugin's own settings) are masked and can never be read or changed
through the API, image uploads are limited to jpg/jpeg/png/gif/webp up to 8 MB into the
flat <code>images/</code> folder, and every write is audit-logged
(<code><?php echo $e(DB_PREFIX); ?>zenx_store_manager_log</code>). Back up your database before bulk pushes.</p>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body></html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
