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
$newTokenExpires = '';
$stepUpEnrollment = null;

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
        $ttlDays = $manager->securitySettings()['token_ttl_days'];
        $_SESSION['zenx_sm_new_token'] = ['token' => $created, 'name' => $newTokenName,
            'expires' => $ttlDays > 0 ? date('Y-m-d H:i:s', time() + $ttlDays * 86400) : ''];
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=tokens'));
    }
    if ($action === 'rotate') {
        $rotated = $manager->rotateToken($int($_POST['zenx_sm_token_id'] ?? null), $adminId);
        if ($rotated !== null) {
            $manager->log('token_rotated', 'Admin ' . $adminId . ' rotated token "'
                . $rotated['name'] . '" (old value invalidated)');
            $messageStack->add_session('Token "' . $rotated['name']
                . '" rotated. The old value no longer works — update that device now.', 'success');
            $_SESSION['zenx_sm_new_token'] = ['token' => $rotated['token'],
                'name' => $rotated['name'], 'expires' => $rotated['expires_at']];
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=tokens'));
    }
    if ($action === 'security_settings') {
        $saved = $manager->saveSecuritySettings([
            'token_ttl_days' => $_POST['zenx_sm_token_ttl_days'] ?? null,
            'auth_max_failures' => $_POST['zenx_sm_auth_max_failures'] ?? null,
            'auth_window_minutes' => $_POST['zenx_sm_auth_window_minutes'] ?? null,
            'auth_lockout_minutes' => $_POST['zenx_sm_auth_lockout_minutes'] ?? null,
            'trust_proxy_ip' => !empty($_POST['zenx_sm_trust_proxy_ip']),
        ]);
        $manager->log('security_settings', 'Admin ' . $adminId . ' saved security settings: '
            . json_encode($saved));
        $messageStack->add_session('Security settings saved.', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=security'));
    }
    if ($action === 'image_settings') {
        $typesIn = [];
        foreach (['products', 'categories', 'manufacturers', 'attributes'] as $imgType) {
            $typesIn[$imgType] = [
                'max_width' => $_POST['zenx_sm_image_' . $imgType . '_max_width'] ?? null,
                'max_height' => $_POST['zenx_sm_image_' . $imgType . '_max_height'] ?? null,
                'quality' => $_POST['zenx_sm_image_' . $imgType . '_quality'] ?? null,
            ];
        }
        $saved = $manager->saveImageSettings(['types' => $typesIn,
            'webp_convert_to_jpg' => !empty($_POST['zenx_sm_webp_convert_to_jpg'])]);
        $manager->log('image_settings', 'Admin ' . $adminId . ' saved per-type image upload settings: '
            . json_encode($saved['types'])
            . ', webp_convert_to_jpg=' . (!empty($saved['webp_convert_to_jpg']) ? '1' : '0'));
        $fmt = static fn($s) => ($s['max_width'] > 0 ? $s['max_width'] : '∞') . ' x '
            . ($s['max_height'] > 0 ? $s['max_height'] : '∞') . ' q' . $s['quality'];
        $messageStack->add_session('Image upload settings saved. New uploads now resize to at most: '
            . 'products ' . $fmt($saved['types']['products'])
            . ', categories ' . $fmt($saved['types']['categories'])
            . ', manufacturers ' . $fmt($saved['types']['manufacturers'])
            . ', attributes ' . $fmt($saved['types']['attributes'])
            . ' (px). WebP uploads are '
            . (!empty($saved['webp_convert_to_jpg'])
                ? 'converted to JPG.' : 'kept as WebP/AVIF.')
            . ' Existing images are not changed.', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=overview'));
    }
    if ($action === 'image_diag_upload') {
        $diagType = $str($_POST['zenx_sm_diag_type'] ?? null);
        $diagId = $int($_POST['zenx_sm_diag_id'] ?? null);
        $back = 'tab=images&section=' . urlencode($str($_POST['zenx_sm_diag_section'] ?? null) ?: 'products')
            . '&filter=' . urlencode($str($_POST['zenx_sm_diag_filter'] ?? null) ?: 'all')
            . '&q=' . urlencode($str($_POST['zenx_sm_diag_q'] ?? null));
        $file = $_FILES['zenx_sm_diag_file'] ?? null;
        if (!in_array($diagType, ['product', 'category', 'manufacturer'], true) || $diagId <= 0
            || !is_array($file) || (int)($file['error'] ?? 4) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
            $messageStack->add_session('Choose a picture file to upload first.', 'error');
            zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, $back));
        }
        $bytes = file_get_contents((string)$file['tmp_name']);
        $body = ['filename' => (string)($file['name'] ?? 'image.jpg'),
            'content_base64' => base64_encode($bytes === false ? '' : $bytes),
            'image_type' => $diagType . 's'];
        if ($diagType === 'product') $body['product_id'] = $diagId;
        if ($diagType === 'category') { $body['category_id'] = $diagId; $body['subdir'] = 'categories'; }
        if ($diagType === 'manufacturer') { $body['manufacturer_id'] = $diagId; $body['subdir'] = 'manufacturers'; }
        $res = $manager->uploadMedia($body);
        if (!empty($res['ok'])) {
            $manager->log('image_diag_upload', 'Admin ' . $adminId . ' uploaded ' . $res['path'] . ' for ' . $diagType . ' ' . $diagId);
            $messageStack->add_session('Picture uploaded: ' . $res['path'], 'success');
            zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, $back . '&rescan=1'));
        }
        $messageStack->add_session('Upload failed: ' . (string)($res['error'] ?? 'unknown error'), 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, $back));
    }
    if ($action === 'image_diag_export') {
        $section = $str($_POST['zenx_sm_diag_section'] ?? null);
        if (!in_array($section, ['products', 'categories', 'manufacturers', 'unused'], true)) $section = 'products';
        $filter = $str($_POST['zenx_sm_diag_filter'] ?? null);
        if (!in_array($filter, ['all', 'ok', 'no_image', 'missing', 'external', 'unused'], true)) $filter = 'all';
        $q = $str($_POST['zenx_sm_diag_q'] ?? null);
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="image-diagnostics-' . $section . '-' . $filter . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['type', 'id', 'model', 'name', 'status', 'image', 'flag', 'exists', 'size_bytes', 'additional_count']);
        $offset = 0;
        do {
            $page = $manager->imageDiagnostics(['section' => $section, 'filter' => $filter,
                'q' => $q, 'limit' => 500, 'offset' => $offset]);
            foreach ($page['items'] as $r) {
                fputcsv($out, [$r['type'] ?? '', $r['id'] ?? '', $r['model'] ?? '', $r['name'] ?? '',
                    $r['status'] ?? '', $r['image'] ?? '', $r['flag'] ?? '',
                    !empty($r['exists']) ? 1 : 0, $r['size'] ?? 0, $r['additional_count'] ?? 0]);
            }
            $offset += 500;
        } while ($offset < (int)$page['total']);
        fclose($out);
        exit;
    }
    if ($action === 'stepup_begin') {
        $stepUpEnrollment = $manager->beginStepUpEnrollment();
        $manager->log('stepup_enrollment_started', 'Admin ' . $adminId
            . ' started Melio step-up enrollment');
        $_SESSION['zenx_sm_stepup_enrollment'] = $stepUpEnrollment;
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=security'));
    }
    if ($action === 'stepup_confirm') {
        $confirm = $manager->confirmStepUpEnrollment($str($_POST['zenx_sm_stepup_code'] ?? null));
        if ($confirm['ok']) {
            unset($_SESSION['zenx_sm_stepup_enrollment']);
            $manager->log('stepup_enrolled', 'Admin ' . $adminId
                . ' enrolled the Melio approve step-up authenticator');
            $messageStack->add_session('Step-up authenticator enrolled. Approving a Melio'
                . ' payment in Store Manager now requires its 6-digit code.', 'success');
        } else {
            $messageStack->add_session($confirm['error'], 'error');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=security'));
    }
    if ($action === 'stepup_reset') {
        $manager->resetStepUp();
        unset($_SESSION['zenx_sm_stepup_enrollment']);
        $manager->log('stepup_reset', 'Admin ' . $adminId
            . ' reset the Melio approve step-up authenticator');
        $messageStack->add_session('Step-up authenticator removed. Melio approve in Store'
            . ' Manager is refused until a new one is enrolled.', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=security'));
    }
    if ($action === 'clear_lockouts') {
        $cleared = $manager->clearAuthLockouts();
        $manager->log('auth_lockouts_cleared', 'Admin ' . $adminId . ' cleared '
            . $cleared . ' failed-attempt record(s)');
        $messageStack->add_session('Lockouts cleared (' . $cleared
            . ' failed-attempt record(s) removed).', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=security'));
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
    $newTokenExpires = $str($_SESSION['zenx_sm_new_token']['expires'] ?? null);
    unset($_SESSION['zenx_sm_new_token']);
    if ($newToken === '') $newToken = null;
}
if (isset($_SESSION['zenx_sm_stepup_enrollment']) && is_array($_SESSION['zenx_sm_stepup_enrollment'])) {
    $stepUpEnrollment = $_SESSION['zenx_sm_stepup_enrollment'];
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
$security = $manager->securitySettings();
$imageSettings = $manager->imageSettings();
$stepUpEnrolled = $manager->stepUpEnrolled();
$expiringTokens = array_filter($tokens, static fn($t) => !empty($t['expiring_soon']) || !empty($t['expired']));
$hasToken = $tokens !== [];
$lastSync = (string)$manager->config('LAST_SYNC', '');
$tokenField = '<input type="hidden" name="securityToken" value="' . $e($_SESSION['securityToken'] ?? '') . '">';
// v3.4.12 layout only: tabs, each section its own page (Jimmie style).
$zenxSmTab = $str($_GET['tab'] ?? null);
if ($zenxSmTab === '') $zenxSmTab = 'overview';
if (!in_array($zenxSmTab, ['overview', 'images', 'tokens', 'security'], true)) $zenxSmTab = 'overview';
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
.zenx-sm .zsm-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;margin:12px 0}
.zenx-sm .zsm-tile{display:block;padding:14px;border-radius:12px;border:1px solid #dbe3ec;background:#fff;color:#1c2733;text-decoration:none}
.zenx-sm .zsm-tile strong{display:block;font-size:26px}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-tile{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zenx-sm .zsm-thumb{width:56px;height:56px;object-fit:contain;background:#fff;border:1px solid #dbe3ec;border-radius:8px}
.zenx-sm .zsm-img-fields{display:flex;flex-wrap:wrap;gap:14px;align-items:end}
.zenx-sm .zsm-img-fields label{display:flex;flex-direction:column;gap:4px;font-size:13px;font-weight:700}
.zenx-sm .zsm-img-fields input[type=number]{width:110px;padding:8px 10px;font-size:16px;border-radius:8px;border:1px solid #b9c6d4}
body.zenx-admin-skin.zenx-dark .zenx-sm .zsm-img-fields input[type=number]{background:#161b22;color:#e2e8f0;border-color:#39434f}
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
<a href="<?php echo zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=images'); ?>"<?php echo $zenxSmTab === 'images' ? ' class="active"' : ''; ?>>Image Diagnostics</a>
<a href="<?php echo zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=tokens'); ?>"<?php echo $zenxSmTab === 'tokens' ? ' class="active"' : ''; ?>>Access Tokens</a>
<a href="<?php echo zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=security'); ?>"<?php echo $zenxSmTab === 'security' ? ' class="active"' : ''; ?>>Security &amp; Help</a>
</nav>

<div class="zsm-chips">
<span class="zsm-chip">API: <?php echo $enabled && $hasToken ? 'Enabled — apps can connect' : 'Disabled'; ?></span>
<span class="zsm-chip"><?php echo count($tokens); ?> access token<?php echo count($tokens) === 1 ? '' : 's'; ?></span>
<?php if ($lastSync !== '') { ?><span class="zsm-chip">Last sync: <?php echo $e($lastSync); ?></span><?php } ?>
<?php $zsmImgChip = static function ($label, $s) {
    return $label . ' ' . ($s['max_width'] > 0 ? (int)$s['max_width'] : '∞')
        . 'x' . ($s['max_height'] > 0 ? (int)$s['max_height'] : '∞')
        . ' q' . (int)$s['quality'];
}; ?>
<span class="zsm-chip">Image uploads: <?php echo $e($zsmImgChip('products', $imageSettings['types']['products'])
    . ' · ' . $zsmImgChip('categories', $imageSettings['types']['categories'])
    . ' · ' . $zsmImgChip('manufacturers', $imageSettings['types']['manufacturers'])
    . ' · ' . $zsmImgChip('attributes', $imageSettings['types']['attributes'])
    . ' · WebP/AVIF ' . (!empty($imageSettings['webp_convert_to_jpg']) ? '→ JPG' : 'kept')); ?></span>
<span class="zsm-chip">Melio step-up: <?php echo $stepUpEnrolled ? 'enrolled' : 'NOT enrolled — Melio approve is refused'; ?></span>
<?php if ($expiringTokens !== []) { ?><span class="zsm-chip">⚠ <?php echo count($expiringTokens); ?> token(s) expired or expiring within 14 days</span><?php } ?>
</div>

<?php if ($newToken !== null) { ?>
<div class="alert alert-warning zsm-newtoken"><strong>Copy the “<?php echo $e($newTokenName); ?>” access token now — it is shown only once.</strong><br>
<code style="font-size:16px"><?php echo $e($newToken); ?></code><br>
Paste it into the Windows app with your store URL (<?php echo $e(defined('HTTPS_SERVER') ? HTTPS_SERVER : ''); ?>).
Your other tokens keep working — generating this one did not change them.
<?php if ($newTokenExpires !== '') { ?>This token expires <strong><?php echo $e($newTokenExpires); ?></strong> — rotate it before then.<?php } ?>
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
<summary>Image uploads (auto-resize by type)</summary>
<div class="zsm-section-body">
<p>New image uploads are resized down to fit the limits for their type below —
aspect kept, never upscaled, existing images are never changed. This applies in
Zen Cart admin (product, category, manufacturer and attribute images, including
additional product images) and to Store Manager app uploads of those types
(the desktop product panel can only shrink further; turning auto-resize off in
the desktop app uploads that picture uncapped). Use the arrows on each number
box to step the size up or down, or type a value. Set a limit to 0 for no limit
on that side (both 0 turns resizing off for that type).
JPEGs re-encode at that type's quality (phone-photo rotation is applied, so
they do not come out sideways); PNGs keep their format and transparency;
WebP and AVIF are kept as WebP/AVIF by default (resized in the same format at that type's
quality when over the limits, stored exactly as uploaded within them,
never overwriting an existing filename) — tick the box below only if you
want WebP/AVIF uploads converted to JPG instead (white background, same limits
and quality); GIFs are left untouched so animations
survive. Images already within the limits are stored exactly as uploaded.
Downloads and media files are never resized. Banner, type and artist images
follow the Products limits.</p>
<form method="post"><?php echo $tokenField; ?>
<?php
$zsmImgTypes = [
    'products' => ['Products', 'Main product picture and additional gallery images. Fresh-install default 1200 x 1200, quality 90.'],
    'categories' => ['Categories', 'Category pictures. Fresh-install default 800 x 800, quality 90.'],
    'manufacturers' => ['Manufacturers', 'Manufacturer logos. Fresh-install default 600 x 600, quality 90.'],
    'attributes' => ['Attributes', 'Attribute / swatch images. Fresh-install default 600 x 600, quality 90.'],
];
foreach ($zsmImgTypes as $imgType => [$imgLabel, $imgHelp]) {
    $s = $imageSettings['types'][$imgType];
    $idBase = 'zenxSmImg' . ucfirst($imgType);
?>
<div class="zsm-row">
<div><div class="zsm-label"><?php echo $e($imgLabel); ?></div>
<div class="zsm-help"><?php echo $e($imgHelp); ?> 0 = no limit on that side.</div></div>
<div class="zsm-img-fields">
<label for="<?php echo $idBase; ?>W">Max width (px)
<input type="number" id="<?php echo $idBase; ?>W" name="zenx_sm_image_<?php echo $imgType; ?>_max_width" min="0" max="10000" step="50" value="<?php echo (int)$s['max_width']; ?>"></label>
<label for="<?php echo $idBase; ?>H">Max height (px)
<input type="number" id="<?php echo $idBase; ?>H" name="zenx_sm_image_<?php echo $imgType; ?>_max_height" min="0" max="10000" step="50" value="<?php echo (int)$s['max_height']; ?>"></label>
<label for="<?php echo $idBase; ?>Q">JPEG quality
<input type="number" id="<?php echo $idBase; ?>Q" name="zenx_sm_image_<?php echo $imgType; ?>_quality" min="1" max="100" step="1" value="<?php echo (int)$s['quality']; ?>"></label>
</div>
</div>
<?php } ?>
<div class="zsm-row">
<div><div class="zsm-label">WebP/AVIF uploads</div>
<div class="zsm-help">Unticked (the default) keeps WebP uploads as .webp and AVIF uploads as .avif.
Tick it to convert every WebP/AVIF upload to JPG instead. This applies to Zen
Cart admin image fields and to Store Manager app uploads that do not send
their own choice. Existing images are never changed either way.</div></div>
<div><label for="zenxSmWebpConvert"><input type="checkbox" id="zenxSmWebpConvert" name="zenx_sm_webp_convert_to_jpg" value="1"<?php echo !empty($imageSettings['webp_convert_to_jpg']) ? ' checked' : ''; ?>> Convert WebP/AVIF uploads to JPG</label></div>
</div>
<div class="zsm-savebar">
<button class="btn btn-primary" name="zenx_sm_action" value="image_settings">Save image upload settings</button>
</div>
</form>
</div>
</details>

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

<?php if ($zenxSmTab === 'images') {
$diagSection = $str($_GET['section'] ?? null);
if (!in_array($diagSection, ['products', 'categories', 'manufacturers', 'unused'], true)) $diagSection = 'products';
$diagFilter = $str($_GET['filter'] ?? null);
if (!in_array($diagFilter, ['all', 'ok', 'no_image', 'missing', 'external', 'unused'], true)) $diagFilter = $diagSection === 'unused' ? 'unused' : 'missing';
$diagQ = trim($str($_GET['q'] ?? null));
$diagPage = max(1, $int($_GET['page'] ?? null));
$diagPer = 50;
$diag = $manager->imageDiagnostics(['section' => $diagSection, 'filter' => $diagFilter,
    'q' => $diagQ, 'limit' => $diagPer, 'offset' => ($diagPage - 1) * $diagPer,
    'rescan' => $str($_GET['rescan'] ?? null) === '1' ? 1 : 0]);
$sum = $diag['summary'];
$mb = static fn($b) => number_format(((int)$b) / 1048576, 1) . ' MB';
$diagLink = static fn($section, $filter) => zen_href_link(FILENAME_ZENX_STORE_MANAGER,
    'tab=images&section=' . $section . '&filter=' . $filter);
?>
<div class="zsm-card">
<h2>Image Diagnostics</h2>
<p>Scanned <?php echo $e($diag['scanned_at']); ?><?php echo !empty($diag['cached']) ? ' (cached)' : ''; ?>.
Missing = picture path set but file not on server. No image = blank picture field.
Unused = file in images/ not referenced (never bulk-deleted here).</p>
<div class="zsm-tiles">
<a class="zsm-tile" href="<?php echo $diagLink('products', 'ok'); ?>"><strong><?php echo number_format((int)$sum['products_ok']); ?></strong>Products with image</a>
<a class="zsm-tile" href="<?php echo $diagLink('products', 'no_image'); ?>"><strong><?php echo number_format((int)$sum['products_no_image']); ?></strong>Products no image</a>
<a class="zsm-tile" href="<?php echo $diagLink('products', 'missing'); ?>"><strong><?php echo number_format((int)$sum['products_missing']); ?></strong>Products missing / broken</a>
<a class="zsm-tile" href="<?php echo $diagLink('unused', 'unused'); ?>"><strong><?php echo number_format((int)$sum['unused_count']); ?></strong>Unused files (<?php echo $mb($sum['unused_bytes']); ?>)</a>
<a class="zsm-tile" href="<?php echo $diagLink('categories', 'missing'); ?>"><strong><?php echo number_format((int)$sum['categories_missing']); ?></strong>Categories missing</a>
<a class="zsm-tile" href="<?php echo $diagLink('manufacturers', 'missing'); ?>"><strong><?php echo number_format((int)$sum['manufacturers_missing']); ?></strong>Manufacturers missing</a>
</div>
<form method="get" class="zsm-toolbar">
<input type="hidden" name="cmd" value="zenx_store_manager">
<input type="hidden" name="tab" value="images">
<label>List <select name="section">
<?php foreach (['products' => 'Products', 'categories' => 'Categories', 'manufacturers' => 'Manufacturers', 'unused' => 'Unused files'] as $v => $label) { ?>
<option value="<?php echo $v; ?>"<?php echo $diagSection === $v ? ' selected' : ''; ?>><?php echo $label; ?></option><?php } ?>
</select></label>
<label>Show <select name="filter">
<?php foreach (['missing' => 'Missing / broken', 'no_image' => 'No image', 'ok' => 'With image (ok)', 'unused' => 'Unused', 'all' => 'All'] as $v => $label) { ?>
<option value="<?php echo $v; ?>"<?php echo $diagFilter === $v ? ' selected' : ''; ?>><?php echo $label; ?></option><?php } ?>
</select></label>
<input type="search" name="q" value="<?php echo $e($diagQ); ?>" placeholder="Search id, model, name or path…" aria-label="Search image diagnostics">
<button class="btn btn-primary" type="submit">Show</button>
<a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=images&section=' . $diagSection . '&filter=' . $diagFilter . '&q=' . urlencode($diagQ) . '&rescan=1'); ?>">Rescan now</a>
</form>
<form method="post" style="display:inline"><?php echo $tokenField; ?>
<input type="hidden" name="zenx_sm_diag_section" value="<?php echo $e($diagSection); ?>">
<input type="hidden" name="zenx_sm_diag_filter" value="<?php echo $e($diagFilter); ?>">
<input type="hidden" name="zenx_sm_diag_q" value="<?php echo $e($diagQ); ?>">
<button class="btn btn-default" name="zenx_sm_action" value="image_diag_export">Export this list (CSV)</button></form>
<p><strong><?php echo number_format((int)$diag['total']); ?></strong> row(s), page <?php echo $diagPage; ?>.</p>
<?php if ($diag['items'] === []) { ?><p><em>Nothing in this list.</em></p><?php } else { ?>
<table class="table table-striped">
<thead><tr><th>Picture</th><th>ID</th><th>Model</th><th>Name</th><th>Path</th><th>Status</th><th>Replace / upload</th></tr></thead>
<tbody>
<?php foreach ($diag['items'] as $r) {
    $flag = (string)($r['flag'] ?? '');
    $badge = $flag === 'ok' ? 'zsm-good' : ($flag === 'missing' ? 'zsm-bad' : 'zsm-warn');
    $imgUrl = '';
    if (!empty($r['exists']) && (string)($r['image'] ?? '') !== '' && !preg_match('#^https?://#i', (string)$r['image'])) {
        $imgUrl = (defined('HTTPS_SERVER') ? HTTPS_SERVER : '') . (defined('DIR_WS_CATALOG') ? DIR_WS_CATALOG : '/')
            . 'images/' . implode('/', array_map('rawurlencode', explode('/', (string)$r['image'])));
    }
?>
<tr>
<td><?php if ($imgUrl !== '') { ?><img class="zsm-thumb" src="<?php echo $e($imgUrl); ?>" alt=""><?php } else { ?>—<?php } ?></td>
<td><?php echo (int)($r['id'] ?? 0); ?></td>
<td><?php echo $e($r['model'] ?? ''); ?></td>
<td><?php echo $e($r['name'] ?? ''); ?>
<?php if (($r['type'] ?? '') === 'product' && (int)($r['id'] ?? 0) > 0) { ?>
<br><a href="<?php echo zen_href_link(FILENAME_PRODUCT, 'action=new_product&pID=' . (int)$r['id']); ?>">Edit product</a><?php } ?></td>
<td><code><?php echo $e($r['image'] ?? ''); ?></code><?php if ((int)($r['size'] ?? 0) > 0) { ?><br><?php echo $mb($r['size']); ?><?php } ?></td>
<td><span class="badge <?php echo $badge; ?>"><?php echo $e(str_replace('_', ' ', $flag)); ?></span></td>
<td><?php if (in_array($r['type'] ?? '', ['product', 'category', 'manufacturer'], true)) { ?>
<form method="post" enctype="multipart/form-data"><?php echo $tokenField; ?>
<input type="hidden" name="zenx_sm_diag_type" value="<?php echo $e($r['type']); ?>">
<input type="hidden" name="zenx_sm_diag_id" value="<?php echo (int)$r['id']; ?>">
<input type="hidden" name="zenx_sm_diag_section" value="<?php echo $e($diagSection); ?>">
<input type="hidden" name="zenx_sm_diag_filter" value="<?php echo $e($diagFilter); ?>">
<input type="hidden" name="zenx_sm_diag_q" value="<?php echo $e($diagQ); ?>">
<input type="file" name="zenx_sm_diag_file" accept=".jpg,.jpeg,.png,.gif,.webp,.avif,image/*" required>
<button class="btn btn-primary btn-sm" name="zenx_sm_action" value="image_diag_upload">Upload</button></form>
<?php } else { ?>—<?php } ?></td>
</tr>
<?php } ?>
</tbody></table>
<?php } ?>
<div class="zsm-toolbar">
<?php if ($diagPage > 1) { ?><a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=images&section=' . $diagSection . '&filter=' . $diagFilter . '&q=' . urlencode($diagQ) . '&q=' . urlencode($diagQ) . '&page=' . ($diagPage - 1)); ?>">← Previous</a><?php } ?>
<?php if ($diagPage * $diagPer < (int)$diag['total']) { ?><a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_STORE_MANAGER, 'tab=images&section=' . $diagSection . '&filter=' . $diagFilter . '&q=' . urlencode($diagQ) . '&q=' . urlencode($diagQ) . '&page=' . ($diagPage + 1)); ?>">Next →</a><?php } ?>
</div>
</div>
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
<thead><tr><th>Name</th><th>Created</th><th>Last used</th><th>Expires</th><th colspan="3">Actions</th></tr></thead>
<tbody>
<?php foreach ($tokens as $t) { ?>
<tr data-zsm-token-name="<?php echo $e(strtolower((string)$t['name'])); ?>">
<td><strong><?php echo $e($t['name']); ?></strong></td>
<td><?php echo $e($t['date_added']); ?></td>
<td><?php echo $t['last_used'] !== '' ? $e($t['last_used']) : '—'; ?></td>
<td><?php if (!empty($t['expired'])) { ?><span class="badge zsm-bad">Expired <?php echo $e($t['expires_at']); ?></span>
<?php } elseif (!empty($t['expiring_soon'])) { ?><span class="badge zsm-warn"><?php echo $e($t['expires_at']); ?> (<?php echo (int)$t['days_left']; ?>d left)</span>
<?php } elseif ($t['expires_at'] !== '') { ?><span class="badge zsm-good"><?php echo $e($t['expires_at']); ?></span>
<?php } else { ?><span class="badge">Never</span><?php } ?></td>
<td>
<form method="post" style="display:inline-flex;gap:4px"><?php echo $tokenField; ?>
<input type="hidden" name="zenx_sm_token_id" value="<?php echo (int)$t['id']; ?>">
<input type="text" name="zenx_sm_token_name" value="<?php echo $e($t['name']); ?>" maxlength="80" size="18" aria-label="Token name">
<button class="btn btn-default btn-sm" name="zenx_sm_action" value="rename">Rename</button></form>
</td>
<td>
<form method="post" style="display:inline" onsubmit="return confirm('Rotate the “<?php echo $e(addslashes($t['name'])); ?>” token? The old value stops working IMMEDIATELY and the new value is shown once — have that device in hand to paste/scan it before you continue.');"><?php echo $tokenField; ?>
<input type="hidden" name="zenx_sm_token_id" value="<?php echo (int)$t['id']; ?>">
<button class="btn btn-default btn-sm" name="zenx_sm_action" value="rotate">Rotate</button></form>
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
cannot be shown again — generate a new one instead.
<strong>Rotate</strong> replaces a token's secret in place: the old value dies immediately
(no grace window), so have the device in hand. Token lifetime is set on the Security tab
(0 = never expires; existing tokens keep “Never” until rotated or regenerated).
Failed token attempts are rate-limited per IP and per presented token with lockout/backoff,
and every failure, lockout, expiry and rotation is audit-logged.</p>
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
limited to jpg/jpeg/png/gif/webp/avif up to 8 MB into the flat <code>images/</code> folder (WebP/AVIF uploads are kept as .webp/.avif by default — resized in WebP format over the type limits, never overwriting an existing filename — in the app, through this plugin, and in admin product/category/manufacturer/attribute image fields; the Image uploads setting above can switch them to JPG conversion instead), and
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

<details class="zsm-section" open>
<summary>Token security settings</summary>
<div class="zsm-section-body">
<form method="post"><?php echo $tokenField; ?>
<div class="zsm-row">
<div><label class="zsm-label" for="zenxSmTtl">Token lifetime (days)</label>
<div class="zsm-help">New and rotated tokens expire after this many days; apps warn from 14 days out. 0 = never expires. Changing this does not shorten tokens that already exist — rotate them to apply it. Careful: a short lifetime can lock a device out mid-week; 90 days is a sane start.</div></div>
<div><input type="number" id="zenxSmTtl" name="zenx_sm_token_ttl_days" min="0" max="3650" value="<?php echo (int)$security['token_ttl_days']; ?>"></div>
</div>
<div class="zsm-row">
<div><label class="zsm-label" for="zenxSmMaxFail">Failed attempts before lockout</label>
<div class="zsm-help">Counted per IP address and per presented token, so guessing is throttled even from many addresses.</div></div>
<div><input type="number" id="zenxSmMaxFail" name="zenx_sm_auth_max_failures" min="3" max="100" value="<?php echo (int)$security['auth_max_failures']; ?>"></div>
</div>
<div class="zsm-row">
<div><label class="zsm-label" for="zenxSmWindow">Failure window (minutes)</label>
<div class="zsm-help">Failures older than this stop counting.</div></div>
<div><input type="number" id="zenxSmWindow" name="zenx_sm_auth_window_minutes" min="1" max="1440" value="<?php echo (int)$security['auth_window_minutes']; ?>"></div>
</div>
<div class="zsm-row">
<div><label class="zsm-label" for="zenxSmLockout">Lockout (minutes)</label>
<div class="zsm-help">First lockout length; it doubles for each further batch of failures (up to 24 hours). Blocked attempts do not extend it. A correct token after the lockout clears the slate; an admin can also clear lockouts below.</div></div>
<div><input type="number" id="zenxSmLockout" name="zenx_sm_auth_lockout_minutes" min="1" max="1440" value="<?php echo (int)$security['auth_lockout_minutes']; ?>"></div>
</div>
<div class="zsm-row">
<div><label class="zsm-label" for="zenxSmTrustProxy">Trust proxy IP headers</label>
<div class="zsm-help">Turn on ONLY if this store sits behind Cloudflare or another proxy that sets CF-Connecting-IP — otherwise every visitor appears to come from the proxy and one attacker's lockout can block your own apps. Leave off on a direct server: the headers are attacker-controlled there and trusting them would defeat the rate limit.</div></div>
<div><input type="checkbox" id="zenxSmTrustProxy" name="zenx_sm_trust_proxy_ip" value="1"<?php echo !empty($security['trust_proxy_ip']) ? ' checked' : ''; ?>> Store is behind Cloudflare / a trusted proxy</div>
</div>
<div class="zsm-savebar">
<button class="btn btn-primary" name="zenx_sm_action" value="security_settings">Save security settings</button>
</div>
</form>
</div>
</details>

<details class="zsm-section" open>
<summary>Melio approve step-up (authenticator code)</summary>
<div class="zsm-section-body">
<p>Approving a Melio payment in Store Manager requires a fresh 6-digit authenticator
(TOTP) code, verified on this server — <strong>there is no skip</strong>, and until an
authenticator is enrolled here, Melio approve in Store Manager is refused outright.
Codes cannot be replayed (one code, one approval) and wrong guesses are rate-limited.
This is separate from Melio's own sign-in MFA; it protects the approve action if a
Store Manager token or an unlocked desktop is ever misused.</p>
<p>Status: <?php if ($stepUpEnrolled) { ?><span class="badge zsm-good">Enrolled</span>
<?php } else { ?><span class="badge zsm-bad">Not enrolled — Melio approve refused</span><?php } ?></p>
<?php if ($stepUpEnrollment !== null) { ?>
<div class="alert alert-warning"><strong>Add this to the authenticator app now — the secret is shown only once.</strong><br>
Secret: <code style="font-size:16px"><?php echo $e($stepUpEnrollment['secret']); ?></code><br>
Setup link: <code style="word-break:break-all"><?php echo $e($stepUpEnrollment['otpauth_uri']); ?></code><br>
Then enter the app's current 6-digit code below to activate it (within 15 minutes).
Until you confirm, the previous enrollment (if any) stays active.</div>
<form method="post" style="display:inline-flex;gap:6px;align-items:center"><?php echo $tokenField; ?>
<label>Confirm code <input type="text" name="zenx_sm_stepup_code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" size="8"></label>
<button class="btn btn-primary" name="zenx_sm_action" value="stepup_confirm">Confirm &amp; activate</button></form>
<?php } else { ?>
<form method="post" style="display:inline"><?php echo $tokenField; ?>
<button class="btn btn-primary" name="zenx_sm_action" value="stepup_begin"><?php echo $stepUpEnrolled ? 'Re-enroll authenticator' : 'Enroll authenticator'; ?></button></form>
<?php if ($stepUpEnrolled) { ?>
<form method="post" style="display:inline" onsubmit="return confirm('Remove the step-up authenticator? Melio approve in Store Manager will be refused until a new one is enrolled.');"><?php echo $tokenField; ?>
<button class="btn btn-danger" name="zenx_sm_action" value="stepup_reset">Remove authenticator</button></form>
<?php } ?>
<?php } ?>
<p class="zsm-help">Lost authenticator? Remove it here (admin sign-in required) and enroll a new one.
Anyone with Zen Cart admin access can do this, so protect admin accounts with their own MFA/password rules.</p>
</div>
</details>

<details class="zsm-section">
<summary>Recent failed / blocked attempts</summary>
<div class="zsm-section-body">
<?php $attempts = $manager->recentAuthAttempts(25); ?>
<?php if ($attempts === []) { ?><p><em>No failed token or step-up attempts recorded.</em></p>
<?php } else { ?>
<table class="table table-striped">
<thead><tr><th>When</th><th>Type</th><th>IP</th><th>Token fingerprint</th><th>Result</th></tr></thead>
<tbody>
<?php foreach ($attempts as $a) { ?>
<tr><td><?php echo $e($a['date_added']); ?></td><td><?php echo $e($a['purpose']); ?></td>
<td><?php echo $e($a['ip']); ?></td><td><code><?php echo $e($a['fingerprint']); ?></code></td>
<td><?php echo $a['success'] === 2 ? '<span class="badge zsm-warn">blocked (lockout)</span>' : '<span class="badge zsm-bad">failed</span>'; ?></td></tr>
<?php } ?>
</tbody></table>
<?php } ?>
<form method="post" onsubmit="return confirm('Clear all failed-attempt records and end every lockout? Do this if you locked yourself out; it also forgives an attacker\u2019s failures.');"><?php echo $tokenField; ?>
<button class="btn btn-default" name="zenx_sm_action" value="clear_lockouts">Clear lockouts</button></form>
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
