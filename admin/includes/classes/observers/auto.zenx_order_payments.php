<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Order Payments observer.
 *
 * Injects the Record Payment panel under the totals on the admin
 * order-edit page (NOTIFY_ADMIN_ORDERS_CONTENT_UNDER_PRODUCTS) and
 * handles its POST early (NOTIFY_ADMIN_ORDER_PREDISPLAY_HOOK), then
 * redirects back to the order so refresh cannot double-record.
 * No core files are modified.
 *
 * @license GNU General Public License v2.0
 */
class zcObserverZenxOrderPayments extends base
{
    public function __construct()
    {
        // Menu label in admin languages with no translation for this
        // plugin (Zen Cart 2.0.x does not fall back to the English
        // extra_definitions file); a store translation still wins
        // because it defines the constant first.
        if (!defined('BOX_TOOLS_ZENX_ORDER_PAYMENTS')) {
            define('BOX_TOOLS_ZENX_ORDER_PAYMENTS', 'zenX Order Payments');
        }
        $this->attach($this, [
            'NOTIFY_ADMIN_ORDER_PREDISPLAY_HOOK',
            'NOTIFY_ADMIN_ORDERS_CONTENT_UNDER_PRODUCTS',
            'NOTIFY_ADMIN_ORDERS_UPPER_BUTTONS',
            'NOTIFY_ADMIN_ORDERS_INVOICE_ADDITIONAL_DATA_TOP',
        ]);
    }

    private function manager()
    {
        $file = dirname(__DIR__) . '/ZenxOrderPaymentsManager.php';
        if (!file_exists($file)) {
            return false;
        }
        require_once $file;
        return true;
    }

    public function updateNotifyAdminOrderPredisplayHook(&$callingClass, $notifier, $oID, $action)
    {
        if (empty($_SESSION['admin_id'])) {
            return;
        }
        if (!$this->manager()) {
            return;
        }
        if (!empty($_GET['zenx_invoice_pdf']) && is_scalar($_GET['zenx_invoice_pdf'])) {
            ZenxOrderPaymentsManager::streamInvoicePdf((int)$oID);
            return;
        }
        if (empty($_POST['zenx_op_action'])) {
            return;
        }
        global $messageStack;
        $result = ZenxOrderPaymentsManager::handlePost((int)$oID);
        if ($result !== null) {
            $messageStack->add_session($result['message'], $result['ok'] ? 'success' : 'error');
            zen_redirect(zen_href_link(FILENAME_ORDERS, 'oID=' . (int)$oID . '&action=edit#zenx-order-payments'));
        }
    }

    public function updateNotifyAdminOrdersContentUnderProducts(&$callingClass, $notifier, $p1, &$extraContent)
    {
        if (empty($_SESSION['admin_id'])) {
            return;
        }
        $oID = (int)($p1['oID'] ?? 0);
        if ($oID <= 0 || !$this->manager()) {
            return;
        }
        $extraContent .= ZenxOrderPaymentsManager::renderPanel($oID);
    }

    public function updateNotifyAdminOrdersUpperButtons(&$callingClass, $notifier, $oID, &$leftSideButtons, &$rightSideButtons)
    {
        if (empty($_SESSION['admin_id']) || (int)$oID <= 0 || !$this->manager()) {
            return;
        }
        $leftSideButtons .= ZenxOrderPaymentsManager::renderOrderNav((int)$oID, true);
    }

    public function updateNotifyAdminOrdersInvoiceAdditionalDataTop(&$callingClass, $notifier, $oID, &$additionalContent)
    {
        if (empty($_SESSION['admin_id']) || (int)$oID <= 0 || !$this->manager()) {
            return;
        }
        global $db;
        $email = '';
        $r = $db->Execute("SELECT customers_email_address FROM " . TABLE_ORDERS . " WHERE orders_id = " . (int)$oID . " LIMIT 1");
        if (!$r->EOF) {
            $email = (string)$r->fields['customers_email_address'];
        }
        $buttons = '<div class="noprint" style="margin:8px 0">'
            . ZenxOrderPaymentsManager::invoicePdfButtons((int)$oID, $email)
            . '<span style="color:#555;font-size:12px">Save Invoice PDF downloads a real PDF file; '
            . 'Email Invoice PDF sends it to the customer as an attachment.</span></div>';
        $additionalContent = ($additionalContent === false ? '' : (string)$additionalContent) . $buttons;
    }
}
