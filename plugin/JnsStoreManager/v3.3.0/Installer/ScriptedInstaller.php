<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Store Manager installer (v3.3.0). Starts DISABLED with no token:
 * an admin must enable it and generate a token under
 * Tools > zenX Store Manager before the desktop app can connect.
 * Upgrading migrates the old single token hash into zenx_store_manager_tokens
 * as a named token (existing connections keep working; add more named tokens
 * per device/person in admin, each independently revocable).
 * Uninstall removes settings/menu and deletes all token rows (credentials);
 * the audit log and Zen Books sync-map tables are kept
 * (purge SQL in README).
 */
class ScriptedInstaller extends ScriptedInstallBase
{
    private function manager(): JnsStoreManager
    {
        require_once dirname(__DIR__) . '/catalog/includes/classes/JnsStoreManager.php';
        return new JnsStoreManager();
    }

    protected function executeInstall()
    {
        global $db;
        $manager = $this->manager();
        $manager->ensureSchema();
        $groupId = $manager->configGroupId();
        $defs = [
            'ENABLED' => ['Enable desktop API', '0', 'Managed in Tools > zenX Store Manager.'],
            'TOKEN_HASH' => ['Legacy access token hash', '', 'Pre-v3.3.0 single-token SHA-256, migrated into zenx_store_manager_tokens and kept as an auth fallback until that token is revoked. Managed in Tools > zenX Store Manager.'],
            'LAST_SYNC' => ['Last desktop sync', '', 'Last time the desktop app pushed or pulled.'],
        ];
        $sort = 10;
        foreach ($defs as $key => [$title, $default, $desc]) {
            if ($manager->config($key) === null) {
                $this->addConfigurationKey(JnsStoreManager::PREFIX . $key, [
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

    protected function executeUpgrade($oldVersion)
    {
        $this->executeInstall();
        parent::executeUpgrade($oldVersion);
        return true;
    }

    protected function executeUninstall()
    {
        global $db;
        $this->manager()->ensureSchema();
        // Tokens are credentials: remove them on uninstall (table kept empty).
        $db->Execute("DELETE FROM " . DB_PREFIX . "zenx_store_manager_tokens");
        zen_deregister_admin_pages(['toolsZenxStoreManager']);
        $this->deleteConfigurationKeys([
            JnsStoreManager::PREFIX . 'ENABLED',
            JnsStoreManager::PREFIX . 'TOKEN_HASH',
            JnsStoreManager::PREFIX . 'LAST_SYNC',
            'ZENX_SM_AUTOBACKUP_ENABLED',
            'ZENX_SM_AUTOBACKUP_FREQUENCY',
            'ZENX_SM_AUTOBACKUP_KEEP',
            'ZENX_SM_AUTOBACKUP_LAST_RUN',
        ]);
        parent::executeUninstall();
        return true;
    }
}
