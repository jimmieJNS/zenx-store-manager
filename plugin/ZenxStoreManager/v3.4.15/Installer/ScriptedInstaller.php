<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Store Manager installer. Starts DISABLED with no token:
 * an admin must enable it and generate a token under
 * Tools > zenX Store Manager before the desktop app can connect.
 * Upgrading migrates the old single token hash into zenx_store_manager_tokens
 * as a named token (existing connections keep working; add more named tokens
 * per device/person in admin, each independently revocable).
 * Uninstall removes everything the plugin created in the database:
 * all five tables (zenx_store_manager_log, zenx_sm_books_map,
 * zenx_store_manager_tokens, zenx_store_manager_push_subscriptions,
 * zenx_store_manager_push_sent), its configuration keys and settings
 * group, and the admin page registration. Database backup files the
 * plugin wrote to the backups folder are NOT deleted (they are the
 * owner's backups) - delete that folder manually if unwanted.
 * Upgrading preserves existing tokens, settings and data: install is
 * idempotent and only adds missing schema/settings.
 */
class ScriptedInstaller extends ScriptedInstallBase
{
    private function manager(): ZenxStoreManager
    {
        require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxStoreManager.php';
        return new ZenxStoreManager();
    }


    /**
     * Rename migration: releases before this version shipped under the
     * legacy plugin folder/identity named in $legacy below; this release
     * ships as ZenxStoreManager with zenx_* names throughout. Configuration keys,
     * tables, settings, data and tokens are preserved (dual-read where
     * a stored key still carries the legacy prefix). This removes the
     * legacy plugin registration (plugin_control + versions), moves
     * admin-profile access to the new page key(s), deregisters the
     * legacy admin page(s), and rewrites any stored set_function
     * strings that named legacy helpers. The legacy strings in this
     * one method exist solely to find and migrate them. After
     * installing this version the old plugin folder can be deleted.
     */
    private function migrateRenamedPlugin(): void
    {
        global $db;
        $legacy = ['unique_key' => 'JnsStoreManager', 'page_keys' => [], 'set_function' => []];
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $tableExists = function (string $t) use ($db): bool {
            $r = $db->Execute("SELECT COUNT(*) AS c FROM information_schema.TABLES"
                . " WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='" . $db->prepare_input($t) . "'");
            return (int)$r->fields['c'] > 0;
        };
        foreach (['plugin_control', 'plugin_control_versions'] as $suffix) {
            $table = $prefix . $suffix;
            if ($tableExists($table)) {
                $db->Execute("DELETE FROM " . $table
                    . " WHERE unique_key = '" . $db->prepare_input($legacy['unique_key']) . "'");
            }
        }
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES : $prefix . 'admin_pages_to_profiles';
        foreach ($legacy['page_keys'] as $oldKey => $newKey) {
            if ($tableExists($profilesTable)) {
                if ($newKey !== '') {
                    $db->Execute("INSERT IGNORE INTO " . $profilesTable . " (profile_id, page_key)"
                        . " SELECT profile_id, '" . $db->prepare_input($newKey) . "' FROM " . $profilesTable
                        . " WHERE page_key = '" . $db->prepare_input($oldKey) . "'");
                }
                $db->Execute("DELETE FROM " . $profilesTable
                    . " WHERE page_key = '" . $db->prepare_input($oldKey) . "'");
            }
            if (function_exists('zen_deregister_admin_pages')) {
                zen_deregister_admin_pages([$oldKey]);
            }
        }
        if (!empty($legacy['set_function'])) {
            $configTable = defined('TABLE_CONFIGURATION')
                ? TABLE_CONFIGURATION : $prefix . 'configuration';
            $rows = $db->Execute("SELECT configuration_id, set_function FROM " . $configTable
                . " WHERE set_function LIKE '%jns%'");
            while (!$rows->EOF) {
                $sf = str_replace(array_keys($legacy['set_function']),
                    array_values($legacy['set_function']),
                    (string)$rows->fields['set_function']);
                if ($sf !== (string)$rows->fields['set_function']) {
                    $db->Execute("UPDATE " . $configTable . " SET set_function = '"
                        . $db->prepare_input($sf) . "' WHERE configuration_id = "
                        . (int)$rows->fields['configuration_id']);
                }
                $rows->MoveNext();
            }
        }
    }

    /** True when a pre-rename legacy JNS_ configuration row exists, so
     *  the installer must not insert a ZENX_ default that would shadow
     *  the merchant's preserved value (dual-read handles the rest). */
    private function zenxLegacyConfigExists(string $key): bool
    {
        global $db;
        if (strpos($key, 'ZENX_') !== 0) return false;
        $legacy = 'JNS_' . substr($key, 5);
        $configTable = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION
            : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'configuration';
        $r = $db->Execute("SELECT configuration_id FROM " . $configTable
            . " WHERE configuration_key = '" . $db->prepare_input($legacy) . "' LIMIT 1");
        return !$r->EOF;
    }

    protected function executeInstall()
    {
        $this->migrateRenamedPlugin();
        global $db;
        $manager = $this->manager();
        $manager->ensureSchema();
        $groupId = $manager->configGroupId();
        $defs = [
            'ENABLED' => ['Enable desktop API', '0', 'Managed in Tools > zenX Store Manager.'],
            'TOKEN_HASH' => ['Legacy access token hash', '', 'Pre-v3.3.0 single-token SHA-256, migrated into zenx_store_manager_tokens and kept as an auth fallback until that token is revoked. Managed in Tools > zenX Store Manager.'],
            'LAST_SYNC' => ['Last desktop sync', '', 'Last time the desktop app pushed or pulled.'],
            'PUSH_VAPID_PUBLIC' => ['Push VAPID public key', '', 'Web Push public key for Mobile new-order notifications. Managed automatically.'],
            'PUSH_VAPID_PRIVATE' => ['Push VAPID private key', '', 'Web Push private key. Managed automatically; never share.'],
            'PUSH_LAST_ORDER_ID' => ['Push last order ID', '', 'New-order push baseline. Managed automatically.'],
            'PUSH_LAST_SWEEP' => ['Push last sweep', '', 'New-order push catch-up timestamp. Managed automatically.'],
        ];
        $sort = 10;
        foreach ($defs as $key => [$title, $default, $desc]) {
            if ($manager->config($key) === null) {
                $this->addConfigurationKey(ZenxStoreManager::PREFIX . $key, [
                    'configuration_title' => $title,
                    'configuration_value' => $default,
                    'configuration_description' => $desc,
                    'configuration_group_id' => $groupId,
                    'sort_order' => $sort,
                ]);
            }
            $sort += 10;
        }
        // v3.2.0 auto-backup settings (added only when missing; upgrade-safe).
        foreach ([
            'ZENX_SM_AUTOBACKUP_ENABLED' => ['Store Manager auto-backup enabled', '0'],
            'ZENX_SM_AUTOBACKUP_FREQUENCY' => ['Store Manager auto-backup frequency', 'daily'],
            'ZENX_SM_AUTOBACKUP_KEEP' => ['Store Manager auto-backup keep count', '7'],
            'ZENX_SM_AUTOBACKUP_LAST_RUN' => ['Store Manager auto-backup last run', ''],
        ] as $key => [$title, $default]) {
            $exists = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_key='" . $key . "' LIMIT 1");
            if ($exists->EOF) {
                $this->addConfigurationKey($key, [
                    'configuration_title' => $title,
                    'configuration_value' => $default,
                    'configuration_description' => 'Managed by the zenX Store Manager desktop app (tools_autobackup).',
                    'configuration_group_id' => $groupId,
                    'sort_order' => $sort,
                ]);
                $sort += 10;
            }
        }
        zen_deregister_admin_pages(['toolsZenxStoreManager']);
        zen_register_admin_page('toolsZenxStoreManager', 'BOX_TOOLS_ZENX_STORE_MANAGER',
            'FILENAME_ZENX_STORE_MANAGER', '', 'tools', 'Y', 95);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES
            . " (profile_id, page_key) VALUES (1, 'toolsZenxStoreManager')");
        parent::executeInstall();
        return true;
    }

    protected function executeUpgrade($oldVersion = null)
    {
        // Idempotent full install: rename migration, schema,
        // missing settings only, admin page registration.
        // Existing settings/data/tokens are preserved.
        $this->executeInstall();
        parent::executeUpgrade($oldVersion);
    }

    protected function executeUninstall()
    {
        global $db;
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $configTable = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION : $prefix . 'configuration';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP')
            ? TABLE_CONFIGURATION_GROUP : $prefix . 'configuration_group';
        // Remember the settings group so it can be removed once its
        // keys are gone (only if nothing else lives in it).
        $group = $db->Execute("SELECT configuration_group_id FROM " . $groupTable
            . " WHERE configuration_group_title='zenX Store Manager' LIMIT 1");
        $groupId = $group->EOF ? 0 : (int)$group->fields['configuration_group_id'];
        zen_deregister_admin_pages(['toolsZenxStoreManager']);
        $this->deleteConfigurationKeys([
            ZenxStoreManager::PREFIX . 'ENABLED',
            ZenxStoreManager::PREFIX . 'TOKEN_HASH',
            ZenxStoreManager::PREFIX . 'LAST_SYNC',
            ZenxStoreManager::PREFIX . 'PUSH_VAPID_PUBLIC',
            ZenxStoreManager::PREFIX . 'PUSH_VAPID_PRIVATE',
            ZenxStoreManager::PREFIX . 'PUSH_LAST_ORDER_ID',
            ZenxStoreManager::PREFIX . 'PUSH_LAST_SWEEP',
            'ZENX_SM_AUTOBACKUP_ENABLED',
            'ZENX_SM_AUTOBACKUP_FREQUENCY',
            'ZENX_SM_AUTOBACKUP_KEEP',
            'ZENX_SM_AUTOBACKUP_LAST_RUN',
        ]);
        if ($groupId > 0) {
            $left = $db->Execute("SELECT COUNT(*) AS c FROM " . $configTable
                . " WHERE configuration_group_id=" . $groupId);
            if ((int)$left->fields['c'] === 0) {
                $db->Execute("DELETE FROM " . $groupTable
                    . " WHERE configuration_group_id=" . $groupId);
            }
        }
        // Drop every table the plugin created (Library rule: uninstall
        // leaves nothing behind). Backup files on disk are the owner's
        // and are deliberately left in place; see README Uninstall.
        foreach ([
            'zenx_store_manager_log',
            'zenx_sm_books_map',
            'zenx_store_manager_tokens',
            'zenx_store_manager_push_subscriptions',
            'zenx_store_manager_push_sent',
        ] as $table) {
            $db->Execute("DROP TABLE IF EXISTS " . $prefix . $table);
        }
        parent::executeUninstall();
        return true;
    }
}
