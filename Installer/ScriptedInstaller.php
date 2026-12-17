<?php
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
    protected function executeInstall()
    {
        global $db;
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/admin/includes/classes/JnsOrderPaymentsManager.php';
        JnsOrderPaymentsManager::ensureSchema();
        zen_deregister_admin_pages(['toolsJnsOrderPayments']);
        zen_register_admin_page('toolsJnsOrderPayments', 'BOX_TOOLS_JNS_ORDER_PAYMENTS',
            'FILENAME_JNS_ORDER_PAYMENTS', '', 'customers', 'Y', 32);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES .
            " (profile_id, page_key) VALUES (1, 'toolsJnsOrderPayments')");
        parent::executeInstall();
    }

    protected function executeUninstall()
    {
        // Keep payment ledger + audit data on uninstall.
        zen_deregister_admin_pages(['toolsJnsOrderPayments']);
        parent::executeUninstall();
    }
}
