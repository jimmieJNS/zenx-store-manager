<?php
/**
 * zenX Store Manager companion API (v3.5.4).
 * Token-authenticated JSON endpoint for the Windows desktop app.
 * Tokens themselves are never stored: only SHA-256 hashes live in
 * zenx_store_manager_tokens (one named token per device/person, each
 * independently revocable). The pre-v3.3.0 single hash in configuration
 * (ZENX_STORE_MANAGER_TOKEN_HASH) is migrated into that table as the
 * first named token and kept as an auth fallback so existing desktop/
 * phone connections keep working untouched. Failed-token attempts are
 * rate-limited per IP and per presented-token fingerprint with lockout/
 * backoff; tokens can carry an expiry (default never, so upgrades do
 * not lock devices out) and be rotated; approving a Melio payment
 * additionally requires a server-verified authenticator (TOTP)
 * step-up code — no skip, refused until enrolled in admin. Every write
 * (and auth/step-up event) is audit-logged. Sensitive configuration
 * values (passwords, keys, tokens, this plugin's own settings) are
 * masked on read and can never be written through the API.
 */
class ZenxStoreManager
{
    public const PREFIX = 'ZENX_STORE_MANAGER_';
    public const VERSION = '3.5.7';
    private const MASK = '••••••';
    private const MAX_ITEMS = 500;
    private const MAX_UPLOAD_BYTES = 8388608; // 8 MB decoded

    /** @var array<string,bool> cached SHOW COLUMNS / SHOW TABLES results */
    private array $schemaCache = [];

    /** Name of the token that authenticated this request (audit log). */
    private string $authTokenName = '';
    private int $authTokenId = 0;
    private ?string $authTokenExpiresAt = null;
    /** @var array{code:string,error:string,http:int,retry_after:int}|null */
    private ?array $authError = null;
    private bool $securityConfigEnsured = false;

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
            'remote_check', 'check_composer', 'check_transition', 'check_print',
            'product_fields', 'product_fields_update',
            'email_templates', 'email_template_save', 'email_template_test',
            'order_detail', 'order_create', 'shipping_quote', 'order_update', 'order_delete',
            'order_email', 'catalog_meta',
            'tools_backup', 'tools_backups', 'tools_backup_download',
            'tools_restore', 'tools_autobackup', 'tools_autobackup_run',
            'diagnostics', 'compatibility', 'logs',
            'image_diagnostics', 'image_diagnostics_delete',
            'raw_tables', 'raw_table', 'raw_update', 'custom_sql',
            'shipping_labels', 'shipping_label_rates', 'shipping_label_buy',
            'ftp_queue',
            'admin_users', 'admin_user_save', 'admin_user_delete',
            'admin_profiles', 'admin_profile_save', 'admin_profile_delete',
            'admin_profile_pages', 'admin_profile_pages_save',
            'product_search', 'product_attributes', 'xsell', 'additional_images',
            'additional_image_upload', 'additional_image_delete',
            'product_clone', 'attributes_copy', 'attributes_clear', 'table_columns',
            'inventory_lookup', 'inventory_qty',
            'push_config', 'push_subscribe', 'push_unsubscribe', 'push_test',
            'product_text', 'category_detail', 'category_save',
            'qty_discounts', 'qty_discount_save', 'group_pricing',
            'customer_detail', 'customer_save', 'customer_email',
            'order_status_save', 'order_status_delete', 'reports_range',
            'attribute_detail', 'attribute_save', 'attribute_stock',
            'raw_insert', 'raw_delete', 'raw_ddl'];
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
        if ($this->config($key, null) === null) {
            $db->Execute("INSERT INTO " . TABLE_CONFIGURATION
                . " (configuration_title, configuration_key, configuration_value,"
                . " configuration_description, configuration_group_id, sort_order, date_added)"
                . " VALUES ('zenX Store Manager', '" . self::PREFIX . $key . "', '"
                . zen_db_input($value) . "', 'Managed in Tools > zenX Store Manager.', "
                . $this->configGroupId() . ", 90, NOW())");
            return;
        }
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='"
            . zen_db_input($value) . "' WHERE configuration_key='" . self::PREFIX . $key . "'");
    }

    /** Security settings with safe defaults (existing installs keep
     *  working: token expiry defaults OFF so an upgrade never locks a
     *  device out; rate limiting defaults ON). */
    public function securitySettings(): array
    {
        $clamp = static fn($v, int $lo, int $hi, int $dflt): int =>
            is_numeric($v) ? max($lo, min($hi, (int)$v)) : $dflt;
        return [
            'token_ttl_days' => $clamp($this->config('TOKEN_TTL_DAYS', '0'), 0, 3650, 0),
            'auth_max_failures' => $clamp($this->config('AUTH_MAX_FAILURES', '10'), 3, 100, 10),
            'auth_window_minutes' => $clamp($this->config('AUTH_WINDOW_MINUTES', '15'), 1, 1440, 15),
            'auth_lockout_minutes' => $clamp($this->config('AUTH_LOCKOUT_MINUTES', '15'), 1, 1440, 15),
            'trust_proxy_ip' => (string)$this->config('TRUST_PROXY_IP', '0') === '1',
        ];
    }

    public function saveSecuritySettings(array $in): array
    {
        $this->ensureSchema();
        $cur = $this->securitySettings();
        $num = static function ($key, int $lo, int $hi) use ($in, $cur): int {
            return isset($in[$key]) && is_numeric($in[$key])
                ? max($lo, min($hi, (int)$in[$key])) : $cur[$key];
        };
        $this->saveConfig('TOKEN_TTL_DAYS', (string)$num('token_ttl_days', 0, 3650));
        $this->saveConfig('AUTH_MAX_FAILURES', (string)$num('auth_max_failures', 3, 100));
        $this->saveConfig('AUTH_WINDOW_MINUTES', (string)$num('auth_window_minutes', 1, 1440));
        $this->saveConfig('AUTH_LOCKOUT_MINUTES', (string)$num('auth_lockout_minutes', 1, 1440));
        if (array_key_exists('trust_proxy_ip', $in)) {
            $this->saveConfig('TRUST_PROXY_IP', !empty($in['trust_proxy_ip']) ? '1' : '0');
        }
        return $this->securitySettings();
    }

    /** Per-type image-upload auto-resize defaults (v3.5.3) for a
     *  FRESH install: products 1200x1200 (desktop parity), categories
     *  800x800 (category tiles), manufacturers 600x600 (logos),
     *  attributes 600x600 (swatches), all JPEG quality 90. Upgrading
     *  from the v3.5.2 single setting instead seeds every type from
     *  that existing value, so nothing changes until the admin edits
     *  a type. 0 width/height = that dimension unbounded (both 0 =
     *  resize off for that type). WebP uploads are kept as WebP by
     *  default (v3.5.4); converting them to JPG is the separate
     *  WEBP_CONVERT_TO_JPG setting, off unless an admin turns it on. */
    public static function imageTypeDefaults(): array
    {
        return [
            'products' => ['max_width' => 1200, 'max_height' => 1200, 'quality' => 90],
            'categories' => ['max_width' => 800, 'max_height' => 800, 'quality' => 90],
            'manufacturers' => ['max_width' => 600, 'max_height' => 600, 'quality' => 90],
            'attributes' => ['max_width' => 600, 'max_height' => 600, 'quality' => 90],
        ];
    }

    /** Configuration-key infix per image type. */
    private static function imageTypeKey(string $type): string
    {
        return [
            'products' => 'IMAGE_PRODUCTS_',
            'categories' => 'IMAGE_CATEGORIES_',
            'manufacturers' => 'IMAGE_MANUFACTURERS_',
            'attributes' => 'IMAGE_ATTRIBUTES_',
        ][$type] ?? 'IMAGE_PRODUCTS_';
    }

    /**
     * Per-type image settings. A missing per-type key falls back to
     * the pre-v3.5.3 single setting (IMAGE_MAX_WIDTH etc.) when that
     * exists — the migration seed — and only then to the fresh-install
     * default, so the observer/API behave correctly even before the
     * Plugin Manager upgrade has run. Banner/type/artist/other admin
     * fields use the legacy keys, which saveImageSettings() keeps in
     * step with the products values. Top-level max_width/max_height/
     * quality mirror products for older callers. webp_convert_to_jpg
     * (ZENX_STORE_MANAGER_WEBP_CONVERT_TO_JPG) defaults to false =
     * keep WebP uploads as .webp; true restores the pre-v3.5.4
     * forced WebP-to-JPG conversion. A missing key reads as keep,
     * so the new default applies even before the Plugin Manager
     * upgrade seeds it.
     * @return array{max_width:int,max_height:int,quality:int,
     *               webp_convert_to_jpg:bool,
     *               types:array<string,array{max_width:int,max_height:int,quality:int}>}
     */
    public function imageSettings(): array
    {
        $clamp = static fn($v, int $lo, int $hi, int $dflt): int =>
            is_numeric($v) ? max($lo, min($hi, (int)$v)) : $dflt;
        $legacyW = $this->config('IMAGE_MAX_WIDTH', null);
        $legacyH = $this->config('IMAGE_MAX_HEIGHT', null);
        $legacyQ = $this->config('IMAGE_QUALITY', null);
        $types = [];
        foreach (self::imageTypeDefaults() as $type => $dflt) {
            $k = self::imageTypeKey($type);
            $types[$type] = [
                'max_width' => $clamp($this->config($k . 'MAX_WIDTH', $legacyW),
                    0, 10000, $dflt['max_width']),
                'max_height' => $clamp($this->config($k . 'MAX_HEIGHT', $legacyH),
                    0, 10000, $dflt['max_height']),
                'quality' => $clamp($this->config($k . 'QUALITY', $legacyQ),
                    1, 100, $dflt['quality']),
            ];
        }
        return $types['products'] + [
            'webp_convert_to_jpg' => $this->webpConvertToJpg(),
            'avif_convert_to_jpg' => $this->webpConvertToJpg(),
            'types' => $types,
        ];
    }

    /** True only when an admin turned WebP-to-JPG conversion on
     *  (ZENX_STORE_MANAGER_WEBP_CONVERT_TO_JPG = '1'). Missing/'0'
     *  = keep WebP uploads as .webp (the v3.5.4 default). */
    public function webpConvertToJpg(): bool
    {
        return (string)$this->config('WEBP_CONVERT_TO_JPG', '0') === '1';
    }

    /** Effective convert decision for one API upload: an explicit
     *  convert_webp_to_jpg in the request body wins over the store
     *  setting (the desktop app sends true/false from its own
     *  preference — false keeps WebP even on a convert-on store,
     *  true converts even on a keep store). No field (mobile, older
     *  clients) or an unrecognised value falls back to the store
     *  setting, whose default is keep. The admin observer has no
     *  request body and always uses the store setting. */
    private function webpConvertForRequest(array $body): bool
    {
        if (!array_key_exists('convert_webp_to_jpg', $body)
            && !array_key_exists('convert_avif_to_jpg', $body)) {
            return $this->webpConvertToJpg();
        }
        $flag = $body['convert_webp_to_jpg']
            ?? $body['convert_avif_to_jpg'];
        if ($flag === true || $flag === 1) return true;
        if ($flag === false || $flag === 0) return false;
        if (is_string($flag)) {
            $v = strtolower(trim($flag));
            if (in_array($v, ['1', 'true', 'on', 'yes'], true)) return true;
            if (in_array($v, ['0', 'false', 'off', 'no', ''], true)) return false;
        }
        return $this->webpConvertToJpg();
    }

    /** One type's settings ('products' for anything unknown/other). */
    public function imageSettingsFor(string $type): array
    {
        $all = $this->imageSettings()['types'];
        return $all[$type] ?? $all['products'];
    }

    /**
     * Save per-type settings. Accepts nested
     * ['types' => ['products' => ['max_width'=>..], ...]], flat
     * prefixed keys (products_max_width, ...), or the old flat
     * max_width/max_height/quality (products only), plus an
     * optional webp_convert_to_jpg flag (bool/'1'/'0'). Missing/
     * invalid values keep their current setting. The legacy
     * single-setting
     * keys are written from the products values (banner/type/artist
     * fallback + older readers).
     */
    public function saveImageSettings(array $in): array
    {
        $cur = $this->imageSettings()['types'];
        foreach ($cur as $type => $settings) {
            $src = [];
            if (isset($in['types'][$type]) && is_array($in['types'][$type])) {
                $src = $in['types'][$type];
            }
            foreach (['max_width', 'max_height', 'quality'] as $field) {
                if (!isset($src[$field]) && isset($in[$type . '_' . $field])) {
                    $src[$field] = $in[$type . '_' . $field];
                }
                if ($type === 'products' && !isset($src[$field])
                    && isset($in[$field])) {
                    $src[$field] = $in[$field];
                }
            }
            if ($src === []) continue;
            $num = static function ($key, int $lo, int $hi) use ($src, $settings): int {
                return isset($src[$key]) && is_numeric($src[$key])
                    ? max($lo, min($hi, (int)$src[$key])) : $settings[$key];
            };
            $k = self::imageTypeKey($type);
            $this->saveConfig($k . 'MAX_WIDTH', (string)$num('max_width', 0, 10000));
            $this->saveConfig($k . 'MAX_HEIGHT', (string)$num('max_height', 0, 10000));
            $this->saveConfig($k . 'QUALITY', (string)$num('quality', 1, 100));
        }
        if (array_key_exists('webp_convert_to_jpg', $in)
            || array_key_exists('avif_convert_to_jpg', $in)) {
            $flag = $in['webp_convert_to_jpg']
                ?? $in['avif_convert_to_jpg'];
            $on = $flag === true || $flag === 1
                || (is_string($flag) && in_array(strtolower(trim($flag)),
                    ['1', 'true', 'on', 'yes'], true));
            $this->saveConfig('WEBP_CONVERT_TO_JPG', $on ? '1' : '0');
        }
        $products = $this->imageSettings()['types']['products'];
        $this->saveConfig('IMAGE_MAX_WIDTH', (string)$products['max_width']);
        $this->saveConfig('IMAGE_MAX_HEIGHT', (string)$products['max_height']);
        $this->saveConfig('IMAGE_QUALITY', (string)$products['quality']);
        return $this->imageSettings();
    }

    private function ensureSecurityConfig(): void
    {
        if ($this->securityConfigEnsured) return;
        $this->securityConfigEnsured = true;
        foreach (['TOKEN_TTL_DAYS' => '0', 'AUTH_MAX_FAILURES' => '10',
                  'AUTH_WINDOW_MINUTES' => '15', 'AUTH_LOCKOUT_MINUTES' => '15',
                  'TRUST_PROXY_IP' => '0', 'STEPUP_TOTP_SECRET' => '',
                  'STEPUP_TOTP_PENDING' => '', 'STEPUP_TOTP_PENDING_AT' => '',
                  'STEPUP_ENROLLED_AT' => ''] as $key => $default) {
            if ($this->config($key, null) === null) $this->saveConfig($key, $default);
        }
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
            expires_at DATETIME NULL,
            PRIMARY KEY (token_id),
            UNIQUE KEY uq_token_hash (token_hash)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // Upgrade path: tokens table predating expiry.
        if (!$this->columnExists(DB_PREFIX . 'zenx_store_manager_tokens', 'expires_at')) {
            $db->Execute("ALTER TABLE " . DB_PREFIX . "zenx_store_manager_tokens"
                . " ADD COLUMN expires_at DATETIME NULL");
            unset($this->schemaCache['c:' . DB_PREFIX . 'zenx_store_manager_tokens.expires_at']);
        }
        // Failed-auth / step-up attempts. token_fingerprint is a hash of
        // the presented token hash (never the token). success: 0 failed,
        // 2 blocked-by-lockout (does not extend the lockout).
        $db->Execute("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "zenx_store_manager_auth_attempts (
            attempt_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            purpose VARCHAR(16) NOT NULL DEFAULT 'auth',
            ip VARCHAR(64) NOT NULL DEFAULT '',
            token_fingerprint CHAR(64) NOT NULL DEFAULT '',
            success TINYINT NOT NULL DEFAULT 0,
            date_added DATETIME NOT NULL,
            PRIMARY KEY (attempt_id),
            KEY idx_purpose_ip_date (purpose, ip, date_added),
            KEY idx_purpose_fp_date (purpose, token_fingerprint, date_added),
            KEY idx_date (date_added)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // Consumed TOTP counters: a step-up code can never be replayed,
        // not even for a second payment inside its validity window.
        $db->Execute("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "zenx_store_manager_stepup_used (
            counter BIGINT NOT NULL,
            purpose VARCHAR(32) NOT NULL DEFAULT '',
            date_added DATETIME NOT NULL,
            PRIMARY KEY (counter)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $this->ensureSecurityConfig();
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
        // v3.4.17: subscriptions link to their token by id, not only by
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

    /** Expiry state for a token row (pure; unit-tested). Warns from
     *  14 days out so a device is never surprised by a dead token. */
    public static function tokenExpiryState(?string $expiresAt, int $now): array
    {
        if ($expiresAt === null || trim($expiresAt) === '') {
            return ['expires_at' => '', 'expired' => false,
                'expiring_soon' => false, 'days_left' => null];
        }
        $ts = strtotime($expiresAt);
        if ($ts === false) {
            return ['expires_at' => $expiresAt, 'expired' => false,
                'expiring_soon' => false, 'days_left' => null];
        }
        $days = (int)floor(($ts - $now) / 86400);
        return ['expires_at' => $expiresAt, 'expired' => $ts <= $now,
            'expiring_soon' => $ts > $now && $ts - $now <= 14 * 86400,
            'days_left' => $days];
    }

    /** All named tokens (hashes never returned). */
    public function listTokens(): array
    {
        global $db;
        $this->ensureSchema();
        $r = $db->Execute("SELECT token_id, name, created_by, date_added, last_used, expires_at"
            . " FROM " . DB_PREFIX . "zenx_store_manager_tokens ORDER BY token_id");
        $now = time();
        return $this->rows($r, static function (array $f) use ($now): array {
            $exp = self::tokenExpiryState(
                isset($f['expires_at']) && $f['expires_at'] !== null
                    ? (string)$f['expires_at'] : null, $now);
            return [
                'id' => (int)$f['token_id'], 'name' => (string)$f['name'],
                'created_by' => (int)$f['created_by'],
                'date_added' => (string)$f['date_added'],
                'last_used' => $f['last_used'] === null ? '' : (string)$f['last_used'],
                'expires_at' => $exp['expires_at'], 'expired' => $exp['expired'],
                'expiring_soon' => $exp['expiring_soon'], 'days_left' => $exp['days_left'],
            ];
        });
    }

    private function expiryForTtl(?int $ttlDays): ?string
    {
        $ttl = $ttlDays ?? $this->securitySettings()['token_ttl_days'];
        return $ttl > 0 ? date('Y-m-d H:i:s', time() + $ttl * 86400) : null;
    }

    /**
     * Create a new named token. Returns the plain token (shown once by
     * the caller, never stored). Existing tokens are untouched. Expiry
     * follows the TOKEN_TTL_DAYS setting (0 = never expires) unless a
     * TTL is passed explicitly.
     */
    public function createToken(string $name, int $adminId = 0, ?int $ttlDays = null): string
    {
        global $db;
        $this->ensureSchema();
        $name = trim($name) !== '' ? mb_substr(trim($name), 0, 80) : 'Unnamed token';
        $plain = bin2hex(random_bytes(24));
        $expires = $this->expiryForTtl($ttlDays);
        $db->Execute("INSERT INTO " . DB_PREFIX . "zenx_store_manager_tokens"
            . " (name, token_hash, created_by, date_added, expires_at) VALUES ('"
            . zen_db_input($name) . "', '" . hash('sha256', $plain) . "', "
            . $adminId . ", NOW(), "
            . ($expires === null ? "NULL" : "'" . zen_db_input($expires) . "'") . ")");
        $this->saveConfig('ENABLED', '1');
        return $plain;
    }

    /**
     * Rotate one token in place: same name/id, new secret, old secret
     * invalid the moment this returns (there is no grace window — the
     * device must be updated with the new value, shown once). Expiry is
     * reset from the TTL setting. If the old secret was the migrated
     * legacy token, the configuration fallback is cleared so the old
     * value cannot resurrect. Returns ['token','name','expires_at'].
     */
    public function rotateToken(int $tokenId, int $adminId = 0, ?int $ttlDays = null): ?array
    {
        global $db;
        $this->ensureSchema();
        $r = $db->Execute("SELECT name, token_hash FROM " . DB_PREFIX
            . "zenx_store_manager_tokens WHERE token_id=" . $tokenId . " LIMIT 1");
        if ($r->EOF) return null;
        $name = (string)$r->fields['name'];
        $oldHash = (string)$r->fields['token_hash'];
        $plain = bin2hex(random_bytes(24));
        $expires = $this->expiryForTtl($ttlDays);
        $db->Execute("UPDATE " . DB_PREFIX . "zenx_store_manager_tokens SET token_hash='"
            . hash('sha256', $plain) . "', date_added=NOW(), last_used=NULL, expires_at="
            . ($expires === null ? "NULL" : "'" . zen_db_input($expires) . "'")
            . " WHERE token_id=" . $tokenId);
        if (hash_equals((string)$this->config('TOKEN_HASH', ''), $oldHash)) {
            $this->saveConfig('TOKEN_HASH', '');
        }
        return ['token' => $plain, 'name' => $name,
            'expires_at' => $expires ?? ''];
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

    // ------------------------------------------------------------------
    // Failed-token rate limiting (per IP + per token fingerprint)
    // ------------------------------------------------------------------

    /** Client IP. Proxy headers are honoured ONLY when the admin has
     *  turned TRUST_PROXY_IP on (store behind Cloudflare/a proxy that
     *  strips/sets them); otherwise they are attacker-controlled and
     *  would let anyone spoof a fresh IP per guess. */
    public function clientIp(): string
    {
        if ($this->securitySettings()['trust_proxy_ip']) {
            foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR'] as $h) {
                $v = trim((string)($_SERVER[$h] ?? ''));
                if ($v !== '') {
                    $first = trim(explode(',', $v)[0]);
                    if (filter_var($first, FILTER_VALIDATE_IP)) return $first;
                }
            }
        }
        return (string)($_SERVER['REMOTE_ADDR'] ?? '');
    }

    /** Lockout length once failures reach the cap: base lockout,
     *  doubling for each further cap-sized batch, capped at 24h. */
    public static function rateLimitBackoffSeconds(int $failures, int $maxFailures,
                                                   int $lockoutMinutes): int
    {
        if ($failures < $maxFailures) return 0;
        $exp = min(4, intdiv($failures - $maxFailures, max(1, $maxFailures)));
        return (int)min(86400, $lockoutMinutes * 60 * (2 ** $exp));
    }

    /** Failures for a purpose matching this IP (and fingerprint, when
     *  given) inside the lookback. Returns [count, lastFailureTs]. */
    private function failureStats(string $purpose, string $ip, string $fingerprint,
                                  int $lookbackMinutes): array
    {
        global $db;
        $cutoff = date('Y-m-d H:i:s', time() - $lookbackMinutes * 60);
        $where = "purpose='" . zen_db_input($purpose) . "' AND success=0"
            . " AND date_added>'" . $cutoff . "' AND (ip='" . zen_db_input($ip) . "'";
        if ($fingerprint !== '') {
            $where .= " OR token_fingerprint='" . zen_db_input($fingerprint) . "'";
        }
        $where .= ")";
        $r = $db->Execute("SELECT COUNT(*) AS c, MAX(date_added) AS last_at FROM "
            . DB_PREFIX . "zenx_store_manager_auth_attempts WHERE " . $where);
        if ($r->EOF) return [0, 0];
        $last = !empty($r->fields['last_at']) ? (int)strtotime((string)$r->fields['last_at']) : 0;
        return [(int)$r->fields['c'], $last];
    }

    private function recordAttempt(string $purpose, string $ip, string $fingerprint,
                                   int $success): void
    {
        global $db;
        $db->Execute("INSERT INTO " . DB_PREFIX . "zenx_store_manager_auth_attempts"
            . " (purpose, ip, token_fingerprint, success, date_added) VALUES ('"
            . zen_db_input($purpose) . "', '" . zen_db_input($ip) . "', '"
            . zen_db_input($fingerprint) . "', " . $success . ", '"
            . date('Y-m-d H:i:s') . "')");
        // Opportunistic cleanup (indexed by date); keeps the table small.
        $db->Execute("DELETE FROM " . DB_PREFIX . "zenx_store_manager_auth_attempts"
            . " WHERE date_added<'" . date('Y-m-d H:i:s', time() - 30 * 86400) . "'");
    }

    /** Seconds left in lockout for this IP/fingerprint, 0 when clear. */
    private function lockoutRemaining(string $purpose, string $ip, string $fingerprint,
                                      int $maxFailures, int $windowMinutes,
                                      int $lockoutMinutes): int
    {
        // Look back at least the lockout length, or failures would age
        // out of a shorter window and end the lockout early.
        [$count, $last] = $this->failureStats($purpose, $ip, $fingerprint,
            max($windowMinutes, $lockoutMinutes));
        if ($count < $maxFailures || $last === 0) return 0;
        $until = $last + self::rateLimitBackoffSeconds($count, $maxFailures, $lockoutMinutes);
        return max(0, $until - time());
    }

    /** Recent failed/blocked attempts for the admin Security tab. */
    public function recentAuthAttempts(int $limit = 25): array
    {
        global $db;
        $this->ensureSchema();
        $limit = max(1, min(200, $limit));
        $r = $db->Execute("SELECT purpose, ip, token_fingerprint, success, date_added FROM "
            . DB_PREFIX . "zenx_store_manager_auth_attempts"
            . " ORDER BY attempt_id DESC LIMIT " . $limit);
        return $this->rows($r, static fn(array $f): array => [
            'purpose' => (string)$f['purpose'], 'ip' => (string)$f['ip'],
            'fingerprint' => substr((string)$f['token_fingerprint'], 0, 8),
            'success' => (int)$f['success'], 'date_added' => (string)$f['date_added'],
        ]);
    }

    /** Admin recovery: clear all failure records (ends every lockout).
     *  Returns how many were cleared. Caller audit-logs it. */
    public function clearAuthLockouts(): int
    {
        global $db;
        $this->ensureSchema();
        $r = $db->Execute("SELECT COUNT(*) AS c FROM " . DB_PREFIX
            . "zenx_store_manager_auth_attempts WHERE success=0");
        $n = $r->EOF ? 0 : (int)$r->fields['c'];
        $db->Execute("DELETE FROM " . DB_PREFIX
            . "zenx_store_manager_auth_attempts WHERE success=0");
        return $n;
    }

    /** Why the last authorized() call failed (for the API header). */
    public function authErrorInfo(): ?array
    {
        return $this->authError;
    }

    /** Security facts the apps show (expiry warning, step-up state).
     *  Never includes any secret. */
    public function securityStatus(): array
    {
        $exp = self::tokenExpiryState($this->authTokenExpiresAt, time());
        return [
            'token_name' => $this->authTokenName,
            'token_expires_at' => $exp['expires_at'],
            'token_days_left' => $exp['days_left'],
            'token_expiring_soon' => $exp['expiring_soon'],
            'token_ttl_days' => $this->securitySettings()['token_ttl_days'],
            'stepup_enrolled' => $this->stepUpEnrolled(),
        ];
    }

    public function authorized(): bool
    {
        global $db;
        $this->authError = null;
        if ((string)$this->config('ENABLED', '0') !== '1') {
            $this->authError = ['code' => 'api_disabled', 'http' => 401, 'retry_after' => 0,
                'error' => 'Not authorized. Enable zenX Store Manager in admin and check the access token.'];
            return false;
        }
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        $presented = preg_match('/^Bearer\s+(.+)$/i', trim((string)$auth), $m)
            ? hash('sha256', trim($m[1])) : '';
        // Fingerprint of the presented token: lets us rate-limit guesses
        // against one token across IPs without storing anything usable.
        $fingerprint = $presented !== '' ? hash('sha256', $presented) : '';
        $ip = $this->clientIp();
        $settings = $this->securitySettings();
        // Create/migrate on first use after an upgrade that never ran
        // the installer or admin page.
        if (!$this->tableExists(DB_PREFIX . 'zenx_store_manager_tokens')
            || !$this->tableExists(DB_PREFIX . 'zenx_store_manager_auth_attempts')
            || !$this->columnExists(DB_PREFIX . 'zenx_store_manager_tokens', 'expires_at')) {
            $this->ensureSchema();
        }
        $retry = $this->lockoutRemaining('auth', $ip, $fingerprint,
            $settings['auth_max_failures'], $settings['auth_window_minutes'],
            $settings['auth_lockout_minutes']);
        if ($retry > 0) {
            // Blocked attempts are recorded/audited at most once a
            // minute per IP so an attacker cannot flood the log, and
            // they never extend the lockout (success=2 is not counted).
            $r = $db->Execute("SELECT MAX(date_added) AS last_at FROM " . DB_PREFIX
                . "zenx_store_manager_auth_attempts WHERE purpose='auth' AND success=2"
                . " AND ip='" . zen_db_input($ip) . "'");
            $lastBlocked = (!$r->EOF && !empty($r->fields['last_at']))
                ? (int)strtotime((string)$r->fields['last_at']) : 0;
            if ($lastBlocked < time() - 60) {
                $this->recordAttempt('auth', $ip, $fingerprint, 2);
                $this->log('auth_rate_limited', 'Blocked token attempt from ' . $ip
                    . ' (lockout, retry in ' . $retry . 's)');
            }
            $this->authError = ['code' => 'rate_limited', 'http' => 429,
                'retry_after' => $retry,
                'error' => 'Too many failed token attempts. Try again in '
                    . max(1, (int)ceil($retry / 60)) . ' minute(s).'];
            return false;
        }
        if ($presented !== '') {
            $r = $db->Execute("SELECT token_id, name, token_hash, last_used, expires_at FROM "
                . DB_PREFIX . "zenx_store_manager_tokens");
            while (!$r->EOF) {
                if (hash_equals((string)$r->fields['token_hash'], $presented)) {
                    $this->authTokenName = (string)$r->fields['name'];
                    $this->authTokenId = (int)$r->fields['token_id'];
                    $this->authTokenExpiresAt = isset($r->fields['expires_at'])
                        && $r->fields['expires_at'] !== null
                        ? (string)$r->fields['expires_at'] : null;
                    $exp = self::tokenExpiryState($this->authTokenExpiresAt, time());
                    if ($exp['expired']) {
                        // Valid-but-expired: counts toward rate limiting
                        // and is audited; the legacy fallback below must
                        // not resurrect it, so return here.
                        $this->recordAttempt('auth', $ip, $fingerprint, 0);
                        $this->log('token_expired', 'Expired token presented from ' . $ip
                            . ' (expired ' . $exp['expires_at'] . ')');
                        $this->authError = ['code' => 'token_expired', 'http' => 401,
                            'retry_after' => 0,
                            'error' => 'This access token expired on ' . $exp['expires_at']
                                . '. Rotate it in Zen Cart admin (Tools > zenX Store Manager'
                                . ' > Access Tokens) and paste the new token into the app.'];
                        return false;
                    }
                    // Success clears this IP+fingerprint's failure slate.
                    $db->Execute("DELETE FROM " . DB_PREFIX
                        . "zenx_store_manager_auth_attempts WHERE purpose='auth'"
                        . " AND success=0 AND ip='" . zen_db_input($ip)
                        . "' AND token_fingerprint='" . zen_db_input($fingerprint) . "'");
                    // Stamp last use at most every 5 minutes (apps poll).
                    if (empty($r->fields['last_used'])
                        || strtotime((string)$r->fields['last_used']) < time() - 300) {
                        $db->Execute("UPDATE " . DB_PREFIX
                            . "zenx_store_manager_tokens SET last_used=NOW() WHERE token_id="
                            . $this->authTokenId);
                    }
                    return true;
                }
                $r->MoveNext();
            }
            // Legacy single-hash fallback (pre-v3.3.0 configuration
            // value), so an existing connection survives even if
            // migration was missed. Reached only when no token row
            // matched, so an expired/rotated row cannot resurrect.
            $legacy = (string)$this->config('TOKEN_HASH', '');
            if ($legacy !== '' && hash_equals($legacy, $presented)) {
                $this->authTokenName = 'Existing token';
                $this->migrateLegacyToken();
                $lr = $db->Execute("SELECT token_id, expires_at FROM " . DB_PREFIX
                    . "zenx_store_manager_tokens WHERE token_hash='"
                    . zen_db_input($presented) . "' LIMIT 1");
                if (!$lr->EOF) {
                    $this->authTokenId = (int)$lr->fields['token_id'];
                    $this->authTokenExpiresAt = isset($lr->fields['expires_at'])
                        && $lr->fields['expires_at'] !== null
                        ? (string)$lr->fields['expires_at'] : null;
                }
                return true;
            }
        }
        $this->recordAttempt('auth', $ip, $fingerprint, 0);
        [$failures] = $this->failureStats('auth', $ip, $fingerprint,
            max($settings['auth_window_minutes'], $settings['auth_lockout_minutes']));
        $this->log('auth_failed', 'Failed token attempt from ' . $ip
            . ($presented === '' ? ' (no/malformed Bearer token)' : '')
            . ' — ' . $failures . ' failure(s) in window');
        if ($failures >= $settings['auth_max_failures']) {
            $this->log('auth_lockout', 'Token lockout started for ' . $ip
                . ' after ' . $failures . ' failures (backoff '
                . self::rateLimitBackoffSeconds($failures, $settings['auth_max_failures'],
                    $settings['auth_lockout_minutes']) . 's)');
        }
        $this->authError = ['code' => 'invalid_token', 'http' => 401, 'retry_after' => 0,
            'error' => 'Not authorized. Enable zenX Store Manager in admin and check the access token.'];
        return false;
    }

    // ------------------------------------------------------------------
    // Step-up (TOTP) gate for Melio approve — server-side, no skip
    // ------------------------------------------------------------------

    public static function base32Encode(string $bin): string
    {
        $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $out = ''; $bits = 0; $value = 0;
        foreach (str_split($bin) as $ch) {
            $value = ($value << 8) | ord($ch); $bits += 8;
            while ($bits >= 5) { $out .= $alpha[($value >> ($bits - 5)) & 31]; $bits -= 5; }
        }
        if ($bits > 0) $out .= $alpha[($value << (5 - $bits)) & 31];
        return $out;
    }

    public static function base32Decode(string $s): string
    {
        $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $s = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $s) ?? '');
        $out = ''; $bits = 0; $value = 0;
        foreach (str_split($s) as $ch) {
            $pos = strpos($alpha, $ch);
            if ($pos === false) return '';
            $value = ($value << 5) | $pos; $bits += 5;
            if ($bits >= 8) { $out .= chr(($value >> ($bits - 8)) & 0xFF); $bits -= 8; }
        }
        return $out;
    }

    /** RFC 6238 TOTP (SHA-1, 6 digits, 30s) for a base32 secret. */
    public static function totpCode(string $base32Secret, int $timestamp): string
    {
        return self::totpForCounter($base32Secret, intdiv($timestamp, 30));
    }

    private static function totpForCounter(string $base32Secret, int $counter): string
    {
        $key = self::base32Decode($base32Secret);
        if ($key === '') return '';
        $bin = pack('N*', 0) . pack('N*', $counter);
        $hash = hash_hmac('sha1', $bin, $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $code = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);
        return str_pad((string)($code % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public function stepUpEnrolled(): bool
    {
        return trim((string)$this->config('STEPUP_TOTP_SECRET', '')) !== '';
    }

    /**
     * Begin enrollment: generates a pending secret (shown once in admin
     * with its otpauth:// URI for the authenticator app). It does not
     * become active until confirmStepUpEnrollment() proves the app
     * holds it. Pending secrets expire after 15 minutes.
     */
    public function beginStepUpEnrollment(): array
    {
        $this->ensureSchema();
        $secret = self::base32Encode(random_bytes(20));
        $this->saveConfig('STEPUP_TOTP_PENDING', $secret);
        $this->saveConfig('STEPUP_TOTP_PENDING_AT', date('Y-m-d H:i:s'));
        $issuer = defined('STORE_NAME') && STORE_NAME !== '' ? STORE_NAME : 'zenX Store Manager';
        $label = $issuer . ':Melio approve';
        $uri = 'otpauth://totp/' . rawurlencode($label)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=6&period=30';
        return ['secret' => $secret, 'otpauth_uri' => $uri];
    }

    public function confirmStepUpEnrollment(string $code): array
    {
        $this->ensureSchema();
        $pending = trim((string)$this->config('STEPUP_TOTP_PENDING', ''));
        $pendingAt = strtotime((string)$this->config('STEPUP_TOTP_PENDING_AT', ''));
        if ($pending === '' || $pendingAt === false || $pendingAt < time() - 900) {
            return ['ok' => false, 'error' => 'No pending enrollment (or it expired after'
                . ' 15 minutes). Start enrollment again.'];
        }
        $code = preg_replace('/\D/', '', $code) ?? '';
        $now = time();
        foreach ([-30, 0, 30] as $skew) {
            if ($code !== '' && hash_equals(self::totpCode($pending, $now + $skew), $code)) {
                $this->saveConfig('STEPUP_TOTP_SECRET', $pending);
                $this->saveConfig('STEPUP_TOTP_PENDING', '');
                $this->saveConfig('STEPUP_TOTP_PENDING_AT', '');
                $this->saveConfig('STEPUP_ENROLLED_AT', date('Y-m-d H:i:s'));
                return ['ok' => true];
            }
        }
        return ['ok' => false, 'error' => 'That code did not match. Check the'
            . ' authenticator app and try the current 6-digit code.'];
    }

    /** Remove step-up enrollment (lost authenticator recovery). Admin
     *  session required by the caller; caller audit-logs. Approving a
     *  Melio payment stays refused until re-enrollment completes. */
    public function resetStepUp(): void
    {
        $this->ensureSchema();
        $this->saveConfig('STEPUP_TOTP_SECRET', '');
        $this->saveConfig('STEPUP_TOTP_PENDING', '');
        $this->saveConfig('STEPUP_TOTP_PENDING_AT', '');
        $this->saveConfig('STEPUP_ENROLLED_AT', '');
    }

    /**
     * Verify a step-up code for a purpose (e.g. 'melio_approve').
     * No skip: not enrolled, missing, wrong, replayed, or rate-limited
     * all refuse. A correct code is consumed (its counter is recorded)
     * so it cannot approve a second payment. Wrong guesses are
     * rate-limited per IP (5 per 15 minutes, then lockout/backoff) so
     * the 6-digit space cannot be brute-forced through the bridge.
     */
    public function verifyStepUpCode(string $code, string $purpose): array
    {
        global $db;
        $this->ensureSchema();
        if (!$this->stepUpEnrolled()) {
            $this->log('stepup_refused', 'Step-up required for ' . $purpose
                . ' but no authenticator is enrolled');
            return ['ok' => false, 'code' => 'stepup_not_enrolled', 'retry_after' => 0,
                'error' => 'Melio approve requires a step-up authenticator code, and none'
                    . ' is enrolled yet. Enroll one in Zen Cart admin (Tools > zenX Store'
                    . ' Manager > Security), then approve again. There is no skip.'];
        }
        $code = preg_replace('/\D/', '', $code) ?? '';
        if ($code === '') {
            return ['ok' => false, 'code' => 'stepup_required', 'retry_after' => 0,
                'error' => 'Enter the 6-digit authenticator (step-up) code to approve.'
                    . ' There is no skip.'];
        }
        $ip = $this->clientIp();
        $retry = $this->lockoutRemaining('stepup', $ip, '', 5, 15, 15);
        if ($retry > 0) {
            $this->log('stepup_rate_limited', 'Step-up lockout for ' . $ip
                . ' (retry in ' . $retry . 's)');
            return ['ok' => false, 'code' => 'stepup_rate_limited', 'retry_after' => $retry,
                'error' => 'Too many wrong step-up codes. Try again in '
                    . max(1, (int)ceil($retry / 60)) . ' minute(s).'];
        }
        $secret = trim((string)$this->config('STEPUP_TOTP_SECRET', ''));
        $counter = intdiv(time(), 30);
        $matched = null;
        if (strlen($code) === 6) {
            foreach ([$counter - 1, $counter, $counter + 1] as $c) {
                if (hash_equals(self::totpForCounter($secret, $c), $code)) {
                    $matched = $c; break;
                }
            }
        }
        if ($matched === null) {
            $this->recordAttempt('stepup', $ip, '', 0);
            [$failures] = $this->failureStats('stepup', $ip, '', 15);
            $this->log('stepup_failed', 'Wrong step-up code for ' . $purpose . ' from '
                . $ip . ' — ' . $failures . ' failure(s) in window');
            if ($failures >= 5) {
                $this->log('stepup_lockout', 'Step-up lockout started for ' . $ip);
            }
            return ['ok' => false, 'code' => 'stepup_invalid', 'retry_after' => 0,
                'error' => 'That step-up code did not match. Enter the current'
                    . ' 6-digit code from the authenticator app.'];
        }
        $used = $db->Execute("SELECT counter FROM " . DB_PREFIX
            . "zenx_store_manager_stepup_used WHERE counter=" . $matched . " LIMIT 1");
        if (!$used->EOF) {
            $this->recordAttempt('stepup', $ip, '', 0);
            $this->log('stepup_replay_refused', 'Replayed step-up code refused for '
                . $purpose . ' from ' . $ip);
            return ['ok' => false, 'code' => 'stepup_replayed', 'retry_after' => 0,
                'error' => 'That step-up code was already used. Wait for the next'
                    . ' code in the authenticator app and approve again.'];
        }
        $db->Execute("INSERT INTO " . DB_PREFIX . "zenx_store_manager_stepup_used"
            . " (counter, purpose, date_added) VALUES (" . $matched . ", '"
            . zen_db_input($purpose) . "', '" . date('Y-m-d H:i:s') . "')");
        $db->Execute("DELETE FROM " . DB_PREFIX . "zenx_store_manager_stepup_used"
            . " WHERE date_added<'" . date('Y-m-d H:i:s', time() - 86400) . "'");
        $db->Execute("DELETE FROM " . DB_PREFIX . "zenx_store_manager_auth_attempts"
            . " WHERE purpose='stepup' AND success=0 AND ip='" . zen_db_input($ip) . "'");
        $this->log('stepup_verified', 'Step-up code verified for ' . $purpose
            . ' from ' . $ip);
        return ['ok' => true];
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
        // Stock Zen Cart column is product_is_always_free_shipping (singular
        // "product"); products_is_free_shipping does not exist, so reading it
        // always fell back to 0 and every push silently dropped the flag.
        $freeShip = $this->columnExists(TABLE_PRODUCTS, 'product_is_always_free_shipping')
            ? "p.product_is_always_free_shipping AS `free_shipping`"
            : $this->optCol(TABLE_PRODUCTS, 'p', 'products_is_free_shipping', 'free_shipping');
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
            'quantity' => (float)$f['quantity'], 'weight' => (float)$f['weight'],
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
        $fetchLimit = min(1000, $limit * 5);
        $r = $db->Execute("SELECT p.products_id AS id, p.products_model AS model,
                COALESCE(pd.products_name,'') AS name,
                COALESCE(pd.products_description,'') AS description,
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
               OR pd.products_description LIKE '$like'
               OR m.manufacturers_name LIKE '$like'$barcodeWhere
            ORDER BY (p.products_model='$exact') DESC,
                     (p.products_id=" . (ctype_digit($q) ? (int)$q : 0) . ") DESC,
                     p.products_status DESC, pd.products_name
            LIMIT $fetchLimit");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'model' => (string)$f['model'],
            'name' => (string)$f['name'], 'manufacturer' => (string)$f['manufacturer'],
            'price' => (float)$f['price'], 'quantity' => (float)$f['quantity'],
            'status' => (int)$f['status'], 'image' => (string)$f['image'],
            'call_for_price' => (int)$f['call_for_price'],
            'barcode' => (string)$f['barcode'],
            'description' => (string)($f['description'] ?? ''),
        ]);
        foreach ($items as &$it) $it['score'] = self::searchScore($q, $it);
        unset($it);
        usort($items, static fn($a, $b) => ($b['score'] <=> $a['score'])
            ?: strcmp($a['name'], $b['name']));
        return ['items' => array_slice($items, 0, $limit)];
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

    public function orders(int $limit, int $offset = 0): array
    {
        global $db;
        $limit = max(1, min(2000, $limit)); $offset = max(0, $offset);
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $count = $db->Execute("SELECT COUNT(*) AS c FROM $orders");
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
            ORDER BY o.orders_id DESC LIMIT $limit OFFSET $offset");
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
        return ['total' => (int)($count->fields['c'] ?? count($items)),
            'items' => $items, 'statuses' => $statuses];
    }

    /** Returns ['total'=>int,'items'=>[...]] (paged; no 1000 ceiling). */
    public function customers(int $limit, int $offset = 0): array
    {
        global $db;
        $limit = max(1, min(2000, $limit)); $offset = max(0, $offset);
        $count = $db->Execute("SELECT COUNT(*) AS c FROM " . TABLE_CUSTOMERS);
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
            ORDER BY c.customers_id DESC LIMIT $limit OFFSET $offset");
        $items = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'firstname' => (string)$f['firstname'],
            'lastname' => (string)$f['lastname'], 'email' => (string)$f['email'],
            'telephone' => (string)$f['telephone'],
            'newsletter' => (int)$f['newsletter'], 'group' => (int)$f['group'],
            'created' => (string)($f['created'] ?? ''),
            'postcode' => (string)($f['postcode'] ?? ''),
            'city' => (string)($f['city'] ?? ''),
            'state' => (string)($f['state'] ?? ''),
        ]);
        return ['total' => (int)($count->fields['c'] ?? count($items)), 'items' => $items];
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
                o.products_options_sort_order AS sort_order,
                o.products_options_type AS type_id, $type
            FROM $opts o $join
            WHERE o.language_id=" . $this->languageId() . "
            ORDER BY o.products_options_sort_order, o.products_options_name");
        return $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['id'], 'name' => (string)$f['name'],
            'sort_order' => (int)$f['sort_order'],
            'type_id' => (int)($f['type_id'] ?? 0),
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
                a.options_id, a.options_values_id,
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
            'options_id' => (int)($f['options_id'] ?? 0),
            'options_values_id' => (int)($f['options_values_id'] ?? 0),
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

    /** Statuses that are not revenue (name-based, as reports()). */
    public static function isRevenueStatusName(string $name): bool
    {
        return !preg_match('/cancel|refund|void|fail|declin|chargeback|quote/i', $name);
    }

    private function revenueStatusFilter(string $alias): array
    {
        global $db;
        $excluded = []; $names = [];
        $r = $db->Execute("SELECT orders_status_id AS id, orders_status_name AS name FROM "
            . TABLE_ORDERS_STATUS . " WHERE language_id=" . $this->languageId());
        while (!$r->EOF) {
            if (!self::isRevenueStatusName((string)$r->fields['name'])) {
                $excluded[] = (int)$r->fields['id'];
                $names[] = (string)$r->fields['name'];
            }
            $r->MoveNext();
        }
        $where = $excluded === [] ? '1=1'
            : "$alias.orders_status NOT IN (" . implode(',', $excluded) . ')';
        return [$where, $names];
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
        [$revWhere, $revExcludedNames] = $this->revenueStatusFilter('o');
        $o = $one("SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN $revWhere THEN o.order_total ELSE 0 END),0) AS revenue,
                SUM($revWhere AND DATE(o.date_purchased)=CURDATE()) AS today_orders,
                COALESCE(SUM(CASE WHEN $revWhere AND DATE(o.date_purchased)=CURDATE() THEN o.order_total ELSE 0 END),0) AS today_revenue,
                SUM($revWhere AND o.date_purchased >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)) AS d30_orders,
                COALESCE(SUM(CASE WHEN $revWhere AND o.date_purchased >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) THEN o.order_total ELSE 0 END),0) AS d30_revenue,
                SUM(NOT ($revWhere)) AS excluded_orders
            FROM $orders o");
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
            'orders_excluded_from_revenue' => (int)($o['excluded_orders'] ?? 0),
            'revenue_excluded_statuses' => implode(', ', $revExcludedNames),
            'low_stock_count' => (int)($p['low'] ?? 0),
            'out_of_stock_count' => (int)($p['out_of_stock'] ?? 0),
        ];

        // Sales by day, last 30 days including today, gaps filled with 0.
        $r = $db->Execute("SELECT DATE(o.date_purchased) AS d, COUNT(*) AS orders,
                COALESCE(SUM(o.order_total),0) AS total
            FROM $orders o
            WHERE $revWhere AND o.date_purchased >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
            GROUP BY DATE(o.date_purchased)");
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
        $r = $db->Execute("SELECT DATE_FORMAT(o.date_purchased,'%Y-%m') AS m,
                COUNT(*) AS orders, COALESCE(SUM(o.order_total),0) AS total
            FROM $orders o
            WHERE $revWhere AND o.date_purchased >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 11 MONTH), '%Y-%m-01')
            GROUP BY DATE_FORMAT(o.date_purchased,'%Y-%m')");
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
            $r = $db->Execute("SELECT op.products_id AS id,
                    MAX(op.products_model) AS model, MAX(op.products_name) AS name,
                    SUM(op.products_quantity) AS qty,
                    COALESCE(SUM(op.final_price*op.products_quantity),0) AS revenue
                FROM $op op JOIN $orders o ON o.orders_id=op.orders_id
                WHERE $revWhere
                GROUP BY op.products_id ORDER BY qty DESC LIMIT 25");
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

        $r = $db->Execute("SELECT o.customers_id AS id,
                MAX(o.customers_name) AS name, MAX(o.customers_email_address) AS email,
                COUNT(*) AS orders, COALESCE(SUM(o.order_total),0) AS total
            FROM $orders o WHERE o.customers_id>0 AND $revWhere
            GROUP BY o.customers_id ORDER BY total DESC LIMIT 25");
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
            // Fractional quantities are real (flooring by the sq ft): never
            // truncate 12.5 to 12.
            if (isset($it['quantity'])) $sets[] = "products_quantity=" . (float)$it['quantity'];
            if (isset($it['weight'])) $sets[] = "products_weight=" . max(0, (float)$it['weight']);
            if (isset($it['status'])) $sets[] = "products_status=" . ((int)$it['status'] ? 1 : 0);
            if (isset($it['image'])) $sets[] = "products_image='" . zen_db_input((string)$it['image']) . "'";
            if (isset($it['manufacturer_id'])) $sets[] = "manufacturers_id=" . max(0, (int)$it['manufacturer_id']);
            if (isset($it['tax_class_id'])) $sets[] = "products_tax_class_id=" . max(0, (int)$it['tax_class_id']);
            // free_shipping / call_for_price were read and shown in the app
            // but never written here — toggling them silently did nothing.
            // Stock column is product_is_always_free_shipping (singular).
            if (isset($it['free_shipping'])) {
                $col = $this->columnExists(TABLE_PRODUCTS, 'product_is_always_free_shipping')
                    ? 'product_is_always_free_shipping'
                    : ($this->columnExists(TABLE_PRODUCTS, 'products_is_free_shipping')
                        ? 'products_is_free_shipping' : null);
                if ($col === null) { $errors[] = "Product $id: store has no free-shipping column"; continue; }
                // 0 normal, 1 always free, 2 special, 3 never free: preserve
                // the exact value. Casting nonzero to 1 turned never-free
                // cabinets/flooring into always-free on any Push.
                $freeFlag = (int)$it['free_shipping'];
                if (!in_array($freeFlag, [0, 1, 2, 3], true)) {
                    $errors[] = "Product $id: free_shipping must be 0, 1, 2 or 3";
                    continue;
                }
                $sets[] = "$col=" . $freeFlag;
            }
            if (isset($it['call_for_price'])) {
                if (!$this->columnExists(TABLE_PRODUCTS, 'product_is_call')) {
                    $errors[] = "Product $id: store has no call-for-price column"; continue;
                }
                $sets[] = "product_is_call=" . ((int)$it['call_for_price'] ? 1 : 0);
            }
            if (isset($it['virtual']) && $this->columnExists(TABLE_PRODUCTS, 'products_virtual')) {
                $sets[] = "products_virtual=" . ((int)$it['virtual'] ? 1 : 0);
            }
            // Validate categories BEFORE writing anything for this product:
            // IDs separated by | (array ok). Names or unknown IDs are an
            // error, never a silent no-op.
            $hasCats = array_key_exists('categories', $it);
            $cats = [];
            if ($hasCats) {
                $rawCats = is_array($it['categories'])
                    ? $it['categories'] : explode('|', (string)$it['categories']);
                $badCat = null;
                foreach ($rawCats as $c) {
                    $c = trim((string)$c);
                    if ($c === '') continue;
                    if (!ctype_digit($c) || (int)$c <= 0) { $badCat = $c; break; }
                    if (!$this->exists(TABLE_CATEGORIES, 'categories_id', (int)$c)) { $badCat = $c; break; }
                    $cats[] = (int)$c;
                }
                if ($badCat !== null) {
                    $errors[] = "Product $id: category '$badCat' is not an existing"
                        . ' category ID (send IDs separated by |, not names)';
                    continue;
                }
                $cats = array_values(array_unique($cats));
            }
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
            // Mass changer / import all-fields: description + url in the
            // session language, plus any real products column via fields{}.
            $descData = [];
            if (array_key_exists('description', $it)) {
                $descData['products_description'] = (string)$it['description'];
            }
            if (array_key_exists('url', $it)) {
                $descData['products_url'] = substr(trim((string)$it['url']), 0, 255);
            }
            if ($descData !== []) {
                $this->updateFiltered(TABLE_PRODUCTS_DESCRIPTION,
                    "products_id=$id AND language_id=" . $this->languageId(), $descData);
            }
            if (is_array($it['fields'] ?? null) && $it['fields'] !== []) {
                $cols = $this->tableColumns(TABLE_PRODUCTS);
                $fieldData = [];
                foreach ($it['fields'] as $col => $value) {
                    $col = (string)$col;
                    if ($col === 'products_id' || !isset($cols[$col])
                        || self::isSecretColumn($col)) {
                        $errors[] = "Product $id: field '$col' is not a writable product column";
                        continue;
                    }
                    $fieldData[$col] = $value;
                }
                if ($fieldData !== []) {
                    $fieldData['products_last_modified'] = date('Y-m-d H:i:s');
                    $this->updateFiltered(TABLE_PRODUCTS, "products_id=$id", $fieldData);
                }
            }
            if ($hasCats) {
                // Explicitly empty list = remove from every category
                // (removing the LAST category used to silently no-op).
                $db->Execute("DELETE FROM " . TABLE_PRODUCTS_TO_CATEGORIES . " WHERE products_id=$id");
                foreach ($cats as $cid) {
                    $db->Execute("INSERT IGNORE INTO " . TABLE_PRODUCTS_TO_CATEGORIES
                        . " (products_id, categories_id) VALUES ($id, $cid)");
                }
                if ($this->columnExists(TABLE_PRODUCTS, 'master_categories_id')) {
                    $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET master_categories_id="
                        . ($cats === [] ? 0 : (int)$cats[0]) . " WHERE products_id=$id");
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
                        $comment = trim((string)($it['comment'] ?? ''));
                        $notified = false;
                        if (!empty($it['notify'])) {
                            // Actually email the customer (the grid hint
                            // promised this; nothing was ever sent).
                            [$notified, $notifyError] = $this->sendOrderNotify($id, $statusId, $comment);
                            if (!$notified) {
                                throw new InvalidArgumentException(
                                    "Order $id notify failed: $notifyError");
                            }
                        }
                        if (isset($it['status_id']) || $comment !== '' || !empty($it['notify'])) {
                            $this->addOrderHistory($id, $statusId, $comment, $notified);
                        }
                        if (!isset($it['status_id']) && $comment === '' && empty($it['notify'])) {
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
                        // Type edits used to be silently dropped: 'type'
                        // was not in the whitelist. Accept type/type_id
                        // (numeric or exact type name), validated.
                        if (isset($it['type_id']) || isset($it['type'])) {
                            $it['type_id'] = $this->resolveOptionType(
                                $it['type_id'] ?? $it['type']);
                        }
                        $this->applyFields($table, 'products_options_id', $id, $it, [
                            'name' => ['products_options_name', 'string:255'],
                            'sort_order' => ['products_options_sort_order', 'int'],
                            'type_id' => ['products_options_type', 'int'],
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
                        if (isset($it['option_id'])) {
                            if ((int)$it['option_id'] <= 0) {
                                // Explicit unlink.
                                $link = $this->tbl(
                                    'TABLE_PRODUCTS_OPTIONS_VALUES_TO_PRODUCTS_OPTIONS',
                                    'products_options_values_to_products_options');
                                if ($this->tableExists($link)) {
                                    $db->Execute("DELETE FROM $link"
                                        . " WHERE products_options_values_id=$id");
                                }
                            } else {
                                $this->linkOptionValue($id, (int)$it['option_id'], true);
                            }
                        }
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
                            'is_free' => ['product_attribute_is_free', 'int'],
                            'discounted' => ['attributes_discounted', 'int'],
                            'base_included' => ['attributes_price_base_included', 'int'],
                            'onetime_price' => ['attributes_price_onetime', 'float'],
                            'image' => ['attributes_image', 'string:255'],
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

                    case 'order_statuses':
                        $this->orderStatusSave($it);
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
                $optType = $this->resolveOptionType($item['type_id'] ?? $item['type'] ?? 0);
                $id = $this->nextId($table, 'products_options_id');
                $db->Execute("INSERT INTO $table (products_options_id, language_id,"
                    . " products_options_name, products_options_sort_order, products_options_type)"
                    . " VALUES ($id, $lang, '" . zen_db_input(substr($name, 0, 255)) . "', "
                    . (int)($item['sort_order'] ?? 0) . ", " . $optType . ")");
                break;

            case 'option_values':
                $table = $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES', 'products_options_values');
                if (!$this->tableExists($table)) throw new InvalidArgumentException('Option values table not found');
                $name = trim((string)($item['name'] ?? ''));
                if ($name === '') throw new InvalidArgumentException('Option value name is required');
                // A value with no option link is an orphan nothing can
                // pick — require the option up front (id or exact name).
                $optionId = (int)($item['option_id'] ?? 0);
                if ($optionId <= 0 && trim((string)($item['option_name'] ?? '')) !== '') {
                    $opts = $this->tbl('TABLE_PRODUCTS_OPTIONS', 'products_options');
                    if ($this->tableExists($opts)) {
                        $or = $db->Execute("SELECT products_options_id AS id FROM $opts"
                            . " WHERE products_options_name='"
                            . zen_db_input(trim((string)$item['option_name']))
                            . "' AND language_id=$lang LIMIT 1");
                        if (!$or->EOF) $optionId = (int)$or->fields['id'];
                    }
                }
                $link = $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES_TO_PRODUCTS_OPTIONS',
                    'products_options_values_to_products_options');
                if ($this->tableExists($link) && $optionId <= 0) {
                    throw new InvalidArgumentException(
                        'Pick the option this value belongs to (option_id) — '
                        . 'an unlinked value cannot be used by any product');
                }
                $id = $this->nextId($table, 'products_options_values_id');
                $db->Execute("INSERT INTO $table (products_options_values_id, language_id,"
                    . " products_options_values_name, products_options_values_sort_order)"
                    . " VALUES ($id, $lang, '" . zen_db_input(substr($name, 0, 255)) . "', "
                    . (int)($item['sort_order'] ?? 0) . ")");
                if ($optionId > 0) $this->linkOptionValue($id, $optionId);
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
                // categories_description has no DB default on strict-mode
                // stores; omitting it fatals and orphans the category row.
                $descData = ['categories_id' => $id, 'language_id' => $lang,
                    'categories_name' => substr($name, 0, 255),
                    'categories_description' => (string)($item['description'] ?? '')];
                $this->insertFiltered(TABLE_CATEGORIES_DESCRIPTION, $descData);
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

            case 'products':
                $id = $this->productCreate($item);
                break;
            case 'attributes':
                $id = $this->attributeCreate($item);
                break;
            case 'order_statuses':
                $id = $this->orderStatusSave($item)['id'];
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
                    case 'products':
                        $this->productDelete($id);
                        break;
                    case 'order_statuses':
                        $this->orderStatusDelete($id);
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
            'remote_check' => $this->anyTableExists(
                [DB_PREFIX . 'zenx_remote_check_settings', 'zenx_remote_check_settings', DB_PREFIX . 'zenx_check_composer_settings', 'zenx_check_composer_settings']),
            'remote_check' => $this->anyTableExists(
                    [DB_PREFIX . 'zenx_remote_check_settings', 'zenx_remote_check_settings', DB_PREFIX . 'zenx_check_composer_settings', 'zenx_check_composer_settings']),
                'check_composer' => $this->anyTableExists(
                [DB_PREFIX . 'zenx_remote_check_settings', 'zenx_remote_check_settings', DB_PREFIX . 'zenx_check_composer_settings', 'zenx_check_composer_settings']),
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
            'remote_check' => ['ZenxRemoteCheck', 'zenX Remote Check', ['remotecheck','checkcomposer']],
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
            'quantity' => (float)$f['quantity'], 'status' => (int)$f['status'],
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
     * Convert image bytes (WebP in practice) to JPEG, flattening any
     * transparency onto white. Optional max dimensions preserve aspect
     * and never upscale. Returns [jpegBytes, width, height] or null
     * when GD / GD WebP support is missing or the image will not decode.
     * Used only when the convert-to-JPG setting is on; callers must
     * refuse the upload then rather than store a WebP the admin
     * asked to convert.
     */
    public static function webpToJpeg(string $data, int $quality = 90,
                                      int $maxWidth = 0, int $maxHeight = 0): ?array
    {
        if (!extension_loaded('gd') || !function_exists('imagejpeg')) return null;
        $info = @getimagesizefromstring($data);
        if ($info === false) return null;
        // IMAGETYPE_WEBP = 18, IMAGETYPE_AVIF = 19: refuse early when
        // this GD cannot read the source format.
        if ((int)$info[2] === 18 && !function_exists('imagecreatefromwebp')) return null;
        if ((int)$info[2] === 19 && !function_exists('imagecreatefromavif')) return null;
        $src = @imagecreatefromstring($data);
        if ($src === false) return null;
        [$newW, $newH] = self::resizeDimensions((int)$info[0], (int)$info[1],
            $maxWidth, $maxHeight);
        $dst = imagecreatetruecolor($newW, $newH);
        if ($dst === false) { unset($src); return null; }
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);
        imagealphablending($dst, true);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH,
            (int)$info[0], (int)$info[1]);
        ob_start();
        $encoded = imagejpeg($dst, null, max(1, min(100, $quality)));
        $out = ob_get_clean();
        unset($src, $dst);
        if (!$encoded || !is_string($out) || $out === '') return null;
        return [$out, $newW, $newH];
    }

    /**
     * Resize WebP bytes keeping the WebP format (v3.5.4 keep mode):
     * aspect preserved, never upscales, transparency kept, encoded
     * with GD imagewebp at the given quality. Returns
     * [webpBytes, width, height], or null when GD WebP support is
     * missing or the image will not decode — callers then store the
     * original bytes unchanged (within-limits WebP never reaches
     * here; it is stored byte-for-byte).
     */
    public static function webpResize(string $data, int $quality = 90,
                                      int $maxWidth = 0, int $maxHeight = 0): ?array
    {
        if (!extension_loaded('gd') || !function_exists('imagewebp')
            || !function_exists('imagecreatefromwebp')) return null;
        $info = @getimagesizefromstring($data);
        if ($info === false || (int)$info[2] !== 18) return null;
        $src = @imagecreatefromstring($data);
        if ($src === false) return null;
        [$newW, $newH] = self::resizeDimensions((int)$info[0], (int)$info[1],
            $maxWidth, $maxHeight);
        $dst = imagecreatetruecolor($newW, $newH);
        if ($dst === false) { unset($src); return null; }
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $clear = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $newW, $newH, $clear);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH,
            (int)$info[0], (int)$info[1]);
        ob_start();
        $encoded = imagewebp($dst, null, max(1, min(100, $quality)));
        $out = ob_get_clean();
        unset($src, $dst);
        if (!$encoded || !is_string($out) || $out === '') return null;
        return [$out, $newW, $newH];
    }

    /**
     * Resize AVIF bytes keeping the AVIF format (v3.5.7 keep mode,
     * same rule as WebP): aspect preserved, never upscales,
     * transparency kept, encoded with GD imageavif at the given
     * quality. Returns [avifBytes, width, height], or null when GD
     * AVIF support is missing or the image will not decode —
     * callers then store the original bytes unchanged.
     */
    public static function avifResize(string $data, int $quality = 90,
                                      int $maxWidth = 0, int $maxHeight = 0): ?array
    {
        if (!extension_loaded('gd') || !function_exists('imageavif')
            || !function_exists('imagecreatefromavif')) return null;
        $info = @getimagesizefromstring($data);
        if ($info === false || (int)$info[2] !== 19) return null;
        $src = @imagecreatefromstring($data);
        if ($src === false) return null;
        [$newW, $newH] = self::resizeDimensions((int)$info[0], (int)$info[1],
            $maxWidth, $maxHeight);
        $dst = imagecreatetruecolor($newW, $newH);
        if ($dst === false) { unset($src); return null; }
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $clear = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $newW, $newH, $clear);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH,
            (int)$info[0], (int)$info[1]);
        ob_start();
        $encoded = imageavif($dst, null, max(1, min(100, $quality)));
        $out = ob_get_clean();
        unset($src, $dst);
        if (!$encoded || !is_string($out) || $out === '') return null;
        return [$out, $newW, $newH];
    }

    /**
     * Effective resize for one upload (v3.5.3 per-type settings).
     * Precedence, smallest wins, never upscale: the server per-type
     * setting caps every upload_media/additional_image_upload, and a
     * client-sent resize (desktop product panel) can only make it
     * smaller — so a desktop resize to 1200 under a server products
     * cap of 800 lands at 800 (one extra server encode), and a
     * desktop resize to 600 under a 1200 cap stays 600 untouched.
     * Quality: the server type quality when the server cap is the
     * binding limit (or no client resize was sent), else the client
     * quality (the file is already encoded at it). A client that
     * turned auto-resize OFF sends server_resize:"off" and no resize
     * block: then nothing is capped (a WebP converts only when the
     * convert-to-JPG setting is on, quality 90; kept WebP is stored
     * byte-for-byte). Returns null only in that fully-off case.
     * @return array{max_width:int,max_height:int,quality:int,
     *               format:string,explicit:bool}|null
     */
    private function effectiveImageResize(array $body, string $type): ?array
    {
        $server = $this->imageSettingsFor($type);
        $client = (isset($body['resize']) && is_array($body['resize']))
            ? $body['resize'] : null;
        $serverOff = ($body['server_resize'] ?? null) === 'off'
            || ($body['server_resize'] ?? null) === false;
        if ($client === null) {
            if ($serverOff) return null;
            return $server + ['format' => '', 'explicit' => false];
        }
        $convert = !empty($body['_convert_to_jpeg']);
        $clientW = max(0, min(10000, (int)($client['max_width'] ?? 0)));
        $clientH = max(0, min(10000, (int)($client['max_height'] ?? 0)));
        $clientQ = max(1, min(100, (int)($client['quality'] ?? ($convert ? 90 : 85))));
        if ($serverOff) {
            return ['max_width' => $clientW, 'max_height' => $clientH,
                'quality' => $clientQ,
                'format' => strtolower(trim((string)($client['format'] ?? ''))),
                'explicit' => true];
        }
        $minDim = static fn(int $a, int $b): int =>
            $a === 0 ? $b : ($b === 0 ? $a : min($a, $b));
        $serverBinds = ($server['max_width'] > 0
                && ($clientW === 0 || $server['max_width'] < $clientW))
            || ($server['max_height'] > 0
                && ($clientH === 0 || $server['max_height'] < $clientH));
        return [
            'max_width' => $minDim($clientW, $server['max_width']),
            'max_height' => $minDim($clientH, $server['max_height']),
            'quality' => $serverBinds ? $server['quality'] : $clientQ,
            'format' => strtolower(trim((string)($client['format'] ?? ''))),
            'explicit' => true,
        ];
    }

    /** EXIF orientation (1-8) from JPEG bytes; 1 when unknown. */
    private static function exifOrientationFromBytes(string $data): int
    {
        if (!function_exists('exif_read_data')) return 1;
        $stream = @fopen('php://temp', 'r+b');
        if ($stream === false) return 1;
        fwrite($stream, $data);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);
        $o = is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1;
        return $o >= 1 && $o <= 8 ? $o : 1;
    }

    /** Rotate/flip a GD image per EXIF orientation. False on failure. */
    private static function applyExifOrientation($src, int $orientation)
    {
        switch ($orientation) {
            case 2: imageflip($src, IMG_FLIP_HORIZONTAL); return $src;
            case 3: return imagerotate($src, 180, 0);
            case 4: imageflip($src, IMG_FLIP_VERTICAL); return $src;
            case 5:
                $rot = imagerotate($src, 270, 0);
                if ($rot !== false) imageflip($rot, IMG_FLIP_HORIZONTAL);
                return $rot;
            case 6: return imagerotate($src, 270, 0);
            case 7:
                $rot = imagerotate($src, 90, 0);
                if ($rot !== false) imageflip($rot, IMG_FLIP_HORIZONTAL);
                return $rot;
            case 8: return imagerotate($src, 90, 0);
            default: return $src;
        }
    }

    /**
     * Upload an image into the flat catalog images/ folder.
     * Body: {filename, content_base64, product_id?/category_id?/
     *        manufacturer_id?/attribute_id?, subdir?, image_type?,
     *        resize?:{max_width,max_height,quality,format},
     *        server_resize?:"off"}.
     * The per-type server setting for the image type (from the id /
     * subdir / image_type, default products) caps the upload; a
     * client resize can only shrink further (see
     * effectiveImageResize). Aspect is preserved, never upscales,
     * GIF/APNG/CMYK are left untouched by the server cap, images
     * already within the limits are stored byte-for-byte, and
     * without GD the original bytes are stored unchanged. WebP is
     * kept as .webp by default (resized in WebP format over the
     * cap, byte-for-byte within it, collision-suffixed); with the
     * convert-to-JPG setting on it converts to JPG instead and is
     * refused when GD cannot convert it.
     * Returns ['ok'=>true,'path'=>filename,'resized'=>bool,...]
     * or ['ok'=>false,'error'=>msg].
     */
    // ------------------------------------------------------------------
    // Zen Books-connected plugins inside Store Manager (v3.4.14):
    // zenX Melio Payouts + zenX Remote Check screens for the desktop.
    // Both are standalone plugins; when one is not installed its action
    // answers available:false and the desktop shows an install note.
    // Secrets never cross this API: Melio api_key/webhook_secret are
    // reported as set/not-set only, and Remote Check routing/account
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
        // Step-up first: approve is refused until enrolled, with no
        // skip, even before checking whether Melio is installed.
        $stepup = false;
        if ((string)($body['status'] ?? '') === 'approved') {
            $check = $this->verifyStepUpCode(
                (string)($body['stepup_code'] ?? ''), 'melio_approve');
            if (!$check['ok']) return $check + ['ok' => false];
            $stepup = true;
        }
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
        return ['ok' => true, 'stepup_verified' => $stepup];
    }

    /** GET remote_check (legacy alias check_composer) — Remote Check screen payload (no bank numbers exist to return). */
    public function remoteCheck(): array
    {
        if (!$this->loadCompanionClass('ZenxRemoteCheck', 'ZenxRemoteCheckManager')) {
            return ['ok' => true, 'available' => false,
                'error' => 'zenX Remote Check is not installed on this store.'];
        }
        ZenxRemoteCheckManager::ensureSchema();
        $s = ZenxRemoteCheckManager::settings();
        return ['ok' => true, 'available' => true,
            'settings' => $s,
            'counts' => ZenxRemoteCheckManager::counts($s),
            'awaiting' => ZenxRemoteCheckManager::awaitingOrders($s),
            'drafts' => ZenxRemoteCheckManager::drafts('all', 200),
            'clients' => ZenxRemoteCheckManager::parties('clients'),
            'banks' => ZenxRemoteCheckManager::parties('banks'),
            'payees' => ZenxRemoteCheckManager::parties('payees'),
            'recurring' => ZenxRemoteCheckManager::recurringList(),
            'paused' => method_exists('ZenxRemoteCheckManager', 'pausedDrafts')
                ? ZenxRemoteCheckManager::pausedDrafts() : []];
    }

    /** POST check_transition {draft_id, action, channel, reason, fee} */
    public function checkTransition(array $body): array
    {
        if (!$this->loadCompanionClass('ZenxRemoteCheck', 'ZenxRemoteCheckManager')) {
            return ['ok' => false, 'error' => 'zenX Remote Check is not installed on this store.'];
        }
        ZenxRemoteCheckManager::ensureSchema();
        try {
            $d = ZenxRemoteCheckManager::transition(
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
        if (!$this->loadCompanionClass('ZenxRemoteCheck', 'ZenxRemoteCheckManager')
            || !$this->loadCompanionClass('ZenxRemoteCheck', 'ZenxRemoteCheckPdf')) {
            return ['ok' => false, 'error' => 'zenX Remote Check is not installed on this store.'];
        }
        ZenxRemoteCheckManager::ensureSchema();
        $s = ZenxRemoteCheckManager::settings();
        $who = $this->actorName();
        $mode = (string)($body['mode'] ?? 'print');

        if ($mode === 'save_paused' || $mode === 'delete_paused') {
            // Pause/resume for interruptions. Bank numbers in the body are
            // deliberately ignored - never stored, logged or returned.
            if (!method_exists('ZenxRemoteCheckManager', 'savePaused')) {
                return ['ok' => false, 'error' => 'Paused drafts need zenX Remote Check v1.0.5+ on this store.'];
            }
            try {
                if ($mode === 'save_paused') {
                    $sv = ZenxRemoteCheckManager::savePaused($body, $who);
                    return ['ok' => true, 'saved' => $sv];
                }
                ZenxRemoteCheckManager::deletePaused((int)($body['saved_id'] ?? 0), $who);
                return ['ok' => true];
            } catch (RuntimeException $e) {
                return ['ok' => false, 'error' => $e->getMessage()];
            }
        }
        if ($mode === 'calibration') {
            ZenxRemoteCheckManager::audit($who, 'calibration', 0, 0,
                'Calibration sheet printed (Store Manager)');
            return ['ok' => true, 'filename' => 'check-composer-calibration.pdf',
                'pdf_base64' => base64_encode(ZenxRemoteCheckPdf::renderCalibration($s))];
        }
        if ((string)$s['enabled'] !== '1') {
            return ['ok' => false, 'error' => 'Remote Check is turned off in Settings.'];
        }
        $ordersId = (int)($body['orders_id'] ?? 0);
        $order = $ordersId > 0 ? ZenxRemoteCheckManager::orderInfo($ordersId) : null;
        if ($ordersId > 0 && !$order) {
            return ['ok' => false, 'error' => 'Order #' . $ordersId . ' not found.'];
        }
        $customerName = trim((string)($body['customer_name'] ?? ''));
        $addressLines = array_values(array_filter(array_map('trim',
            explode("\n", (string)($body['customer_address'] ?? '')))));
        $custCityLine = trim(trim((string)($body['customer_city'] ?? '')) . ', '
            . trim((string)($body['customer_state'] ?? '')) . ' '
            . trim((string)($body['customer_postcode'] ?? '')), ', ');
        if ($custCityLine !== '') $addressLines[] = $custCityLine;
        $custPhone = method_exists('ZenxRemoteCheckManager', 'cleanPhone')
            ? ZenxRemoteCheckManager::cleanPhone((string)($body['customer_phone'] ?? '')) : '';
        if ($custPhone !== '') $addressLines[] = $custPhone;
        $payee = trim((string)($body['payee_name'] ?? ''));
        $amount = round((float)str_replace([',', '$'], '',
            (string)($body['amount'] ?? '0')), 2);
        $memo = trim((string)($body['memo'] ?? ''));
        $bankName = trim((string)($body['bank_name'] ?? ''));
        $fraction = method_exists('ZenxRemoteCheckManager', 'cleanFraction')
            ? ZenxRemoteCheckManager::cleanFraction(
                (string)($body['fraction_number'] ?? ''))
            : '';
        if ($fraction === null) {
            return ['ok' => false, 'error' => 'Fraction number must look like 63-1234/5678 - copy it from the top right of the voided check, or leave it blank.'];
        }
        $checkNumber = method_exists('ZenxRemoteCheckManager', 'cleanCheckNumber')
            ? ZenxRemoteCheckManager::cleanCheckNumber(
                (string)($body['customer_check_number'] ?? ''))
            : '';
        if ($checkNumber === null) {
            return ['ok' => false, 'error' => 'Customer check number must be 1-10 digits - copy it from the top right of the voided check, or leave it blank to use the draft number.'];
        }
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
            'fraction' => $fraction,
            'check_number' => $checkNumber,
            'bank_address' => trim((string)($body['bank_address'] ?? '')),
            'bank_city' => trim((string)($body['bank_city'] ?? '')),
            'bank_state' => trim((string)($body['bank_state'] ?? '')),
            'bank_postcode' => trim((string)($body['bank_postcode'] ?? '')),
            'bank_phone' => method_exists('ZenxRemoteCheckManager', 'cleanPhone')
                ? ZenxRemoteCheckManager::cleanPhone((string)($body['bank_phone'] ?? '')) : '',
            'signature_text' => trim((string)($body['signature_text'] ?? '')),
            'indemnification_text' => trim((string)($body['indemnification_text'] ?? '')),
        ];
        if ($mode === 'preview') {
            $bytes = ZenxRemoteCheckPdf::renderDraft($draftData,
                '000000000', '0000000000',
                $bankName !== '' ? $bankName : 'Sample Bank', $s, true);
            ZenxRemoteCheckManager::audit($who, 'preview', $ordersId, 0,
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
        $account = ZenxRemoteCheckManager::cleanAccount(
            (string)($body['account_number'] ?? ''));
        if (!ZenxRemoteCheckManager::validRouting($routing)) {
            return ['ok' => false, 'error' => 'Routing number failed the ABA checksum - re-check the 9 digits on the voided check.'];
        }
        if (method_exists('ZenxRemoteCheckManager', 'cleanFraction')
            && ZenxRemoteCheckManager::cleanFraction($fraction, $routing) === null) {
            return ['ok' => false, 'error' => 'Fraction number does not match the routing number - the part after the slash should be the first four routing digits. Re-check the voided check.'];
        }
        if (!ZenxRemoteCheckManager::validAccount($account)) {
            return ['ok' => false, 'error' => 'Account number must be 4-17 digits - re-check it on the voided check.'];
        }
        $reprint = !empty($body['reprint']);
        $reprintReason = trim((string)($body['reprint_reason'] ?? ''));
        if ($reprint && empty($body['confirm_destroyed'])) {
            return ['ok' => false, 'error' => 'Reprint needs the confirmation that the first draft was destroyed/voided.'];
        }
        try {
            $draft = ZenxRemoteCheckManager::claimDraft([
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
            $bytes = ZenxRemoteCheckPdf::renderDraft(
                $draftData, $routing, $account, $bankName, $s, false);
        } catch (Throwable $e) {
            try {
                ZenxRemoteCheckManager::transition((int)$draft['draft_id'],
                    'void', $who, ['reason' => 'PDF render failed - draft never printed']);
            } catch (Throwable $ignored) {
            }
            return ['ok' => false, 'error' => 'PDF could not be generated; draft #'
                . $draft['draft_number'] . ' was voided so nothing is outstanding.'];
        }
        if ((int)($body['saved_id'] ?? 0) > 0
            && method_exists('ZenxRemoteCheckManager', 'deletePaused')) {
            ZenxRemoteCheckManager::deletePaused((int)$body['saved_id'], $who);
        }
        // $routing/$account go out of scope here; nothing persists them.
        $recurringId = (int)($body['recurring_id'] ?? 0);
        if ($recurringId > 0) {
            ZenxRemoteCheckManager::advanceRecurring($recurringId, $who);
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
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'], true)) {
            return ['ok' => false, 'error' => "File type '.$ext' is not allowed (jpg, jpeg, png, gif, webp, avif only)"];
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
        // IMAGETYPE_* values: 1=gif, 2=jpeg, 3=png, 18=webp, 19=avif.
        $typeExt = [1 => 'gif', 2 => 'jpg', 3 => 'png', 18 => 'webp', 19 => 'avif'][$imgInfo[2]] ?? '';
        $wantExt = $ext === 'jpeg' ? 'jpg' : $ext;
        // WebP handling (v3.5.4): kept as .webp by default, converted
        // to JPG only when the admin turned that setting on. A .webp
        // filename OR WebP bytes under another name are both accepted
        // (a type/extension mismatch is allowed only on that path);
        // in keep mode the file is stored under its true format
        // extension, so WebP bytes named .jpg land as .webp and JPEG
        // bytes named .webp land as .jpg.
        // AVIF follows the exact WebP rule (v3.5.7): kept as .avif
        // by default, converted to JPG only with the same setting on.
        $webpNamedOrBytes = $typeExt === 'webp' || $ext === 'webp'
            || $typeExt === 'avif' || $ext === 'avif';
        $srcModern = $typeExt === 'avif' ? 'AVIF' : 'WebP';
        // Explicit convert_webp_to_jpg in the body wins over the
        // store setting; absent = store setting (default keep).
        $webpConvert = $this->webpConvertForRequest($body);
        $convertToJpeg = $webpNamedOrBytes && $webpConvert;
        if ($typeExt === '' || ($typeExt !== $wantExt && !$webpNamedOrBytes)) {
            return ['ok' => false, 'error' => 'Uploaded image data does not match the .'
                . $ext . ' filename (detected: ' . ($typeExt !== '' ? '.' . $typeExt : 'unknown type')
                . ') — rename the file or convert the image first'];
        }
        // Per-type server cap (v3.5.3): type from an explicit
        // image_type, else the id/subdir the upload targets.
        $rawSubdir = trim(str_replace('\\', '/', (string)($body['subdir'] ?? '')), '/');
        $imageType = strtolower(trim((string)($body['image_type'] ?? '')));
        if (!in_array($imageType, ['products', 'categories', 'manufacturers', 'attributes'], true)) {
            $imageType = ((int)($body['category_id'] ?? 0) > 0 || $rawSubdir === 'categories')
                ? 'categories'
                : (((int)($body['manufacturer_id'] ?? 0) > 0 || $rawSubdir === 'manufacturers')
                    ? 'manufacturers'
                    : (((int)($body['attribute_id'] ?? 0) > 0 || $rawSubdir === 'attributes')
                        ? 'attributes' : 'products'));
        }
        if ($webpNamedOrBytes && !$convertToJpeg) {
            // Keep mode: store under the true format extension.
            $wantExt = $typeExt;
            $name = pathinfo($name, PATHINFO_FILENAME) . '.' . $typeExt;
        }
        $body['_convert_to_jpeg'] = $convertToJpeg;
        $eff = $this->effectiveImageResize($body, $imageType);
        $resizeInfo = ['resized' => false, 'width' => $imgInfo[0], 'height' => $imgInfo[1],
            'format' => $convertToJpeg ? 'jpg' : $wantExt,
            'converted_from_webp' => false,
            'converted_from_avif' => false,
            'webp_convert_to_jpg' => $webpConvert,
            'avif_convert_to_jpg' => $webpConvert,
            'image_type' => $imageType];
        if ($eff !== null) {
            $maxW = $eff['max_width'];
            $maxH = $eff['max_height'];
            $quality = $eff['quality'];
            $format = $eff['format'];
            if ($format === 'jpeg') $format = 'jpg';
            if ($format === 'keep') $format = '';
            if ($format !== '' && !in_array($format, ['jpg', 'png', 'gif', 'webp', 'avif'], true)) {
                return ['ok' => false, 'error' => "Resize format '.$format' is not allowed (jpg, png, gif, webp, avif only)"];
            }
            // Convert mode: WebP becomes JPG even if keep/png/webp was
            // requested. Keep mode: a WebP source stays WebP whatever
            // format was requested (the store setting decides, not the
            // client). WebP is never a resize target for other formats.
            if ($convertToJpeg) {
                $format = 'jpg';
            } elseif ($typeExt === 'webp' || $typeExt === 'avif') {
                $format = $typeExt;
            } elseif ($format === 'webp' || $format === 'avif') {
                $format = 'jpg';
            }
            [$origW, $origH] = [$imgInfo[0], $imgInfo[1]];
            // EXIF orientation can swap the displayed size; the cap
            // applies to the displayed size (JPEG only).
            $orientation = (int)$imgInfo[2] === 2
                ? self::exifOrientationFromBytes($data) : 1;
            $swap = $orientation >= 5 && $orientation <= 8;
            [$dispW, $dispH] = $swap ? [$origH, $origW] : [$origW, $origH];
            [$newW, $newH] = self::resizeDimensions($dispW, $dispH, $maxW, $maxH);
            $targetExt = $format !== '' ? $format : $wantExt;
            $resizeInfo = ['resized' => false, 'width' => $dispW, 'height' => $dispH,
                'original_width' => $dispW, 'original_height' => $dispH,
                'format' => $targetExt, 'converted_from_webp' => false,
                'converted_from_avif' => false,
                'webp_convert_to_jpg' => $webpConvert,
                'avif_convert_to_jpg' => $webpConvert,
                'image_type' => $imageType];
            $needsWork = $newW !== $dispW || $newH !== $dispH
                || $targetExt !== $wantExt || $convertToJpeg;
            if (!$eff['explicit']) {
                // Server cap only: GIF (animation), APNG and CMYK
                // JPEG are never touched, exactly like admin uploads.
                if ((int)$imgInfo[2] === 1
                    || ((int)$imgInfo[2] === 3 && str_contains($data, 'acTL'))
                    || ((int)$imgInfo[2] === 2
                        && (int)($imgInfo['channels'] ?? 3) === 4)) {
                    $needsWork = false;
                }
            }
            if ($needsWork && !$convertToJpeg
                && (($typeExt === 'webp'
                        && (!function_exists('imagecreatefromwebp')
                            || !function_exists('imagewebp')))
                    || ($typeExt === 'avif'
                        && (!function_exists('imagecreatefromavif')
                            || !function_exists('imageavif'))))) {
                // Keep mode without GD support for the format: the
                // original is stored unchanged (never refused, never
                // converted behind the admin's back).
                $needsWork = false;
                $resizeInfo['resize_note'] = 'GD ' . $srcModern
                    . ' support not available; original ' . $srcModern
                    . ' stored unchanged';
            }
            if ($needsWork && extension_loaded('gd')) {
                $src = @imagecreatefromstring($data);
                if ($src === false) {
                    return ['ok' => false, 'error' => 'Uploaded file is not a readable image'];
                }
                if ($orientation !== 1) {
                    $src = self::applyExifOrientation($src, $orientation);
                    if ($src === false) {
                        return ['ok' => false, 'error' => 'Uploaded file is not a readable image'];
                    }
                }
                $dst = imagecreatetruecolor($newW, $newH);
                if (in_array($targetExt, ['png', 'gif', 'webp', 'avif'], true)) {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    $clear = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                    imagefilledrectangle($dst, 0, 0, $newW, $newH, $clear);
                } else {
                    $white = imagecolorallocate($dst, 255, 255, 255);
                    imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);
                }
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $dispW, $dispH);
                ob_start();
                $encoded = match ($targetExt) {
                    // Server-cap PNG resize is lossless like admin;
                    // an explicit client format change keeps the old
                    // quality-derived compression level.
                    'png' => imagepng($dst, null,
                        $eff['explicit'] ? (int)round((100 - $quality) / 10) : 6),
                    'gif' => imagegif($dst),
                    'webp' => function_exists('imagewebp')
                        ? imagewebp($dst, null, $quality) : false,
                    'avif' => function_exists('imageavif')
                        ? imageavif($dst, null, $quality) : false,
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
                    if ($convertToJpeg) {
                        $resizeInfo['converted_from_webp'] = $typeExt === 'webp';
                        $resizeInfo['converted_from_avif'] = $typeExt === 'avif';
                    }
                } elseif ($convertToJpeg) {
                    return ['ok' => false, 'error' => $srcModern . ' image could not be converted to JPG on this server (GD ' . $srcModern . ' support required) — nothing was stored. Convert it to JPG first, then upload.'];
                } else {
                    $resizeInfo['resize_note'] = 'GD could not encode ' . $targetExt
                        . '; original stored unchanged';
                }
            } elseif ($needsWork && $convertToJpeg) {
                return ['ok' => false, 'error' => $srcModern . ' image could not be converted to JPG on this server (GD ' . $srcModern . ' support required) — nothing was stored. Convert it to JPG first, then upload.'];
            } elseif ($needsWork) {
                $resizeInfo['resize_note'] = 'GD extension not available; original stored unchanged';
            }
        }
        // Resize fully off (or the block above did not convert) with
        // the convert setting on: a WebP still becomes a JPG,
        // transparency flattened on white, at the effective
        // quality/limits when there are any. In keep mode this block
        // never runs and the WebP bytes are stored as uploaded.
        if ($convertToJpeg && empty($resizeInfo['converted_from_webp'])
            && empty($resizeInfo['converted_from_avif'])) {
            $conv = self::webpToJpeg($data, $eff['quality'] ?? 90,
                $eff['max_width'] ?? 0, $eff['max_height'] ?? 0);
            if ($conv === null) {
                return ['ok' => false, 'error' => $srcModern . ' image could not be converted to JPG on this server (GD ' . $srcModern . ' support required) — nothing was stored. Convert it to JPG first, then upload.'];
            }
            [$data, $convW, $convH] = $conv;
            $name = pathinfo($name, PATHINFO_FILENAME) . '.jpg';
            $resizeInfo['converted_from_webp'] = $typeExt === 'webp';
            $resizeInfo['converted_from_avif'] = $typeExt === 'avif';
            $resizeInfo['resized'] = $convW !== (int)$imgInfo[0]
                || $convH !== (int)$imgInfo[1];
            $resizeInfo['format'] = 'jpg';
            $resizeInfo['width'] = $convW;
            $resizeInfo['height'] = $convH;
        }
        if (!defined('DIR_FS_CATALOG')) {
            return ['ok' => false, 'error' => 'DIR_FS_CATALOG is not defined'];
        }
        // Optional allowlisted subfolder (category/manufacturer images
        // live in categories/ and manufacturers/ and filenames there
        // are SHARED across rows — never silently overwrite one).
        $subdir = trim(str_replace('\\', '/', (string)($body['subdir'] ?? '')), '/');
        if ($subdir !== '' && !in_array($subdir,
                ['categories', 'manufacturers', 'attributes'], true)) {
            return ['ok' => false, 'error' => 'subdir must be categories, manufacturers or attributes'];
        }
        $dir = rtrim(DIR_FS_CATALOG, '/\\') . '/images/'
            . ($subdir !== '' ? $subdir . '/' : '');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return ['ok' => false, 'error' => 'Images folder does not exist and could not be created'];
        }
        if (is_file($dir . $name)
            && (empty($body['overwrite']) || $webpNamedOrBytes)) {
            // Distinct name instead of clobbering a possibly shared file.
            $stem = pathinfo($name, PATHINFO_FILENAME);
            $ext2 = pathinfo($name, PATHINFO_EXTENSION);
            $n = 2;
            while (is_file($dir . $stem . '-' . $n . '.' . $ext2)) $n++;
            $name = $stem . '-' . $n . '.' . $ext2;
        }
        $replacedExisting = is_file($dir . $name);
        if (@file_put_contents($dir . $name, $data) === false) {
            return ['ok' => false, 'error' => 'Could not write the image file (check folder permissions)'];
        }
        @chmod($dir . $name, 0644);
        $productId = (int)($body['product_id'] ?? 0);
        $relPath = ($subdir !== '' ? $subdir . '/' : '') . $name;
        if ($productId > 0) {
            $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET products_image='"
                . zen_db_input($relPath) . "', products_last_modified=NOW() WHERE products_id=$productId");
            $this->clearDbCache();
        }
        $categoryId = (int)($body['category_id'] ?? 0);
        if ($categoryId > 0) {
            $this->updateFiltered(TABLE_CATEGORIES, "categories_id=$categoryId",
                ['categories_image' => $relPath, 'last_modified' => date('Y-m-d H:i:s')]);
            $this->clearDbCache();
        }
        $manufacturerId = (int)($body['manufacturer_id'] ?? 0);
        if ($manufacturerId > 0) {
            $this->updateFiltered(TABLE_MANUFACTURERS, "manufacturers_id=$manufacturerId",
                ['manufacturers_image' => $relPath]);
            $this->clearDbCache();
        }
        $attributeId = (int)($body['attribute_id'] ?? 0);
        if ($attributeId > 0) {
            $attrs = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
            if ($this->columnExists($attrs, 'attributes_image')) {
                $this->updateFiltered($attrs, "products_attributes_id=$attributeId",
                    ['attributes_image' => $relPath]);
                $this->clearDbCache();
            }
        }
        $this->log('upload_media', $relPath
            . (!empty($resizeInfo['converted_from_webp']) ? ' (converted from WebP to JPG)'
                : (!empty($resizeInfo['converted_from_avif']) ? ' (converted from AVIF to JPG)' : ''))
            . ($replacedExisting ? ' (replaced existing file)' : '')
            . ($productId > 0 ? " -> product $productId" : '')
            . ($categoryId > 0 ? " -> category $categoryId" : ''));
        $this->invalidateImageDiagCache();
        return ['ok' => true, 'path' => $relPath, 'replaced_existing' => $replacedExisting]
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
        $addInfo = @getimagesizefromstring($data);
        if ($addInfo === false) {
            return ['ok' => false, 'error' => 'Uploaded file is not a readable image'];
        }
        // Additional images must share the main image's extension to be
        // picked up by filename-matching. The app converts on resize; if
        // the bytes are another format, say so instead of storing a dud.
        $srcName = basename(str_replace('\\', '/', (string)($body['filename'] ?? '')));
        $srcExt = strtolower(pathinfo($srcName, PATHINFO_EXTENSION));
        if ($srcExt === 'jpeg') $srcExt = 'jpg';
        $mainExt = $parts['ext'] === 'jpeg' ? 'jpg' : $parts['ext'];
        // WebP additional images (v3.5.4): filename-matching means an
        // additional image must share the main picture's extension.
        // Keep mode (default): a WebP additional image is stored as
        // .webp beside a WebP main picture; beside any other main
        // picture it cannot both stay WebP and show in the gallery,
        // so it is refused with the fix named. Convert mode: it
        // converts to JPG when the main picture is JPG (pre-v3.5.4
        // behaviour); beside a WebP/other main picture the converted
        // JPG would not show, so that is refused too. A .webp name
        // over non-WebP bytes in keep mode follows the true bytes.
        $convertedFromWebp = false;
        $convertedFromAvif = false;
        $keepWebp = false;
        $keepAvif = false;
        // Explicit convert_webp_to_jpg / convert_avif_to_jpg in the
        // body wins over the store setting; absent = store setting
        // (default keep). AVIF follows the WebP rule exactly.
        $webpConvert = $this->webpConvertForRequest($body);
        $addType0 = (int)$addInfo[2];
        $modernExt = $addType0 === 18 ? 'webp'
            : ($addType0 === 19 ? 'avif' : '');
        $modernName = $modernExt === 'avif' ? 'AVIF' : 'WebP';
        if ($modernExt !== '' || $srcExt === 'webp' || $srcExt === 'avif') {
            if ($webpConvert && $modernExt !== '') {
                if ($mainExt !== 'jpg') {
                    return ['ok' => false, 'error' => "This product's main picture is .$mainExt, so a $modernName additional image converted to JPG would not show in the gallery. Re-upload the main picture first (with Convert WebP/AVIF to JPG on, a $modernName main picture becomes JPG), then add additional images."];
                }
                $effAdd = $this->effectiveImageResize(
                    $body + ['_convert_to_jpeg' => true], 'products');
                $conv = self::webpToJpeg($data, $effAdd['quality'] ?? 90,
                    $effAdd['max_width'] ?? 0, $effAdd['max_height'] ?? 0);
                if ($conv === null) {
                    return ['ok' => false, 'error' => "$modernName image could not be converted to JPG on this server (GD $modernName support required) — nothing was stored. Convert it to JPG first, then upload."];
                }
                $data = $conv[0];
                $srcExt = 'jpg';
                $convertedFromWebp = $modernExt === 'webp';
                $convertedFromAvif = $modernExt === 'avif';
            } elseif ($modernExt !== '') {
                if ($mainExt !== $modernExt) {
                    return ['ok' => false, 'error' => "This product's main picture is .$mainExt, so a $modernName additional image kept as $modernName would not show in the gallery (additional images must match the main picture type). Convert this image to .$mainExt first, re-upload the main picture as $modernName, or turn on Convert WebP/AVIF to JPG in Tools > zenX Store Manager > Overview > Image uploads."];
                }
                $keepWebp = $modernExt === 'webp';
                $keepAvif = $modernExt === 'avif';
                $srcExt = $modernExt;
            } else {
                // .webp/.avif name, other bytes: trust the bytes.
                $srcExt = [1 => 'gif', 2 => 'jpg', 3 => 'png'][$addType0] ?? $srcExt;
            }
        }
        if ($srcExt !== '' && $srcExt !== $mainExt) {
            return ['ok' => false, 'error' => "Additional images must match the main picture type (.$mainExt) — this file is .$srcExt. Turn on auto-resize format conversion or convert it first."];
        }
        // Products per-type cap (v3.5.3), same precedence as
        // upload_media: a client resize can only shrink further,
        // server_resize:"off" (desktop auto-resize off) caps
        // nothing, GIF/APNG/CMYK and within-limits files are stored
        // byte-for-byte. A converted WebP was already capped above;
        // a kept WebP resizes here in WebP format (imagewebp at the
        // products quality) only when over the cap.
        $addResized = false;
        $addW = (int)$addInfo[0];
        $addH = (int)$addInfo[1];
        if (!$convertedFromWebp && !$convertedFromAvif) {
            $effAdd = $this->effectiveImageResize($body, 'products');
            $addType = (int)$addInfo[2];
            if ($effAdd !== null && ($addType === 2 || $addType === 3
                    || ($keepWebp && $addType === 18)
                    || ($keepAvif && $addType === 19))
                && !($addType === 3 && str_contains($data, 'acTL'))
                && !($addType === 2 && (int)($addInfo['channels'] ?? 3) === 4)) {
                $orientation = $addType === 2
                    ? self::exifOrientationFromBytes($data) : 1;
                $swap = $orientation >= 5 && $orientation <= 8;
                [$dispW, $dispH] = $swap ? [$addH, $addW] : [$addW, $addH];
                [$newW, $newH] = self::resizeDimensions($dispW, $dispH,
                    $effAdd['max_width'], $effAdd['max_height']);
                if (($newW !== $dispW || $newH !== $dispH)
                    && extension_loaded('gd')) {
                    $src = @imagecreatefromstring($data);
                    if ($src !== false && $orientation !== 1) {
                        $src = self::applyExifOrientation($src, $orientation);
                    }
                    if ($src !== false) {
                        $dst = imagecreatetruecolor($newW, $newH);
                        if ($addType === 3 || $addType === 18 || $addType === 19) {
                            imagealphablending($dst, false);
                            imagesavealpha($dst, true);
                            $clear = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                            imagefilledrectangle($dst, 0, 0, $newW, $newH, $clear);
                        } else {
                            $white = imagecolorallocate($dst, 255, 255, 255);
                            imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);
                        }
                        imagecopyresampled($dst, $src, 0, 0, 0, 0,
                            $newW, $newH, $dispW, $dispH);
                        ob_start();
                        $encoded = $addType === 3
                            ? imagepng($dst, null, 6)
                            : ($addType === 18
                                ? (function_exists('imagewebp')
                                    ? imagewebp($dst, null, $effAdd['quality'])
                                    : false)
                                : ($addType === 19
                                    ? (function_exists('imageavif')
                                        ? imageavif($dst, null, $effAdd['quality'])
                                        : false)
                                    : imagejpeg($dst, null, $effAdd['quality'])));
                        $out = ob_get_clean();
                        unset($src, $dst);
                        if ($encoded && is_string($out) && $out !== '') {
                            $data = $out;
                            $addResized = true;
                            $addW = $newW;
                            $addH = $newH;
                        }
                    }
                } else {
                    $addW = $dispW;
                    $addH = $dispH;
                }
            }
        } else {
            $convInfo = @getimagesizefromstring($data);
            if ($convInfo !== false) {
                $addW = (int)$convInfo[0];
                $addH = (int)$convInfo[1];
                $addResized = $addW !== (int)$addInfo[0]
                    || $addH !== (int)$addInfo[1];
            }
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
        $this->log('additional_image_upload', $parts['dir'] . $name
            . ($convertedFromWebp ? ' (converted from WebP to JPG)'
                : ($convertedFromAvif ? ' (converted from AVIF to JPG)'
                : ($keepWebp ? ' (WebP kept)'
                : ($keepAvif ? ' (AVIF kept)' : ''))))
            . " -> product $productId");
        $this->invalidateImageDiagCache();
        return ['ok' => true, 'converted_from_webp' => $convertedFromWebp,
            'converted_from_avif' => $convertedFromAvif,
            'webp_convert_to_jpg' => $webpConvert,
            'avif_convert_to_jpg' => $webpConvert,
            'format' => $mainExt,
            'resized' => $addResized, 'width' => $addW, 'height' => $addH,
            'image_type' => 'products',
            'item' => $this->additionalImageItem($parts, $name)]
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
        $this->invalidateImageDiagCache();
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
                // Accept both app keys and raw orders_products_attributes
                // column names, and carry EVERY attribute column through
                // (weight, free flag, discounted, base-included, onetime)
                // instead of resetting them to defaults on every edit.
                $aPrice = (float)($at['price'] ?? $at['options_values_price'] ?? 0);
                $prefix = in_array((string)($at['prefix'] ?? $at['price_prefix'] ?? '+'), ['+', '-'], true)
                    ? (string)($at['prefix'] ?? $at['price_prefix'] ?? '+') : '+';
                $final += $prefix === '-' ? -$aPrice : $aPrice;
                $wPrefix = in_array((string)($at['weight_prefix']
                    ?? $at['products_attributes_weight_prefix'] ?? '+'), ['+', '-'], true)
                    ? (string)($at['weight_prefix']
                        ?? $at['products_attributes_weight_prefix'] ?? '+') : '+';
                $aOnetime = round(max(0.0, (float)($at['onetime']
                    ?? $at['attributes_price_onetime'] ?? 0)), 2);
                $attrs[] = [
                    'name' => substr(trim((string)($at['name'] ?? $at['option']
                        ?? $at['products_options'] ?? '')), 0, 255),
                    'value' => substr(trim((string)($at['value']
                        ?? $at['products_options_values']
                        ?? $at['products_options_value'] ?? '')), 0, 255),
                    'price' => $aPrice, 'prefix' => $prefix,
                    'onetime' => $aOnetime,
                    'product_attribute_is_free' => (int)($at['product_attribute_is_free'] ?? 0),
                    'weight' => (float)($at['weight']
                        ?? $at['products_attributes_weight'] ?? 0),
                    'weight_prefix' => $wPrefix,
                    'attributes_discounted' => (int)($at['attributes_discounted'] ?? 1),
                    'attributes_price_base_included' => (int)($at['attributes_price_base_included'] ?? 1),
                    'attributes_price_onetime' => $aOnetime,
                    'products_prid' => (string)($at['products_prid'] ?? $pid),
                ];
            }
            $final = max(0.0, round($final, 4));
            $subtotal += $final * $qty + $onetime;
            $taxTotal += $final * $qty * $tax / 100;
            $out[] = ['products_id' => $pid, 'name' => substr($name, 0, 255),
                'model' => substr($model, 0, 64), 'price' => $price,
                'final_price' => $final, 'quantity' => $qty, 'tax' => $tax,
                'orders_products_id' => (int)($it['orders_products_id'] ?? 0),
                'onetime_charges' => $onetime,
                'products_prid' => (string)($it['products_prid'] ?? $pid),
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
        $opd = $this->tbl('TABLE_ORDERS_PRODUCTS_DOWNLOAD', 'orders_products_download');
        $ot = $this->tbl('TABLE_ORDERS_TOTAL', 'orders_total');
        // Capture existing lines + download entitlements BEFORE deleting:
        // downloads are remapped to the new line ids (exact old line id
        // first, then product + occurrence; removed lines drop theirs),
        // and custom/extra line columns carry over.
        $oldLines = []; $oldDownloads = [];
        if ($this->tableExists($op)) {
            $r = $this->execNoCache("SELECT * FROM $op WHERE orders_id=$orderId ORDER BY orders_products_id");
            while (!$r->EOF) { $oldLines[] = $r->fields; $r->MoveNext(); }
        }
        if ($this->tableExists($opd) && $this->columnExists($opd, 'orders_id')) {
            $r = $this->execNoCache("SELECT * FROM $opd WHERE orders_id=$orderId");
            while (!$r->EOF) { $oldDownloads[] = $r->fields; $r->MoveNext(); }
        }
        if ($this->tableExists($opa) && $this->columnExists($opa, 'orders_id')) {
            $db->Execute("DELETE FROM $opa WHERE orders_id=$orderId");
        }
        if ($this->tableExists($op)) $db->Execute("DELETE FROM $op WHERE orders_id=$orderId");
        if ($this->tableExists($ot)) $db->Execute("DELETE FROM $ot WHERE orders_id=$orderId");
        if ($oldDownloads !== [] && $this->tableExists($opd)
            && $this->columnExists($opd, 'orders_id')) {
            $db->Execute("DELETE FROM $opd WHERE orders_id=$orderId");
        }
        $oldByOpId = []; $oldByProduct = [];
        foreach ($oldLines as $ol) {
            $oldByOpId[(int)$ol['orders_products_id']] = $ol;
            $oldByProduct[(int)$ol['products_id']][] = $ol;
        }
        $usedOld = [];
        foreach ($lines as $line) {
            $old = null;
            if (($line['orders_products_id'] ?? 0) > 0
                && isset($oldByOpId[$line['orders_products_id']])
                && !isset($usedOld[$line['orders_products_id']])) {
                $old = $oldByOpId[$line['orders_products_id']];
            } else {
                foreach ($oldByProduct[$line['products_id']] ?? [] as $cand) {
                    if (!isset($usedOld[(int)$cand['orders_products_id']])) { $old = $cand; break; }
                }
            }
            if ($old !== null) $usedOld[(int)$old['orders_products_id']] = true;
            $rowData = [];
            if ($old !== null) {
                foreach ($old as $k => $v) {
                    if ($k === 'orders_products_id') continue;
                    $rowData[$k] = $v;
                }
            }
            $opId = $this->insertFiltered($op, array_merge($rowData, [
                'orders_id' => $orderId,
                'products_id' => $line['products_id'],
                'products_model' => $line['model'],
                'products_name' => $line['name'],
                'products_price' => $line['price'],
                'final_price' => $line['final_price'],
                'products_tax' => $line['tax'],
                'products_quantity' => $line['quantity'],
                'products_prid' => (string)($line['products_prid'] ?? $line['products_id']),
                'onetime_charges' => ($line['onetime_charges'] ?? 0) != 0
                    ? $line['onetime_charges']
                    : (float)($old['onetime_charges'] ?? 0),
            ]));
            if ($this->tableExists($opa)) {
                foreach ($line['attributes'] as $at) {
                    $this->insertFiltered($opa, [
                        'orders_id' => $orderId,
                        'orders_products_id' => $opId,
                        'products_options' => $at['name'],
                        'products_options_values' => $at['value'],
                        'options_values_price' => $at['price'],
                        'price_prefix' => $at['prefix'],
                        'product_attribute_is_free' => $at['product_attribute_is_free'] ?? 0,
                        'products_attributes_weight' => $at['weight'] ?? 0,
                        'products_attributes_weight_prefix' => $at['weight_prefix'] ?? '+',
                        'attributes_discounted' => $at['attributes_discounted'] ?? 1,
                        'attributes_price_base_included' => $at['attributes_price_base_included'] ?? 1,
                        'attributes_price_onetime' => $at['attributes_price_onetime'] ?? $at['onetime'] ?? 0,
                        'products_prid' => (string)($at['products_prid'] ?? $line['products_id']),
                    ]);
                }
            }
            if ($old !== null && $this->tableExists($opd)) {
                foreach ($oldDownloads as $dl) {
                    if ((int)($dl['orders_products_id'] ?? 0)
                        !== (int)$old['orders_products_id']) continue;
                    $dlData = $dl;
                    unset($dlData['orders_products_download_id']);
                    $dlData['orders_id'] = $orderId;
                    $dlData['orders_products_id'] = $opId;
                    $this->insertFiltered($opd, $dlData);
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

    private function linkOptionValue(int $valueId, int $optionId, bool $replace = false): void
    {
        global $db;
        $opts = $this->tbl('TABLE_PRODUCTS_OPTIONS', 'products_options');
        if ($optionId <= 0 || !$this->tableExists($opts)
            || !$this->exists($opts, 'products_options_id', $optionId)) {
            throw new InvalidArgumentException(
                "Option $optionId not found — pick the option this value belongs to");
        }
        $link = $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES_TO_PRODUCTS_OPTIONS',
            'products_options_values_to_products_options');
        if (!$this->tableExists($link)) return;
        if ($replace) {
            $db->Execute("DELETE FROM $link WHERE products_options_values_id=$valueId");
        }
        $exists = $db->Execute("SELECT products_options_id FROM $link"
            . " WHERE products_options_id=$optionId"
            . " AND products_options_values_id=$valueId LIMIT 1");
        if ($exists->EOF) {
            $db->Execute("INSERT INTO $link"
                . " (products_options_id, products_options_values_id)"
                . " VALUES ($optionId, $valueId)");
        }
    }

    /** Next id for option/value tables (ids shared across languages, not auto-increment). */
    /** Validate/resolve an option type (id or exact name) or throw. */
    private function resolveOptionType($typeVal): int
    {
        global $db;
        if (!is_numeric($typeVal)) {
            $types = $this->tbl('TABLE_PRODUCTS_OPTIONS_TYPES', 'products_options_types');
            $found = null;
            if ($this->tableExists($types)) {
                $tr = $db->Execute("SELECT products_options_types_id AS id FROM $types"
                    . " WHERE products_options_types_name='"
                    . zen_db_input(trim((string)$typeVal)) . "' LIMIT 1");
                if (!$tr->EOF) $found = (int)$tr->fields['id'];
            }
            if ($found === null) {
                throw new InvalidArgumentException(
                    "Unknown option type '" . trim((string)$typeVal) . "'");
            }
            $typeVal = $found;
        }
        $typeVal = (int)$typeVal;
        $types = $this->tbl('TABLE_PRODUCTS_OPTIONS_TYPES', 'products_options_types');
        if ($this->tableExists($types)
            && !$this->exists($types, 'products_options_types_id', $typeVal)) {
            throw new InvalidArgumentException("Option type $typeVal does not exist");
        }
        if (!$this->tableExists($types) && ($typeVal < 0 || $typeVal > 5)) {
            throw new InvalidArgumentException('Option type must be 0-5');
        }
        return $typeVal;
    }

    private function sendOrderNotify(int $orderId, int $statusId, string $comments): array
    {
        global $db;
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $r = $db->Execute("SELECT customers_name, customers_email_address, order_total, currency"
            . " FROM $orders WHERE orders_id=$orderId LIMIT 1");
        if ($r->EOF) return [false, "Order $orderId not found"];
        $to = trim((string)($r->fields['customers_email_address'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return [false, 'Customer has no valid email address on the order'];
        }
        $statusName = $this->orderStatusName($statusId);
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Store';
        $subject = "Order #$orderId update" . ($statusName !== '' ? ": $statusName" : '');
        $body = 'Hello ' . trim((string)($r->fields['customers_name'] ?? '')) . ",\n\n"
            . "Your order #$orderId"
            . ($statusName !== '' ? " is now: $statusName." : ' has been updated.')
            . "\nOrder total: " . number_format((float)($r->fields['order_total'] ?? 0), 2)
            . ' ' . (string)($r->fields['currency'] ?? '') . '.'
            . ($comments !== '' ? "\n\n$comments" : '')
            . "\n\nThank you for shopping with $store.";
        try {
            [$sent, $via] = $this->sendEmail($to, $subject, $body,
                (string)($r->fields['customers_name'] ?? ''));
        } catch (Throwable $e) {
            return [false, $e->getMessage()];
        }
        $this->log('order_notify', "order $orderId to $to via $via"
            . ($sent ? '' : ' FAILED'));
        return [$sent, $sent ? null : 'Mail send failed'];
    }


    /**
     * Is this a quote (no sale yet)? Quote orders must not decrement
     * shelf stock or record a payment. Detected from the payment
     * method / status name the app sends ("Quote Only ..."), so it
     * works on stores whose quote status id differs.
     */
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
        $this->orderCoreAdjust($orderId, array_intersect_key($body,
            array_flip(['coupon_amount', 'tax_override', 'coupon_code', 'discount_amount'])));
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
        $coreAdjust = $this->orderCoreAdjust($id, $body);
        if ($coreAdjust !== []) $result += $coreAdjust;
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
        // The app told users first name + email was enough, then this
        // rejected the missing lastname. Split a full name typed in the
        // first-name box; a genuine single name is accepted as-is.
        if ($lastname === '' && preg_match('/^(.*\S)\s+(\S+)$/', $firstname, $m)) {
            $firstname = $m[1]; $lastname = $m[2];
        }
        if ($firstname === '') {
            throw new InvalidArgumentException('Customer first name is required');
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

    public static function backupScopeTables(string $scope, array $allTables, string $dbPrefix = ''): ?array
    {
        $scope = strtolower(trim($scope));
        if (in_array($scope, ['db', 'full', 'all', ''], true)) return array_values($allTables);
        if ($scope === 'tables') return null; // caller supplies the list
        $catalogPrefixes = ['products', 'categories', 'manufacturers', 'meta_tags',
            'specials', 'featured', 'salemaker', 'coupons', 'reviews',
            'product_types', 'tax_', 'zones', 'geo_zones', 'countries',
            'currencies', 'languages', 'configuration', 'ezpages', 'banners'];
        $orderPrefixes = ['orders', 'customers', 'address_book', 'coupon_redeem',
            'group_pricing', 'customers_basket', 'whos_online'];
        $prefixes = $scope === 'catalog' ? $catalogPrefixes
            : ($scope === 'orders' ? $orderPrefixes : null);
        if ($prefixes === null) return null;
        $out = [];
        foreach ($allTables as $t) {
            $bare = $dbPrefix !== '' && str_starts_with($t, $dbPrefix)
                ? substr($t, strlen($dbPrefix)) : $t;
            foreach ($prefixes as $pre) {
                if ($bare === $pre || str_starts_with($bare, $pre . '_')
                    || str_starts_with($bare, $pre)) { $out[] = $t; break; }
            }
        }
        return $out;
    }

    /** Generate a SQL dump file. Returns [file, size, tables[]]. */
    /** Generate a SQL dump file. Returns [file, size, tables[]]. */
    private function makeBackup(string $scope, array $requestedTables, string $prefix): array
    {
        global $db;
        @set_time_limit(0);
        $all = $this->allTables();
        if (in_array($scope, ['catalog', 'orders'], true)) {
            $tables = self::backupScopeTables($scope, $all, DB_PREFIX) ?? [];
            if ($tables === []) {
                throw new InvalidArgumentException("No $scope tables found to back up");
            }
        } elseif ($scope === 'tables') {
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
        $scope = strtolower(trim((string)($body['scope'] ?? 'full')));
        if ($scope === '') $scope = 'full';
        if (!in_array($scope, ['full', 'catalog', 'orders', 'db', 'tables'], true)) {
            return ['ok' => false,
                'error' => 'scope must be "full", "catalog", "orders" or "tables"'];
        }
        $requested = is_array($body['tables'] ?? null) ? $body['tables'] : [];
        [$file, $size, $tables, $dir] = $this->makeBackup($scope, $requested, 'zenx-sm-backup-');
        $this->log('tools_backup', "$scope backup $file (" . count($tables) . " tables, $size bytes)");
        return ['ok' => true, 'file' => $file, 'filename' => $file, 'scope' => $scope,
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
        $b64 = base64_encode($content);
        // filename/base64 aliases: the desktop read those names while the
        // plugin sent file/content_base64, so downloads saved empty files.
        return ['ok' => true, 'file' => $base, 'filename' => $base, 'size' => $size,
            'content_base64' => $b64, 'base64' => $b64];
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
                    ['hourly', 'daily', 'weekly', 'monthly'], true)) {
                return ['ok' => false,
                    'error' => 'frequency must be hourly, daily, weekly or monthly'];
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
            $interval = ['hourly' => 3600, 'daily' => 86400,
                'weekly' => 604800, 'monthly' => 2592000]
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
                'gd_webp' => function_exists('imagecreatefromwebp'),
                'gd_avif' => function_exists('imagecreatefromavif')
                    && function_exists('imageavif'),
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
                    [DB_PREFIX . 'zenx_remote_check_settings', 'zenx_remote_check_settings', DB_PREFIX . 'zenx_check_composer_settings', 'zenx_check_composer_settings']),
                'melio_payouts' => $this->anyTableExists(
                    [DB_PREFIX . 'zenx_melio_settings', 'zenx_melio_settings']),
                'recurring_bills' => $this->anyTableExists(
                    [DB_PREFIX . 'zenx_recurring_bills', 'zenx_recurring_bills']),
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Image diagnostics (eMagicOne Store Diagnostics parity)
    // Read-only scan: product/category/manufacturer image existence +
    // unused (orphan) files under images/. Built for ~55k products:
    // every table is read in id-cursor chunks, the detail is cached
    // server-side as JSON, and callers get summary + one page at a
    // time — never one giant payload. Delete re-checks references
    // fresh at delete time and refuses anything referenced, shared,
    // a _MED/_LRG variant or an additional image of a referenced base.
    // ------------------------------------------------------------------

    private const IMG_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'avif'];
    private const IMG_CHUNK = 2000;

    /** Normalize a DB image value to a path relative to images/.
     *  '' = blank (no image), null = unusable (traversal/absolute). */
    private function normalizeImageRel($value): ?string
    {
        $v = trim(str_replace('\\', '/', (string)($value ?? '')));
        if ($v === '') return '';
        if (preg_match('#^https?://#i', $v)) return $v; // external, caller flags it
        $v = ltrim($v, '/');
        if (stripos($v, 'images/') === 0) $v = substr($v, 7);
        $parts = [];
        foreach (explode('/', $v) as $seg) {
            if ($seg === '' || $seg === '.') continue;
            if ($seg === '..') return null;
            $parts[] = $seg;
        }
        return implode('/', $parts);
    }

    private function isPlaceholderImage(string $rel): bool
    {
        $base = strtolower(basename($rel));
        $stem = strtolower(pathinfo($base, PATHINFO_FILENAME));
        if (in_array($stem, ['no_image', 'noimage', 'no_picture', 'nopicture',
            'placeholder', 'blank', 'pixel_trans', 'transparent',
            'coming_soon', 'image_coming_soon', 'default_image'], true)) return true;
        if (str_starts_with($stem, 'placeholder')) return true;
        foreach (['PRODUCTS_IMAGE_NO_IMAGE', 'IMAGE_NO_IMAGE'] as $const) {
            if (defined($const) && strtolower(basename((string)constant($const))) === $base) return true;
        }
        return false;
    }

    /** Referenced-image sets from products/categories/manufacturers
     *  (+ banners when present — a banner picture is never "unused").
     *  Chunked by id cursor so 55k products never load in one query. */
    private function referencedImageSets(): array
    {
        global $db;
        $paths = [];      // lower rel path => reference count
        $basenames = [];  // lower basename => true (shared-filename guard)
        $stemsByDir = []; // lower dir => [lower stem => true]
        $add = function (?string $rel) use (&$paths, &$basenames, &$stemsByDir): void {
            if ($rel === null || $rel === '' || preg_match('#^https?://#i', $rel)) return;
            $lower = strtolower($rel);
            $paths[$lower] = ($paths[$lower] ?? 0) + 1;
            $basenames[strtolower(basename($rel))] = true;
            $dir = strtolower(trim(str_replace('\\', '/', dirname($rel)), './'));
            $stemsByDir[$dir][strtolower(pathinfo($rel, PATHINFO_FILENAME))] = true;
        };
        $sources = [
            [TABLE_PRODUCTS, 'products_id', 'products_image'],
            [TABLE_CATEGORIES, 'categories_id', 'categories_image'],
            [TABLE_MANUFACTURERS, 'manufacturers_id', 'manufacturers_image'],
        ];
        $banners = $this->tbl('TABLE_BANNERS', 'banners');
        if ($this->tableExists($banners) && $this->columnExists($banners, 'banners_image')) {
            $sources[] = [$banners, 'banners_id', 'banners_image'];
        }
        foreach ($sources as [$table, $idCol, $imgCol]) {
            if (!$this->columnExists($table, $imgCol)) continue;
            $cursor = 0;
            do {
                $r = $db->Execute("SELECT $idCol AS id, COALESCE($imgCol,'') AS image FROM $table"
                    . " WHERE $idCol > $cursor ORDER BY $idCol LIMIT " . self::IMG_CHUNK);
                $n = 0;
                while (!$r->EOF) {
                    $cursor = (int)$r->fields['id'];
                    $add($this->normalizeImageRel($r->fields['image']));
                    $n++;
                    $r->MoveNext();
                }
            } while ($n === self::IMG_CHUNK);
        }
        return ['paths' => $paths, 'basenames' => $basenames, 'stems_by_dir' => $stemsByDir];
    }

    /** Why a file under images/ is protected from the unused list, or
     *  null when it is genuinely unreferenced. $forDelete additionally
     *  refuses a shared basename (same filename referenced elsewhere):
     *  category pictures are shared across categories, so a filename
     *  that is referenced anywhere is never deleted. */
    private function imageProtectionReason(string $rel, array $refs, bool $forDelete): ?string
    {
        $lower = strtolower($rel);
        if (isset($refs['paths'][$lower])) return 'referenced';
        if ($this->isPlaceholderImage($rel)) return 'placeholder';
        $dir = strtolower(trim(str_replace('\\', '/', dirname($rel)), './'));
        $stem = pathinfo($rel, PATHINFO_FILENAME);
        $stemLower = strtolower($stem);
        $med = strtolower(defined('IMAGE_SUFFIX_MEDIUM') ? IMAGE_SUFFIX_MEDIUM : '_MED');
        $lrg = strtolower(defined('IMAGE_SUFFIX_LARGE') ? IMAGE_SUFFIX_LARGE : '_LRG');
        foreach ([$med, $lrg] as $suffix) {
            if ($suffix !== '' && str_ends_with($stemLower, $suffix)
                && isset($refs['stems_by_dir'][$dir][substr($stemLower, 0, -strlen($suffix))])) {
                return 'size_variant';
            }
        }
        // Additional image: referenced base + '_' + anything, same folder.
        $pos = 0;
        while (($pos = strpos($stemLower, '_', $pos)) !== false) {
            if (isset($refs['stems_by_dir'][$dir][substr($stemLower, 0, $pos)])) {
                return 'additional_image';
            }
            $pos++;
        }
        if ($forDelete && isset($refs['basenames'][strtolower(basename($rel))])) {
            return 'shared_filename';
        }
        return null;
    }

    private function imageDiagCacheFile(): string
    {
        $root = $this->catalogRoot();
        $name = 'zenx_image_diagnostics_' . substr(sha1($root), 0, 8) . '.json';
        if (is_dir($root . '/cache') && is_writable($root . '/cache')) {
            return $root . '/cache/' . $name;
        }
        return rtrim(sys_get_temp_dir(), '/\\') . '/' . $name;
    }

    /** A 55k+ product / 80k+ file scan holds every row for the cache;
     *  the default 128M FPM limit fatals mid-scan (seen on staging at
     *  60k products). Raise it for this request only, never lower it. */
    private function raiseImageDiagMemory(): void
    {
        $cur = trim((string)ini_get('memory_limit'));
        if ($cur === '-1' || $cur === '') return;
        $bytes = (int)$cur;
        $unit = strtolower(substr($cur, -1));
        if ($unit === 'g') $bytes *= 1073741824;
        elseif ($unit === 'm') $bytes *= 1048576;
        elseif ($unit === 'k') $bytes *= 1024;
        if ($bytes > 0 && $bytes < 536870912) @ini_set('memory_limit', '512M');
    }

    /** Drop the cached scan: any picture change made through this
     *  plugin must show in diagnostics immediately, not at next rescan. */
    public function invalidateImageDiagCache(): void
    {
        @unlink($this->imageDiagCacheFile());
    }

    /** A cached scan is stale when it is over 2 minutes old, or when a
     *  product/category was modified after it ran. The modified check
     *  catches picture changes made OUTSIDE diagnostics (Edit Product,
     *  desktop/mobile) — HN-21001, 2026-12-25: picture changed three
     *  times in Edit Product, diagnostics kept showing the 09:53 scan's
     *  old missing path all evening. */
    private function imageDiagCacheStale(array $data): bool
    {
        global $db;
        $scanned = (int)($data['scanned_at'] ?? 0);
        if ($scanned <= 0 || time() - $scanned > 120) return true;
        try {
            $checks = [];
            if ($this->columnExists(TABLE_PRODUCTS, 'products_last_modified')) {
                $checks[] = "SELECT MAX(products_last_modified) AS m FROM " . TABLE_PRODUCTS;
            }
            if ($this->columnExists(TABLE_CATEGORIES, 'last_modified')) {
                $checks[] = "SELECT MAX(last_modified) AS m FROM " . TABLE_CATEGORIES;
            }
            foreach ($checks as $sql) {
                $r = $db->Execute($sql);
                if (!$r->EOF && !empty($r->fields['m'])
                    && strtotime((string)$r->fields['m']) > $scanned) return true;
            }
        } catch (Throwable $e) { /* age check above still applies */ }
        return false;
    }

    private function readImageDiagCache(): ?array
    {
        $this->raiseImageDiagMemory();
        $file = $this->imageDiagCacheFile();
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') return null;
        $data = json_decode($raw, true);
        return is_array($data) && isset($data['summary'], $data['scanned_at']) ? $data : null;
    }

    private function writeImageDiagCache(array $data): bool
    {
        $file = $this->imageDiagCacheFile();
        $tmp = $file . '.tmp' . getmypid();
        if (@file_put_contents($tmp, json_encode($data), LOCK_EX) === false) return false;
        if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
        return true;
    }

    /** Full scan. Chunked DB reads + iterative directory walk; the
     *  result is cached by the caller. Read-only: nothing is written
     *  except the cache file. */
    private function scanImages(): array
    {
        global $db;
        $started = microtime(true);
        @set_time_limit(300);
        $this->raiseImageDiagMemory();
        $imagesDir = $this->catalogRoot() . '/images';
        $refs = $this->referencedImageSets();

        // --- walk images/ (iterative; skip bmz_cache, symlinks, non-images)
        $files = [];            // lower rel => [rel, size, mtime]
        $additionalCounts = []; // dir|base|ext (lower) => count
        $med = strtolower(defined('IMAGE_SUFFIX_MEDIUM') ? IMAGE_SUFFIX_MEDIUM : '_MED');
        $lrg = strtolower(defined('IMAGE_SUFFIX_LARGE') ? IMAGE_SUFFIX_LARGE : '_LRG');
        $filesBytes = 0;
        $skippedSymlinks = 0;
        if (is_dir($imagesDir)) {
            $stack = [''];
            while ($stack !== []) {
                $relDir = array_pop($stack);
                $absDir = $imagesDir . ($relDir === '' ? '' : '/' . $relDir);
                foreach (scandir($absDir) ?: [] as $entry) {
                    if ($entry === '.' || $entry === '..') continue;
                    $rel = $relDir === '' ? $entry : $relDir . '/' . $entry;
                    $abs = $imagesDir . '/' . $rel;
                    if (is_link($abs)) { $skippedSymlinks++; continue; }
                    if (is_dir($abs)) {
                        if (strtolower($entry) !== 'bmz_cache') $stack[] = $rel;
                        continue;
                    }
                    $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
                    if (!in_array($ext, self::IMG_EXTS, true)) continue;
                    $size = (int)@filesize($abs);
                    $files[strtolower($rel)] = [$rel, $size, (int)@filemtime($abs)];
                    $filesBytes += $size;
                    // Register as an additional image of every base it
                    // could belong to (base_01, base_MED_01, ...), so a
                    // product's additional count is a map lookup, not a
                    // directory scan per product. _MED/_LRG themselves
                    // are size variants, never additionals.
                    $stemLower = strtolower(pathinfo($entry, PATHINFO_FILENAME));
                    $dirLower = strtolower($relDir);
                    $pos = 0;
                    while (($pos = strpos($stemLower, '_', $pos)) !== false) {
                        $suffix = '_' . substr($stemLower, $pos + 1);
                        if ($suffix !== $med && $suffix !== $lrg) {
                            $key = $dirLower . '|' . substr($stemLower, 0, $pos) . '|' . $ext;
                            $additionalCounts[$key] = ($additionalCounts[$key] ?? 0) + 1;
                        }
                        $pos++;
                    }
                }
            }
        }

        $classify = function (?string $rel) use ($files): array {
            if ($rel === '') return ['no_image', false, 0];
            if ($rel === null) return ['missing', false, 0];
            if (preg_match('#^https?://#i', $rel)) return ['external', true, 0];
            $hit = $files[strtolower($rel)] ?? null;
            return $hit !== null ? ['ok', true, $hit[1]] : ['missing', false, 0];
        };
        $additionalFor = function (?string $rel) use ($additionalCounts): int {
            if ($rel === null || $rel === '' || preg_match('#^https?://#i', $rel)) return 0;
            $dir = strtolower(trim(str_replace('\\', '/', dirname($rel)), './'));
            $key = $dir . '|' . strtolower(pathinfo($rel, PATHINFO_FILENAME))
                . '|' . strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            return $additionalCounts[$key] ?? 0;
        };

        $summary = ['products_total' => 0, 'products_ok' => 0, 'products_no_image' => 0,
            'products_missing' => 0, 'products_external' => 0,
            'categories_total' => 0, 'categories_ok' => 0, 'categories_no_image' => 0,
            'categories_missing' => 0,
            'manufacturers_total' => 0, 'manufacturers_ok' => 0,
            'manufacturers_no_image' => 0, 'manufacturers_missing' => 0,
            'files_total' => count($files), 'files_bytes' => $filesBytes,
            'unused_count' => 0, 'unused_bytes' => 0,
            'unused_deletable_count' => 0, 'unused_deletable_bytes' => 0,
            'protected_variant' => 0, 'protected_additional' => 0,
            'protected_placeholder' => 0, 'skipped_symlinks' => $skippedSymlinks];

        // --- products, id-cursor chunks
        $products = [];
        $cursor = 0;
        do {
            $r = $db->Execute("SELECT p.products_id AS id, COALESCE(p.products_model,'') AS model,"
                . " COALESCE(pd.products_name,'') AS name, p.products_status AS status,"
                . " COALESCE(p.products_image,'') AS image FROM " . TABLE_PRODUCTS . " p"
                . " LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd"
                . " ON pd.products_id=p.products_id AND pd.language_id=" . $this->languageId()
                . " WHERE p.products_id > $cursor ORDER BY p.products_id LIMIT " . self::IMG_CHUNK);
            $n = 0;
            while (!$r->EOF) {
                $f = $r->fields;
                $cursor = (int)$f['id'];
                $rel = $this->normalizeImageRel($f['image']);
                [$flag, $exists, $size] = $classify($rel);
                $products[] = ['type' => 'product', 'id' => (int)$f['id'],
                    'model' => (string)$f['model'], 'name' => (string)$f['name'],
                    'status' => (int)$f['status'],
                    'image' => $rel ?? (string)$f['image'],
                    'flag' => $flag, 'exists' => $exists, 'size' => $size,
                    'additional_count' => $additionalFor($rel)];
                $summary['products_total']++;
                $summary['products_' . $flag]++;
                $n++;
                $r->MoveNext();
            }
        } while ($n === self::IMG_CHUNK);

        // --- categories + manufacturers (shared filenames counted)
        $scanNamed = function (string $type, string $table, string $idCol, string $imgCol,
                               string $nameSql, string $statusSql) use ($db, $classify, $refs, &$summary): array {
            $rows = [];
            $cursor = 0;
            do {
                $r = $db->Execute("SELECT t.$idCol AS id, $nameSql AS name, $statusSql AS status,"
                    . " COALESCE(t.$imgCol,'') AS image FROM $table t"
                    . " WHERE t.$idCol > $cursor ORDER BY t.$idCol LIMIT " . self::IMG_CHUNK);
                $n = 0;
                while (!$r->EOF) {
                    $f = $r->fields;
                    $cursor = (int)$f['id'];
                    $rel = $this->normalizeImageRel($f['image']);
                    [$flag, $exists, $size] = $classify($rel);
                    if ($flag === 'external') $flag = 'ok';
                    $rows[] = ['type' => $type, 'id' => (int)$f['id'], 'model' => '',
                        'name' => (string)$f['name'],
                        'status' => $f['status'] === null ? null : (int)$f['status'],
                        'image' => $rel ?? (string)$f['image'],
                        'flag' => $flag, 'exists' => $exists, 'size' => $size,
                        'additional_count' => 0,
                        'shared_count' => $rel ? ($refs['paths'][strtolower($rel)] ?? 0) : 0];
                    $summary[$type . 's_total']++;
                    $summary[$type . 's_' . $flag]++;
                    $n++;
                    $r->MoveNext();
                }
            } while ($n === self::IMG_CHUNK);
            return $rows;
        };
        // Category/manufacturer names need their description joins; keep
        // the chunk query simple by resolving names in the same SELECT.
        $categories = [];
        $cursor = 0;
        do {
            $r = $db->Execute("SELECT c.categories_id AS id, COALESCE(cd.categories_name,'') AS name,"
                . " c.categories_status AS status, COALESCE(c.categories_image,'') AS image"
                . " FROM " . TABLE_CATEGORIES . " c LEFT JOIN " . TABLE_CATEGORIES_DESCRIPTION . " cd"
                . " ON cd.categories_id=c.categories_id AND cd.language_id=" . $this->languageId()
                . " WHERE c.categories_id > $cursor ORDER BY c.categories_id LIMIT " . self::IMG_CHUNK);
            $n = 0;
            while (!$r->EOF) {
                $f = $r->fields;
                $cursor = (int)$f['id'];
                $rel = $this->normalizeImageRel($f['image']);
                [$flag, $exists, $size] = $classify($rel);
                if ($flag === 'external') $flag = 'ok';
                $categories[] = ['type' => 'category', 'id' => (int)$f['id'], 'model' => '',
                    'name' => (string)$f['name'], 'status' => (int)$f['status'],
                    'image' => $rel ?? (string)$f['image'], 'flag' => $flag,
                    'exists' => $exists, 'size' => $size, 'additional_count' => 0,
                    'shared_count' => $rel ? ($refs['paths'][strtolower($rel)] ?? 0) : 0];
                $summary['categories_total']++;
                $summary['categories_' . $flag]++;
                $n++;
                $r->MoveNext();
            }
        } while ($n === self::IMG_CHUNK);
        $manufacturers = $scanNamed('manufacturer', TABLE_MANUFACTURERS, 'manufacturers_id',
            'manufacturers_image', "COALESCE(t.manufacturers_name,'')", 'NULL');

        // --- unused files
        $unused = [];
        foreach ($files as [$rel, $size, $mtime]) {
            $reason = $this->imageProtectionReason($rel, $refs, false);
            if ($reason === 'referenced') continue;
            if ($reason !== null) {
                $summary['protected_' . ($reason === 'size_variant' ? 'variant'
                    : ($reason === 'additional_image' ? 'additional' : 'placeholder'))]++;
                continue;
            }
            $sharedName = isset($refs['basenames'][strtolower(basename($rel))]);
            $unused[] = ['type' => 'unused', 'id' => 0, 'model' => '', 'name' => basename($rel),
                'status' => null, 'image' => $rel, 'flag' => 'unused', 'exists' => true,
                'size' => $size, 'modified' => $mtime > 0 ? date('Y-m-d H:i:s', $mtime) : '',
                'additional_count' => 0, 'deletable' => !$sharedName,
                'protected_reason' => $sharedName ? 'shared_filename' : ''];
            $summary['unused_count']++;
            $summary['unused_bytes'] += $size;
            if (!$sharedName) {
                $summary['unused_deletable_count']++;
                $summary['unused_deletable_bytes'] += $size;
            }
        }
        usort($unused, static fn(array $a, array $b): int => strcasecmp($a['image'], $b['image']));
        unset($files, $additionalCounts, $refs);
        $summary['duration_ms'] = (int)round((microtime(true) - $started) * 1000);
        return ['scanned_at' => time(), 'summary' => $summary,
            'products' => $products, 'categories' => $categories,
            'manufacturers' => $manufacturers, 'unused' => $unused];
    }

    /** GET image_diagnostics?section=&filter=&limit=&offset=&q=&rescan=
     *  Summary + one page from the server-side cache; rescan=1 (or no
     *  cache yet) runs the chunked scan first. Read-only. */
    public function imageDiagnostics(array $params): array
    {
        $section = strtolower((string)($params['section'] ?? 'summary'));
        if (!in_array($section, ['summary', 'products', 'categories', 'manufacturers', 'unused'], true)) {
            throw new InvalidArgumentException('section must be summary, products, categories, manufacturers or unused');
        }
        $filter = strtolower((string)($params['filter'] ?? 'all'));
        if (!in_array($filter, ['all', 'ok', 'no_image', 'missing', 'external', 'unused'], true)) {
            throw new InvalidArgumentException('filter must be all, ok, no_image, missing, external or unused');
        }
        $limit = max(1, min(500, (int)($params['limit'] ?? 100)));
        $offset = max(0, (int)($params['offset'] ?? 0));
        $q = strtolower(trim((string)($params['q'] ?? '')));
        $rescan = !empty($params['rescan']) && (string)$params['rescan'] !== '0';

        $data = $rescan ? null : $this->readImageDiagCache();
        if ($data !== null && $this->imageDiagCacheStale($data)) $data = null;
        $cached = $data !== null;
        $cacheSaved = $cached;
        if ($data === null) {
            $lockFile = $this->imageDiagCacheFile() . '.lock';
            $lock = @fopen($lockFile, 'c');
            if ($lock !== false) @flock($lock, LOCK_EX);
            try {
                // Another request may have finished the scan while we waited.
                $data = $rescan ? null : $this->readImageDiagCache();
                if ($data !== null && $this->imageDiagCacheStale($data)) $data = null;
                if ($data === null) {
                    $data = $this->scanImages();
                    $cacheSaved = $this->writeImageDiagCache($data);
                    $cached = false;
                } else {
                    $cached = true;
                    $cacheSaved = true;
                }
            } finally {
                if ($lock !== false) { @flock($lock, LOCK_UN); @fclose($lock); }
            }
        }

        $rows = $section === 'summary' ? [] : ($data[$section] ?? []);
        if ($filter !== 'all') {
            $rows = array_values(array_filter($rows,
                static fn(array $r): bool => ($r['flag'] ?? '') === $filter));
        }
        if ($q !== '') {
            $rows = array_values(array_filter($rows, static function (array $r) use ($q): bool {
                return str_contains(strtolower((string)($r['id'] ?? '')), $q)
                    || str_contains(strtolower((string)($r['model'] ?? '')), $q)
                    || str_contains(strtolower((string)($r['name'] ?? '')), $q)
                    || str_contains(strtolower((string)($r['image'] ?? '')), $q);
            }));
        }
        return ['ok' => true, 'cached' => $cached, 'cache_saved' => $cacheSaved,
            'scanned_at' => date('Y-m-d H:i:s', (int)$data['scanned_at']),
            'age_seconds' => max(0, time() - (int)$data['scanned_at']),
            'summary' => $data['summary'], 'section' => $section, 'filter' => $filter,
            'total' => count($rows), 'limit' => $limit, 'offset' => $offset,
            'items' => array_slice($rows, $offset, $limit)];
    }

    /** POST image_diagnostics_delete {paths:[...], confirm:"DELETE_UNUSED_IMAGES"}
     *  Deletes only files still unreferenced at delete time (fresh
     *  reference check, never the cache): referenced, shared-filename,
     *  placeholder, _MED/_LRG variant and additional-image files are
     *  refused per file. bmz_cache thumbnails are cleared per file and
     *  the batch is audit-logged. */
    public function deleteUnusedImages(array $body): array
    {
        $this->raiseImageDiagMemory();
        if ((string)($body['confirm'] ?? '') !== 'DELETE_UNUSED_IMAGES') {
            return ['ok' => false, 'error' => 'Confirmation required: send confirm:"DELETE_UNUSED_IMAGES"'];
        }
        $paths = $body['paths'] ?? null;
        if (!is_array($paths) || $paths === []) {
            return ['ok' => false, 'error' => 'Expected JSON {paths:[...], confirm:"DELETE_UNUSED_IMAGES"}'];
        }
        if (count($paths) > 500) {
            return ['ok' => false, 'error' => 'Delete at most 500 files per request — send the selection in chunks'];
        }
        $imagesDir = $this->catalogRoot() . '/images';
        $imagesReal = realpath($imagesDir);
        if ($imagesReal === false) return ['ok' => false, 'error' => 'images/ folder not found'];
        $refs = $this->referencedImageSets(); // fresh, at delete time
        $deleted = [];
        $refused = [];
        $bytes = 0;
        foreach ($paths as $raw) {
            $rel = $this->normalizeImageRel(is_string($raw) ? $raw : '');
            if ($rel === null || $rel === '' || preg_match('#^https?://#i', $rel)) {
                $refused[] = ['path' => (string)$raw, 'reason' => 'invalid_path'];
                continue;
            }
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if (!in_array($ext, self::IMG_EXTS, true)) {
                $refused[] = ['path' => $rel, 'reason' => 'not_an_image'];
                continue;
            }
            $abs = $imagesDir . '/' . $rel;
            if (is_link($abs) || !is_file($abs)) {
                $refused[] = ['path' => $rel, 'reason' => is_link($abs) ? 'symlink' : 'not_found'];
                continue;
            }
            $real = realpath($abs);
            if ($real === false || !str_starts_with(str_replace('\\', '/', $real),
                    rtrim(str_replace('\\', '/', $imagesReal), '/') . '/')) {
                $refused[] = ['path' => $rel, 'reason' => 'outside_images'];
                continue;
            }
            $reason = $this->imageProtectionReason($rel, $refs, true);
            if ($reason !== null) {
                $refused[] = ['path' => $rel, 'reason' => $reason];
                continue;
            }
            $size = (int)@filesize($abs);
            if (!@unlink($abs)) {
                $refused[] = ['path' => $rel, 'reason' => 'delete_failed'];
                continue;
            }
            $this->clearBmzCacheFor($rel);
            $deleted[] = ['path' => $rel, 'size' => $size];
            $bytes += $size;
        }
        if ($deleted !== []) {
            $detail = count($deleted) . ' unused image(s), ' . $bytes . ' bytes: '
                . implode(', ', array_column($deleted, 'path'));
            $this->log('image_diagnostics_delete',
                strlen($detail) > 4000 ? substr($detail, 0, 4000) . '…' : $detail);
            // Keep the cached scan truthful without a full rescan.
            $cache = $this->readImageDiagCache();
            if ($cache !== null) {
                $gone = [];
                foreach ($deleted as $d) $gone[strtolower($d['path'])] = $d['size'];
                $cache['unused'] = array_values(array_filter($cache['unused'] ?? [],
                    static fn(array $r): bool => !isset($gone[strtolower((string)$r['image'])])));
                $cache['summary']['unused_count'] = max(0,
                    (int)$cache['summary']['unused_count'] - count($deleted));
                $cache['summary']['unused_bytes'] = max(0,
                    (int)$cache['summary']['unused_bytes'] - $bytes);
                $cache['summary']['unused_deletable_count'] = max(0,
                    (int)$cache['summary']['unused_deletable_count'] - count($deleted));
                $cache['summary']['unused_deletable_bytes'] = max(0,
                    (int)$cache['summary']['unused_deletable_bytes'] - $bytes);
                $cache['summary']['files_total'] = max(0,
                    (int)$cache['summary']['files_total'] - count($deleted));
                $cache['summary']['files_bytes'] = max(0,
                    (int)$cache['summary']['files_bytes'] - $bytes);
                $this->writeImageDiagCache($cache);
            }
        }
        $cache = $this->readImageDiagCache();
        return ['ok' => true, 'deleted' => $deleted, 'refused' => $refused,
            'deleted_count' => count($deleted), 'deleted_bytes' => $bytes,
            'summary' => $cache['summary'] ?? null];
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
    // Product clone + attribute copy/clear + table schema (gaps build)
    // HTTPS token bridge only — no DB credentials ever leave the store.
    // ------------------------------------------------------------------

    /** All rows of $table where products_id=$id (table must exist). */
    private function productRows(string $table, int $id): array
    {
        global $db;
        if (!$this->tableExists($table) || !$this->columnExists($table, 'products_id')) return [];
        $r = $db->Execute("SELECT * FROM `" . str_replace('`', '', $table)
            . "` WHERE products_id=$id");
        return $this->rows($r, static fn(array $f): array => $f);
    }

    /** Copy attribute rows (incl. downloads) from one product to another.
     *  Returns [copied, skippedDuplicates]. Caller handles replace-delete. */
    private function copyAttributeRows(int $sourceId, int $targetId, bool $merge): array
    {
        global $db;
        $attrs = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
        if (!$this->tableExists($attrs)) return [0, 0];
        $existing = [];
        if ($merge) {
            foreach ($this->productRows($attrs, $targetId) as $row) {
                $existing[($row['options_id'] ?? '') . ':' . ($row['options_values_id'] ?? '')] = true;
            }
        }
        $downloads = $this->firstTable(['products_attributes_download']);
        $copied = 0; $skipped = 0;
        foreach ($this->productRows($attrs, $sourceId) as $row) {
            $key = ($row['options_id'] ?? '') . ':' . ($row['options_values_id'] ?? '');
            if ($merge && isset($existing[$key])) { $skipped++; continue; }
            $oldAttrId = (int)($row['products_attributes_id'] ?? 0);
            unset($row['products_attributes_id']);
            $row['products_id'] = $targetId;
            $newAttrId = $this->insertFiltered($attrs, $row);
            $existing[$key] = true;
            $copied++;
            if ($downloads !== null && $oldAttrId > 0
                && $this->columnExists($downloads, 'products_attributes_id')) {
                $r = $db->Execute("SELECT * FROM `$downloads` WHERE products_attributes_id=$oldAttrId");
                foreach ($this->rows($r, static fn(array $f): array => $f) as $dl) {
                    unset($dl['products_attributes_download_id']);
                    $dl['products_attributes_id'] = $newAttrId;
                    $this->insertFiltered($downloads, $dl);
                }
            }
        }
        return [$copied, $skipped];
    }

    /** Delete every attribute (and download row) for one product. */
    private function deleteAttributeRows(int $productId): int
    {
        global $db;
        $attrs = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
        if (!$this->tableExists($attrs)) return 0;
        $downloads = $this->firstTable(['products_attributes_download']);
        if ($downloads !== null && $this->columnExists($downloads, 'products_attributes_id')) {
            $db->Execute("DELETE d FROM `$downloads` d JOIN `$attrs` a"
                . " ON a.products_attributes_id=d.products_attributes_id"
                . " WHERE a.products_id=$productId");
        }
        $count = count($this->productRows($attrs, $productId));
        $db->Execute("DELETE FROM `$attrs` WHERE products_id=$productId");
        return $count;
    }

    /**
     * POST product_clone {id, model, name?, status?, copy_categories?,
     * copy_attributes?, copy_meta?, copy_specials?, copy_featured?}
     * Copies the full products row (every column, custom zenX columns
     * included), all-language descriptions, meta tags, category links,
     * attributes (+downloads), quantity discounts, cross-sells, specials
     * and featured rows. Image *references* are shared (same files, incl.
     * the additional-image gallery that keys off the main image name) —
     * files are never duplicated or overwritten. Barcode/UPC/EAN/ISBN
     * columns are cleared so the clone never duplicates a scannable code,
     * ordered/viewed counters reset, dates set to now. Reviews and orders
     * are never copied. Default status is inactive so a half-edited clone
     * never goes live by accident. MyISAM has no transactions, so a
     * failure mid-clone cleans up the partial clone rows it created.
     */
    public function productClone(array $body): array
    {
        global $db;
        $sourceId = (int)($body['id'] ?? 0);
        $model = trim((string)($body['model'] ?? ''));
        if ($sourceId <= 0) throw new InvalidArgumentException('product id required');
        if ($model === '') throw new InvalidArgumentException('A new model/SKU is required for the clone');
        $src = $db->Execute("SELECT * FROM " . TABLE_PRODUCTS . " WHERE products_id=$sourceId LIMIT 1");
        if ($src->EOF) throw new InvalidArgumentException("Product $sourceId not found");
        $row = $src->fields;
        $cols = $this->tableColumns(TABLE_PRODUCTS);
        if (isset($cols['products_model'])
            && preg_match('/\((\d+)\)/', $cols['products_model']['type'], $m)) {
            $model = substr($model, 0, (int)$m[1]);
        }
        $dupe = $db->Execute("SELECT products_id FROM " . TABLE_PRODUCTS
            . " WHERE products_model='" . zen_db_input($model) . "' LIMIT 1");
        if (!$dupe->EOF) {
            throw new InvalidArgumentException(
                "Model '$model' already exists (product " . (int)$dupe->fields['products_id']
                . ') — pick a different model for the clone');
        }
        $opt = static fn(string $k, bool $dflt): bool =>
            array_key_exists($k, $body) ? !empty($body[$k]) : $dflt;
        $status = array_key_exists('status', $body) ? (!empty($body['status']) ? 1 : 0) : 0;
        $notes = [];
        unset($row['products_id']);
        $row['products_model'] = $model;
        if (isset($cols['products_status'])) $row['products_status'] = $status;
        foreach (array_keys($row) as $col) {
            if (preg_match('/(barcode|upc|ean|isbn|gtin)/i', (string)$col) && ($row[$col] ?? '') !== '') {
                $row[$col] = $cols[$col]['null'] ?? false ? null : '';
                $notes[] = "$col cleared (clone must not duplicate a scannable code)";
            }
        }
        if (isset($cols['products_ordered'])) $row['products_ordered'] = 0;
        $now = date('Y-m-d H:i:s');
        if (isset($cols['products_date_added'])) $row['products_date_added'] = $now;
        if (isset($cols['products_last_modified'])) $row['products_last_modified'] = $now;
        if (!empty($row['products_image'])) {
            $notes[] = 'image reference shared with the original (same file + gallery); '
                . 'upload a new picture to the clone to separate them';
        }
        $copied = ['descriptions' => 0, 'meta' => 0, 'categories' => 0,
            'attributes' => 0, 'specials' => 0, 'featured' => 0,
            'discounts' => 0, 'xsell' => 0];
        $newId = 0;
        try {
            $newId = $this->insertFiltered(TABLE_PRODUCTS, $row);
            if ($newId <= 0) throw new RuntimeException('Clone insert returned no id');
            // Descriptions, every language.
            foreach ($this->productRows(TABLE_PRODUCTS_DESCRIPTION, $sourceId) as $d) {
                $d['products_id'] = $newId;
                if (array_key_exists('products_viewed', $d)) $d['products_viewed'] = 0;
                if (isset($body['name']) && trim((string)$body['name']) !== ''
                    && (int)($d['language_id'] ?? 0) === $this->languageId()) {
                    $d['products_name'] = trim((string)$body['name']);
                }
                $this->insertFiltered(TABLE_PRODUCTS_DESCRIPTION, $d);
                $copied['descriptions']++;
            }
            if ($copied['descriptions'] === 0 && isset($body['name'])) {
                $this->insertFiltered(TABLE_PRODUCTS_DESCRIPTION, [
                    'products_id' => $newId, 'language_id' => $this->languageId(),
                    'products_name' => trim((string)$body['name'])]);
                $copied['descriptions'] = 1;
            }
            if ($opt('copy_meta', true)) {
                $meta = $this->tbl('TABLE_META_TAGS_PRODUCTS_DESCRIPTION',
                    'meta_tags_products_description');
                foreach ($this->productRows($meta, $sourceId) as $d) {
                    $d['products_id'] = $newId;
                    $this->insertFiltered($meta, $d);
                    $copied['meta']++;
                }
            }
            if ($opt('copy_categories', true)) {
                foreach ($this->productRows(TABLE_PRODUCTS_TO_CATEGORIES, $sourceId) as $d) {
                    $this->insertFiltered(TABLE_PRODUCTS_TO_CATEGORIES, [
                        'products_id' => $newId,
                        'categories_id' => (int)$d['categories_id']]);
                    $copied['categories']++;
                }
            }
            if ($opt('copy_attributes', true)) {
                [$copied['attributes']] = $this->copyAttributeRows($sourceId, $newId, false);
            }
            $discounts = $this->firstTable(['products_discount_quantity']);
            if ($discounts !== null) {
                foreach ($this->productRows($discounts, $sourceId) as $d) {
                    unset($d['discount_id']);
                    $d['products_id'] = $newId;
                    $this->insertFiltered($discounts, $d);
                    $copied['discounts']++;
                }
            }
            $xsell = $this->firstTable(['products_xsell']);
            if ($xsell !== null && $this->columnExists($xsell, 'xsell_id')) {
                foreach ($this->productRows($xsell, $sourceId) as $d) {
                    unset($d['ID'], $d['id']);
                    $d['products_id'] = $newId;
                    if ((int)$d['xsell_id'] === $newId) continue;
                    $this->insertFiltered($xsell, $d);
                    $copied['xsell']++;
                }
            }
            if ($opt('copy_specials', true)) {
                $specials = $this->tbl('TABLE_SPECIALS', 'specials');
                foreach ($this->productRows($specials, $sourceId) as $d) {
                    unset($d['specials_id']);
                    $d['products_id'] = $newId;
                    if (array_key_exists('specials_date_added', $d)) $d['specials_date_added'] = $now;
                    if (array_key_exists('specials_last_modified', $d)) $d['specials_last_modified'] = null;
                    $this->insertFiltered($specials, $d);
                    $copied['specials']++;
                }
            }
            if ($opt('copy_featured', true)) {
                $featured = $this->tbl('TABLE_FEATURED', 'featured');
                foreach ($this->productRows($featured, $sourceId) as $d) {
                    unset($d['featured_id']);
                    $d['products_id'] = $newId;
                    if (array_key_exists('featured_date_added', $d)) $d['featured_date_added'] = $now;
                    if (array_key_exists('featured_last_modified', $d)) $d['featured_last_modified'] = null;
                    $this->insertFiltered($featured, $d);
                    $copied['featured']++;
                }
            }
        } catch (Throwable $e) {
            if ($newId > 0) {
                // Best-effort cleanup of the partial clone (MyISAM: no rollback).
                try { $this->deleteAttributeRows($newId); } catch (Throwable $ignored) {}
                foreach ([TABLE_PRODUCTS_DESCRIPTION, TABLE_PRODUCTS_TO_CATEGORIES,
                          $this->tbl('TABLE_META_TAGS_PRODUCTS_DESCRIPTION', 'meta_tags_products_description'),
                          $this->tbl('TABLE_SPECIALS', 'specials'),
                          $this->tbl('TABLE_FEATURED', 'featured')] as $t) {
                    try {
                        if ($this->tableExists($t)) $db->Execute("DELETE FROM `$t` WHERE products_id=$newId");
                    } catch (Throwable $ignored) {}
                }
                try { $db->Execute("DELETE FROM " . TABLE_PRODUCTS . " WHERE products_id=$newId"); }
                catch (Throwable $ignored) {}
            }
            throw $e;
        }
        $this->clearDbCache();
        $this->log('product_clone', "product $sourceId cloned to $newId model $model status $status "
            . json_encode($copied));
        return ['ok' => true, 'id' => $newId, 'source_id' => $sourceId,
            'model' => $model, 'status' => $status, 'copied' => $copied, 'notes' => $notes];
    }

    /**
     * POST attributes_copy {source_id, target_ids:[...], mode:'replace'|'merge',
     * confirm:'COPY_ATTRIBUTES'} — replace wipes each target's attributes
     * first; merge adds only option/value pairs the target doesn't have.
     */
    public function attributesCopy(array $body): array
    {
        global $db;
        if (($body['confirm'] ?? '') !== 'COPY_ATTRIBUTES') {
            return ['ok' => false, 'error' => 'Refused: send confirm:"COPY_ATTRIBUTES"'];
        }
        $sourceId = (int)($body['source_id'] ?? 0);
        $targets = array_values(array_unique(array_filter(
            array_map('intval', (array)($body['target_ids'] ?? [])),
            static fn(int $i): bool => $i > 0 && $i !== $sourceId)));
        $mode = ($body['mode'] ?? 'replace') === 'merge' ? 'merge' : 'replace';
        if ($sourceId <= 0 || $targets === []) {
            return ['ok' => false, 'error' => 'Expected {source_id, target_ids:[...]}'];
        }
        if (count($targets) > 100) return ['ok' => false, 'error' => 'At most 100 target products per copy'];
        $exists = static function (int $id) use ($db): bool {
            $r = $db->Execute("SELECT products_id FROM " . TABLE_PRODUCTS . " WHERE products_id=$id LIMIT 1");
            return !$r->EOF;
        };
        if (!$exists($sourceId)) return ['ok' => false, 'error' => "Source product $sourceId not found"];
        $attrs = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
        $sourceCount = count($this->productRows($attrs, $sourceId));
        $results = []; $errors = [];
        foreach ($targets as $targetId) {
            if (!$exists($targetId)) { $errors[] = "Product $targetId not found"; continue; }
            $removed = $mode === 'replace' ? $this->deleteAttributeRows($targetId) : 0;
            [$added, $skipped] = $this->copyAttributeRows($sourceId, $targetId, $mode === 'merge');
            $results[] = ['id' => $targetId, 'removed' => $removed,
                'added' => $added, 'skipped' => $skipped];
        }
        $this->clearDbCache();
        $this->log('attributes_copy', "source $sourceId ($sourceCount attrs) mode $mode targets "
            . implode(',', $targets));
        return ['ok' => $errors === [], 'source_id' => $sourceId,
            'source_count' => $sourceCount, 'mode' => $mode,
            'results' => $results, 'errors' => $errors];
    }

    /**
     * POST attributes_clear {product_ids:[...], confirm:'CLEAR_ATTRIBUTES'}
     * Typed confirmation is required server-side, not just in the app.
     */
    public function attributesClear(array $body): array
    {
        global $db;
        if (($body['confirm'] ?? '') !== 'CLEAR_ATTRIBUTES') {
            return ['ok' => false, 'error' => 'Refused: type CLEAR to confirm (confirm:"CLEAR_ATTRIBUTES")'];
        }
        $ids = array_values(array_unique(array_filter(
            array_map('intval', (array)($body['product_ids'] ?? [])),
            static fn(int $i): bool => $i > 0)));
        if ($ids === []) return ['ok' => false, 'error' => 'Expected {product_ids:[...]}'];
        if (count($ids) > 100) return ['ok' => false, 'error' => 'At most 100 products per clear'];
        $results = []; $errors = []; $total = 0;
        foreach ($ids as $id) {
            $r = $db->Execute("SELECT products_id FROM " . TABLE_PRODUCTS . " WHERE products_id=$id LIMIT 1");
            if ($r->EOF) { $errors[] = "Product $id not found"; continue; }
            $removed = $this->deleteAttributeRows($id);
            $total += $removed;
            $results[] = ['id' => $id, 'removed' => $removed];
        }
        $this->clearDbCache();
        $this->log('attributes_clear', 'products ' . implode(',', $ids) . " removed $total");
        return ['ok' => $errors === [], 'removed' => $total,
            'results' => $results, 'errors' => $errors];
    }

    /** GET table_columns?table= — schema for the Visual Query Builder /
     *  SQL autocomplete. Column names/types only, never row data. */
    public function tableColumnsApi(string $table): array
    {
        $resolved = $this->resolveTable(trim($table));
        if ($resolved === null) throw new InvalidArgumentException("Table '$table' does not exist");
        $columns = [];
        foreach ($this->tableColumns($resolved) as $name => $meta) {
            $columns[] = ['name' => $name, 'type' => $meta['type'],
                'null' => $meta['null'], 'key' => $meta['key'],
                'secret' => self::isSecretColumn($name)];
        }
        return ['ok' => true, 'table' => $resolved, 'columns' => $columns];
    }

    // ------------------------------------------------------------------
    // Raw table browser + custom SQL (v3.2.0)
    // ------------------------------------------------------------------

    /** GET raw_tables */
    // ------------------------------------------------------------------
    // Missing-core build 2026-12-24: add/delete product, add attribute,
    // category detail, Price Manager quantity discounts, customer detail,
    // order-status management, date-range reports (server aggregation),
    // raw insert/delete/DDL, extended attributes (downloadable, image,
    // extra columns, variant stock), multilingual product/category text.
    // All writes audit-logged; identifiers validated against real schema.
    // ------------------------------------------------------------------

    /** Store languages [{id,name,code}] (falls back to the session language). */
    public function languagesList(): array
    {
        global $db;
        $t = $this->tbl('TABLE_LANGUAGES', 'languages');
        if (!$this->tableExists($t)) {
            return [['id' => $this->languageId(), 'name' => 'Default', 'code' => '']];
        }
        $r = $db->Execute("SELECT languages_id, name, code FROM $t ORDER BY sort_order, languages_id");
        $out = $this->rows($r, static fn(array $f): array => [
            'id' => (int)$f['languages_id'], 'name' => (string)$f['name'],
            'code' => (string)($f['code'] ?? '')]);
        return $out !== [] ? $out
            : [['id' => $this->languageId(), 'name' => 'Default', 'code' => '']];
    }

    private function coreProductData(array $item): array
    {
        $data = [
            'products_model' => substr(trim((string)($item['model'] ?? '')), 0, 64),
            'products_price' => max(0.0, (float)($item['price'] ?? 0)),
            'products_quantity' => (float)($item['quantity'] ?? 0),
            'products_weight' => max(0.0, (float)($item['weight'] ?? 0)),
            'products_status' => !empty($item['status']) ? 1 : 0,
            'products_image' => substr(trim((string)($item['image'] ?? '')), 0, 255),
            'manufacturers_id' => max(0, (int)($item['manufacturer_id'] ?? 0)),
            'products_tax_class_id' => max(0, (int)($item['tax_class_id'] ?? 0)),
            'products_date_added' => date('Y-m-d H:i:s'),
            'products_last_modified' => date('Y-m-d H:i:s'),
            'products_date_available' => trim((string)($item['date_available'] ?? '')) ?: null,
            'products_virtual' => !empty($item['virtual']) ? 1 : 0,
            'product_is_call' => !empty($item['call_for_price']) ? 1 : 0,
            'product_is_always_free_shipping' => in_array((int)($item['free_shipping'] ?? 0), [0, 1, 2, 3], true) ? (int)($item['free_shipping'] ?? 0) : 0,
            'products_barcode' => substr(trim((string)($item['barcode'] ?? '')), 0, 128),
            'products_type' => max(0, (int)($item['product_type'] ?? 1)) ?: 1,
            'master_categories_id' => 0,
        ];
        // Extra real columns (all-fields import / mass changer): only
        // columns that exist, never the id, never secret-named.
        if (is_array($item['fields'] ?? null)) {
            $cols = $this->tableColumns(TABLE_PRODUCTS);
            foreach ($item['fields'] as $col => $value) {
                $col = (string)$col;
                if ($col === 'products_id' || !isset($cols[$col])
                    || self::isSecretColumn($col)) continue;
                $data[$col] = $value;
            }
        }
        return $data;
    }

    /** Create a product (+ description in every language sent, categories). */
    public function productCreate(array $item): int
    {
        global $db;
        $name = trim((string)($item['name'] ?? ''));
        if ($name === '') throw new InvalidArgumentException('Product name is required');
        $model = trim((string)($item['model'] ?? ''));
        if ($model !== '') {
            $dup = $db->Execute("SELECT products_id FROM " . TABLE_PRODUCTS
                . " WHERE products_model='" . zen_db_input($model) . "' LIMIT 1");
            if (!$dup->EOF) {
                throw new InvalidArgumentException(
                    "Model $model already exists (product " . (int)$dup->fields['products_id'] . ')');
            }
        }
        $cats = [];
        foreach ((array)($item['categories'] ?? []) as $c) {
            $c = (int)$c;
            if ($c > 0 && $this->exists(TABLE_CATEGORIES, 'categories_id', $c)) $cats[] = $c;
            elseif ($c > 0) throw new InvalidArgumentException("Category $c not found");
        }
        $data = $this->coreProductData($item);
        if ($cats !== []) $data['master_categories_id'] = $cats[0];
        $id = $this->insertFiltered(TABLE_PRODUCTS, $data);
        if ($id <= 0) throw new InvalidArgumentException('Product insert failed');
        $texts = is_array($item['texts'] ?? null) ? $item['texts'] : [];
        if ($texts === []) {
            $texts = [['language_id' => $this->languageId(), 'name' => $name,
                'description' => (string)($item['description'] ?? ''),
                'url' => (string)($item['url'] ?? '')]];
        }
        foreach ($texts as $t) {
            if (!is_array($t)) continue;
            $this->insertFiltered(TABLE_PRODUCTS_DESCRIPTION, [
                'products_id' => $id,
                'language_id' => max(1, (int)($t['language_id'] ?? $this->languageId())),
                'products_name' => substr(trim((string)($t['name'] ?? $name)), 0, 255),
                'products_description' => (string)($t['description'] ?? ''),
                'products_url' => substr(trim((string)($t['url'] ?? '')), 0, 255),
                'products_viewed' => 0,
            ]);
        }
        foreach (array_unique($cats) as $c) {
            $db->Execute("INSERT IGNORE INTO " . TABLE_PRODUCTS_TO_CATEGORIES
                . " (products_id, categories_id) VALUES ($id, $c)");
        }
        $this->clearDbCache();
        $this->log('product_create', "product $id model $model");
        return $id;
    }

    /** Delete a product and its catalog rows. Order history is never touched. */
    public function productDelete(int $id): void
    {
        global $db;
        if ($id <= 0 || !$this->exists(TABLE_PRODUCTS, 'products_id', $id)) {
            throw new InvalidArgumentException("Product $id not found");
        }
        $attrs = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
        if ($this->tableExists($attrs)) {
            $dl = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES_DOWNLOAD', 'products_attributes_download');
            if ($this->tableExists($dl)) {
                $r = $db->Execute("SELECT products_attributes_id FROM $attrs WHERE products_id=$id");
                while (!$r->EOF) {
                    $db->Execute("DELETE FROM $dl WHERE products_attributes_id="
                        . (int)$r->fields['products_attributes_id']);
                    $r->MoveNext();
                }
            }
            $db->Execute("DELETE FROM $attrs WHERE products_id=$id");
        }
        foreach ([
            ['TABLE_PRODUCTS_DESCRIPTION', 'products_description'],
            ['TABLE_PRODUCTS_TO_CATEGORIES', 'products_to_categories'],
            ['TABLE_META_TAGS_PRODUCTS_DESCRIPTION', 'meta_tags_products_description'],
            ['TABLE_SPECIALS', 'specials'],
            ['TABLE_FEATURED', 'featured'],
            ['TABLE_PRODUCTS_DISCOUNT_QUANTITY', 'products_discount_quantity'],
            ['TABLE_REVIEWS', 'reviews'],
        ] as [$const, $stock]) {
            $t = $this->tbl($const, $stock);
            if ($this->tableExists($t) && $this->columnExists($t, 'products_id')) {
                $db->Execute("DELETE FROM $t WHERE products_id=$id");
            }
        }
        $xsell = $this->tbl('TABLE_PRODUCTS_XSELL', 'products_xsell');
        if ($this->tableExists($xsell)) {
            $db->Execute("DELETE FROM $xsell WHERE products_id=$id");
            if ($this->columnExists($xsell, 'xsell_id')) {
                $db->Execute("DELETE FROM $xsell WHERE xsell_id=$id");
            }
        }
        $db->Execute("DELETE FROM " . TABLE_PRODUCTS . " WHERE products_id=$id");
        $this->clearDbCache();
        $this->log('product_delete', "product $id");
    }

    /** Add one attribute row (option + value must exist and be linked). */
    public function attributeCreate(array $item): int
    {
        global $db;
        $pid = (int)($item['products_id'] ?? 0);
        $oid = (int)($item['options_id'] ?? $item['option_id'] ?? 0);
        $vid = (int)($item['options_values_id'] ?? $item['value_id'] ?? 0);
        if (!$this->exists(TABLE_PRODUCTS, 'products_id', $pid)) {
            throw new InvalidArgumentException("Product $pid not found");
        }
        $opts = $this->tbl('TABLE_PRODUCTS_OPTIONS', 'products_options');
        $vals = $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES', 'products_options_values');
        if (!$this->exists($opts, 'products_options_id', $oid)) {
            throw new InvalidArgumentException("Option $oid not found");
        }
        if (!$this->exists($vals, 'products_options_values_id', $vid)) {
            throw new InvalidArgumentException("Option value $vid not found");
        }
        $link = $this->tbl('TABLE_PRODUCTS_OPTIONS_VALUES_TO_PRODUCTS_OPTIONS',
            'products_options_values_to_products_options');
        if ($this->tableExists($link)) {
            $r = $db->Execute("SELECT products_options_id FROM $link"
                . " WHERE products_options_id=$oid AND products_options_values_id=$vid LIMIT 1");
            if ($r->EOF) {
                // Link on demand so the attribute is pickable, never orphaned.
                $db->Execute("INSERT INTO $link (products_options_id, products_options_values_id)"
                    . " VALUES ($oid, $vid)");
            }
        }
        $attrs = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
        $dup = $db->Execute("SELECT products_attributes_id FROM $attrs"
            . " WHERE products_id=$pid AND options_id=$oid AND options_values_id=$vid LIMIT 1");
        if (!$dup->EOF) {
            throw new InvalidArgumentException('That product already has this option value (attribute '
                . (int)$dup->fields['products_attributes_id'] . ') — edit it instead');
        }
        $prefix = in_array((string)($item['prefix'] ?? '+'), ['+', '-'], true)
            ? (string)($item['prefix'] ?? '+') : '+';
        $wprefix = in_array((string)($item['weight_prefix'] ?? '+'), ['+', '-'], true)
            ? (string)($item['weight_prefix'] ?? '+') : '+';
        $data = [
            'products_id' => $pid, 'options_id' => $oid, 'options_values_id' => $vid,
            'options_values_price' => max(0.0, (float)($item['price'] ?? 0)),
            'price_prefix' => $prefix,
            'products_attributes_weight' => max(0.0, (float)($item['weight'] ?? 0)),
            'products_attributes_weight_prefix' => $wprefix,
            'product_attribute_is_free' => !empty($item['is_free']) ? 1 : 0,
            'attributes_discounted' => isset($item['discounted']) ? (!empty($item['discounted']) ? 1 : 0) : 1,
            'attributes_price_base_included' => isset($item['base_included']) ? (!empty($item['base_included']) ? 1 : 0) : 1,
            'attributes_price_onetime' => max(0.0, (float)($item['onetime_price'] ?? 0)),
            'attributes_image' => substr(trim((string)($item['image'] ?? '')), 0, 255),
        ];
        $sortCol = $this->attrSortCol($attrs);
        if ($sortCol !== null) $data[$sortCol] = (int)($item['sort_order'] ?? 0);
        if (is_array($item['fields'] ?? null)) {
            $cols = $this->tableColumns($attrs);
            foreach ($item['fields'] as $col => $value) {
                $col = (string)$col;
                if (!isset($cols[$col]) || self::isSecretColumn($col)
                    || in_array($col, ['products_attributes_id'], true)) continue;
                $data[$col] = $value;
            }
        }
        $id = $this->insertFiltered($attrs, $data);
        if (!empty($item['download_filename'])) {
            $this->attributeDownloadSave($id, $item);
        }
        $this->clearDbCache();
        $this->log('attribute_create', "attribute $id product $pid option $oid value $vid");
        return $id;
    }

    private function attributeDownloadSave(int $attrId, array $item): void
    {
        $dl = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES_DOWNLOAD', 'products_attributes_download');
        if (!$this->tableExists($dl)) {
            throw new InvalidArgumentException(
                'Downloadable attributes table not found on this store');
        }
        global $db;
        $file = basename(str_replace('\\', '/', trim((string)($item['download_filename'] ?? ''))));
        if ($file === '') {
            $db->Execute("DELETE FROM $dl WHERE products_attributes_id=$attrId");
            return;
        }
        $data = ['products_attributes_id' => $attrId,
            'products_attributes_filename' => $file,
            'products_attributes_maxdays' => max(0, (int)($item['download_maxdays'] ?? 0)),
            'products_attributes_maxcount' => max(0, (int)($item['download_maxcount'] ?? 0))];
        $r = $db->Execute("SELECT products_attributes_download_id FROM $dl"
            . " WHERE products_attributes_id=$attrId LIMIT 1");
        if ($r->EOF) $this->insertFiltered($dl, $data);
        else $this->updateFiltered($dl, "products_attributes_id=$attrId", $data);
    }

    /**
     * Extended attribute editor payload: full row + downloadable +
     * every extra column + variant-stock availability.
     */
    public function attributeDetail(int $id): array
    {
        global $db;
        $attrs = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
        $r = $db->Execute("SELECT * FROM $attrs WHERE products_attributes_id=$id LIMIT 1");
        if ($r->EOF) throw new InvalidArgumentException("Attribute $id not found");
        $row = $r->fields;
        $dl = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES_DOWNLOAD', 'products_attributes_download');
        $download = null;
        if ($this->tableExists($dl)) {
            $dr = $db->Execute("SELECT * FROM $dl WHERE products_attributes_id=$id LIMIT 1");
            if (!$dr->EOF) $download = $dr->fields;
        }
        return ['id' => $id, 'row' => $row, 'download' => $download,
            'columns' => array_keys($this->tableColumns($attrs)),
            'stock_table' => $this->attributeStockTable()];
    }

    /** Save extended attribute fields (downloadable/image/extra columns). */
    public function attributeSave(array $body): array
    {
        $id = (int)($body['id'] ?? 0);
        $attrs = $this->tbl('TABLE_PRODUCTS_ATTRIBUTES', 'products_attributes');
        if (!$this->exists($attrs, 'products_attributes_id', $id)) {
            throw new InvalidArgumentException("Attribute $id not found");
        }
        $data = [];
        $map = ['price' => 'options_values_price', 'prefix' => 'price_prefix',
            'weight' => 'products_attributes_weight',
            'weight_prefix' => 'products_attributes_weight_prefix',
            'is_free' => 'product_attribute_is_free',
            'discounted' => 'attributes_discounted',
            'base_included' => 'attributes_price_base_included',
            'onetime_price' => 'attributes_price_onetime',
            'image' => 'attributes_image'];
        foreach ($map as $api => $col) {
            if (array_key_exists($api, $body)) $data[$col] = $body[$api];
        }
        $sortCol = $this->attrSortCol($attrs);
        if ($sortCol !== null && array_key_exists('sort_order', $body)) {
            $data[$sortCol] = (int)$body['sort_order'];
        }
        if (is_array($body['fields'] ?? null)) {
            $cols = $this->tableColumns($attrs);
            foreach ($body['fields'] as $col => $value) {
                $col = (string)$col;
                if (!isset($cols[$col]) || self::isSecretColumn($col)
                    || $col === 'products_attributes_id') continue;
                $data[$col] = $value;
            }
        }
        if ($data !== []) $this->updateFiltered($attrs, "products_attributes_id=$id", $data);
        if (array_key_exists('download_filename', $body)) {
            $this->attributeDownloadSave($id, $body);
        }
        $this->clearDbCache();
        $this->log('attribute_save', "attribute $id");
        return ['ok' => true, 'id' => $id];
    }

    private function attributeStockTable(): ?string
    {
        foreach (['products_with_attributes_stock', 'products_attributes_stock',
                  'zenx_attributes_stock'] as $stock) {
            $t = DB_PREFIX . $stock;
            if ($this->tableExists($t)) return $t;
        }
        return null;
    }

    /**
     * Variant (attribute-combination) stock. Works when a Stock-by-
     * Attributes style table exists; otherwise says so plainly instead
     * of inventing stock numbers.
     */
    public function attributeStock(array $body): array
    {
        global $db;
        $table = $this->attributeStockTable();
        $pid = (int)($body['products_id'] ?? 0);
        if ($table === null) {
            return ['ok' => true, 'available' => false, 'items' => [],
                'note' => 'No variant-stock table on this store (install a Stock by Attributes plugin to track per-variant quantities). Product quantity still applies.'];
        }
        $cols = $this->tableColumns($table);
        $qtyCol = null;
        foreach (['quantity', 'products_quantity', 'stock_quantity', 'qty'] as $c) {
            if (isset($cols[$c])) { $qtyCol = $c; break; }
        }
        $keyCol = isset($cols['stock_attributes']) ? 'stock_attributes'
            : (isset($cols['attributes']) ? 'attributes' : null);
        if ($qtyCol === null || $keyCol === null || !isset($cols['products_id'])) {
            return ['ok' => true, 'available' => false, 'items' => [],
                'note' => "Variant-stock table $table has an unrecognised shape; not touched."];
        }
        if (($body['action'] ?? 'list') === 'save') {
            $key = trim((string)($body['stock_attributes'] ?? ''));
            if ($pid <= 0 || $key === '') {
                throw new InvalidArgumentException('products_id and stock_attributes are required');
            }
            $qty = (float)($body['quantity'] ?? 0);
            $r = $db->Execute("SELECT * FROM $table WHERE products_id=$pid AND $keyCol='"
                . zen_db_input($key) . "' LIMIT 1");
            $data = ['products_id' => $pid, $keyCol => $key, $qtyCol => $qty];
            if (isset($cols['sort'])) $data['sort'] = (int)($body['sort'] ?? 0);
            if ($r->EOF) $this->insertFiltered($table, $data);
            else {
                $pk = null;
                foreach ($cols as $c => $meta) if (($meta['key'] ?? '') === 'PRI') { $pk = $c; break; }
                if ($pk !== null && isset($r->fields[$pk])) {
                    $this->updateFiltered($table, "$pk=" . (int)$r->fields[$pk], $data);
                } else {
                    $db->Execute("UPDATE $table SET $qtyCol=$qty WHERE products_id=$pid AND $keyCol='"
                        . zen_db_input($key) . "'");
                }
            }
            $this->log('attribute_stock_save', "product $pid $key qty $qty");
        }
        $items = [];
        if ($pid > 0) {
            $r = $db->Execute("SELECT * FROM $table WHERE products_id=$pid");
            while (!$r->EOF) { $items[] = $r->fields; $r->MoveNext(); }
        }
        return ['ok' => true, 'available' => true, 'table' => $table,
            'quantity_column' => $qtyCol, 'key_column' => $keyCol, 'items' => $items];
    }

    /** Category detail: every language name/description + meta tags. */
    public function categoryDetail(int $id): array
    {
        global $db;
        $r = $db->Execute("SELECT * FROM " . TABLE_CATEGORIES . " WHERE categories_id=$id LIMIT 1");
        if ($r->EOF) throw new InvalidArgumentException("Category $id not found");
        $cat = $r->fields;
        $texts = [];
        $dr = $db->Execute("SELECT * FROM " . TABLE_CATEGORIES_DESCRIPTION
            . " WHERE categories_id=$id");
        while (!$dr->EOF) {
            $f = $dr->fields;
            $texts[] = ['language_id' => (int)$f['language_id'],
                'name' => (string)($f['categories_name'] ?? ''),
                'description' => (string)($f['categories_description'] ?? '')];
            $dr->MoveNext();
        }
        $meta = [];
        $mt = $this->tbl('TABLE_META_TAGS_CATEGORIES_DESCRIPTION',
            'meta_tags_categories_description');
        if ($this->tableExists($mt)) {
            $mr = $db->Execute("SELECT * FROM $mt WHERE categories_id=$id");
            while (!$mr->EOF) {
                $f = $mr->fields;
                $meta[] = ['language_id' => (int)$f['language_id'],
                    'title' => (string)($f['metatags_title'] ?? ''),
                    'keywords' => (string)($f['metatags_keywords'] ?? ''),
                    'description' => (string)($f['metatags_description'] ?? '')];
                $mr->MoveNext();
            }
        }
        return ['id' => $id,
            'parent_id' => (int)($cat['parent_id'] ?? 0),
            'sort_order' => (int)($cat['sort_order'] ?? 0),
            'status' => (int)($cat['categories_status'] ?? 1),
            'image' => (string)($cat['categories_image'] ?? ''),
            'languages' => $this->languagesList(), 'texts' => $texts, 'meta' => $meta];
    }

    /** Save category texts/meta/image (image path only; upload via upload_media). */
    public function categorySave(array $body): array
    {
        global $db;
        $id = (int)($body['id'] ?? 0);
        if (!$this->exists(TABLE_CATEGORIES, 'categories_id', $id)) {
            throw new InvalidArgumentException("Category $id not found");
        }
        $data = [];
        if (array_key_exists('image', $body)) {
            $data['categories_image'] = substr(trim((string)$body['image']), 0, 255);
        }
        if (array_key_exists('sort_order', $body)) $data['sort_order'] = (int)$body['sort_order'];
        if (array_key_exists('status', $body)) $data['categories_status'] = !empty($body['status']) ? 1 : 0;
        if (array_key_exists('parent_id', $body)) {
            $parent = (int)$body['parent_id'];
            if ($parent === $id) throw new InvalidArgumentException('A category cannot be its own parent');
            if ($parent > 0 && !$this->exists(TABLE_CATEGORIES, 'categories_id', $parent)) {
                throw new InvalidArgumentException("Parent category $parent not found");
            }
            $data['parent_id'] = $parent;
        }
        if ($data !== []) {
            $data['last_modified'] = date('Y-m-d H:i:s');
            $this->updateFiltered(TABLE_CATEGORIES, "categories_id=$id", $data);
        }
        foreach ((array)($body['texts'] ?? []) as $t) {
            if (!is_array($t)) continue;
            $lang = max(1, (int)($t['language_id'] ?? $this->languageId()));
            $row = ['categories_id' => $id, 'language_id' => $lang,
                'categories_name' => substr(trim((string)($t['name'] ?? '')), 0, 255),
                'categories_description' => (string)($t['description'] ?? '')];
            if ($row['categories_name'] === '') continue;
            $r = $db->Execute("SELECT categories_id FROM " . TABLE_CATEGORIES_DESCRIPTION
                . " WHERE categories_id=$id AND language_id=$lang LIMIT 1");
            if ($r->EOF) $this->insertFiltered(TABLE_CATEGORIES_DESCRIPTION, $row);
            else $this->updateFiltered(TABLE_CATEGORIES_DESCRIPTION,
                "categories_id=$id AND language_id=$lang", $row);
        }
        $mt = $this->tbl('TABLE_META_TAGS_CATEGORIES_DESCRIPTION',
            'meta_tags_categories_description');
        if ($this->tableExists($mt)) {
            foreach ((array)($body['meta'] ?? []) as $m) {
                if (!is_array($m)) continue;
                $lang = max(1, (int)($m['language_id'] ?? $this->languageId()));
                $row = ['categories_id' => $id, 'language_id' => $lang,
                    'metatags_title' => substr(trim((string)($m['title'] ?? '')), 0, 255),
                    'metatags_keywords' => (string)($m['keywords'] ?? ''),
                    'metatags_description' => (string)($m['description'] ?? '')];
                $r = $db->Execute("SELECT categories_id FROM $mt"
                    . " WHERE categories_id=$id AND language_id=$lang LIMIT 1");
                if ($r->EOF) $this->insertFiltered($mt, $row);
                else $this->updateFiltered($mt, "categories_id=$id AND language_id=$lang", $row);
            }
        }
        $this->clearDbCache();
        $this->log('category_save', "category $id");
        return ['ok' => true, 'id' => $id];
    }

    /** Multilingual product text (name/description/url + meta) get/save. */
    public function productText(array $body): array
    {
        global $db;
        $id = (int)($body['id'] ?? $body['products_id'] ?? 0);
        if (!$this->exists(TABLE_PRODUCTS, 'products_id', $id)) {
            throw new InvalidArgumentException("Product $id not found");
        }
        if (($body['action'] ?? 'get') === 'save') {
            foreach ((array)($body['texts'] ?? []) as $t) {
                if (!is_array($t)) continue;
                $lang = max(1, (int)($t['language_id'] ?? $this->languageId()));
                $row = ['products_id' => $id, 'language_id' => $lang,
                    'products_name' => substr(trim((string)($t['name'] ?? '')), 0, 255),
                    'products_description' => (string)($t['description'] ?? ''),
                    'products_url' => substr(trim((string)($t['url'] ?? '')), 0, 255)];
                if ($row['products_name'] === '') continue;
                $r = $db->Execute("SELECT products_id FROM " . TABLE_PRODUCTS_DESCRIPTION
                    . " WHERE products_id=$id AND language_id=$lang LIMIT 1");
                if ($r->EOF) $this->insertFiltered(TABLE_PRODUCTS_DESCRIPTION, $row);
                else $this->updateFiltered(TABLE_PRODUCTS_DESCRIPTION,
                    "products_id=$id AND language_id=$lang", $row);
            }
            $mt = $this->tbl('TABLE_META_TAGS_PRODUCTS_DESCRIPTION',
                'meta_tags_products_description');
            if ($this->tableExists($mt)) {
                foreach ((array)($body['meta'] ?? []) as $m) {
                    if (!is_array($m)) continue;
                    $lang = max(1, (int)($m['language_id'] ?? $this->languageId()));
                    $row = ['products_id' => $id, 'language_id' => $lang,
                        'metatags_title' => substr(trim((string)($m['title'] ?? '')), 0, 255),
                        'metatags_keywords' => (string)($m['keywords'] ?? ''),
                        'metatags_description' => (string)($m['description'] ?? '')];
                    $r = $db->Execute("SELECT products_id FROM $mt"
                        . " WHERE products_id=$id AND language_id=$lang LIMIT 1");
                    if ($r->EOF) $this->insertFiltered($mt, $row);
                    else $this->updateFiltered($mt, "products_id=$id AND language_id=$lang", $row);
                }
            }
            $this->clearDbCache();
            $this->log('product_text_save', "product $id");
        }
        $texts = [];
        $r = $db->Execute("SELECT * FROM " . TABLE_PRODUCTS_DESCRIPTION . " WHERE products_id=$id");
        while (!$r->EOF) {
            $f = $r->fields;
            $texts[] = ['language_id' => (int)$f['language_id'],
                'name' => (string)($f['products_name'] ?? ''),
                'description' => (string)($f['products_description'] ?? ''),
                'url' => (string)($f['products_url'] ?? '')];
            $r->MoveNext();
        }
        $meta = [];
        $mt = $this->tbl('TABLE_META_TAGS_PRODUCTS_DESCRIPTION',
            'meta_tags_products_description');
        if ($this->tableExists($mt)) {
            $mr = $db->Execute("SELECT * FROM $mt WHERE products_id=$id");
            while (!$mr->EOF) {
                $f = $mr->fields;
                $meta[] = ['language_id' => (int)$f['language_id'],
                    'title' => (string)($f['metatags_title'] ?? ''),
                    'keywords' => (string)($f['metatags_keywords'] ?? ''),
                    'description' => (string)($f['metatags_description'] ?? '')];
                $mr->MoveNext();
            }
        }
        return ['ok' => true, 'id' => $id, 'languages' => $this->languagesList(),
            'texts' => $texts, 'meta' => $meta];
    }

    // ---- Price Manager: quantity discounts (products_discount_quantity) ----

    public function qtyDiscounts(int $productId): array
    {
        global $db;
        $t = $this->tbl('TABLE_PRODUCTS_DISCOUNT_QUANTITY', 'products_discount_quantity');
        if (!$this->tableExists($t)) {
            return ['ok' => true, 'available' => false, 'items' => [],
                'note' => 'Quantity-discount table not found on this store.'];
        }
        $where = $productId > 0 ? " WHERE products_id=$productId" : '';
        $r = $db->Execute("SELECT * FROM $t$where ORDER BY products_id, discount_qty");
        $items = [];
        while (!$r->EOF) {
            $f = $r->fields;
            $items[] = ['id' => (int)($f['discount_id'] ?? 0),
                'products_id' => (int)$f['products_id'],
                'qty' => (float)$f['discount_qty'],
                'price' => (float)$f['discount_price']];
            $r->MoveNext();
        }
        $groups = [];
        $g = $this->tbl('TABLE_GROUP_PRICING', 'group_pricing');
        if ($this->tableExists($g)) {
            $gr = $db->Execute("SELECT * FROM $g ORDER BY group_id");
            while (!$gr->EOF) {
                $f = $gr->fields;
                $groups[] = ['id' => (int)$f['group_id'],
                    'name' => (string)($f['group_name'] ?? ''),
                    'percentage' => (float)($f['group_percentage'] ?? 0)];
                $gr->MoveNext();
            }
        }
        return ['ok' => true, 'available' => true, 'items' => $items, 'groups' => $groups];
    }

    public function qtyDiscountSave(array $body): array
    {
        global $db;
        $t = $this->tbl('TABLE_PRODUCTS_DISCOUNT_QUANTITY', 'products_discount_quantity');
        if (!$this->tableExists($t)) {
            throw new InvalidArgumentException('Quantity-discount table not found on this store');
        }
        if (($body['action'] ?? 'save') === 'delete') {
            $id = (int)($body['id'] ?? 0);
            $db->Execute("DELETE FROM $t WHERE discount_id=$id");
            $this->log('qty_discount_delete', "discount $id");
            return ['ok' => true, 'deleted' => $id];
        }
        $pid = (int)($body['products_id'] ?? 0);
        if (!$this->exists(TABLE_PRODUCTS, 'products_id', $pid)) {
            throw new InvalidArgumentException("Product $pid not found");
        }
        $qty = (float)($body['qty'] ?? 0);
        $price = max(0.0, (float)($body['price'] ?? 0));
        if ($qty <= 0) throw new InvalidArgumentException('Quantity break must be above zero');
        $id = (int)($body['id'] ?? 0);
        $data = ['products_id' => $pid, 'discount_qty' => $qty, 'discount_price' => $price];
        if ($id > 0 && $this->exists($t, 'discount_id', $id)) {
            $this->updateFiltered($t, "discount_id=$id", $data);
        } else {
            $id = $this->insertFiltered($t, $data);
        }
        $this->clearDbCache();
        $this->log('qty_discount_save', "product $pid qty $qty price $price");
        return ['ok' => true, 'id' => $id];
    }

    /** Group pricing CRUD (customers_group_pricing percentage groups). */
    public function groupPricing(array $body): array
    {
        global $db;
        $g = $this->tbl('TABLE_GROUP_PRICING', 'group_pricing');
        if (!$this->tableExists($g)) {
            return ['ok' => true, 'available' => false, 'items' => [],
                'note' => 'Group-pricing table not found on this store.'];
        }
        $action = (string)($body['action'] ?? 'list');
        if ($action === 'save') {
            $name = trim((string)($body['name'] ?? ''));
            if ($name === '') throw new InvalidArgumentException('Group name is required');
            $data = ['group_name' => substr($name, 0, 32),
                'group_percentage' => (float)($body['percentage'] ?? 0)];
            $id = (int)($body['id'] ?? 0);
            if ($id > 0 && $this->exists($g, 'group_id', $id)) {
                $this->updateFiltered($g, "group_id=$id", $data);
            } else {
                $id = $this->insertFiltered($g, $data);
            }
            $this->log('group_pricing_save', "group $id $name");
        } elseif ($action === 'delete') {
            $id = (int)($body['id'] ?? 0);
            $used = $db->Execute("SELECT COUNT(*) AS c FROM " . TABLE_CUSTOMERS
                . " WHERE customers_group_pricing=$id");
            if ((int)$used->fields['c'] > 0) {
                throw new InvalidArgumentException(
                    'Customers still use this group — move them first');
            }
            $db->Execute("DELETE FROM $g WHERE group_id=$id");
            $this->log('group_pricing_delete', "group $id");
        }
        $items = [];
        $r = $db->Execute("SELECT * FROM $g ORDER BY group_id");
        while (!$r->EOF) {
            $f = $r->fields;
            $items[] = ['id' => (int)$f['group_id'],
                'name' => (string)($f['group_name'] ?? ''),
                'percentage' => (float)($f['group_percentage'] ?? 0)];
            $r->MoveNext();
        }
        return ['ok' => true, 'available' => true, 'items' => $items];
    }

    // ---- Customer detail dialog: addresses, group pricing, orders ----

    public function customerDetail(int $id): array
    {
        global $db;
        $r = $db->Execute("SELECT * FROM " . TABLE_CUSTOMERS . " WHERE customers_id=$id LIMIT 1");
        if ($r->EOF) throw new InvalidArgumentException("Customer $id not found");
        $c = $r->fields;
        unset($c['customers_password']);
        $addresses = [];
        $ab = $this->tbl('TABLE_ADDRESS_BOOK', 'address_book');
        if ($this->tableExists($ab)) {
            $ar = $db->Execute("SELECT * FROM $ab WHERE customers_id=$id ORDER BY address_book_id");
            while (!$ar->EOF) { $addresses[] = $ar->fields; $ar->MoveNext(); }
        }
        $orders = [];
        $ot = $this->tbl('TABLE_ORDERS', 'orders');
        if ($this->tableExists($ot)) {
            $or = $db->Execute("SELECT orders_id, date_purchased, orders_status, order_total,"
                . " currency, payment_method FROM $ot WHERE customers_id=$id"
                . " ORDER BY orders_id DESC LIMIT 100");
            while (!$or->EOF) {
                $f = $or->fields;
                $orders[] = ['id' => (int)$f['orders_id'],
                    'date' => (string)($f['date_purchased'] ?? ''),
                    'status_id' => (int)$f['orders_status'],
                    'total' => (float)$f['order_total'],
                    'currency' => (string)($f['currency'] ?? ''),
                    'payment_method' => (string)($f['payment_method'] ?? '')];
                $or->MoveNext();
            }
        }
        $info = null;
        $ci = $this->tbl('TABLE_CUSTOMERS_INFO', 'customers_info');
        if ($this->tableExists($ci)) {
            $ir = $db->Execute("SELECT * FROM $ci WHERE customers_info_id=$id LIMIT 1");
            if (!$ir->EOF) $info = $ir->fields;
        }
        return ['ok' => true, 'id' => $id, 'customer' => $c,
            'addresses' => $addresses, 'orders' => $orders, 'info' => $info,
            'groups' => $this->groupPricing([])['items'] ?? []];
    }

    /** Save customer fields + addresses (add/edit/delete/default) + group. */
    public function customerSave(array $body): array
    {
        global $db;
        $id = (int)($body['id'] ?? 0);
        if (!$this->exists(TABLE_CUSTOMERS, 'customers_id', $id)) {
            throw new InvalidArgumentException("Customer $id not found");
        }
        $map = ['firstname' => 'customers_firstname', 'lastname' => 'customers_lastname',
            'email' => 'customers_email_address', 'telephone' => 'customers_telephone',
            'fax' => 'customers_fax', 'newsletter' => 'customers_newsletter',
            'group_pricing' => 'customers_group_pricing',
            'authorization' => 'customers_authorization',
            'gender' => 'customers_gender', 'dob' => 'customers_dob'];
        $data = [];
        foreach ($map as $api => $col) {
            if (array_key_exists($api, $body)) $data[$col] = $body[$api];
        }
        if (isset($data['customers_email_address'])) {
            $email = trim((string)$data['customers_email_address']);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('A valid email is required');
            }
            $dup = $db->Execute("SELECT customers_id FROM " . TABLE_CUSTOMERS
                . " WHERE customers_email_address='" . zen_db_input($email)
                . "' AND customers_id<>$id LIMIT 1");
            if (!$dup->EOF) {
                throw new InvalidArgumentException('Another customer already uses that email');
            }
            $data['customers_email_address'] = $email;
        }
        $ab = $this->tbl('TABLE_ADDRESS_BOOK', 'address_book');
        foreach ((array)($body['addresses'] ?? []) as $a) {
            if (!is_array($a) || !$this->tableExists($ab)) continue;
            $aid = (int)($a['address_book_id'] ?? $a['id'] ?? 0);
            if (!empty($a['delete']) && $aid > 0) {
                $db->Execute("DELETE FROM $ab WHERE address_book_id=$aid AND customers_id=$id");
                continue;
            }
            $row = ['customers_id' => $id,
                'entry_gender' => substr((string)($a['entry_gender'] ?? ''), 0, 1),
                'entry_company' => substr(trim((string)($a['entry_company'] ?? '')), 0, 255),
                'entry_firstname' => substr(trim((string)($a['entry_firstname'] ?? '')), 0, 255),
                'entry_lastname' => substr(trim((string)($a['entry_lastname'] ?? '')), 0, 255),
                'entry_street_address' => substr(trim((string)($a['entry_street_address'] ?? '')), 0, 255),
                'entry_suburb' => substr(trim((string)($a['entry_suburb'] ?? '')), 0, 255),
                'entry_postcode' => substr(trim((string)($a['entry_postcode'] ?? '')), 0, 32),
                'entry_city' => substr(trim((string)($a['entry_city'] ?? '')), 0, 255),
                'entry_state' => substr(trim((string)($a['entry_state'] ?? '')), 0, 255),
                'entry_country_id' => max(0, (int)($a['entry_country_id'] ?? 0)),
                'entry_zone_id' => max(0, (int)($a['entry_zone_id'] ?? 0))];
            if ($aid > 0) {
                $this->updateFiltered($ab, "address_book_id=$aid AND customers_id=$id", $row);
            } else {
                $aid = $this->insertFiltered($ab, $row);
            }
            if (!empty($a['default']) && $aid > 0) {
                $data['customers_default_address_id'] = $aid;
            }
        }
        if (array_key_exists('default_address_id', $body)) {
            $data['customers_default_address_id'] = max(0, (int)$body['default_address_id']);
        }
        if ($data !== []) $this->updateFiltered(TABLE_CUSTOMERS, "customers_id=$id", $data);
        $this->log('customer_save', "customer $id");
        return $this->customerDetail($id);
    }

    /** Email one customer from Store Manager (audit-logged). */
    public function customerEmail(array $body): array
    {
        global $db;
        $id = (int)($body['id'] ?? 0);
        $r = $db->Execute("SELECT customers_firstname, customers_lastname,"
            . " customers_email_address FROM " . TABLE_CUSTOMERS
            . " WHERE customers_id=$id LIMIT 1");
        if ($r->EOF) throw new InvalidArgumentException("Customer $id not found");
        $to = trim((string)($body['to'] ?? '')) ?: (string)$r->fields['customers_email_address'];
        $subject = trim((string)($body['subject'] ?? ''));
        $text = (string)($body['body'] ?? '');
        if ($subject === '' || trim($text) === '') {
            throw new InvalidArgumentException('Subject and message are required');
        }
        $name = trim($r->fields['customers_firstname'] . ' ' . $r->fields['customers_lastname']);
        [$sent, $via] = $this->sendEmail($to, $subject, $text, $name);
        $this->log('customer_email', "customer $id to $to via $via sent=" . ($sent ? 1 : 0));
        if (!$sent) throw new InvalidArgumentException("Email could not be sent via $via");
        return ['ok' => true, 'id' => $id, 'to' => $to, 'via' => $via];
    }

    // ---- Order status management ----

    public function orderStatusSave(array $body): array
    {
        global $db;
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '') throw new InvalidArgumentException('Status name is required');
        $id = (int)($body['id'] ?? 0);
        if ($id <= 0) $id = $this->nextId(TABLE_ORDERS_STATUS, 'orders_status_id');
        foreach ($this->languagesList() as $lang) {
            $lid = (int)$lang['id'];
            $rowName = $name;
            if (is_array($body['names'] ?? null) && isset($body['names'][$lid])) {
                $rowName = trim((string)$body['names'][$lid]) ?: $name;
            }
            if ($this->exists(TABLE_ORDERS_STATUS, 'orders_status_id', $id, "AND language_id=$lid")) {
                $db->Execute("UPDATE " . TABLE_ORDERS_STATUS . " SET orders_status_name='"
                    . zen_db_input(substr($rowName, 0, 64))
                    . "' WHERE orders_status_id=$id AND language_id=$lid");
            } else {
                $db->Execute("INSERT INTO " . TABLE_ORDERS_STATUS
                    . " (orders_status_id, language_id, orders_status_name) VALUES ($id, $lid, '"
                    . zen_db_input(substr($rowName, 0, 64)) . "')");
            }
        }
        $this->log('order_status_save', "status $id $name");
        return ['ok' => true, 'id' => $id];
    }

    public function orderStatusDelete(int $id): array
    {
        global $db;
        if ($id <= 0) throw new InvalidArgumentException('status id required');
        $ot = $this->tbl('TABLE_ORDERS', 'orders');
        if ($this->tableExists($ot)) {
            $r = $db->Execute("SELECT COUNT(*) AS c FROM $ot WHERE orders_status=$id");
            if ((int)$r->fields['c'] > 0) {
                throw new InvalidArgumentException(
                    'Orders still use this status — move them first');
            }
        }
        $db->Execute("DELETE FROM " . TABLE_ORDERS_STATUS . " WHERE orders_status_id=$id");
        $this->log('order_status_delete', "status $id");
        return ['ok' => true, 'deleted' => $id];
    }

    // ---- Reports: date range + named reports, aggregated on the server ----

    /**
     * Named reports over a date range. Aggregation runs here on the
     * server (orders in range only), revenue excludes cancelled-like
     * statuses by name, matching reports().
     */
    public function reportsRange(array $body): array
    {
        global $db;
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($body['from'] ?? ''))
            ? (string)$body['from'] : date('Y-m-d', strtotime('-30 days'));
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($body['to'] ?? ''))
            ? (string)$body['to'] : date('Y-m-d');
        if ($from > $to) [$from, $to] = [$to, $from];
        $statusNames = [];
        $sr = $db->Execute("SELECT orders_status_id, orders_status_name FROM "
            . TABLE_ORDERS_STATUS . " WHERE language_id=" . $this->languageId());
        while (!$sr->EOF) {
            $statusNames[(int)$sr->fields['orders_status_id']]
                = (string)$sr->fields['orders_status_name'];
            $sr->MoveNext();
        }
        $onlyStatuses = array_filter(array_map('intval', (array)($body['status_ids'] ?? [])));
        $ot = $this->tbl('TABLE_ORDERS', 'orders');
        $orders = [];
        if ($this->tableExists($ot)) {
            $r = $db->Execute("SELECT orders_id, customers_id, customers_name,"
                . " customers_email_address, date_purchased, orders_status, order_total,"
                . " order_tax, payment_method, shipping_method, delivery_state,"
                . " delivery_country FROM $ot"
                . " WHERE date_purchased>='$from 00:00:00'"
                . " AND date_purchased<='$to 23:59:59' ORDER BY orders_id");
            while (!$r->EOF) { $orders[] = $r->fields; $r->MoveNext(); }
        }
        $revenue = 0.0; $tax = 0.0; $count = 0; $excluded = 0;
        $byDay = []; $byMonth = []; $byStatus = []; $byCustomer = [];
        $byPayment = []; $byShipping = []; $byState = []; $byCountry = [];
        $orderIds = [];
        foreach ($orders as $o) {
            $sid = (int)$o['orders_status'];
            if ($onlyStatuses !== [] && !in_array($sid, $onlyStatuses, true)) continue;
            $sname = $statusNames[$sid] ?? (string)$sid;
            $isRev = self::isRevenueStatusName($sname);
            $total = (float)$o['order_total'];
            $byStatus[$sname] ??= ['status' => $sname, 'orders' => 0, 'total' => 0.0];
            $byStatus[$sname]['orders']++;
            $byStatus[$sname]['total'] = round($byStatus[$sname]['total'] + $total, 2);
            if (!$isRev) { $excluded++; continue; }
            $count++; $revenue += $total; $tax += (float)($o['order_tax'] ?? 0);
            $orderIds[(int)$o['orders_id']] = true;
            $day = substr((string)$o['date_purchased'], 0, 10);
            $month = substr($day, 0, 7);
            foreach ([&$byDay, &$byMonth] as $i => &$bucket) {
                $k = $i === 0 ? $day : $month;
                $bucket[$k] ??= ['period' => $k, 'orders' => 0, 'total' => 0.0];
                $bucket[$k]['orders']++;
                $bucket[$k]['total'] = round($bucket[$k]['total'] + $total, 2);
            }
            unset($bucket);
            $cid = (int)$o['customers_id'];
            $byCustomer[$cid] ??= ['id' => $cid, 'name' => (string)$o['customers_name'],
                'email' => (string)$o['customers_email_address'], 'orders' => 0, 'total' => 0.0];
            $byCustomer[$cid]['orders']++;
            $byCustomer[$cid]['total'] = round($byCustomer[$cid]['total'] + $total, 2);
            foreach (['payment_method' => &$byPayment, 'shipping_method' => &$byShipping,
                      'delivery_state' => &$byState, 'delivery_country' => &$byCountry]
                     as $field => &$bucket) {
                $k = trim((string)($o[$field] ?? '')) ?: '(blank)';
                $bucket[$k] ??= ['name' => $k, 'orders' => 0, 'total' => 0.0];
                $bucket[$k]['orders']++;
                $bucket[$k]['total'] = round($bucket[$k]['total'] + $total, 2);
            }
            unset($bucket);
        }
        // Product / category / manufacturer sales from order lines.
        $byProduct = []; $byCategory = []; $byManufacturer = [];
        $op = $this->tbl('TABLE_ORDERS_PRODUCTS', 'orders_products');
        if ($orderIds !== [] && $this->tableExists($op)) {
            $ids = implode(',', array_map('intval', array_keys($orderIds)));
            $r = $db->Execute("SELECT orders_id, products_id, products_model,"
                . " products_name, final_price, products_quantity FROM $op"
                . " WHERE orders_id IN ($ids)");
            $catOf = []; $manOf = [];
            while (!$r->EOF) {
                $f = $r->fields;
                $pid = (int)$f['products_id'];
                $qty = (float)$f['products_quantity'];
                $rev = round($qty * (float)$f['final_price'], 2);
                $byProduct[$pid] ??= ['id' => $pid, 'model' => (string)$f['products_model'],
                    'name' => (string)$f['products_name'], 'qty' => 0.0, 'revenue' => 0.0];
                $byProduct[$pid]['qty'] += $qty;
                $byProduct[$pid]['revenue'] = round($byProduct[$pid]['revenue'] + $rev, 2);
                if (!array_key_exists($pid, $catOf)) {
                    $catOf[$pid] = [];
                    $cr = $db->Execute("SELECT categories_id FROM "
                        . TABLE_PRODUCTS_TO_CATEGORIES . " WHERE products_id=$pid");
                    while (!$cr->EOF) { $catOf[$pid][] = (int)$cr->fields['categories_id']; $cr->MoveNext(); }
                    $manOf[$pid] = 0;
                    $pr = $db->Execute("SELECT manufacturers_id FROM " . TABLE_PRODUCTS
                        . " WHERE products_id=$pid LIMIT 1");
                    if (!$pr->EOF) $manOf[$pid] = (int)$pr->fields['manufacturers_id'];
                }
                foreach ($catOf[$pid] as $cid2) {
                    $byCategory[$cid2] ??= ['id' => $cid2, 'qty' => 0.0, 'revenue' => 0.0];
                    $byCategory[$cid2]['qty'] += $qty;
                    $byCategory[$cid2]['revenue'] = round($byCategory[$cid2]['revenue'] + $rev, 2);
                }
                $mid = $manOf[$pid];
                $byManufacturer[$mid] ??= ['id' => $mid, 'qty' => 0.0, 'revenue' => 0.0];
                $byManufacturer[$mid]['qty'] += $qty;
                $byManufacturer[$mid]['revenue'] = round($byManufacturer[$mid]['revenue'] + $rev, 2);
                $r->MoveNext();
            }
        }
        $sortDesc = static function (array $rows, string $key): array {
            $rows = array_values($rows);
            usort($rows, static fn($a, $b) => $b[$key] <=> $a[$key]);
            return $rows;
        };
        ksort($byDay); ksort($byMonth);
        return ['ok' => true, 'from' => $from, 'to' => $to,
            'summary' => ['orders' => $count, 'revenue' => round($revenue, 2),
                'tax' => round($tax, 2),
                'average_order' => $count ? round($revenue / $count, 2) : 0.0,
                'excluded_orders' => $excluded],
            'sales_by_day' => array_values($byDay),
            'sales_by_month' => array_values($byMonth),
            'orders_by_status' => $sortDesc($byStatus, 'orders'),
            'top_customers' => array_slice($sortDesc($byCustomer, 'total'), 0, 50),
            'top_products' => array_slice($sortDesc($byProduct, 'revenue'), 0, 50),
            'sales_by_category' => $sortDesc($byCategory, 'revenue'),
            'sales_by_manufacturer' => $sortDesc($byManufacturer, 'revenue'),
            'sales_by_payment' => $sortDesc($byPayment, 'total'),
            'sales_by_shipping' => $sortDesc($byShipping, 'total'),
            'sales_by_state' => $sortDesc($byState, 'total'),
            'sales_by_country' => $sortDesc($byCountry, 'total')];
    }

    // ---- Raw editor: insert / delete / DDL (guarded, audit-logged) ----

    private function rawGuardTable(string $table): string
    {
        $resolved = $this->resolveTable($table);
        if ($resolved === null) throw new InvalidArgumentException("Table '$table' does not exist");
        return $resolved;
    }

    public function rawInsert(array $body): array
    {
        $table = $this->rawGuardTable((string)($body['table'] ?? ''));
        $values = is_array($body['values'] ?? null) ? $body['values'] : [];
        if ($values === []) throw new InvalidArgumentException('No values to insert');
        $cols = $this->tableColumns($table);
        $data = [];
        foreach ($values as $col => $value) {
            $col = (string)$col;
            if (!isset($cols[$col])) throw new InvalidArgumentException("Column $col does not exist on $table");
            if (self::isSecretColumn($col)) {
                throw new InvalidArgumentException("Column $col is secret-named and cannot be written via the API");
            }
            $data[$col] = $value;
        }
        $id = $this->insertFiltered($table, $data);
        $this->log('raw_insert', "$table id $id");
        return ['ok' => true, 'table' => $table, 'id' => $id];
    }

    public function rawDelete(array $body): array
    {
        global $db;
        if (($body['confirm'] ?? '') !== 'DELETE_ROW') {
            throw new InvalidArgumentException('Type DELETE_ROW to confirm raw row deletion');
        }
        $table = $this->rawGuardTable((string)($body['table'] ?? ''));
        $pk = is_array($body['pk'] ?? null) ? $body['pk'] : [];
        if ($pk === []) throw new InvalidArgumentException('Primary key required');
        $cols = $this->tableColumns($table);
        $where = [];
        foreach ($pk as $col => $value) {
            $col = (string)$col;
            if (!isset($cols[$col])) throw new InvalidArgumentException("Column $col does not exist on $table");
            $where[] = "`$col`=" . $this->fieldLiteral($cols[$col], $value, $col);
        }
        $clause = implode(' AND ', $where);
        $check = $db->Execute("SELECT * FROM `$table` WHERE $clause LIMIT 2");
        if ($check->EOF) throw new InvalidArgumentException('Row not found');
        $check->MoveNext();
        if (!$check->EOF) {
            throw new InvalidArgumentException('That key matches more than one row — refusing');
        }
        $db->Execute("DELETE FROM `$table` WHERE $clause");
        $this->log('raw_delete', "$table $clause");
        return ['ok' => true, 'table' => $table, 'deleted' => 1];
    }

    /**
     * Guarded DDL for the raw editor: add/drop/rename column, create
     * index, rename table. Structured input only — no free-form DDL
     * string ever reaches the database. Typed confirm required; the
     * plugin's own tables and secret columns are off limits.
     */
    public function rawDdl(array $body): array
    {
        global $db;
        if (($body['confirm'] ?? '') !== 'DDL') {
            throw new InvalidArgumentException('Type DDL to confirm a schema change');
        }
        $op = (string)($body['op'] ?? '');
        $table = $this->rawGuardTable((string)($body['table'] ?? ''));
        if (str_contains($table, 'zenx_store_manager')) {
            throw new InvalidArgumentException('Store Manager tables cannot be altered here');
        }
        $ident = static function (string $name, string $what): string {
            $name = trim($name);
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name)) {
                throw new InvalidArgumentException("$what must be a plain identifier (letters, digits, underscore)");
            }
            return $name;
        };
        $types = ['varchar(255)', 'varchar(64)', 'text', 'int', 'bigint',
            'decimal(15,4)', 'float', 'tinyint', 'datetime', 'date'];
        $sql = '';
        if ($op === 'add_column') {
            $col = $ident((string)($body['column'] ?? ''), 'Column');
            if (self::isSecretColumn($col)) {
                throw new InvalidArgumentException('Secret-named columns cannot be added via the API');
            }
            $type = strtolower(trim((string)($body['type'] ?? 'varchar(255)')));
            if (!in_array($type, $types, true)) {
                throw new InvalidArgumentException('Type must be one of: ' . implode(', ', $types));
            }
            $null = !empty($body['nullable']) ? 'NULL' : 'NOT NULL';
            $default = '';
            if (array_key_exists('default', $body) && $body['default'] !== null && $body['default'] !== '') {
                $default = is_numeric($body['default'])
                    ? ' DEFAULT ' . (float)$body['default']
                    : " DEFAULT '" . zen_db_input((string)$body['default']) . "'";
            }
            $sql = "ALTER TABLE `$table` ADD COLUMN `$col` $type $null$default";
        } elseif ($op === 'drop_column') {
            $col = $ident((string)($body['column'] ?? ''), 'Column');
            $cols = $this->tableColumns($table);
            if (!isset($cols[$col])) throw new InvalidArgumentException("Column $col does not exist");
            if (($cols[$col]['key'] ?? '') === 'PRI') {
                throw new InvalidArgumentException('Primary-key columns cannot be dropped here');
            }
            $sql = "ALTER TABLE `$table` DROP COLUMN `$col`";
        } elseif ($op === 'rename_column') {
            $col = $ident((string)($body['column'] ?? ''), 'Column');
            $new = $ident((string)($body['new_column'] ?? ''), 'New column');
            $cols = $this->tableColumns($table);
            if (!isset($cols[$col])) throw new InvalidArgumentException("Column $col does not exist");
            $sql = "ALTER TABLE `$table` RENAME COLUMN `$col` TO `$new`";
        } elseif ($op === 'add_index') {
            $colsIn = array_map(static fn($c) => trim((string)$c), (array)($body['columns'] ?? []));
            if ($colsIn === []) throw new InvalidArgumentException('Index columns required');
            $cols = $this->tableColumns($table);
            foreach ($colsIn as $c) {
                $ident($c, 'Index column');
                if (!isset($cols[$c])) throw new InvalidArgumentException("Column $c does not exist");
            }
            $name = $ident((string)($body['index'] ?? ('idx_' . implode('_', $colsIn))), 'Index name');
            $unique = !empty($body['unique']) ? 'UNIQUE ' : '';
            $sql = "CREATE {$unique}INDEX `$name` ON `$table` (`" . implode('`,`', $colsIn) . '`)';
        } elseif ($op === 'rename_table') {
            $new = $ident((string)($body['new_table'] ?? ''), 'New table');
            $sql = "RENAME TABLE `$table` TO `$new`";
        } else {
            throw new InvalidArgumentException('op must be add_column, drop_column, rename_column, add_index or rename_table');
        }
        $db->Execute($sql);
        $this->schemaCache = [];
        $this->log('raw_ddl', $sql);
        return ['ok' => true, 'op' => $op, 'table' => $table, 'sql' => $sql];
    }

    /** Relevancy score for product search (exact > prefix > contains). */
    public static function searchScore(string $q, array $row): int
    {
        $lower = static fn(string $x): string => function_exists('mb_strtolower')
            ? mb_strtolower($x) : strtolower($x);
        $q = $lower(trim($q));
        if ($q === '') return 0;
        $score = 0;
        $model = $lower((string)($row['model'] ?? ''));
        $name = $lower((string)($row['name'] ?? ''));
        $barcode = $lower((string)($row['barcode'] ?? ''));
        $desc = $lower(strip_tags((string)($row['description'] ?? '')));
        $man = $lower((string)($row['manufacturer'] ?? ''));
        if ((string)($row['id'] ?? '') === $q) $score += 100;
        if ($model === $q) $score += 90;
        elseif (str_starts_with($model, $q)) $score += 60;
        elseif (str_contains($model, $q)) $score += 40;
        if ($barcode === $q && $q !== '') $score += 85;
        elseif ($barcode !== '' && str_contains($barcode, $q)) $score += 35;
        if (str_starts_with($name, $q)) $score += 50;
        elseif (str_contains($name, $q)) $score += 30;
        foreach (preg_split('/\s+/', $q) ?: [] as $word) {
            if ($word === '') continue;
            if (str_contains($name, $word)) $score += 8;
            if (str_contains($desc, $word)) $score += 3;
            if (str_contains($man, $word)) $score += 5;
        }
        if (!empty($row['status'])) $score += 2;
        return $score;
    }



    /**
     * Order-editor completeness: billing/delivery/customer addresses,
     * coupon code + amount, and an explicit tax override. Totals rows
     * other than the one being replaced are preserved; ot_total is the
     * sum of the remaining rows. No-op when none of the keys are sent.
     */
    private function orderCoreAdjust(int $id, array $body): array
    {
        global $db;
        $orders = $this->tbl('TABLE_ORDERS', 'orders');
        $data = [];
        $addrSrc = is_array($body['addresses'] ?? null) ? $body['addresses'] : $body;
        foreach (['customer' => 'customers', 'delivery' => 'delivery',
                  'billing' => 'billing'] as $key => $prefix) {
            if (!is_array($addrSrc[$key] ?? null)) continue;
            $a = $this->normalizeAddress($addrSrc[$key]);
            $data[$prefix . '_name'] = $a['name'];
            $data[$prefix . '_company'] = $a['company'];
            $data[$prefix . '_street_address'] = $a['street_address'];
            $data[$prefix . '_suburb'] = $a['suburb'];
            $data[$prefix . '_city'] = $a['city'];
            $data[$prefix . '_postcode'] = $a['postcode'];
            $data[$prefix . '_state'] = $a['state'];
            $data[$prefix . '_country'] = $a['country'];
        }
        if (array_key_exists('coupon_code', $body)) {
            $data['coupon_code'] = substr(trim((string)$body['coupon_code']), 0, 32);
        }
        if (array_key_exists('email', $body)) {
            $data['customers_email_address'] = substr(trim((string)$body['email']), 0, 255);
        }
        if (array_key_exists('telephone', $body)) {
            $data['customers_telephone'] = substr(trim((string)$body['telephone']), 0, 32);
        }
        $touchTotals = array_key_exists('coupon_amount', $body)
            || array_key_exists('tax_override', $body)
            || array_key_exists('discount_amount', $body);
        if ($data === [] && !$touchTotals) return [];
        if ($data !== []) {
            $data['last_modified'] = date('Y-m-d H:i:s');
            $this->updateFiltered($orders, "orders_id=$id", $data);
        }
        if (!$touchTotals) return ['addresses_updated' => true];
        $ot = $this->tbl('TABLE_ORDERS_TOTAL', 'orders_total');
        if (!$this->tableExists($ot)) return [];
        $rows = [];
        $r = $db->Execute("SELECT * FROM $ot WHERE orders_id=$id ORDER BY sort_order, orders_total_id");
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        $replace = [];
        if (array_key_exists('coupon_amount', $body)) {
            $amt = round(max(0.0, (float)$body['coupon_amount']), 2);
            $code = trim((string)($body['coupon_code'] ?? ''));
            $replace['ot_coupon'] = $amt > 0
                ? ['title' => 'Discount Coupon' . ($code !== '' ? ": $code" : '') . ':',
                   'value' => -$amt, 'sort_order' => 260] : null;
        }
        if (array_key_exists('discount_amount', $body)) {
            $disc = round(max(0.0, (float)$body['discount_amount']), 2);
            $replace['ot_discount'] = $disc > 0
                ? ['title' => 'Discount:', 'value' => -$disc, 'sort_order' => 850] : null;
        }
        if (array_key_exists('tax_override', $body)) {
            $tax = round(max(0.0, (float)$body['tax_override']), 2);
            $replace['ot_tax'] = $tax > 0
                ? ['title' => 'Tax:', 'value' => $tax, 'sort_order' => 300] : null;
            $data2 = ['order_tax' => $tax];
            $this->updateFiltered($orders, "orders_id=$id", $data2);
        }
        $kept = [];
        foreach ($rows as $row) {
            if (($row['class'] ?? '') === 'ot_total') continue;
            if (array_key_exists((string)$row['class'], $replace)) continue;
            $kept[] = $row;
        }
        foreach ($replace as $class => $new) {
            if ($new === null) continue;
            $kept[] = ['orders_id' => $id, 'title' => $new['title'],
                'text' => number_format($new['value'], 2), 'value' => $new['value'],
                'class' => $class, 'sort_order' => $new['sort_order']];
        }
        usort($kept, static fn($a, $b) => (int)$a['sort_order'] <=> (int)$b['sort_order']);
        $total = 0.0;
        foreach ($kept as $row) $total += (float)$row['value'];
        $total = round($total, 2);
        $db->Execute("DELETE FROM $ot WHERE orders_id=$id");
        foreach ($kept as $row) {
            $this->insertFiltered($ot, ['orders_id' => $id,
                'title' => (string)$row['title'],
                'text' => (string)($row['text'] ?? number_format((float)$row['value'], 2)),
                'value' => (float)$row['value'], 'class' => (string)$row['class'],
                'sort_order' => (int)$row['sort_order']]);
        }
        $this->insertFiltered($ot, ['orders_id' => $id, 'title' => 'Total:',
            'text' => number_format($total, 2), 'value' => $total,
            'class' => 'ot_total', 'sort_order' => 999]);
        $this->updateFiltered($orders, "orders_id=$id",
            ['order_total' => $total, 'last_modified' => date('Y-m-d H:i:s')]);
        $this->log('order_core_adjust', "order $id total $total");
        return ['total' => $total];
    }

    public function rawTables(): array
    {
        global $db;
        $items = [];
        try {
            $r = $db->Execute("SHOW TABLE STATUS");
            while (!$r->EOF) {
                $f = $r->fields;
                $items[] = ['name' => (string)$f['Name'], 'table' => (string)$f['Name'],
                    'rows' => isset($f['Rows']) ? (int)$f['Rows'] : null,
                    'engine' => (string)($f['Engine'] ?? '')];
                $r->MoveNext();
                if (count($items) >= 1000) break;
            }
        } catch (Throwable $e) {
            foreach (array_slice($this->allTables(), 0, 1000) as $t) {
                $items[] = ['name' => $t, 'table' => $t, 'rows' => null, 'engine' => ''];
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
