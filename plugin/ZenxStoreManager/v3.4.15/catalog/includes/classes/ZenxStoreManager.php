<?php
/**
 * zenX Store Manager companion API (v3.4.15).
 * Token-authenticated JSON endpoint for the Windows desktop app.
 * Tokens themselves are never stored: only SHA-256 hashes live in
 * zenx_store_manager_tokens (one named token per device/person, each
 * independently revocable). The pre-v3.3.0 single hash in configuration
 * (ZENX_STORE_MANAGER_TOKEN_HASH) is migrated into that table as the
 * first named token and kept as an auth fallback so existing desktop/
 * phone connections keep working untouched. Every write is audit-logged. Sensitive configuration
 * values (passwords, keys, tokens, this plugin's own settings) are
 * masked on read and can never be written through the API.
 */
class ZenxStoreManager
{
    public const PREFIX = 'ZENX_STORE_MANAGER_';
    public const VERSION = '3.4.15';
    private const MASK = '••••••';
    private const MAX_ITEMS = 500;
    private const MAX_UPLOAD_BYTES = 8388608; // 8 MB decoded

    /** @var array<string,bool> cached SHOW COLUMNS / SHOW TABLES results */
    private array $schemaCache = [];

    /** Name of the token that authenticated this request (audit log). */
    private string $authTokenName = '';

    /** Id of the token that authenticated this request (0 = none/legacy). */
    private int $authTokenId = 0;

    /** ensureSchema() runs its CREATE/ALTER statements once per request. */
    private static bool $schemaEnsured = false;

    public static function capabilities(): array
    {
        return ['ping', 'products', 'categories', 'manufacturers', 'orders',
            'customers', 'options', 'option_values', 'attributes', 'media',
            'coupons', 'specials', 'featured', 'configuration', 'modules',
            'zones', 'reports', 'bulk_products', 'update', 'create',
            'delete', 'upload_media', 'plugins', 'books',
            'books_preview_orders', 'books_post_orders', 'books_create_bill',
            'books_sync_customers', 'books_products', 'books_update_costs',
            'melio', 'melio_draft', 'melio_status',
            'check_composer', 'check_transition', 'check_print',
            'product_fields', 'product_fields_update',
            'email_templates', 'email_template_save', 'email_template_test',
            'order_detail', 'order_create', 'shipping_quote', 'order_update', 'order_delete',
            'order_email', 'catalog_meta',
            'tools_backup', 'tools_backups', 'tools_backup_download',
            'tools_restore', 'tools_autobackup', 'tools_autobackup_run',
            'diagnostics', 'compatibility', 'logs',
            'raw_tables', 'raw_table', 'raw_update', 'custom_sql',
            'shipping_labels', 'shipping_label_rates', 'shipping_label_buy',
            'ftp_queue',
            'admin_users', 'admin_user_save', 'admin_user_delete',
            'admin_profiles', 'admin_profile_save', 'admin_profile_delete',
            'admin_profile_pages', 'admin_profile_pages_save',
            'product_search', 'product_attributes', 'xsell', 'additional_images',
            'additional_image_upload', 'additional_image_delete',
            'inventory_lookup', 'inventory_qty',
            'push_config', 'push_subscribe', 'push_unsubscribe', 'push_test'];
    }

    /**
     * Sensitive config keys are masked on read and rejected on write.
     * The pattern is deliberately wider than a plain "_KEY" search: it
     * also catches Authorize.Net ..._TXNKEY / ..._MD5HASH /
     * ..._SECURITYKEY and PayPal ..._APISIGNATURE, while the anchored
     * (KEY|_LOGIN|USERNAME)$ alternative keeps ordinary settings such
     * as USE_SPLIT_LOGIN_MODE readable.
     */
    public static function isSensitiveKey(string $key): bool
    {
        return str_starts_with($key, self::PREFIX)
            || (bool)preg_match(
                '/(PASSWORD|SECRET|TOKEN|PRIVATE|SIGNATURE|MD5HASH|(KEY|_LOGIN|USERNAME)$|_KEY)/i',
                $key);
    }

    /**
     * Is one configuration row sensitive? Key pattern above, plus any
     * row Zen Cart itself renders as a password field (its use_function
     * / set_function names the password helper), which catches
     * credentials from other authors' modules whose key names no
     * pattern would guess.
     */
    public static function isSensitiveConfigRow(string $key, string $useFunction = '',
                                                string $setFunction = ''): bool
    {
        return self::isSensitiveKey($key)
            || (bool)preg_match('/password/i', $useFunction . ' ' . $setFunction);
    }

    /** API master switch (admin page "Enable API"). Push honours it too. */
    private function apiEnabled(): bool
    {
        return (string)$this->config('ENABLED', '0') === '1';
    }

    // ------------------------------------------------------------------
    // Config / auth / schema helpers
    // ------------------------------------------------------------------

    public function config(string $key, $default = null)
    {
        global $db;
        $r = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key='" . self::PREFIX . $key . "' LIMIT 1");
        return $r->EOF ? $default : $r->fields['configuration_value'];
    }

    public function saveConfig(string $key, string $value): void
    {
        global $db;
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='"
            . zen_db_input($value) . "' WHERE configuration_key='" . self::PREFIX . $key . "'");
    }

    public function ensureSchema(): void
    {
        // Once per request: the CREATE TABLE IF NOT EXISTS statements
        // below used to run on every logged action and admin page view.
        if (self::$schemaEnsured) return;
        global $db;
        $db->Execute("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "zenx_store_manager_log (
            log_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            action VARCHAR(64) NOT NULL DEFAULT '',
            detail TEXT,
            ip VARCHAR(64) NOT NULL DEFAULT '',
            date_added DATETIME NOT NULL,
            PRIMARY KEY (log_id), KEY idx_date (date_added)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "zenx_sm_books_map (
            map_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            entity_type VARCHAR(32) NOT NULL DEFAULT '',
            store_id INT NOT NULL DEFAULT 0,
            books_id INT NOT NULL DEFAULT 0,
            hash VARCHAR(64) NOT NULL DEFAULT '',
            last_sync DATETIME NULL,
            PRIMARY KEY (map_id),
            UNIQUE KEY uq_entity_store (entity_type, store_id),
            KEY idx_books (entity_type, books_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "zenx_store_manager_tokens (
            token_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(80) NOT NULL DEFAULT '',
            token_hash CHAR(64) NOT NULL DEFAULT '',
            created_by INT UNSIGNED NOT NULL DEFAULT 0,
            date_added DATETIME NOT NULL,
            last_used DATETIME NULL,
            PRIMARY KEY (token_id),
            UNIQUE KEY uq_token_hash (token_hash)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "zenx_store_manager_push_subscriptions (
            subscription_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            endpoint_hash CHAR(64) NOT NULL DEFAULT '',
            endpoint TEXT NOT NULL,
            p256dh VARCHAR(255) NOT NULL DEFAULT '',
            auth VARCHAR(255) NOT NULL DEFAULT '',
            device_name VARCHAR(120) NOT NULL DEFAULT '',
            token_id INT UNSIGNED NOT NULL DEFAULT 0,
            token_name VARCHAR(80) NOT NULL DEFAULT '',
            user_agent VARCHAR(255) NOT NULL DEFAULT '',
            failures INT UNSIGNED NOT NULL DEFAULT 0,
            date_added DATETIME NOT NULL,
            last_seen DATETIME NULL,
            last_sent DATETIME NULL,
            PRIMARY KEY (subscription_id),
            UNIQUE KEY uq_endpoint_hash (endpoint_hash),
            KEY idx_token_id (token_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "zenx_store_manager_push_sent (
            orders_id INT UNSIGNED NOT NULL,
            date_sent DATETIME NOT NULL,
            PRIMARY KEY (orders_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // v3.4.15: subscriptions link to their token by id, not only by
        // (renamable) name, so revoking a token can delete exactly that
        // device's subscriptions. Add the column to pre-existing tables
        // and backfill from the stored name where it matches exactly
        // one token; ambiguous/renamed leftovers keep token_id 0 and
        // receive nothing until the phone subscribes again.
        $subs = DB_PREFIX . 'zenx_store_manager_push_subscriptions';
        if (!$this->columnExists($subs, 'token_id')) {
            $db->Execute("ALTER TABLE $subs ADD COLUMN token_id INT UNSIGNED"
                . " NOT NULL DEFAULT 0, ADD KEY idx_token_id (token_id)");
            $this->schemaCache['c:' . $subs . '.token_id'] = true;
        }
        $tokens = DB_PREFIX . 'zenx_store_manager_tokens';
        $db->Execute("UPDATE $subs s JOIN $tokens t ON t.name=s.token_name"
            . " SET s.token_id=t.token_id WHERE s.token_id=0 AND s.token_name<>''"
            . " AND (SELECT COUNT(*) FROM $tokens t2 WHERE t2.name=s.token_name)=1");
        $this->migrateLegacyToken();
        self::$schemaEnsured = true;
    }


    // ------------------------------------------------------------------
    // Web Push new-order notifications (Mobile PWA, locked phone)
    // ------------------------------------------------------------------

    private static function b64uEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function b64uDecode(string $s): string
    {
        $s = strtr(trim($s), '-_', '+/');
        $pad = strlen($s) % 4;
        if ($pad) $s .= str_repeat('=', 4 - $pad);
        $out = base64_decode($s, true);
        return $out === false ? '' : $out;
    }

    /** Generate/store this store's VAPID keypair once. Private key stays
     *  in configuration under the plugin prefix (masked by the API). */
    public function pushVapidKeys(): array
    {
        $pub = (string)$this->config('PUSH_VAPID_PUBLIC', '');
        $priv = (string)$this->config('PUSH_VAPID_PRIVATE', '');
        if ($pub !== '' && $priv !== '' && strlen(self::b64uDecode($pub)) === 65) {
            return ['public' => $pub, 'private_pem' => $priv];
        }
        if (!function_exists('openssl_pkey_new')) {
            throw new RuntimeException('OpenSSL is required for push notifications');
        }
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1']);
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new RuntimeException('Could not generate push keys');
        }
        $details = openssl_pkey_get_details($key);
        $x = str_pad((string)($details['ec']['x'] ?? ''), 32, "\0", STR_PAD_LEFT);
        $y = str_pad((string)($details['ec']['y'] ?? ''), 32, "\0", STR_PAD_LEFT);
        if (strlen($x) !== 32 || strlen($y) !== 32) {
            throw new RuntimeException('Could not read push public key');
        }
        $pub = self::b64uEncode("\x04" . $x . $y);
        // Insert rows if installer has not added them yet, then save.
        global $db;
        foreach (['PUSH_VAPID_PUBLIC', 'PUSH_VAPID_PRIVATE', 'PUSH_LAST_ORDER_ID', 'PUSH_LAST_SWEEP'] as $k) {
            $exists = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_key='" . self::PREFIX . $k . "' LIMIT 1");
            if ($exists->EOF) {
                $db->Execute("INSERT INTO " . TABLE_CONFIGURATION
                    . " (configuration_title, configuration_key, configuration_value,"
                    . " configuration_description, configuration_group_id, sort_order, date_added)"
                    . " VALUES ('zenX Store Manager push', '" . self::PREFIX . $k . "', '',"
                    . " 'Managed by zenX Store Manager push notifications.', "
                    . $this->configGroupId() . ", 90, NOW())");
            }
        }
        $this->saveConfig('PUSH_VAPID_PUBLIC', $pub);
        $this->saveConfig('PUSH_VAPID_PRIVATE', $pem);
        if ((string)$this->config('PUSH_LAST_ORDER_ID', '') === '') {
            $this->saveConfig('PUSH_LAST_ORDER_ID', (string)$this->maxOrderId());
        }
        return ['public' => $pub, 'private_pem' => $pem];
    }

    private function maxOrderId(): int
    {
        global $db;
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        if (!$this->tableExists($orders)) return 0;
        $r = $db->Execute("SELECT COALESCE(MAX(orders_id),0) AS mx FROM $orders");
        return $r->EOF ? 0 : (int)$r->fields['mx'];
    }

    private static function pushEndpointAllowed(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) return false;
        $host = strtolower((string)$parts['host']);
        foreach (['fcm.googleapis.com', 'android.googleapis.com',
                  'updates.push.services.mozilla.com', 'web.push.apple.com'] as $ok) {
            if ($host === $ok) return true;
        }
        foreach (['.notify.windows.com', '.push.apple.com', '.push.services.mozilla.com'] as $suffix) {
            if (str_ends_with($host, $suffix)) return true;
        }
        return false;
    }

    public function pushConfig(): array
    {
        $this->ensureSchema();
        $keys = $this->pushVapidKeys();
        global $db;
        $r = $db->Execute("SELECT COUNT(*) AS c FROM " . DB_PREFIX
            . "zenx_store_manager_push_subscriptions");
        return ['ok' => true, 'public_key' => $keys['public'],
            'subscriptions' => $r->EOF ? 0 : (int)$r->fields['c'],
            'store' => defined('STORE_NAME') ? STORE_NAME : 'Zen Cart'];
    }

    public function pushSubscribe(array $body): array
    {
        global $db;
        $this->ensureSchema();
        $this->pushVapidKeys();
        $sub = is_array($body['subscription'] ?? null) ? $body['subscription'] : $body;
        $endpoint = trim((string)($sub['endpoint'] ?? ''));
        $keys = is_array($sub['keys'] ?? null) ? $sub['keys'] : [];
        $p256dh = trim((string)($keys['p256dh'] ?? ''));
        $auth = trim((string)($keys['auth'] ?? ''));
        if (!self::pushEndpointAllowed($endpoint)
            || strlen(self::b64uDecode($p256dh)) !== 65
            || strlen(self::b64uDecode($auth)) < 16) {
            return ['ok' => false, 'error' => 'Invalid push subscription'];
        }
        $hash = hash('sha256', $endpoint);
        $device = mb_substr(trim((string)($body['device_name'] ?? 'Mobile')), 0, 120);
        $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $existing = $db->Execute("SELECT subscription_id FROM " . DB_PREFIX
            . "zenx_store_manager_push_subscriptions WHERE endpoint_hash='" . $hash . "' LIMIT 1");
        if ($existing->EOF) {
            $db->Execute("INSERT INTO " . DB_PREFIX . "zenx_store_manager_push_subscriptions"
                . " (endpoint_hash, endpoint, p256dh, auth, device_name, token_id, token_name,"
                . " user_agent, failures, date_added, last_seen) VALUES ('" . $hash . "', '"
                . zen_db_input($endpoint) . "', '" . zen_db_input($p256dh) . "', '"
                . zen_db_input($auth) . "', '" . zen_db_input($device) . "', "
                . $this->authTokenId . ", '" . zen_db_input($this->authTokenName) . "', '"
                . zen_db_input($ua) . "', 0, NOW(), NOW())");
        } else {
            $db->Execute("UPDATE " . DB_PREFIX . "zenx_store_manager_push_subscriptions SET"
                . " endpoint='" . zen_db_input($endpoint) . "', p256dh='" . zen_db_input($p256dh)
                . "', auth='" . zen_db_input($auth) . "', device_name='" . zen_db_input($device)
                . "', token_id=" . $this->authTokenId
                . ", token_name='" . zen_db_input($this->authTokenName)
                . "', user_agent='" . zen_db_input($ua) . "', failures=0, last_seen=NOW()"
                . " WHERE endpoint_hash='" . $hash . "'");
        }
        if ((string)$this->config('PUSH_LAST_ORDER_ID', '') === '') {
            $this->saveConfig('PUSH_LAST_ORDER_ID', (string)$this->maxOrderId());
        }
        $this->log('push_subscribe', $device);
        return ['ok' => true, 'subscribed' => true];
    }

    public function pushUnsubscribe(array $body): array
    {
        global $db;
        $this->ensureSchema();
        $endpoint = trim((string)($body['endpoint'] ?? ''));
        if ($endpoint !== '') {
            $db->Execute("DELETE FROM " . DB_PREFIX . "zenx_store_manager_push_subscriptions"
                . " WHERE endpoint_hash='" . hash('sha256', $endpoint) . "'");
        }
        return ['ok' => true, 'subscribed' => false];
    }

    public function pushTest(array $body): array
    {
        $endpoint = trim((string)($body['endpoint'] ?? ''));
        $result = $this->sendPush([
            'title' => 'zenX Store Manager test',
            'body' => 'Push notifications are working on this phone.',
            'tag' => 'zenx-push-test', 'order_id' => 0,
            'url' => './?tab=stores',
        ], $endpoint !== '' ? $endpoint : null);
        return ['ok' => $result['sent'] > 0] + $result
            + ($result['sent'] > 0 ? [] : ['error' => 'No push was accepted. Re-enable notifications on the phone and try again.']);
    }

    /** Send for one order, once. Safe to call from checkout + sweep. */
    public function pushOrder(int $orderId): array
    {
        global $db;
        if ($orderId <= 0) return ['sent' => 0, 'failed' => 0, 'skipped' => true];
        // "Disable API" stops the alerts too, and must not claim the
        // order in push_sent, so a later re-enable can still sweep it.
        if (!$this->apiEnabled()) return ['sent' => 0, 'failed' => 0, 'skipped' => true];
        $this->ensureSchema();
        $count = $db->Execute("SELECT COUNT(*) AS c FROM " . DB_PREFIX
            . "zenx_store_manager_push_subscriptions s JOIN " . DB_PREFIX
            . "zenx_store_manager_tokens t ON t.token_id=s.token_id");
        if ($count->EOF || (int)$count->fields['c'] === 0) {
            return ['sent' => 0, 'failed' => 0, 'skipped' => true];
        }
        // Claim first so checkout + sweep cannot double-send (MyISAM-safe:
        // primary key makes the losing INSERT a no-op we can detect).
        $db->Execute("INSERT IGNORE INTO " . DB_PREFIX
            . "zenx_store_manager_push_sent (orders_id, date_sent) VALUES ($orderId, NOW())");
        $claimed = method_exists($db, 'affectedRows') ? (int)$db->affectedRows() : 1;
        if ($claimed === 0) return ['sent' => 0, 'failed' => 0, 'skipped' => true];

        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $r = $db->Execute("SELECT customers_name, order_total, currency FROM $orders"
            . " WHERE orders_id=$orderId LIMIT 1");
        $customer = $r->EOF ? '' : trim((string)$r->fields['customers_name']);
        $total = $r->EOF ? '' : number_format((float)$r->fields['order_total'], 2);
        $currency = $r->EOF ? 'USD' : (string)$r->fields['currency'];
        $amount = $total === '' ? '' : (($currency === 'USD' ? '$' : $currency . ' ') . $total);
        $store = defined('STORE_NAME') ? STORE_NAME : 'Store';
        $result = $this->sendPush([
            'title' => 'New order #' . $orderId . ' — ' . $store,
            'body' => trim($customer . ($amount !== '' ? ' · ' . $amount : '')),
            'tag' => 'zenx-order-' . $orderId,
            'order_id' => $orderId,
            'url' => './?order=' . $orderId,
        ]);
        if ($orderId > (int)$this->config('PUSH_LAST_ORDER_ID', '0')) {
            $this->saveConfig('PUSH_LAST_ORDER_ID', (string)$orderId);
        }
        return $result;
    }

    /** Opportunistic catch-up for POS/API/manual orders: at most once a
     *  minute, only orders newer than the baseline set at first subscribe. */
    public function pushSweep(): void
    {
        try {
            // Fast path: configuration constants are already loaded, so a
            // store with no push setup pays no queries per page view.
            if (defined('ZENX_STORE_MANAGER_ENABLED')
                && (string)ZENX_STORE_MANAGER_ENABLED !== '1') return;
            if (defined('ZENX_STORE_MANAGER_PUSH_VAPID_PUBLIC')
                && (string)ZENX_STORE_MANAGER_PUSH_VAPID_PUBLIC === '') return;
            if (defined('ZENX_STORE_MANAGER_PUSH_LAST_SWEEP')
                && (int)ZENX_STORE_MANAGER_PUSH_LAST_SWEEP > time() - 60) return;
            if (!$this->apiEnabled()) return;
            $last = (int)$this->config('PUSH_LAST_SWEEP', '0');
            if ($last > time() - 60) return;
            $this->ensureSchema();
            global $db;
            $count = $db->Execute("SELECT COUNT(*) AS c FROM " . DB_PREFIX
                . "zenx_store_manager_push_subscriptions s JOIN " . DB_PREFIX
                . "zenx_store_manager_tokens t ON t.token_id=s.token_id");
            if ($count->EOF || (int)$count->fields['c'] === 0) return;
            if ((string)$this->config('PUSH_LAST_SWEEP', '') === '') {
                $this->pushVapidKeys(); // creates config rows + baseline
            }
            $this->saveConfig('PUSH_LAST_SWEEP', (string)time());
            $baseline = (int)$this->config('PUSH_LAST_ORDER_ID', '0');
            if ($baseline <= 0) {
                $this->saveConfig('PUSH_LAST_ORDER_ID', (string)$this->maxOrderId());
                return;
            }
            $orders = $this->tbl('TABLE_ORDERS', 'orders');
            $r = $db->Execute("SELECT orders_id FROM $orders WHERE orders_id > $baseline"
                . " ORDER BY orders_id ASC LIMIT 10");
            while (!$r->EOF) {
                $this->pushOrder((int)$r->fields['orders_id']);
                $r->MoveNext();
            }
        } catch (Throwable $e) {
            // Never break a storefront page for a notification.
        }
    }

    private function sendPush(array $payload, ?string $onlyEndpoint = null): array
    {
        global $db;
        if (!$this->apiEnabled()) return ['sent' => 0, 'failed' => 0, 'skipped' => true];
        $this->ensureSchema();
        $keys = $this->pushVapidKeys();
        $where = $onlyEndpoint !== null && $onlyEndpoint !== ''
            ? " AND s.endpoint_hash='" . hash('sha256', $onlyEndpoint) . "'" : '';
        // JOIN the tokens table: a subscription whose token was revoked
        // (or never linked to one) receives nothing, even if the row
        // somehow survived revocation.
        $r = $db->Execute("SELECT s.subscription_id, s.endpoint, s.p256dh, s.auth FROM "
            . DB_PREFIX . "zenx_store_manager_push_subscriptions s JOIN " . DB_PREFIX
            . "zenx_store_manager_tokens t ON t.token_id=s.token_id" . $where);
        $sent = 0; $failed = 0;
        $json = json_encode($payload);
        while (!$r->EOF) {
            $id = (int)$r->fields['subscription_id'];
            try {
                $status = $this->sendOnePush((string)$r->fields['endpoint'],
                    (string)$r->fields['p256dh'], (string)$r->fields['auth'],
                    (string)$json, $keys);
            } catch (Throwable $e) {
                $status = 0;
            }
            if ($status >= 200 && $status < 300) {
                $sent++;
                $db->Execute("UPDATE " . DB_PREFIX . "zenx_store_manager_push_subscriptions"
                    . " SET failures=0, last_sent=NOW() WHERE subscription_id=$id");
            } else {
                $failed++;
                if ($status === 404 || $status === 410) {
                    $db->Execute("DELETE FROM " . DB_PREFIX
                        . "zenx_store_manager_push_subscriptions WHERE subscription_id=$id");
                } else {
                    $db->Execute("UPDATE " . DB_PREFIX . "zenx_store_manager_push_subscriptions"
                        . " SET failures=failures+1 WHERE subscription_id=$id");
                }
            }
            $r->MoveNext();
        }
        return ['sent' => $sent, 'failed' => $failed];
    }

    private function vapidJwt(string $endpoint, array $keys): string
    {
        $parts = parse_url($endpoint);
        $aud = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        if (!empty($parts['port'])) $aud .= ':' . (int)$parts['port'];
        $subject = defined('STORE_OWNER_EMAIL_ADDRESS') && STORE_OWNER_EMAIL_ADDRESS !== ''
            ? 'mailto:' . STORE_OWNER_EMAIL_ADDRESS
            : (defined('HTTPS_SERVER') ? HTTPS_SERVER : 'https://example.com');
        $header = self::b64uEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64uEncode(json_encode(['aud' => $aud,
            'exp' => time() + 43200, 'sub' => $subject]));
        $input = $header . '.' . $claims;
        $priv = openssl_pkey_get_private($keys['private_pem']);
        if ($priv === false || !openssl_sign($input, $der, $priv, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('VAPID signing failed');
        }
        // DER ECDSA signature -> raw R||S (64 bytes) for JWS.
        $offset = 0;
        if (ord($der[$offset++]) !== 0x30) throw new RuntimeException('Bad signature');
        $len = ord($der[$offset++]);
        if ($len & 0x80) $offset += $len & 0x7f;
        $readInt = static function () use ($der, &$offset): string {
            if (ord($der[$offset++]) !== 0x02) throw new RuntimeException('Bad signature');
            $l = ord($der[$offset++]);
            $v = substr($der, $offset, $l); $offset += $l;
            return str_pad(ltrim($v, "\0"), 32, "\0", STR_PAD_LEFT);
        };
        $raw = $readInt() . $readInt();
        return $input . '.' . self::b64uEncode($raw);
    }

    private static function publicKeyPem(string $point): string
    {
        // SubjectPublicKeyInfo prefix for id-ecPublicKey / prime256v1.
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    /** RFC 8291 aes128gcm payload encryption. */
    private function encryptPushPayload(string $plaintext, string $uaPublicB64, string $authB64): string
    {
        $uaPublic = self::b64uDecode($uaPublicB64);
        $authSecret = self::b64uDecode($authB64);
        if (strlen($uaPublic) !== 65 || strlen($authSecret) < 16) {
            throw new RuntimeException('Bad subscription keys');
        }
        $eph = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1']);
        if ($eph === false) throw new RuntimeException('Key generation failed');
        $details = openssl_pkey_get_details($eph);
        $asPublic = "\x04"
            . str_pad((string)$details['ec']['x'], 32, "\0", STR_PAD_LEFT)
            . str_pad((string)$details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $peer = openssl_pkey_get_public(self::publicKeyPem($uaPublic));
        if ($peer === false) throw new RuntimeException('Bad subscriber key');
        $shared = openssl_pkey_derive($peer, $eph, 32);
        if ($shared === false || strlen($shared) !== 32) {
            throw new RuntimeException('ECDH failed');
        }
        $prkKey = hash_hmac('sha256', $shared, $authSecret, true);
        $keyInfo = "WebPush: info\0" . $uaPublic . $asPublic;
        $ikm = hash_hmac('sha256', $keyInfo . "\x01", $prkKey, true);
        $salt = random_bytes(16);
        $prk = hash_hmac('sha256', $ikm, $salt, true); // HKDF-Extract(salt, IKM)
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
        $tag = '';
        $cipher = openssl_encrypt($plaintext . "\x02", 'aes-128-gcm', $cek,
            OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) throw new RuntimeException('Encryption failed');
        return $salt . pack('N', 4096) . chr(strlen($asPublic)) . $asPublic . $cipher . $tag;
    }

    private function sendOnePush(string $endpoint, string $p256dh, string $auth,
                                 string $json, array $keys): int
    {
        if (!self::pushEndpointAllowed($endpoint) || !function_exists('curl_init')) return 0;
        $body = $this->encryptPushPayload($json, $p256dh, $auth);
        $jwt = $this->vapidJwt($endpoint, $keys);
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_HTTPHEADER => [
                'Authorization: vapid t=' . $jwt . ', k=' . $keys['public'],
                'Content-Encoding: aes128gcm',
                'Content-Type: application/octet-stream',
                'TTL: 86400',
                'Urgency: high',
            ],
        ]);
        curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        // No curl_close(): deprecated in PHP 8.5 and a no-op since 8.0;
        // the handle is freed when it goes out of scope.
        return $status;
    }

    /**
     * Copy the pre-v3.3.0 single token hash from configuration into the
     * tokens table as a named token, so the existing desktop/phone keep
     * connecting and that token can be renamed/revoked like any other.
     * Idempotent (unique hash). The configuration copy is left in place
     * as an auth fallback until that token is revoked.
     */
    private function migrateLegacyToken(): void
    {
        global $db;
        $legacy = (string)$this->config('TOKEN_HASH', '');
        if (!preg_match('/^[0-9a-f]{64}$/', $legacy)) return;
        $db->Execute("INSERT IGNORE INTO " . DB_PREFIX . "zenx_store_manager_tokens"
            . " (name, token_hash, created_by, date_added) VALUES ('Existing token', '"
            . zen_db_input($legacy) . "', 0, NOW())");
    }

    /** All named tokens (hashes never returned). */
    public function listTokens(): array
    {
        global $db;
        $this->ensureSchema();
        $r = $db->Execute("SELECT token_id, name, created_by, date_added, last_used"
            . " FROM " . DB_PREFIX . "zenx_store_manager_tokens ORDER BY token_id");
        return $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['token_id'], 'name' => (string)$f['name'],
            'created_by' => (int)$f['created_by'],
            'date_added' => (string)$f['date_added'],
            'last_used' => $f['last_used'] === null ? '' : (string)$f['last_used'],
        ]);
    }

    /**
     * Create a new named token. Returns the plain token (shown once by
     * the caller, never stored). Existing tokens are untouched.
     */
    public function createToken(string $name, int $adminId = 0): string
    {
        global $db;
        $this->ensureSchema();
        $name = trim($name) !== '' ? mb_substr(trim($name), 0, 80) : 'Unnamed token';
        $plain = bin2hex(random_bytes(24));
        $db->Execute("INSERT INTO " . DB_PREFIX . "zenx_store_manager_tokens"
            . " (name, token_hash, created_by, date_added) VALUES ('"
            . zen_db_input($name) . "', '" . hash('sha256', $plain) . "', "
            . $adminId . ", NOW())");
        $this->saveConfig('ENABLED', '1');
        return $plain;
    }

    public function renameToken(int $tokenId, string $name): bool
    {
        global $db;
        $this->ensureSchema();
        $name = mb_substr(trim($name), 0, 80);
        if ($tokenId <= 0 || $name === '') return false;
        $db->Execute("UPDATE " . DB_PREFIX . "zenx_store_manager_tokens SET name='"
            . zen_db_input($name) . "' WHERE token_id=" . $tokenId);
        // Keep the denormalised name on that token's subscriptions fresh.
        $db->Execute("UPDATE " . DB_PREFIX . "zenx_store_manager_push_subscriptions"
            . " SET token_name='" . zen_db_input($name) . "' WHERE token_id=" . $tokenId);
        return true;
    }

    /**
     * Revoke one token by id. Other tokens keep working. If the revoked
     * token is the migrated legacy one, the configuration fallback hash
     * is cleared too so it cannot resurrect. Revoking the last token
     * disables the API. Returns the revoked token's name, or null.
     */
    public function revokeToken(int $tokenId): ?string
    {
        global $db;
        $this->ensureSchema();
        $r = $db->Execute("SELECT name, token_hash FROM " . DB_PREFIX
            . "zenx_store_manager_tokens WHERE token_id=" . $tokenId . " LIMIT 1");
        if ($r->EOF) return null;
        $name = (string)$r->fields['name'];
        $hash = (string)$r->fields['token_hash'];
        // A revoked (lost/stolen) device must stop receiving order
        // alerts, not just lose API access: delete its subscriptions.
        // token_id is the link; the name fallback covers legacy rows
        // that could not be backfilled (token_id still 0).
        $db->Execute("DELETE FROM " . DB_PREFIX
            . "zenx_store_manager_push_subscriptions WHERE token_id=" . $tokenId
            . " OR (token_id=0 AND token_name='" . zen_db_input($name) . "')");
        $db->Execute("DELETE FROM " . DB_PREFIX
            . "zenx_store_manager_tokens WHERE token_id=" . $tokenId);
        if (hash_equals((string)$this->config('TOKEN_HASH', ''), $hash)) {
            $this->saveConfig('TOKEN_HASH', '');
        }
        $left = $db->Execute("SELECT COUNT(*) AS c FROM " . DB_PREFIX
            . "zenx_store_manager_tokens");
        if ((int)$left->fields['c'] === 0) $this->saveConfig('ENABLED', '0');
        return $name;
    }

    public function configGroupId(): int
    {
        global $db;
        $r = $db->Execute("SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
            . " WHERE configuration_group_title='zenX Store Manager' LIMIT 1");
        if (!$r->EOF) return (int)$r->fields['configuration_group_id'];
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION_GROUP
            . " (configuration_group_title, configuration_group_description, sort_order, visible)"
            . " VALUES ('zenX Store Manager', 'zenX Store Manager desktop API', 1, 1)");
        return (int)$db->Insert_ID();
    }

    public function authorized(): bool
    {
        global $db;
        if ((string)$this->config('ENABLED', '0') !== '1') return false;
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (!preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) return false;
        $presented = hash('sha256', trim($m[1]));
        // Named tokens (v3.3.0+). Create/migrate on first use after an
        // upgrade that never ran the installer or admin page.
        if (!$this->tableExists(DB_PREFIX . 'zenx_store_manager_tokens')) {
            $this->ensureSchema();
        }
        $r = $db->Execute("SELECT token_id, name, token_hash, last_used FROM " . DB_PREFIX
            . "zenx_store_manager_tokens");
        while (!$r->EOF) {
            if (hash_equals((string)$r->fields['token_hash'], $presented)) {
                $this->authTokenName = (string)$r->fields['name'];
                $this->authTokenId = (int)$r->fields['token_id'];
                // Stamp last use at most every 5 minutes (apps poll).
                if (empty($r->fields['last_used'])
                    || strtotime((string)$r->fields['last_used']) < time() - 300) {
                    $db->Execute("UPDATE " . DB_PREFIX
                        . "zenx_store_manager_tokens SET last_used=NOW() WHERE token_id="
                        . (int)$r->fields['token_id']);
                }
                return true;
            }
            $r->MoveNext();
        }
        // Legacy single-hash fallback (pre-v3.3.0 configuration value),
        // so an existing connection survives even if migration was missed.
        $legacy = (string)$this->config('TOKEN_HASH', '');
        if ($legacy !== '' && hash_equals($legacy, $presented)) {
            $this->authTokenName = 'Existing token';
            $this->migrateLegacyToken();
            $lr = $db->Execute("SELECT token_id FROM " . DB_PREFIX
                . "zenx_store_manager_tokens WHERE token_hash='"
                . zen_db_input($presented) . "' LIMIT 1");
            if (!$lr->EOF) $this->authTokenId = (int)$lr->fields['token_id'];
            return true;
        }
        // A presented-but-wrong token is worth an audit line (throttled
        // per IP so a guessing flood cannot fill the log table).
        $this->logAuthFailure();
        return false;
    }

    /** Audit-log a failed token attempt, at most once a minute per IP. */
    private function logAuthFailure(): void
    {
        global $db;
        try {
            $this->ensureSchema();
            $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            $r = $db->Execute("SELECT log_id FROM " . DB_PREFIX
                . "zenx_store_manager_log WHERE action='auth_failed' AND ip='"
                . zen_db_input($ip) . "' AND date_added > DATE_SUB(NOW(), INTERVAL 1 MINUTE)"
                . " LIMIT 1");
            if (!$r->EOF) return;
            $db->Execute("INSERT INTO " . DB_PREFIX . "zenx_store_manager_log"
                . " (action, detail, ip, date_added) VALUES ('auth_failed',"
                . " 'Invalid access token presented', '" . zen_db_input($ip) . "', NOW())");
        } catch (Throwable $e) {
            // Logging must never break the 401 response.
        }
    }

    public function log(string $action, string $detail = ''): void
    {
        global $db;
        $this->ensureSchema();
        if ($this->authTokenName !== '') {
            $detail = '[token: ' . $this->authTokenName . '] ' . $detail;
        }
        $db->Execute("INSERT INTO " . DB_PREFIX . "zenx_store_manager_log (action, detail, ip, date_added) VALUES ('"
            . zen_db_input($action) . "', '" . zen_db_input($detail) . "', '"
            . zen_db_input($_SERVER['REMOTE_ADDR'] ?? '') . "', NOW())");
        if ($this->tableExists(TABLE_CONFIGURATION)) {
            $this->saveConfig('LAST_SYNC', date('Y-m-d H:i:s'));
        }
    }

    private function languageId(): int
    {
        return (int)($_SESSION['languages_id'] ?? 1) ?: 1;
    }

    /** TABLE_* constant when defined, DB_PREFIX + stock name otherwise. */
    private function tbl(string $constant, string $stockName): string
    {
        return defined($constant) ? constant($constant) : DB_PREFIX . $stockName;
    }

    private function tableExists(string $table): bool
    {
        global $db;
        $key = 't:' . $table;
        if (!isset($this->schemaCache[$key])) {
            $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $table);
            $r = $db->Execute("SHOW TABLES LIKE '" . zen_db_input($like) . "'");
            $this->schemaCache[$key] = !$r->EOF;
        }
        return $this->schemaCache[$key];
    }

    private function columnExists(string $table, string $column): bool
    {
        global $db;
        $key = 'c:' . $table . '.' . $column;
        if (!isset($this->schemaCache[$key])) {
            if (!$this->tableExists($table)) {
                $this->schemaCache[$key] = false;
            } else {
                $r = $db->Execute("SHOW COLUMNS FROM `" . str_replace('`', '', $table)
                    . "` LIKE '" . zen_db_input($column) . "'");
                $this->schemaCache[$key] = !$r->EOF;
            }
        }
        return $this->schemaCache[$key];
    }

    /** Optional column expression: "p.col AS `alias`" or "0 AS `alias`".
     *  The alias is backtick-quoted: "virtual" is a reserved word in
     *  MySQL 8.4 (found by pilou2 on Zen Cart 3.0.0-dev) and a bare
     *  AS virtual is a fatal SQL error there. */
    private function optCol(string $table, string $alias, string $column, string $as, $fallback = 0): string
    {
        return $this->columnExists($table, $column)
            ? "$alias.$column AS `$as`"
            : (is_string($fallback) ? "'$fallback' AS `$as`" : "$fallback AS `$as`");
    }

    /**
     * Refresh products_price_sorter after a price change, the way Zen
     * Cart's own admin pages do; price search/sorting read that column,
     * not products_price. No-op where the core function is unavailable.
     */
    private function refreshPriceSorter(int $productId): void
    {
        if ($productId <= 0 || !function_exists('zen_update_products_price_sorter')) return;
        try {
            zen_update_products_price_sorter($productId);
        } catch (Throwable $e) {
            // A sorter refresh must not fail the price write itself.
        }
    }

    /** SaleMaker changes can move many products' sorter prices at once. */
    private function refreshAllPriceSorters(): void
    {
        if (!function_exists('zen_update_products_price_sorter')) return;
        try {
            // Core accepts no argument to refresh every product; if a
            // build requires an id this throws and is ignored.
            zen_update_products_price_sorter();
        } catch (Throwable $e) {
        }
    }

    private function clearDbCache(): void
    {
        global $db;
        if (defined('TABLE_DB_CACHE') && $this->tableExists(TABLE_DB_CACHE)) {
            $db->Execute("TRUNCATE TABLE " . TABLE_DB_CACHE);
        }
    }

    /**
     * SELECT bypassing Zen Cart's per-request QueryCache. Needed when
     * re-reading rows this same request just rewrote: Execute() with
     * identical SQL text would return the pre-write result.
     */
    private function execNoCache(string $sql)
    {
        global $db;
        return method_exists($db, 'ExecuteNoCache')
            ? $db->ExecuteNoCache($sql) : $db->Execute($sql);
    }

    private function rows($result, callable $cast): array
    {
        $items = [];
        while (!$result->EOF) { $items[] = $cast($result->fields); $result->MoveNext(); }
        return $items;
    }

    // ------------------------------------------------------------------
    // GET datasets
    // ------------------------------------------------------------------

    public function products(int $limit, int $offset): array
    {
        global $db;
        $limit = max(1, min(2000, $limit)); $offset = max(0, $offset);
        $count = $db->Execute("SELECT COUNT(*) AS c FROM " . TABLE_PRODUCTS);
        $freeShip = $this->optCol(TABLE_PRODUCTS, 'p', 'products_is_free_shipping', 'free_shipping');
        $callPrice = $this->optCol(TABLE_PRODUCTS, 'p', 'product_is_call', 'call_for_price');
        $virtual = $this->optCol(TABLE_PRODUCTS, 'p', 'products_virtual', 'virtual');
        $barcode = $this->optCol(TABLE_PRODUCTS, 'p', 'products_barcode', 'barcode', '');
        $r = $db->Execute("SELECT p.products_id AS id, p.products_model AS model,
                pd.products_name AS name, COALESCE(m.manufacturers_name,'') AS manufacturer,
                p.products_price AS price, p.products_quantity AS quantity,
                p.products_weight AS weight, p.products_status AS status,
                p.products_last_modified AS last_modified,
                COALESCE(p.products_image,'') AS image,
                p.manufacturers_id AS manufacturer_id,
                p.products_tax_class_id AS tax_class_id,
                $freeShip, $callPrice, $virtual, $barcode,
                p.products_date_added AS date_added,
                COALESCE(GROUP_CONCAT(DISTINCT p2c.categories_id ORDER BY p2c.categories_id SEPARATOR '|'),'') AS categories
            FROM " . TABLE_PRODUCTS . " p
            LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
                ON pd.products_id=p.products_id AND pd.language_id=" . $this->languageId() . "
            LEFT JOIN " . TABLE_MANUFACTURERS . " m ON m.manufacturers_id=p.manufacturers_id
            LEFT JOIN " . TABLE_PRODUCTS_TO_CATEGORIES . " p2c ON p2c.products_id=p.products_id
            GROUP BY p.products_id ORDER BY p.products_id LIMIT $limit OFFSET $offset");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'model' => (string)$f['model'], 'name' => (string)$f['name'],
            'manufacturer' => (string)$f['manufacturer'], 'price' => (float)$f['price'],
            'quantity' => (int)$f['quantity'], 'weight' => (float)$f['weight'],
            'status' => (int)$f['status'], 'categories' => (string)$f['categories'],
            'last_modified' => (string)($f['last_modified'] ?? ''),
            'image' => (string)$f['image'], 'manufacturer_id' => (int)$f['manufacturer_id'],
            'tax_class_id' => (int)$f['tax_class_id'],
            'free_shipping' => (int)$f['free_shipping'],
            'call_for_price' => (int)$f['call_for_price'],
            'virtual' => (int)$f['virtual'], 'barcode' => (string)($f['barcode'] ?? ''),
            'date_added' => (string)($f['date_added'] ?? ''),
        ]);
        return ['total' => (int)$count->fields['c'], 'items' => $items];
    }

    /**
     * Mobile product lookup: search by id, model/SKU, name, manufacturer
     * or barcode (when the store has a barcode column). Exact id/model/
     * barcode matches rank first.
     */
    public function productSearch(string $q, int $limit): array
    {
        global $db;
        $q = trim($q);
        $limit = max(1, min(200, $limit));
        if ($q === '') return ['items' => []];
        $like = '%' . zen_db_input(str_replace(['%', '_'], ['\\%', '\\_'], $q)) . '%';
        $exact = zen_db_input($q);
        $barcodeCol = null;
        foreach (['products_barcode', 'barcode', 'products_upc', 'upc', 'products_ean', 'ean'] as $c) {
            if ($this->columnExists(TABLE_PRODUCTS, $c)) { $barcodeCol = $c; break; }
        }
        $barcodeSel = $barcodeCol ? "COALESCE(p.`$barcodeCol`,'') AS barcode" : "'' AS barcode";
        $barcodeWhere = $barcodeCol ? " OR p.`$barcodeCol`='$exact' OR p.`$barcodeCol` LIKE '$like'" : '';
        $callPrice = $this->optCol(TABLE_PRODUCTS, 'p', 'product_is_call', 'call_for_price');
        $r = $db->Execute("SELECT p.products_id AS id, p.products_model AS model,
                COALESCE(pd.products_name,'') AS name,
                COALESCE(m.manufacturers_name,'') AS manufacturer,
                p.products_price AS price, p.products_quantity AS quantity,
                p.products_status AS status, COALESCE(p.products_image,'') AS image,
                $callPrice, $barcodeSel
            FROM " . TABLE_PRODUCTS . " p
            LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
                ON pd.products_id=p.products_id AND pd.language_id=" . $this->languageId() . "
            LEFT JOIN " . TABLE_MANUFACTURERS . " m ON m.manufacturers_id=p.manufacturers_id
            WHERE p.products_id=" . (int)$q . "
               OR p.products_model='$exact' OR p.products_model LIKE '$like'
               OR pd.products_name LIKE '$like'
               OR m.manufacturers_name LIKE '$like'$barcodeWhere
            ORDER BY (p.products_model='$exact') DESC,
                     (p.products_id=" . (ctype_digit($q) ? (int)$q : 0) . ") DESC,
                     p.products_status DESC, pd.products_name
            LIMIT $limit");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'model' => (string)$f['model'],
            'name' => (string)$f['name'], 'manufacturer' => (string)$f['manufacturer'],
            'price' => (float)$f['price'], 'quantity' => (int)$f['quantity'],
            'status' => (int)$f['status'], 'image' => (string)$f['image'],
            'call_for_price' => (int)$f['call_for_price'],
            'barcode' => (string)$f['barcode'],
        ]);
        return ['items' => $items];
    }


    /**
     * Inventory Maintenance (mobile scan-count): exact lookup by barcode,
     * model or product id. Returns every exact match (duplicate barcodes
     * exist in real catalogs) with qty + in-store/drop-ship state so the
     * phone can show the product and ask for the count.
     */
    public function inventoryLookup(string $code): array
    {
        global $db;
        $code = trim($code);
        if ($code === '') return ['ok' => false, 'error' => 'Empty barcode', 'items' => []];
        $exact = zen_db_input($code);
        $barcodeCol = null;
        foreach (['products_barcode', 'barcode', 'products_upc', 'upc', 'products_ean', 'ean'] as $c) {
            if ($this->columnExists(TABLE_PRODUCTS, $c)) { $barcodeCol = $c; break; }
        }
        $barcodeSel = $barcodeCol ? "COALESCE(p.`$barcodeCol`,'') AS barcode" : "'' AS barcode";
        $shipSel = $this->columnExists(TABLE_PRODUCTS, 'Shipping')
            ? "COALESCE(p.Shipping,'') AS shipping_tag" : "'' AS shipping_tag";
        $vendorSel = $this->columnExists(TABLE_PRODUCTS, 'ships_from_vendor')
            ? "p.ships_from_vendor AS ships_from_vendor" : "1 AS ships_from_vendor";
        $locSel = $this->columnExists(TABLE_PRODUCTS, 'products_stock_location')
            ? "COALESCE(p.products_stock_location,'') AS stock_location" : "'' AS stock_location";
        $where = ["p.products_model='$exact'"];
        if ($barcodeCol) $where[] = "p.`$barcodeCol`='$exact'";
        if (ctype_digit($code)) $where[] = "p.products_id=" . (int)$code;
        $callPrice = $this->optCol(TABLE_PRODUCTS, 'p', 'product_is_call', 'call_for_price');
        $r = $db->Execute("SELECT p.products_id AS id, p.products_model AS model,
                COALESCE(pd.products_name,'') AS name,
                COALESCE(m.manufacturers_name,'') AS manufacturer,
                p.products_price AS price, p.products_quantity AS quantity,
                p.products_status AS status, COALESCE(p.products_image,'') AS image,
                $callPrice, $barcodeSel, $shipSel, $vendorSel, $locSel
            FROM " . TABLE_PRODUCTS . " p
            LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
                ON pd.products_id=p.products_id AND pd.language_id=" . $this->languageId() . "
            LEFT JOIN " . TABLE_MANUFACTURERS . " m ON m.manufacturers_id=p.manufacturers_id
            WHERE " . implode(' OR ', $where) . "
            ORDER BY p.products_status DESC, pd.products_name LIMIT 20");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'model' => (string)$f['model'],
            'name' => (string)$f['name'], 'manufacturer' => (string)$f['manufacturer'],
            'price' => (float)$f['price'], 'quantity' => (float)$f['quantity'],
            'status' => (int)$f['status'], 'image' => (string)$f['image'],
            'call_for_price' => (int)$f['call_for_price'],
            'barcode' => (string)$f['barcode'],
            'shipping_tag' => (string)$f['shipping_tag'],
            'ships_from_vendor' => (int)$f['ships_from_vendor'],
            'in_store' => ((string)$f['shipping_tag'] === 'Stock'),
            'stock_location' => (string)$f['stock_location'],
        ]);
        return ['ok' => true, 'code' => $code, 'exact' => count($items) > 0, 'items' => $items];
    }

    /**
     * Inventory Maintenance count save: {id|code, mode:set|add|sub, amount,
     * in_store?:bool, expected_qty?:number}. Qty never goes below 0.
     * in_store=true also flips the in-store flag (Shipping='Stock',
     * ships_from_vendor=0) where those columns exist. Audit-logged, and
     * mirrored into zenx_inventory_maintenance_audit when present.
     * Price is never touched.
     */
    public function inventoryQty(array $body): array
    {
        global $db;
        $id = (int)($body['id'] ?? 0);
        if ($id <= 0 && !empty($body['code'])) {
            $hit = $this->inventoryLookup((string)$body['code']);
            if (count($hit['items'] ?? []) !== 1) {
                return ['ok' => false, 'error' => count($hit['items'] ?? []) === 0
                    ? 'No product with that barcode/model'
                    : 'Barcode matches more than one product — pick the product first',
                    'items' => $hit['items'] ?? []];
            }
            $id = (int)$hit['items'][0]['id'];
        }
        if ($id <= 0) return ['ok' => false, 'error' => 'Missing product id or barcode'];
        $mode = in_array(($body['mode'] ?? 'set'), ['set', 'add', 'sub'], true) ? $body['mode'] : 'set';
        if (!isset($body['amount']) || !is_numeric($body['amount'])) {
            return ['ok' => false, 'error' => 'Enter a quantity'];
        }
        $amount = (float)$body['amount'];
        $cur = $db->Execute("SELECT products_id, products_model, products_quantity FROM "
            . TABLE_PRODUCTS . " WHERE products_id=$id LIMIT 1");
        if ($cur->EOF) return ['ok' => false, 'error' => "Product $id not found"];
        $oldQty = (float)$cur->fields['products_quantity'];
        if (isset($body['expected_qty']) && is_numeric($body['expected_qty'])
            && abs((float)$body['expected_qty'] - $oldQty) > 0.00001) {
            return ['ok' => false, 'error' => 'Quantity changed since scan (now '
                . $oldQty . ') — scan again to recount', 'quantity' => $oldQty];
        }
        $newQty = $mode === 'set' ? $amount : ($mode === 'add' ? $oldQty + $amount : $oldQty - $amount);
        if ($newQty < 0) $newQty = 0;
        $sets = ["products_quantity=" . $newQty];
        $inStore = !empty($body['in_store']);
        if ($inStore) {
            if ($this->columnExists(TABLE_PRODUCTS, 'Shipping')) $sets[] = "Shipping='Stock'";
            if ($this->columnExists(TABLE_PRODUCTS, 'ships_from_vendor')) $sets[] = "ships_from_vendor=0";
        }
        $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET " . implode(',', $sets)
            . ", products_last_modified=NOW() WHERE products_id=$id LIMIT 1");
        $this->clearDbCache();
        $this->log('inventory_qty', $cur->fields['products_model'] . " qty $oldQty -> $newQty ($mode $amount)"
            . ($inStore ? ' in-store' : ''));
        if ($this->tableExists('zenx_inventory_maintenance_audit')) {
            $db->Execute("INSERT INTO zenx_inventory_maintenance_audit
                (products_id, admin_id, action, old_values, new_values, date_added) VALUES ($id, 0, 'mobile_"
                . $mode . "', '" . zen_db_input(json_encode(['qty' => $oldQty])) . "', '"
                . zen_db_input(json_encode(['qty' => $newQty, 'in_store' => $inStore,
                    'token' => $this->authTokenName])) . "', NOW())");
        }
        $fresh = $this->inventoryLookup((string)$cur->fields['products_model']);
        $product = null;
        foreach ($fresh['items'] ?? [] as $it) if ((int)$it['id'] === $id) $product = $it;
        return ['ok' => true, 'id' => $id, 'model' => (string)$cur->fields['products_model'],
            'old_quantity' => $oldQty, 'quantity' => $newQty, 'mode' => $mode,
            'product' => $product];
    }

    /**
     * Cross-sell (XSell) pairs, searched by model/name/id on either side.
     * Exact model matches rank first. Never dumps the whole table:
     * capped at 1000 rows, and an empty query returns the first page
     * ordered by product model.
     */
    public function xsell(string $q, int $limit): array
    {
        global $db;
        $table = $this->tbl('TABLE_PRODUCTS_XSELL', 'products_xsell');
        if (!$this->tableExists($table)) {
            return ['items' => [], 'total' => 0, 'available' => false];
        }
        $q = trim($q);
        $limit = max(1, min(1000, $limit));
        $lang = $this->languageId();
        $where = '1=1';
        $order = 'p.products_model, x.sort_order, xp.products_model';
        if ($q !== '') {
            $like = '%' . zen_db_input(str_replace(['%', '_'], ['\\%', '\\_'], $q)) . '%';
            $exact = zen_db_input($q);
            $idQ = ctype_digit($q) ? (int)$q : 0;
            $where = "(p.products_model='$exact' OR xp.products_model='$exact'"
                . " OR p.products_model LIKE '$like' OR xp.products_model LIKE '$like'"
                . " OR pd.products_name LIKE '$like' OR xd.products_name LIKE '$like'"
                . " OR x.products_id=$idQ OR x.xsell_id=$idQ)";
            $order = "(p.products_model='$exact' OR xp.products_model='$exact') DESC,"
                . " (x.products_id=$idQ OR x.xsell_id=$idQ) DESC,"
                . " p.products_model, x.sort_order, xp.products_model";
        }
        $from = "$table x"
            . " LEFT JOIN " . TABLE_PRODUCTS . " p ON p.products_id=x.products_id"
            . " LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd"
            . " ON pd.products_id=x.products_id AND pd.language_id=$lang"
            . " LEFT JOIN " . TABLE_PRODUCTS . " xp ON xp.products_id=x.xsell_id"
            . " LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " xd"
            . " ON xd.products_id=x.xsell_id AND xd.language_id=$lang";
        $count = $db->Execute("SELECT COUNT(*) AS c FROM $from WHERE $where");
        $r = $db->Execute("SELECT x.ID AS id, x.products_id, x.xsell_id, x.sort_order,"
            . " COALESCE(p.products_model,'') AS product_model,"
            . " COALESCE(pd.products_name,'') AS product_name,"
            . " COALESCE(xp.products_model,'') AS xsell_model,"
            . " COALESCE(xd.products_name,'') AS xsell_name"
            . " FROM $from WHERE $where ORDER BY $order LIMIT $limit");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'],
            'products_id' => (int)$f['products_id'],
            'xsell_id' => (int)$f['xsell_id'],
            'sort_order' => (int)$f['sort_order'],
            'product_model' => (string)$f['product_model'],
            'product_name' => (string)$f['product_name'],
            'xsell_model' => (string)$f['xsell_model'],
            'xsell_name' => (string)$f['xsell_name'],
        ]);
        return ['items' => $items, 'total' => (int)$count->fields['c'], 'available' => true];
    }

    public function categories(): array
    {
        global $db;
        $r = $db->Execute("SELECT c.categories_id AS id, cd.categories_name AS name,
                c.parent_id, c.categories_status AS status, c.sort_order,
                COALESCE(c.categories_image,'') AS image
            FROM " . TABLE_CATEGORIES . " c
            LEFT JOIN " . TABLE_CATEGORIES_DESCRIPTION . " cd
                ON cd.categories_id=c.categories_id AND cd.language_id=" . $this->languageId() . "
            ORDER BY c.parent_id, c.sort_order, cd.categories_name");
        $byId = [];
        while (!$r->EOF) {
            $f = $r->fields;
            $byId[(int)$f['id']] = ['id' => (int)$f['id'], 'name' => (string)$f['name'],
                'parent_id' => (int)$f['parent_id'], 'status' => (int)$f['status'],
                'sort_order' => (int)$f['sort_order'], 'image' => (string)$f['image']];
            $r->MoveNext();
        }
        foreach ($byId as $id => $c) {
            $path = [$c['name']]; $p = $c['parent_id']; $guard = 0;
            while ($p > 0 && isset($byId[$p]) && $guard++ < 20) { array_unshift($path, $byId[$p]['name']); $p = $byId[$p]['parent_id']; }
            $byId[$id]['path'] = implode(' > ', $path);
        }
        return array_values($byId);
    }

    public function manufacturers(): array
    {
        global $db;
        $info = $this->tbl('TABLE_MANUFACTURERS_INFO', 'manufacturers_info');
        $join = $this->tableExists($info)
            ? "LEFT JOIN $info mi ON mi.manufacturers_id=m.manufacturers_id AND mi.languages_id=" . $this->languageId()
            : '';
        $url = $join !== '' ? "COALESCE(mi.manufacturers_url,'') AS url" : "'' AS url";
        $r = $db->Execute("SELECT m.manufacturers_id AS id, m.manufacturers_name AS name,
                COALESCE(m.manufacturers_image,'') AS image, $url
            FROM " . TABLE_MANUFACTURERS . " m $join
            ORDER BY m.manufacturers_name");
        return $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'name' => (string)$f['name'],
            'image' => (string)$f['image'], 'url' => (string)$f['url'],
        ]);
    }

    /**
     * Order ids (from $ids) whose payment was fully covered by store
     * credit. Zen Cart core records a credit-covered order with an
     * empty payment method, which order::create() defaults to
     * "Gift Certificate/Coupon" / GV/DC — even when the credit was
     * store credit (ot_zenx_store_credit / legacy ot_sc), not a gift
     * certificate. Those orders read "Store Credit" in the API.
     * Orders that also used a real gift certificate (ot_gv line)
     * keep the core label.
     */
    private function storeCreditCoveredIds(array $ids): array
    {
        global $db;
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) return [];
        $ot = $this->tbl('TABLE_ORDERS_TOTAL', 'orders_total');
        if (!$this->tableExists($ot)) return [];
        $in = implode(',', $ids);
        $r = $db->Execute("SELECT orders_id,
                SUM(class IN ('ot_zenx_store_credit','ot_sc') AND value > 0) AS sc,
                SUM(class = 'ot_gv' AND value > 0) AS gv
            FROM $ot WHERE orders_id IN ($in)
            GROUP BY orders_id HAVING sc > 0 AND gv = 0");
        $out = [];
        while (!$r->EOF) { $out[(int)$r->fields['orders_id']] = true; $r->MoveNext(); }
        return $out;
    }

    public function orders(int $limit): array
    {
        global $db;
        $limit = max(1, min(2000, $limit));
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $shipCol = $this->columnExists($orders, 'shipping_method') ? 'shipping_method' : 'shipping_module';
        $payCodeCol = $this->columnExists($orders, 'payment_module_code')
            ? 'o.payment_module_code' : "'' AS payment_module_code";
        $r = $db->Execute("SELECT o.orders_id AS id, o.customers_id, o.customers_name AS customer,
                o.customers_email_address AS email, o.date_purchased AS date,
                o.orders_status AS status_id, COALESCE(s.orders_status_name,'') AS status,
                o.payment_method, $payCodeCol, o.$shipCol AS shipping_method,
                o.order_total AS total, o.currency
            FROM $orders o
            LEFT JOIN " . TABLE_ORDERS_STATUS . " s
                ON s.orders_status_id=o.orders_status AND s.language_id=" . $this->languageId() . "
            ORDER BY o.orders_id DESC LIMIT $limit");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'customers_id' => (int)$f['customers_id'],
            'customer' => (string)$f['customer'], 'email' => (string)$f['email'],
            'date' => (string)$f['date'], 'status_id' => (int)$f['status_id'],
            'status' => (string)$f['status'],
            'payment_method' => (string)($f['payment_method'] ?? ''),
            'payment_module_code' => (string)($f['payment_module_code'] ?? ''),
            'shipping_method' => (string)($f['shipping_method'] ?? ''),
            'total' => (float)$f['total'], 'currency' => (string)$f['currency'],
        ]);
        $gvIds = [];
        foreach ($items as $it) {
            if ($it['payment_module_code'] === 'GV/DC'
                || $it['payment_method'] === 'Gift Certificate/Coupon') $gvIds[] = $it['id'];
        }
        if ($gvIds !== []) {
            $scCovered = $this->storeCreditCoveredIds($gvIds);
            foreach ($items as $i => $it) {
                if (isset($scCovered[$it['id']])) {
                    $items[$i]['payment_method'] = 'Store Credit';
                    $items[$i]['payment_module_code'] = 'ot_zenx_store_credit';
                }
            }
        }
        $sr = $db->Execute("SELECT orders_status_id AS id, orders_status_name AS name
            FROM " . TABLE_ORDERS_STATUS . " WHERE language_id=" . $this->languageId()
            . " ORDER BY orders_status_id");
        $statuses = $this->rows($sr, static fn(array $f): array =>
            ['id' => (int)$f['id'], 'name' => (string)$f['name']]);
        return ['items' => $items, 'statuses' => $statuses];
    }

    public function customers(int $limit): array
    {
        global $db;
        $limit = max(1, min(2000, $limit));
        // Never selects password or other credential columns.
        $ab = $this->tbl('TABLE_ADDRESS_BOOK', 'address_book');
        $abJoin = $this->tableExists($ab)
            ? " LEFT JOIN $ab ab ON ab.address_book_id=c.customers_default_address_id" : '';
        $abCols = $abJoin !== ''
            ? ", ab.entry_postcode AS postcode, ab.entry_city AS city, ab.entry_state AS state"
            : ", '' AS postcode, '' AS city, '' AS state";
        $r = $db->Execute("SELECT c.customers_id AS id, c.customers_firstname AS firstname,
                c.customers_lastname AS lastname, c.customers_email_address AS email,
                c.customers_telephone AS telephone,
                c.customers_newsletter AS newsletter,
                c.customers_group_pricing AS `group`,
                ci.customers_info_date_account_created AS created" . $abCols . "
            FROM " . TABLE_CUSTOMERS . " c
            LEFT JOIN " . TABLE_CUSTOMERS_INFO . " ci ON ci.customers_info_id=c.customers_id"
            . $abJoin . "
            ORDER BY c.customers_id DESC LIMIT $limit");
        return $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'firstname' => (string)$f['firstname'],
            'lastname' => (string)$f['lastname'], 'email' => (string)$f['email'],
            'telephone' => (string)$f['telephone'],
            'newsletter' => (int)$f['newsletter'], 'group' => (int)$f['group'],
            'created' => (string)($f['created'] ?? ''),
            'postcode' => (string)($f['postcode'] ?? ''),
            'city' => (string)($f['city'] ?? ''),
            'state' => (string)($f['state'] ?? ''),
        ]);
    }

    public function options(): array
    {
        global $db;
        $opts = $this->tbl('TABLE_PRODUCTS_OPTIONS', 'products_options');
        if (!$this->tableExists($opts)) return [];
        $types = $this->tbl('TABLE_PRODUCTS_OPTIONS_TYPES', 'products_options_types');
        $join = $this->tableExists($types)
            ? "LEFT JOIN $types t ON t.products_options_types_id=o.products_options_type" : '';
        $type = $join !== ''
            ? "COALESCE(t.products_options_types_name, o.products_options_type) AS type"
            : "o.products_options_type AS type";
        $r = $db->Execute("SELECT o.products_options_id AS id, o.products_options_name AS name,
                o.products_options_sort_order AS sort_order, $type
            FROM $opts o $join
            WHERE o.language_id=" . $this->languageId() . "
            ORDER BY o.products_options_sort_order, o.products_options_name");
        return $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'name' => (string)$f['name'],
            'sort_order' => (int)$f['sort_order'],
            'type' => is_numeric($f['type']) ? (int)$f['type'] : (string)$f['type'],
        ]);
    }

    public function optionValues(): array
    {
        global $db;
        $vals = $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES', 'products_options_values');
        if (!$this->tableExists($vals)) return [];
        $lang = $this->languageId();
        // A value can be linked to several options (or none); join the
        // link table so the grid can show which option(s) each value
        // belongs to — "- Please Choose -" alone says nothing.
        $link = $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES_TO_PRODUCTS_OPTIONS',
            'products_options_values_to_products_options');
        $opts = $this->tbl('TABLE_PRODUCTS_OPTIONS', 'products_options');
        if ($this->tableExists($link) && $this->tableExists($opts)) {
            $r = $db->Execute("SELECT v.products_options_values_id AS id,
                    v.products_options_values_name AS name,
                    v.products_options_values_sort_order AS sort_order,
                    MIN(o.products_options_id) AS option_id,
                    COUNT(DISTINCT o.products_options_id) AS option_count,
                    GROUP_CONCAT(DISTINCT o.products_options_name
                        ORDER BY o.products_options_name SEPARATOR ', ') AS option_name
                FROM $vals v
                LEFT JOIN $link l
                    ON l.products_options_values_id=v.products_options_values_id
                LEFT JOIN $opts o
                    ON o.products_options_id=l.products_options_id
                    AND o.language_id=$lang
                WHERE v.language_id=$lang
                GROUP BY v.products_options_values_id,
                    v.products_options_values_name,
                    v.products_options_values_sort_order
                ORDER BY v.products_options_values_sort_order,
                    v.products_options_values_name");
        } else {
            $r = $db->Execute("SELECT products_options_values_id AS id,
                    products_options_values_name AS name,
                    products_options_values_sort_order AS sort_order,
                    NULL AS option_id, 0 AS option_count, NULL AS option_name
                FROM $vals WHERE language_id=$lang
                ORDER BY products_options_values_sort_order, products_options_values_name");
        }
        return $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'name' => (string)$f['name'],
            'sort_order' => (int)$f['sort_order'],
            'option_id' => $f['option_id'] === null ? 0 : (int)$f['option_id'],
            'option_count' => (int)($f['option_count'] ?? 0),
            'option_name' => (string)($f['option_name'] ?? ''),
        ]);
    }

    /** Stock Zen Cart calls it products_options_sort_order on
     *  products_attributes; some forks renamed it. Null when neither. */
    private function attrSortCol(string $table): ?string
    {
        foreach (['products_options_sort_order', 'products_attributes_sort_order'] as $c) {
            if ($this->columnExists($table, $c)) return $c;
        }
        return null;
    }

    public function attributes(int $limit, int $offset): array
    {
        global $db;
        $limit = max(1, min(2000, $limit)); $offset = max(0, $offset);
        $attrs = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
        if (!$this->tableExists($attrs)) return ['total' => 0, 'items' => []];
        $count = $db->Execute("SELECT COUNT(*) AS c FROM $attrs");
        $lang = $this->languageId();
        $sortCol = $this->attrSortCol($attrs);
        $sortSel = $sortCol ? "a.$sortCol AS sort_order" : "0 AS sort_order";
        $sortBy = $sortCol ? "a.$sortCol, " : "";
        $r = $db->Execute("SELECT a.products_attributes_id AS id, a.products_id,
                COALESCE(p.products_model,'') AS model,
                COALESCE(o.products_options_name,'') AS `option`,
                COALESCE(v.products_options_values_name,'') AS `value`,
                a.options_values_price AS price, a.price_prefix AS prefix,
                a.products_attributes_weight AS weight,
                a.products_attributes_weight_prefix AS weight_prefix,
                $sortSel
            FROM $attrs a
            LEFT JOIN " . TABLE_PRODUCTS . " p ON p.products_id=a.products_id
            LEFT JOIN " . $this->tbl('TABLE_PRODUCTS_OPTIONS', 'products_options')
                . " o ON o.products_options_id=a.options_id AND o.language_id=$lang
            LEFT JOIN " . $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES', 'products_options_values')
                . " v ON v.products_options_values_id=a.options_values_id AND v.language_id=$lang
            ORDER BY a.products_id, {$sortBy}a.products_attributes_id
            LIMIT $limit OFFSET $offset");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'products_id' => (int)$f['products_id'],
            'model' => (string)$f['model'], 'option' => (string)$f['option'],
            'value' => (string)$f['value'], 'price' => (float)$f['price'],
            'prefix' => (string)$f['prefix'], 'weight' => (float)$f['weight'],
            'weight_prefix' => (string)$f['weight_prefix'],
            'sort_order' => (int)$f['sort_order'],
        ]);
        return ['total' => (int)$count->fields['c'], 'items' => $items];
    }

    /** One product's attribute rows (order-editor option selectors), so
     *  staff pick Color/Size/etc. instead of typing them in by hand —
     *  works without pulling every attribute in a 60k catalog first. */
    public function productAttributes(int $productId): array
    {
        global $db;
        if ($productId <= 0) return ['items' => []];
        $attrs = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
        if (!$this->tableExists($attrs)) return ['items' => []];
        $lang = $this->languageId();
        $sortCol = $this->attrSortCol($attrs);
        $sortSel = $sortCol ? "a.$sortCol AS sort_order" : "0 AS sort_order";
        $sortBy = $sortCol ? "a.$sortCol, " : "";
        $r = $db->Execute("SELECT a.products_attributes_id AS id, a.products_id,
                COALESCE(o.products_options_name,'') AS `option`,
                COALESCE(v.products_options_values_name,'') AS `value`,
                a.options_values_price AS price, a.price_prefix AS prefix,
                a.products_attributes_weight AS weight,
                a.products_attributes_weight_prefix AS weight_prefix,
                $sortSel
            FROM $attrs a
            LEFT JOIN " . $this->tbl('TABLE_PRODUCTS_OPTIONS', 'products_options')
                . " o ON o.products_options_id=a.options_id AND o.language_id=$lang
            LEFT JOIN " . $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES', 'products_options_values')
                . " v ON v.products_options_values_id=a.options_values_id AND v.language_id=$lang
            WHERE a.products_id=$productId
            ORDER BY {$sortBy}a.products_attributes_id");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'products_id' => (int)$f['products_id'],
            'option' => (string)$f['option'], 'value' => (string)$f['value'],
            'price' => (float)$f['price'], 'prefix' => (string)$f['prefix'],
            'weight' => (float)$f['weight'],
            'weight_prefix' => (string)$f['weight_prefix'],
            'sort_order' => (int)$f['sort_order'],
        ]);
        return ['items' => $items];
    }

    public function media(int $limit, int $offset): array
    {
        global $db;
        $limit = max(1, min(2000, $limit)); $offset = max(0, $offset);
        $count = $db->Execute("SELECT COUNT(*) AS c FROM " . TABLE_PRODUCTS);
        $r = $db->Execute("SELECT p.products_id AS id, p.products_model AS model,
                COALESCE(pd.products_name,'') AS name,
                COALESCE(p.products_image,'') AS image,
                COALESCE(m.manufacturers_name,'') AS manufacturer,
                p.products_status AS status
            FROM " . TABLE_PRODUCTS . " p
            LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
                ON pd.products_id=p.products_id AND pd.language_id=" . $this->languageId() . "
            LEFT JOIN " . TABLE_MANUFACTURERS . " m ON m.manufacturers_id=p.manufacturers_id
            ORDER BY p.products_id LIMIT $limit OFFSET $offset");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'model' => (string)$f['model'],
            'name' => (string)$f['name'], 'image' => (string)$f['image'],
            'manufacturer' => (string)$f['manufacturer'], 'status' => (int)$f['status'],
        ]);
        return ['total' => (int)$count->fields['c'], 'items' => $items];
    }

    public function coupons(): array
    {
        global $db;
        $coupons = $this->tbl('TABLE_COUPONS', 'coupons');
        if (!$this->tableExists($coupons)) return [];
        $desc = $this->tbl('TABLE_COUPONS_DESCRIPTION', 'coupons_description');
        $join = $this->tableExists($desc)
            ? "LEFT JOIN $desc cd ON cd.coupon_id=c.coupon_id AND cd.language_id=" . $this->languageId() : '';
        $name = $join !== '' ? "COALESCE(cd.coupon_name,'') AS name" : "'' AS name";
        $r = $db->Execute("SELECT c.coupon_id AS id, c.coupon_code AS code, $name,
                c.coupon_amount AS amount, c.coupon_type AS type,
                c.coupon_minimum_order AS minimum,
                c.uses_per_coupon, c.uses_per_user,
                c.coupon_start_date AS start_date, c.coupon_expire_date AS expire_date,
                c.coupon_active AS active,
                COALESCE(c.restrict_to_products,'') AS restrict_products,
                COALESCE(c.restrict_to_categories,'') AS restrict_categories
            FROM $coupons c $join ORDER BY c.coupon_id");
        return $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'code' => (string)$f['code'], 'name' => (string)$f['name'],
            'amount' => (float)$f['amount'], 'type' => (string)$f['type'],
            'minimum' => (float)$f['minimum'],
            'uses_per_coupon' => (int)$f['uses_per_coupon'],
            'uses_per_user' => (int)$f['uses_per_user'],
            'start_date' => (string)($f['start_date'] ?? ''),
            'expire_date' => (string)($f['expire_date'] ?? ''),
            'active' => strtoupper((string)$f['active']) === 'Y' ? 1 : 0,
            'restrict_products' => (string)$f['restrict_products'],
            'restrict_categories' => (string)$f['restrict_categories'],
        ]);
    }

    public function specials(): array
    {
        global $db;
        $specials = $this->tbl('TABLE_SPECIALS', 'specials');
        if (!$this->tableExists($specials)) return [];
        $r = $db->Execute("SELECT s.specials_id AS id, s.products_id,
                COALESCE(p.products_model,'') AS model,
                COALESCE(pd.products_name,'') AS name,
                s.specials_new_products_price AS price,
                s.expires_date, s.status
            FROM $specials s
            LEFT JOIN " . TABLE_PRODUCTS . " p ON p.products_id=s.products_id
            LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
                ON pd.products_id=s.products_id AND pd.language_id=" . $this->languageId() . "
            ORDER BY s.specials_id");
        return $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'products_id' => (int)$f['products_id'],
            'model' => (string)$f['model'], 'name' => (string)$f['name'],
            'price' => (float)$f['price'],
            'expires_date' => (string)($f['expires_date'] ?? ''),
            'status' => (int)$f['status'],
        ]);
    }

    public function featured(): array
    {
        global $db;
        $featured = $this->tbl('TABLE_FEATURED', 'featured');
        if (!$this->tableExists($featured)) return [];
        $r = $db->Execute("SELECT f.featured_id AS id, f.products_id,
                COALESCE(p.products_model,'') AS model,
                COALESCE(pd.products_name,'') AS name,
                f.expires_date, f.status
            FROM $featured f
            LEFT JOIN " . TABLE_PRODUCTS . " p ON p.products_id=f.products_id
            LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
                ON pd.products_id=f.products_id AND pd.language_id=" . $this->languageId() . "
            ORDER BY f.featured_id");
        return $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'products_id' => (int)$f['products_id'],
            'model' => (string)$f['model'], 'name' => (string)$f['name'],
            'expires_date' => (string)($f['expires_date'] ?? ''),
            'status' => (int)$f['status'],
        ]);
    }

    /** use_function/set_function select expressions ('' when absent). */
    private function configFunctionCols(): string
    {
        $use = $this->columnExists(TABLE_CONFIGURATION, 'use_function')
            ? "c.use_function AS use_function" : "'' AS use_function";
        $set = $this->columnExists(TABLE_CONFIGURATION, 'set_function')
            ? "c.set_function AS set_function" : "'' AS set_function";
        return $use . ', ' . $set;
    }

    /** One configuration row in API shape, sensitive values masked. */
    private function castConfig(array $f): array
    {
        $key = (string)$f['id'];
        $sensitive = self::isSensitiveConfigRow($key,
            (string)($f['use_function'] ?? ''),
            (string)($f['set_function'] ?? '')) ? 1 : 0;
        return ['id' => $key, 'title' => (string)$f['title'],
            'value' => $sensitive ? self::MASK : (string)($f['value'] ?? ''),
            'group' => (string)($f['group'] ?? ''),
            'description' => (string)($f['description'] ?? ''),
            'sensitive' => $sensitive];
    }

    public function configuration(): array
    {
        global $db;
        $fnCols = $this->configFunctionCols();
        $r = $db->Execute("SELECT c.configuration_key AS id,
                c.configuration_title AS title, c.configuration_value AS value,
                COALESCE(cg.configuration_group_title,'') AS `group`,
                c.configuration_description AS description, $fnCols
            FROM " . TABLE_CONFIGURATION . " c
            LEFT JOIN " . TABLE_CONFIGURATION_GROUP
                . " cg ON cg.configuration_group_id=c.configuration_group_id
            ORDER BY cg.sort_order, c.configuration_group_id, c.sort_order, c.configuration_id");
        $items = $this->rows($r, fn(array $f): array => $this->castConfig($f));
        $gr = $db->Execute("SELECT configuration_group_id AS id,
                configuration_group_title AS title
            FROM " . TABLE_CONFIGURATION_GROUP . " ORDER BY sort_order, configuration_group_id");
        $groups = $this->rows($gr, static fn(array $f): array =>
            ['id' => (int)$f['id'], 'title' => (string)$f['title']]);
        return ['items' => $items, 'groups' => $groups];
    }

    public function modules(string $type): array
    {
        global $db;
        $map = ['shipping' => 'MODULE_SHIPPING', 'payment' => 'MODULE_PAYMENT',
            'order_total' => 'MODULE_ORDER_TOTAL'];
        if (!isset($map[$type])) {
            throw new InvalidArgumentException('type must be shipping, payment or order_total');
        }
        $prefix = $map[$type];
        $installed = [];
        $r = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key='" . $prefix . "_INSTALLED' LIMIT 1");
        if (!$r->EOF) {
            $installed = array_values(array_filter(array_map('trim',
                explode(';', (string)$r->fields['configuration_value']))));
        }
        $like = str_replace('_', '\\_', $prefix) . '\\_%';
        $fnCols = $this->configFunctionCols();
        $r = $db->Execute("SELECT c.configuration_key AS id,
                c.configuration_title AS title, c.configuration_value AS value,
                COALESCE(cg.configuration_group_title,'') AS `group`,
                c.configuration_description AS description, $fnCols
            FROM " . TABLE_CONFIGURATION . " c
            LEFT JOIN " . TABLE_CONFIGURATION_GROUP
                . " cg ON cg.configuration_group_id=c.configuration_group_id
            WHERE c.configuration_key LIKE '" . zen_db_input($like) . "'
            ORDER BY c.configuration_key, c.sort_order, c.configuration_id");
        $items = $this->rows($r, fn(array $f): array => $this->castConfig($f));
        return ['installed' => $installed, 'items' => $items];
    }

    public function zones(): array
    {
        global $db;
        $geo = $this->tbl('TABLE_GEO_ZONES', 'geo_zones');
        if (!$this->tableExists($geo)) return ['items' => [], 'detail' => []];
        $r = $db->Execute("SELECT geo_zone_id AS id, geo_zone_name AS name,
                geo_zone_description AS description
            FROM $geo ORDER BY geo_zone_name");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'name' => (string)$f['name'],
            'description' => (string)($f['description'] ?? ''),
        ]);
        $detail = [];
        $map = $this->tbl('TABLE_ZONES_TO_GEO_ZONES', 'zones_to_geo_zones');
        if ($this->tableExists($map)) {
            $r = $db->Execute("SELECT association_id AS id, zone_country_id,
                    zone_id, geo_zone_id FROM $map ORDER BY geo_zone_id, association_id LIMIT 2000");
            $detail = $this->rows($r, static fn(array $f): array => [
                'id' => (int)$f['id'], 'zone_country_id' => (int)$f['zone_country_id'],
                'zone_id' => (int)$f['zone_id'], 'geo_zone_id' => (int)$f['geo_zone_id'],
            ]);
        }
        return ['items' => $items, 'detail' => $detail];
    }

    public function reports(): array
    {
        global $db;
        $one = static function (string $sql) use ($db): array {
            $r = $db->Execute($sql);
            return $r->EOF ? [] : $r->fields;
        };
        $p = $one("SELECT COUNT(*) AS total,
                SUM(products_status=1) AS active,
                COALESCE(SUM(CASE WHEN products_status=1 THEN products_quantity ELSE 0 END),0) AS units,
                COALESCE(SUM(CASE WHEN products_status=1 THEN products_quantity*products_price ELSE 0 END),0) AS value,
                SUM(products_status=1 AND products_quantity<=5) AS low,
                SUM(products_status=1 AND products_quantity<=0) AS out_of_stock
            FROM " . TABLE_PRODUCTS);
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $o = $one("SELECT COUNT(*) AS total, COALESCE(SUM(order_total),0) AS revenue,
                SUM(DATE(date_purchased)=CURDATE()) AS today_orders,
                COALESCE(SUM(CASE WHEN DATE(date_purchased)=CURDATE() THEN order_total ELSE 0 END),0) AS today_revenue,
                SUM(date_purchased >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)) AS d30_orders,
                COALESCE(SUM(CASE WHEN date_purchased >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) THEN order_total ELSE 0 END),0) AS d30_revenue
            FROM $orders");
        $cats = $one("SELECT COUNT(*) AS c FROM " . TABLE_CATEGORIES);
        $custs = $one("SELECT COUNT(*) AS c FROM " . TABLE_CUSTOMERS);
        $summary = [
            'products_total' => (int)($p['total'] ?? 0),
            'products_active' => (int)($p['active'] ?? 0),
            'categories_total' => (int)($cats['c'] ?? 0),
            'customers_total' => (int)($custs['c'] ?? 0),
            'orders_total' => (int)($o['total'] ?? 0),
            'revenue_total' => (float)($o['revenue'] ?? 0),
            'orders_today' => (int)($o['today_orders'] ?? 0),
            'revenue_today' => (float)($o['today_revenue'] ?? 0),
            'orders_30d' => (int)($o['d30_orders'] ?? 0),
            'revenue_30d' => (float)($o['d30_revenue'] ?? 0),
            'inventory_units' => (int)($p['units'] ?? 0),
            'inventory_value' => (float)($p['value'] ?? 0),
            'low_stock_count' => (int)($p['low'] ?? 0),
            'out_of_stock_count' => (int)($p['out_of_stock'] ?? 0),
        ];

        // Sales by day, last 30 days including today, gaps filled with 0.
        $r = $db->Execute("SELECT DATE(date_purchased) AS d, COUNT(*) AS orders,
                COALESCE(SUM(order_total),0) AS total
            FROM $orders
            WHERE date_purchased >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
            GROUP BY DATE(date_purchased)");
        $byDay = [];
        while (!$r->EOF) { $byDay[(string)$r->fields['d']] = $r->fields; $r->MoveNext(); }
        $salesByDay = [];
        for ($i = 29; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i days"));
            $salesByDay[] = ['date' => $d,
                'orders' => (int)($byDay[$d]['orders'] ?? 0),
                'total' => (float)($byDay[$d]['total'] ?? 0)];
        }

        // Sales by month, last 12 months including current, gaps filled.
        $r = $db->Execute("SELECT DATE_FORMAT(date_purchased,'%Y-%m') AS m,
                COUNT(*) AS orders, COALESCE(SUM(order_total),0) AS total
            FROM $orders
            WHERE date_purchased >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 11 MONTH), '%Y-%m-01')
            GROUP BY DATE_FORMAT(date_purchased,'%Y-%m')");
        $byMonth = [];
        while (!$r->EOF) { $byMonth[(string)$r->fields['m']] = $r->fields; $r->MoveNext(); }
        $salesByMonth = [];
        for ($i = 11; $i >= 0; $i--) {
            $m = date('Y-m', strtotime("first day of -$i months"));
            $salesByMonth[] = ['month' => $m,
                'orders' => (int)($byMonth[$m]['orders'] ?? 0),
                'total' => (float)($byMonth[$m]['total'] ?? 0)];
        }

        $topProducts = [];
        $op = $this->tbl('TABLE_ORDERS_PRODUCTS', 'orders_products');
        if ($this->tableExists($op)) {
            $r = $db->Execute("SELECT products_id AS id,
                    MAX(products_model) AS model, MAX(products_name) AS name,
                    SUM(products_quantity) AS qty,
                    COALESCE(SUM(final_price*products_quantity),0) AS revenue
                FROM $op GROUP BY products_id ORDER BY qty DESC LIMIT 25");
            $topProducts = $this->rows($r, static fn(array $f): array => [
                'id' => (int)$f['id'], 'model' => (string)$f['model'],
                'name' => (string)$f['name'], 'qty' => (int)$f['qty'],
                'revenue' => (float)$f['revenue'],
            ]);
        }

        $r = $db->Execute("SELECT p.products_id AS id, p.products_model AS model,
                COALESCE(pd.products_name,'') AS name,
                p.products_quantity AS quantity, p.products_price AS price
            FROM " . TABLE_PRODUCTS . " p
            LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
                ON pd.products_id=p.products_id AND pd.language_id=" . $this->languageId() . "
            WHERE p.products_status=1 AND p.products_quantity<=5
            ORDER BY p.products_quantity, p.products_id LIMIT 100");
        $lowStock = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'model' => (string)$f['model'],
            'name' => (string)$f['name'], 'quantity' => (int)$f['quantity'],
            'price' => (float)$f['price'],
        ]);

        $r = $db->Execute("SELECT COALESCE(s.orders_status_name,'') AS status,
                COUNT(*) AS orders, COALESCE(SUM(o.order_total),0) AS total
            FROM $orders o
            LEFT JOIN " . TABLE_ORDERS_STATUS . " s
                ON s.orders_status_id=o.orders_status AND s.language_id=" . $this->languageId() . "
            GROUP BY o.orders_status, s.orders_status_name ORDER BY orders DESC");
        $byStatus = $this->rows($r, static fn(array $f): array => [
            'status' => (string)$f['status'], 'orders' => (int)$f['orders'],
            'total' => (float)$f['total'],
        ]);

        $r = $db->Execute("SELECT customers_id AS id,
                MAX(customers_name) AS name, MAX(customers_email_address) AS email,
                COUNT(*) AS orders, COALESCE(SUM(order_total),0) AS total
            FROM $orders WHERE customers_id>0
            GROUP BY customers_id ORDER BY total DESC LIMIT 25");
        $topCustomers = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'name' => (string)$f['name'],
            'email' => (string)$f['email'], 'orders' => (int)$f['orders'],
            'total' => (float)$f['total'],
        ]);

        $r = $db->Execute("SELECT c.categories_id AS id,
                COALESCE(cd.categories_name,'') AS name,
                COUNT(DISTINCT p2c.products_id) AS products
            FROM " . TABLE_CATEGORIES . " c
            LEFT JOIN " . TABLE_CATEGORIES_DESCRIPTION . " cd
                ON cd.categories_id=c.categories_id AND cd.language_id=" . $this->languageId() . "
            LEFT JOIN " . TABLE_PRODUCTS_TO_CATEGORIES . " p2c
                ON p2c.categories_id=c.categories_id
            GROUP BY c.categories_id ORDER BY cd.categories_name");
        $categoryCounts = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'name' => (string)$f['name'],
            'products' => (int)$f['products'],
        ]);

        return ['summary' => $summary, 'sales_by_day' => $salesByDay,
            'sales_by_month' => $salesByMonth, 'top_products' => $topProducts,
            'low_stock' => $lowStock, 'orders_by_status' => $byStatus,
            'top_customers' => $topCustomers, 'category_counts' => $categoryCounts];
    }

    // ------------------------------------------------------------------
    // POST writes
    // ------------------------------------------------------------------

    /** Bulk product update. Whitelisted fields only; returns [updated, errors]. */
    // ------------------------------------------------------------------
    // All product database fields (v3.1.0)
    // Schema-discovered: every column of products, products_description
    // and meta_tags_products_description (when present), including custom
    // columns added by other zenX plugins. Primary keys are shown but
    // never writable — changing products_id would orphan every related
    // row. Everything else is editable, type-checked against the column.
    // ------------------------------------------------------------------

    /** Tables whose columns make up "all product fields": [table, hasLanguage]. */
    private function productFieldTables(): array
    {
        $tables = [
            [TABLE_PRODUCTS, false],
            [TABLE_PRODUCTS_DESCRIPTION, true],
        ];
        $meta = $this->tbl('TABLE_META_TAGS_PRODUCTS_DESCRIPTION', 'meta_tags_products_description');
        if ($this->tableExists($meta)) $tables[] = [$meta, true];
        return $tables;
    }

    /** Full column metadata for a table: name => [type,null,key,default,extra]. */
    private function tableColumns(string $table): array
    {
        global $db;
        $cols = [];
        $r = $db->Execute("SHOW COLUMNS FROM `" . str_replace('`', '', $table) . "`");
        while (!$r->EOF) {
            $f = $r->fields;
            $cols[(string)$f['Field']] = [
                'type' => (string)$f['Type'],
                'null' => strtoupper((string)$f['Null']) === 'YES',
                'key' => (string)($f['Key'] ?? ''),
                'default' => $f['Default'] ?? null,
                'extra' => (string)($f['Extra'] ?? ''),
            ];
            $r->MoveNext();
        }
        return $cols;
    }

    public function productFields(int $id): array
    {
        global $db;
        if ($id <= 0) throw new InvalidArgumentException('product id required');
        $exists = $db->Execute("SELECT products_id FROM " . TABLE_PRODUCTS . " WHERE products_id=$id LIMIT 1");
        if ($exists->EOF) throw new InvalidArgumentException("Product $id not found");
        $lang = $this->languageId();
        $out = [];
        foreach ($this->productFieldTables() as [$table, $hasLang]) {
            $where = "products_id=$id" . ($hasLang ? " AND language_id=$lang" : '');
            $r = $db->Execute("SELECT * FROM `$table` WHERE $where LIMIT 1");
            $row = $r->EOF ? [] : $r->fields;
            $fields = [];
            foreach ($this->tableColumns($table) as $name => $meta) {
                $fields[] = [
                    'table' => $table, 'column' => $name,
                    'type' => $meta['type'], 'null' => $meta['null'],
                    'key' => $meta['key'], 'default' => $meta['default'],
                    'extra' => $meta['extra'],
                    'value' => array_key_exists($name, $row) ? $row[$name] : null,
                    'editable' => !in_array($name, ['products_id', 'language_id'], true),
                ];
            }
            $out[] = ['table' => $table, 'row_exists' => !$r->EOF, 'fields' => $fields];
        }
        return ['id' => $id, 'language_id' => $lang, 'tables' => $out];
    }

    /** SQL literal for a value, coerced/validated against the column type. */
    private function fieldLiteral(array $meta, $value, string $column): string
    {
        if ($value === null) {
            if (!$meta['null']) throw new InvalidArgumentException("$column cannot be NULL");
            return 'NULL';
        }
        $type = strtolower($meta['type']);
        if (preg_match('/^(tinyint|smallint|mediumint|int|bigint)/', $type)) {
            if (!is_numeric($value)) throw new InvalidArgumentException("$column must be a whole number");
            return (string)(int)$value;
        }
        if (preg_match('/^(decimal|numeric|float|double|real)/', $type)) {
            if (!is_numeric($value)) throw new InvalidArgumentException("$column must be a number");
            return (string)(float)$value;
        }
        $v = (string)$value;
        if (str_starts_with($type, 'datetime') || str_starts_with($type, 'timestamp')) {
            if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}([ ]\d{2}:\d{2}(:\d{2})?)?$/', $v))
                throw new InvalidArgumentException("$column must be YYYY-MM-DD HH:MM:SS");
            if ($v === '' && $meta['null']) return 'NULL';
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $v .= ' 00:00:00';
        } elseif (str_starts_with($type, 'date')) {
            if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v))
                throw new InvalidArgumentException("$column must be YYYY-MM-DD");
            if ($v === '' && $meta['null']) return 'NULL';
        } elseif (preg_match('/^(enum|set)\((.*)\)$/', $type, $m)) {
            $allowed = array_map(static fn($x) => trim($x, "'"), explode(',', $m[2]));
            if (!in_array($v, $allowed, true))
                throw new InvalidArgumentException("$column must be one of: " . implode(', ', $allowed));
        }
        return "'" . zen_db_input($v) . "'";
    }

    /**
     * Write all-fields edits: [{table, column, value}, ...] for one product.
     * Only the product tables and their real columns are accepted.
     */
    public function updateProductFields(int $id, array $fields): array
    {
        global $db;
        if ($id <= 0) throw new InvalidArgumentException('product id required');
        if (count($fields) > 500) throw new InvalidArgumentException('Too many fields in one push');
        $exists = $db->Execute("SELECT products_id FROM " . TABLE_PRODUCTS . " WHERE products_id=$id LIMIT 1");
        if ($exists->EOF) throw new InvalidArgumentException("Product $id not found");
        $lang = $this->languageId();
        $allowed = [];
        foreach ($this->productFieldTables() as [$table, $hasLang]) {
            $allowed[$table] = ['hasLang' => $hasLang, 'columns' => $this->tableColumns($table)];
        }
        $setsByTable = []; $changed = [];
        foreach ($fields as $f) {
            $table = (string)($f['table'] ?? ''); $column = (string)($f['column'] ?? '');
            if (!isset($allowed[$table])) throw new InvalidArgumentException("Table $table is not a product table");
            if (!isset($allowed[$table]['columns'][$column]))
                throw new InvalidArgumentException("Column $table.$column does not exist");
            if (in_array($column, ['products_id', 'language_id'], true))
                throw new InvalidArgumentException("$column is a primary key and cannot be changed");
            $lit = $this->fieldLiteral($allowed[$table]['columns'][$column], $f['value'] ?? null, $column);
            $setsByTable[$table][] = "`$column`=$lit";
            $changed[] = "$table.$column";
        }
        foreach ($setsByTable as $table => $sets) {
            $hasLang = $allowed[$table]['hasLang'];
            $where = "products_id=$id" . ($hasLang ? " AND language_id=$lang" : '');
            $r = $db->Execute("SELECT products_id FROM `$table` WHERE $where LIMIT 1");
            if ($r->EOF && $hasLang) {
                // No description/meta row yet for this language: create it.
                $db->Execute("INSERT INTO `$table` (products_id, language_id) VALUES ($id, $lang)");
            }
            $db->Execute("UPDATE `$table` SET " . implode(', ', $sets) . " WHERE $where");
        }
        if (in_array(TABLE_PRODUCTS . '.products_price', $changed, true)
            || in_array(TABLE_PRODUCTS . '.products_priced_by_attribute', $changed, true)
            || in_array(TABLE_PRODUCTS . '.products_price_sorter', $changed, true)) {
            $this->refreshPriceSorter($id);
        }
        // Keep last-modified honest unless the user set it explicitly.
        if (!in_array(TABLE_PRODUCTS . '.products_last_modified', $changed, true)
            && isset($allowed[TABLE_PRODUCTS]['columns']['products_last_modified'])) {
            $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET products_last_modified=NOW() WHERE products_id=$id");
        }
        $this->clearDbCache();
        $this->log('product_fields_update', "product $id: " . implode(', ', $changed));
        return ['ok' => true, 'id' => $id, 'updated' => count($changed), 'fields' => $changed];
    }

    public function bulkProducts(array $items): array
    {
        global $db;
        $updated = 0; $errors = [];
        foreach (array_slice($items, 0, self::MAX_ITEMS) as $it) {
            $id = (int)($it['id'] ?? 0);
            if ($id <= 0) { $errors[] = 'Missing product id'; continue; }
            $exists = $db->Execute("SELECT products_id FROM " . TABLE_PRODUCTS . " WHERE products_id=$id LIMIT 1");
            if ($exists->EOF) { $errors[] = "Product $id not found"; continue; }
            $sets = [];
            if (isset($it['model'])) $sets[] = "products_model='" . zen_db_input(substr((string)$it['model'], 0, 64)) . "'";
            if (isset($it['barcode']) && $this->columnExists(TABLE_PRODUCTS, 'products_barcode')) $sets[] = "products_barcode='" . zen_db_input(substr(trim((string)$it['barcode']), 0, 128)) . "'";
            if (isset($it['price'])) $sets[] = "products_price=" . max(0, (float)$it['price']);
            if (isset($it['quantity'])) $sets[] = "products_quantity=" . (int)$it['quantity'];
            if (isset($it['weight'])) $sets[] = "products_weight=" . max(0, (float)$it['weight']);
            if (isset($it['status'])) $sets[] = "products_status=" . ((int)$it['status'] ? 1 : 0);
            if (isset($it['image'])) $sets[] = "products_image='" . zen_db_input((string)$it['image']) . "'";
            if (isset($it['manufacturer_id'])) $sets[] = "manufacturers_id=" . max(0, (int)$it['manufacturer_id']);
            if ($sets) {
                $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET " . implode(',', $sets)
                    . ", products_last_modified=NOW() WHERE products_id=$id");
                if (isset($it['price'])) $this->refreshPriceSorter($id);
            }
            if (isset($it['name']) && trim((string)$it['name']) !== '') {
                $db->Execute("UPDATE " . TABLE_PRODUCTS_DESCRIPTION . " SET products_name='"
                    . zen_db_input(substr(trim((string)$it['name']), 0, 255)) . "' WHERE products_id=$id AND language_id="
                    . $this->languageId());
            }
            if (isset($it['categories'])) {
                $cats = array_filter(array_map('intval', explode('|', (string)$it['categories'])));
                if ($cats) {
                    $db->Execute("DELETE FROM " . TABLE_PRODUCTS_TO_CATEGORIES . " WHERE products_id=$id");
                    foreach (array_unique($cats) as $cid) {
                        $db->Execute("INSERT IGNORE INTO " . TABLE_PRODUCTS_TO_CATEGORIES
                            . " (products_id, categories_id) VALUES ($id, $cid)");
                    }
                    $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET master_categories_id="
                        . (int)reset($cats) . " WHERE products_id=$id");
                }
            }
            $updated++;
        }
        if ($updated) {
            $this->clearDbCache();
            $this->log('bulk_products', $updated . ' products updated');
        }
        return [$updated, $errors];
    }

    /** SQL literal for a whitelisted field type. Throws on invalid input. */
    private function sqlValue(string $type, $value): string
    {
        if ($type === 'int') return (string)(int)$value;
        if ($type === 'bool') return ((int)$value ? '1' : '0');
        if ($type === 'float') return sprintf('%.4F', (float)$value);
        if ($type === 'yn') return "'" . ((int)$value ? 'Y' : 'N') . "'";
        if ($type === 'prefix') {
            $v = (string)$value;
            if (!in_array($v, ['+', '-', ''], true)) throw new InvalidArgumentException("Invalid prefix '$v'");
            return "'" . zen_db_input($v) . "'";
        }
        if ($type === 'coupontype') {
            $v = strtoupper((string)$value);
            if (!in_array($v, ['P', 'F', 'S'], true)) throw new InvalidArgumentException("Invalid coupon type '$v'");
            return "'" . $v . "'";
        }
        if ($type === 'date') {
            $v = trim((string)$value);
            if ($v === '' || str_starts_with($v, '0000') || str_starts_with($v, '0001')) {
                return "'0001-01-01 00:00:00'";
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $v)
                || strtotime($v) === false) {
                throw new InvalidArgumentException("Invalid date '$v'");
            }
            if (strlen($v) === 10) $v .= ' 00:00:00';
            elseif (strlen($v) === 16) $v .= ':00';
            return "'" . $v . "'";
        }
        if (str_starts_with($type, 'string:')) {
            $max = (int)substr($type, 7);
            return "'" . zen_db_input(substr((string)$value, 0, $max)) . "'";
        }
        return "'" . zen_db_input((string)$value) . "'";
    }

    private function exists(string $table, string $pk, int $id, string $extraWhere = ''): bool
    {
        global $db;
        $r = $db->Execute("SELECT $pk FROM $table WHERE $pk=$id $extraWhere LIMIT 1");
        return !$r->EOF;
    }

    /**
     * Apply whitelisted fields from $item to one row.
     * $spec: apiField => [column, type]. Returns true if an UPDATE ran.
     */
    private function applyFields(string $table, string $pk, int $id, array $item,
                                 array $spec, string $extraWhere = ''): bool
    {
        global $db;
        $sets = [];
        foreach ($spec as $field => [$column, $type]) {
            if (array_key_exists($field, $item)) {
                $sets[] = "$column=" . $this->sqlValue($type, $item[$field]);
            }
        }
        if (!$sets) return false;
        $db->Execute("UPDATE $table SET " . implode(',', $sets)
            . " WHERE $pk=$id $extraWhere");
        return true;
    }

    /** Upsert a per-language description value (name/url). */
    private function upsertLangValue(string $table, string $pk, int $id,
                                     string $langColumn, string $valueColumn, string $value): void
    {
        global $db;
        if (!$this->tableExists($table)) return;
        $lang = $this->languageId();
        if ($this->exists($table, $pk, $id, "AND $langColumn=$lang")) {
            $db->Execute("UPDATE $table SET $valueColumn='" . zen_db_input($value)
                . "' WHERE $pk=$id AND $langColumn=$lang");
        } else {
            $db->Execute("INSERT INTO $table ($pk, $langColumn, $valueColumn) VALUES ($id, $lang, '"
                . zen_db_input($value) . "')");
        }
    }

    /**
     * Generic whitelisted update. $items capped at 500.
     * Returns ['ok'=>bool,'updated'=>int,'errors'=>string[]].
     */
    public function update(string $dataset, array $items): array
    {
        global $db;
        $lang = $this->languageId();
        $updated = 0; $errors = [];
        $catalog = !in_array($dataset, ['orders', 'customers'], true);

        foreach (array_slice($items, 0, self::MAX_ITEMS) as $it) {
            if (!is_array($it)) { $errors[] = 'Item is not an object'; continue; }
            try {
                switch ($dataset) {
                    case 'configuration':
                        $key = trim((string)($it['id'] ?? ''));
                        if ($key === '') throw new InvalidArgumentException('Missing configuration key');
                        if (self::isSensitiveKey($key)) {
                            throw new InvalidArgumentException("Configuration key $key is sensitive and cannot be edited via the API");
                        }
                        if (!array_key_exists('value', $it)) throw new InvalidArgumentException("No value for $key");
                        $fnCols = str_replace('c.', '', $this->configFunctionCols());
                        $r = $db->Execute("SELECT configuration_id, $fnCols FROM "
                            . TABLE_CONFIGURATION
                            . " WHERE configuration_key='" . zen_db_input($key) . "' LIMIT 1");
                        if ($r->EOF) throw new InvalidArgumentException("Configuration key $key not found");
                        if (self::isSensitiveConfigRow($key,
                                (string)($r->fields['use_function'] ?? ''),
                                (string)($r->fields['set_function'] ?? ''))) {
                            throw new InvalidArgumentException("Configuration key $key is sensitive and cannot be edited via the API");
                        }
                        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='"
                            . zen_db_input((string)$it['value']) . "' WHERE configuration_key='"
                            . zen_db_input($key) . "'");
                        break;

                    case 'orders':
                        $id = (int)($it['id'] ?? 0);
                        $orders = $this->tbl('TABLE_ORDERS', 'orders');
                        $r = $db->Execute("SELECT orders_status FROM $orders WHERE orders_id=$id LIMIT 1");
                        if ($id <= 0 || $r->EOF) throw new InvalidArgumentException("Order $id not found");
                        $statusId = (int)$r->fields['orders_status'];
                        if (isset($it['status_id'])) {
                            $statusId = (int)$it['status_id'];
                            if (!$this->exists(TABLE_ORDERS_STATUS, 'orders_status_id', $statusId, "AND language_id=$lang")) {
                                throw new InvalidArgumentException("Order status $statusId not found");
                            }
                            $db->Execute("UPDATE $orders SET orders_status=$statusId,"
                                . " last_modified=NOW() WHERE orders_id=$id");
                        }
                        if (isset($it['comment']) && trim((string)$it['comment']) !== '') {
                            $history = $this->tbl('TABLE_ORDERS_STATUS_HISTORY', 'orders_status_history');
                            $db->Execute("INSERT INTO $history"
                                . " (orders_id, orders_status_id, date_added, customer_notified, comments)"
                                . " VALUES ($id, $statusId, NOW(), 0, '"
                                . zen_db_input((string)$it['comment']) . "')");
                        }
                        if (!isset($it['status_id']) && !isset($it['comment'])) {
                            throw new InvalidArgumentException("Order $id: nothing to update");
                        }
                        break;

                    case 'categories':
                        $id = (int)($it['id'] ?? 0);
                        if ($id <= 0 || !$this->exists(TABLE_CATEGORIES, 'categories_id', $id)) {
                            throw new InvalidArgumentException("Category $id not found");
                        }
                        if (isset($it['parent_id']) && (int)$it['parent_id'] === $id) {
                            throw new InvalidArgumentException("Category $id cannot be its own parent");
                        }
                        $this->applyFields(TABLE_CATEGORIES, 'categories_id', $id, $it, [
                            'status' => ['categories_status', 'bool'],
                            'sort_order' => ['sort_order', 'int'],
                            'parent_id' => ['parent_id', 'int'],
                            'image' => ['categories_image', 'string:255'],
                        ]);
                        if (isset($it['name'])) {
                            $this->upsertLangValue(TABLE_CATEGORIES_DESCRIPTION, 'categories_id', $id,
                                'language_id', 'categories_name', substr(trim((string)$it['name']), 0, 255));
                        }
                        $db->Execute("UPDATE " . TABLE_CATEGORIES
                            . " SET last_modified=NOW() WHERE categories_id=$id");
                        break;

                    case 'manufacturers':
                        $id = (int)($it['id'] ?? 0);
                        if ($id <= 0 || !$this->exists(TABLE_MANUFACTURERS, 'manufacturers_id', $id)) {
                            throw new InvalidArgumentException("Manufacturer $id not found");
                        }
                        $this->applyFields(TABLE_MANUFACTURERS, 'manufacturers_id', $id, $it, [
                            'name' => ['manufacturers_name', 'string:255'],
                            'image' => ['manufacturers_image', 'string:255'],
                        ]);
                        if (isset($it['url'])) {
                            $this->upsertLangValue(
                                $this->tbl('TABLE_MANUFACTURERS_INFO', 'manufacturers_info'),
                                'manufacturers_id', $id, 'languages_id', 'manufacturers_url',
                                substr(trim((string)$it['url']), 0, 255));
                        }
                        break;

                    case 'options':
                        $id = (int)($it['id'] ?? 0);
                        $table = $this->tbl('TABLE_PRODUCTS_OPTIONS', 'products_options');
                        if ($id <= 0 || !$this->tableExists($table)
                            || !$this->exists($table, 'products_options_id', $id, "AND language_id=$lang")) {
                            throw new InvalidArgumentException("Option $id not found");
                        }
                        $this->applyFields($table, 'products_options_id', $id, $it, [
                            'name' => ['products_options_name', 'string:255'],
                            'sort_order' => ['products_options_sort_order', 'int'],
                        ], "AND language_id=$lang");
                        break;

                    case 'option_values':
                        $id = (int)($it['id'] ?? 0);
                        $table = $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES', 'products_options_values');
                        if ($id <= 0 || !$this->tableExists($table)
                            || !$this->exists($table, 'products_options_values_id', $id, "AND language_id=$lang")) {
                            throw new InvalidArgumentException("Option value $id not found");
                        }
                        $this->applyFields($table, 'products_options_values_id', $id, $it, [
                            'name' => ['products_options_values_name', 'string:255'],
                            'sort_order' => ['products_options_values_sort_order', 'int'],
                        ], "AND language_id=$lang");
                        break;

                    case 'attributes':
                        $id = (int)($it['id'] ?? 0);
                        $table = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
                        if ($id <= 0 || !$this->tableExists($table)
                            || !$this->exists($table, 'products_attributes_id', $id)) {
                            throw new InvalidArgumentException("Attribute $id not found");
                        }
                        $attrSpec = [
                            'price' => ['options_values_price', 'float'],
                            'prefix' => ['price_prefix', 'prefix'],
                            'weight' => ['products_attributes_weight', 'float'],
                            'weight_prefix' => ['products_attributes_weight_prefix', 'prefix'],
                        ];
                        $attrSort = $this->attrSortCol($table);
                        if ($attrSort) $attrSpec['sort_order'] = [$attrSort, 'int'];
                        $this->applyFields($table, 'products_attributes_id', $id, $it, $attrSpec);
                        if (isset($it['price']) || isset($it['prefix'])) {
                            $ar = $db->Execute("SELECT products_id FROM $table"
                                . " WHERE products_attributes_id=$id LIMIT 1");
                            if (!$ar->EOF) $this->refreshPriceSorter((int)$ar->fields['products_id']);
                        }
                        break;

                    case 'media':
                        $id = (int)($it['id'] ?? 0);
                        if ($id <= 0 || !$this->exists(TABLE_PRODUCTS, 'products_id', $id)) {
                            throw new InvalidArgumentException("Product $id not found");
                        }
                        if (!isset($it['image'])) throw new InvalidArgumentException("Product $id: no image given");
                        $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET products_image='"
                            . zen_db_input((string)$it['image'])
                            . "', products_last_modified=NOW() WHERE products_id=$id");
                        break;

                    case 'coupons':
                        $id = (int)($it['id'] ?? 0);
                        $table = $this->tbl('TABLE_COUPONS', 'coupons');
                        if ($id <= 0 || !$this->tableExists($table)
                            || !$this->exists($table, 'coupon_id', $id)) {
                            throw new InvalidArgumentException("Coupon $id not found");
                        }
                        $this->applyFields($table, 'coupon_id', $id, $it, [
                            'code' => ['coupon_code', 'string:32'],
                            'amount' => ['coupon_amount', 'float'],
                            'type' => ['coupon_type', 'coupontype'],
                            'minimum' => ['coupon_minimum_order', 'float'],
                            'uses_per_coupon' => ['uses_per_coupon', 'int'],
                            'uses_per_user' => ['uses_per_user', 'int'],
                            'start_date' => ['coupon_start_date', 'date'],
                            'expire_date' => ['coupon_expire_date', 'date'],
                            'active' => ['coupon_active', 'yn'],
                            'restrict_products' => ['restrict_to_products', 'string:255'],
                            'restrict_categories' => ['restrict_to_categories', 'string:255'],
                        ]);
                        if (isset($it['name'])) {
                            $this->upsertLangValue(
                                $this->tbl('TABLE_COUPONS_DESCRIPTION', 'coupons_description'),
                                'coupon_id', $id, 'language_id', 'coupon_name',
                                substr(trim((string)$it['name']), 0, 255));
                        }
                        break;

                    case 'specials':
                        $id = (int)($it['id'] ?? 0);
                        $table = $this->tbl('TABLE_SPECIALS', 'specials');
                        if ($id <= 0 || !$this->tableExists($table)
                            || !$this->exists($table, 'specials_id', $id)) {
                            throw new InvalidArgumentException("Special $id not found");
                        }
                        $this->applyFields($table, 'specials_id', $id, $it, [
                            'price' => ['specials_new_products_price', 'float'],
                            'expires_date' => ['expires_date', 'date'],
                            'status' => ['status', 'bool'],
                        ]);
                        $db->Execute("UPDATE $table SET specials_last_modified=NOW() WHERE specials_id=$id");
                        $sr = $db->Execute("SELECT products_id FROM $table WHERE specials_id=$id LIMIT 1");
                        if (!$sr->EOF) $this->refreshPriceSorter((int)$sr->fields['products_id']);
                        break;

                    case 'featured':
                        $id = (int)($it['id'] ?? 0);
                        $table = $this->tbl('TABLE_FEATURED', 'featured');
                        if ($id <= 0 || !$this->tableExists($table)
                            || !$this->exists($table, 'featured_id', $id)) {
                            throw new InvalidArgumentException("Featured $id not found");
                        }
                        $this->applyFields($table, 'featured_id', $id, $it, [
                            'expires_date' => ['expires_date', 'date'],
                            'status' => ['status', 'bool'],
                        ]);
                        $db->Execute("UPDATE $table SET featured_last_modified=NOW() WHERE featured_id=$id");
                        break;

                    case 'customers':
                        $id = (int)($it['id'] ?? 0);
                        if ($id <= 0 || !$this->exists(TABLE_CUSTOMERS, 'customers_id', $id)) {
                            throw new InvalidArgumentException("Customer $id not found");
                        }
                        if (isset($it['email'])) {
                            $email = trim((string)$it['email']);
                            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                                throw new InvalidArgumentException("Invalid customer email '$email'");
                            }
                            $dup = $db->Execute("SELECT customers_id FROM " . TABLE_CUSTOMERS
                                . " WHERE customers_email_address='" . zen_db_input($email)
                                . "' AND customers_id<>$id LIMIT 1");
                            if (!$dup->EOF) {
                                throw new InvalidArgumentException("Another customer already uses email $email");
                            }
                        }
                        $this->applyFields(TABLE_CUSTOMERS, 'customers_id', $id, $it, [
                            'firstname' => ['customers_firstname', 'string:255'],
                            'lastname' => ['customers_lastname', 'string:255'],
                            'telephone' => ['customers_telephone', 'string:32'],
                            'newsletter' => ['customers_newsletter', 'bool'],
                            'email' => ['customers_email_address', 'string:255'],
                            'group' => ['customers_group_pricing', 'int'],
                            'fax' => ['customers_fax', 'string:32'],
                        ]);
                        break;

                    case 'xsell':
                        $id = (int)($it['id'] ?? 0);
                        $table = $this->tbl('TABLE_PRODUCTS_XSELL', 'products_xsell');
                        if ($id <= 0 || !$this->tableExists($table)
                            || !$this->exists($table, 'ID', $id)) {
                            throw new InvalidArgumentException("XSell pair $id not found");
                        }
                        $this->applyFields($table, 'ID', $id, $it, [
                            'sort_order' => ['sort_order', 'int'],
                        ]);
                        break;

                    case 'salemakers':
                    case 'currencies':
                    case 'languages':
                    case 'tax_rates':
                    case 'geo_zones':
                        $this->updateGenericDataset($dataset, $it);
                        if ($dataset === 'salemakers') $this->refreshAllPriceSorters();
                        break;

                    default:
                        throw new InvalidArgumentException("Unknown update dataset '$dataset'");
                }
                $updated++;
            } catch (InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
                if (str_starts_with($e->getMessage(), 'Unknown update dataset')) break;
            }
        }
        if ($updated) {
            if ($catalog) $this->clearDbCache();
            $this->log('update_' . $dataset, $updated . ' updated'
                . ($errors ? ', ' . count($errors) . ' errors' : ''));
        }
        return ['ok' => $errors === [], 'updated' => $updated, 'errors' => $errors];
    }

    /** Next id for option/value tables (ids shared across languages, not auto-increment). */
    private function nextId(string $table, string $pk): int
    {
        global $db;
        $r = $db->Execute("SELECT COALESCE(MAX($pk),0)+1 AS nxt FROM $table");
        return (int)$r->fields['nxt'];
    }

    /**
     * Create one record. Returns ['ok'=>true,'id'=>int].
     * Throws InvalidArgumentException on bad input.
     */
    public function create(string $dataset, array $item): array
    {
        global $db;
        $lang = $this->languageId();
        $id = 0;
        switch ($dataset) {
            case 'coupons':
                $table = $this->tbl('TABLE_COUPONS', 'coupons');
                if (!$this->tableExists($table)) throw new InvalidArgumentException('Coupons table not found');
                $code = trim((string)($item['code'] ?? ''));
                if ($code === '') throw new InvalidArgumentException('Coupon code is required');
                $cols = [
                    'coupon_type' => $this->sqlValue('coupontype', $item['type'] ?? 'F'),
                    'coupon_code' => $this->sqlValue('string:32', $code),
                    'coupon_amount' => $this->sqlValue('float', $item['amount'] ?? 0),
                    'coupon_minimum_order' => $this->sqlValue('float', $item['minimum'] ?? 0),
                    'coupon_start_date' => isset($item['start_date'])
                        ? $this->sqlValue('date', $item['start_date']) : 'NOW()',
                    'coupon_expire_date' => isset($item['expire_date'])
                        ? $this->sqlValue('date', $item['expire_date'])
                        : 'DATE_ADD(NOW(), INTERVAL 1 YEAR)',
                    'uses_per_coupon' => $this->sqlValue('int', $item['uses_per_coupon'] ?? 0),
                    'uses_per_user' => $this->sqlValue('int', $item['uses_per_user'] ?? 0),
                    'restrict_to_products' => $this->sqlValue('string:255', $item['restrict_products'] ?? ''),
                    'restrict_to_categories' => $this->sqlValue('string:255', $item['restrict_categories'] ?? ''),
                    'coupon_active' => $this->sqlValue('yn', $item['active'] ?? 1),
                    'date_created' => 'NOW()',
                ];
                $db->Execute("INSERT INTO $table (" . implode(',', array_keys($cols))
                    . ") VALUES (" . implode(',', array_values($cols)) . ")");
                $id = (int)$db->Insert_ID();
                if (isset($item['name'])) {
                    $this->upsertLangValue(
                        $this->tbl('TABLE_COUPONS_DESCRIPTION', 'coupons_description'),
                        'coupon_id', $id, 'language_id', 'coupon_name',
                        substr(trim((string)$item['name']), 0, 255));
                }
                break;

            case 'options':
                $table = $this->tbl('TABLE_PRODUCTS_OPTIONS', 'products_options');
                if (!$this->tableExists($table)) throw new InvalidArgumentException('Options table not found');
                $name = trim((string)($item['name'] ?? ''));
                if ($name === '') throw new InvalidArgumentException('Option name is required');
                $id = $this->nextId($table, 'products_options_id');
                $db->Execute("INSERT INTO $table (products_options_id, language_id,"
                    . " products_options_name, products_options_sort_order, products_options_type)"
                    . " VALUES ($id, $lang, '" . zen_db_input(substr($name, 0, 255)) . "', "
                    . (int)($item['sort_order'] ?? 0) . ", " . (int)($item['type'] ?? 0) . ")");
                break;

            case 'option_values':
                $table = $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES', 'products_options_values');
                if (!$this->tableExists($table)) throw new InvalidArgumentException('Option values table not found');
                $name = trim((string)($item['name'] ?? ''));
                if ($name === '') throw new InvalidArgumentException('Option value name is required');
                $id = $this->nextId($table, 'products_options_values_id');
                $db->Execute("INSERT INTO $table (products_options_values_id, language_id,"
                    . " products_options_values_name, products_options_values_sort_order)"
                    . " VALUES ($id, $lang, '" . zen_db_input(substr($name, 0, 255)) . "', "
                    . (int)($item['sort_order'] ?? 0) . ")");
                break;

            case 'specials':
                $table = $this->tbl('TABLE_SPECIALS', 'specials');
                if (!$this->tableExists($table)) throw new InvalidArgumentException('Specials table not found');
                $pid = (int)($item['products_id'] ?? 0);
                if ($pid <= 0 || !$this->exists(TABLE_PRODUCTS, 'products_id', $pid)) {
                    throw new InvalidArgumentException("Product $pid not found");
                }
                if ($this->exists($table, 'products_id', $pid)) {
                    throw new InvalidArgumentException("Product $pid already has a special; update it instead");
                }
                $db->Execute("INSERT INTO $table (products_id, specials_new_products_price,"
                    . " specials_date_added, expires_date, status) VALUES ($pid, "
                    . $this->sqlValue('float', $item['price'] ?? 0) . ", NOW(), "
                    . $this->sqlValue('date', $item['expires_date'] ?? '') . ", "
                    . $this->sqlValue('bool', $item['status'] ?? 1) . ")");
                $id = (int)$db->Insert_ID();
                $this->refreshPriceSorter($pid);
                break;

            case 'featured':
                $table = $this->tbl('TABLE_FEATURED', 'featured');
                if (!$this->tableExists($table)) throw new InvalidArgumentException('Featured table not found');
                $pid = (int)($item['products_id'] ?? 0);
                if ($pid <= 0 || !$this->exists(TABLE_PRODUCTS, 'products_id', $pid)) {
                    throw new InvalidArgumentException("Product $pid not found");
                }
                if ($this->exists($table, 'products_id', $pid)) {
                    throw new InvalidArgumentException("Product $pid is already featured; update it instead");
                }
                $db->Execute("INSERT INTO $table (products_id, featured_date_added,"
                    . " expires_date, status) VALUES ($pid, NOW(), "
                    . $this->sqlValue('date', $item['expires_date'] ?? '') . ", "
                    . $this->sqlValue('bool', $item['status'] ?? 1) . ")");
                $id = (int)$db->Insert_ID();
                break;

            case 'categories':
                $name = trim((string)($item['name'] ?? ''));
                if ($name === '') throw new InvalidArgumentException('Category name is required');
                $parent = max(0, (int)($item['parent_id'] ?? 0));
                if ($parent > 0 && !$this->exists(TABLE_CATEGORIES, 'categories_id', $parent)) {
                    throw new InvalidArgumentException("Parent category $parent not found");
                }
                $db->Execute("INSERT INTO " . TABLE_CATEGORIES
                    . " (categories_image, parent_id, sort_order, date_added, last_modified, categories_status)"
                    . " VALUES ('" . zen_db_input((string)($item['image'] ?? '')) . "', $parent, "
                    . (int)($item['sort_order'] ?? 0) . ", NOW(), NOW(), "
                    . $this->sqlValue('bool', $item['status'] ?? 1) . ")");
                $id = (int)$db->Insert_ID();
                $db->Execute("INSERT INTO " . TABLE_CATEGORIES_DESCRIPTION
                    . " (categories_id, language_id, categories_name) VALUES ($id, $lang, '"
                    . zen_db_input(substr($name, 0, 255)) . "')");
                break;

            case 'manufacturers':
                $name = trim((string)($item['name'] ?? ''));
                if ($name === '') throw new InvalidArgumentException('Manufacturer name is required');
                $db->Execute("INSERT INTO " . TABLE_MANUFACTURERS
                    . " (manufacturers_name, manufacturers_image, date_added, last_modified)"
                    . " VALUES ('" . zen_db_input(substr($name, 0, 255)) . "', '"
                    . zen_db_input((string)($item['image'] ?? '')) . "', NOW(), NOW())");
                $id = (int)$db->Insert_ID();
                $this->upsertLangValue(
                    $this->tbl('TABLE_MANUFACTURERS_INFO', 'manufacturers_info'),
                    'manufacturers_id', $id, 'languages_id', 'manufacturers_url',
                    substr(trim((string)($item['url'] ?? '')), 0, 255));
                break;

            case 'xsell':
                $table = $this->tbl('TABLE_PRODUCTS_XSELL', 'products_xsell');
                if (!$this->tableExists($table)) {
                    throw new InvalidArgumentException('XSell table not found — install the Cross Sell (XSell) plugin on the store first');
                }
                $pid = (int)($item['products_id'] ?? 0);
                $xid = (int)($item['xsell_id'] ?? 0);
                if ($pid <= 0 || !$this->exists(TABLE_PRODUCTS, 'products_id', $pid)) {
                    throw new InvalidArgumentException("Product $pid not found");
                }
                if ($xid <= 0 || !$this->exists(TABLE_PRODUCTS, 'products_id', $xid)) {
                    throw new InvalidArgumentException("Cross-sell product $xid not found");
                }
                if ($pid === $xid) {
                    throw new InvalidArgumentException('A product cannot cross-sell itself');
                }
                $sort = (int)($item['sort_order'] ?? 0);
                $pairExists = function (int $a, int $b) use ($table): bool {
                    return $this->exists($table, 'products_id', $a, "AND xsell_id=$b");
                };
                if ($pairExists($pid, $xid)) {
                    throw new InvalidArgumentException('That cross-sell pair already exists');
                }
                global $db;
                $db->Execute("INSERT INTO $table (products_id, xsell_id, sort_order)"
                    . " VALUES ($pid, $xid, $sort)");
                $id = (int)$db->Insert_ID();
                if (!empty($item['reciprocal']) && !$pairExists($xid, $pid)) {
                    $db->Execute("INSERT INTO $table (products_id, xsell_id, sort_order)"
                        . " VALUES ($xid, $pid, $sort)");
                }
                break;

            case 'salemakers':
            case 'currencies':
            case 'languages':
            case 'tax_rates':
            case 'geo_zones':
            case 'customers':
                $id = $this->createGenericDataset($dataset, $item);
                if ($dataset === 'salemakers') $this->refreshAllPriceSorters();
                break;

            default:
                throw new InvalidArgumentException("Unknown create dataset '$dataset'");
        }
        $this->clearDbCache();
        $this->log('create_' . $dataset, 'id ' . $id);
        return ['ok' => true, 'id' => $id];
    }

    /**
     * Delete records by id (capped at 500).
     * Returns ['ok'=>bool,'deleted'=>int,'errors'=>string[]].
     */
    public function delete(string $dataset, array $ids): array
    {
        global $db;
        $deleted = 0; $errors = [];
        $attrs = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
        $link = $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES_TO_PRODUCTS_OPTIONS',
            'products_options_values_to_products_options');
        foreach (array_slice($ids, 0, self::MAX_ITEMS) as $rawId) {
            $id = (int)$rawId;
            if ($id <= 0) { $errors[] = 'Missing id'; continue; }
            try {
                switch ($dataset) {
                    case 'coupons':
                        $table = $this->tbl('TABLE_COUPONS', 'coupons');
                        if (!$this->tableExists($table) || !$this->exists($table, 'coupon_id', $id)) {
                            throw new InvalidArgumentException("Coupon $id not found");
                        }
                        $desc = $this->tbl('TABLE_COUPONS_DESCRIPTION', 'coupons_description');
                        if ($this->tableExists($desc)) $db->Execute("DELETE FROM $desc WHERE coupon_id=$id");
                        $db->Execute("DELETE FROM $table WHERE coupon_id=$id");
                        break;
                    case 'specials':
                        $table = $this->tbl('TABLE_SPECIALS', 'specials');
                        if (!$this->tableExists($table) || !$this->exists($table, 'specials_id', $id)) {
                            throw new InvalidArgumentException("Special $id not found");
                        }
                        $sr = $db->Execute("SELECT products_id FROM $table WHERE specials_id=$id LIMIT 1");
                        $db->Execute("DELETE FROM $table WHERE specials_id=$id");
                        if (!$sr->EOF) $this->refreshPriceSorter((int)$sr->fields['products_id']);
                        break;
                    case 'featured':
                        $table = $this->tbl('TABLE_FEATURED', 'featured');
                        if (!$this->tableExists($table) || !$this->exists($table, 'featured_id', $id)) {
                            throw new InvalidArgumentException("Featured $id not found");
                        }
                        $db->Execute("DELETE FROM $table WHERE featured_id=$id");
                        break;
                    case 'option_values':
                        $table = $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES', 'products_options_values');
                        if (!$this->tableExists($table)
                            || !$this->exists($table, 'products_options_values_id', $id)) {
                            throw new InvalidArgumentException("Option value $id not found");
                        }
                        if ($this->tableExists($attrs)
                            && $this->exists($attrs, 'options_values_id', $id)) {
                            throw new InvalidArgumentException("Option value $id is used by product attributes and cannot be deleted");
                        }
                        if ($this->tableExists($link)) {
                            $db->Execute("DELETE FROM $link WHERE products_options_values_id=$id");
                        }
                        $db->Execute("DELETE FROM $table WHERE products_options_values_id=$id");
                        break;
                    case 'options':
                        $table = $this->tbl('TABLE_PRODUCTS_OPTIONS', 'products_options');
                        if (!$this->tableExists($table)
                            || !$this->exists($table, 'products_options_id', $id)) {
                            throw new InvalidArgumentException("Option $id not found");
                        }
                        if ($this->tableExists($attrs)
                            && $this->exists($attrs, 'options_id', $id)) {
                            throw new InvalidArgumentException("Option $id is used by product attributes and cannot be deleted");
                        }
                        if ($this->tableExists($link)) {
                            $db->Execute("DELETE FROM $link WHERE products_options_id=$id");
                        }
                        $db->Execute("DELETE FROM $table WHERE products_options_id=$id");
                        break;
                    case 'attributes':
                        $table = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
                        if (!$this->tableExists($table)
                            || !$this->exists($table, 'products_attributes_id', $id)) {
                            throw new InvalidArgumentException("Attribute $id not found");
                        }
                        $db->Execute("DELETE FROM $table WHERE products_attributes_id=$id");
                        break;
                    case 'manufacturers':
                        if (!$this->exists(TABLE_MANUFACTURERS, 'manufacturers_id', $id)) {
                            throw new InvalidArgumentException("Manufacturer $id not found");
                        }
                        if ($this->exists(TABLE_PRODUCTS, 'manufacturers_id', $id)) {
                            throw new InvalidArgumentException("Manufacturer $id still has products — reassign them first");
                        }
                        $info = $this->tbl('TABLE_MANUFACTURERS_INFO', 'manufacturers_info');
                        if ($this->tableExists($info)) $db->Execute("DELETE FROM $info WHERE manufacturers_id=$id");
                        $db->Execute("DELETE FROM " . TABLE_MANUFACTURERS . " WHERE manufacturers_id=$id");
                        break;
                    case 'xsell':
                        $table = $this->tbl('TABLE_PRODUCTS_XSELL', 'products_xsell');
                        if (!$this->tableExists($table) || !$this->exists($table, 'ID', $id)) {
                            throw new InvalidArgumentException("XSell pair $id not found");
                        }
                        $db->Execute("DELETE FROM $table WHERE ID=$id");
                        break;
                    case 'salemakers':
                    case 'currencies':
                    case 'languages':
                    case 'tax_rates':
                    case 'geo_zones':
                        // These five used to fall through into the
                        // categories case below and delete a category
                        // with the same id. They have their own handler.
                        $this->deleteGenericDataset($dataset, $id);
                        if ($dataset === 'salemakers') $this->refreshAllPriceSorters();
                        break;
                    case 'categories':
                        if (!$this->exists(TABLE_CATEGORIES, 'categories_id', $id)) {
                            throw new InvalidArgumentException("Category $id not found");
                        }
                        if ($this->exists(TABLE_CATEGORIES, 'parent_id', $id)) {
                            throw new InvalidArgumentException("Category $id has subcategories — delete or move them first");
                        }
                        if ($this->exists(TABLE_PRODUCTS_TO_CATEGORIES, 'categories_id', $id)) {
                            throw new InvalidArgumentException("Category $id has products — move them out first");
                        }
                        $db->Execute("DELETE FROM " . TABLE_CATEGORIES_DESCRIPTION . " WHERE categories_id=$id");
                        $meta = $this->tbl('TABLE_METATAGS_CATEGORIES_DESCRIPTION', 'meta_tags_categories_description');
                        if ($this->tableExists($meta)) $db->Execute("DELETE FROM $meta WHERE categories_id=$id");
                        $db->Execute("DELETE FROM " . TABLE_CATEGORIES . " WHERE categories_id=$id");
                        break;
                    case 'customers':
                        $this->deleteGenericDataset($dataset, $id);
                        break;

                    default:
                        throw new InvalidArgumentException("Unknown delete dataset '$dataset'");
                }
                $deleted++;
            } catch (InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
                if (str_starts_with($e->getMessage(), 'Unknown delete dataset')) break;
            }
        }
        if ($deleted) {
            $this->clearDbCache();
            $this->log('delete_' . $dataset, $deleted . ' deleted'
                . ($errors ? ', ' . count($errors) . ' errors' : ''));
        }
        return ['ok' => $errors === [], 'deleted' => $deleted, 'errors' => $errors];
    }

    // ------------------------------------------------------------------
    // Installed-plugin detection (v3)
    // ------------------------------------------------------------------

    /**
     * zenX-authored plugin? Pure helper (unit-testable). Legacy jns/Jns
     * prefixes count too: pre-rename zenX modules (e.g. the
     * jns_house_credit payment module) are still zenX, not core.
     */
    public static function isZenxPlugin(string $id, string $name, string $author): bool
    {
        foreach ([$id, $name] as $v) {
            if (preg_match('/^(zenx|jns)/i', trim($v))) return true;
            if (preg_match('/\b(zenx|jns)\b/i', $v)) return true;
        }
        return (bool)preg_match('/(zenx|jns)/i', $author);
    }

    /**
     * Classify an installed shipping/payment/order-total module code as
     * 'zenX', 'core-module' or 'third-party'. Only stock Zen Cart module
     * codes are core; anything else in MODULE_*_INSTALLED is NOT core
     * just for being installed there. Order: zenx_/jns_ code prefix (or
     * _zenx_/_jns_ infix, e.g. ot_zenx_store_credit) = zenX; explicit
     * known-core list = core; a module file shipped inside an
     * encapsulated plugin folder takes that plugin's side (zenX plugin
     * folder = zenX, any other = third-party, e.g. jns_house_credit in
     * ZenxStoreCreditRewards, ot_insurance in ZenxShipping, paypalr in
     * PayPalRestful); everything else = third-party.
     */
    public static function classifyModule(string $code, string $kind): string
    {
        $code = strtolower(preg_replace('/\.php$/i', '', trim($code)));
        if (preg_match('/(^|_)(zenx|jns)(_|$)/', $code)
            || preg_match('/^(zenx|jns)[a-z]/', $code)) {
            return 'zenX';
        }
        $core = [
            'shipping' => ['flat', 'freeoptions', 'freeshipper', 'item',
                'perweightunit', 'storepickup', 'table', 'ups', 'usps', 'zones'],
            'payment' => ['authorizenet', 'authorizenet_aim',
                'authorizenet_echeck', 'cod', 'freecharger', 'linkpoint_api',
                'moneyorder', 'paypal', 'paypalwpp', 'paypaldp', 'square'],
            'order_total' => ['ot_cod_fee', 'ot_coupon', 'ot_group_pricing',
                'ot_gv', 'ot_loworderfee', 'ot_shipping', 'ot_subtotal',
                'ot_tax', 'ot_total'],
        ];
        if (in_array($code, $core[$kind] ?? [], true)) return 'core-module';
        if (defined('DIR_FS_CATALOG')) {
            $hits = glob(DIR_FS_CATALOG . 'zc_plugins/*/v*/catalog/includes/modules/'
                . $kind . '/' . $code . '.php') ?: [];
            foreach ($hits as $hit) {
                $plugin = basename(dirname($hit, 6));
                return preg_match('/^(zenx|jns)/i', $plugin) ? 'zenX' : 'third-party';
            }
        }
        return 'third-party';
    }

    /**
     * Friendly display name for a module code: ot_coupon -> Coupon,
     * jns_house_credit -> zenX House Credit (admin label only; the
     * customer-facing module title is untouched).
     */
    public static function moduleDisplayName(string $code, string $type): string
    {
        $name = strtolower(preg_replace('/\.php$/i', '', trim($code)));
        $name = preg_replace('/^ot_/', '', $name);
        $name = preg_replace('/^(zenx|jns)_?/', '', $name);
        $name = ucwords(str_replace(['_', '-'], ' ', $name));
        if ($type === 'zenX' && !preg_match('/^zenx\b/i', $name)) {
            $name = 'zenX ' . $name;
        }
        return $name;
    }

    private function anyTableExists(array $candidates): bool
    {
        foreach (array_unique($candidates) as $t) {
            if ($this->tableExists($t)) return true;
        }
        return false;
    }

    /** Configuration key present? (existence only, never the value). */
    private function configKeyExists(string $key): bool
    {
        global $db;
        if (!isset($db)) return false;
        $r = $db->Execute("SELECT configuration_key FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . zen_db_input($key) . "' LIMIT 1");
        return !$r->EOF;
    }

    /**
     * Known zenX feature probes. Table names verified against local zenX
     * source; both prefixed and unprefixed forms are checked where the
     * originating plugin's prefixing was ambiguous.
     */
    public function features(): array
    {
        return [
            'zen_books' => $this->anyTableExists(
                [DB_PREFIX . 'zenx_checks_bank_accounts', 'zenx_checks_bank_accounts']),
            'floorum' => $this->tableExists(DB_PREFIX . 'zenx_floorum_boards'),
            'forum_pro' => $this->tableExists(DB_PREFIX . 'zenx_forum_pro_plans'),
            'house_credit' => $this->anyTableExists(
                [DB_PREFIX . 'zenx_house_credit_accounts', 'zenx_house_credit_accounts']),
            'abandoned_cart' => $this->anyTableExists(
                [DB_PREFIX . 'zenx_abandoned_cart_reminders', 'zenx_abandoned_cart_reminders']),
            'adhesive_expiry' => $this->tableExists(DB_PREFIX . 'zenx_adhesive_expiry_batches'),
            'order_payments' => $this->anyTableExists(
                [DB_PREFIX . 'zenx_order_payments_settings', 'zenx_order_payments_settings']),
            // Zen Books-connected plugins (v3.4.13): standalone plugins
            // that surface inside Zen Books when installed.
            'check_composer' => $this->anyTableExists(
                [DB_PREFIX . 'zenx_check_composer_settings', 'zenx_check_composer_settings']),
            'melio_payouts' => $this->anyTableExists(
                [DB_PREFIX . 'zenx_melio_settings', 'zenx_melio_settings']),
            'recurring_bills' => $this->anyTableExists(
                [DB_PREFIX . 'zenx_recurring_bills', 'zenx_recurring_bills']),
            'payment_fee' => $this->configKeyExists(
                'MODULE_ORDER_TOTAL_ZENX_PAYMENT_FEE_STATUS'),
            'store_manager_version' => self::VERSION,
            'capabilities' => self::capabilities(),
        ];
    }

    /**
     * Installed plugins/modules for the Connect screen.
     * Sources: plugin_control (SELECT *, columns mapped defensively),
     * MODULE_*_INSTALLED configuration lists (classified zenX / core /
     * third-party by classifyModule(), deduped against plugin_control
     * by code), plus 'detected' rows for known
     * zenX features found by table probe but absent from plugin_control.
     * Never returns configuration values other than installed-module
     * code lists, and never any secret.
     */
    public function plugins(): array
    {
        global $db;
        $items = [];
        $seenCodes = [];
        $norm = static fn(string $s): string =>
            strtolower((string)preg_replace('/[^a-z0-9]/i', '', $s));

        $pc = $this->tbl('TABLE_PLUGIN_CONTROL', 'plugin_control');
        if ($this->tableExists($pc)) {
            $r = $db->Execute("SELECT * FROM $pc");
            while (!$r->EOF) {
                $f = $r->fields;
                $id = (string)($f['unique_key'] ?? $f['code'] ?? $f['plugin_id'] ?? $f['name'] ?? '');
                $name = (string)($f['name'] ?? $id);
                $version = (string)($f['version'] ?? $f['installed_version']
                    ?? $f['plugin_version'] ?? '');
                $author = (string)($f['author'] ?? '');
                $rawStatus = $f['status'] ?? $f['enabled'] ?? $f['active'] ?? 1;
                $status = in_array($rawStatus, [1, '1', true, 'enabled', 'active', 'Y', 'y'], true) ? 1 : 0;
                if ($id !== '') {
                    $items[] = [
                        'id' => $id, 'name' => $name, 'version' => $version,
                        'status' => $status,
                        'type' => self::isZenxPlugin($id, $name, $author) ? 'zenX' : 'third-party',
                        'source' => 'plugin_control',
                        'author' => $author,
                        'description' => (string)($f['description'] ?? ''),
                    ];
                    $seenCodes[$norm($id)] = true;
                    $seenCodes[$norm($name)] = true;
                }
                $r->MoveNext();
            }
        }

        foreach (['shipping' => 'MODULE_SHIPPING_INSTALLED',
                  'payment' => 'MODULE_PAYMENT_INSTALLED',
                  'order_total' => 'MODULE_ORDER_TOTAL_INSTALLED'] as $source => $key) {
            $r = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_key='" . $key . "' LIMIT 1");
            if ($r->EOF) continue;
            foreach (array_filter(array_map('trim',
                    explode(';', (string)$r->fields['configuration_value']))) as $code) {
                $code = preg_replace('/\.php$/i', '', $code);
                if (isset($seenCodes[$norm($code)])) continue;
                // De-dupe a zenX order-total module against its plugin
                // row: ot_zenx_payment_fee == ZenxPaymentFee plugin.
                $alias = $norm(preg_replace('/^ot_/', '', $code));
                if (isset($seenCodes[$alias])
                    || isset($seenCodes['zenx' . $alias])) continue;
                $type = self::classifyModule($code, $source);
                $items[] = [
                    'id' => $code,
                    'name' => self::moduleDisplayName($code, $type),
                    'version' => '', 'status' => 1, 'type' => $type,
                    'source' => $source, 'author' => '', 'description' => '',
                ];
                $seenCodes[$norm($code)] = true;
            }
        }

        $features = $this->features();
        $detected = [
            'zen_books' => ['ZenxChecks', 'Zen Books', ['zenxchecks', 'jnschecks', 'zenbooks', 'checks']], // legacy id dual-detected
            'floorum' => ['ZenxFloorum', 'zenX Floorum', ['floorum']],
            'forum_pro' => ['ZenxForumPro', 'zenX Forum Pro', ['forumpro']],
            'house_credit' => ['ZenxHouseCredit', 'zenX House Credit', ['housecredit']],
            'abandoned_cart' => ['ZenxAbandonedCart', 'zenX Abandoned Cart', ['abandonedcart']],
            'adhesive_expiry' => ['ZenxAdhesiveExpiry', 'zenX Adhesive Expiry', ['adhesiveexpiry', 'expiry']],
            'order_payments' => ['ZenxOrderPayments', 'zenX Order Payments', ['orderpayments']],
            'check_composer' => ['ZenxCheckComposer', 'zenX Check Composer', ['checkcomposer']],
            'melio_payouts' => ['ZenxMelio', 'zenX Melio Payouts', ['melio']],
            'recurring_bills' => ['ZenxRecurringBills', 'zenX Recurring Bills', ['recurringbills']],
            'payment_fee' => ['ZenxPaymentFee', 'zenX Payment Fee', ['zenxpaymentfee', 'otzenxpaymentfee']],
        ];
        foreach ($detected as $feature => [$id, $name, $tokens]) {
            if (empty($features[$feature])) continue;
            $found = false;
            foreach ($items as $it) {
                $hay = $norm($it['id']) . '|' . $norm($it['name']);
                foreach ($tokens as $tok) {
                    if (str_contains($hay, $tok)) { $found = true; break 2; }
                }
            }
            if (!$found) {
                $items[] = ['id' => $id, 'name' => $name, 'version' => '',
                    'status' => 1, 'type' => 'zenX', 'source' => 'detected',
                    'author' => '', 'description' => 'Detected by database table probe'];
            }
        }

        usort($items, static fn(array $a, array $b): int =>
            [$a['type'] === 'zenX' ? 0 : 1, strtolower($a['name'])]
            <=> [$b['type'] === 'zenX' ? 0 : 1, strtolower($b['name'])]);
        $summary = ['total' => count($items), 'enabled' => 0, 'zenx' => 0,
            'third_party' => 0, 'core_modules' => 0];
        foreach ($items as $it) {
            if ($it['status'] === 1) $summary['enabled']++;
            if ($it['type'] === 'zenX') $summary['zenx']++;
            if ($it['type'] === 'third-party') $summary['third_party']++;
            if ($it['type'] === 'core-module') $summary['core_modules']++;
        }
        return ['items' => $items, 'summary' => $summary, 'features' => $features];
    }

    // ------------------------------------------------------------------
    // Zen Books add-on (v3). Record-only: nothing here moves money.
    // Zen Books tables were created unprefixed (zenx_checks_*); a
    // DB_PREFIX-prefixed copy is preferred when one exists.
    // ------------------------------------------------------------------

    /** Dollars (float) to integer cents. Pure helper (unit-testable). */
    public static function cents($dollars): int
    {
        return (int)round(((float)$dollars) * 100);
    }

    /**
     * Suggest a Zen Books account for an order payment method.
     * $accounts: [['id'=>int,'name'=>string,'account_type'=>string,'active'=>int],...]
     * PayPal/cash payment methods match an account of that type or name;
     * otherwise an account whose name appears in the payment-method text;
     * otherwise the caller's chosen account; otherwise the first active
     * account; 0 when there are no active accounts. Pure helper.
     */
    public static function suggestAccountId(string $paymentMethod, array $accounts,
                                            int $chosen = 0): int
    {
        $active = array_values(array_filter($accounts,
            static fn(array $a): bool => (int)($a['active'] ?? 1) === 1));
        if ($active === []) return 0;
        $pay = strtolower($paymentMethod);
        foreach (['paypal', 'cash'] as $kind) {
            if (!str_contains($pay, $kind)) continue;
            foreach ($active as $a) {
                if (strtolower((string)($a['account_type'] ?? '')) === $kind
                    || str_contains(strtolower((string)($a['name'] ?? '')), $kind)) {
                    return (int)$a['id'];
                }
            }
        }
        foreach ($active as $a) {
            $name = strtolower(trim((string)($a['name'] ?? '')));
            if (strlen($name) >= 3 && str_contains($pay, $name)) return (int)$a['id'];
        }
        foreach ($active as $a) {
            if ((int)$a['id'] === $chosen) return $chosen;
        }
        return (int)$active[0]['id'];
    }

    /** Resolved Zen Books table name (prefixed first), or null. */
    private function booksTable(string $base): ?string
    {
        if (DB_PREFIX !== '' && $this->tableExists(DB_PREFIX . $base)) {
            return DB_PREFIX . $base;
        }
        return $this->tableExists($base) ? $base : null;
    }

    private function booksUnavailable(): array
    {
        return ['ok' => false, 'available' => false,
            'error' => 'Zen Books is not installed on this store '
                . '(zenx_checks_bank_accounts table not found).'];
    }

    private function mapTable(): string
    {
        return DB_PREFIX . 'zenx_sm_books_map';
    }

    private function mapUpsert(string $entity, int $storeId, int $booksId, string $hash): void
    {
        global $db;
        $this->ensureSchema();
        $db->Execute("INSERT INTO " . $this->mapTable()
            . " (entity_type, store_id, books_id, hash, last_sync) VALUES ('"
            . zen_db_input($entity) . "', $storeId, $booksId, '"
            . zen_db_input($hash) . "', NOW())"
            . " ON DUPLICATE KEY UPDATE books_id=VALUES(books_id),"
            . " hash=VALUES(hash), last_sync=NOW()");
    }

    /** Active Zen Books accounts in API shape (also used for suggestion). */
    private function booksAccounts(string $accountsTbl, ?string $registerTbl,
                                   bool $activeOnly = false): array
    {
        global $db;
        $join = $registerTbl !== null
            ? "LEFT JOIN $registerTbl r ON r.account_id=a.account_id" : '';
        $sum = $registerTbl !== null
            ? "COALESCE(SUM(r.amount_cents),0)" : "0";
        $where = $activeOnly ? "WHERE a.active=1" : "";
        $r = $db->Execute("SELECT a.account_id AS id, a.name,
                COALESCE(a.bank_name,'') AS bank_name, a.account_type,
                COALESCE(a.account_last4,'') AS account_last4,
                a.opening_balance_cents, a.opening_date, a.active, a.sort_order,
                $sum AS register_cents
            FROM $accountsTbl a $join $where
            GROUP BY a.account_id ORDER BY a.sort_order, a.name");
        return $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'name' => (string)$f['name'],
            'bank_name' => (string)$f['bank_name'],
            'account_type' => (string)$f['account_type'],
            'account_last4' => (string)$f['account_last4'],
            'opening_balance_cents' => (int)$f['opening_balance_cents'],
            'balance_cents' => (int)$f['opening_balance_cents'] + (int)$f['register_cents'],
            'opening_date' => (string)($f['opening_date'] ?? ''),
            'active' => (int)$f['active'], 'sort_order' => (int)$f['sort_order'],
        ]);
    }

    /**
     * GET books. When Zen Books is absent:
     * {ok:true, available:false, error:"..."} (handled by caller shape:
     * this method returns that array verbatim).
     */
    public function books(): array
    {
        global $db;
        $accountsTbl = $this->booksTable('zenx_checks_bank_accounts');
        if ($accountsTbl === null) {
            return ['ok' => true, 'available' => false,
                'error' => 'Zen Books is not installed on this store '
                    . '(zenx_checks_bank_accounts table not found).'];
        }
        $this->ensureSchema();
        $registerTbl = $this->booksTable('zenx_checks_register_entries');
        $vendorsTbl = $this->booksTable('zenx_checks_vendors');
        $billsTbl = $this->booksTable('zenx_checks_bills');
        $payRunsTbl = $this->booksTable('zenx_checks_pay_runs');

        $accounts = $this->booksAccounts($accountsTbl, $registerTbl);

        $vendors = [];
        if ($vendorsTbl !== null) {
            $openJoin = $billsTbl !== null
                ? "LEFT JOIN $billsTbl b ON b.vendor_id=v.vendor_id"
                    . " AND b.status IN ('open','partial')" : '';
            $openSum = $billsTbl !== null
                ? "COALESCE(SUM(b.amount_cents-b.amount_paid_cents),0)" : "0";
            // Deliberately never selects account_number / tax_id_last4.
            $r = $db->Execute("SELECT v.vendor_id AS id, v.name,
                    COALESCE(v.remit_name,'') AS remit_name,
                    COALESCE(v.address1,'') AS address1,
                    COALESCE(v.address2,'') AS address2,
                    COALESCE(v.city,'') AS city, COALESCE(v.state,'') AS state,
                    COALESCE(v.postcode,'') AS postcode,
                    COALESCE(v.country,'') AS country,
                    COALESCE(v.phone,'') AS phone, COALESCE(v.email,'') AS email,
                    v.default_terms_days, v.credit_limit_cents,
                    COALESCE(v.default_category,'') AS default_category,
                    v.payee_type, v.manufacturers_id,
                    COALESCE(v.notes,'') AS notes, v.active,
                    $openSum AS open_cents
                FROM $vendorsTbl v $openJoin
                WHERE v.active=1 GROUP BY v.vendor_id ORDER BY v.name");
            $vendors = $this->rows($r, static fn(array $f): array => [
                'id' => (int)$f['id'], 'name' => (string)$f['name'],
                'remit_name' => (string)$f['remit_name'],
                'address1' => (string)$f['address1'], 'address2' => (string)$f['address2'],
                'city' => (string)$f['city'], 'state' => (string)$f['state'],
                'postcode' => (string)$f['postcode'], 'country' => (string)$f['country'],
                'phone' => (string)$f['phone'], 'email' => (string)$f['email'],
                'default_terms_days' => (int)$f['default_terms_days'],
                'credit_limit_cents' => (int)$f['credit_limit_cents'],
                'default_category' => (string)$f['default_category'],
                'payee_type' => (string)$f['payee_type'],
                'manufacturers_id' => $f['manufacturers_id'] === null
                    ? null : (int)$f['manufacturers_id'],
                'notes' => (string)$f['notes'], 'active' => (int)$f['active'],
                'open_cents' => (int)$f['open_cents'],
            ]);
        }

        $bills = [];
        if ($billsTbl !== null) {
            $vendorJoin = $vendorsTbl !== null
                ? "LEFT JOIN $vendorsTbl v ON v.vendor_id=b.vendor_id" : '';
            $vendorName = $vendorsTbl !== null
                ? "COALESCE(v.name,'') AS vendor_name" : "'' AS vendor_name";
            $r = $db->Execute("SELECT b.bill_id AS id, b.vendor_id, $vendorName,
                    b.invoice_number, b.bill_date, b.due_date, b.amount_cents,
                    b.amount_paid_cents, b.status, COALESCE(b.memo,'') AS memo
                FROM $billsTbl b $vendorJoin
                ORDER BY b.bill_id DESC LIMIT 500");
            $bills = $this->rows($r, static fn(array $f): array => [
                'id' => (int)$f['id'], 'vendor_id' => (int)$f['vendor_id'],
                'vendor_name' => (string)$f['vendor_name'],
                'invoice_number' => (string)$f['invoice_number'],
                'bill_date' => (string)($f['bill_date'] ?? ''),
                'due_date' => (string)($f['due_date'] ?? ''),
                'amount_cents' => (int)$f['amount_cents'],
                'amount_paid_cents' => (int)$f['amount_paid_cents'],
                'balance_cents' => (int)$f['amount_cents'] - (int)$f['amount_paid_cents'],
                'status' => (string)$f['status'], 'memo' => (string)$f['memo'],
            ]);
        }

        $register = [];
        if ($registerTbl !== null) {
            $r = $db->Execute("SELECT entry_id AS id, account_id, entry_date, type,
                    COALESCE(payee_or_source,'') AS payee_or_source,
                    COALESCE(memo,'') AS memo, amount_cents, check_number,
                    payment_id, COALESCE(source_ref,'') AS source_ref, status,
                    cleared_date
                FROM $registerTbl ORDER BY entry_id DESC LIMIT 500");
            $register = $this->rows($r, static fn(array $f): array => [
                'id' => (int)$f['id'], 'account_id' => (int)$f['account_id'],
                'entry_date' => (string)($f['entry_date'] ?? ''),
                'type' => (string)$f['type'],
                'payee_or_source' => (string)$f['payee_or_source'],
                'memo' => (string)$f['memo'],
                'amount_cents' => (int)$f['amount_cents'],
                'check_number' => $f['check_number'] === null ? null : (int)$f['check_number'],
                'payment_id' => $f['payment_id'] === null ? null : (int)$f['payment_id'],
                'source_ref' => (string)$f['source_ref'],
                'status' => (string)$f['status'],
                'cleared_date' => (string)($f['cleared_date'] ?? ''),
            ]);
        }

        $payRuns = [];
        if ($payRunsTbl !== null) {
            $itemsTbl = $this->booksTable('zenx_checks_pay_run_items');
            $join = $itemsTbl !== null
                ? "LEFT JOIN $itemsTbl i ON i.run_id=p.run_id" : '';
            $agg = $itemsTbl !== null
                ? "COUNT(i.item_id) AS employee_count,"
                    . " COALESCE(SUM(i.net_cents),0) AS net_cents,"
                    . " COALESCE(SUM(i.gross_cents),0) AS gross_cents"
                : "0 AS employee_count, 0 AS net_cents, 0 AS gross_cents";
            $r = $db->Execute("SELECT p.run_id AS id, p.account_id,
                    p.period_start, p.period_end, p.pay_date, p.frequency,
                    p.status, COALESCE(p.notes,'') AS notes, $agg
                FROM $payRunsTbl p $join
                GROUP BY p.run_id ORDER BY p.run_id DESC LIMIT 50");
            $payRuns = $this->rows($r, static fn(array $f): array => [
                'id' => (int)$f['id'], 'account_id' => (int)$f['account_id'],
                'period_start' => (string)($f['period_start'] ?? ''),
                'period_end' => (string)($f['period_end'] ?? ''),
                'pay_date' => (string)($f['pay_date'] ?? ''),
                'frequency' => (string)$f['frequency'],
                'status' => (string)$f['status'], 'notes' => (string)$f['notes'],
                'employee_count' => (int)$f['employee_count'],
                'net_cents' => (int)$f['net_cents'],
                'gross_cents' => (int)$f['gross_cents'],
            ]);
        }

        $r = $db->Execute("SELECT entity_type, store_id, books_id,
                COALESCE(hash,'') AS hash, last_sync
            FROM " . $this->mapTable() . " ORDER BY map_id DESC LIMIT 5000");
        $mapping = $this->rows($r, static fn(array $f): array => [
            'entity_type' => (string)$f['entity_type'],
            'store_id' => (int)$f['store_id'], 'books_id' => (int)$f['books_id'],
            'hash' => (string)$f['hash'],
            'last_sync' => (string)($f['last_sync'] ?? ''),
        ]);

        $accountsTotal = 0;
        foreach ($accounts as $a) {
            if ($a['active'] === 1) $accountsTotal += $a['balance_cents'];
        }
        $summary = [
            'accounts_total_cents' => $accountsTotal,
            'open_bills_cents' => 0, 'open_bills_count' => 0,
            'uncleared_checks_count' => 0, 'uncleared_checks_total_cents' => 0,
            'uncleared_deposits_count' => 0, 'uncleared_deposits_total_cents' => 0,
            'upcoming_bills' => [], 'upcoming_bills_cents' => 0,
            'overdue_bills_cents' => 0, 'overdue_bills_count' => 0,
        ];
        if ($billsTbl !== null) {
            $r = $db->Execute("SELECT COUNT(*) AS c,
                    COALESCE(SUM(amount_cents-amount_paid_cents),0) AS open_cents,
                    COALESCE(SUM(CASE WHEN due_date IS NOT NULL"
                        . " AND due_date >= CURDATE()"
                        . " AND due_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)"
                        . " THEN amount_cents-amount_paid_cents ELSE 0 END),0) AS upcoming_cents,
                    COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND due_date < CURDATE()"
                        . " THEN amount_cents-amount_paid_cents ELSE 0 END),0) AS overdue_cents,
                    COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND due_date < CURDATE()"
                        . " THEN 1 ELSE 0 END),0) AS overdue_count
                FROM $billsTbl WHERE status IN ('open','partial')");
            $summary['open_bills_count'] = (int)$r->fields['c'];
            $summary['open_bills_cents'] = (int)$r->fields['open_cents'];
            $summary['upcoming_bills_cents'] = (int)$r->fields['upcoming_cents'];
            $summary['overdue_bills_cents'] = (int)$r->fields['overdue_cents'];
            $summary['overdue_bills_count'] = (int)$r->fields['overdue_count'];
            $vendorJoin = $vendorsTbl !== null
                ? "LEFT JOIN $vendorsTbl v ON v.vendor_id=b.vendor_id" : '';
            $vendorName = $vendorsTbl !== null
                ? "COALESCE(v.name,'') AS vendor_name" : "'' AS vendor_name";
            $r = $db->Execute("SELECT b.bill_id AS id, b.vendor_id, $vendorName,
                    b.invoice_number, b.due_date,
                    (b.amount_cents-b.amount_paid_cents) AS balance_cents, b.status
                FROM $billsTbl b $vendorJoin
                WHERE b.status IN ('open','partial')
                    AND b.due_date IS NOT NULL AND b.due_date >= CURDATE()
                ORDER BY b.due_date, b.bill_id LIMIT 10");
            $summary['upcoming_bills'] = $this->rows($r, static fn(array $f): array => [
                'id' => (int)$f['id'], 'vendor_id' => (int)$f['vendor_id'],
                'vendor_name' => (string)$f['vendor_name'],
                'invoice_number' => (string)$f['invoice_number'],
                'due_date' => (string)($f['due_date'] ?? ''),
                'balance_cents' => (int)$f['balance_cents'],
                'status' => (string)$f['status'],
            ]);
        }
        if ($registerTbl !== null) {
            $r = $db->Execute("SELECT
                    COALESCE(SUM(CASE WHEN check_number IS NOT NULL"
                        . " AND status='uncleared' THEN 1 ELSE 0 END),0) AS chk_count,
                    COALESCE(SUM(CASE WHEN check_number IS NOT NULL"
                        . " AND status='uncleared' THEN ABS(amount_cents) ELSE 0 END),0) AS chk_total,
                    COALESCE(SUM(CASE WHEN type='deposit'"
                        . " AND status='uncleared' THEN 1 ELSE 0 END),0) AS dep_count,
                    COALESCE(SUM(CASE WHEN type='deposit'"
                        . " AND status='uncleared' THEN amount_cents ELSE 0 END),0) AS dep_total
                FROM $registerTbl");
            $summary['uncleared_checks_count'] = (int)$r->fields['chk_count'];
            // Absolute value (checks are stored negative in the register).
            $summary['uncleared_checks_total_cents'] = (int)$r->fields['chk_total'];
            $summary['uncleared_deposits_count'] = (int)$r->fields['dep_count'];
            $summary['uncleared_deposits_total_cents'] = (int)$r->fields['dep_total'];
        }

        return ['ok' => true, 'available' => true, 'accounts' => $accounts,
            'vendors' => $vendors, 'bills' => $bills, 'register' => $register,
            'pay_runs' => $payRuns, 'mapping' => $mapping, 'summary' => $summary];
    }

    /** POST books_preview_orders {status_ids:[], account_id, limit} */
    public function booksPreviewOrders(array $body): array
    {
        global $db;
        $accountsTbl = $this->booksTable('zenx_checks_bank_accounts');
        if ($accountsTbl === null) return $this->booksUnavailable();
        $this->ensureSchema();
        $registerTbl = $this->booksTable('zenx_checks_register_entries');
        $chosen = (int)($body['account_id'] ?? 0);
        $accounts = $this->booksAccounts($accountsTbl, $registerTbl, true);
        if ($chosen > 0
            && !in_array($chosen, array_column($accounts, 'id'), true)) {
            return ['ok' => false, 'available' => true,
                'error' => "Zen Books account $chosen not found or inactive"];
        }
        $limit = max(1, min(self::MAX_ITEMS, (int)($body['limit'] ?? 100)));
        $statusIds = array_values(array_unique(array_filter(array_map('intval',
            is_array($body['status_ids'] ?? null) ? $body['status_ids'] : []))));
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $statusWhere = $statusIds !== []
            ? "WHERE o.orders_status IN (" . implode(',', $statusIds) . ")" : "";
        $eligibleWhere = $statusWhere
            . ($statusWhere === '' ? "WHERE" : " AND")
            . " m.map_id IS NULL"
            . ($registerTbl !== null
                ? " AND NOT EXISTS (SELECT 1 FROM $registerTbl r"
                    . " WHERE r.source_ref=CONCAT('zenx-sm-order-', o.orders_id))"
                : "");
        $mapJoin = "LEFT JOIN " . $this->mapTable()
            . " m ON m.entity_type='order' AND m.store_id=o.orders_id";

        $matching = $db->Execute("SELECT COUNT(*) AS c FROM $orders o $statusWhere");
        $eligible = $db->Execute("SELECT COUNT(*) AS c FROM $orders o $mapJoin $eligibleWhere");
        $duplicatesSkipped = max(0,
            (int)$matching->fields['c'] - (int)$eligible->fields['c']);

        $r = $db->Execute("SELECT o.orders_id AS id, o.customers_id,
                o.customers_name AS customer, o.customers_email_address AS email,
                o.date_purchased AS date, o.orders_status AS status_id,
                COALESCE(s.orders_status_name,'') AS status,
                o.payment_method, o.order_total AS total
            FROM $orders o $mapJoin
            LEFT JOIN " . TABLE_ORDERS_STATUS . " s
                ON s.orders_status_id=o.orders_status AND s.language_id=" . $this->languageId() . "
            $eligibleWhere ORDER BY o.orders_id DESC LIMIT $limit");
        $items = $this->rows($r, function (array $f) use ($accounts, $chosen): array {
            $payment = (string)($f['payment_method'] ?? '');
            return [
                'id' => (int)$f['id'], 'customers_id' => (int)$f['customers_id'],
                'customer' => (string)$f['customer'], 'email' => (string)$f['email'],
                'date' => (string)$f['date'], 'status_id' => (int)$f['status_id'],
                'status' => (string)$f['status'],
                'total' => (float)$f['total'],
                'total_cents' => self::cents($f['total']),
                'payment_method' => $payment,
                'suggested_account_id' => self::suggestAccountId($payment, $accounts, $chosen),
            ];
        });
        $totalCents = array_sum(array_column($items, 'total_cents'));
        return ['ok' => true, 'available' => true, 'items' => $items,
            'count' => count($items), 'total_cents' => $totalCents,
            'total' => $totalCents / 100,
            'duplicates_skipped' => $duplicatesSkipped,
            'counts' => ['matching' => (int)$matching->fields['c'],
                'eligible' => (int)$eligible->fields['c'],
                'returned' => count($items),
                'duplicates_skipped' => $duplicatesSkipped]];
    }

    /**
     * POST books_post_orders {items:[{id,account_id}]} or {ids,account_id}.
     * Record-only deposits; idempotent via map + source_ref. Cap 500.
     */
    public function booksPostOrders(array $body): array
    {
        global $db;
        $accountsTbl = $this->booksTable('zenx_checks_bank_accounts');
        $registerTbl = $this->booksTable('zenx_checks_register_entries');
        if ($accountsTbl === null || $registerTbl === null) {
            return $this->booksUnavailable();
        }
        $this->ensureSchema();
        $pairs = [];
        if (isset($body['items']) && is_array($body['items'])) {
            foreach ($body['items'] as $it) {
                if (is_array($it)) {
                    $pairs[] = [(int)($it['id'] ?? 0),
                        (int)($it['account_id'] ?? $body['account_id'] ?? 0)];
                }
            }
        } elseif (isset($body['ids']) && is_array($body['ids'])) {
            foreach ($body['ids'] as $id) {
                $pairs[] = [(int)$id, (int)($body['account_id'] ?? 0)];
            }
        } else {
            return ['ok' => false, 'available' => true,
                'error' => 'Expected JSON {items:[{id,account_id}]} or {ids:[...],account_id}'];
        }
        $pairs = array_slice($pairs, 0, self::MAX_ITEMS);
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $posted = []; $skippedIds = []; $errors = []; $totalCents = 0;
        $accountCache = [];
        foreach ($pairs as [$orderId, $accountId]) {
            if ($orderId <= 0) { $errors[] = 'Missing order id'; continue; }
            if ($accountId <= 0) {
                $errors[] = "Order $orderId: no account_id given"; continue;
            }
            if (!isset($accountCache[$accountId])) {
                $ar = $db->Execute("SELECT account_id FROM $accountsTbl"
                    . " WHERE account_id=$accountId AND active=1 LIMIT 1");
                $accountCache[$accountId] = !$ar->EOF;
            }
            if (!$accountCache[$accountId]) {
                $errors[] = "Order $orderId: Zen Books account $accountId not found or inactive";
                continue;
            }
            $or = $db->Execute("SELECT orders_id, customers_name, date_purchased,"
                . " payment_method, order_total FROM $orders"
                . " WHERE orders_id=$orderId LIMIT 1");
            if ($or->EOF) { $errors[] = "Order $orderId not found"; continue; }
            $cents = self::cents($or->fields['order_total']);
            if ($cents <= 0) {
                $errors[] = "Order $orderId: total is not greater than zero"; continue;
            }
            $sourceRef = 'zenx-sm-order-' . $orderId;
            $dup = $db->Execute("SELECT map_id FROM " . $this->mapTable()
                . " WHERE entity_type='order' AND store_id=$orderId LIMIT 1");
            if (!$dup->EOF) { $skippedIds[] = $orderId; continue; }
            $dup = $db->Execute("SELECT entry_id FROM $registerTbl"
                . " WHERE source_ref='" . $sourceRef . "' LIMIT 1");
            if (!$dup->EOF) { $skippedIds[] = $orderId; continue; }
            $payment = trim((string)($or->fields['payment_method'] ?? ''));
            $memo = 'Store Manager order #' . $orderId
                . ($payment !== '' ? " ($payment)" : '');
            $entryDate = substr((string)$or->fields['date_purchased'], 0, 10);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) {
                $entryDate = date('Y-m-d');
            }
            $db->Execute("INSERT INTO $registerTbl (account_id, entry_date, type,"
                . " payee_or_source, memo, amount_cents, source_ref, status, date_added)"
                . " VALUES ($accountId, '$entryDate', 'deposit', '"
                . zen_db_input(substr((string)$or->fields['customers_name'], 0, 200))
                . "', '" . zen_db_input(substr($memo, 0, 255)) . "', $cents, '"
                . $sourceRef . "', 'uncleared', NOW())");
            $entryId = (int)$db->Insert_ID();
            $this->mapUpsert('order', $orderId, $entryId,
                hash('sha256', $orderId . '|' . $cents . '|' . $accountId));
            $posted[] = ['id' => $orderId, 'entry_id' => $entryId,
                'account_id' => $accountId, 'amount_cents' => $cents];
            $totalCents += $cents;
        }
        if ($posted !== [] || $skippedIds !== []) {
            $this->log('books_post_orders', count($posted) . ' deposits posted, '
                . count($skippedIds) . ' duplicates skipped, total_cents '
                . $totalCents . ', orders '
                . implode(',', array_column($posted, 'id')));
        }
        return ['ok' => $errors === [], 'available' => true,
            'posted' => count($posted), 'items' => $posted,
            'skipped' => count($skippedIds), 'skipped_ids' => $skippedIds,
            'total_cents' => $totalCents, 'errors' => $errors];
    }

    /** POST books_create_bill {vendor_id|vendor_name, invoice_number, bill_date, due_date, amount, memo, category} */
    public function booksCreateBill(array $body): array
    {
        global $db;
        $vendorsTbl = $this->booksTable('zenx_checks_vendors');
        $billsTbl = $this->booksTable('zenx_checks_bills');
        if ($this->booksTable('zenx_checks_bank_accounts') === null
            || $vendorsTbl === null || $billsTbl === null) {
            return $this->booksUnavailable();
        }
        $this->ensureSchema();
        $invoice = trim((string)($body['invoice_number'] ?? ''));
        if ($invoice === '') {
            return ['ok' => false, 'available' => true,
                'error' => 'invoice_number is required'];
        }
        $cents = isset($body['amount_cents'])
            ? (int)$body['amount_cents'] : self::cents($body['amount'] ?? 0);
        if ($cents <= 0) {
            return ['ok' => false, 'available' => true,
                'error' => 'amount must be greater than zero'];
        }
        $billDate = trim((string)($body['bill_date'] ?? '')) ?: date('Y-m-d');
        $dueDate = trim((string)($body['due_date'] ?? ''));
        foreach (['bill_date' => $billDate, 'due_date' => $dueDate] as $field => $v) {
            if ($v !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)
                || strtotime($v) === false)) {
                return ['ok' => false, 'available' => true,
                    'error' => "Invalid $field '$v' (expected YYYY-MM-DD)"];
            }
        }
        $memo = substr(trim((string)($body['memo'] ?? '')), 0, 255);
        $category = substr(trim((string)($body['category'] ?? '')), 0, 100);

        $vendorId = (int)($body['vendor_id'] ?? 0);
        $vendorName = trim((string)($body['vendor_name'] ?? ''));
        $vendorCreated = false;
        if ($vendorId > 0) {
            $vr = $db->Execute("SELECT vendor_id FROM $vendorsTbl"
                . " WHERE vendor_id=$vendorId LIMIT 1");
            if ($vr->EOF) {
                return ['ok' => false, 'available' => true,
                    'error' => "Zen Books vendor $vendorId not found"];
            }
        } elseif ($vendorName !== '') {
            $vr = $db->Execute("SELECT vendor_id FROM $vendorsTbl WHERE name='"
                . zen_db_input(substr($vendorName, 0, 150)) . "' LIMIT 1");
            if (!$vr->EOF) {
                $vendorId = (int)$vr->fields['vendor_id'];
            } else {
                $db->Execute("INSERT INTO $vendorsTbl (name, default_category,"
                    . " payee_type, active, date_added, last_modified) VALUES ('"
                    . zen_db_input(substr($vendorName, 0, 150)) . "', '"
                    . zen_db_input($category) . "', 'vendor', 1, NOW(), NOW())");
                $vendorId = (int)$db->Insert_ID();
                $vendorCreated = true;
            }
        } else {
            return ['ok' => false, 'available' => true,
                'error' => 'vendor_id or vendor_name is required'];
        }

        $dup = $db->Execute("SELECT bill_id FROM $billsTbl WHERE vendor_id=$vendorId"
            . " AND invoice_number='" . zen_db_input(substr($invoice, 0, 100))
            . "' LIMIT 1");
        if (!$dup->EOF) {
            return ['ok' => false, 'available' => true,
                'error' => "Bill already exists for vendor $vendorId invoice "
                    . $invoice . ' (bill ' . (int)$dup->fields['bill_id'] . ')',
                'id' => (int)$dup->fields['bill_id'], 'vendor_id' => $vendorId];
        }
        $db->Execute("INSERT INTO $billsTbl (vendor_id, invoice_number, bill_date,"
            . " due_date, amount_cents, amount_paid_cents, status, memo,"
            . " date_added, last_modified) VALUES ($vendorId, '"
            . zen_db_input(substr($invoice, 0, 100)) . "', '$billDate', "
            . ($dueDate !== '' ? "'$dueDate'" : 'NULL')
            . ", $cents, 0, 'open', '" . zen_db_input($memo) . "', NOW(), NOW())");
        $billId = (int)$db->Insert_ID();
        $linesTbl = $this->booksTable('zenx_checks_bill_lines');
        if ($linesTbl !== null) {
            $db->Execute("INSERT INTO $linesTbl (bill_id, description, category,"
                . " amount_cents) VALUES ($billId, '"
                . zen_db_input($memo !== '' ? $memo : 'Invoice ' . $invoice)
                . "', '" . zen_db_input($category) . "', $cents)");
        }
        $this->mapUpsert('bill', $billId, $billId,
            hash('sha256', $vendorId . '|' . $invoice . '|' . $cents));
        $this->log('books_create_bill', "bill $billId vendor $vendorId invoice "
            . $invoice . ' amount_cents ' . $cents);
        return ['ok' => true, 'available' => true, 'id' => $billId,
            'bill_id' => $billId, 'vendor_id' => $vendorId,
            'vendor_created' => $vendorCreated, 'amount_cents' => $cents];
    }

    /** POST books_sync_customers {ids?:[], mode:create|modify|both} */
    public function booksSyncCustomers(array $body): array
    {
        global $db;
        $vendorsTbl = $this->booksTable('zenx_checks_vendors');
        if ($this->booksTable('zenx_checks_bank_accounts') === null
            || $vendorsTbl === null) {
            return $this->booksUnavailable();
        }
        $this->ensureSchema();
        $mode = strtolower(trim((string)($body['mode'] ?? 'both')));
        $mode = ['create_and_update' => 'both', 'create_only' => 'create',
            'update_only' => 'modify', 'update' => 'modify'][$mode] ?? $mode;
        if (!in_array($mode, ['create', 'modify', 'both'], true)) {
            return ['ok' => false, 'available' => true,
                'error' => "mode must be create, modify or both"];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval',
            is_array($body['ids'] ?? null) ? $body['ids'] : []))));
        $where = $ids !== [] ? "WHERE customers_id IN (" . implode(',', $ids) . ")" : "";
        $r = $db->Execute("SELECT customers_id AS id, customers_firstname AS firstname,"
            . " customers_lastname AS lastname, customers_email_address AS email,"
            . " customers_telephone AS telephone FROM " . TABLE_CUSTOMERS
            . " $where ORDER BY customers_id LIMIT " . self::MAX_ITEMS);
        $customers = $this->rows($r, static fn(array $f): array => $f);

        $created = 0; $updated = 0; $skippedIds = []; $errors = []; $items = [];
        foreach ($customers as $c) {
            $cid = (int)$c['id'];
            $name = substr(trim($c['firstname'] . ' ' . $c['lastname']), 0, 150);
            if ($name === '') $name = 'Customer #' . $cid;
            $email = substr(trim((string)$c['email']), 0, 150);
            $phone = substr(trim((string)$c['telephone']), 0, 50);
            $mr = $db->Execute("SELECT books_id FROM " . $this->mapTable()
                . " WHERE entity_type='customer' AND store_id=$cid LIMIT 1");
            if (!$mr->EOF) {
                $vendorId = (int)$mr->fields['books_id'];
                if ($mode === 'create') { $skippedIds[] = $cid; continue; }
                $vr = $db->Execute("SELECT vendor_id FROM $vendorsTbl"
                    . " WHERE vendor_id=$vendorId LIMIT 1");
                if ($vr->EOF) {
                    $errors[] = "Customer $cid: mapped Zen Books contact $vendorId no longer exists";
                    continue;
                }
                $db->Execute("UPDATE $vendorsTbl SET name='" . zen_db_input($name)
                    . "', phone='" . zen_db_input($phone) . "', email='"
                    . zen_db_input($email) . "', last_modified=NOW()"
                    . " WHERE vendor_id=$vendorId");
                $this->mapUpsert('customer', $cid, $vendorId,
                    hash('sha256', $name . '|' . $email . '|' . $phone));
                $updated++;
                $items[] = ['customer_id' => $cid, 'vendor_id' => $vendorId,
                    'action' => 'updated'];
                continue;
            }
            if ($mode === 'modify') { $skippedIds[] = $cid; continue; }
            if ($email !== '') {
                $er = $db->Execute("SELECT vendor_id FROM $vendorsTbl WHERE email='"
                    . zen_db_input($email) . "' LIMIT 1");
                if (!$er->EOF) { $skippedIds[] = $cid; continue; }
            }
            $db->Execute("INSERT INTO $vendorsTbl (name, phone, email,"
                . " default_category, payee_type, notes, active, date_added,"
                . " last_modified) VALUES ('" . zen_db_input($name) . "', '"
                . zen_db_input($phone) . "', '" . zen_db_input($email)
                . "', 'Customer', 'vendor', 'zenX Store Manager customer #"
                . $cid . "', 1, NOW(), NOW())");
            $vendorId = (int)$db->Insert_ID();
            $this->mapUpsert('customer', $cid, $vendorId,
                hash('sha256', $name . '|' . $email . '|' . $phone));
            $created++;
            $items[] = ['customer_id' => $cid, 'vendor_id' => $vendorId,
                'action' => 'created'];
        }
        if ($ids !== [] && count($customers) < count($ids)) {
            $found = array_map(static fn(array $c): int => (int)$c['id'], $customers);
            foreach (array_diff($ids, $found) as $missing) {
                $errors[] = "Customer $missing not found";
            }
        }
        if ($created + $updated > 0) {
            $this->log('books_sync_customers', "$created created, $updated updated, "
                . count($skippedIds) . ' skipped (mode ' . $mode . ')');
        }
        return ['ok' => $errors === [], 'available' => true,
            'created' => $created, 'updated' => $updated,
            'skipped' => count($skippedIds), 'skipped_ids' => $skippedIds,
            'items' => $items, 'errors' => $errors];
    }

    /** GET books_products?limit&offset — items view/export with cost when present. */
    public function booksProducts(int $limit, int $offset): array
    {
        global $db;
        $limit = max(1, min(2000, $limit)); $offset = max(0, $offset);
        $costAvailable = $this->columnExists(TABLE_PRODUCTS, 'products_cost');
        $cost = $costAvailable ? "p.products_cost AS cost" : "NULL AS cost";
        $count = $db->Execute("SELECT COUNT(*) AS c FROM " . TABLE_PRODUCTS);
        $r = $db->Execute("SELECT p.products_id AS id, p.products_model AS model,
                COALESCE(pd.products_name,'') AS name, p.products_price AS price,
                $cost, p.products_quantity AS quantity, p.products_status AS status
            FROM " . TABLE_PRODUCTS . " p
            LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
                ON pd.products_id=p.products_id AND pd.language_id=" . $this->languageId() . "
            ORDER BY p.products_id LIMIT $limit OFFSET $offset");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'model' => (string)$f['model'],
            'name' => (string)$f['name'], 'price' => (float)$f['price'],
            'cost' => $f['cost'] === null ? null : (float)$f['cost'],
            'quantity' => (int)$f['quantity'], 'status' => (int)$f['status'],
        ]);
        return ['available' => $this->booksTable('zenx_checks_bank_accounts') !== null,
            'cost_available' => $costAvailable,
            'total' => (int)$count->fields['c'], 'items' => $items];
    }

    /** POST books_update_costs {items:[{id,cost}]} — only when products_cost exists. */
    public function booksUpdateCosts(array $body): array
    {
        global $db;
        if (!$this->columnExists(TABLE_PRODUCTS, 'products_cost')) {
            return ['ok' => false,
                'error' => 'products_cost column does not exist on this store'];
        }
        $items = is_array($body['items'] ?? null) ? $body['items'] : null;
        if ($items === null) {
            return ['ok' => false, 'error' => 'Expected JSON {items:[{id,cost}]}'];
        }
        $updated = 0; $errors = [];
        foreach (array_slice($items, 0, self::MAX_ITEMS) as $it) {
            if (!is_array($it)) { $errors[] = 'Item is not an object'; continue; }
            $id = (int)($it['id'] ?? 0);
            if ($id <= 0 || !isset($it['cost']) || !is_numeric($it['cost'])
                || (float)$it['cost'] < 0) {
                $errors[] = "Product $id: invalid id or cost"; continue;
            }
            if (!$this->exists(TABLE_PRODUCTS, 'products_id', $id)) {
                $errors[] = "Product $id not found"; continue;
            }
            $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET products_cost="
                . sprintf('%.4F', (float)$it['cost'])
                . ", products_last_modified=NOW() WHERE products_id=$id");
            $updated++;
        }
        if ($updated > 0) {
            $this->clearDbCache();
            $this->log('books_update_costs', $updated . ' product costs updated');
        }
        return ['ok' => $errors === [], 'updated' => $updated, 'errors' => $errors];
    }

    /** Target size for a resize, aspect preserved, never upscales. Pure helper. */
    public static function resizeDimensions(int $width, int $height,
                                            int $maxWidth, int $maxHeight): array
    {
        $scale = 1.0;
        if ($maxWidth > 0 && $width > $maxWidth) $scale = min($scale, $maxWidth / $width);
        if ($maxHeight > 0 && $height > $maxHeight) $scale = min($scale, $maxHeight / $height);
        return [max(1, (int)round($width * $scale)),
                max(1, (int)round($height * $scale))];
    }

    /**
     * Upload an image into the flat catalog images/ folder.
     * Body: {filename, content_base64, product_id?,
     *        resize?:{max_width,max_height,quality,format}}.
     * Optional server-side GD resize is a second safety net (the app
     * normally resizes first); aspect is preserved, never upscales,
     * and without GD the original bytes are stored unchanged.
     * Returns ['ok'=>true,'path'=>filename,'resized'=>bool,...]
     * or ['ok'=>false,'error'=>msg].
     */
    // ------------------------------------------------------------------
    // Zen Books-connected plugins inside Store Manager (v3.4.14):
    // zenX Melio Payouts + zenX Check Composer screens for the desktop.
    // Both are standalone plugins; when one is not installed its action
    // answers available:false and the desktop shows an install note.
    // Secrets never cross this API: Melio api_key/webhook_secret are
    // reported as set/not-set only, and Check Composer routing/account
    // numbers arrive in the single check_print POST, are drawn into the
    // returned PDF bytes, and are never stored, logged or echoed back.
    // ------------------------------------------------------------------

    /** Who string for audit rows written through the desktop API. */
    private function actorName(): string
    {
        return 'Store Manager' . ($this->authTokenName !== ''
            ? ' (' . $this->authTokenName . ')' : '');
    }

    /**
     * Load a companion plugin's catalog class from its encapsulated
     * folder (highest version wins). Returns true when the class is
     * available afterwards. The class files are self-contained; this
     * works whether or not Zen Cart autoloaded them already.
     */
    private function loadCompanionClass(string $pluginDir, string $class): bool
    {
        if (class_exists($class, false)) return true;
        $base = (defined('DIR_FS_CATALOG') ? DIR_FS_CATALOG : '')
            . 'zc_plugins/' . $pluginDir;
        $candidates = glob($base . '/*/catalog/includes/classes/' . $class . '.php') ?: [];
        if (!$candidates) return false;
        usort($candidates, static function ($a, $b) {
            return version_compare(
                basename(dirname($b, 4)), basename(dirname($a, 4)));
        });
        require_once $candidates[0];
        return class_exists($class, false);
    }

    /** GET melio — Melio Payouts screen payload (no secrets, ever). */
    public function melio(): array
    {
        if (!$this->loadCompanionClass('ZenxMelio', 'ZenxMelioManager')) {
            return ['ok' => true, 'available' => false,
                'error' => 'zenX Melio Payouts is not installed on this store.'];
        }
        ZenxMelioManager::ensureSchema();
        $settings = ZenxMelioManager::publicSettings(ZenxMelioManager::settings());
        // publicSettings already blanks secrets; belt-and-braces: strip
        // the keys entirely so no value can ever ride along.
        foreach (ZenxMelioManager::secretKeys() as $k) {
            $settings[$k . '_set'] = !empty($settings[$k . '_set']);
            unset($settings[$k]);
        }
        $payments = array_map(static function (array $p): array {
            unset($p['idempotency_key']);
            $p['amount_cents'] = (int)$p['amount_cents'];
            return $p;
        }, ZenxMelioManager::payments());
        $bills = array_map(static function (array $b): array {
            $b['balance_cents'] = (int)$b['balance_cents'];
            return $b;
        }, ZenxMelioManager::openBills());
        return ['ok' => true, 'available' => true,
            'version' => ZenxMelioManager::VERSION,
            'settings' => $settings,
            'counts' => ZenxMelioManager::counts(),
            'open_bills' => $bills,
            'payments' => $payments,
            'audit' => ZenxMelioManager::auditRows()];
    }

    /** POST melio_draft {bill_id, rail} — LOCAL draft only, sends nothing. */
    public function melioDraft(array $body): array
    {
        if (!$this->loadCompanionClass('ZenxMelio', 'ZenxMelioManager')) {
            return ['ok' => false, 'error' => 'zenX Melio Payouts is not installed on this store.'];
        }
        ZenxMelioManager::ensureSchema();
        [$id, $error] = ZenxMelioManager::createDraftFromBill(
            (int)($body['bill_id'] ?? 0),
            (string)($body['rail'] ?? 'ach'), $this->actorName());
        if ($error !== '') return ['ok' => false, 'error' => $error];
        $this->log('melio_draft', 'Local Melio draft #' . $id
            . ' created from bill #' . (int)($body['bill_id'] ?? 0) . ' (nothing sent)');
        return ['ok' => true, 'payment_id' => $id];
    }

    /** POST melio_status {payment_id, status} — draft|approved|cancelled, local only. */
    public function melioStatus(array $body): array
    {
        if (!$this->loadCompanionClass('ZenxMelio', 'ZenxMelioManager')) {
            return ['ok' => false, 'error' => 'zenX Melio Payouts is not installed on this store.'];
        }
        ZenxMelioManager::ensureSchema();
        $error = ZenxMelioManager::setPaymentStatus(
            (int)($body['payment_id'] ?? 0),
            (string)($body['status'] ?? ''), $this->actorName());
        if ($error !== '') return ['ok' => false, 'error' => $error];
        $this->log('melio_status', 'Melio payment #' . (int)($body['payment_id'] ?? 0)
            . ' -> ' . (string)($body['status'] ?? '') . ' (local only, nothing sent)');
        return ['ok' => true];
    }

    /** GET check_composer — Check Composer screen payload (no bank numbers exist to return). */
    public function checkComposer(): array
    {
        if (!$this->loadCompanionClass('ZenxCheckComposer', 'ZenxCheckComposerManager')) {
            return ['ok' => true, 'available' => false,
                'error' => 'zenX Check Composer is not installed on this store.'];
        }
        ZenxCheckComposerManager::ensureSchema();
        $s = ZenxCheckComposerManager::settings();
        return ['ok' => true, 'available' => true,
            'settings' => $s,
            'counts' => ZenxCheckComposerManager::counts($s),
            'awaiting' => ZenxCheckComposerManager::awaitingOrders($s),
            'drafts' => ZenxCheckComposerManager::drafts('all', 200),
            'clients' => ZenxCheckComposerManager::parties('clients'),
            'banks' => ZenxCheckComposerManager::parties('banks'),
            'payees' => ZenxCheckComposerManager::parties('payees'),
            'recurring' => ZenxCheckComposerManager::recurringList()];
    }

    /** POST check_transition {draft_id, action, channel, reason, fee} */
    public function checkTransition(array $body): array
    {
        if (!$this->loadCompanionClass('ZenxCheckComposer', 'ZenxCheckComposerManager')) {
            return ['ok' => false, 'error' => 'zenX Check Composer is not installed on this store.'];
        }
        ZenxCheckComposerManager::ensureSchema();
        try {
            $d = ZenxCheckComposerManager::transition(
                (int)($body['draft_id'] ?? 0),
                (string)($body['action'] ?? ''), $this->actorName(), [
                    'channel' => (string)($body['channel'] ?? ''),
                    'reason' => (string)($body['reason'] ?? ''),
                    'fee' => (string)($body['fee'] ?? ''),
                ]);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $this->log('check_transition', 'Draft #' . $d['draft_number']
            . ' -> ' . $d['status']);
        return ['ok' => true, 'draft' => $d];
    }

    /**
     * POST check_print — print / preview / calibration PDF (base64).
     * Mirrors the admin print flow exactly: confirmations, ABA checksum,
     * amount-vs-order guard, one live draft per order (reprint voids the
     * first, needs reason + destroyed confirmation). Routing/account are
     * used once to render and then discarded; they are never stored,
     * logged, audited or returned. Preview uses sample numbers only.
     */
    public function checkPrint(array $body): array
    {
        if (!$this->loadCompanionClass('ZenxCheckComposer', 'ZenxCheckComposerManager')
            || !$this->loadCompanionClass('ZenxCheckComposer', 'ZenxCheckComposerPdf')) {
            return ['ok' => false, 'error' => 'zenX Check Composer is not installed on this store.'];
        }
        ZenxCheckComposerManager::ensureSchema();
        $s = ZenxCheckComposerManager::settings();
        $who = $this->actorName();
        $mode = (string)($body['mode'] ?? 'print');

        if ($mode === 'calibration') {
            ZenxCheckComposerManager::audit($who, 'calibration', 0, 0,
                'Calibration sheet printed (Store Manager)');
            return ['ok' => true, 'filename' => 'check-composer-calibration.pdf',
                'pdf_base64' => base64_encode(ZenxCheckComposerPdf::renderCalibration($s))];
        }
        if ((string)$s['enabled'] !== '1') {
            return ['ok' => false, 'error' => 'Check Composer is turned off in Settings.'];
        }
        $ordersId = (int)($body['orders_id'] ?? 0);
        $order = $ordersId > 0 ? ZenxCheckComposerManager::orderInfo($ordersId) : null;
        if ($ordersId > 0 && !$order) {
            return ['ok' => false, 'error' => 'Order #' . $ordersId . ' not found.'];
        }
        $customerName = trim((string)($body['customer_name'] ?? ''));
        $addressLines = array_values(array_filter(array_map('trim',
            explode("\n", (string)($body['customer_address'] ?? '')))));
        $payee = trim((string)($body['payee_name'] ?? ''));
        $amount = round((float)str_replace([',', '$'], '',
            (string)($body['amount'] ?? '0')), 2);
        $memo = trim((string)($body['memo'] ?? ''));
        $bankName = trim((string)($body['bank_name'] ?? ''));
        $date = trim((string)($body['draft_date'] ?? ''));
        $date = ($date === '' || strtotime($date) === false)
            ? date('m/d/Y') : date('m/d/Y', strtotime($date));
        if ($customerName === '') return ['ok' => false, 'error' => 'Customer (account holder) name is required.'];
        if ($payee === '') return ['ok' => false, 'error' => 'Payee is required.'];
        if ($amount <= 0) return ['ok' => false, 'error' => 'Amount must be more than $0.'];
        if ($order && abs($amount - (float)$order['order_total']) > 0.005
            && empty($body['confirm_amount_diff'])) {
            return ['ok' => false, 'error' => 'Amount differs from order #'
                . $ordersId . ' total. Tick the amount-differs confirmation if that is intended.'];
        }
        $draftData = [
            'draft_number' => 'PREVIEW',
            'customer_name' => $customerName,
            'address_lines' => $addressLines,
            'payee_name' => $payee,
            'amount' => $amount,
            'memo' => $memo,
            'date' => $date,
        ];
        if ($mode === 'preview') {
            $bytes = ZenxCheckComposerPdf::renderDraft($draftData,
                '000000000', '0000000000',
                $bankName !== '' ? $bankName : 'Sample Bank', $s, true);
            ZenxCheckComposerManager::audit($who, 'preview', $ordersId, 0,
                'Watermarked preview (sample bank numbers, Store Manager)');
            return ['ok' => true, 'filename' => 'check-draft-PREVIEW.pdf',
                'pdf_base64' => base64_encode($bytes)];
        }
        if ((string)$s['require_confirmations'] === '1') {
            foreach (['confirm_authorization' => 'signed authorization received',
                      'confirm_voided' => 'voided check / name match checked',
                      'confirm_amount' => 'amount matches the authorization'] as $k => $label) {
                if (empty($body[$k])) {
                    return ['ok' => false, 'error' => 'Please confirm: ' . $label . '.'];
                }
            }
        }
        $routing = preg_replace('/\D/', '', (string)($body['routing_number'] ?? ''));
        $account = ZenxCheckComposerManager::cleanAccount(
            (string)($body['account_number'] ?? ''));
        if (!ZenxCheckComposerManager::validRouting($routing)) {
            return ['ok' => false, 'error' => 'Routing number failed the ABA checksum - re-check the 9 digits on the voided check.'];
        }
        if (!ZenxCheckComposerManager::validAccount($account)) {
            return ['ok' => false, 'error' => 'Account number must be 4-17 digits - re-check it on the voided check.'];
        }
        $reprint = !empty($body['reprint']);
        $reprintReason = trim((string)($body['reprint_reason'] ?? ''));
        if ($reprint && empty($body['confirm_destroyed'])) {
            return ['ok' => false, 'error' => 'Reprint needs the confirmation that the first draft was destroyed/voided.'];
        }
        try {
            $draft = ZenxCheckComposerManager::claimDraft([
                'orders_id' => $ordersId,
                'customers_id' => $order ? (int)$order['customers_id'] : 0,
                'customer_name' => $customerName,
                'payee_name' => $payee,
                'amount' => $amount,
                'memo' => $memo,
            ], $who, $reprint, $reprintReason);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $draftData['draft_number'] = (string)$draft['draft_number'];
        try {
            $bytes = ZenxCheckComposerPdf::renderDraft(
                $draftData, $routing, $account, $bankName, $s, false);
        } catch (Throwable $e) {
            try {
                ZenxCheckComposerManager::transition((int)$draft['draft_id'],
                    'void', $who, ['reason' => 'PDF render failed - draft never printed']);
            } catch (Throwable $ignored) {
            }
            return ['ok' => false, 'error' => 'PDF could not be generated; draft #'
                . $draft['draft_number'] . ' was voided so nothing is outstanding.'];
        }
        // $routing/$account go out of scope here; nothing persists them.
        $recurringId = (int)($body['recurring_id'] ?? 0);
        if ($recurringId > 0) {
            ZenxCheckComposerManager::advanceRecurring($recurringId, $who);
        }
        $this->log('check_print', 'Draft #' . $draft['draft_number']
            . ($ordersId > 0 ? ' for order #' . $ordersId : '') . ' printed');
        return ['ok' => true, 'draft' => $draft,
            'filename' => 'check-draft-' . $draft['draft_number']
                . ($ordersId > 0 ? '-order-' . $ordersId : '') . '.pdf',
            'pdf_base64' => base64_encode($bytes)];
    }

    public function uploadMedia(array $body): array
    {
        global $db;
        $filename = (string)($body['filename'] ?? '');
        if ($filename === '') return ['ok' => false, 'error' => 'Missing filename'];
        // Flat images/ only: strip any directory parts, then sanitize.
        $name = basename(str_replace('\\', '/', $filename));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            return ['ok' => false, 'error' => "File type '.$ext' is not allowed (jpg, jpeg, png, gif, webp only)"];
        }
        $name = preg_replace('/[^A-Za-z0-9._-]/', '-', $name);
        $name = ltrim(str_replace('..', '.', $name), '.');
        if ($name === '' || pathinfo($name, PATHINFO_FILENAME) === ''
            || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== $ext) {
            return ['ok' => false, 'error' => 'Invalid filename'];
        }
        $data = base64_decode((string)($body['content_base64'] ?? ''), true);
        if ($data === false || $data === '') {
            return ['ok' => false, 'error' => 'Missing or invalid content_base64'];
        }
        if (strlen($data) > self::MAX_UPLOAD_BYTES) {
            return ['ok' => false, 'error' => 'File exceeds the 8 MB upload limit'];
        }
        // Always validate the bytes are a real image (not only when a
        // resize is requested), and that the image type matches the
        // file extension it will be stored under.
        $imgInfo = @getimagesizefromstring($data);
        if ($imgInfo === false) {
            return ['ok' => false, 'error' => 'Uploaded file is not a readable image'];
        }
        // IMAGETYPE_* values: 1=gif, 2=jpeg, 3=png, 18=webp.
        $typeExt = [1 => 'gif', 2 => 'jpg', 3 => 'png', 18 => 'webp'][$imgInfo[2]] ?? '';
        $wantExt = $ext === 'jpeg' ? 'jpg' : $ext;
        if ($typeExt === '' || $typeExt !== $wantExt) {
            return ['ok' => false, 'error' => 'Uploaded image data does not match the .'
                . $ext . ' filename (detected: ' . ($typeExt !== '' ? '.' . $typeExt : 'unknown type')
                . ') — rename the file or convert the image first'];
        }
        $resizeInfo = ['resized' => false, 'width' => $imgInfo[0], 'height' => $imgInfo[1]];
        if (isset($body['resize']) && is_array($body['resize'])) {
            $rz = $body['resize'];
            $maxW = max(0, min(10000, (int)($rz['max_width'] ?? 0)));
            $maxH = max(0, min(10000, (int)($rz['max_height'] ?? 0)));
            $quality = max(1, min(100, (int)($rz['quality'] ?? 85)));
            $format = strtolower(trim((string)($rz['format'] ?? '')));
            if ($format === 'jpeg') $format = 'jpg';
            if ($format === 'keep') $format = '';
            if ($format !== '' && !in_array($format, ['jpg', 'png', 'gif', 'webp'], true)) {
                return ['ok' => false, 'error' => "Resize format '.$format' is not allowed (jpg, png, gif, webp only)"];
            }
            $info = @getimagesizefromstring($data);
            if ($info === false) {
                return ['ok' => false, 'error' => 'Uploaded file is not a readable image'];
            }
            [$origW, $origH] = [$info[0], $info[1]];
            [$newW, $newH] = self::resizeDimensions($origW, $origH, $maxW, $maxH);
            $targetExt = $format !== '' ? $format : ($ext === 'jpeg' ? 'jpg' : $ext);
            $resizeInfo = ['resized' => false, 'width' => $origW, 'height' => $origH,
                'original_width' => $origW, 'original_height' => $origH,
                'format' => $targetExt];
            $needsWork = $newW !== $origW || $newH !== $origH || $targetExt !== $ext;
            if ($needsWork && extension_loaded('gd')) {
                $src = @imagecreatefromstring($data);
                if ($src === false) {
                    return ['ok' => false, 'error' => 'Uploaded file is not a readable image'];
                }
                $dst = imagecreatetruecolor($newW, $newH);
                if (in_array($targetExt, ['png', 'gif', 'webp'], true)) {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    $clear = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                    imagefilledrectangle($dst, 0, 0, $newW, $newH, $clear);
                } else {
                    $white = imagecolorallocate($dst, 255, 255, 255);
                    imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);
                }
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
                ob_start();
                $encoded = match ($targetExt) {
                    'png' => imagepng($dst, null, (int)round((100 - $quality) / 10)),
                    'gif' => imagegif($dst),
                    'webp' => function_exists('imagewebp')
                        ? imagewebp($dst, null, $quality) : false,
                    default => imagejpeg($dst, null, $quality),
                };
                $out = ob_get_clean();
                // No imagedestroy(): deprecated in PHP 8.5, no-op since 8.0.
                unset($src, $dst);
                if ($encoded && is_string($out) && $out !== '') {
                    $data = $out;
                    $name = pathinfo($name, PATHINFO_FILENAME) . '.' . $targetExt;
                    $resizeInfo['resized'] = true;
                    $resizeInfo['width'] = $newW;
                    $resizeInfo['height'] = $newH;
                } else {
                    $resizeInfo['resize_note'] = 'GD could not encode ' . $targetExt
                        . '; original stored unchanged';
                }
            } elseif ($needsWork) {
                $resizeInfo['resize_note'] = 'GD extension not available; original stored unchanged';
            }
        }
        if (!defined('DIR_FS_CATALOG')) {
            return ['ok' => false, 'error' => 'DIR_FS_CATALOG is not defined'];
        }
        $dir = rtrim(DIR_FS_CATALOG, '/\\') . '/images/';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return ['ok' => false, 'error' => 'Images folder does not exist and could not be created'];
        }
        $replacedExisting = is_file($dir . $name);
        if (@file_put_contents($dir . $name, $data) === false) {
            return ['ok' => false, 'error' => 'Could not write the image file (check folder permissions)'];
        }
        @chmod($dir . $name, 0644);
        $productId = (int)($body['product_id'] ?? 0);
        if ($productId > 0) {
            $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET products_image='"
                . zen_db_input($name) . "', products_last_modified=NOW() WHERE products_id=$productId");
            $this->clearDbCache();
        }
        $this->log('upload_media', $name . ($replacedExisting ? ' (replaced existing file)' : '')
            . ($productId > 0 ? " -> product $productId" : ''));
        return ['ok' => true, 'path' => $name, 'replaced_existing' => $replacedExisting]
            + $resizeInfo;
    }


    // ------------------------------------------------------------------
    // Additional images (filename-matching: basename_NN.ext beside main)
    // ------------------------------------------------------------------

    /** Main-image components for a product, or error array. */
    private function productImageParts(int $productId): array
    {
        global $db;
        if ($productId <= 0) return ['ok' => false, 'error' => 'Missing product id'];
        $r = $db->Execute("SELECT products_image, products_model FROM " . TABLE_PRODUCTS
            . " WHERE products_id=$productId LIMIT 1");
        if ($r->EOF) return ['ok' => false, 'error' => "Product $productId not found"];
        $image = trim(str_replace('\\', '/', (string)$r->fields['products_image']), '/');
        if ($image === '') {
            return ['ok' => false, 'error' => 'This product has no main picture yet — upload one first, then additional images can sit beside it.'];
        }
        $info = pathinfo($image);
        $ext = strtolower((string)($info['extension'] ?? ''));
        if ($ext === '' || ($info['filename'] ?? '') === '') {
            return ['ok' => false, 'error' => "Main picture '$image' has no usable filename/extension"];
        }
        $dir = ($info['dirname'] ?? '.') === '.' ? '' : trim($info['dirname'], '/') . '/';
        if (str_contains($dir, '..')) return ['ok' => false, 'error' => 'Invalid image path'];
        return ['ok' => true, 'id' => $productId,
            'model' => (string)$r->fields['products_model'],
            'image' => $image, 'dir' => $dir,
            'base' => $info['filename'], 'ext' => $ext];
    }

    /** Additional-image filenames (basename only) matching Zen Cart strict
     *  filename-matching: same folder, base_ prefix, same extension,
     *  excluding the main image and _MED/_LRG size variants. */
    private function scanAdditionalImages(array $parts): array
    {
        $absDir = rtrim(DIR_FS_CATALOG, '/\\') . '/images/' . $parts['dir'];
        $med = defined('IMAGE_SUFFIX_MEDIUM') ? IMAGE_SUFFIX_MEDIUM : '_MED';
        $lrg = defined('IMAGE_SUFFIX_LARGE') ? IMAGE_SUFFIX_LARGE : '_LRG';
        $out = [];
        if (!is_dir($absDir)) return $out;
        foreach (scandir($absDir) ?: [] as $file) {
            if ($file === '.' || $file === '..' || is_dir($absDir . $file)) continue;
            if (strcasecmp($file, basename($parts['image'])) === 0) continue;
            if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== $parts['ext']) continue;
            $stem = pathinfo($file, PATHINFO_FILENAME);
            if (stripos($stem, $parts['base'] . '_') !== 0) continue;
            $suffix = substr($stem, strlen($parts['base']) + 1);
            if ($suffix === '' || strcasecmp('_' . $suffix, $med) === 0
                || strcasecmp('_' . $suffix, $lrg) === 0) continue;
            $out[] = $file;
        }
        sort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    private function additionalImageItem(array $parts, string $file): array
    {
        $rel = $parts['dir'] . $file;
        $abs = rtrim(DIR_FS_CATALOG, '/\\') . '/images/' . $rel;
        return ['filename' => $file, 'path' => $rel,
            'url' => 'images/' . $rel,
            'size' => is_file($abs) ? (int)filesize($abs) : 0];
    }

    public function additionalImages(int $productId): array
    {
        $parts = $this->productImageParts($productId);
        if (!$parts['ok']) return $parts;
        $items = array_map(fn($f) => $this->additionalImageItem($parts, $f),
            $this->scanAdditionalImages($parts));
        return ['ok' => true, 'id' => $productId, 'model' => $parts['model'],
            'image' => $parts['image'], 'items' => $items];
    }

    /** Delete Image Handler (bmz_cache) thumbnails for one image path. */
    private function clearBmzCacheFor(string $relImage): void
    {
        $root = rtrim(DIR_FS_CATALOG, '/\\') . '/bmz_cache/';
        if (!is_dir($root)) return;
        // Cached name: path with / -> -, lowercased, dot before ext removed,
        // then .image.<W>x<H>.<ext> — e.g. powernail_images-foo_01jpg.image.125x125.jpg
        $cached = strtolower(str_replace('/', '-', trim($relImage, '/')));
        $cached = preg_replace('/\.([a-z0-9]+)$/', '$1', $cached);
        $letter = substr($cached, 0, 1);
        foreach (glob($root . $letter . '/' . $cached . '.image.*') ?: [] as $f) {
            if (is_file($f)) @unlink($f);
        }
    }

    public function uploadAdditionalImage(array $body): array
    {
        $productId = (int)($body['id'] ?? $body['product_id'] ?? 0);
        $parts = $this->productImageParts($productId);
        if (!$parts['ok']) return $parts;
        $data = base64_decode((string)($body['content_base64'] ?? $body['data'] ?? ''), true);
        if ($data === false || $data === '') {
            return ['ok' => false, 'error' => 'Missing or invalid content_base64'];
        }
        if (strlen($data) > self::MAX_UPLOAD_BYTES) {
            return ['ok' => false, 'error' => 'File exceeds the 8 MB upload limit'];
        }
        if (@getimagesizefromstring($data) === false) {
            return ['ok' => false, 'error' => 'Uploaded file is not a readable image'];
        }
        // Additional images must share the main image's extension to be
        // picked up by filename-matching. The app converts on resize; if
        // the bytes are another format, say so instead of storing a dud.
        $srcName = basename(str_replace('\\', '/', (string)($body['filename'] ?? '')));
        $srcExt = strtolower(pathinfo($srcName, PATHINFO_EXTENSION));
        if ($srcExt === 'jpeg') $srcExt = 'jpg';
        $mainExt = $parts['ext'] === 'jpeg' ? 'jpg' : $parts['ext'];
        if ($srcExt !== '' && $srcExt !== $mainExt) {
            return ['ok' => false, 'error' => "Additional images must match the main picture type (.$mainExt) — this file is .$srcExt. Turn on auto-resize format conversion or convert it first."];
        }
        $absDir = rtrim(DIR_FS_CATALOG, '/\\') . '/images/' . $parts['dir'];
        if (!is_dir($absDir) && !@mkdir($absDir, 0755, true)) {
            return ['ok' => false, 'error' => 'Image folder does not exist and could not be created'];
        }
        // Next free _NN suffix; never overwrite.
        $used = [];
        foreach ($this->scanAdditionalImages($parts) as $f) {
            if (preg_match('/_(\d+)\.[^.]+$/', $f, $m)) $used[(int)$m[1]] = true;
        }
        $n = 1;
        while (isset($used[$n])
            || file_exists($absDir . $parts['base'] . '_' . sprintf('%02d', $n) . '.' . $parts['ext'])) $n++;
        $name = $parts['base'] . '_' . sprintf('%02d', $n) . '.' . $parts['ext'];
        if (@file_put_contents($absDir . $name, $data, LOCK_EX) === false) {
            return ['ok' => false, 'error' => 'Could not write the image file (check folder permissions)'];
        }
        @chmod($absDir . $name, 0644);
        $this->clearBmzCacheFor($parts['dir'] . $name);
        $this->clearDbCache();
        $this->log('additional_image_upload', $parts['dir'] . $name . " -> product $productId");
        return ['ok' => true, 'item' => $this->additionalImageItem($parts, $name)]
            + $this->additionalImages($productId);
    }

    public function deleteAdditionalImage(array $body): array
    {
        $productId = (int)($body['id'] ?? $body['product_id'] ?? 0);
        $parts = $this->productImageParts($productId);
        if (!$parts['ok']) return $parts;
        $file = basename(str_replace('\\', '/', (string)($body['filename'] ?? '')));
        // Must be one of this product's scanned additional images — this
        // blocks deleting the main image or any other product's files.
        if ($file === '' || !in_array($file, $this->scanAdditionalImages($parts), true)) {
            return ['ok' => false, 'error' => "'$file' is not an additional image of this product"];
        }
        $abs = rtrim(DIR_FS_CATALOG, '/\\') . '/images/' . $parts['dir'] . $file;
        if (!@unlink($abs)) {
            return ['ok' => false, 'error' => 'Could not delete the image file (check folder permissions)'];
        }
        $this->clearBmzCacheFor($parts['dir'] . $file);
        $this->clearDbCache();
        $this->log('additional_image_delete', $parts['dir'] . $file . " (product $productId)");
        return ['ok' => true, 'deleted' => $file] + $this->additionalImages($productId);
    }

    // ------------------------------------------------------------------
    // v3.2.0 helpers
    // ------------------------------------------------------------------

    /** Column names whose values are never returned / never writable via generic paths. */
    public static function isSecretColumn(string $column): bool
    {
        // Identifier columns that merely contain "key" are not secrets.
        if (in_array(strtolower($column), ['page_key', 'unique_key',
                'configuration_key', 'language_key', 'menu_key'], true)) {
            return false;
        }
        return (bool)preg_match('/(password|passwd|admin_pass|prev_pass|pass_hash|'
            . 'reset_token|token|secret|apikey|api_key|signature|md5hash|txnkey|'
            . 'securitykey|p256dh|(^|_)auth($|_)|(^|_)key($|_)|private|cc_|'
            . 'credit_card|card_number|cvv|mfa)/i', $column);
    }

    /** Mask secret-named values in a DB row; also masks sensitive configuration values. */
    private function maskRow(array $row): array
    {
        $configKey = isset($row['configuration_key']) ? (string)$row['configuration_key'] : null;
        foreach ($row as $k => $v) {
            if ($v === null || $v === '') continue;
            if (self::isSecretColumn((string)$k)) { $row[$k] = self::MASK; continue; }
            if ($k === 'configuration_value' && $configKey !== null
                && self::isSensitiveConfigRow($configKey,
                    (string)($row['use_function'] ?? ''),
                    (string)($row['set_function'] ?? ''))) {
                $row[$k] = self::MASK;
            }
        }
        return $row;
    }

    private function catalogRoot(): string
    {
        if (defined('DIR_FS_CATALOG') && (string)DIR_FS_CATALOG !== '') {
            return rtrim((string)DIR_FS_CATALOG, '/\\');
        }
        return rtrim((string)getcwd(), '/\\');
    }

    /** Path relative to the catalog root when possible (never leaks server layout). */
    private function relPath(string $abs): string
    {
        $root = $this->catalogRoot();
        $absNorm = str_replace('\\', '/', $abs);
        $rootNorm = str_replace('\\', '/', $root);
        if (str_starts_with($absNorm, $rootNorm . '/')) {
            return substr($absNorm, strlen($rootNorm) + 1);
        }
        return basename($absNorm);
    }

    /** All table names in the current database. */
    private function allTables(): array
    {
        global $db;
        $names = [];
        $r = $db->Execute("SHOW TABLES");
        while (!$r->EOF) {
            $vals = array_values($r->fields);
            if (isset($vals[0])) $names[] = (string)$vals[0];
            $r->MoveNext();
        }
        sort($names, SORT_STRING | SORT_FLAG_CASE);
        return $names;
    }

    /** Resolve a table name case-insensitively against SHOW TABLES, or null. */
    private function resolveTable(string $name): ?string
    {
        foreach ($this->allTables() as $t) {
            if (strcasecmp($t, $name) === 0) return $t;
        }
        return null;
    }

    /** First existing table among candidate stock names (prefixed forms tried too). */
    private function firstTable(array $stockNames): ?string
    {
        foreach ($stockNames as $n) {
            $t = $this->resolveTable(DB_PREFIX . $n) ?? $this->resolveTable($n);
            if ($t !== null) return $t;
        }
        return null;
    }

    /** SELECT * rows (masked), capped. Table must already be validated. */
    private function genericRows(string $table, int $limit = 1000, string $where = '',
                                 string $order = ''): array
    {
        global $db;
        $limit = max(1, min(5000, $limit));
        $sql = "SELECT * FROM `" . str_replace('`', '', $table) . "`"
            . ($where !== '' ? " WHERE $where" : '')
            . ($order !== '' ? " ORDER BY $order" : '')
            . " LIMIT $limit";
        $r = $db->Execute($sql);
        return $this->rows($r, fn(array $f): array => $this->maskRow($f));
    }

    /**
     * INSERT only columns that exist, are not secret-named (unless explicitly
     * allowed, e.g. a freshly hashed password), with type-checked literals.
     * Null values are skipped so column defaults apply. Returns insert id.
     */
    private function insertFiltered(string $table, array $data, array $allowSecretCols = []): int
    {
        global $db;
        $cols = $this->tableColumns($table);
        $names = []; $lits = [];
        foreach ($data as $col => $value) {
            if (!isset($cols[$col]) || $value === null) continue;
            if (self::isSecretColumn((string)$col)
                && !in_array($col, $allowSecretCols, true)) continue;
            if ($value === '' && preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|numeric|float|double)/',
                    strtolower($cols[$col]['type']))) continue;
            $names[] = "`$col`";
            $lits[] = $this->fieldLiteral($cols[$col], is_bool($value) ? (int)$value : $value, (string)$col);
        }
        // Strict SQL mode rejects INSERTs that omit a NOT NULL column with
        // no default (e.g. orders_products_attributes.products_prid on a
        // stock store). Fill any such column we were not given with its
        // type's zero value instead of failing the whole write.
        foreach ($cols as $col => $meta) {
            if (isset($data[$col]) && $data[$col] !== null && $data[$col] !== '') continue;
            if ($meta['null'] || $meta['default'] !== null) continue;
            if (stripos($meta['extra'], 'auto_increment') !== false) continue;
            if (self::isSecretColumn((string)$col)
                && !in_array($col, $allowSecretCols, true)) continue;
            if (in_array("`$col`", $names, true)) continue;
            $type = strtolower($meta['type']);
            $zero = preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|numeric|float|double|real|bit|year)/', $type) ? 0
                : (str_starts_with($type, 'datetime') || str_starts_with($type, 'timestamp') ? '1000-01-01 00:00:00'
                : (str_starts_with($type, 'date') ? '1000-01-01'
                : (str_starts_with($type, 'time') ? '00:00:00' : '')));
            $names[] = "`$col`";
            $lits[] = $this->fieldLiteral($meta, $zero, (string)$col);
        }
        if ($names === []) throw new InvalidArgumentException("Nothing to insert into $table");
        $db->Execute("INSERT INTO `" . str_replace('`', '', $table) . "` ("
            . implode(',', $names) . ") VALUES (" . implode(',', $lits) . ")");
        return (int)$db->Insert_ID();
    }

    /** UPDATE counterpart of insertFiltered(); $where is a pre-built safe clause. */
    private function updateFiltered(string $table, string $where, array $data,
                                    array $allowSecretCols = []): void
    {
        global $db;
        $cols = $this->tableColumns($table);
        $sets = [];
        foreach ($data as $col => $value) {
            if (!isset($cols[$col])) continue;
            if (self::isSecretColumn((string)$col)
                && !in_array($col, $allowSecretCols, true)) continue;
            if ($value === '' && preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|numeric|float|double)/',
                    strtolower($cols[$col]['type']))) {
                $value = $cols[$col]['null'] ? null : 0;
            }
            $sets[] = "`$col`=" . $this->fieldLiteral($cols[$col],
                is_bool($value) ? (int)$value : $value, (string)$col);
        }
        if ($sets === []) return;
        $db->Execute("UPDATE `" . str_replace('`', '', $table) . "` SET "
            . implode(',', $sets) . " WHERE $where");
    }

    /** Raw configuration value by full key (for ZENX_SM_AUTOBACKUP_* keys). */
    private function configRaw(string $key, $default = null)
    {
        global $db;
        $r = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key='" . zen_db_input($key) . "' LIMIT 1");
        return $r->EOF ? $default : $r->fields['configuration_value'];
    }

    private function saveConfigRaw(string $key, string $value, string $title = ''): void
    {
        global $db;
        if ($this->configRaw($key) === null) {
            $db->Execute("INSERT INTO " . TABLE_CONFIGURATION
                . " (configuration_title, configuration_key, configuration_value,"
                . " configuration_description, configuration_group_id, sort_order)"
                . " VALUES ('" . zen_db_input($title !== '' ? $title : $key) . "', '"
                . zen_db_input($key) . "', '" . zen_db_input($value)
                . "', 'zenX Store Manager', " . $this->configGroupId() . ", 90)");
        } else {
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='"
                . zen_db_input($value) . "' WHERE configuration_key='"
                . zen_db_input($key) . "'");
        }
    }

    /** Send mail via zen_mail() when available, else mail(). Returns [sent, via]. */
    private function sendEmail(string $to, string $subject, string $body,
                               string $toName = ''): array
    {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Invalid email address '$to'");
        }
        $subject = trim($subject) !== '' ? trim($subject) : '(no subject)';
        $fromName = defined('STORE_NAME') ? (string)STORE_NAME : 'Store';
        $fromEmail = defined('EMAIL_FROM') && filter_var(EMAIL_FROM, FILTER_VALIDATE_EMAIL)
            ? (string)EMAIL_FROM : $to;
        if (function_exists('zen_mail')) {
            $block = ['EMAIL_MESSAGE_HTML' => nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'))];
            $ok = false;
            try {
                $ok = (bool)zen_mail($toName !== '' ? $toName : $to, $to, $subject, $body,
                    $fromName, $fromEmail, $block, 'default');
            } catch (Throwable $e) {
                $ok = false;
            }
            return [$ok, 'zen_mail'];
        }
        $headers = "From: $fromName <$fromEmail>\r\nContent-Type: text/plain; charset=utf-8";
        return [(bool)@mail($to, $subject, $body, $headers), 'mail'];
    }

    // ------------------------------------------------------------------
    // Email templates (v3.2.0)
    // Zen Cart installs keep templates in webroot email/ (email_template_*.html,
    // email_common.css, header/footer pieces) and/or includes/email_templates/;
    // template overrides may add includes/templates/<tpl>/email[/_templates].
    // ------------------------------------------------------------------

    /** Directories searched for email templates (existing ones only). */
    private function emailTemplateDirs(): array
    {
        $root = $this->catalogRoot();
        $candidates = [
            $root . '/email',
            $root . '/includes/email_templates',
        ];
        foreach (glob($root . '/includes/templates/*/email', GLOB_ONLYDIR) ?: [] as $d) {
            $candidates[] = $d;
        }
        foreach (glob($root . '/includes/templates/*/email_templates', GLOB_ONLYDIR) ?: [] as $d) {
            $candidates[] = $d;
        }
        foreach (glob($root . '/zc_plugins/*/*/catalog/email', GLOB_ONLYDIR) ?: [] as $d) {
            $candidates[] = $d;
        }
        foreach (glob($root . '/zc_plugins/*/*/catalog/includes/email_templates', GLOB_ONLYDIR) ?: [] as $d) {
            $candidates[] = $d;
        }
        $dirs = [];
        foreach (array_unique($candidates) as $d) {
            if (is_dir($d)) $dirs[] = $d;
        }
        return $dirs;
    }

    /** Discovered templates keyed by id (= path relative to catalog root). */
    private function discoverEmailTemplates(): array
    {
        $found = [];
        foreach ($this->emailTemplateDirs() as $dir) {
            foreach (scandir($dir) ?: [] as $file) {
                $abs = $dir . '/' . $file;
                if (!is_file($abs)) continue;
                $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                if (!in_array($ext, ['html', 'htm', 'txt', 'css'], true)) continue;
                if (in_array(strtolower($file), ['index.html', 'index.htm'], true)) continue;
                if (str_contains($file, '.bak')) continue;
                $id = $this->relPath($abs);
                if (isset($found[$id])) continue;
                $stem = pathinfo($file, PATHINFO_FILENAME);
                $kind = 'template';
                if (preg_match('/header/i', $stem)) $kind = 'header';
                elseif (preg_match('/footer/i', $stem)) $kind = 'footer';
                elseif ($ext === 'css') $kind = 'css';
                $found[$id] = ['abs' => $abs, 'id' => $id, 'name' => $stem,
                    'path' => $id, 'kind' => $kind,
                    'type' => $ext === 'css' ? 'css'
                        : (in_array($ext, ['html', 'htm'], true) ? 'html' : 'text')];
            }
        }
        ksort($found);
        return $found;
    }

    /** GET email_templates */
    public function emailTemplates(): array
    {
        $items = [];
        foreach ($this->discoverEmailTemplates() as $t) {
            $content = (string)@file_get_contents($t['abs']);
            $placeholders = [];
            if (preg_match_all('/\$[A-Za-z_][A-Za-z0-9_]*/', $content, $m)) {
                $placeholders = array_values(array_unique($m[0]));
                sort($placeholders);
            }
            $items[] = [
                'id' => $t['id'], 'name' => $t['name'], 'path' => $t['path'],
                'type' => $t['type'], 'kind' => $t['kind'],
                'content' => $content,
                'modified' => date('Y-m-d H:i:s', (int)@filemtime($t['abs'])),
                'writable' => is_writable($t['abs']),
                'size' => (int)@filesize($t['abs']),
                'placeholders' => $placeholders,
            ];
        }
        $dirs = array_map(fn(string $d): string => $this->relPath($d),
            $this->emailTemplateDirs());
        return ['ok' => true, 'items' => $items, 'dirs' => $dirs];
    }

    /** POST email_template_save {id, content} — id must be a discovered template. */
    public function emailTemplateSave(array $body): array
    {
        $id = (string)($body['id'] ?? '');
        $templates = $this->discoverEmailTemplates();
        if (!isset($templates[$id])) {
            return ['ok' => false, 'error' => "Unknown email template '$id' "
                . '(ids come from the email_templates action; arbitrary paths are refused)'];
        }
        if (!isset($body['content']) || !is_string($body['content'])) {
            return ['ok' => false, 'error' => 'Expected JSON {id, content}'];
        }
        if (strlen($body['content']) > 2097152) {
            return ['ok' => false, 'error' => 'Template content exceeds 2 MB'];
        }
        $abs = $templates[$id]['abs'];
        if (!is_writable($abs)) {
            return ['ok' => false, 'error' => "Template $id is not writable by the web server"];
        }
        // Timestamped backup beside the template; fall back to the backups dir.
        $stamp = date('Ymd-His');
        $backupAbs = $abs . '.bak-' . $stamp;
        if (!@copy($abs, $backupAbs)) {
            $dir = $this->backupDir() . '/email_templates';
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $backupAbs = $dir . '/' . basename($abs) . '.bak-' . $stamp;
            if (!@copy($abs, $backupAbs)) {
                return ['ok' => false, 'error' => 'Could not back up the original template; nothing written'];
            }
        }
        if (@file_put_contents($abs, $body['content'], LOCK_EX) === false) {
            return ['ok' => false, 'error' => "Could not write template $id"];
        }
        $backup = $this->relPath($backupAbs);
        $this->log('email_template_save', $id . ' backup ' . $backup);
        return ['ok' => true, 'id' => $id, 'backup' => $backup,
            'modified' => date('Y-m-d H:i:s', (int)@filemtime($abs))];
    }

    /** POST email_template_test {id,to,subject,body} */
    public function emailTemplateTest(array $body): array
    {
        $id = (string)($body['id'] ?? '');
        $templates = $this->discoverEmailTemplates();
        if ($id !== '' && !isset($templates[$id])) {
            return ['ok' => false, 'error' => "Unknown email template '$id'"];
        }
        $to = trim((string)($body['to'] ?? ''));
        $subject = trim((string)($body['subject'] ?? '')) ?: 'Email template test';
        $text = (string)($body['body'] ?? '');
        if ($text === '' && $id !== '') {
            $text = strip_tags((string)@file_get_contents($templates[$id]['abs']));
        }
        if ($text === '') $text = 'This is a test email from zenX Store Manager.';
        [$sent, $via] = $this->sendEmail($to, $subject, $text);
        $this->log('email_template_test', ($id !== '' ? $id . ' ' : '') . 'to ' . $to
            . ' via ' . $via . ($sent ? '' : ' FAILED'));
        return ['ok' => $sent, 'sent' => $sent, 'via' => $via, 'to' => $to,
            'error' => $sent ? null : 'Mail send failed'];
    }

    // ------------------------------------------------------------------
    // Orders: detail / create / update / delete / email (v3.2.0)
    // ------------------------------------------------------------------

    private function orderStatusName(int $statusId): string
    {
        global $db;
        $r = $db->Execute("SELECT orders_status_name AS name FROM " . TABLE_ORDERS_STATUS
            . " WHERE orders_status_id=$statusId AND language_id=" . $this->languageId()
            . " LIMIT 1");
        return $r->EOF ? '' : (string)$r->fields['name'];
    }

    /** GET order_detail?id= */
    public function orderDetail(int $id): array
    {
        global $db;
        if ($id <= 0) throw new InvalidArgumentException('order id required');
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $r = $db->Execute("SELECT * FROM $orders WHERE orders_id=$id LIMIT 1");
        if ($r->EOF) throw new InvalidArgumentException("Order $id not found");
        // Strip card/secret fields entirely (never masked-and-shown).
        $order = [];
        foreach ($r->fields as $k => $v) {
            if (self::isSecretColumn((string)$k)) continue;
            $order[$k] = $v;
        }
        $order['status_name'] = $this->orderStatusName((int)($order['orders_status'] ?? 0));

        $products = [];
        $op = $this->tbl('TABLE_ORDERS_PRODUCTS', 'orders_products');
        $opa = $this->tbl('TABLE_ORDERS_PRODUCTS_ATTRIBUTES', 'orders_products_attributes');
        if ($this->tableExists($op)) {
            $pr = $db->Execute("SELECT * FROM $op WHERE orders_id=$id ORDER BY orders_products_id");
            $products = $this->rows($pr, fn(array $f): array => $this->maskRow($f));
            if ($this->tableExists($opa)) {
                $byOrdersProduct = $this->columnExists($opa, 'orders_products_id');
                foreach ($products as $i => $p) {
                    $where = $byOrdersProduct
                        ? "orders_products_id=" . (int)$p['orders_products_id']
                        : "orders_id=$id AND products_id=" . (int)($p['products_id'] ?? 0);
                    $ar = $db->Execute("SELECT * FROM $opa WHERE $where");
                    $products[$i]['attributes'] = $this->rows($ar,
                        fn(array $f): array => $this->maskRow($f));
                }
            }
        }
        $totals = [];
        $ot = $this->tbl('TABLE_ORDERS_TOTAL', 'orders_total');
        if ($this->tableExists($ot)) {
            $tr = $db->Execute("SELECT * FROM $ot WHERE orders_id=$id ORDER BY sort_order, orders_total_id");
            $totals = $this->rows($tr, fn(array $f): array => $this->maskRow($f));
        }
        if (($order['payment_module_code'] ?? '') === 'GV/DC'
            || ($order['payment_method'] ?? '') === 'Gift Certificate/Coupon') {
            $classes = array_column($totals, 'class');
            $hasSc = in_array('ot_zenx_store_credit', $classes, true)
                || in_array('ot_sc', $classes, true);
            if ($hasSc && !in_array('ot_gv', $classes, true)) {
                $order['payment_method'] = 'Store Credit';
                $order['payment_module_code'] = 'ot_zenx_store_credit';
            }
        }
        $history = [];
        $osh = $this->tbl('TABLE_ORDERS_STATUS_HISTORY', 'orders_status_history');
        if ($this->tableExists($osh)) {
            $hr = $db->Execute("SELECT h.*, COALESCE(s.orders_status_name,'') AS status_name"
                . " FROM $osh h LEFT JOIN " . TABLE_ORDERS_STATUS
                . " s ON s.orders_status_id=h.orders_status_id AND s.language_id="
                . $this->languageId() . " WHERE h.orders_id=$id ORDER BY h.date_added, h.orders_status_history_id");
            $history = $this->rows($hr, fn(array $f): array => $this->maskRow($f));
        }
        $addr = static function (string $prefix) use ($order): array {
            return [
                'name' => (string)($order[$prefix . '_name'] ?? ''),
                'company' => (string)($order[$prefix . '_company'] ?? ''),
                'street_address' => (string)($order[$prefix . '_street_address'] ?? ''),
                'suburb' => (string)($order[$prefix . '_suburb'] ?? ''),
                'city' => (string)($order[$prefix . '_city'] ?? ''),
                'postcode' => (string)($order[$prefix . '_postcode'] ?? ''),
                'state' => (string)($order[$prefix . '_state'] ?? ''),
                'country' => (string)($order[$prefix . '_country'] ?? ''),
            ];
        };
        $addresses = [
            'customer' => $addr('customers') + [
                'telephone' => (string)($order['customers_telephone'] ?? ''),
                'email' => (string)($order['customers_email_address'] ?? ''),
            ],
            'delivery' => $addr('delivery'),
            'billing' => $addr('billing'),
        ];
        return ['ok' => true, 'id' => $id, 'order' => $order, 'products' => $products,
            'totals' => $totals, 'history' => $history, 'status_history' => $history,
            'addresses' => $addresses];
    }

    /** Normalize an address array from the app (several alias spellings accepted). */
    private function normalizeAddress(array $a, array $fallback = []): array
    {
        $pick = static function (array $src, array $keys) {
            foreach ($keys as $k) {
                if (isset($src[$k]) && trim((string)$src[$k]) !== '') return trim((string)$src[$k]);
            }
            return '';
        };
        $name = $pick($a, ['name']);
        if ($name === '') {
            $name = trim($pick($a, ['firstname', 'first_name']) . ' '
                . $pick($a, ['lastname', 'last_name']));
        }
        $out = [
            'name' => $name,
            'company' => $pick($a, ['company']),
            'street_address' => $pick($a, ['street_address', 'address', 'address1', 'street']),
            'suburb' => $pick($a, ['suburb', 'address2']),
            'city' => $pick($a, ['city']),
            'postcode' => $pick($a, ['postcode', 'zip', 'postal_code']),
            'state' => $pick($a, ['state', 'zone']),
            'country' => $pick($a, ['country']),
        ];
        foreach ($out as $k => $v) {
            if ($v === '' && isset($fallback[$k])) $out[$k] = (string)$fallback[$k];
        }
        return $out;
    }

    /**
     * Validate/normalize order items and compute money server-side.
     * Item: {products_id, name, model, price, quantity, tax (percent),
     *        attributes:[{name, value, price, prefix}]}.
     * final_price = price + attribute price adjustments (prefix +/-).
     * Returns [items, subtotal, taxTotal].
     */
    private function normalizeOrderItems(array $items): array
    {
        global $db;
        if ($items === []) throw new InvalidArgumentException('Order needs at least one item');
        if (count($items) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('Too many items (max ' . self::MAX_ITEMS . ')');
        }
        $out = []; $subtotal = 0.0; $taxTotal = 0.0;
        foreach ($items as $it) {
            if (!is_array($it)) throw new InvalidArgumentException('Order item is not an object');
            $pid = (int)($it['products_id'] ?? $it['id'] ?? 0);
            $name = trim((string)($it['name'] ?? ''));
            $model = trim((string)($it['model'] ?? ''));
            $price = isset($it['price']) ? (float)$it['price'] : null;
            if ($pid > 0 && ($name === '' || $model === '' || $price === null)) {
                $r = $db->Execute("SELECT p.products_model AS model, p.products_price AS price,"
                    . " COALESCE(pd.products_name,'') AS name FROM " . TABLE_PRODUCTS . " p"
                    . " LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION
                    . " pd ON pd.products_id=p.products_id AND pd.language_id="
                    . $this->languageId() . " WHERE p.products_id=$pid LIMIT 1");
                if (!$r->EOF) {
                    if ($name === '') $name = (string)$r->fields['name'];
                    if ($model === '') $model = (string)$r->fields['model'];
                    if ($price === null) $price = (float)$r->fields['price'];
                }
            }
            if ($name === '') throw new InvalidArgumentException('Order item name is required (or a valid products_id)');
            $price = max(0.0, (float)($price ?? 0));
            // Fractional quantities are real (flooring by the foot):
            // never truncate them to whole numbers.
            $qtyRaw = $it['quantity'] ?? $it['qty'] ?? 1;
            if (!is_numeric($qtyRaw) || (float)$qtyRaw <= 0) {
                throw new InvalidArgumentException('Order item quantity must be greater than zero');
            }
            $qty = round((float)$qtyRaw, 4);
            $tax = max(0.0, (float)($it['tax'] ?? 0));
            $onetime = round(max(0.0, (float)($it['onetime_charges']
                ?? $it['onetime'] ?? 0)), 2);
            $attrs = [];
            $final = $price;
            $rawAttrs = $it['attributes'] ?? null;
            if (is_string($rawAttrs) && trim($rawAttrs) !== '') {
                $rawAttrs = [];
                foreach (preg_split('/[;\n]+/', (string)$it['attributes']) as $pair) {
                    $pair = trim($pair);
                    if ($pair === '') continue;
                    $pos = strpos($pair, ':');
                    $rawAttrs[] = $pos === false
                        ? ['name' => 'Option', 'value' => $pair]
                        : ['name' => trim(substr($pair, 0, $pos)),
                           'value' => trim(substr($pair, $pos + 1))];
                }
            }
            foreach (is_array($rawAttrs) ? $rawAttrs : [] as $at) {
                if (!is_array($at)) continue;
                $aPrice = (float)($at['price'] ?? 0);
                $prefix = in_array((string)($at['prefix'] ?? '+'), ['+', '-'], true)
                    ? (string)($at['prefix'] ?? '+') : '+';
                $final += $prefix === '-' ? -$aPrice : $aPrice;
                $attrs[] = [
                    'name' => substr(trim((string)($at['name'] ?? $at['option'] ?? '')), 0, 255),
                    'value' => substr(trim((string)($at['value'] ?? '')), 0, 255),
                    'price' => $aPrice, 'prefix' => $prefix,
                    'onetime' => round(max(0.0, (float)($at['onetime']
                        ?? $at['attributes_price_onetime'] ?? 0)), 2),
                ];
            }
            $final = max(0.0, round($final, 4));
            $subtotal += $final * $qty + $onetime;
            $taxTotal += $final * $qty * $tax / 100;
            $out[] = ['products_id' => $pid, 'name' => substr($name, 0, 255),
                'model' => substr($model, 0, 64), 'price' => $price,
                'final_price' => $final, 'quantity' => $qty, 'tax' => $tax,
                'onetime_charges' => $onetime,
                'attributes' => $attrs];
        }
        return [$out, round($subtotal, 2), round($taxTotal, 2)];
    }

    /**
     * Replace an order's product/attribute/total rows; returns
     * [subtotal, tax, shipping, total]. $preserveRows are existing
     * orders_total rows (coupon, gift certificate, group discount,
     * fees, ...) carried over untouched: their signed values are part
     * of the recomputed total and the rows are re-inserted as-is.
     * Only call this when the items themselves are being replaced —
     * a shipping-only edit must not rebuild the lines at all.
     */
    private function writeOrderLines(int $orderId, array $items, array $shipping,
                                     float $discount, string $currency,
                                     array $preserveRows = []): array
    {
        global $db;
        [$lines, $subtotal, $taxTotal] = $this->normalizeOrderItems($items);
        $shipCost = round(max(0.0, (float)($shipping['cost'] ?? 0)), 2);
        $shipTitle = trim((string)($shipping['title'] ?? ''));
        $discount = round(max(0.0, $discount), 2);
        $preservedValue = 0.0;
        foreach ($preserveRows as $row) $preservedValue += (float)($row['value'] ?? 0);
        $total = round($subtotal + $taxTotal + $shipCost - $discount
            + $preservedValue, 2);

        $op = $this->tbl('TABLE_ORDERS_PRODUCTS', 'orders_products');
        $opa = $this->tbl('TABLE_ORDERS_PRODUCTS_ATTRIBUTES', 'orders_products_attributes');
        $ot = $this->tbl('TABLE_ORDERS_TOTAL', 'orders_total');
        if ($this->tableExists($opa) && $this->columnExists($opa, 'orders_id')) {
            $db->Execute("DELETE FROM $opa WHERE orders_id=$orderId");
        }
        if ($this->tableExists($op)) $db->Execute("DELETE FROM $op WHERE orders_id=$orderId");
        if ($this->tableExists($ot)) $db->Execute("DELETE FROM $ot WHERE orders_id=$orderId");

        foreach ($lines as $line) {
            $opId = $this->insertFiltered($op, [
                'orders_id' => $orderId,
                'products_id' => $line['products_id'],
                'products_model' => $line['model'],
                'products_name' => $line['name'],
                'products_price' => $line['price'],
                'final_price' => $line['final_price'],
                'products_tax' => $line['tax'],
                'products_quantity' => $line['quantity'],
                'products_prid' => (string)$line['products_id'],
                'onetime_charges' => $line['onetime_charges'] ?? 0,
            ]);
            if ($this->tableExists($opa)) {
                foreach ($line['attributes'] as $at) {
                    $this->insertFiltered($opa, [
                        'orders_id' => $orderId,
                        'orders_products_id' => $opId,
                        'products_options' => $at['name'],
                        'products_options_values' => $at['value'],
                        'options_values_price' => $at['price'],
                        'price_prefix' => $at['prefix'],
                        'product_attribute_is_free' => 0,
                        'products_attributes_weight' => 0,
                        'products_attributes_weight_prefix' => '+',
                        'attributes_discounted' => 1,
                        'attributes_price_base_included' => 1,
                        'attributes_price_onetime' => $at['onetime'] ?? 0,
                        'products_prid' => (string)$line['products_id'],
                    ]);
                }
            }
        }
        $fmt = static fn(float $v): string =>
            ($currency === 'USD' ? '$' : $currency . ' ') . number_format($v, 2);
        $totalRows = [
            ['ot_subtotal', 'Sub-Total:', $subtotal, 100],
        ];
        if ($shipTitle !== '' || $shipCost > 0) {
            $totalRows[] = ['ot_shipping', ($shipTitle !== '' ? $shipTitle : 'Shipping') . ':', $shipCost, 200];
        }
        if ($discount > 0) $totalRows[] = ['ot_discount', 'Discount:', -$discount, 250];
        if ($taxTotal > 0) $totalRows[] = ['ot_tax', 'Tax:', $taxTotal, 300];
        foreach ($preserveRows as $row) {
            $totalRows[] = [(string)($row['class'] ?? ''), (string)($row['title'] ?? ''),
                (float)($row['value'] ?? 0), (int)($row['sort_order'] ?? 500),
                (string)($row['text'] ?? '')];
        }
        $totalRows[] = ['ot_total', 'Total:', $total, 999];
        // Display order follows sort_order; keep it stable for ties.
        usort($totalRows, static fn(array $a, array $b): int => $a[3] <=> $b[3]);
        if ($this->tableExists($ot)) {
            foreach ($totalRows as $row) {
                [$class, $title, $value, $sort] = $row;
                $this->insertFiltered($ot, [
                    'orders_id' => $orderId, 'title' => $title,
                    // Preserved rows keep their original formatted text.
                    'text' => ($row[4] ?? '') !== '' ? $row[4] : $fmt($value),
                    'value' => $value,
                    'class' => $class, 'sort_order' => $sort,
                ]);
            }
        }
        return [$subtotal, $taxTotal, $shipCost, $total];
    }

    private function addOrderHistory(int $orderId, int $statusId, string $comments,
                                     bool $notify): void
    {
        $osh = $this->tbl('TABLE_ORDERS_STATUS_HISTORY', 'orders_status_history');
        if (!$this->tableExists($osh)) return;
        $this->insertFiltered($osh, [
            'orders_id' => $orderId,
            'orders_status_id' => $statusId,
            'date_added' => date('Y-m-d H:i:s'),
            'customer_notified' => $notify ? 1 : 0,
            'comments' => substr($comments, 0, 2000),
        ]);
    }


    /**
     * Is this a quote (no sale yet)? Quote orders must not decrement
     * shelf stock or record a payment. Detected from the payment
     * method / status name the app sends ("Quote Only ..."), so it
     * works on stores whose quote status id differs.
     */
    private function isQuoteOrder(string $paymentMethod, int $statusId): bool
    {
        if (stripos($paymentMethod, 'quote') !== false) return true;
        global $db;
        $os = $this->tbl('TABLE_ORDERS_STATUS', 'orders_status');
        if ($statusId > 0 && $this->tableExists($os)) {
            $r = $db->Execute("SELECT orders_status_name FROM $os"
                . " WHERE orders_status_id=$statusId AND language_id="
                . $this->languageId() . " LIMIT 1");
            if (!$r->EOF && stripos((string)$r->fields['orders_status_name'], 'quote') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Adjust shelf stock for order lines: $sign -1 decrements (sale),
     * +1 restocks (delete / quantity reduced on edit). Mirrors core
     * checkout (STOCK_LIMITED, products_ordered, sold-out status),
     * with one store-truth guard: products flagged ships_from_vendor
     * (when that column exists) are not shelf stock — their quantity
     * is not decremented, so a drop-ship sale cannot drive it
     * negative. Returns human-readable adjustments for the history.
     */
    private function adjustStockForLines(array $lines, int $sign,
                                         bool $force = false): array
    {
        global $db;
        $done = [];
        // $force = this order is known to have decremented stock (the
        // order_create marker), so undo/redo the difference even if
        // STOCK_LIMITED has since been switched off.
        if (!$force
            && (string)$this->configRaw('STOCK_LIMITED', 'true') !== 'true') return $done;
        $products = $this->tbl('TABLE_PRODUCTS', 'products');
        if (!$this->tableExists($products)) return $done;
        $hasVendorFlag = $this->columnExists($products, 'ships_from_vendor');
        $hasOrdered = $this->columnExists($products, 'products_ordered');
        // Checkout never decrements virtual products. The marker path
        // ($force) still adjusts them, to undo exactly what the old
        // code took off such an order.
        $virtualGuard = (!$force && $this->columnExists($products, 'products_virtual'))
            ? " AND COALESCE(products_virtual,0)=0" : '';
        // Aggregate duplicate lines for the same product.
        $byPid = []; $models = [];
        foreach ($lines as $line) {
            $pid = (int)($line['products_id'] ?? 0);
            $qty = (float)($line['quantity'] ?? $line['products_quantity'] ?? 0);
            if ($pid <= 0 || $qty == 0.0) continue;
            $byPid[$pid] = ($byPid[$pid] ?? 0.0) + $qty;
            $models[$pid] = (string)($line['model'] ?? $line['products_model'] ?? $pid);
        }
        $num = static fn(float $v): string =>
            rtrim(rtrim(sprintf('%.4F', $v), '0'), '.') ?: '0';
        foreach ($byPid as $pid => $qty) {
            if ($qty == 0.0) continue;
            $delta = $sign * $qty; // quantity change to apply
            $deltaSql = $num($delta);
            $vendorGuard = $hasVendorFlag ? " AND COALESCE(ships_from_vendor,0)=0" : '';
            $sets = "products_quantity = products_quantity + ($deltaSql)";
            if ($hasOrdered) {
                $sets .= ", products_ordered = products_ordered + (" . $num(-$delta) . ")";
            }
            if ($delta < 0
                && (string)$this->configRaw('SHOW_PRODUCTS_SOLD_OUT', '1') === '0'
                && $this->columnExists($products, 'products_status')) {
                // Core checkout: hide the product when stock runs out.
                $sets .= ", products_status = CASE WHEN products_quantity + ($deltaSql) <= 0"
                    . " THEN 0 ELSE products_status END";
            }
            $db->Execute("UPDATE $products SET $sets WHERE products_id=$pid"
                . "$vendorGuard$virtualGuard LIMIT 1");
            if ((int)$db->affectedRows() > 0) {
                $done[] = ($models[$pid] ?? $pid) . ' x' . $num(abs($qty));
            }
        }
        if ($done !== []) $this->clearDbCache();
        return $done;
    }

    /** Did order_create decrement stock for this order (history marker)? */
    private function orderStockWasDecremented(int $orderId): bool
    {
        return $this->orderStockMarker($orderId) === true;
    }

    /**
     * Stock marker state for an order: true = this plugin decremented
     * stock at creation, false = it explicitly did not (quote,
     * decrement_stock off, STOCK_LIMITED off), null = no marker, i.e.
     * a checkout/POS order whose stock checkout itself decremented
     * when STOCK_LIMITED is on.
     */
    private function orderStockMarker(int $orderId): ?bool
    {
        global $db;
        $osh = $this->tbl('TABLE_ORDERS_STATUS_HISTORY', 'orders_status_history');
        if (!$this->tableExists($osh)) return null;
        $r = $db->Execute("SELECT comments FROM $osh WHERE orders_id=$orderId"
            . " AND (comments LIKE '%[zenx-stock-decremented]%'"
            . " OR comments LIKE '%[zenx-stock-not-decremented]%')"
            . " ORDER BY orders_status_history_id DESC LIMIT 1");
        if ($r->EOF) return null;
        return str_contains((string)$r->fields['comments'],
            '[zenx-stock-not-decremented]') ? false : true;
    }

    /** Current order lines as [products_id, quantity, model] rows. */
    private function currentOrderLines(int $orderId): array
    {
        global $db;
        $op = $this->tbl('TABLE_ORDERS_PRODUCTS', 'orders_products');
        if (!$this->tableExists($op)) return [];
        $out = [];
        // ExecuteNoCache: callers re-read lines this request may have
        // just rewritten; the QueryCache would hand back the old rows
        // and the stock difference would compute as zero.
        $r = $this->execNoCache("SELECT products_id, products_quantity, products_model"
            . " FROM $op WHERE orders_id=$orderId");
        while (!$r->EOF) {
            $out[] = ['products_id' => (int)$r->fields['products_id'],
                'quantity' => (float)$r->fields['products_quantity'],
                'model' => (string)$r->fields['products_model']];
            $r->MoveNext();
        }
        return $out;
    }

    /** Tender label for the payment ledger, from the payment method. */
    private function paymentTypeFor(string $paymentMethod, string $explicit): string
    {
        $explicit = trim($explicit);
        if ($explicit !== '') return substr($explicit, 0, 20);
        $m = strtolower($paymentMethod);
        if (str_contains($m, 'cash')) return 'Cash';
        if (str_contains($m, 'zelle')) return 'Zelle';
        if (str_contains($m, 'check') || str_contains($m, 'cheque')) return 'Check';
        if (str_contains($m, 'paypal')) return 'PayPal';
        if (str_contains($m, 'card')) return 'Credit Card';
        return substr(trim($paymentMethod) !== '' ? trim($paymentMethod) : 'Payment', 0, 20);
    }

    /**
     * Record a payment in the zenX Order Payments ledger when that
     * plugin's table exists (guarded: vanilla stores simply skip it).
     * Also writes its audit row when present. Returns true when a
     * ledger row was written. Never moves money — recording only.
     */
    private function recordOrderPayment(int $orderId, string $customerName,
        float $amount, string $paymentMethod, string $explicitType,
        string $reference, float $balanceBefore, float $balanceAfter): bool
    {
        global $db;
        $ledger = DB_PREFIX . 'zenx_order_payments';
        if ($amount <= 0 || !$this->tableExists($ledger)) return false;
        $type = $this->paymentTypeFor($paymentMethod, $explicitType);
        $now = date('Y-m-d H:i:s');
        $this->insertFiltered($ledger, [
            'orders_id' => $orderId,
            'payment_number' => substr(trim($reference), 0, 32),
            'payment_name' => substr($customerName, 0, 40),
            'payment_amount' => round($amount, 2),
            'payment_type' => $type,
            'date_posted' => $now,
            'last_modified' => $now,
            'purchase_order_id' => 0,
        ]);
        $audit = DB_PREFIX . 'zenx_order_payments_audit';
        if ($this->tableExists($audit)) {
            $this->insertFiltered($audit, [
                'orders_id' => $orderId,
                'admin_id' => 0,
                'admin_name' => 'zenX Store Manager',
                'action' => 'record_payment',
                'tender' => substr($type, 0, 30),
                'amount' => round($amount, 2),
                'reference' => substr(trim($reference), 0, 64),
                'balance_before' => round($balanceBefore, 2),
                'balance_after' => round($balanceAfter, 2),
                'detail' => 'Recorded at order creation via zenX Store Manager'
                    . ($this->authTokenName !== '' ? ' [token: ' . $this->authTokenName . ']' : ''),
                'idempotency_key' => 'zenx-sm-order-create-' . $orderId,
                'created_at' => $now,
            ]);
        }
        return true;
    }

    /**
     * Payment module code to store on the order. The admin order list
     * shows payment_module_code, so a staff-created order must never
     * save it blank just because the app sent a plain tender label
     * ("Credit Card" with no code showed as an empty column). An
     * explicit code from the app always wins; otherwise map the
     * tender label to the in-store/manual module that matches it.
     * Deliberately NOT a gateway code (authorizenet_*): no gateway
     * transaction exists for these orders, and a gateway code would
     * make refund tooling think one does.
     */
    private function paymentModuleCodeFor(string $paymentMethod, string $explicit): string
    {
        $explicit = substr(trim($explicit), 0, 64);
        if ($explicit !== '') return $explicit;
        $m = strtolower(trim($paymentMethod));
        if ($m === '') return '';
        if (str_contains($m, 'zelle')) return 'posinstorezelle';
        if (str_contains($m, 'paypal')) return 'paypalwpp';
        if (str_contains($m, 'check') || str_contains($m, 'cheque')
            || str_contains($m, 'money order')) return 'moneyorder';
        if (str_contains($m, 'card')) return 'posinstorecard';
        if (str_contains($m, 'cash')) return 'posinstorecash';
        return '';
    }

    /**
     * POST shipping_quote {items:[{products_id,qty,price}], postcode,
     * city?, state?, residential?} — live rates for a staff-created
     * order, from the store's own shipping module - zenX Elite
     * Shipper when it is installed and enabled, otherwise zenX
     * Shipping - so Mobile/desktop quote the same numbers
     * checkout would.
     * Quote only: nothing is booked or bought. Staff/POS context, so
     * the bulk-carton online-quote rule does not block the quote.
     */
    public function shippingQuote(array $body): array
    {
        $postcode = substr(preg_replace('/[^0-9]/', '',
            (string)($body['postcode'] ?? $body['zip'] ?? '')), 0, 5);
        if (strlen($postcode) !== 5) {
            throw new InvalidArgumentException(
                'A 5-digit destination ZIP is required for a shipping quote');
        }
        $items = is_array($body['items'] ?? null) ? $body['items'] : [];
        $cartItems = [];
        foreach ($items as $i) {
            if (!is_array($i)) continue;
            $pid = (int)($i['products_id'] ?? $i['id'] ?? 0);
            $qty = (float)($i['qty'] ?? $i['quantity'] ?? 0);
            if ($pid <= 0 || $qty <= 0) continue;
            $cartItems[] = ['id' => $pid, 'quantity' => $qty,
                'price' => (float)($i['price'] ?? 0),
                'final_price' => (float)($i['price'] ?? 0),
                'attributes' => []];
        }
        if ($cartItems === []) {
            throw new InvalidArgumentException(
                'Add at least one product before getting shipping rates');
        }
        $root = defined('DIR_FS_CATALOG') && (string)DIR_FS_CATALOG !== ''
            ? rtrim((string)DIR_FS_CATALOG, '/\\') : rtrim((string)getcwd(), '/\\');
        // Prefer zenX Elite Shipper when installed AND enabled
        // (it is the checkout engine on Elite stores; zenX
        // Shipping may still be installed but disabled there).
        $shipModule = 'zenxshipping';
        $moduleFile = '';
        $eliteEnabled = defined('MODULE_SHIPPING_ZENXELITESHIPPER_STATUS')
            && strcasecmp((string)MODULE_SHIPPING_ZENXELITESHIPPER_STATUS,
                'True') === 0;
        if ($eliteEnabled) {
            $eliteCandidates = glob($root
                . '/zc_plugins/ZenxEliteShipper/*/catalog/includes/modules/shipping/zenxeliteshipper.php') ?: [];
            sort($eliteCandidates, SORT_NATURAL);
            if ($eliteCandidates !== []) {
                $moduleFile = (string)end($eliteCandidates);
                $shipModule = 'zenxeliteshipper';
            }
        }
        if ($moduleFile === '') {
            $candidates = glob($root . '/zc_plugins/ZenxShipping/*/catalog/includes/modules/shipping/zenxshipping.php') ?: [];
            sort($candidates, SORT_NATURAL);
            if ($candidates !== []) $moduleFile = (string)end($candidates);
            if ($moduleFile === '' && is_file($root . '/includes/modules/shipping/zenxshipping.php')) {
                $moduleFile = $root . '/includes/modules/shipping/zenxshipping.php';
            }
        }
        if ($moduleFile === '' || !is_file($moduleFile)) {
            return ['ok' => false, 'error' => 'No zenX shipping module (Elite Shipper or zenX Shipping) is installed on this store, '
                . 'so live rates are unavailable — enter the shipping charge manually.'];
        }
        if (!class_exists($shipModule, false)) {
            // Language defines the module's constructor/title may use.
            $langDir = dirname($moduleFile, 4) . '/languages/english/modules/shipping/';
            foreach (['lang.' . $shipModule . '.php',
                    $shipModule . '.php'] as $lf) {
                if (is_file($langDir . $lf)) {
                    try { include_once $langDir . $lf; } catch (Throwable $e) { /* defines only */ }
                }
            }
            require_once $moduleFile;
        }
        if (!class_exists($shipModule, false)) {
            return ['ok' => false, 'error' => 'Shipping module could not be loaded for quoting.'];
        }
        // The module rates the session cart against $order->delivery.
        // Swap in the staff order's items/destination, restore after.
        $savedCart = $_SESSION['cart'] ?? null;
        $savedPos = $_SESSION['POStoken'] ?? null;
        $savedOrder = $GLOBALS['order'] ?? null;
        $savedZip = $_SESSION['cart_zip_code'] ?? null;
        try {
            // Cart stand-in with the methods zenX Shipping / core
            // zen_get_shipping_enabled() call on $_SESSION['cart'].
            global $db;
            $cartWeight = 0.0; $freeCount = 0; $cartCount = 0; $cartTotal = 0.0;
            foreach ($cartItems as $ci) {
                $cartCount += (int)ceil((float)$ci['quantity']);
                $cartTotal += (float)$ci['price'] * (float)$ci['quantity'];
                $wr = $db->Execute("SELECT products_weight,"
                    . ($this->columnExists(TABLE_PRODUCTS, 'product_is_always_free_shipping')
                        ? " product_is_always_free_shipping" : " 0 AS product_is_always_free_shipping")
                    . " FROM " . TABLE_PRODUCTS
                    . " WHERE products_id=" . (int)$ci['id'] . " LIMIT 1");
                if (!$wr->EOF) {
                    $cartWeight += (float)$wr->fields['products_weight'] * (float)$ci['quantity'];
                    if ((int)($wr->fields['product_is_always_free_shipping'] ?? 0) === 1) {
                        $freeCount += (int)ceil((float)$ci['quantity']);
                    }
                }
            }
            $_SESSION['cart'] = new class($cartItems, $cartWeight, $freeCount, $cartCount, $cartTotal) {
                private array $items; private float $weight;
                private int $free; private int $count; private float $total;
                // Real-cart shape Elite Shipper rates from:
                // contents keyed by products_id with qty.
                public array $contents = [];
                public function __construct(array $items, float $weight, int $free, int $count, float $total) {
                    $this->items = $items; $this->weight = $weight;
                    $this->free = $free; $this->count = $count; $this->total = $total;
                    foreach ($items as $ci) {
                        $pid = (int)($ci['id'] ?? 0);
                        if ($pid > 0) {
                            $this->contents[$pid] = [
                                'qty' => (float)($ci['quantity'] ?? 1),
                                'attributes' => []];
                        }
                    }
                }
                public function attributes_price($uprid): float { return 0.0; }
                // Core price helpers call these on the cart while
                // Elite rates; answer from the staff items.
                public function in_cart_mixed_discount_quantity($pid): float {
                    return (float)($this->contents[(int)$pid]['qty'] ?? 0);
                }
                public function in_cart_check($field = '', $value = ''): int {
                    return $field === 'product_is_always_free_shipping' ? $this->free : 0;
                }
                public function get_products(): array { return $this->items; }
                public function count_contents(): int { return $this->count; }
                public function show_weight(): float { return $this->weight; }
                public function free_shipping_items(): int { return $this->free; }
                public function show_total(): float { return $this->total; }
            };
            $_SESSION['POStoken'] = 'zenx-store-manager'; // staff quote: POS-exempt
            $_SESSION['cart_zip_code'] = $postcode;
            $zoneId = 0;
            $state = strtoupper(substr(trim((string)($body['state'] ?? '')), 0, 2));
            if ($state !== '' && function_exists('zen_get_zone_id')) {
                try { $zoneId = (int)zen_get_zone_id(223, $state, ''); } catch (Throwable $e) { $zoneId = 0; }
            }
            $order = new stdClass();
            $order->delivery = [
                'name' => trim((string)($body['name'] ?? 'Customer')) ?: 'Customer',
                'company' => !empty($body['residential']) ? '' : trim((string)($body['company'] ?? '')),
                'street_address' => trim((string)($body['street_address'] ?? '')),
                'city' => trim((string)($body['city'] ?? '')),
                'postcode' => $postcode,
                'zone_id' => $zoneId,
                'country' => ['id' => 223, 'iso_code_2' => 'US'],
            ];
            $GLOBALS['order'] = $order;
            $module = new $shipModule();
            if (method_exists($module, 'update_status')) $module->update_status();
            $quotes = $module->quote();
            // Staff carrier override: checkout carrier rules exclude
            // local ZIPs from parcel carriers (pickup/local only), but
            // staff creating an order may still ship USPS/UPS/FedEx
            // locally when they pick that carrier. If the normal quote
            // has no method for the requested carrier, rate that one
            // carrier directly (same module, same ShipStation rates,
            // same markup) and add it to the list.
            $wantCarrier = strtolower(trim((string)($body['carrier'] ?? '')));
            if ($shipModule === 'zenxshipping'
                && in_array($wantCarrier, ['usps', 'ups', 'fedex', 'freight'], true)) {
                $hasCarrier = false;
                foreach ((array)($quotes['methods'] ?? []) as $m) {
                    $t = strtolower((string)($m['title'] ?? ''));
                    if ($wantCarrier === 'freight'
                        ? preg_match('/freight|pallet|ltl/', $t)
                        : str_contains($t, $wantCarrier)) { $hasCarrier = true; break; }
                }
                if (!$hasCarrier) {
                    $dest = ['name' => $order->delivery['name'],
                        'company' => $order->delivery['company'],
                        'address' => $order->delivery['street_address'],
                        'city' => $order->delivery['city'],
                        'postcode' => $postcode, 'state' => $state,
                        'country' => 'US',
                        'residential' => $order->delivery['company'] === ''];
                    if (method_exists($module, 'ensureDestCity')) {
                        $dest = $module->ensureDestCity($dest);
                    }
                    $cfgVal = static function (string $suffix, string $default = '') use ($module): string {
                        try {
                            // No setAccessible(): deprecated in PHP 8.5 and
                            // unnecessary since PHP 8.1 (reflection can
                            // invoke non-public methods directly).
                            $rm = new ReflectionMethod($module, 'cfg');
                            return (string)$rm->invoke($module, $suffix, $default);
                        } catch (Throwable $e) { return $default; }
                    };
                    $markup = max(0.0, (float)$cfgVal('MARKUP_PERCENT', '0'));
                    $handling = max(0.0, (float)$cfgVal('HANDLING_FEE', '0'));
                    $services = ['ups' => ['ups_ground'],
                        'fedex' => ['fedex_ground', 'fedex_home_delivery'],
                        'usps' => ['usps_ground_advantage', 'usps_priority_mail']][$wantCarrier] ?? [];
                    $built = $module->buildShipments();
                    foreach ((array)($built['groups'] ?? []) as $g) {
                        if ($wantCarrier === 'freight') {
                            $g['type'] = 'freight';
                            $rates = $module->quoteFreightGroup($g, $dest);
                        } else {
                            if (($g['type'] ?? '') !== 'parcel') continue;
                            $g['carrier_rules'] = ['carriers' => [$wantCarrier],
                                'services' => $services];
                            $rates = $module->quoteParcelGroup($g, $dest);
                        }
                        foreach ((array)$rates as $code => $rate) {
                            if (!empty($rate['pickup'])) continue;
                            $cost = (float)($rate['cost'] ?? 0);
                            if ($cost <= 0) continue;
                            $quotes['methods'][] = [
                                'id' => (string)$code,
                                'title' => $module->styledTitle($g, (string)$code, $rate,
                                    (string)($rate['name'] ?? strtoupper($wantCarrier))),
                                'cost' => round($cost * (1 + $markup / 100) + $handling, 2),
                            ];
                        }
                    }
                    if (!empty($quotes['methods'])) unset($quotes['error']);
                }
            }
        } finally {
            if ($savedCart === null) unset($_SESSION['cart']); else $_SESSION['cart'] = $savedCart;
            if ($savedPos === null) unset($_SESSION['POStoken']); else $_SESSION['POStoken'] = $savedPos;
            if ($savedZip === null) unset($_SESSION['cart_zip_code']); else $_SESSION['cart_zip_code'] = $savedZip;
            if ($savedOrder === null) unset($GLOBALS['order']); else $GLOBALS['order'] = $savedOrder;
        }
        $methods = [];
        foreach ((array)($quotes['methods'] ?? []) as $m) {
            $title = trim(strip_tags((string)($m['title'] ?? '')));
            if ($title === '') continue;
            $methods[] = ['id' => (string)($m['id'] ?? ''),
                'title' => $title,
                'cost' => round((float)($m['cost'] ?? 0), 2),
                'code' => $shipModule];
        }
        usort($methods, static fn($a, $b) => $a['cost'] <=> $b['cost']);
        $error = trim(strip_tags((string)($quotes['error'] ?? '')));
        if ($methods === []) {
            return ['ok' => false, 'methods' => [],
                'error' => $error !== '' ? $error
                    : 'No shipping rates came back for ZIP ' . $postcode . ' — check the ZIP and items, or enter the charge manually.'];
        }
        $this->log('shipping_quote', 'zip ' . $postcode . ' items ' . count($cartItems)
            . ' methods ' . count($methods)
            . ' cheapest ' . $methods[0]['title'] . ' $' . number_format($methods[0]['cost'], 2));
        return ['ok' => true, 'postcode' => $postcode, 'methods' => $methods,
            'error' => $error];
    }

    /** Exchange rate for a currency code from the currencies table. */
    private function currencyRate(string $code): float
    {
        global $db;
        $currencies = $this->tbl('TABLE_CURRENCIES', 'currencies');
        if ($code !== '' && $this->tableExists($currencies)) {
            $r = $db->Execute("SELECT value FROM $currencies WHERE code='"
                . zen_db_input($code) . "' LIMIT 1");
            if (!$r->EOF && (float)$r->fields['value'] > 0) {
                return (float)$r->fields['value'];
            }
        }
        return 1.0;
    }

    /** Existing orders_total rows for an order, in display order. */
    private function orderTotalsRows(int $orderId): array
    {
        $ot = $this->tbl('TABLE_ORDERS_TOTAL', 'orders_total');
        if (!$this->tableExists($ot)) return [];
        $r = $this->execNoCache("SELECT orders_total_id, title, text, value, class,"
            . " sort_order FROM $ot WHERE orders_id=$orderId"
            . " ORDER BY sort_order, orders_total_id");
        $out = [];
        while (!$r->EOF) {
            $out[] = ['orders_total_id' => (int)$r->fields['orders_total_id'],
                'title' => (string)$r->fields['title'],
                'text' => (string)$r->fields['text'],
                'value' => (float)$r->fields['value'],
                'class' => (string)$r->fields['class'],
                'sort_order' => (int)$r->fields['sort_order']];
            $r->MoveNext();
        }
        return $out;
    }

    /** Amount already paid per the zenX Order Payments ledger (0 if absent). */
    private function paidSoFar(int $orderId): float
    {
        global $db;
        $ledger = DB_PREFIX . 'zenx_order_payments';
        if (!$this->tableExists($ledger)) return 0.0;
        $r = $this->execNoCache("SELECT COALESCE(SUM(payment_amount),0) AS paid"
            . " FROM $ledger WHERE orders_id=$orderId");
        return $r->EOF ? 0.0 : (float)$r->fields['paid'];
    }

    /**
     * Email the customer about their order. Returns true only when the
     * mail was actually accepted for sending — callers must not record
     * "customer notified" on a false return.
     */
    private function notifyCustomer(string $email, string $name,
                                    string $subject, string $body): bool
    {
        if (trim($email) === '') return false;
        try {
            [$sent] = $this->sendEmail($email, $subject, $body, $name);
            return $sent;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** POST order_create — see README for the body shape. */
    public function orderCreate(array $body): array
    {
        global $db;
        $customerId = (int)($body['customer_id'] ?? $body['customers_id'] ?? 0);
        $customer = is_array($body['customer'] ?? null) ? $body['customer'] : [];
        $email = trim((string)($customer['email'] ?? $body['email'] ?? ''));
        $telephone = trim((string)($customer['telephone'] ?? $customer['phone'] ?? ''));
        $addr = $this->normalizeAddress($customer);
        if ($customerId > 0) {
            $r = $db->Execute("SELECT customers_firstname, customers_lastname,"
                . " customers_email_address, customers_telephone, customers_default_address_id"
                . " FROM " . TABLE_CUSTOMERS . " WHERE customers_id=$customerId LIMIT 1");
            if ($r->EOF) throw new InvalidArgumentException("Customer $customerId not found");
            if ($addr['name'] === '') {
                $addr['name'] = trim($r->fields['customers_firstname'] . ' '
                    . $r->fields['customers_lastname']);
            }
            if ($email === '') $email = (string)$r->fields['customers_email_address'];
            if ($telephone === '') $telephone = (string)$r->fields['customers_telephone'];
            $ab = $this->tbl('TABLE_ADDRESS_BOOK', 'address_book');
            $defaultAddr = (int)$r->fields['customers_default_address_id'];
            if ($addr['street_address'] === '' && $defaultAddr > 0 && $this->tableExists($ab)) {
                $ar = $db->Execute("SELECT * FROM $ab WHERE address_book_id=$defaultAddr LIMIT 1");
                if (!$ar->EOF) {
                    $f = $ar->fields;
                    $country = '';
                    $countries = $this->tbl('TABLE_COUNTRIES', 'countries');
                    if ((int)($f['entry_country_id'] ?? 0) > 0 && $this->tableExists($countries)) {
                        $cr = $db->Execute("SELECT countries_name FROM $countries"
                            . " WHERE countries_id=" . (int)$f['entry_country_id'] . " LIMIT 1");
                        if (!$cr->EOF) $country = (string)$cr->fields['countries_name'];
                    }
                    $addr = $this->normalizeAddress([
                        'name' => trim(($f['entry_firstname'] ?? '') . ' ' . ($f['entry_lastname'] ?? '')),
                        'company' => $f['entry_company'] ?? '',
                        'street_address' => $f['entry_street_address'] ?? '',
                        'suburb' => $f['entry_suburb'] ?? '',
                        'city' => $f['entry_city'] ?? '',
                        'postcode' => $f['entry_postcode'] ?? '',
                        'state' => $f['entry_state'] ?? '',
                        'country' => $country,
                    ], $addr);
                }
            }
        }
        if ($addr['name'] === '') {
            throw new InvalidArgumentException('customer_id or customer name is required');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Invalid customer email '$email'");
        }
        $delivery = $this->normalizeAddress(
            is_array($body['delivery'] ?? null) ? $body['delivery'] : [], $addr);
        $billing = $this->normalizeAddress(
            is_array($body['billing'] ?? null) ? $body['billing'] : [], $addr);
        $shipping = is_array($body['shipping'] ?? null) ? $body['shipping'] : [];
        $statusId = (int)($body['status'] ?? $body['status_id'] ?? 1) ?: 1;
        if (!$this->exists(TABLE_ORDERS_STATUS, 'orders_status_id', $statusId,
                "AND language_id=" . $this->languageId())) {
            throw new InvalidArgumentException("Order status $statusId not found");
        }
        $currency = strtoupper(substr(trim((string)($body['currency'] ?? '')), 0, 3));
        if ($currency === '') {
            $currency = strtoupper(substr((string)($this->configRaw('DEFAULT_CURRENCY', 'USD')), 0, 3)) ?: 'USD';
        }
        $items = is_array($body['items'] ?? null) ? $body['items'] : [];
        // Validate/compute first so a bad item cannot leave a half order.
        [$normItems, $subtotal, $taxTotal] = $this->normalizeOrderItems($items);
        $shipCost = round(max(0.0, (float)($shipping['cost'] ?? 0)), 2);
        $discount = round(max(0.0, (float)($body['discount'] ?? 0)), 2);
        $total = round($subtotal + $taxTotal + $shipCost - $discount, 2);
        $paymentMethod = substr(trim((string)($body['payment_method'] ?? '')), 0, 255);
        $isQuote = $this->isQuoteOrder($paymentMethod, $statusId);
        // Explicit amount actually received (deposit or paid in full).
        // Absent = nothing recorded as paid; the app sends it when the
        // customer paid at the counter. Quotes never record a payment.
        $amountPaid = round(max(0.0, (float)($body['amount_paid']
            ?? $body['payment_amount'] ?? 0)), 2);
        if ($isQuote) $amountPaid = 0.0;
        if ($amountPaid > $total + 0.005) {
            throw new InvalidArgumentException(
                "amount_paid $amountPaid is more than the order total $total");
        }
        $balanceDue = round($total - $amountPaid, 2);

        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $now = date('Y-m-d H:i:s');
        $shipTitle = trim((string)($shipping['title'] ?? ''));
        $orderId = $this->insertFiltered($orders, [
            'customers_id' => $customerId,
            'customers_name' => $addr['name'],
            'customers_company' => $addr['company'],
            'customers_street_address' => $addr['street_address'],
            'customers_suburb' => $addr['suburb'],
            'customers_city' => $addr['city'],
            'customers_postcode' => $addr['postcode'],
            'customers_state' => $addr['state'],
            'customers_country' => $addr['country'],
            'customers_telephone' => $telephone,
            'customers_email_address' => $email,
            'customers_address_format_id' => 1,
            'delivery_name' => $delivery['name'],
            'delivery_company' => $delivery['company'],
            'delivery_street_address' => $delivery['street_address'],
            'delivery_suburb' => $delivery['suburb'],
            'delivery_city' => $delivery['city'],
            'delivery_postcode' => $delivery['postcode'],
            'delivery_state' => $delivery['state'],
            'delivery_country' => $delivery['country'],
            'delivery_address_format_id' => 1,
            'billing_name' => $billing['name'],
            'billing_company' => $billing['company'],
            'billing_street_address' => $billing['street_address'],
            'billing_suburb' => $billing['suburb'],
            'billing_city' => $billing['city'],
            'billing_postcode' => $billing['postcode'],
            'billing_state' => $billing['state'],
            'billing_country' => $billing['country'],
            'billing_address_format_id' => 1,
            'payment_method' => $paymentMethod,
            'payment_module_code' => $this->paymentModuleCodeFor($paymentMethod,
                (string)($body['payment_module_code'] ?? '')),
            'shipping_method' => substr($shipTitle, 0, 255),
            'shipping_module_code' => substr(trim((string)($shipping['code'] ?? '')), 0, 64),
            'coupon_code' => substr(trim((string)($body['coupon_code'] ?? '')), 0, 32),
            'last_modified' => $now,
            'date_purchased' => $now,
            'orders_status' => $statusId,
            'currency' => $currency,
            'currency_value' => $this->currencyRate($currency),
            'order_total' => $total,
            'order_tax' => $taxTotal,
            'balance_due' => $balanceDue,
            'ip_address' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        ]);
        $this->writeOrderLines($orderId, $items, $shipping, $discount, $currency);
        // Shelf stock: a real sale decrements like checkout/POS; a
        // quote does not. decrement_stock in the body overrides.
        $decrement = array_key_exists('decrement_stock', $body)
            ? !empty($body['decrement_stock']) : !$isQuote;
        // In-memory lines, not a re-read: no QueryCache staleness.
        $stockDone = $decrement
            ? $this->adjustStockForLines($normItems, -1) : [];
        $paymentRecorded = $this->recordOrderPayment($orderId, $addr['name'],
            $amountPaid, $paymentMethod,
            (string)($body['payment_type'] ?? ''),
            (string)($body['payment_reference'] ?? $body['payment_number'] ?? ''),
            $total, $balanceDue);
        $history = trim((string)($body['comments'] ?? ''))
            ?: 'Order created via zenX Store Manager';
        // Record whether stock was engaged, so a later item edit
        // knows whether to adjust by the difference. Without the
        // not-decremented marker such an order would look like a
        // checkout order and get adjusted for stock it never took.
        $stockEngaged = $decrement
            && (string)$this->configRaw('STOCK_LIMITED', 'true') === 'true';
        $history .= $stockEngaged
            ? ' [zenx-stock-decremented]' : ' [zenx-stock-not-decremented]';
        if ($stockDone !== []) {
            $history .= ' Stock decremented: ' . implode(', ', $stockDone) . '.';
        }
        if ($amountPaid > 0) {
            $history .= ' Payment recorded: $' . number_format($amountPaid, 2)
                . ' ' . $this->paymentTypeFor($paymentMethod,
                    (string)($body['payment_type'] ?? ''))
                . '. Balance due $' . number_format($balanceDue, 2) . '.';
        }
        $wantNotify = !empty($body['notify']);
        $notified = false;
        if ($wantNotify) {
            $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Store';
            $fmt = static fn(float $v): string =>
                ($currency === 'USD' ? '$' : $currency . ' ') . number_format($v, 2);
            $lines = [];
            foreach ($normItems as $line) {
                $qtyTxt = rtrim(rtrim(sprintf('%.4F', (float)$line['quantity']), '0'), '.');
                $lines[] = $qtyTxt . ' x ' . $line['name']
                    . ' — ' . $fmt((float)$line['final_price'] * (float)$line['quantity']);
            }
            $mailBody = 'Hello ' . $addr['name'] . ",\n\n"
                . 'Thank you for your order at ' . $store . '. Order #' . $orderId
                . ' (' . $this->orderStatusName($statusId) . "):\n\n"
                . implode("\n", $lines) . "\n\n"
                . 'Sub-Total: ' . $fmt($subtotal) . "\n"
                . ($shipCost > 0 ? 'Shipping: ' . $fmt($shipCost) . "\n" : '')
                . ($discount > 0 ? 'Discount: -' . $fmt($discount) . "\n" : '')
                . ($taxTotal > 0 ? 'Tax: ' . $fmt($taxTotal) . "\n" : '')
                . 'Total: ' . $fmt($total) . "\n"
                . ($balanceDue > 0 && $amountPaid > 0
                    ? 'Balance due: ' . $fmt($balanceDue) . "\n" : '')
                . (trim((string)($body['comments'] ?? '')) !== ''
                    ? "\n" . trim((string)$body['comments']) . "\n" : '')
                . "\n" . $store;
            $notified = $this->notifyCustomer($email, $addr['name'],
                'Order #' . $orderId . ' confirmation — ' . $store, $mailBody);
        }
        $this->addOrderHistory($orderId, $statusId, $history, $notified);
        $this->log('order_create', "order $orderId customer $customerId total $total $currency"
            . ($stockDone !== [] ? ' stock: ' . implode(', ', $stockDone) : '')
            . ($amountPaid > 0 ? " paid $amountPaid balance $balanceDue" : '')
            . ($wantNotify ? ($notified ? ' customer notified by email'
                : ' notify requested but email FAILED') : ''));
        return ['ok' => true, 'id' => $orderId, 'subtotal' => $subtotal,
            'tax' => $taxTotal, 'shipping' => $shipCost, 'discount' => $discount,
            'total' => $total, 'currency' => $currency, 'status_id' => $statusId,
            'amount_paid' => $amountPaid, 'balance_due' => $balanceDue,
            'payment_recorded' => $paymentRecorded,
            'notified' => $notified,
            'notify_error' => ($wantNotify && !$notified)
                ? 'Customer notification email could not be sent' : null,
            'payment_module_code' => $this->paymentModuleCodeFor($paymentMethod,
                (string)($body['payment_module_code'] ?? '')),
            'stock_decremented' => $stockDone];
    }

    /** POST order_update {id, items?, shipping?, discount?, status?, comments?, notify?, payment_method?} */
    public function orderUpdate(array $body): array
    {
        global $db;
        $id = (int)($body['id'] ?? 0);
        if ($id <= 0) throw new InvalidArgumentException('order id required');
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $r = $this->execNoCache("SELECT * FROM $orders WHERE orders_id=$id LIMIT 1");
        if ($r->EOF) throw new InvalidArgumentException("Order $id not found");
        $order = $r->fields;
        $statusId = (int)$order['orders_status'];
        $currency = (string)($order['currency'] ?? 'USD') ?: 'USD';
        $result = ['ok' => true, 'id' => $id];
        $newStatus = $body['status'] ?? $body['status_id'] ?? null;
        if ($newStatus !== null && (int)$newStatus <= 0) $newStatus = null;
        if ($newStatus !== null
            && !$this->exists(TABLE_ORDERS_STATUS, 'orders_status_id', (int)$newStatus,
                "AND language_id=" . $this->languageId())) {
            throw new InvalidArgumentException("Order status " . (int)$newStatus . " not found");
        }
        $fmt = static fn(float $v): string =>
            ($currency === 'USD' ? '$' : $currency . ' ') . number_format($v, 2);
        $hasItems = isset($body['items']) && is_array($body['items']);
        $hasShipping = isset($body['shipping']) && is_array($body['shipping']);
        $hasDiscount = array_key_exists('discount', $body);
        $ot = $this->tbl('TABLE_ORDERS_TOTAL', 'orders_total');

        if ($hasItems) {
            // Validate/compute first so a bad item leaves the order intact.
            [$normItems] = $this->normalizeOrderItems($body['items']);
            // Existing total lines that are not being recomputed are
            // preserved untouched: coupon, gift certificate, group
            // discount, fees, and (when not sent) shipping/discount.
            $preserve = []; $existingShip = null; $existingDiscount = null;
            foreach ($this->orderTotalsRows($id) as $row) {
                if (in_array($row['class'], ['ot_subtotal', 'ot_tax', 'ot_total'], true)) {
                    continue;
                }
                if ($row['class'] === 'ot_shipping') {
                    $existingShip = $row;
                    if ($hasShipping) continue;
                }
                if ($row['class'] === 'ot_discount') {
                    $existingDiscount = $row;
                    if ($hasDiscount) continue;
                }
                $preserve[] = $row;
            }
            $shipping = $hasShipping ? $body['shipping'] : ['title' => '', 'cost' => 0];
            $discount = $hasDiscount ? (float)$body['discount'] : 0.0;
            // Stock: adjust by the quantity difference, once. Orders
            // this plugin created carry the decremented marker;
            // checkout/POS orders decremented too when STOCK_LIMITED
            // is on. Quotes never decremented. The new lines come
            // from memory, so no QueryCache stale read can zero the
            // difference, and a single diff cannot double-adjust.
            $markerState = $this->orderStockMarker($id);
            $marker = $markerState === true;
            $isQuote = $this->isQuoteOrder((string)($order['payment_method'] ?? ''),
                $newStatus !== null ? (int)$newStatus : $statusId);
            $adjustStock = $marker || ($markerState === null && !$isQuote
                && (string)$this->configRaw('STOCK_LIMITED', 'true') === 'true');
            $oldLines = $adjustStock ? $this->currentOrderLines($id) : [];
            [$subtotal, $taxTotal, $shipCost, $total] = $this->writeOrderLines(
                $id, $body['items'], $shipping, $discount, $currency, $preserve);
            $stockAdjusted = [];
            if ($adjustStock) {
                $oldQty = []; $newQty = []; $models = [];
                foreach ($oldLines as $line) {
                    $pid = (int)$line['products_id'];
                    $oldQty[$pid] = ($oldQty[$pid] ?? 0.0) + (float)$line['quantity'];
                    $models[$pid] = (string)$line['model'];
                }
                foreach ($normItems as $line) {
                    $pid = (int)$line['products_id'];
                    if ($pid <= 0) continue;
                    $newQty[$pid] = ($newQty[$pid] ?? 0.0) + (float)$line['quantity'];
                    $models[$pid] = (string)$line['model'];
                }
                $down = []; $up = [];
                foreach (array_unique(array_merge(array_keys($oldQty),
                        array_keys($newQty))) as $pid) {
                    $diff = round(($newQty[$pid] ?? 0.0) - ($oldQty[$pid] ?? 0.0), 4);
                    if ($diff > 0) {
                        $down[] = ['products_id' => $pid, 'quantity' => $diff,
                            'model' => $models[$pid] ?? (string)$pid];
                    } elseif ($diff < 0) {
                        $up[] = ['products_id' => $pid, 'quantity' => -$diff,
                            'model' => $models[$pid] ?? (string)$pid];
                    }
                }
                $stockAdjusted = array_merge(
                    $this->adjustStockForLines($down, -1, $marker),
                    $this->adjustStockForLines($up, +1, $marker));
            }
            $orderUpdate = [
                'order_total' => $total, 'order_tax' => $taxTotal,
                'balance_due' => round($total - $this->paidSoFar($id), 2),
                'last_modified' => date('Y-m-d H:i:s'),
            ];
            if ($hasShipping) {
                if (array_key_exists('title', $body['shipping'])) {
                    $orderUpdate['shipping_method'] =
                        substr(trim((string)$body['shipping']['title']), 0, 255);
                }
                // Only overwrite the module code when one was sent;
                // an items-only edit must not blank it.
                if (array_key_exists('code', $body['shipping'])) {
                    $orderUpdate['shipping_module_code'] =
                        substr(trim((string)$body['shipping']['code']), 0, 64);
                }
            }
            $this->updateFiltered($orders, "orders_id=$id", $orderUpdate);
            $result += ['subtotal' => $subtotal, 'tax' => $taxTotal,
                'shipping' => $hasShipping ? $shipCost
                    : (float)($existingShip['value'] ?? 0),
                'discount' => $hasDiscount ? round(max(0.0, $discount), 2)
                    : round(-(float)($existingDiscount['value'] ?? 0), 2),
                'total' => $total, 'stock_adjusted' => $stockAdjusted];
        } elseif ($hasShipping || $hasDiscount) {
            // Shipping/discount-only edit: update those total rows and
            // the order total by the delta. Product lines, attributes,
            // coupon/discount/fee lines, one-time charges and
            // fractional quantities are left exactly as they are.
            $rows = $this->orderTotalsRows($id);
            $byClass = [];
            foreach ($rows as $row) {
                if (!isset($byClass[$row['class']])) $byClass[$row['class']] = $row;
            }
            $oldTotal = (float)($byClass['ot_total']['value']
                ?? $order['order_total'] ?? 0);
            $newTotal = $oldTotal;
            $upsertTotalRow = function (string $class, ?array $existing,
                    string $title, float $value, int $sort) use ($ot, $id, $fmt): void {
                if (!$this->tableExists($ot)) return;
                if ($existing !== null) {
                    $this->updateFiltered($ot,
                        'orders_total_id=' . (int)$existing['orders_total_id'],
                        ['title' => $title, 'text' => $fmt($value), 'value' => $value]);
                } else {
                    $this->insertFiltered($ot, ['orders_id' => $id,
                        'title' => $title, 'text' => $fmt($value),
                        'value' => $value, 'class' => $class, 'sort_order' => $sort]);
                }
            };
            $shipCost = (float)($byClass['ot_shipping']['value'] ?? 0);
            if ($hasShipping) {
                $shipCost = round(max(0.0, (float)($body['shipping']['cost'] ?? 0)), 2);
                $shipTitle = array_key_exists('title', $body['shipping'])
                    ? trim((string)$body['shipping']['title'])
                    : rtrim((string)($byClass['ot_shipping']['title']
                        ?? $order['shipping_method'] ?? 'Shipping'), ':');
                $newTotal += $shipCost - (float)($byClass['ot_shipping']['value'] ?? 0);
                if ($shipCost == 0.0 && $shipTitle === ''
                    && isset($byClass['ot_shipping']) && $this->tableExists($ot)) {
                    $db->Execute("DELETE FROM $ot WHERE orders_total_id="
                        . (int)$byClass['ot_shipping']['orders_total_id']);
                } else {
                    $upsertTotalRow('ot_shipping', $byClass['ot_shipping'] ?? null,
                        ($shipTitle !== '' ? $shipTitle : 'Shipping') . ':',
                        $shipCost, 200);
                }
            }
            $discount = round(-(float)($byClass['ot_discount']['value'] ?? 0), 2);
            if ($hasDiscount) {
                $discount = round(max(0.0, (float)$body['discount']), 2);
                $newTotal += (-$discount)
                    - (float)($byClass['ot_discount']['value'] ?? 0);
                if ($discount == 0.0 && isset($byClass['ot_discount'])
                    && $this->tableExists($ot)) {
                    $db->Execute("DELETE FROM $ot WHERE orders_total_id="
                        . (int)$byClass['ot_discount']['orders_total_id']);
                } elseif ($discount > 0) {
                    $upsertTotalRow('ot_discount', $byClass['ot_discount'] ?? null,
                        'Discount:', -$discount, 250);
                }
            }
            $newTotal = round($newTotal, 2);
            $upsertTotalRow('ot_total', $byClass['ot_total'] ?? null,
                (string)($byClass['ot_total']['title'] ?? 'Total:'),
                $newTotal, 999);
            $orderUpdate = [
                'order_total' => $newTotal,
                'balance_due' => round($newTotal - $this->paidSoFar($id), 2),
                'last_modified' => date('Y-m-d H:i:s'),
            ];
            if ($hasShipping) {
                if (array_key_exists('title', $body['shipping'])) {
                    $orderUpdate['shipping_method'] =
                        substr(trim((string)$body['shipping']['title']), 0, 255);
                }
                if (array_key_exists('code', $body['shipping'])) {
                    $orderUpdate['shipping_module_code'] =
                        substr(trim((string)$body['shipping']['code']), 0, 64);
                }
            }
            $this->updateFiltered($orders, "orders_id=$id", $orderUpdate);
            $result += [
                'subtotal' => (float)($byClass['ot_subtotal']['value'] ?? 0),
                'tax' => (float)($order['order_tax'] ?? 0),
                'shipping' => $shipCost, 'discount' => $discount,
                'total' => $newTotal];
        }
        if (isset($body['payment_method'])) {
            $pm = substr(trim((string)$body['payment_method']), 0, 255);
            $this->updateFiltered($orders, "orders_id=$id", [
                'payment_method' => $pm,
                'payment_module_code' => $this->paymentModuleCodeFor($pm,
                    (string)($body['payment_module_code'] ?? '')),
                'last_modified' => date('Y-m-d H:i:s'),
            ]);
        }
        $comments = trim((string)($body['comments'] ?? $body['comment'] ?? ''));
        if ($newStatus !== null) {
            $statusId = (int)$newStatus;
            $this->updateFiltered($orders, "orders_id=$id", [
                'orders_status' => $statusId, 'last_modified' => date('Y-m-d H:i:s'),
            ]);
        }
        $wantNotify = !empty($body['notify']);
        $notified = false;
        if ($wantNotify) {
            $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Store';
            $totalNow = (float)($result['total'] ?? $order['order_total'] ?? 0);
            $mailBody = 'Hello ' . (string)($order['customers_name'] ?? '') . ",\n\n"
                . 'Your order #' . $id . ' at ' . $store . ' is now: '
                . $this->orderStatusName($statusId) . ".\n"
                . ($comments !== '' ? "\n" . $comments . "\n" : '')
                . "\nOrder total: " . $fmt($totalNow) . "\n\n" . $store;
            $notified = $this->notifyCustomer(
                (string)($order['customers_email_address'] ?? ''),
                (string)($order['customers_name'] ?? ''),
                'Order #' . $id . ' update — ' . $store, $mailBody);
        }
        if ($newStatus !== null || $comments !== '' || $wantNotify) {
            // customer_notified is recorded only when the email sent.
            $this->addOrderHistory($id, $statusId,
                $comments !== '' ? $comments
                    : ($notified ? 'Customer notified by email' : ''),
                $notified);
        }
        $result['status_id'] = $statusId;
        $result['notified'] = $notified;
        $result['notify_error'] = ($wantNotify && !$notified)
            ? 'Customer notification email could not be sent' : null;
        $this->log('order_update', "order $id"
            . ($hasItems ? ' items replaced' : '')
            . ($hasShipping ? ' shipping updated' : '')
            . ($newStatus !== null ? " status $statusId" : '')
            . ($wantNotify ? ($notified ? ' customer notified by email'
                : ' notify requested but email FAILED') : ''));
        return $result;
    }

    /** POST order_delete {id, confirm:"DELETE"} */
    public function orderDelete(array $body): array
    {
        global $db;
        $id = (int)($body['id'] ?? 0);
        if (($body['confirm'] ?? '') !== 'DELETE') {
            return ['ok' => false, 'error' => 'Refused: send confirm:"DELETE" to delete an order'];
        }
        if ($id <= 0) throw new InvalidArgumentException('order id required');
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $r = $db->Execute("SELECT order_total, customers_name FROM $orders WHERE orders_id=$id LIMIT 1");
        if ($r->EOF) throw new InvalidArgumentException("Order $id not found");
        $snapshot = 'total ' . $r->fields['order_total'] . ' customer '
            . (string)$r->fields['customers_name'];
        // Give shelf stock back when this order had decremented it
        // (marker written by order_create; older orders untouched).
        $restocked = $this->orderStockWasDecremented($id)
            ? $this->adjustStockForLines($this->currentOrderLines($id), +1, true) : [];
        $related = [
            ['TABLE_ORDERS_PRODUCTS_ATTRIBUTES', 'orders_products_attributes', 'orders_id'],
            ['TABLE_ORDERS_PRODUCTS_DOWNLOAD', 'orders_products_download', 'orders_id'],
            ['TABLE_ORDERS_PRODUCTS', 'orders_products', 'orders_id'],
            ['TABLE_ORDERS_TOTAL', 'orders_total', 'orders_id'],
            ['TABLE_ORDERS_STATUS_HISTORY', 'orders_status_history', 'orders_id'],
            ['TABLE_COUPON_REDEEM_TRACK', 'coupon_redeem_track', 'order_id'],
        ];
        foreach ($related as [$const, $stock, $col]) {
            $t = $this->tbl($const, $stock);
            if ($this->tableExists($t) && $this->columnExists($t, $col)) {
                $db->Execute("DELETE FROM $t WHERE $col=$id");
            }
        }
        $db->Execute("DELETE FROM $orders WHERE orders_id=$id");
        $this->log('order_delete', "order $id deleted ($snapshot)"
            . ($restocked !== [] ? ' restocked: ' . implode(', ', $restocked) : ''));
        return ['ok' => true, 'id' => $id, 'deleted' => true,
            'restocked' => $restocked];
    }

    /** POST order_email {id,to,subject,body} */
    public function orderEmail(array $body): array
    {
        global $db;
        $id = (int)($body['id'] ?? 0);
        if ($id <= 0) throw new InvalidArgumentException('order id required');
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $r = $db->Execute("SELECT orders_status, customers_name, customers_email_address"
            . " FROM $orders WHERE orders_id=$id LIMIT 1");
        if ($r->EOF) throw new InvalidArgumentException("Order $id not found");
        $to = trim((string)($body['to'] ?? '')) ?: (string)$r->fields['customers_email_address'];
        $subject = trim((string)($body['subject'] ?? '')) ?: "Order #$id update";
        $text = (string)($body['body'] ?? '');
        if (trim($text) === '') throw new InvalidArgumentException('Email body is required');
        [$sent, $via] = $this->sendEmail($to, $subject, $text,
            (string)$r->fields['customers_name']);
        if ($sent) {
            $this->addOrderHistory($id, (int)$r->fields['orders_status'],
                "Email sent to $to: $subject", true);
        }
        $this->log('order_email', "order $id to $to via $via" . ($sent ? '' : ' FAILED'));
        return ['ok' => $sent, 'sent' => $sent, 'via' => $via, 'id' => $id, 'to' => $to,
            'error' => $sent ? null : 'Mail send failed'];
    }

    // ------------------------------------------------------------------
    // Catalog meta + extended generic datasets (v3.2.0)
    // ------------------------------------------------------------------

    /** GET catalog_meta */
    public function catalogMeta(): array
    {
        $defs = [
            'product_types' => [['product_types'], 1000],
            'salemakers' => [['salemaker_sales', 'salemakers', 'salemaker'], 1000],
            'languages' => [['languages'], 100],
            'currencies' => [['currencies'], 500],
            'tax_classes' => [['tax_class', 'tax_classes'], 1000],
            'tax_rates' => [['tax_rates'], 1000],
            'geo_zones' => [['geo_zones'], 1000],
            'countries' => [['countries'], 500],
            'order_statuses' => [['orders_status'], 500],
        ];
        $out = ['ok' => true];
        foreach ($defs as $key => [$candidates, $limit]) {
            $table = $this->firstTable($candidates);
            if ($table === null) { $out[$key] = []; continue; }
            $where = '';
            if ($key === 'order_statuses' && $this->columnExists($table, 'language_id')) {
                $where = 'language_id=' . $this->languageId();
            }
            $out[$key] = $this->genericRows($table, $limit, $where);
            if ($key === 'salemakers') {
                foreach ($out[$key] as &$row) {
                    if (!isset($row['id']) && isset($row['sale_id'])) $row['id'] = $row['sale_id'];
                }
                unset($row);
            }
            if ($key === 'order_statuses' && $out[$key] === []) {
                $out[$key] = $this->genericRows($table, $limit);
            }
        }
        return $out;
    }

    /**
     * Whitelist spec for the v3.2 generic datasets.
     * Returns [table, pk, spec] where spec is apiField => [column, type],
     * or null when the underlying table does not exist.
     * Password/token columns are never in any spec.
     */
    private function genericDatasetSpec(string $dataset): ?array
    {
        switch ($dataset) {
            case 'salemakers':
                $t = $this->firstTable(['salemaker_sales', 'salemakers', 'salemaker']);
                if ($t === null) return null;
                return [$t, $this->columnExists($t, 'sale_id') ? 'sale_id' : 'salemaker_id', [
                    'name' => ['sale_name', 'string:255'],
                    'sale_name' => ['sale_name', 'string:255'],
                    'deduction_value' => ['sale_deduction_value', 'float'],
                    'sale_deduction_value' => ['sale_deduction_value', 'float'],
                    'deduction_type' => ['sale_deduction_type', 'string:32'],
                    'sale_deduction_type' => ['sale_deduction_type', 'string:32'],
                    'pricerange_from' => ['sale_pricerange_from', 'float'],
                    'sale_pricerange_from' => ['sale_pricerange_from', 'float'],
                    'pricerange_to' => ['sale_pricerange_to', 'float'],
                    'sale_pricerange_to' => ['sale_pricerange_to', 'float'],
                    'specials_condition' => ['sale_specials_condition', 'int'],
                    'sale_specials_condition' => ['sale_specials_condition', 'int'],
                    'categories_all' => ['sale_categories_all', 'string'],
                    'sale_categories_all' => ['sale_categories_all', 'string'],
                    'categories_selected' => ['sale_categories_selected', 'string'],
                    'sale_categories_selected' => ['sale_categories_selected', 'string'],
                    'date_start' => ['sale_date_start', 'date'],
                    'sale_date_start' => ['sale_date_start', 'date'],
                    'date_end' => ['sale_date_end', 'date'],
                    'sale_date_end' => ['sale_date_end', 'date'],
                    'status' => ['sale_status', 'bool'],
                    'sale_status' => ['sale_status', 'bool'],
                ]];
            case 'currencies':
                $t = $this->tbl('TABLE_CURRENCIES', 'currencies');
                if (!$this->tableExists($t)) return null;
                return [$t, 'currencies_id', [
                    'title' => ['title', 'string:32'],
                    'code' => ['code', 'string:3'],
                    'symbol_left' => ['symbol_left', 'string:12'],
                    'symbol_right' => ['symbol_right', 'string:12'],
                    'decimal_point' => ['decimal_point', 'string:2'],
                    'thousands_point' => ['thousands_point', 'string:2'],
                    'decimal_places' => ['decimal_places', 'int'],
                    'value' => ['value', 'float'],
                ]];
            case 'languages':
                $t = $this->tbl('TABLE_LANGUAGES', 'languages');
                if (!$this->tableExists($t)) return null;
                return [$t, 'languages_id', [
                    'name' => ['name', 'string:32'],
                    'code' => ['code', 'string:2'],
                    'image' => ['image', 'string:64'],
                    'directory' => ['directory', 'string:32'],
                    'sort_order' => ['sort_order', 'int'],
                ]];
            case 'tax_rates':
                $t = $this->tbl('TABLE_TAX_RATES', 'tax_rates');
                if (!$this->tableExists($t)) return null;
                return [$t, 'tax_rates_id', [
                    'tax_zone_id' => ['tax_zone_id', 'int'],
                    'tax_class_id' => ['tax_class_id', 'int'],
                    'tax_priority' => ['tax_priority', 'int'],
                    'tax_rate' => ['tax_rate', 'float'],
                    'rate' => ['tax_rate', 'float'],
                    'tax_description' => ['tax_description', 'string:255'],
                    'description' => ['tax_description', 'string:255'],
                ]];
            case 'geo_zones':
                $t = $this->tbl('TABLE_GEO_ZONES', 'geo_zones');
                if (!$this->tableExists($t)) return null;
                return [$t, 'geo_zone_id', [
                    'name' => ['geo_zone_name', 'string:255'],
                    'geo_zone_name' => ['geo_zone_name', 'string:255'],
                    'description' => ['geo_zone_description', 'string:255'],
                    'geo_zone_description' => ['geo_zone_description', 'string:255'],
                ]];
        }
        return null;
    }

    /** Convert whitelisted api fields to column=>value, type-checked via sqlValue literals later. */
    private function specData(array $spec, array $item): array
    {
        $data = [];
        foreach ($spec as $field => [$column, $type]) {
            if (!array_key_exists($field, $item)) continue;
            $v = $item[$field];
            // Normalize through the same rules sqlValue applies, but keep raw values
            // so insertFiltered/updateFiltered can type-check against the column.
            if ($type === 'int' || $type === 'bool') $v = (int)$v;
            elseif ($type === 'float') $v = (float)$v;
            elseif ($type === 'yn') $v = ((int)$v ? 'Y' : 'N');
            elseif (str_starts_with($type, 'string:')) $v = substr((string)$v, 0, (int)substr($type, 7));
            elseif ($type === 'date') {
                $lit = $this->sqlValue('date', $v);
                $v = trim($lit, "'");
            } else $v = (string)$v;
            $data[$column] = $v;
        }
        return $data;
    }

    private function updateGenericDataset(string $dataset, array $item): void
    {
        $spec = $this->genericDatasetSpec($dataset);
        if ($spec === null) throw new InvalidArgumentException("Dataset '$dataset' table not found on this store");
        [$table, $pk, $fields] = $spec;
        $id = (int)($item['id'] ?? 0);
        if ($id <= 0 || !$this->exists($table, $pk, $id)) {
            throw new InvalidArgumentException("$dataset record $id not found");
        }
        $data = $this->specData($fields, $item);
        if ($data === []) throw new InvalidArgumentException("$dataset record $id: nothing to update");
        foreach (['last_modified', 'sale_date_last_modified'] as $stamp) {
            if ($this->columnExists($table, $stamp)) $data[$stamp] = date('Y-m-d H:i:s');
        }
        $this->updateFiltered($table, "$pk=$id", $data);
    }

    private function createGenericDataset(string $dataset, array $item): int
    {
        global $db;
        if ($dataset === 'customers') return $this->createCustomer($item);
        $spec = $this->genericDatasetSpec($dataset);
        if ($spec === null) throw new InvalidArgumentException("Dataset '$dataset' table not found on this store");
        [$table, $pk, $fields] = $spec;
        $data = $this->specData($fields, $item);
        if ($data === []) throw new InvalidArgumentException("Nothing to create in $dataset");
        foreach (['date_added', 'sale_date_added', 'last_modified', 'sale_date_last_modified'] as $stamp) {
            if ($this->columnExists($table, $stamp) && !isset($data[$stamp])) {
                $data[$stamp] = date('Y-m-d H:i:s');
            }
        }
        // Some tables use a non-auto-increment pk shared across rows.
        $cols = $this->tableColumns($table);
        if (isset($cols[$pk]) && !str_contains(strtolower($cols[$pk]['extra']), 'auto_increment')
            && !isset($data[$pk])) {
            $data[$pk] = $this->nextId($table, $pk);
        }
        $id = $this->insertFiltered($table, $data);
        return $id > 0 ? $id : (int)($data[$pk] ?? 0);
    }

    private function deleteGenericDataset(string $dataset, int $id): void
    {
        global $db;
        if ($dataset === 'customers') { $this->deleteCustomer($id); return; }
        $spec = $this->genericDatasetSpec($dataset);
        if ($spec === null) throw new InvalidArgumentException("Dataset '$dataset' table not found on this store");
        [$table, $pk] = $spec;
        if (!$this->exists($table, $pk, $id)) {
            throw new InvalidArgumentException("$dataset record $id not found");
        }
        if ($dataset === 'currencies') {
            $r = $db->Execute("SELECT code FROM $table WHERE $pk=$id LIMIT 1");
            $default = (string)$this->configRaw('DEFAULT_CURRENCY', '');
            if (!$r->EOF && $default !== '' && strcasecmp((string)$r->fields['code'], $default) === 0) {
                throw new InvalidArgumentException('Cannot delete the store default currency');
            }
        }
        if ($dataset === 'languages') {
            $r = $db->Execute("SELECT code FROM $table WHERE $pk=$id LIMIT 1");
            $default = (string)$this->configRaw('DEFAULT_LANGUAGE', '');
            if (!$r->EOF && $default !== '' && strcasecmp((string)$r->fields['code'], $default) === 0) {
                throw new InvalidArgumentException('Cannot delete the store default language');
            }
            $c = $db->Execute("SELECT COUNT(*) AS c FROM $table");
            if ((int)$c->fields['c'] <= 1) {
                throw new InvalidArgumentException('Cannot delete the only language');
            }
        }
        if ($dataset === 'geo_zones') {
            $map = $this->tbl('TABLE_ZONES_TO_GEO_ZONES', 'zones_to_geo_zones');
            if ($this->tableExists($map)) $db->Execute("DELETE FROM $map WHERE geo_zone_id=$id");
        }
        $db->Execute("DELETE FROM $table WHERE $pk=$id");
    }

    /** Create a customer + address_book row with a random unknown password. */
    private function createCustomer(array $item): int
    {
        global $db;
        $firstname = trim((string)($item['firstname'] ?? ''));
        $lastname = trim((string)($item['lastname'] ?? ''));
        $email = trim((string)($item['email'] ?? ''));
        if ($firstname === '' || $lastname === '') {
            throw new InvalidArgumentException('Customer firstname and lastname are required');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Invalid customer email '$email'");
        }
        $dup = $db->Execute("SELECT customers_id FROM " . TABLE_CUSTOMERS
            . " WHERE customers_email_address='" . zen_db_input($email) . "' LIMIT 1");
        if (!$dup->EOF) {
            throw new InvalidArgumentException("A customer with email $email already exists (id "
                . (int)$dup->fields['customers_id'] . ')');
        }
        $plain = bin2hex(random_bytes(24));
        $hash = function_exists('zen_encrypt_password')
            ? zen_encrypt_password($plain)
            : password_hash($plain, PASSWORD_DEFAULT);
        $id = $this->insertFiltered(TABLE_CUSTOMERS, [
            'customers_gender' => in_array(strtolower((string)($item['gender'] ?? '')), ['m', 'f'], true)
                ? strtolower((string)$item['gender']) : null,
            'customers_firstname' => substr($firstname, 0, 255),
            'customers_lastname' => substr($lastname, 0, 255),
            'customers_dob' => !empty($item['dob']) ? (string)$item['dob'] : null,
            'customers_email_address' => substr($email, 0, 255),
            'customers_nick' => substr((string)($item['nick'] ?? ''), 0, 255),
            'customers_default_address_id' => 0,
            'customers_telephone' => substr(trim((string)($item['telephone'] ?? $item['phone'] ?? '')), 0, 32),
            'customers_fax' => substr(trim((string)($item['fax'] ?? '')), 0, 32),
            'customers_password' => $hash,
            'customers_newsletter' => !empty($item['newsletter']) ? 1 : 0,
            'customers_group_pricing' => (int)($item['group'] ?? 0),
            'customers_authorization' => 0,
            'customers_referral' => '',
        ], ['customers_password']);
        $addr = is_array($item['address'] ?? null) ? $item['address'] : $item;
        $countryId = (int)($addr['country_id'] ?? $item['country_id'] ?? 0);
        if ($countryId <= 0 && trim((string)($addr['country'] ?? '')) !== '') {
            $countries = $this->tbl('TABLE_COUNTRIES', 'countries');
            if ($this->tableExists($countries)) {
                $cr = $db->Execute("SELECT countries_id FROM $countries WHERE countries_name='"
                    . zen_db_input(trim((string)$addr['country'])) . "' OR countries_iso_code_2='"
                    . zen_db_input(trim((string)$addr['country'])) . "' LIMIT 1");
                if (!$cr->EOF) $countryId = (int)$cr->fields['countries_id'];
            }
        }
        $ab = $this->tbl('TABLE_ADDRESS_BOOK', 'address_book');
        if ($this->tableExists($ab)) {
            $addressId = $this->insertFiltered($ab, [
                'customers_id' => $id,
                'entry_gender' => in_array(strtolower((string)($item['gender'] ?? '')), ['m', 'f'], true)
                    ? strtolower((string)$item['gender']) : null,
                'entry_company' => substr(trim((string)($addr['company'] ?? '')), 0, 255),
                'entry_firstname' => substr($firstname, 0, 255),
                'entry_lastname' => substr($lastname, 0, 255),
                'entry_street_address' => substr(trim((string)($addr['street_address'] ?? $addr['address'] ?? $addr['address1'] ?? '')), 0, 255),
                'entry_suburb' => substr(trim((string)($addr['suburb'] ?? $addr['address2'] ?? '')), 0, 255),
                'entry_postcode' => substr(trim((string)($addr['postcode'] ?? $addr['zip'] ?? '')), 0, 32),
                'entry_city' => substr(trim((string)($addr['city'] ?? '')), 0, 255),
                'entry_state' => substr(trim((string)($addr['state'] ?? '')), 0, 255),
                'entry_country_id' => $countryId,
                'entry_zone_id' => (int)($addr['zone_id'] ?? 0),
            ]);
            if ($addressId > 0) {
                $this->updateFiltered(TABLE_CUSTOMERS, "customers_id=$id",
                    ['customers_default_address_id' => $addressId]);
            }
        }
        $info = $this->tbl('TABLE_CUSTOMERS_INFO', 'customers_info');
        if ($this->tableExists($info)) {
            $this->insertFiltered($info, [
                'customers_info_id' => $id,
                'customers_info_date_account_created' => date('Y-m-d H:i:s'),
                'customers_info_number_of_logons' => 0,
                'customers_info_date_account_last_modified' => date('Y-m-d H:i:s'),
            ]);
        }
        return $id;
    }

    private function deleteCustomer(int $id): void
    {
        global $db;
        if (!$this->exists(TABLE_CUSTOMERS, 'customers_id', $id)) {
            throw new InvalidArgumentException("Customer $id not found");
        }
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        if ($this->tableExists($orders)) {
            $r = $db->Execute("SELECT COUNT(*) AS c FROM $orders WHERE customers_id=$id");
            if ((int)$r->fields['c'] > 0) {
                throw new InvalidArgumentException("Customer $id has orders and cannot be deleted (order history is kept)");
            }
        }
        $ab = $this->tbl('TABLE_ADDRESS_BOOK', 'address_book');
        if ($this->tableExists($ab)) $db->Execute("DELETE FROM $ab WHERE customers_id=$id");
        $info = $this->tbl('TABLE_CUSTOMERS_INFO', 'customers_info');
        if ($this->tableExists($info)) $db->Execute("DELETE FROM $info WHERE customers_info_id=$id");
        $db->Execute("DELETE FROM " . TABLE_CUSTOMERS . " WHERE customers_id=$id");
    }

    // ------------------------------------------------------------------
    // Tools: database backup / restore / autobackup (v3.2.0)
    // Backups are real SQL dumps (they contain whatever the tables contain),
    // so the folder is deny-all protected and downloads need the API token.
    // ------------------------------------------------------------------

    /**
     * Random backup folder name, generated once and stored in
     * configuration under a TOKEN-named key so the configuration
     * dataset masks it. An unguessable folder name matters on servers
     * that ignore .htaccess (nginx): the deny files below cannot be
     * the only protection for full database dumps.
     */
    private function backupFolderName(bool $create): ?string
    {
        $name = (string)$this->configRaw('ZENX_SM_BACKUP_FOLDER_TOKEN', '');
        if (preg_match('/^zenx-sm-backups-[0-9a-f]{16,64}$/', $name)) return $name;
        if (!$create) return null;
        $name = 'zenx-sm-backups-' . bin2hex(random_bytes(8));
        $this->saveConfigRaw('ZENX_SM_BACKUP_FOLDER_TOKEN', $name,
            'Store Manager backup folder');
        return $name;
    }

    /** Candidate backup directories for new backups, best first. */
    private function backupDirCandidates(bool $create): array
    {
        $root = $this->catalogRoot();
        $folder = $this->backupFolderName($create);
        $candidates = [];
        if ($folder !== null) {
            // Prefer a folder beside (outside) the web root, where no
            // web server serves it at all, when that is writable.
            $parent = dirname($root);
            if ($parent !== $root && $parent !== '/' && $parent !== '.') {
                $candidates[] = $parent . '/' . $folder;
            }
            $candidates[] = $root . '/backups/' . $folder;
        }
        // Plugin sibling dir survives version-folder removal on upgrade:
        // .../zc_plugins/ZenxStoreManager/backups
        $candidates[] = dirname(__DIR__, 4) . '/backups';
        if (is_dir($root . '/admin')) {
            $candidates[] = $root . '/admin/backups/zenx_store_manager';
        }
        $candidates[] = $root . '/backups/zenx_store_manager';
        return array_values(array_unique($candidates));
    }

    /** Every directory that may hold backups, new and legacy locations. */
    private function backupScanDirs(): array
    {
        $root = $this->catalogRoot();
        $dirs = $this->backupDirCandidates(false);
        $parent = dirname($root);
        foreach (glob($parent . '/zenx-sm-backups-*') ?: [] as $dir) {
            if (is_dir($dir)) $dirs[] = $dir;
        }
        foreach (glob($root . '/backups/zenx-sm-backups-*') ?: [] as $dir) {
            if (is_dir($dir)) $dirs[] = $dir;
        }
        $dirs[] = $parent . '/zenx_store_manager_backups';
        return array_values(array_unique($dirs));
    }

    /** Deny-all guards for a backup folder (Apache, IIS, directory listing). */
    private function protectBackupDir(string $dir): void
    {
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess',
                "Require all denied\nDeny from all\n");
        }
        if (!is_file($dir . '/web.config')) {
            @file_put_contents($dir . '/web.config',
                "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
                . "<configuration><system.webServer><authorization>"
                . "<deny users=\"*\" /></authorization></system.webServer>"
                . "</configuration>\n");
        }
        if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
    }

    /**
     * Protected backups directory. With $create (the default) it is
     * created on demand; with false it only reports an existing
     * directory (or the legacy path) and creates nothing — read-only
     * callers such as diagnostics must not create folders.
     */
    private function backupDir(bool $create = true): string
    {
        if (!$create) {
            foreach ($this->backupScanDirs() as $dir) {
                if (is_dir($dir)) return $dir;
            }
            return $this->catalogRoot() . '/backups/zenx_store_manager';
        }
        foreach ($this->backupDirCandidates(true) as $dir) {
            if (!is_dir($dir)) @mkdir($dir, 0750, true);
            if (is_dir($dir) && is_writable($dir)) {
                $this->protectBackupDir($dir);
                return $dir;
            }
        }
        throw new InvalidArgumentException('No writable backups directory could be created '
            . '(tried beside the web root, backups/, plugin folder)');
    }

    /**
     * Existing backup files across all known locations (new random
     * names and legacy names alike): basename => [abs, size, modified].
     * Listing never creates a folder.
     */
    private function backupFiles(): array
    {
        $files = [];
        foreach ($this->backupScanDirs() as $dir) {
            if (!is_dir($dir)) continue;
            foreach (glob($dir . '/*.sql') ?: [] as $abs) {
                $base = basename($abs);
                $mtime = (int)@filemtime($abs);
                if (isset($files[$base]) && $files[$base]['mtime'] >= $mtime) continue;
                $files[$base] = ['abs' => $abs,
                    'size' => (int)@filesize($abs),
                    'modified' => date('Y-m-d H:i:s', $mtime),
                    'mtime' => $mtime];
            }
        }
        uasort($files, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
        return $files;
    }

    private function sqlEscapeValue($value, string $type): string
    {
        if ($value === null) return 'NULL';
        $t = strtolower($type);
        if (preg_match('/(blob|binary)/', $t) && (string)$value !== '') {
            return '0x' . bin2hex((string)$value);
        }
        if (preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|numeric|float|double|real|bit)/', $t)
            && is_numeric($value)) {
            return (string)$value;
        }
        $v = str_replace(['\\', "'", "\0", "\n", "\r", "\x1a"],
            ['\\\\', "\\'", '\\0', '\\n', '\\r', '\\Z'], (string)$value);
        return "'" . $v . "'";
    }

    /** Generate a SQL dump file. Returns [file, size, tables[]]. */
    private function makeBackup(string $scope, array $requestedTables, string $prefix): array
    {
        global $db;
        @set_time_limit(0);
        $all = $this->allTables();
        if ($scope === 'tables') {
            $tables = [];
            foreach ($requestedTables as $name) {
                $resolved = $this->resolveTable(trim((string)$name));
                if ($resolved === null) {
                    throw new InvalidArgumentException("Table '" . trim((string)$name) . "' does not exist");
                }
                $tables[] = $resolved;
            }
            $tables = array_values(array_unique($tables));
            if ($tables === []) throw new InvalidArgumentException('No tables given for tables-scope backup');
        } else {
            $tables = $all;
        }
        $dir = $this->backupDir();
        // 128-bit random suffix: on a server that ignores the deny
        // files, the name itself must not be guessable from the date.
        $file = ''; $abs = ''; $fh = false;
        for ($attempt = 0; $attempt < 3 && $fh === false; $attempt++) {
            $file = $prefix . date('Ymd-His') . '-' . bin2hex(random_bytes(16)) . '.sql';
            $abs = $dir . '/' . $file;
            $fh = @fopen($abs, 'xb');
        }
        if ($fh === false) throw new InvalidArgumentException('Could not create backup file');
        fwrite($fh, "-- zenX Store Manager backup v" . self::VERSION . "\n"
            . "-- Created: " . date('Y-m-d H:i:s') . "  Scope: $scope  Tables: "
            . count($tables) . "\n"
            . "SET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
        foreach ($tables as $table) {
            $create = $db->Execute("SHOW CREATE TABLE `" . str_replace('`', '', $table) . "`");
            $createSql = '';
            if (!$create->EOF) {
                $vals = array_values($create->fields);
                $createSql = (string)($vals[1] ?? '');
            }
            fwrite($fh, "-- Table: $table\nDROP TABLE IF EXISTS `$table`;\n");
            if ($createSql !== '') fwrite($fh, $createSql . ";\n");
            $cols = $this->tableColumns($table);
            $colNames = array_keys($cols);
            $quotedCols = implode(',', array_map(static fn($c) => "`$c`", $colNames));
            $batch = [];
            $flush = static function () use ($fh, $table, $quotedCols, &$batch): void {
                if ($batch === []) return;
                fwrite($fh, "INSERT INTO `$table` ($quotedCols) VALUES\n"
                    . implode(",\n", $batch) . ";\n");
                $batch = [];
            };
            $r = $db->Execute("SELECT * FROM `" . str_replace('`', '', $table) . "`");
            while (!$r->EOF) {
                $vals = [];
                foreach ($colNames as $c) {
                    $vals[] = $this->sqlEscapeValue($r->fields[$c] ?? null, $cols[$c]['type']);
                }
                $batch[] = '(' . implode(',', $vals) . ')';
                if (count($batch) >= 100) $flush();
                $r->MoveNext();
            }
            $flush();
            fwrite($fh, "\n");
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        @chmod($abs, 0640);
        return [$file, (int)@filesize($abs), $tables, $dir];
    }

    /** POST tools_backup {scope:"db"|"tables", tables?} */
    public function toolsBackup(array $body): array
    {
        $scope = strtolower(trim((string)($body['scope'] ?? 'db')));
        if (!in_array($scope, ['db', 'tables'], true)) {
            return ['ok' => false, 'error' => 'scope must be "db" or "tables"'];
        }
        $requested = is_array($body['tables'] ?? null) ? $body['tables'] : [];
        [$file, $size, $tables, $dir] = $this->makeBackup($scope, $requested, 'zenx-sm-backup-');
        $this->log('tools_backup', "$scope backup $file (" . count($tables) . " tables, $size bytes)");
        return ['ok' => true, 'file' => $file,
            'path' => $this->relPath($dir . '/' . $file),
            'size' => $size, 'tables' => $tables, 'table_count' => count($tables)];
    }

    /** GET tools_backups */
    public function toolsBackups(): array
    {
        $items = [];
        foreach ($this->backupFiles() as $file => $meta) {
            $items[] = ['file' => $file, 'size' => $meta['size'],
                'modified' => $meta['modified']];
        }
        return ['ok' => true, 'items' => $items,
            'dir' => $this->relPath($this->backupDir(false))];
    }

    /**
     * GET tools_backup_download?file= (base64, <20MB only).
     * NOTE: a backup is a full database dump — it contains whatever
     * the tables contain, credentials included. This download is
     * token-authenticated and audit-logged, and the documentation
     * must never promise that credentials are unreachable through it;
     * the token is administrator-equivalent for this action.
     */
    public function toolsBackupDownload(string $file): array
    {
        $files = $this->backupFiles();
        $base = basename($file);
        if (!isset($files[$base])) {
            return ['ok' => false, 'error' => "Backup '$base' not found (see tools_backups)"];
        }
        $size = $files[$base]['size'];
        if ($size >= 20971520) {
            return ['ok' => false, 'file' => $base, 'size' => $size,
                'error' => 'Backup is 20 MB or larger; fetch it via FTP or the admin '
                    . 'backups folder instead of the API'];
        }
        $content = (string)@file_get_contents($files[$base]['abs']);
        $this->log('tools_backup_download', "$base ($size bytes)");
        return ['ok' => true, 'file' => $base, 'size' => $size,
            'content_base64' => base64_encode($content)];
    }

    /** Split SQL into statements, honoring quotes/backticks/comments. */
    public static function splitSql(string $sql): array
    {
        $stmts = []; $buf = ''; $len = strlen($sql);
        $inSingle = $inDouble = $inBacktick = $inLine = $inBlock = false;
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i]; $next = $i + 1 < $len ? $sql[$i + 1] : '';
            if ($inLine) {
                if ($c === "\n") { $inLine = false; $buf .= $c; }
                continue;
            }
            if ($inBlock) {
                if ($c === '*' && $next === '/') { $inBlock = false; $i++; }
                continue;
            }
            if ($inSingle) {
                $buf .= $c;
                if ($c === '\\' && $next !== '') { $buf .= $next; $i++; }
                elseif ($c === "'" && $next === "'") { $buf .= $next; $i++; }
                elseif ($c === "'") $inSingle = false;
                continue;
            }
            if ($inDouble) {
                $buf .= $c;
                if ($c === '\\' && $next !== '') { $buf .= $next; $i++; }
                elseif ($c === '"') $inDouble = false;
                continue;
            }
            if ($inBacktick) {
                $buf .= $c;
                if ($c === '`') $inBacktick = false;
                continue;
            }
            if ($c === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
                $inLine = true; continue;
            }
            if ($c === '#') { $inLine = true; continue; }
            if ($c === '/' && $next === '*') { $inBlock = true; $i++; continue; }
            if ($c === "'") { $inSingle = true; $buf .= $c; continue; }
            if ($c === '"') { $inDouble = true; $buf .= $c; continue; }
            if ($c === '`') { $inBacktick = true; $buf .= $c; continue; }
            if ($c === ';') {
                if (trim($buf) !== '') $stmts[] = trim($buf);
                $buf = ''; continue;
            }
            $buf .= $c;
        }
        if (trim($buf) !== '') $stmts[] = trim($buf);
        return $stmts;
    }

    /**
     * Direct mysqli connection for statements whose failure must be
     * reported, not fatal: Zen Cart's $db->Execute() ends the request
     * with a 503 page on any SQL error, which made a mistyped
     * custom_sql query (or one bad restore statement) kill the reply
     * and log a fatal. Credentials come from the store's own
     * configure.php constants and are never logged or returned.
     * Returns null when a direct connection is not possible.
     */
    private function rawDbConnection()
    {
        if (!function_exists('mysqli_connect')
            || !defined('DB_SERVER') || !defined('DB_SERVER_USERNAME')
            || !defined('DB_SERVER_PASSWORD') || !defined('DB_DATABASE')) {
            return null;
        }
        $host = (string)DB_SERVER;
        $port = null; $socket = null;
        if (defined('DB_SERVER_PORT') && (int)DB_SERVER_PORT > 0) {
            $port = (int)DB_SERVER_PORT;
        } elseif (preg_match('/^(.+):(\d+)$/', $host, $m)) {
            $host = $m[1]; $port = (int)$m[2];
        } elseif (preg_match('#^(.+):(/.*)$#', $host, $m)) {
            $host = $m[1]; $socket = $m[2];
        }
        if (function_exists('mysqli_report')) mysqli_report(MYSQLI_REPORT_OFF);
        $link = @mysqli_connect($host, (string)DB_SERVER_USERNAME,
            (string)DB_SERVER_PASSWORD, (string)DB_DATABASE, $port, $socket);
        if ($link === false) return null;
        @mysqli_set_charset($link, 'utf8mb4');
        return $link;
    }

    /**
     * Run one statement on the direct connection.
     * Returns [ok, rows|null, columns, affected|null, error, errno].
     * Error text has string literals redacted before it leaves here.
     */
    private function execRawStatement($link, string $sql, int $maxRows = 501): array
    {
        $result = @mysqli_query($link, $sql);
        if ($result === false) {
            return [false, null, [], null,
                $this->redactSql((string)mysqli_error($link)),
                (int)mysqli_errno($link)];
        }
        if ($result instanceof mysqli_result) {
            $columns = [];
            foreach (mysqli_fetch_fields($result) ?: [] as $field) {
                $columns[] = (string)$field->name;
            }
            $rows = [];
            while (count($rows) < $maxRows
                && ($row = mysqli_fetch_assoc($result)) !== null) {
                $rows[] = $row;
            }
            mysqli_free_result($result);
            return [true, $rows, $columns, null, '', 0];
        }
        return [true, null, [], (int)mysqli_affected_rows($link), '', 0];
    }

    /** POST tools_restore {file, confirm:"RESTORE"} */
    public function toolsRestore(array $body): array
    {
        if (($body['confirm'] ?? '') !== 'RESTORE') {
            return ['ok' => false, 'error' => 'Refused: send confirm:"RESTORE" to restore a backup'];
        }
        $base = basename((string)($body['file'] ?? ''));
        $files = $this->backupFiles();
        if (!isset($files[$base])) {
            return ['ok' => false, 'error' => "Backup '$base' not found (only listed backup files can be restored)"];
        }
        // Statements run on a direct connection that returns errors:
        // through $db->Execute() the first bad statement would end the
        // request mid-restore with no reply at all. Refuse up front
        // if that connection is unavailable, before changing anything.
        $link = $this->rawDbConnection();
        if ($link === null) {
            return ['ok' => false, 'error' => 'Restore needs a direct database '
                . 'connection to report statement failures safely, and one could '
                . 'not be opened. Nothing was changed.'];
        }
        @set_time_limit(0);
        [$preFile] = $this->makeBackup('db', [], 'zenx-sm-prerestore-');
        $sql = (string)@file_get_contents($files[$base]['abs']);
        $statements = self::splitSql($sql);
        $executed = 0; $errors = []; $firstFailure = null;
        foreach ($statements as $i => $stmt) {
            [$ok, , , , $error, $errno] = $this->execRawStatement($link, $stmt, 0);
            if ($ok) {
                $executed++;
                continue;
            }
            // Stop cleanly at the first failure and say exactly where:
            // continuing past a failed DROP/CREATE only compounds it.
            $firstFailure = ['statement' => $i + 1, 'errno' => $errno,
                'error' => substr($error, 0, 300)];
            $errors[] = 'Statement ' . ($i + 1) . ' failed (error ' . $errno
                . '): ' . substr($error, 0, 200);
            break;
        }
        mysqli_close($link);
        $this->schemaCache = [];
        self::$schemaEnsured = false;
        try { $this->clearDbCache(); } catch (Throwable $e) { /* table may be gone */ }
        try {
            $this->log('tools_restore', "$base restored: $executed/"
                . count($statements) . " statements, " . count($errors)
                . " errors, pre-restore backup $preFile");
        } catch (Throwable $e) { /* restored DB may lack the log table */ }
        return ['ok' => $errors === [], 'file' => $base,
            'pre_restore_backup' => $preFile,
            'statements' => count($statements), 'executed' => $executed,
            'stopped_early' => $firstFailure !== null,
            'first_failure' => $firstFailure,
            'errors' => $errors];
    }

    private function autobackupConfig(): array
    {
        return [
            'enabled' => (string)$this->configRaw('ZENX_SM_AUTOBACKUP_ENABLED', '0') === '1',
            'frequency' => (string)$this->configRaw('ZENX_SM_AUTOBACKUP_FREQUENCY', 'daily'),
            'keep' => max(1, (int)$this->configRaw('ZENX_SM_AUTOBACKUP_KEEP', '7')),
            'last_run' => (string)$this->configRaw('ZENX_SM_AUTOBACKUP_LAST_RUN', ''),
        ];
    }

    /** GET/POST tools_autobackup {enabled,frequency,keep} */
    public function toolsAutobackup(?array $body): array
    {
        if ($body !== null) {
            if (isset($body['frequency'])
                && !in_array(strtolower(trim((string)$body['frequency'])),
                    ['daily', 'weekly', 'monthly'], true)) {
                return ['ok' => false, 'error' => 'frequency must be daily, weekly or monthly'];
            }
            if (isset($body['enabled'])) {
                $this->saveConfigRaw('ZENX_SM_AUTOBACKUP_ENABLED',
                    !empty($body['enabled']) ? '1' : '0', 'Store Manager auto-backup enabled');
            }
            if (isset($body['frequency'])) {
                $freq = strtolower(trim((string)$body['frequency']));
                $this->saveConfigRaw('ZENX_SM_AUTOBACKUP_FREQUENCY', $freq,
                    'Store Manager auto-backup frequency');
            }
            if (isset($body['keep'])) {
                $keep = max(1, min(100, (int)$body['keep']));
                $this->saveConfigRaw('ZENX_SM_AUTOBACKUP_KEEP', (string)$keep,
                    'Store Manager auto-backup keep count');
            }
            $this->log('tools_autobackup', 'settings updated');
        }
        return ['ok' => true] + $this->autobackupConfig() + [
            'note' => 'Execution needs a cron job hitting '
                . 'index.php?main_page=zenx_store_manager_api&sm_action=tools_autobackup_run '
                . 'with the Authorization: Bearer <token> header (e.g. daily). '
                . 'The run itself enforces enabled/frequency and prunes old auto-backups.',
        ];
    }

    /** GET/POST tools_autobackup_run — cron entry point (token-authenticated). */
    public function toolsAutobackupRun(array $body): array
    {
        $cfg = $this->autobackupConfig();
        if (!$cfg['enabled'] && empty($body['force'])) {
            return ['ok' => true, 'ran' => false, 'skipped' => 'auto-backup is disabled'] + $cfg;
        }
        if (empty($body['force']) && $cfg['last_run'] !== '') {
            $interval = ['daily' => 86400, 'weekly' => 604800, 'monthly' => 2592000]
                [$cfg['frequency']] ?? 86400;
            $last = strtotime($cfg['last_run']);
            if ($last !== false && time() - $last < $interval) {
                return ['ok' => true, 'ran' => false,
                    'skipped' => 'not due yet (frequency ' . $cfg['frequency'] . ')'] + $cfg;
            }
        }
        [$file, $size, $tables] = $this->makeBackup('db', [], 'zenx-sm-autobackup-');
        $this->saveConfigRaw('ZENX_SM_AUTOBACKUP_LAST_RUN', date('Y-m-d H:i:s'),
            'Store Manager auto-backup last run');
        // Prune old auto-backups to the keep count.
        $auto = array_filter($this->backupFiles(),
            static fn(string $name): bool => str_starts_with($name, 'zenx-sm-autobackup-'),
            ARRAY_FILTER_USE_KEY);
        $pruned = 0;
        foreach (array_slice($auto, $cfg['keep'], null, true) as $meta) {
            if (@unlink($meta['abs'])) $pruned++;
        }
        $this->log('tools_autobackup_run', "$file (" . count($tables)
            . " tables, $size bytes), pruned $pruned");
        return ['ok' => true, 'ran' => true, 'file' => $file, 'size' => $size,
            'tables' => count($tables), 'pruned' => $pruned] + $this->autobackupConfig();
    }

    // ------------------------------------------------------------------
    // Diagnostics / compatibility / logs (v3.2.0)
    // ------------------------------------------------------------------

    private function shippingLabelsDetection(): array
    {
        global $db;
        $tables = [];
        foreach (['zenx_labels', 'jns_shipping_labels', 'zenx_shipping_labels',
                  'sm_stamps_labels'] as $stock) {
            $t = $this->firstTable([$stock]);
            if ($t !== null) $tables[] = $t;
        }
        $plugin = null;
        $pc = $this->tbl('TABLE_PLUGIN_CONTROL', 'plugin_control');
        if ($this->tableExists($pc)) {
            $r = $db->Execute("SELECT * FROM $pc");
            while (!$r->EOF) {
                $f = $r->fields;
                $hay = strtolower((string)($f['unique_key'] ?? '') . ' '
                    . (string)($f['name'] ?? ''));
                if (str_contains($hay, 'label')) {
                    $plugin = [
                        'id' => (string)($f['unique_key'] ?? $f['name'] ?? ''),
                        'name' => (string)($f['name'] ?? ''),
                        'version' => (string)($f['version'] ?? $f['installed_version'] ?? ''),
                        'status' => in_array($f['status'] ?? 1, [1, '1', true, 'enabled', 'active'], true) ? 1 : 0,
                    ];
                    break;
                }
                $r->MoveNext();
            }
        }
        return ['available' => $tables !== [] || $plugin !== null,
            'tables' => $tables, 'plugin' => $plugin];
    }

    /** GET diagnostics — no secrets, no absolute paths. */
    public function diagnostics(): array
    {
        global $db;
        $zcVersion = '';
        if (defined('PROJECT_VERSION_MAJOR')) {
            $zcVersion = PROJECT_VERSION_MAJOR
                . (defined('PROJECT_VERSION_MINOR') ? '.' . PROJECT_VERSION_MINOR : '');
        } elseif (defined('PROJECT_VERSION')) {
            $zcVersion = (string)PROJECT_VERSION;
        }
        $dbVersion = '';
        try {
            $r = $db->Execute("SELECT VERSION() AS v");
            if (!$r->EOF) $dbVersion = (string)$r->fields['v'];
        } catch (Throwable $e) { /* leave blank */ }
        $counts = [];
        foreach (['products' => TABLE_PRODUCTS, 'categories' => TABLE_CATEGORIES,
                  'customers' => TABLE_CUSTOMERS,
                  'orders' => $this->tbl('TABLE_ORDERS', 'orders')] as $key => $table) {
            if ($this->tableExists($table)) {
                $r = $db->Execute("SELECT COUNT(*) AS c FROM $table");
                $counts[$key] = (int)$r->fields['c'];
            } else {
                $counts[$key] = null;
            }
        }
        $root = $this->catalogRoot();
        $dirs = [];
        foreach (['images' => $root . '/images',
                  'email' => $root . '/email',
                  'includes/email_templates' => $root . '/includes/email_templates'] as $label => $abs) {
            $dirs[$label] = ['exists' => is_dir($abs),
                'writable' => is_dir($abs) && is_writable($abs)];
        }
        // Peek only: diagnostics must not create the backup folder.
        $backupAbs = $this->backupDir(false);
        $dirs['backups'] = ['exists' => is_dir($backupAbs),
            'writable' => is_dir($backupAbs) && is_writable($backupAbs),
            'path' => $this->relPath($backupAbs)];
        $labels = $this->shippingLabelsDetection();
        $diskFree = @disk_free_space($root);
        return ['ok' => true,
            'plugin_version' => self::VERSION,
            'php_version' => PHP_VERSION,
            'zencart_version' => $zcVersion,
            'db_version' => $dbVersion,
            'db_prefix' => DB_PREFIX,
            'counts' => $counts,
            'writable_dirs' => $dirs,
            'plugin_tables' => [
                'zenx_store_manager_log' => $this->tableExists(DB_PREFIX . 'zenx_store_manager_log'),
                'zenx_sm_books_map' => $this->tableExists(DB_PREFIX . 'zenx_sm_books_map'),
            ],
            'disk_free_bytes' => $diskFree === false ? null : (int)$diskFree,
            'extensions' => [
                'gd' => extension_loaded('gd'),
                'mysqli' => extension_loaded('mysqli'),
                'curl' => extension_loaded('curl'),
                'zip' => extension_loaded('zip'),
                'mbstring' => extension_loaded('mbstring'),
            ],
            'shipping_labels' => ['available' => $labels['available'],
                'plugin' => $labels['plugin'], 'tables' => $labels['tables']],
            'zen_books' => $this->booksTable('zenx_checks_bank_accounts') !== null,
            'zen_books_connected' => [
                'check_composer' => $this->anyTableExists(
                    [DB_PREFIX . 'zenx_check_composer_settings', 'zenx_check_composer_settings']),
                'melio_payouts' => $this->anyTableExists(
                    [DB_PREFIX . 'zenx_melio_settings', 'zenx_melio_settings']),
                'recurring_bills' => $this->anyTableExists(
                    [DB_PREFIX . 'zenx_recurring_bills', 'zenx_recurring_bills']),
            ],
        ];
    }

    /** GET compatibility */
    public function compatibility(): array
    {
        global $db;
        $checks = [];
        $add = static function (string $name, bool $ok, string $detail,
                                bool $required = true) use (&$checks): void {
            $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail,
                'required' => $required];
        };
        $add('php_version', version_compare(PHP_VERSION, '8.0.0', '>='),
            'PHP ' . PHP_VERSION . ' (plugin requires 8.0+)');
        $requiredTables = ['products', 'products_description', 'categories',
            'categories_description', 'manufacturers', 'orders', 'orders_products',
            'orders_total', 'orders_status', 'orders_status_history', 'customers',
            'configuration', 'address_book'];
        foreach ($requiredTables as $stock) {
            $t = $this->firstTable([$stock]);
            $add("table:$stock", $t !== null,
                $t !== null ? "found as $t" : 'missing');
        }
        $optionalTables = ['plugin_control', 'admin', 'admin_profiles', 'admin_pages',
            'admin_pages_to_profiles', 'email_archive', 'coupons', 'specials',
            'featured', 'salemaker_sales', 'tax_rates', 'geo_zones', 'currencies',
            'languages', 'product_types', 'zenx_labels'];
        foreach ($optionalTables as $stock) {
            $t = $this->firstTable([$stock]);
            $add("optional_table:$stock", $t !== null,
                $t !== null ? "found as $t" : 'absent (related actions degrade gracefully)',
                false);
        }
        $requiredColumns = [
            'products' => ['products_id', 'products_model', 'products_price',
                'products_quantity', 'products_status'],
            'orders' => ['orders_id', 'customers_id', 'orders_status',
                'order_total', 'date_purchased'],
            'customers' => ['customers_id', 'customers_email_address'],
            'configuration' => ['configuration_key', 'configuration_value'],
        ];
        foreach ($requiredColumns as $stock => $cols) {
            $t = $this->firstTable([$stock]);
            foreach ($cols as $col) {
                $ok = $t !== null && $this->columnExists($t, $col);
                $add("column:$stock.$col", $ok, $ok ? 'present' : 'missing');
            }
        }
        // Custom zenX columns other plugins may have added (all optional).
        $products = $this->firstTable(['products']);
        foreach (['products_cost', 'map_enabled', 'products_is_free_shipping',
                  'product_is_call', 'products_virtual', 'wholesale_price',
                  'products_wholesale'] as $col) {
            $present = $products !== null && $this->columnExists($products, $col);
            $add("zenx_column:products.$col", $present,
                $present ? 'present' : 'absent (optional)', false);
        }
        $add('db_prefix', true, DB_PREFIX === '' ? '(none)' : DB_PREFIX, false);
        $charset = '';
        try {
            $r = $db->Execute("SELECT @@character_set_database AS cs");
            if (!$r->EOF) $charset = (string)$r->fields['cs'];
        } catch (Throwable $e) { /* leave blank */ }
        $add('db_charset', $charset !== '', $charset !== '' ? $charset : 'unknown', false);
        $ok = true;
        foreach ($checks as $c) {
            if ($c['required'] && !$c['ok']) { $ok = false; break; }
        }
        return ['ok' => $ok, 'checks' => $checks];
    }

    /** GET logs?type=program|import|sql|outgoing&limit= */
    public function logs(string $type, int $limit): array
    {
        global $db;
        $limit = max(1, min(500, $limit));
        $type = strtolower(trim($type)) ?: 'program';
        if (!in_array($type, ['program', 'import', 'sql', 'outgoing'], true)) {
            throw new InvalidArgumentException('type must be program, import, sql or outgoing');
        }
        if ($type === 'outgoing') {
            $archive = $this->firstTable(['email_archive']);
            if ($archive === null) {
                return ['ok' => true, 'type' => $type, 'available' => false,
                    'items' => [],
                    'note' => 'email_archive table not present on this store'];
            }
            $cols = $this->tableColumns($archive);
            $pick = static function (array $candidates) use ($cols): ?string {
                foreach ($candidates as $c) if (isset($cols[$c])) return $c;
                return null;
            };
            $toCol = $pick(['email_to', 'to_address', 'recipient', 'email_address', 'to']);
            $subjectCol = $pick(['email_subject', 'subject']);
            $dateCol = $pick(['date_sent', 'date_added', 'created_at', 'date']);
            $select = [];
            $select[] = $toCol !== null ? "`$toCol` AS `to`" : "'' AS `to`";
            $select[] = $subjectCol !== null ? "`$subjectCol` AS subject" : "'' AS subject";
            $select[] = $dateCol !== null ? "`$dateCol` AS date" : "'' AS date";
            $order = $dateCol !== null ? "ORDER BY `$dateCol` DESC" : '';
            // Subject/to/date only — bodies are never returned.
            $r = $db->Execute("SELECT " . implode(',', $select) . " FROM `$archive` $order LIMIT $limit");
            $items = $this->rows($r, static fn(array $f): array => [
                'to' => (string)$f['to'], 'subject' => (string)$f['subject'],
                'date' => (string)($f['date'] ?? ''),
            ]);
            return ['ok' => true, 'type' => $type, 'available' => true, 'items' => $items];
        }
        $this->ensureSchema();
        $where = '';
        if ($type === 'import') {
            $where = "WHERE action LIKE '%import%' OR action LIKE '%bulk%'"
                . " OR action LIKE '%upload%'";
        } elseif ($type === 'sql') {
            $where = "WHERE action LIKE '%sql%' OR action LIKE '%raw%'"
                . " OR action LIKE '%restore%' OR action LIKE '%backup%'";
        }
        $r = $db->Execute("SELECT log_id AS id, action, detail, ip, date_added AS date"
            . " FROM " . DB_PREFIX . "zenx_store_manager_log $where"
            . " ORDER BY log_id DESC LIMIT $limit");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'action' => (string)$f['action'],
            'detail' => (string)($f['detail'] ?? ''), 'ip' => (string)$f['ip'],
            'date' => (string)$f['date'],
        ]);
        return ['ok' => true, 'type' => $type, 'available' => true, 'items' => $items];
    }

    // ------------------------------------------------------------------
    // Raw table browser + custom SQL (v3.2.0)
    // ------------------------------------------------------------------

    /** GET raw_tables */
    public function rawTables(): array
    {
        global $db;
        $items = [];
        try {
            $r = $db->Execute("SHOW TABLE STATUS");
            while (!$r->EOF) {
                $f = $r->fields;
                $items[] = ['name' => (string)$f['Name'],
                    'rows' => isset($f['Rows']) ? (int)$f['Rows'] : null,
                    'engine' => (string)($f['Engine'] ?? '')];
                $r->MoveNext();
                if (count($items) >= 1000) break;
            }
        } catch (Throwable $e) {
            foreach (array_slice($this->allTables(), 0, 1000) as $t) {
                $items[] = ['name' => $t, 'rows' => null, 'engine' => ''];
            }
        }
        usort($items, static fn(array $a, array $b): int =>
            strcasecmp($a['name'], $b['name']));
        return ['ok' => true, 'items' => $items,
            'note' => 'rows is the storage-engine estimate'];
    }

    /** GET raw_table?table=&limit=&offset= */
    public function rawTable(string $table, int $limit, int $offset): array
    {
        global $db;
        $resolved = $this->resolveTable(trim($table));
        if ($resolved === null) throw new InvalidArgumentException("Table '$table' does not exist");
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $columns = [];
        foreach ($this->tableColumns($resolved) as $name => $meta) {
            $columns[] = ['name' => $name, 'type' => $meta['type'],
                'null' => $meta['null'], 'key' => $meta['key'],
                'default' => $meta['default'], 'extra' => $meta['extra'],
                'secret' => self::isSecretColumn($name)];
        }
        $count = $db->Execute("SELECT COUNT(*) AS c FROM `$resolved`");
        $r = $db->Execute("SELECT * FROM `$resolved` LIMIT $limit OFFSET $offset");
        $rows = $this->rows($r, fn(array $f): array => $this->maskRow($f));
        return ['ok' => true, 'table' => $resolved, 'columns' => $columns,
            'total' => (int)$count->fields['c'], 'limit' => $limit,
            'offset' => $offset, 'rows' => $rows, 'items' => $rows];
    }

    /** POST raw_update {table, pk:{col:val}, fields:{}, confirm:"WRITE"} */
    public function rawUpdate(array $body): array
    {
        global $db;
        if (($body['confirm'] ?? '') !== 'WRITE') {
            return ['ok' => false, 'error' => 'Refused: send confirm:"WRITE" for a raw table update'];
        }
        $table = $this->resolveTable(trim((string)($body['table'] ?? '')));
        if ($table === null) return ['ok' => false, 'error' => 'Table does not exist'];
        $pk = is_array($body['pk'] ?? null) ? $body['pk'] : [];
        $fields = is_array($body['fields'] ?? null) ? $body['fields'] : [];
        if ($pk === [] || $fields === []) {
            return ['ok' => false, 'error' => 'Expected JSON {table, pk:{col:val}, fields:{...}, confirm:"WRITE"}'];
        }
        $cols = $this->tableColumns($table);
        $whereParts = [];
        foreach ($pk as $col => $value) {
            if (!isset($cols[$col])) return ['ok' => false, 'error' => "Column $table.$col does not exist"];
            $whereParts[] = "`$col`=" . $this->fieldLiteral($cols[$col], $value, (string)$col);
        }
        foreach (array_keys($fields) as $col) {
            if (!isset($cols[$col])) return ['ok' => false, 'error' => "Column $table.$col does not exist"];
            if (self::isSecretColumn((string)$col)) {
                return ['ok' => false, 'error' => "Column $col is secret-named and cannot be written via the API"];
            }
            if (array_key_exists($col, $pk)) {
                return ['ok' => false, 'error' => "Column $col is part of the pk and cannot be changed here"];
            }
        }
        $where = implode(' AND ', $whereParts);
        $r = $db->Execute("SELECT * FROM `$table` WHERE $where LIMIT 2");
        $before = $this->rows($r, fn(array $f): array => $this->maskRow($f));
        if ($before === []) return ['ok' => false, 'error' => 'No row matches the given pk'];
        if (count($before) > 1) {
            return ['ok' => false, 'error' => 'pk matches more than one row; refusing'];
        }
        // Column-name checks are not enough for the configuration
        // table: configuration_value is only sensitive on some rows.
        // A sensitive row (credential key, or a password-type setting)
        // cannot be edited here at all. Admin/customer password
        // columns are already refused above as secret-named.
        $baseTable = strtolower($table);
        if (DB_PREFIX !== '' && str_starts_with($baseTable, strtolower(DB_PREFIX))) {
            $baseTable = substr($baseTable, strlen(DB_PREFIX));
        }
        if ($baseTable === 'configuration') {
            $rowKey = (string)($before[0]['configuration_key'] ?? '');
            if (self::isSensitiveConfigRow($rowKey,
                    (string)($before[0]['use_function'] ?? ''),
                    (string)($before[0]['set_function'] ?? ''))) {
                return ['ok' => false, 'error' => "Configuration row $rowKey is "
                    . 'sensitive and cannot be edited via raw_update'];
            }
            $newKey = (string)($fields['configuration_key'] ?? $rowKey);
            $newUse = (string)($fields['use_function']
                ?? $before[0]['use_function'] ?? '');
            $newSet = (string)($fields['set_function']
                ?? $before[0]['set_function'] ?? '');
            if (array_key_exists('configuration_value', $fields)
                && self::isSensitiveConfigRow($newKey, $newUse, $newSet)) {
                return ['ok' => false, 'error' => "Configuration row $newKey is "
                    . 'sensitive and cannot be edited via raw_update'];
            }
        }
        $this->updateFiltered($table, $where, $fields);
        // The pre-change row (secrets masked) is kept in the audit log.
        $this->log('raw_update', $table . ' pk ' . json_encode($pk)
            . ' fields ' . implode(',', array_keys($fields))
            . ' before ' . substr((string)json_encode($before[0]), 0, 1500));
        $this->clearDbCache();
        return ['ok' => true, 'table' => $table, 'updated' => 1, 'before' => $before[0]];
    }

    /** Redact string literals before an SQL statement goes into the audit log. */
    private function redactSql(string $sql): string
    {
        $redacted = preg_replace("/'(?:\\\\.|''|[^'\\\\])*'/", "'?'", $sql);
        $redacted = preg_replace('/"(?:\\\\.|""|[^"\\\\])*"/', '"?"',
            (string)$redacted);
        return substr((string)$redacted, 0, 500);
    }

    /** SQL with string literals and comments blanked, for analysis only. */
    private static function stripSqlLiterals(string $sql): string
    {
        $out = ''; $len = strlen($sql);
        $inSingle = $inDouble = $inBacktick = $inLine = $inBlock = false;
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i]; $next = $i + 1 < $len ? $sql[$i + 1] : '';
            if ($inLine) {
                if ($c === "\n") { $inLine = false; $out .= $c; }
                continue;
            }
            if ($inBlock) {
                if ($c === '*' && $next === '/') { $inBlock = false; $i++; }
                continue;
            }
            if ($inSingle) {
                if ($c === '\\' && $next !== '') $i++;
                elseif ($c === "'" && $next === "'") $i++;
                elseif ($c === "'") { $inSingle = false; $out .= "''"; }
                continue;
            }
            if ($inDouble) {
                if ($c === '\\' && $next !== '') $i++;
                elseif ($c === '"') { $inDouble = false; $out .= '""'; }
                continue;
            }
            if ($inBacktick) {
                $out .= $c;
                if ($c === '`') $inBacktick = false;
                continue;
            }
            if ($c === '-' && $next === '-'
                && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
                $inLine = true; $out .= ' '; continue;
            }
            if ($c === '#') { $inLine = true; $out .= ' '; continue; }
            if ($c === '/' && $next === '*') { $inBlock = true; $i++; $out .= ' '; continue; }
            if ($c === "'") { $inSingle = true; continue; }
            if ($c === '"') { $inDouble = true; continue; }
            if ($c === '`') $inBacktick = true;
            $out .= $c;
        }
        return $out;
    }

    /**
     * Refuse read queries that pull sensitive columns out under an
     * alias or inside an expression, where name-based masking cannot
     * see them (SELECT configuration_value AS v ..., SELECT
     * SUBSTRING(admin_pass,1,10) ...). Plainly selected sensitive
     * columns stay allowed because maskRow() masks them by name;
     * configuration_value additionally needs its key and password-
     * function columns selected plainly so each row can be judged.
     * Returns an error message, or null when the query may run.
     */
    private function sensitiveSelectGuard(string $stmt): ?string
    {
        $stripped = self::stripSqlLiterals($stmt);
        $sensitiveCols = ['configuration_value', 'admin_pass',
            'customers_password', 'prev_pass', 'pass_hash',
            'reset_token', 'token_hash'];
        // Plainly selected column names, across every SELECT list
        // (subqueries included).
        $plain = [];
        if (preg_match_all('/\bSELECT\b(.*?)(?=\bFROM\b|$)/is',
                $stripped, $segments)) {
            foreach ($segments[1] as $segment) {
                $segment = preg_replace('/^\s*(DISTINCT|ALL)\b/i', '', $segment);
                // Split on top-level commas only.
                $items = []; $depth = 0; $buf = '';
                foreach (str_split((string)$segment) as $ch) {
                    if ($ch === '(') $depth++;
                    if ($ch === ')') $depth = max(0, $depth - 1);
                    if ($ch === ',' && $depth === 0) {
                        $items[] = $buf; $buf = ''; continue;
                    }
                    $buf .= $ch;
                }
                if (trim($buf) !== '') $items[] = $buf;
                foreach ($items as $item) {
                    if (preg_match('/^\s*(?:`?\w+`?\s*\.\s*)?`?(\w+)`?\s*$/',
                            $item, $m)) {
                        $plain[strtolower($m[1])] =
                            ($plain[strtolower($m[1])] ?? 0) + 1;
                    }
                }
            }
        }
        foreach ($sensitiveCols as $col) {
            $total = preg_match_all('/\b' . $col . '\b/i', $stripped);
            if ($total === 0) continue;
            $plainCount = $plain[$col] ?? 0;
            if ($col === 'configuration_value') {
                $judgeable = $plainCount > 0
                    && ($plain['configuration_key'] ?? 0) > 0
                    && ($plain['use_function'] ?? 0) > 0
                    && ($plain['set_function'] ?? 0) > 0;
                if (!$judgeable || $total > $plainCount) {
                    return 'Selecting configuration_value is refused unless '
                        . 'configuration_key, use_function and set_function are '
                        . 'selected plainly with it, so sensitive values can be '
                        . 'masked. Use the configuration dataset instead.';
                }
                continue;
            }
            if ($total > $plainCount) {
                return "Selecting $col under an alias or in an expression is "
                    . 'refused; select it plainly (it will be masked) or use '
                    . 'raw_table.';
            }
        }
        return null;
    }

    /** Known sensitive values (config credentials, admin hashes), cached. */
    private ?array $sensitiveValuesCache = null;

    private function sensitiveValues(): array
    {
        if ($this->sensitiveValuesCache !== null) return $this->sensitiveValuesCache;
        global $db;
        $values = [];
        $fnCols = str_replace('c.', '', $this->configFunctionCols());
        $r = $db->Execute("SELECT configuration_key, configuration_value, $fnCols"
            . " FROM " . TABLE_CONFIGURATION);
        while (!$r->EOF) {
            $value = (string)($r->fields['configuration_value'] ?? '');
            if (strlen($value) >= 4 && self::isSensitiveConfigRow(
                    (string)$r->fields['configuration_key'],
                    (string)($r->fields['use_function'] ?? ''),
                    (string)($r->fields['set_function'] ?? ''))) {
                $values[$value] = true;
            }
            $r->MoveNext();
        }
        $admin = $this->firstTable(['admin']);
        if ($admin !== null) {
            foreach (['admin_pass', 'prev_pass'] as $col) {
                if (!$this->columnExists($admin, $col)) continue;
                $r = $db->Execute("SELECT `$col` AS v FROM `$admin`");
                while (!$r->EOF) {
                    $value = (string)($r->fields['v'] ?? '');
                    if (strlen($value) >= 4) $values[$value] = true;
                    $r->MoveNext();
                }
            }
        }
        return $this->sensitiveValuesCache = array_keys($values);
    }

    /**
     * Mask any cell that is (or contains) a known sensitive value,
     * whatever alias the query gave it. Second line of defence behind
     * sensitiveSelectGuard() and maskRow().
     */
    private function maskSensitiveValues(array $row): array
    {
        $values = $this->sensitiveValues();
        if ($values === []) return $row;
        foreach ($row as $k => $v) {
            if (!is_string($v) || $v === '' || $v === self::MASK) continue;
            foreach ($values as $secret) {
                if ($v === $secret
                    || (strlen($secret) >= 8 && str_contains($v, $secret))) {
                    $row[$k] = self::MASK;
                    break;
                }
            }
        }
        return $row;
    }

    /** POST custom_sql {sql, write:false, confirm} */
    public function customSql(array $body): array
    {
        $sql = trim((string)($body['sql'] ?? ''));
        $write = !empty($body['write']);
        $confirm = (string)($body['confirm'] ?? '');
        // Audit lines carry the SQL with string literals redacted.
        $audit = function (string $outcome) use ($sql, $write): void {
            try {
                $this->log('custom_sql', ($write ? 'write ' : 'read ') . $outcome
                    . ': ' . $this->redactSql($sql));
            } catch (Throwable $e) { /* log table may be the write target */ }
        };
        if ($sql === '') { $audit('refused empty'); return ['ok' => false, 'error' => 'sql is required']; }
        $statements = self::splitSql($sql);
        if (count($statements) !== 1) {
            $audit('refused multi-statement');
            return ['ok' => false, 'error' => 'Only a single SQL statement is allowed'];
        }
        $stmt = $statements[0];
        if (!preg_match('/^\s*([A-Za-z]+)/', $stmt, $m)) {
            $audit('refused unparseable');
            return ['ok' => false, 'error' => 'Could not parse SQL statement'];
        }
        $verb = strtoupper($m[1]);
        $stripped = self::stripSqlLiterals($stmt);
        if (in_array($verb, ['GRANT', 'REVOKE'], true)
            || preg_match('/^\s*(CREATE|ALTER|DROP)\s+USER\b/i', $stripped)
            || preg_match('/^\s*SET\s+PASSWORD\b/i', $stripped)) {
            $audit('refused privilege statement');
            return ['ok' => false, 'error' => 'Privilege/user statements are refused via the API'];
        }
        // Server file access is refused in BOTH modes (write mode used
        // to skip this check).
        if (preg_match('/\bINTO\s+(OUTFILE|DUMPFILE)\b/i', $stripped)
            || preg_match('/\bLOAD_FILE\s*\(/i', $stripped)
            || preg_match('/^\s*LOAD\s+DATA\b/i', $stripped)) {
            $audit('refused file access');
            return ['ok' => false, 'error' => 'File access (INTO OUTFILE/DUMPFILE, LOAD_FILE, LOAD DATA) is refused'];
        }
        if (!$write) {
            if (!in_array($verb, ['SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN'], true)) {
                $audit('refused non-read in read mode');
                return ['ok' => false, 'error' => "Read-only mode allows SELECT/SHOW/DESCRIBE/EXPLAIN only (got $verb). "
                    . 'Send write:true with confirm:"WRITE" for writes.'];
            }
            if (preg_match('/\bFOR\s+(UPDATE|SHARE)\b/i', $stripped)) {
                $audit('refused locking read');
                return ['ok' => false, 'error' => 'Locking reads (FOR UPDATE/SHARE) are refused in read mode'];
            }
            $guard = $this->sensitiveSelectGuard($stmt);
            if ($guard !== null) {
                $audit('refused sensitive column select');
                return ['ok' => false, 'error' => $guard];
            }
            $execSql = $stmt;
            if ($verb === 'SELECT' && !preg_match('/\blimit\b/i', $stripped)) {
                $execSql .= ' LIMIT 501';
            }
            // Direct connection: a mistyped query returns a JSON error
            // here instead of Zen Cart's fatal 503 page + log entry.
            $link = $this->rawDbConnection();
            if ($link === null) {
                $audit('refused no direct connection');
                return ['ok' => false, 'error' => 'Custom SQL needs a direct '
                    . 'database connection to report errors safely, and one '
                    . 'could not be opened.'];
            }
            [$ok, $rawRows, $columns, , $error, $errno] =
                $this->execRawStatement($link, $execSql, 501);
            mysqli_close($link);
            if (!$ok) {
                $audit('failed error ' . $errno);
                return ['ok' => false, 'error' => 'SQL error ' . $errno . ': ' . $error,
                    'errno' => $errno];
            }
            $audit('executed');
            $rows = [];
            foreach ($rawRows ?? [] as $row) {
                $rows[] = $this->maskSensitiveValues($this->maskRow($row));
            }
            $truncated = count($rows) > 500;
            if ($truncated) $rows = array_slice($rows, 0, 500);
            return ['ok' => true, 'columns' => $columns, 'rows' => $rows,
                'count' => count($rows), 'truncated' => $truncated];
        }
        // Write mode. The configuration table and password columns are
        // not writable here either: non-sensitive settings go through
        // the configuration dataset, which enforces the same rule.
        $target = null;
        if (preg_match('/^\s*(?:UPDATE|INSERT\s+INTO|REPLACE\s+INTO|DELETE\s+FROM|'
                . 'DROP\s+TABLE(?:\s+IF\s+EXISTS)?|TRUNCATE(?:\s+TABLE)?)'
                . '\s+`?([A-Za-z0-9_]+)`?/i', $stripped, $tm)) {
            $target = strtolower($tm[1]);
            if (DB_PREFIX !== '' && str_starts_with($target, strtolower(DB_PREFIX))) {
                $target = substr($target, strlen(DB_PREFIX));
            }
        }
        if ($target === 'configuration'
            || (($verb === 'DROP' || $verb === 'TRUNCATE') && $target === 'admin')) {
            $audit('refused protected table write');
            return ['ok' => false, 'error' => 'The ' . $target . ' table cannot be '
                . 'written via custom_sql; use the configuration dataset for '
                . 'settings, or tools_restore for a full restore'];
        }
        if (in_array($verb, ['UPDATE', 'INSERT', 'REPLACE', 'DELETE', 'CREATE'], true)
            && preg_match('/\b(configuration_value|admin_pass|customers_password|'
                . 'prev_pass|pass_hash|token_hash)\b/i', $stripped)) {
            // Covers multi-table UPDATEs and INSERT ... SELECT copies
            // of credential values into a readable table, not just
            // direct writes to the credential columns themselves.
            $audit('refused sensitive column write');
            return ['ok' => false, 'error' => 'Sensitive columns (configuration_value, '
                . 'password hashes, token hashes) cannot be written or copied via custom_sql'];
        }
        if (in_array($verb, ['ALTER', 'RENAME'], true)
            && preg_match('/\b(' . preg_quote(DB_PREFIX, '/')
                . ')?(configuration|admin)\b/i', $stripped)) {
            $audit('refused protected table alter');
            return ['ok' => false, 'error' => 'The configuration and admin tables '
                . 'cannot be altered or renamed via custom_sql'];
        }
        $destructive = in_array($verb, ['DROP', 'TRUNCATE'], true)
            || ($verb === 'DELETE' && !preg_match('/\bwhere\b/i', $stripped))
            || ($verb === 'UPDATE' && !preg_match('/\bwhere\b/i', $stripped));
        $required = $destructive ? 'WRITE-DESTROY' : 'WRITE';
        if ($confirm !== $required) {
            $audit("refused confirm (needs $required)");
            return ['ok' => false, 'error' => $destructive
                ? 'Destructive statement (DROP/TRUNCATE, or DELETE/UPDATE without WHERE) '
                    . 'requires confirm:"WRITE-DESTROY"'
                : 'Write mode requires confirm:"WRITE"'];
        }
        $link = $this->rawDbConnection();
        if ($link === null) {
            $audit('refused no direct connection');
            return ['ok' => false, 'error' => 'Custom SQL needs a direct '
                . 'database connection to report errors safely, and one '
                . 'could not be opened. Nothing was changed.'];
        }
        $audit('attempted');
        [$ok, , , $affected, $error, $errno] = $this->execRawStatement($link, $stmt, 0);
        $insertId = $ok ? (int)mysqli_insert_id($link) : 0;
        mysqli_close($link);
        if (!$ok) {
            $audit('failed error ' . $errno);
            return ['ok' => false, 'error' => 'SQL error ' . $errno . ': ' . $error,
                'errno' => $errno, 'verb' => $verb];
        }
        $this->schemaCache = [];
        $this->sensitiveValuesCache = null;
        self::$schemaEnsured = false;
        try { $this->clearDbCache(); } catch (Throwable $e) { /* table may be gone */ }
        $audit('executed affected ' . (int)$affected);
        return ['ok' => true, 'verb' => $verb, 'affected' => $affected,
            'insert_id' => $insertId > 0 ? $insertId : null];
    }

    // ------------------------------------------------------------------
    // Shipping labels bridge (v3.2.0) — honest detection, never faked.
    // ------------------------------------------------------------------

    /** GET shipping_labels?order_id= */
    public function shippingLabels(int $orderId): array
    {
        global $db;
        $detection = $this->shippingLabelsDetection();
        if (!$detection['available']) {
            return ['ok' => true, 'available' => false, 'labels' => [],
                'note' => 'zenX Shipping Labels is not installed on this store.'];
        }
        $labels = [];
        $table = null;
        foreach ($detection['tables'] as $candidate) {
            if (str_ends_with(strtolower($candidate), 'zenx_labels')) { $table = $candidate; break; }
        }
        $table ??= $detection['tables'][0] ?? null;
        if ($table !== null && $orderId > 0) {
            $cols = $this->tableColumns($table);
            $orderCol = isset($cols['orders_id']) ? 'orders_id'
                : (isset($cols['order_id']) ? 'order_id' : null);
            if ($orderCol !== null) {
                // Safe fields only — label_pdf/blob/secret columns never returned.
                $safe = ['id', 'label_id', 'orders_id', 'order_id', 'carrier',
                    'service', 'tracking_number', 'tracking_url', 'cost', 'status',
                    'weight', 'package_type', 'date_created', 'created_at',
                    'date_added', 'voided', 'refunded'];
                $select = [];
                foreach ($safe as $c) {
                    if (isset($cols[$c])) $select[] = "`$c`";
                }
                if ($select !== []) {
                    $r = $db->Execute("SELECT " . implode(',', $select)
                        . " FROM `$table` WHERE `$orderCol`=$orderId ORDER BY 1 DESC LIMIT 100");
                    $labels = $this->rows($r, fn(array $f): array => $this->maskRow($f));
                }
            }
        }
        return ['ok' => true, 'available' => true, 'labels' => $labels,
            'plugin' => $detection['plugin'], 'tables' => $detection['tables'],
            'note' => 'Existing labels for the order. Get Rates buys through zenX Shipping Labels (v1.0.7+). Was: '
                . 'admin Orders > Edit (zenX Shipping Labels panel) unless a bridge '
                . 'class is present.'];
    }

    /** Load zenX Shipping Labels' manager from its plugin folder.
     *  Its classes live under admin/ (encapsulated plugins load admin
     *  classes only in admin), so the catalog API includes the file
     *  itself. Highest installed version wins. */
    private function labelsManager(): ?string
    {
        if (class_exists('ZenxPrintLabelsManager', false)) {
            return method_exists('ZenxPrintLabelsManager', 'apiQuote')
                ? 'ZenxPrintLabelsManager' : null;
        }
        $root = defined('DIR_FS_CATALOG') && (string)DIR_FS_CATALOG !== ''
            ? rtrim((string)DIR_FS_CATALOG, '/\\') : rtrim((string)getcwd(), '/\\');
        $files = glob($root . '/zc_plugins/ZenxPrintLabels/*/admin/includes/classes/ZenxPrintLabelsManager.php') ?: [];
        usort($files, static function ($a, $b) {
            preg_match('#/v([0-9.]+)/#', $a, $ma); preg_match('#/v([0-9.]+)/#', $b, $mb);
            return version_compare($mb[1] ?? '0', $ma[1] ?? '0');
        });
        foreach ($files as $f) {
            if (!is_readable($f)) continue;
            require_once $f;
            if (class_exists('ZenxPrintLabelsManager', false)
                && method_exists('ZenxPrintLabelsManager', 'apiQuote')) {
                return 'ZenxPrintLabelsManager';
            }
            return null; // loaded but too old for the API bridge
        }
        return null;
    }

    private function labelsActor(): array
    {
        $name = trim((string)($this->authTokenName ?? ''));
        return ['id' => 0,
            'name' => 'Store Manager' . ($name !== '' ? ' (' . $name . ')' : '')];
    }

    /** POST shipping_label_rates {order_id, package:{...}, allow_pickup?} */
    public function shippingLabelRates(array $body): array
    {
        $detection = $this->shippingLabelsDetection();
        if (!$detection['available']) {
            return ['ok' => false, 'available' => false,
                'error' => 'Install zenX Shipping Labels on this store to rate/buy labels.'];
        }
        $mgr = $this->labelsManager();
        if ($mgr === null) {
            return ['ok' => false, 'available' => true, 'bridge' => false,
                'error' => 'zenX Shipping Labels on this store is too old for the '
                    . 'Store Manager label bridge. Update it to v1.0.7 or newer, '
                    . 'or rate/buy in admin Orders > Edit (labels panel).'];
        }
        try {
            $result = $mgr::apiQuote((int)($body['order_id'] ?? 0),
                is_array($body['package'] ?? null) ? $body['package'] : [],
                $this->labelsActor(), !empty($body['allow_pickup']));
        } catch (Throwable $e) {
            return ['ok' => false, 'available' => true, 'bridge' => true,
                'error' => 'Labels bridge error: ' . $e->getMessage()];
        }
        $this->log('shipping_label_rates', 'order ' . (int)($body['order_id'] ?? 0)
            . ' ' . (!empty($result['ok'])
                ? count($result['rates'] ?? []) . ' rates'
                : 'failed: ' . substr((string)($result['error'] ?? ''), 0, 160)));
        return $result + ['available' => true, 'bridge' => true];
    }

    /** POST shipping_label_buy {order_id, package, rate:{...}, confirm:"BUY",
     *  allow_pickup?, notify?, mark_shipped?, idem?} */
    public function shippingLabelBuy(array $body): array
    {
        if (($body['confirm'] ?? '') !== 'BUY') {
            return ['ok' => false, 'error' => 'Refused: send confirm:"BUY" to buy a label'];
        }
        $detection = $this->shippingLabelsDetection();
        if (!$detection['available']) {
            return ['ok' => false, 'available' => false,
                'error' => 'Install zenX Shipping Labels on this store to rate/buy labels.'];
        }
        $mgr = $this->labelsManager();
        if ($mgr === null) {
            return ['ok' => false, 'available' => true, 'bridge' => false,
                'error' => 'zenX Shipping Labels on this store is too old for the '
                    . 'Store Manager label bridge. Update it to v1.0.7 or newer, '
                    . 'or buy in admin Orders > Edit (labels panel).'];
        }
        $want = is_array($body['rate'] ?? null) ? $body['rate'] : [];
        if ($want === [] && !empty($body['service'])) {
            $want = ['service' => (string)$body['service']];
        }
        try {
            $result = $mgr::apiBuy((int)($body['order_id'] ?? 0),
                is_array($body['package'] ?? null) ? $body['package'] : [],
                $want, $this->labelsActor(), [
                    'allow_pickup' => !empty($body['allow_pickup']),
                    'notify' => !empty($body['notify']),
                    'mark_shipped' => !empty($body['mark_shipped']),
                    'idem' => (string)($body['idem'] ?? ''),
                ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'available' => true, 'bridge' => true,
                'error' => 'Labels bridge error: ' . $e->getMessage()];
        }
        $this->log('shipping_label_buy', 'order ' . (int)($body['order_id'] ?? 0)
            . ' ' . (!empty($result['ok'])
                ? ($result['service'] ?? '') . ' $' . number_format((float)($result['cost'] ?? 0), 2)
                    . ' tracking ' . ($result['tracking'] ?? '')
                : 'failed: ' . substr((string)($result['error'] ?? ''), 0, 160)));
        return $result + ['available' => true, 'bridge' => true];
    }

    /** GET ftp_queue — recent media uploads from the audit log. */
    public function ftpQueue(int $limit): array
    {
        $limit = max(1, min(500, $limit));
        $this->ensureSchema();
        global $db;
        $r = $db->Execute("SELECT log_id AS id, action, detail, date_added AS date"
            . " FROM " . DB_PREFIX . "zenx_store_manager_log"
            . " WHERE action LIKE '%upload%' OR action LIKE '%media%' OR action LIKE '%ftp%'"
            . " ORDER BY log_id DESC LIMIT $limit");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'action' => (string)$f['action'],
            'detail' => (string)($f['detail'] ?? ''), 'date' => (string)$f['date'],
            'status' => 'done',
        ]);
        return ['ok' => true, 'items' => $items,
            'note' => 'Server-side upload history from the audit log; the app tracks '
                . 'its own pending queue locally.'];
    }

    // ------------------------------------------------------------------
    // Admin users & permissions (v3.2.0)
    // admin_pass / prev_pass* / reset_token / mfa columns are never selected,
    // never returned, never logged. Passwords are hashed immediately.
    // ------------------------------------------------------------------

    private function adminTable(): ?string
    {
        $t = $this->tbl('TABLE_ADMIN', 'admin');
        return $this->tableExists($t) ? $t : $this->firstTable(['admin']);
    }

    private function adminProfilesTable(): ?string
    {
        $t = $this->tbl('TABLE_ADMIN_PROFILES', 'admin_profiles');
        return $this->tableExists($t) ? $t : $this->firstTable(['admin_profiles']);
    }

    private function superuserCount(string $adminTable): int
    {
        global $db;
        if (!$this->columnExists($adminTable, 'admin_profile')) return 0;
        $r = $db->Execute("SELECT COUNT(*) AS c FROM `$adminTable` WHERE admin_profile=1");
        return (int)$r->fields['c'];
    }

    /** GET admin_users */
    public function adminUsers(): array
    {
        global $db;
        $admin = $this->adminTable();
        if ($admin === null) {
            return ['ok' => false, 'available' => false,
                'error' => 'admin table not found on this store'];
        }
        $cols = $this->tableColumns($admin);
        $select = ['a.admin_id AS id'];
        foreach (['admin_name' => 'name', 'admin_email' => 'email',
                  'admin_profile' => 'profile_id',
                  'prev_login_date' => 'prev_login_date',
                  'last_login_date' => 'last_login_date',
                  'next_login_date' => 'next_login_date'] as $col => $alias) {
            $select[] = isset($cols[$col]) ? "a.`$col` AS $alias" : "'' AS $alias";
        }
        $profiles = $this->adminProfilesTable();
        $join = '';
        if ($profiles !== null && isset($cols['admin_profile'])) {
            $join = "LEFT JOIN `$profiles` p ON p.profile_id=a.admin_profile";
            $select[] = "COALESCE(p.profile_name,'') AS profile_name";
        } else {
            $select[] = "'' AS profile_name";
        }
        $r = $db->Execute("SELECT " . implode(',', $select)
            . " FROM `$admin` a $join ORDER BY a.admin_id");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'admin_id' => (int)$f['id'],
            'name' => (string)$f['name'], 'admin_name' => (string)$f['name'],
            'email' => (string)$f['email'], 'admin_email' => (string)$f['email'],
            'profile_id' => (int)$f['profile_id'],
            'admin_profile' => (int)$f['profile_id'],
            'profile_name' => (string)$f['profile_name'],
            'prev_login_date' => (string)($f['prev_login_date'] ?? ''),
            'last_login_date' => (string)($f['last_login_date'] ?? ''),
            'next_login_date' => (string)($f['next_login_date'] ?? ''),
        ]);
        return ['ok' => true, 'available' => true, 'items' => $items];
    }

    /** POST admin_user_save {id?, name, email, profile_id, password?} */
    public function adminUserSave(array $body): array
    {
        global $db;
        $admin = $this->adminTable();
        if ($admin === null) {
            return ['ok' => false, 'available' => false,
                'error' => 'admin table not found on this store'];
        }
        $id = (int)($body['id'] ?? $body['admin_id'] ?? 0);
        $name = trim((string)($body['name'] ?? $body['admin_name'] ?? ''));
        $email = trim((string)($body['email'] ?? $body['admin_email'] ?? ''));
        $profileId = (int)($body['profile_id'] ?? $body['admin_profile'] ?? 0);
        $password = isset($body['password']) ? (string)$body['password'] : null;
        if ($name === '') return ['ok' => false, 'error' => 'Admin name is required'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => "Invalid admin email '$email'"];
        }
        if ($password !== null && $password !== '' && strlen($password) < 8) {
            return ['ok' => false, 'error' => 'Admin password must be at least 8 characters'];
        }
        $profiles = $this->adminProfilesTable();
        $existing = null;
        if ($id > 0) {
            $r = $db->Execute("SELECT admin_id, admin_profile FROM `$admin`"
                . " WHERE admin_id=$id LIMIT 1");
            if ($r->EOF) return ['ok' => false, 'error' => "Admin user $id not found"];
            $existing = $r->fields;
            // Omitting profile_id on edit keeps the current profile (never
            // silently promotes anyone to superuser).
            if ($profileId <= 0) $profileId = (int)$existing['admin_profile'];
        } elseif ($profileId <= 0) {
            return ['ok' => false, 'error' => 'profile_id is required when creating an admin user'];
        }
        if ($profiles !== null && !$this->exists($profiles, 'profile_id', $profileId)) {
            return ['ok' => false, 'error' => "Admin profile $profileId not found"];
        }
        if ($id > 0) {
            // Never demote/disable the last remaining superuser.
            $disabling = isset($body['enabled']) && empty($body['enabled']);
            if ((int)$existing['admin_profile'] === 1
                && ($profileId !== 1 || $disabling)
                && $this->superuserCount($admin) <= 1) {
                return ['ok' => false,
                    'error' => 'Refused: this is the last remaining superuser (profile 1); '
                        . 'it cannot be moved to another profile or disabled'];
            }
        }
        $dup = $db->Execute("SELECT admin_id FROM `$admin` WHERE (admin_name='"
            . zen_db_input(substr($name, 0, 255)) . "' OR admin_email='"
            . zen_db_input(substr($email, 0, 255)) . "')"
            . ($id > 0 ? " AND admin_id<>$id" : '') . " LIMIT 1");
        if (!$dup->EOF) {
            return ['ok' => false, 'error' => 'Another admin user already has that name or email'];
        }
        $data = [
            'admin_name' => substr($name, 0, 255),
            'admin_email' => substr($email, 0, 255),
            'admin_profile' => $profileId,
        ];
        $passwordChanged = false;
        if ($password !== null && $password !== '') {
            $data['admin_pass'] = function_exists('zen_encrypt_password')
                ? zen_encrypt_password($password)
                : password_hash($password, PASSWORD_DEFAULT);
            $data['pwd_last_change_date'] = date('Y-m-d H:i:s');
            $passwordChanged = true;
        }
        if ($id > 0) {
            $this->updateFiltered($admin, "admin_id=$id", $data, ['admin_pass']);
        } else {
            if (!$passwordChanged) {
                return ['ok' => false, 'error' => 'A password is required when creating an admin user'];
            }
            $id = $this->insertFiltered($admin, $data, ['admin_pass']);
        }
        // Audit without any password material.
        $this->log('admin_user_save', "admin $id profile $profileId"
            . ($passwordChanged ? ' password changed' : ''));
        return ['ok' => true, 'id' => $id, 'profile_id' => $profileId,
            'password_changed' => $passwordChanged];
    }

    /** POST admin_user_delete {id, confirm:"DELETE"} */
    public function adminUserDelete(array $body): array
    {
        global $db;
        if (($body['confirm'] ?? '') !== 'DELETE') {
            return ['ok' => false, 'error' => 'Refused: send confirm:"DELETE" to delete an admin user'];
        }
        $admin = $this->adminTable();
        if ($admin === null) {
            return ['ok' => false, 'available' => false,
                'error' => 'admin table not found on this store'];
        }
        $id = (int)($body['id'] ?? $body['admin_id'] ?? 0);
        if ($id <= 0) return ['ok' => false, 'error' => 'admin user id required'];
        $r = $db->Execute("SELECT admin_id, admin_name, admin_profile FROM `$admin`"
            . " WHERE admin_id=$id LIMIT 1");
        if ($r->EOF) return ['ok' => false, 'error' => "Admin user $id not found"];
        if ((int)$r->fields['admin_profile'] === 1
            && $this->superuserCount($admin) <= 1) {
            return ['ok' => false,
                'error' => 'Refused: cannot delete the last remaining superuser (profile 1)'];
        }
        $name = (string)$r->fields['admin_name'];
        $db->Execute("DELETE FROM `$admin` WHERE admin_id=$id");
        $this->log('admin_user_delete', "admin $id ($name) deleted");
        return ['ok' => true, 'id' => $id, 'deleted' => true];
    }

    /** GET admin_profiles */
    public function adminProfiles(): array
    {
        global $db;
        $profiles = $this->adminProfilesTable();
        if ($profiles === null) {
            return ['ok' => false, 'available' => false,
                'error' => 'admin_profiles table not found on this store'];
        }
        $admin = $this->adminTable();
        $join = ''; $count = '0 AS user_count';
        if ($admin !== null && $this->columnExists($admin, 'admin_profile')) {
            $join = "LEFT JOIN `$admin` a ON a.admin_profile=p.profile_id";
            $count = 'COUNT(a.admin_id) AS user_count';
        }
        $r = $db->Execute("SELECT p.profile_id AS id, p.profile_name AS name, $count"
            . " FROM `$profiles` p $join GROUP BY p.profile_id, p.profile_name"
            . " ORDER BY p.profile_id");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'profile_id' => (int)$f['id'],
            'name' => (string)$f['name'], 'profile_name' => (string)$f['name'],
            'user_count' => (int)$f['user_count'],
        ]);
        return ['ok' => true, 'available' => true, 'items' => $items];
    }

    /** POST admin_profile_save {id?, name} */
    public function adminProfileSave(array $body): array
    {
        global $db;
        $profiles = $this->adminProfilesTable();
        if ($profiles === null) {
            return ['ok' => false, 'available' => false,
                'error' => 'admin_profiles table not found on this store'];
        }
        $id = (int)($body['id'] ?? $body['profile_id'] ?? 0);
        $name = trim((string)($body['name'] ?? $body['profile_name'] ?? ''));
        if ($name === '') return ['ok' => false, 'error' => 'Profile name is required'];
        if ($id > 0 && !$this->exists($profiles, 'profile_id', $id)) {
            return ['ok' => false, 'error' => "Admin profile $id not found"];
        }
        $dup = $db->Execute("SELECT profile_id FROM `$profiles` WHERE profile_name='"
            . zen_db_input(substr($name, 0, 255)) . "'"
            . ($id > 0 ? " AND profile_id<>$id" : '') . " LIMIT 1");
        if (!$dup->EOF) return ['ok' => false, 'error' => 'Another profile already has that name'];
        if ($id > 0) {
            // Renaming profile 1 is allowed (name only; its id/permissions stay).
            $this->updateFiltered($profiles, "profile_id=$id",
                ['profile_name' => substr($name, 0, 255)]);
        } else {
            $id = $this->insertFiltered($profiles,
                ['profile_name' => substr($name, 0, 255)]);
        }
        $this->log('admin_profile_save', "profile $id name $name");
        return ['ok' => true, 'id' => $id, 'name' => $name];
    }

    /** POST admin_profile_delete {id, confirm:"DELETE"} */
    public function adminProfileDelete(array $body): array
    {
        global $db;
        if (($body['confirm'] ?? '') !== 'DELETE') {
            return ['ok' => false, 'error' => 'Refused: send confirm:"DELETE" to delete a profile'];
        }
        $profiles = $this->adminProfilesTable();
        if ($profiles === null) {
            return ['ok' => false, 'available' => false,
                'error' => 'admin_profiles table not found on this store'];
        }
        $id = (int)($body['id'] ?? $body['profile_id'] ?? 0);
        if ($id <= 0) return ['ok' => false, 'error' => 'profile id required'];
        if ($id === 1) {
            return ['ok' => false, 'error' => 'Refused: profile 1 (superuser) cannot be deleted'];
        }
        if (!$this->exists($profiles, 'profile_id', $id)) {
            return ['ok' => false, 'error' => "Admin profile $id not found"];
        }
        $admin = $this->adminTable();
        if ($admin !== null && $this->columnExists($admin, 'admin_profile')) {
            $r = $db->Execute("SELECT COUNT(*) AS c FROM `$admin` WHERE admin_profile=$id");
            if ((int)$r->fields['c'] > 0) {
                return ['ok' => false, 'error' => "Profile $id still has "
                    . (int)$r->fields['c'] . ' user(s) assigned; reassign them first'];
            }
        }
        $map = $this->tbl('TABLE_ADMIN_PAGES_TO_PROFILES', 'admin_pages_to_profiles');
        if ($this->tableExists($map)) {
            $db->Execute("DELETE FROM `$map` WHERE profile_id=$id");
        }
        $db->Execute("DELETE FROM `$profiles` WHERE profile_id=$id");
        $this->log('admin_profile_delete', "profile $id deleted");
        return ['ok' => true, 'id' => $id, 'deleted' => true];
    }

    /** GET admin_profile_pages?profile_id= */
    public function adminProfilePages(int $profileId): array
    {
        global $db;
        if ($profileId <= 0) throw new InvalidArgumentException('profile_id required');
        $map = $this->tbl('TABLE_ADMIN_PAGES_TO_PROFILES', 'admin_pages_to_profiles');
        $pages = $this->tbl('TABLE_ADMIN_PAGES', 'admin_pages');
        $assigned = [];
        if ($this->tableExists($map)) {
            $r = $db->Execute("SELECT page_key FROM `$map` WHERE profile_id=$profileId"
                . " ORDER BY page_key");
            while (!$r->EOF) { $assigned[] = (string)$r->fields['page_key']; $r->MoveNext(); }
        }
        $available = [];
        if ($this->tableExists($pages)) {
            $cols = $this->tableColumns($pages);
            $safe = ['page_key', 'language_key', 'main_page', 'page_params',
                'menu_key', 'display_on_menu', 'sort_order'];
            $select = [];
            foreach ($safe as $c) if (isset($cols[$c])) $select[] = "`$c`";
            if ($select !== [] && isset($cols['page_key'])) {
                $order = isset($cols['menu_key'], $cols['sort_order'])
                    ? 'ORDER BY menu_key, sort_order, page_key' : 'ORDER BY page_key';
                $r = $db->Execute("SELECT " . implode(',', $select)
                    . " FROM `$pages` $order LIMIT 2000");
                $available = $this->rows($r, fn(array $f): array => $this->maskRow($f));
            }
        }
        return ['ok' => true, 'profile_id' => $profileId,
            'pages' => $assigned, 'assigned' => $assigned,
            'available' => $available,
            'superuser' => $profileId === 1,
            'note' => $profileId === 1
                ? 'Profile 1 is the superuser profile: it always has access to every page '
                    . 'and its page set cannot be modified.'
                : ($available === [] ? 'admin_pages table not present; available page list is empty.' : '')];
    }

    /** POST admin_profile_pages_save {profile_id, pages:[page_key...]} */
    public function adminProfilePagesSave(array $body): array
    {
        global $db;
        $profileId = (int)($body['profile_id'] ?? $body['id'] ?? 0);
        if ($profileId <= 0) return ['ok' => false, 'error' => 'profile_id required'];
        if ($profileId === 1) {
            return ['ok' => false,
                'error' => 'Refused: profile 1 (superuser) always has all pages and cannot be modified'];
        }
        $profiles = $this->adminProfilesTable();
        if ($profiles === null || !$this->exists($profiles, 'profile_id', $profileId)) {
            return ['ok' => false, 'error' => "Admin profile $profileId not found"];
        }
        $map = $this->tbl('TABLE_ADMIN_PAGES_TO_PROFILES', 'admin_pages_to_profiles');
        if (!$this->tableExists($map)) {
            return ['ok' => false, 'available' => false,
                'error' => 'admin_pages_to_profiles table not found on this store'];
        }
        $pages = is_array($body['pages'] ?? null) ? $body['pages'] : null;
        if ($pages === null) return ['ok' => false, 'error' => 'Expected JSON {profile_id, pages:[...]}'];
        if (count($pages) > 2000) return ['ok' => false, 'error' => 'Too many pages (max 2000)'];
        $clean = [];
        foreach ($pages as $page) {
            $page = trim((string)$page);
            if ($page === '') continue;
            if (!preg_match('/^[A-Za-z0-9_.\-]+$/', $page)) {
                return ['ok' => false, 'error' => "Invalid page_key '$page'"];
            }
            $clean[$page] = true;
        }
        $clean = array_keys($clean);
        $pagesTable = $this->tbl('TABLE_ADMIN_PAGES', 'admin_pages');
        if ($this->tableExists($pagesTable) && $clean !== []) {
            $known = [];
            $r = $db->Execute("SELECT page_key FROM `$pagesTable`");
            while (!$r->EOF) { $known[(string)$r->fields['page_key']] = true; $r->MoveNext(); }
            $unknown = array_values(array_filter($clean,
                static fn(string $p): bool => !isset($known[$p])));
            if ($unknown !== []) {
                return ['ok' => false, 'error' => 'Unknown page_key(s): '
                    . implode(', ', array_slice($unknown, 0, 20))];
            }
        }
        $db->Execute("DELETE FROM `$map` WHERE profile_id=$profileId");
        foreach ($clean as $page) {
            $this->insertFiltered($map, ['profile_id' => $profileId, 'page_key' => $page]);
        }
        $this->log('admin_profile_pages_save', "profile $profileId pages " . count($clean));
        return ['ok' => true, 'profile_id' => $profileId, 'pages' => $clean,
            'count' => count($clean)];
    }

}
