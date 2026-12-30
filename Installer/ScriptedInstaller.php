<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Order Payments installer.
 * Creates the audit/settings tables, seeds tender types, and registers
 * the Tools > Order Payments settings page. Existing ledger rows are copied from legacy so_* tables if present;
 * old tables are never dropped.
 * @license GNU General Public License v2.0
 */
class ScriptedInstaller extends ScriptedInstallBase
{

    /** Rename legacy (pre-zenx_) tables to zenx_ names, preserving data.
     *  Runs on install/upgrade before schema creation. If both legacy and
     *  zenx_ tables exist, nothing is renamed or dropped. */
    private function zenxRenameLegacyTables(): void
    {
        global $db;
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $map = ['jns_order_payments_audit' => 'zenx_order_payments_audit', 'jns_order_payments_settings' => 'zenx_order_payments_settings'];
        $exists = function (string $t) use ($db): bool {
            $r = $db->Execute("SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='" . zen_db_input($t) . "'");
            return (int)$r->fields['c'] > 0;
        };
        foreach ($map as $legacy => $new) {
            foreach (array_unique([$prefix . $legacy, $legacy]) as $from) {
                $to = $prefix . $new;
                if ($from !== $to && $exists($from) && !$exists($to) && !$exists($new)) {
                    $db->Execute("RENAME TABLE `" . $from . "` TO `" . $to . "`");
                    break;
                }
            }
        }
    }

    /**
     * v1.0.6 rename migration. Releases up to v1.0.5 shipped under
     * the legacy plugin folder/identity named in $legacy below;
     * v1.0.6 ships as ZenxOrderPayments with zenx_* names throughout.
     * Configuration keys, tables and stored data did not change, so
     * all merchant settings and data carry over untouched. This
     * removes the legacy plugin registration and admin page(s),
     * moves admin-profile access to the new page key, and rewrites
     * any stored set_function strings that named renamed helpers.
     * The legacy strings in this one method are the only place the
     * old identity remains in the package, and they exist solely to
     * find and migrate it. After installing v1.0.6 the old plugin
     * folder can be deleted.
     */
    private function migrateRenamedPlugin(): void
    {
        global $db;
        $legacy = [
            'unique_key' => 'JnsOrderPayments',
            'page_keys' => ['toolsJnsOrderPayments'],
            'set_function' => [],
        ];
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $tableExists = static function (string $table) use ($db): bool {
            $row = $db->Execute(
                "SELECT TABLE_NAME FROM information_schema.TABLES" .
                " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .
                zen_db_input($table) . "' LIMIT 1"
            );
            return !$row->EOF;
        };
        $pluginTable = defined('TABLE_PLUGIN_CONTROL')
            ? TABLE_PLUGIN_CONTROL : $prefix . 'plugin_control';
        if ($tableExists($pluginTable)) {
            $db->Execute(
                "DELETE FROM " . $pluginTable .
                " WHERE unique_key = '" . zen_db_input($legacy['unique_key']) . "'"
            );
        }
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES : $prefix . 'admin_pages_to_profiles';
        foreach ($legacy['page_keys'] as $legacyPage) {
            if ($tableExists($profilesTable)) {
                $db->Execute(
                    "INSERT IGNORE INTO " . $profilesTable . " (profile_id, page_key)" .
                    " SELECT profile_id, 'toolsZenxOrderPayments' FROM " . $profilesTable .
                    " WHERE page_key = '" . zen_db_input($legacyPage) . "'"
                );
                $db->Execute(
                    "DELETE FROM " . $profilesTable .
                    " WHERE page_key = '" . zen_db_input($legacyPage) . "'"
                );
            }
        }
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages($legacy['page_keys']);
        }
        $configTable = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION : $prefix . 'configuration';
        if ($tableExists($configTable)) {
            foreach ($legacy['set_function'] as $oldFn => $newFn) {
                $db->Execute(
                    "UPDATE " . $configTable .
                    " SET set_function = REPLACE(set_function, '" .
                    zen_db_input($oldFn) . "', '" . zen_db_input($newFn) . "')" .
                    " WHERE set_function LIKE '%" . zen_db_input($oldFn) . "%'"
                );
            }
        }
    }

    private function registerRenamedAdminPage(): void
    {
        global $db;
        zen_deregister_admin_pages(['toolsZenxOrderPayments']);
        zen_register_admin_page('toolsZenxOrderPayments', 'BOX_TOOLS_ZENX_ORDER_PAYMENTS',
            'FILENAME_ZENX_ORDER_PAYMENTS', '', 'tools', 'Y', 32);
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES
            : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'admin_pages_to_profiles';
        $db->Execute("INSERT IGNORE INTO " . $profilesTable .
            " (profile_id, page_key) VALUES (1, 'toolsZenxOrderPayments')");
    }

    protected function executeInstall()
    {
        $this->migrateRenamedPlugin();
        $this->zenxRenameLegacyTables();
        global $db;
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/admin/includes/classes/ZenxOrderPaymentsManager.php';
        ZenxOrderPaymentsManager::ensureSchema();
        zen_deregister_admin_pages(['toolsZenxOrderPayments']);
        zen_register_admin_page('toolsZenxOrderPayments', 'BOX_TOOLS_ZENX_ORDER_PAYMENTS',
            'FILENAME_ZENX_ORDER_PAYMENTS', '', 'tools', 'Y', 32);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES .
            " (profile_id, page_key) VALUES (1, 'toolsZenxOrderPayments')");
        parent::executeInstall();
    }

    protected function executeUpgrade($oldVersion = null)
    {
        $this->migrateRenamedPlugin();
        $this->registerRenamedAdminPage();
        $this->zenxRenameLegacyTables();
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/admin/includes/classes/ZenxOrderPaymentsManager.php';
        ZenxOrderPaymentsManager::ensureSchema();
        parent::executeUpgrade($oldVersion);
    }

    protected function executeUninstall()
    {
        // Keep payment ledger + audit data on uninstall.
        zen_deregister_admin_pages(['toolsZenxOrderPayments']);
        parent::executeUninstall();
    }
}
