<?php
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
class zcObserverJnsOrderPayments extends base
{
    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_ADMIN_ORDER_PREDISPLAY_HOOK',
            'NOTIFY_ADMIN_ORDERS_CONTENT_UNDER_PRODUCTS',
            'NOTIFY_ADMIN_ORDERS_UPPER_BUTTONS',
        ]);
    }

    private function manager()
    {
        $file = dirname(__DIR__) . '/JnsOrderPaymentsManager.php';
        if (!file_exists($file)) {
            return false;
        }
        require_once $file;
        return true;
    }

    public function updateNotifyAdminOrderPredisplayHook(&$callingClass, $notifier, $oID, $action)
    {
        if (empty($_SESSION['admin_id']) || empty($_POST['jns_op_action'])) {
            return;
        }
        if (!$this->manager()) {
            return;
        }
        global $messageStack;
        $result = JnsOrderPaymentsManager::handlePost((int)$oID);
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
        $extraContent .= JnsOrderPaymentsManager::renderPanel($oID);
    }

    public function updateNotifyAdminOrdersUpperButtons(&$callingClass, $notifier, $oID, &$leftSideButtons, &$rightSideButtons)
    {
        if (empty($_SESSION['admin_id']) || (int)$oID <= 0 || !$this->manager()) {
            return;
        }
        $leftSideButtons .= JnsOrderPaymentsManager::renderOrderNav((int)$oID, true);
    }
}
