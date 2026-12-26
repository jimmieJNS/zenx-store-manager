<?php
/** zenX Store Manager desktop + mobile API endpoint (JSON only). */
require_once dirname(__DIR__, 4) . '/includes/classes/ZenxStoreManager.php';

// CORS for the mobile PWA when it is hosted on another origin. Auth is a
// Bearer token (no cookies), so reflecting the origin is safe here.
// Array-safe request reads: a value sent as an array reads as empty,
// never an "Array to string conversion" warning in the store log.
$zenxSmStr = static fn($v): string => is_string($v) ? $v : '';
$zenxSmOrigin = $zenxSmStr($_SERVER['HTTP_ORIGIN'] ?? null);
if ($zenxSmOrigin !== '') {
    header('Access-Control-Allow-Origin: ' . $zenxSmOrigin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept');
    header('Access-Control-Max-Age: 86400');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$zenxSm = new ZenxStoreManager();
$zenxSmSend = static function (array $payload, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload);
    exit;
};

if (!$zenxSm->authorized()) {
    $zenxSmAuthError = $zenxSm->authErrorInfo() ?? ['code' => 'invalid_token', 'http' => 401,
        'retry_after' => 0,
        'error' => 'Not authorized. Enable zenX Store Manager in admin and check the access token.'];
    if (!empty($zenxSmAuthError['retry_after'])) {
        header('Retry-After: ' . (int)$zenxSmAuthError['retry_after']);
    }
    $zenxSmSend(['ok' => false, 'error' => $zenxSmAuthError['error'],
        'code' => $zenxSmAuthError['code'],
        'retry_after' => (int)($zenxSmAuthError['retry_after'] ?? 0)],
        (int)($zenxSmAuthError['http'] ?? 401));
}

// sm_action, not action: Zen Cart treats ?action= as a cart action
// (cookie_usage redirect when no session cookie) and as a CSRF trigger
// on POST, which broke every API write. action kept as GET fallback.
$action = $zenxSmStr($_GET['sm_action'] ?? $_GET['action'] ?? null) ?: 'ping';
$zenxSmBody = static function () use ($zenxSmSend): array {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        $zenxSmSend(['ok' => false, 'error' => 'POST required'], 405);
    }
    $body = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($body)) {
        $zenxSmSend(['ok' => false, 'error' => 'Expected a JSON body'], 400);
    }
    return $body;
};

try {
    switch ($action) {
        case 'ping':
            $zenxSmPlugins = null; $zenxSmFeatures = null;
            try {
                $zenxSmDetected = $zenxSm->plugins();
                $zenxSmPlugins = $zenxSmDetected['summary'];
                $zenxSmFeatures = $zenxSmDetected['features'];
            } catch (Throwable $e) {
                // Ping must still answer if detection hits a schema surprise.
            }
            $zenxSmSend(['ok' => true, 'store' => defined('STORE_NAME') ? STORE_NAME : 'Zen Cart',
                'plugin' => 'zenX Store Manager', 'version' => ZenxStoreManager::VERSION,
                'capabilities' => ZenxStoreManager::capabilities(),
                'security' => $zenxSm->securityStatus(),
                'plugins' => $zenxSmPlugins, 'features' => $zenxSmFeatures]);
        case 'plugins':
            $zenxSmSend(['ok' => true] + $zenxSm->plugins());
        case 'products':
            $zenxSmSend(['ok' => true] + $zenxSm->products((int)($_GET['limit'] ?? 1000), (int)($_GET['offset'] ?? 0)));
        case 'product_search':
            $zenxSmSend(['ok' => true] + $zenxSm->productSearch(
                $zenxSmStr($_GET['q'] ?? null), (int)($_GET['limit'] ?? 50)));
        case 'product_attributes':
            $zenxSmSend(['ok' => true] + $zenxSm->productAttributes(
                (int)($_GET['id'] ?? 0)));
        case 'xsell':
            $zenxSmSend(['ok' => true] + $zenxSm->xsell(
                $zenxSmStr($_GET['q'] ?? null), (int)($_GET['limit'] ?? 1000)));
        case 'categories':
            $zenxSmSend(['ok' => true, 'items' => $zenxSm->categories()]);
        case 'manufacturers':
            $zenxSmSend(['ok' => true, 'items' => $zenxSm->manufacturers()]);
        case 'orders':
            $zenxSmSend(['ok' => true] + $zenxSm->orders((int)($_GET['limit'] ?? 1000), (int)($_GET['offset'] ?? 0)));
        case 'customers':
            // customers() returns {total, items} (paged, no 1000 ceiling).
            $zenxSmSend(['ok' => true] + $zenxSm->customers((int)($_GET['limit'] ?? 1000), (int)($_GET['offset'] ?? 0)));
        case 'options':
            $zenxSmSend(['ok' => true, 'items' => $zenxSm->options()]);
        case 'option_values':
            $zenxSmSend(['ok' => true, 'items' => $zenxSm->optionValues()]);
        case 'attributes':
            $zenxSmSend(['ok' => true] + $zenxSm->attributes((int)($_GET['limit'] ?? 1000), (int)($_GET['offset'] ?? 0)));
        case 'media':
            $zenxSmSend(['ok' => true] + $zenxSm->media((int)($_GET['limit'] ?? 1000), (int)($_GET['offset'] ?? 0)));
        case 'coupons':
            $zenxSmSend(['ok' => true, 'items' => $zenxSm->coupons()]);
        case 'specials':
            $zenxSmSend(['ok' => true, 'items' => $zenxSm->specials()]);
        case 'featured':
            $zenxSmSend(['ok' => true, 'items' => $zenxSm->featured()]);
        case 'configuration':
            $zenxSmSend(['ok' => true] + $zenxSm->configuration());
        case 'modules':
            $zenxSmSend(['ok' => true] + $zenxSm->modules($zenxSmStr($_GET['type'] ?? null)));
        case 'zones':
            $zenxSmSend(['ok' => true] + $zenxSm->zones());
        case 'reports':
            $zenxSmSend(['ok' => true] + $zenxSm->reports());
        case 'product_fields':
            $zenxSmSend(['ok' => true] + $zenxSm->productFields((int)($_GET['id'] ?? 0)));
        case 'product_fields_update':
            $body = $zenxSmBody();
            if (!isset($body['id'], $body['fields']) || !is_array($body['fields'])) {
                $zenxSmSend(['ok' => false, 'error' => 'Expected JSON {id, fields:[{table,column,value}]}'], 400);
            }
            $zenxSmSend($zenxSm->updateProductFields((int)$body['id'], $body['fields']));
        case 'bulk_products':
            $body = $zenxSmBody();
            if (!isset($body['items']) || !is_array($body['items'])) {
                $zenxSmSend(['ok' => false, 'error' => 'Expected JSON {items:[...]}'], 400);
            }
            [$updated, $errors] = $zenxSm->bulkProducts($body['items']);
            $zenxSmSend(['ok' => $errors === [], 'updated' => $updated, 'errors' => $errors]);
        case 'update':
            $body = $zenxSmBody();
            if (!isset($body['dataset'], $body['items']) || !is_array($body['items'])) {
                $zenxSmSend(['ok' => false, 'error' => 'Expected JSON {dataset, items:[...]}'], 400);
            }
            $zenxSmSend($zenxSm->update((string)$body['dataset'], $body['items']));
        case 'create':
            $body = $zenxSmBody();
            if (!isset($body['dataset'], $body['item']) || !is_array($body['item'])) {
                $zenxSmSend(['ok' => false, 'error' => 'Expected JSON {dataset, item:{...}}'], 400);
            }
            $zenxSmSend($zenxSm->create((string)$body['dataset'], $body['item']));
        case 'delete':
            $body = $zenxSmBody();
            if (!isset($body['dataset'], $body['ids']) || !is_array($body['ids'])) {
                $zenxSmSend(['ok' => false, 'error' => 'Expected JSON {dataset, ids:[...]}'], 400);
            }
            $zenxSmSend($zenxSm->delete((string)$body['dataset'], $body['ids']));
        case 'books':
            $zenxSmSend($zenxSm->books());
        case 'books_products':
            $zenxSmSend(['ok' => true] + $zenxSm->booksProducts(
                (int)($_GET['limit'] ?? 1000), (int)($_GET['offset'] ?? 0)));
        case 'books_preview_orders':
            $result = $zenxSm->booksPreviewOrders($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'books_post_orders':
            $result = $zenxSm->booksPostOrders($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'books_create_bill':
            $result = $zenxSm->booksCreateBill($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'books_sync_customers':
            $result = $zenxSm->booksSyncCustomers($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'books_update_costs':
            $result = $zenxSm->booksUpdateCosts($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'melio':
            $zenxSmSend($zenxSm->melio());
        case 'melio_draft':
            $result = $zenxSm->melioDraft($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'melio_status':
            $result = $zenxSm->melioStatus($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'remote_check':
        case 'check_composer': // legacy alias (desktop pre-rename)
            $zenxSmSend($zenxSm->remoteCheck());
        case 'check_transition':
            $result = $zenxSm->checkTransition($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'check_print':
            $result = $zenxSm->checkPrint($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'upload_media':
            $body = $zenxSmBody();
            $result = $zenxSm->uploadMedia($body);
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'additional_images':
            $result = $zenxSm->additionalImages((int)($_GET['id'] ?? 0));
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'additional_image_upload':
            $result = $zenxSm->uploadAdditionalImage($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'additional_image_delete':
            $result = $zenxSm->deleteAdditionalImage($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        // ---- v3.2.0 actions ----
        case 'email_templates':
            $zenxSmSend($zenxSm->emailTemplates());
        case 'email_template_save':
            $result = $zenxSm->emailTemplateSave($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'email_template_test':
            $result = $zenxSm->emailTemplateTest($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'order_detail':
            $zenxSmSend($zenxSm->orderDetail((int)($_GET['id'] ?? 0)));
        case 'order_create':
            $result = $zenxSm->orderCreate($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'shipping_quote':
            $result = $zenxSm->shippingQuote($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'order_update':
            $result = $zenxSm->orderUpdate($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'order_delete':
            $result = $zenxSm->orderDelete($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'order_email':
            $result = $zenxSm->orderEmail($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'catalog_meta':
            $zenxSmSend($zenxSm->catalogMeta());
        case 'tools_backup':
            $result = $zenxSm->toolsBackup($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'tools_backups':
            $zenxSmSend($zenxSm->toolsBackups());
        case 'tools_backup_download':
            $result = $zenxSm->toolsBackupDownload($zenxSmStr($_GET['file'] ?? null));
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'tools_restore':
            $result = $zenxSm->toolsRestore($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'tools_autobackup':
            $result = $zenxSm->toolsAutobackup(
                ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $zenxSmBody() : null);
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'tools_autobackup_run':
            $result = $zenxSm->toolsAutobackupRun(
                ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $zenxSmBody() : []);
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'diagnostics':
            $zenxSmSend($zenxSm->diagnostics());
        case 'image_diagnostics':
            $zenxSmSend($zenxSm->imageDiagnostics($_GET));
        case 'image_diagnostics_delete':
            $result = $zenxSm->deleteUnusedImages($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'compatibility':
            $zenxSmSend($zenxSm->compatibility());
        case 'logs':
            $zenxSmSend($zenxSm->logs($zenxSmStr($_GET['type'] ?? null) ?: 'program',
                (int)($_GET['limit'] ?? 200)));
        case 'product_clone':
            $result = $zenxSm->productClone($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'attributes_copy':
            $result = $zenxSm->attributesCopy($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'attributes_clear':
            $result = $zenxSm->attributesClear($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'table_columns':
            $zenxSmSend($zenxSm->tableColumnsApi((string)($_GET['table'] ?? '')));
        case 'raw_tables':
            $zenxSmSend($zenxSm->rawTables());
        case 'raw_table':
            $zenxSmSend($zenxSm->rawTable($zenxSmStr($_GET['table'] ?? null),
                (int)($_GET['limit'] ?? 100), (int)($_GET['offset'] ?? 0)));
        case 'raw_update':
            $result = $zenxSm->rawUpdate($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'custom_sql':
            $result = $zenxSm->customSql($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'shipping_labels':
            $zenxSmSend($zenxSm->shippingLabels((int)($_GET['order_id'] ?? $_GET['id'] ?? 0)));
        case 'shipping_label_rates':
            $result = $zenxSm->shippingLabelRates($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'shipping_label_buy':
            $result = $zenxSm->shippingLabelBuy($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'ftp_queue':
            $zenxSmSend($zenxSm->ftpQueue((int)($_GET['limit'] ?? 100)));
        case 'admin_users':
            $result = $zenxSm->adminUsers();
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'admin_user_save':
            $result = $zenxSm->adminUserSave($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'admin_user_delete':
            $result = $zenxSm->adminUserDelete($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'admin_profiles':
            $result = $zenxSm->adminProfiles();
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'admin_profile_save':
            $result = $zenxSm->adminProfileSave($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'admin_profile_delete':
            $result = $zenxSm->adminProfileDelete($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'admin_profile_pages':
            $zenxSmSend($zenxSm->adminProfilePages((int)($_GET['profile_id'] ?? 0)));
        case 'admin_profile_pages_save':
            $result = $zenxSm->adminProfilePagesSave($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'inventory_lookup':
            $zenxSmSend($zenxSm->inventoryLookup($zenxSmStr($_GET['code'] ?? $_GET['q'] ?? null)));
        case 'inventory_qty':
            $result = $zenxSm->inventoryQty($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'push_config':
            $zenxSmSend($zenxSm->pushConfig());
        case 'push_subscribe':
            $result = $zenxSm->pushSubscribe($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'push_unsubscribe':
            $zenxSmSend($zenxSm->pushUnsubscribe($zenxSmBody()));
        case 'push_test':
            $result = $zenxSm->pushTest($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        // ---- missing-core 2026-12-24 ----
        case 'product_text':
            $result = $zenxSm->productText(($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
                ? $zenxSmBody() : ['id' => (int)($_GET['id'] ?? 0)]);
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'category_detail':
            $zenxSmSend(['ok' => true] + $zenxSm->categoryDetail((int)($_GET['id'] ?? 0)));
        case 'category_save':
            $result = $zenxSm->categorySave($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'qty_discounts':
            $zenxSmSend($zenxSm->qtyDiscounts((int)($_GET['products_id'] ?? $_GET['id'] ?? 0)));
        case 'qty_discount_save':
            $result = $zenxSm->qtyDiscountSave($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'group_pricing':
            $result = $zenxSm->groupPricing(
                ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $zenxSmBody() : []);
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'customer_detail':
            $zenxSmSend($zenxSm->customerDetail((int)($_GET['id'] ?? 0)));
        case 'customer_save':
            $result = $zenxSm->customerSave($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'customer_email':
            $result = $zenxSm->customerEmail($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'order_status_save':
            $result = $zenxSm->orderStatusSave($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'order_status_delete':
            $result = $zenxSm->orderStatusDelete((int)($zenxSmBody()['id'] ?? 0));
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'reports_range':
            $result = $zenxSm->reportsRange(
                ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $zenxSmBody() : $_GET);
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'attribute_detail':
            $zenxSmSend(['ok' => true] + $zenxSm->attributeDetail((int)($_GET['id'] ?? 0)));
        case 'attribute_save':
            $result = $zenxSm->attributeSave($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'attribute_stock':
            $result = $zenxSm->attributeStock(
                ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $zenxSmBody()
                : ['products_id' => (int)($_GET['products_id'] ?? $_GET['id'] ?? 0)]);
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'raw_insert':
            $result = $zenxSm->rawInsert($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'raw_delete':
            $result = $zenxSm->rawDelete($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        case 'raw_ddl':
            $result = $zenxSm->rawDdl($zenxSmBody());
            $zenxSmSend($result, $result['ok'] ? 200 : 400);
        default:
            $zenxSmSend(['ok' => false, 'error' => 'Unknown action'], 400);
    }
} catch (InvalidArgumentException $e) {
    $zenxSmSend(['ok' => false, 'error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    $zenxSmSend(['ok' => false, 'error' => 'Server error: ' . $e->getMessage()], 500);
}
