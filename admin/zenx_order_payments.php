<?php
/** zenX Order Payments — settings + audit. Recording happens on Orders > Edit. */
require 'includes/application_top.php';
global $db, $messageStack;
require_once dirname(__DIR__) . '/admin/includes/classes/ZenxOrderPaymentsManager.php';
ZenxOrderPaymentsManager::ensureSchema();

function jop_e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['securityToken']) || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch. Please try again.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_ORDER_PAYMENTS));
    }
    if (($_POST['action'] ?? '') === 'save_settings') {
        $profiles = function ($v) {
            $ids = array_filter(array_map('intval', explode(',', (string)$v)));
            return $ids ? implode(',', $ids) : '1';
        };
        ZenxOrderPaymentsManager::setSetting('record_profiles', $profiles($_POST['record_profiles'] ?? '1'));
        ZenxOrderPaymentsManager::setSetting('restricted_profiles', $profiles($_POST['restricted_profiles'] ?? '1'));
        ZenxOrderPaymentsManager::setSetting('receipt_default', !empty($_POST['receipt_default']) ? '1' : '0');
        ZenxOrderPaymentsManager::setSetting('status_processing_id', (string)max(0, (int)($_POST['status_processing_id'] ?? 2)));
        ZenxOrderPaymentsManager::setSetting('status_completed_id', (string)max(0, (int)($_POST['status_completed_id'] ?? 5)));
        $messageStack->add_session('Order Payments settings saved.', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_ORDER_PAYMENTS));
    }
}
$jopTokenField = zen_draw_hidden_field('securityToken', $_SESSION['securityToken'] ?? '');
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid">
  <h1>zenX Order Payments</h1>
  <p>Record later customer payments and refunds on <strong>Customers &rarr; Orders &rarr; Edit</strong>,
     in the <strong>Order Payments</strong> panel under the order totals.
     This is <strong>record-only</strong>: it records money already received (cash, check, Zelle, terminal card, PayPal&hellip;)
     and updates the balance due. It does <strong>not</strong> charge a card.
     Never enter a full card number, expiry or CVV &mdash; brand + last 4 only.</p>

  <h2>Settings</h2>
  <form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_ORDER_PAYMENTS); ?>">
    <?php echo $jopTokenField; ?>
    <input type="hidden" name="action" value="save_settings">
    <p><label>Admin profile IDs allowed to record payments
      <input type="text" name="record_profiles" size="12" value="<?php echo jop_e(ZenxOrderPaymentsManager::setting('record_profiles', '1')); ?>"></label>
      <small>Comma-separated. 1 = Superuser.</small></p>
    <p><label>Admin profile IDs allowed refunds / adjustments / deleting rows
      <input type="text" name="restricted_profiles" size="12" value="<?php echo jop_e(ZenxOrderPaymentsManager::setting('restricted_profiles', '1')); ?>"></label></p>
    <p><label><input type="checkbox" name="receipt_default" value="1"<?php echo ZenxOrderPaymentsManager::setting('receipt_default', '0') === '1' ? ' checked' : ''; ?>>
      Pre-tick &ldquo;Email receipt to customer&rdquo; on the Record Payment form</label></p>
    <p><label>Order status offered while a balance remains (status ID)
      <input type="text" name="status_processing_id" size="4" value="<?php echo jop_e(ZenxOrderPaymentsManager::setting('status_processing_id', '2')); ?>"></label>
      <label>Status offered when balance reaches $0 (status ID)
      <input type="text" name="status_completed_id" size="4" value="<?php echo jop_e(ZenxOrderPaymentsManager::setting('status_completed_id', '5')); ?>"></label></p>
    <p><button type="submit" class="btn btn-primary">Save Settings</button></p>
  </form>

  <h2>Recent activity (audit log)</h2>
  <table class="table table-condensed table-striped">
    <thead><tr><th>When</th><th>Order</th><th>Who</th><th>Action</th><th>Type</th>
    <th class="text-right">Amount</th><th>Reference</th><th class="text-right">Balance before</th><th class="text-right">Balance after</th></tr></thead>
    <tbody>
    <?php foreach (ZenxOrderPaymentsManager::recentAudit(50) as $row) { ?>
      <tr>
        <td><?php echo jop_e(substr((string)$row['created_at'], 0, 16)); ?></td>
        <td><a href="<?php echo zen_href_link(FILENAME_ORDERS, 'oID=' . (int)$row['orders_id'] . '&action=edit'); ?>"><?php echo (int)$row['orders_id']; ?></a></td>
        <td><?php echo jop_e($row['admin_name']); ?></td>
        <td><?php echo jop_e($row['action']); ?></td>
        <td><?php echo jop_e($row['tender']); ?></td>
        <td class="text-right">$<?php echo number_format((float)$row['amount'], 2); ?></td>
        <td><?php echo jop_e($row['reference']); ?></td>
        <td class="text-right">$<?php echo number_format((float)$row['balance_before'], 2); ?></td>
        <td class="text-right">$<?php echo number_format((float)$row['balance_after'], 2); ?></td>
      </tr>
    <?php } ?>
    </tbody>
  </table>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
