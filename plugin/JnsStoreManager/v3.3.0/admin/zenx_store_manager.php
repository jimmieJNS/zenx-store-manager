<?php
/** zenX Store Manager admin: enable API + manage named access tokens. */
require 'includes/application_top.php';
require_once dirname(__DIR__) . '/catalog/includes/classes/JnsStoreManager.php';
$manager = new JnsStoreManager();
$manager->ensureSchema();
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$newToken = null;
$newTokenName = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)($_POST['securityToken'] ?? ''))) {
        $messageStack->add_session('Security token mismatch.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER));
    }
    $action = (string)($_POST['zenx_sm_action'] ?? '');
    $adminId = (int)($_SESSION['admin_id'] ?? 0);
    if ($action === 'enable') $manager->saveConfig('ENABLED', '1');
    if ($action === 'disable') $manager->saveConfig('ENABLED', '0');
    if ($action === 'generate') {
        $newTokenName = trim((string)($_POST['zenx_sm_token_name'] ?? ''));
        if ($newTokenName === '') $newTokenName = 'Unnamed token';
        $newToken = $manager->createToken($newTokenName, $adminId);
        $manager->log('token_generated', 'Admin ' . $adminId . ' created token "' . $newTokenName . '"');
    }
    if ($action === 'rename') {
        $name = trim((string)($_POST['zenx_sm_token_name'] ?? ''));
        if ($manager->renameToken((int)($_POST['zenx_sm_token_id'] ?? 0), $name)) {
            $manager->log('token_renamed', 'Admin ' . $adminId . ' renamed a token to "' . $name . '"');
        }
    }
    if ($action === 'revoke') {
        $revoked = $manager->revokeToken((int)($_POST['zenx_sm_token_id'] ?? 0));
        if ($revoked !== null) {
            $manager->log('token_revoked', 'Admin ' . $adminId . ' revoked token "' . $revoked . '"');
            $messageStack->add_session('Token "' . $revoked . '" revoked. Other tokens keep working.', 'success');
        }
    }
}
$enabled = (string)$manager->config('ENABLED', '0') === '1';
$tokens = $manager->listTokens();
$hasToken = $tokens !== [];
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
<p>Status: <strong><?php echo $enabled && $hasToken ? 'Enabled — apps can connect' : 'Disabled'; ?></strong>
<?php if ($lastSync !== '') echo ' · Last sync: ' . $e($lastSync); ?></p>
<?php if ($newToken !== null) { ?>
<div class="alert alert-warning"><strong>Copy the “<?php echo $e($newTokenName); ?>” access token now — it is shown only once.</strong><br>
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

<h2>Access tokens</h2>
<p>One token per device or person (for example “Jimmie desktop”, “Gina phone”).
Each token can be revoked on its own without disconnecting the others.
Tokens are shown only once, when generated — only a SHA-256 hash is stored.</p>
<?php if ($tokens === []) { ?>
<p><em>No tokens yet. Generate one below.</em></p>
<?php } else { ?>
<table class="table table-striped" style="max-width:900px">
<thead><tr><th>Name</th><th>Created</th><th>Last used</th><th colspan="2">Actions</th></tr></thead>
<tbody>
<?php foreach ($tokens as $t) { ?>
<tr>
<td><strong><?php echo $e($t['name']); ?></strong></td>
<td><?php echo $e($t['date_added']); ?></td>
<td><?php echo $t['last_used'] !== '' ? $e($t['last_used']) : '—'; ?></td>
<td>
<form method="post" style="display:inline-flex;gap:4px"><?php echo $tokenField; ?>
<input type="hidden" name="zenx_sm_token_id" value="<?php echo (int)$t['id']; ?>">
<input type="text" name="zenx_sm_token_name" value="<?php echo $e($t['name']); ?>" maxlength="80" size="18">
<button class="btn btn-default btn-sm" name="zenx_sm_action" value="rename">Rename</button></form>
</td>
<td>
<form method="post" style="display:inline" onsubmit="return confirm('Revoke the “<?php echo $e(addslashes($t['name'])); ?>” token? Only that device stops connecting.');"><?php echo $tokenField; ?>
<input type="hidden" name="zenx_sm_token_id" value="<?php echo (int)$t['id']; ?>">
<button class="btn btn-danger btn-sm" name="zenx_sm_action" value="revoke">Revoke</button></form>
</td>
</tr>
<?php } ?>
</tbody></table>
<?php } ?>

<form method="post" style="display:inline-flex;gap:6px;align-items:center;margin-top:8px"><?php echo $tokenField; ?>
<label>New token name <input type="text" name="zenx_sm_token_name" maxlength="80" size="22"
placeholder="e.g. Gina phone"></label>
<button class="btn btn-primary" name="zenx_sm_action" value="generate">Generate token</button></form>
<?php if ($enabled) { ?>
<form method="post" style="display:inline"><?php echo $tokenField; ?>
<button class="btn btn-default" name="zenx_sm_action" value="disable">Disable API</button></form>
<?php } elseif ($hasToken) { ?>
<form method="post" style="display:inline"><?php echo $tokenField; ?>
<button class="btn btn-default" name="zenx_sm_action" value="enable">Enable API</button></form>
<?php } ?>
<p style="margin-top:16px">Security: tokens are stored only as SHA-256 hashes, the API requires HTTPS from the app,
customer passwords are never exposed, sensitive configuration values (passwords, API keys,
tokens — including this plugin's own settings) are masked and can never be read or changed
through the API, image uploads are limited to jpg/jpeg/png/gif/webp up to 8 MB into the
flat <code>images/</code> folder, and every write is audit-logged with the token name used
(<code><?php echo $e(DB_PREFIX); ?>zenx_store_manager_log</code>). Back up your database before bulk pushes.</p>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body></html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
