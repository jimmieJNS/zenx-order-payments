<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/** zenX Order Payments — settings + audit. Recording happens on Orders > Edit. */
require 'includes/application_top.php';
global $db, $messageStack;
require_once dirname(__DIR__) . '/admin/includes/classes/ZenxOrderPaymentsManager.php';
ZenxOrderPaymentsManager::ensureSchema();

function jop_e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['securityToken']) || !is_scalar($_POST['securityToken'])
        || !hash_equals(is_scalar($_SESSION['securityToken'] ?? null) ? (string)$_SESSION['securityToken'] : '', (string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch. Please try again.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_ORDER_PAYMENTS, 'tab=settings'));
    }
    if (is_scalar($_POST['action'] ?? null) && (string)$_POST['action'] === 'save_settings') {
        // Every field must be a plain value of the right shape; an
        // array or unreadable value refuses the whole save with the
        // field named, instead of logging a warning or quietly
        // saving a different setting.
        $profiles = function ($v, $label) {
            if (!is_scalar($v) || !preg_match('/^\s*\d+(\s*,\s*\d+)*\s*$/', (string)$v)) {
                return [false, $label . ' could not be read - type admin profile IDs separated by commas, like 1 or 1,2. Nothing was saved.'];
            }
            $ids = array_filter(array_map('intval', explode(',', (string)$v)));
            return [true, $ids ? implode(',', $ids) : '1'];
        };
        $statusId = function ($v, $label) {
            if (!is_scalar($v) || !preg_match('/^\s*\d{1,6}\s*$/', (string)$v)) {
                return [false, $label . ' could not be read - type the numeric order status ID, like 2. Nothing was saved.'];
            }
            return [true, (string)(int)trim((string)$v)];
        };
        [$ok1, $recordProfiles] = $profiles($_POST['record_profiles'] ?? null, 'Admin profile IDs allowed to record payments');
        [$ok2, $restrictedProfiles] = $profiles($_POST['restricted_profiles'] ?? null, 'Admin profile IDs allowed refunds / adjustments / deleting rows');
        [$ok3, $statusProcessing] = $statusId($_POST['status_processing_id'] ?? null, 'Order status offered while a balance remains (status ID)');
        [$ok4, $statusCompleted] = $statusId($_POST['status_completed_id'] ?? null, 'Status offered when balance reaches $0 (status ID)');
        if (!$ok1 || !$ok2 || !$ok3 || !$ok4) {
            $messageStack->add_session(!$ok1 ? $recordProfiles : (!$ok2 ? $restrictedProfiles : (!$ok3 ? $statusProcessing : $statusCompleted)), 'error');
            zen_redirect(zen_href_link(FILENAME_ZENX_ORDER_PAYMENTS, 'tab=settings'));
        }
        ZenxOrderPaymentsManager::setSetting('record_profiles', $recordProfiles);
        ZenxOrderPaymentsManager::setSetting('restricted_profiles', $restrictedProfiles);
        ZenxOrderPaymentsManager::setSetting('receipt_default', !empty($_POST['receipt_default']) && is_scalar($_POST['receipt_default']) ? '1' : '0');
        ZenxOrderPaymentsManager::setSetting('status_processing_id', $statusProcessing);
        ZenxOrderPaymentsManager::setSetting('status_completed_id', $statusCompleted);
        foreach (['tenders','receipt_subject','invoice_subject','refund_subject','void_subject','refund_partial_note','refund_timing_note','void_timing_note','books_bank_account_name'] as $jopKey) {
            if (isset($_POST[$jopKey]) && is_scalar($_POST[$jopKey])) {
                ZenxOrderPaymentsManager::setSetting($jopKey, trim((string)$_POST[$jopKey]));
            }
        }
        $messageStack->add_session('Order Payments settings saved.', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_ORDER_PAYMENTS, 'tab=settings'));
    }
}
$jopTokenField = zen_draw_hidden_field('securityToken', is_scalar($_SESSION['securityToken'] ?? null) ? (string)$_SESSION['securityToken'] : '');

$jopTab = is_scalar($_GET['tab'] ?? null) ? (string)$_GET['tab'] : 'overview';
if (!in_array($jopTab, ['overview', 'settings', 'audit'], true)) $jopTab = 'overview';
$jopTabs = ['overview' => 'Overview', 'settings' => 'Settings', 'audit' => 'Audit Log'];

$jopRecordProfiles = ZenxOrderPaymentsManager::setting('record_profiles', '1');
$jopRestrictedProfiles = ZenxOrderPaymentsManager::setting('restricted_profiles', '1');
$jopReceiptDefault = ZenxOrderPaymentsManager::setting('receipt_default', '0') === '1';
$jopStatusProcessing = ZenxOrderPaymentsManager::setting('status_processing_id', '2');
$jopStatusCompleted = ZenxOrderPaymentsManager::setting('status_completed_id', '5');
$jopWording = [
    'tenders' => ['Tender types', ZenxOrderPaymentsManager::defaultTenders(), 'Comma-separated tenders offered when recording a payment. Prefix with * for restricted-profiles-only (e.g. *Adjustment). Blank = default list.'],
    'receipt_subject' => ['Receipt email subject', 'Sales Receipt - Order #{order_id} - {store_name}', 'Placeholders: {order_id} {store_name}. Blank = default.'],
    'invoice_subject' => ['Invoice email subject', 'Invoice - Order #{order_id} - {store_name}', 'Placeholders: {order_id} {store_name}. Blank = default.'],
    'refund_subject' => ['Refund email subject', 'Refund - Order #{order_id} - {store_name}', 'Placeholders: {order_id} {store_name}. Blank = default.'],
    'void_subject' => ['Void email subject', 'Void - Order #{order_id} - {store_name}', 'Placeholders: {order_id} {store_name}. Blank = default.'],
    'refund_partial_note' => ['Partial refund note', 'This is a partial refund. Any restocking fee and the original shipping charges are not included in the refund amount.', 'Shown on partial-refund emails. Blank = default.'],
    'refund_timing_note' => ['Refund timing note', 'Please allow 3-5 business days for the refund to appear, depending on your bank or PayPal.', 'Shown on refund emails. Blank = default.'],
    'void_timing_note' => ['Void timing note', 'The charge was cancelled before settlement, so you will not be charged. If you see a pending hold from us, your bank should release it within 3-5 business days.', 'Shown on void emails. Blank = default.'],
    'books_bank_account_name' => ['Zen Books bank account name', 'Operating', 'Account gateway refunds post to in Zen Books (if installed). Blank = Operating.'],
];
$jopAuditRows = ZenxOrderPaymentsManager::recentAudit(50);
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zenx-op-admin .zop-cards{display:flex;flex-wrap:wrap;gap:12px;margin:0 0 16px}
.zenx-op-admin .zop-card{flex:1 1 160px;border:1px solid #dbe4ef;border-radius:10px;background:#fff;padding:12px 14px}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-card,body.zenx-dark .zenx-op-admin .zop-card{background:#232b36;border-color:#333c48}
.zenx-op-admin .zop-card-num{font-size:20px;font-weight:700;line-height:1.2;word-break:break-word}
.zenx-op-admin .zop-card-label{color:#64748b;font-size:13px}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-card-label,body.zenx-dark .zenx-op-admin .zop-card-label{color:#9aa7b5}
.zenx-op-admin .zop-badge{display:inline-block;padding:1px 9px;border-radius:10px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;vertical-align:2px}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-badge,body.zenx-dark .zenx-op-admin .zop-badge{background:#2c3846;color:#c7d5e4}
.zenx-op-admin .zop-note{background:#eef5fc;border:1px solid #c9def2;border-radius:8px;padding:9px 12px;margin:0 0 14px}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-note,body.zenx-dark .zenx-op-admin .zop-note{background:#16222f;border-color:#2b4a68}
.zenx-op-admin .zop-toolbar{display:flex;gap:14px;flex-wrap:wrap;align-items:end;margin:6px 0 14px}
.zenx-op-admin .zop-search{flex:1 1 280px}
.zenx-op-admin .zop-search label{font-weight:700;margin-bottom:4px}
.zenx-op-admin .zop-tools{display:flex;gap:8px}
.zenx-op-admin .zop-btn{background:#fff;color:#1b3a5c;border:1px solid #b9c9dc;font-weight:600}
.zenx-op-admin .zop-btn:hover{background:#e8eef5;color:#1b3a5c}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-btn,body.zenx-dark .zenx-op-admin .zop-btn{background:#2c3846;color:#e6edf5;border-color:#46566b}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-btn:hover,body.zenx-dark .zenx-op-admin .zop-btn:hover{background:#37465a;color:#fff}
.zenx-op-admin .zop-count{flex-basis:100%;margin:0;color:#64748b}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-count,body.zenx-dark .zenx-op-admin .zop-count{color:#9aa7b5}
.zenx-op-admin .zop-section{border:1px solid #dbe4ef;border-radius:10px;margin:0 0 14px;background:#fff}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-section,body.zenx-dark .zenx-op-admin .zop-section{background:#232b36;border-color:#333c48}
.zenx-op-admin .zop-section>summary{cursor:pointer;padding:14px 16px;list-style:none}
.zenx-op-admin .zop-section>summary::-webkit-details-marker{display:none}
.zenx-op-admin .zop-section>summary:before{content:"\25B8";display:inline-block;margin-right:8px;color:#2b6cb0;font-weight:700}
.zenx-op-admin .zop-section[open]>summary:before{content:"\25BE"}
.zenx-op-admin .zop-title{font-size:17px;font-weight:700}
.zenx-op-admin .zop-section .zop-badge{margin-left:10px}
.zenx-op-admin .zop-section-help{display:block;margin:4px 0 0 22px;color:#64748b;font-size:13px}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-section-help,body.zenx-dark .zenx-op-admin .zop-section-help{color:#9aa7b5}
.zenx-op-admin .zop-body{padding:2px 16px 14px}
.zenx-op-admin .zop-row{display:grid;grid-template-columns:minmax(220px,340px) 1fr;gap:8px 22px;padding:11px 0;border-bottom:1px solid #e8eef5;align-items:start}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-row,body.zenx-dark .zenx-op-admin .zop-row{border-color:#333c48}
.zenx-op-admin .zop-row:last-child{border-bottom:0}
.zenx-op-admin .zop-label label{margin:6px 0 2px;font-weight:600}
.zenx-op-admin .zop-help{display:block;color:#64748b;font-size:13px}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-help,body.zenx-dark .zenx-op-admin .zop-help{color:#9aa7b5}
.zenx-op-admin .zop-field select,.zenx-op-admin .zop-field input[type="text"]{max-width:420px}
.zenx-op-admin .zop-check{margin-top:8px}
.zenx-op-admin .zop-savebar{position:sticky;bottom:0;z-index:20;display:flex;gap:14px;align-items:center;justify-content:space-between;flex-wrap:wrap;background:#fff;border-top:2px solid #dbe4ef;padding:12px 4px;margin-top:14px}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-savebar,body.zenx-dark .zenx-op-admin .zop-savebar{background:#1e242e;border-color:#333c48}
.zenx-op-admin .zop-dirty{color:#64748b;font-weight:600}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-dirty,body.zenx-dark .zenx-op-admin .zop-dirty{color:#9aa7b5}
.zenx-op-admin .zop-savebar.zop-dirty-on{border-top-color:#d97706}
.zenx-op-admin .zop-savebar.zop-dirty-on .zop-dirty{color:#b45309}
body.zenx-admin-skin.zenx-dark .zenx-op-admin .zop-savebar.zop-dirty-on .zop-dirty,body.zenx-dark .zenx-op-admin .zop-savebar.zop-dirty-on .zop-dirty{color:#fbbf24}
.zenx-op-admin .zop-table td,.zenx-op-admin .zop-table th{vertical-align:middle}
@media(max-width:700px){
 .zenx-op-admin .zop-row{grid-template-columns:1fr;gap:2px}
 .zenx-op-admin .zop-section-help{margin-left:0}
 .zenx-op-admin .zop-body{padding:2px 10px 12px}
 .zenx-op-admin .zop-section>summary{padding:12px 10px}
}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zenx-op-admin">
  <h1 class="h3">zenX Order Payments <small class="text-muted">v1.0.15</small></h1>
  <p class="text-muted">Record later customer payments and refunds on <strong>Customers &rarr; Orders &rarr; Edit</strong>,
     in the <strong>Order Payments</strong> panel under the order totals.</p>

  <ul class="nav nav-tabs mb-3">
    <?php foreach ($jopTabs as $key => $label) { ?>
    <li class="nav-item"><a class="nav-link<?php echo $jopTab === $key ? ' active' : ''; ?>"
      href="<?php echo jop_e(zen_href_link(FILENAME_ZENX_ORDER_PAYMENTS, 'tab=' . $key)); ?>"><?php echo jop_e($label); ?></a></li>
    <?php } ?>
  </ul>

<?php if ($jopTab === 'overview') { ?>
  <div class="zop-cards">
    <div class="zop-card"><div class="zop-card-num"><?php echo jop_e($jopRecordProfiles); ?></div>
      <div class="zop-card-label">Admin profiles that can record payments</div></div>
    <div class="zop-card"><div class="zop-card-num"><?php echo jop_e($jopRestrictedProfiles); ?></div>
      <div class="zop-card-label">Admin profiles that can refund / adjust / delete</div></div>
    <div class="zop-card"><div class="zop-card-num"><?php echo $jopReceiptDefault ? 'On' : 'Off'; ?></div>
      <div class="zop-card-label">&ldquo;Email receipt to customer&rdquo; pre-ticked</div></div>
    <div class="zop-card"><div class="zop-card-num"><?php echo count($jopAuditRows); ?></div>
      <div class="zop-card-label">Recent activity rows on the Audit Log tab</div></div>
  </div>

  <p class="zop-note">This is <strong>record-only</strong>: it records money already received (cash, check, Zelle, terminal card, PayPal&hellip;)
     and updates the balance due. It does <strong>not</strong> charge a card.
     Never enter a full card number, expiry or CVV &mdash; brand + last 4 only.</p>

  <details class="zop-section" open>
    <summary><span class="zop-title">Where payments are recorded</span><span class="zop-badge">Orders &rarr; Edit</span>
      <span class="zop-section-help">Recording happens on the order, not on this page. This page is settings and the audit log.</span></summary>
    <div class="zop-body">
      <div class="zop-row">
        <div class="zop-label"><label>Record a payment</label>
          <span class="zop-help">Open the order, then use the Order Payments panel under the order totals.</span></div>
        <div class="zop-field">Customers &rarr; Orders &rarr; Edit &rarr; <strong>Record Payment</strong>
          (amount pre-filled with the balance due; type a smaller amount for a deposit or partial payment).</div>
      </div>
      <div class="zop-row">
        <div class="zop-label"><label>Refunds, adjustments, deleting rows</label>
          <span class="zop-help">Restricted profiles only &mdash; see the Settings tab.</span></div>
        <div class="zop-field"><strong>Record Refund</strong> appears under Record Payment for admin profiles
          allowed restricted actions. Deleting a history row recalculates the balance due.</div>
      </div>
      <div class="zop-row">
        <div class="zop-label"><label>Audit log</label>
          <span class="zop-help">Append-only: who recorded what, when, and the balance before/after.</span></div>
        <div class="zop-field">See the <strong>Audit Log</strong> tab above for the most recent activity.</div>
      </div>
    </div>
  </details>
<?php } ?>

<?php if ($jopTab === 'settings') { ?>
  <p>Start at the top and work down. Open a section to change it, or type in the
     search box to jump straight to a setting. Nothing changes until you press
     <strong>Save Settings</strong>.</p>
  <div class="zop-toolbar">
    <div class="zop-search">
      <label for="zopSettingsSearch">Search settings</label>
      <input type="search" id="zopSettingsSearch" class="form-control"
        placeholder="Try: profiles, receipt, status&hellip;" autocomplete="off">
    </div>
    <div class="zop-tools">
      <button type="button" class="btn btn-default btn-sm zop-btn" id="zopSettingsExpand">Expand all</button>
      <button type="button" class="btn btn-default btn-sm zop-btn" id="zopSettingsCollapse">Collapse all</button>
    </div>
    <p class="zop-count" id="zopSettingsCount" aria-live="polite"></p>
  </div>
  <p id="zopSettingsNoResults" hidden>No settings match that search. Clear the search box to see everything again.</p>

  <form method="post" id="zopSettingsForm" action="<?php echo zen_href_link(FILENAME_ZENX_ORDER_PAYMENTS); ?>">
    <?php echo $jopTokenField; ?>
    <input type="hidden" name="action" value="save_settings">

    <details class="zop-section" open>
      <summary><span class="zop-title">Permissions</span><span class="zop-badge">2 settings</span>
        <span class="zop-section-help">Which admin profiles may record payments, and which may do the restricted actions.</span></summary>
      <div class="zop-body">
        <div class="zop-row" data-search="permissions admin profile ids allowed to record payments record_profiles">
          <div class="zop-label"><label for="record_profiles">Admin profile IDs allowed to record payments</label>
            <span class="zop-help">Comma-separated. 1 = Superuser.</span></div>
          <div class="zop-field"><input type="text" class="form-control" id="record_profiles" name="record_profiles" size="12"
            value="<?php echo jop_e($jopRecordProfiles); ?>"></div>
        </div>
        <div class="zop-row" data-search="permissions admin profile ids allowed refunds adjustments deleting rows restricted_profiles">
          <div class="zop-label"><label for="restricted_profiles">Admin profile IDs allowed refunds / adjustments / deleting rows</label>
            <span class="zop-help">Comma-separated, usually the smaller list. 1 = Superuser.</span></div>
          <div class="zop-field"><input type="text" class="form-control" id="restricted_profiles" name="restricted_profiles" size="12"
            value="<?php echo jop_e($jopRestrictedProfiles); ?>"></div>
        </div>
      </div>
    </details>

    <details class="zop-section" open>
      <summary><span class="zop-title">Receipt Email</span><span class="zop-badge">1 setting</span>
        <span class="zop-section-help">Whether the customer receipt email starts ticked on the Record Payment form.</span></summary>
      <div class="zop-body">
        <div class="zop-row" data-search="receipt email customer pre-tick record payment form receipt_default">
          <div class="zop-label"><label for="receipt_default">Pre-tick &ldquo;Email receipt to customer&rdquo;</label>
            <span class="zop-help">On the Record Payment form on Orders &rarr; Edit. It can still be unticked per payment.</span></div>
          <div class="zop-field"><div class="zop-check"><label><input type="checkbox" id="receipt_default" name="receipt_default" value="1"<?php echo $jopReceiptDefault ? ' checked' : ''; ?>>
            Pre-tick &ldquo;Email receipt to customer&rdquo; on the Record Payment form</label></div></div>
        </div>
      </div>
    </details>

    <details class="zop-section" open>
      <summary><span class="zop-title">Order Status Moves</span><span class="zop-badge">2 settings</span>
        <span class="zop-section-help">The order statuses offered after recording a payment.</span></summary>
      <div class="zop-body">
        <div class="zop-row" data-search="order status offered while a balance remains processing status id status_processing_id">
          <div class="zop-label"><label for="status_processing_id">Order status offered while a balance remains (status ID)</label>
            <span class="zop-help">Offered when money is still owed after the payment.</span></div>
          <div class="zop-field"><input type="text" class="form-control" id="status_processing_id" name="status_processing_id" size="4"
            value="<?php echo jop_e($jopStatusProcessing); ?>"></div>
        </div>
        <div class="zop-row" data-search="order status offered when balance reaches zero completed status id status_completed_id">
          <div class="zop-label"><label for="status_completed_id">Status offered when balance reaches $0 (status ID)</label>
            <span class="zop-help">Offered only once the order is paid in full.</span></div>
          <div class="zop-field"><input type="text" class="form-control" id="status_completed_id" name="status_completed_id" size="4"
            value="<?php echo jop_e($jopStatusCompleted); ?>"></div>
        </div>
      </div>
    </details>

    <details class="zop-section" open>
      <summary><span class="zop-title">Tenders &amp; Email Wording</span><span class="zop-badge"><?php echo count($jopWording); ?> settings</span>
        <span class="zop-section-help">Tender list and customer email wording. The general default is shown beside each field; blank uses the default.</span></summary>
      <div class="zop-body">
        <?php foreach ($jopWording as $jopKey => [$jopLabel, $jopDefault, $jopHelp]) { ?>
        <div class="zop-row" data-search="<?php echo jop_e(strtolower($jopLabel . ' ' . $jopKey)); ?>">
          <div class="zop-label"><label for="<?php echo $jopKey; ?>"><?php echo jop_e($jopLabel); ?></label>
            <span class="zop-help"><?php echo jop_e($jopHelp); ?><br>Default: <?php echo jop_e($jopDefault); ?></span></div>
          <div class="zop-field"><input type="text" class="form-control" id="<?php echo $jopKey; ?>" name="<?php echo $jopKey; ?>" size="60"
            value="<?php echo jop_e(ZenxOrderPaymentsManager::setting($jopKey, '')); ?>" placeholder="<?php echo jop_e($jopDefault); ?>"></div>
        </div>
        <?php } ?>
      </div>
    </details>

    <div class="zop-savebar" id="zopSettingsSavebar">
      <span class="zop-dirty" id="zopSettingsDirty">No unsaved changes</span>
      <button type="submit" class="btn btn-primary">Save Settings</button>
    </div>
  </form>
<?php } ?>

<?php if ($jopTab === 'audit') { ?>
  <p>Most recent activity first (up to 50 rows). The audit log is append-only:
     who recorded what, when, and the balance before/after. Click an order number to open that order.</p>
  <div class="zop-toolbar">
    <div class="zop-search">
      <label for="zopAuditSearch">Search activity</label>
      <input type="search" id="zopAuditSearch" class="form-control"
        placeholder="Try: order number, name, cash, refund&hellip;" autocomplete="off">
    </div>
    <p class="zop-count" id="zopAuditCount" aria-live="polite"></p>
  </div>
  <p id="zopAuditNoResults" hidden>No activity matches that search. Clear the search box to see everything again.</p>

  <div class="table-responsive">
  <table class="table table-condensed table-striped zop-table">
    <thead><tr><th>When</th><th>Order</th><th>Who</th><th>Action</th><th>Type</th>
    <th class="text-right">Amount</th><th>Reference</th><th class="text-right">Balance before</th><th class="text-right">Balance after</th></tr></thead>
    <tbody>
    <?php if (!$jopAuditRows) { ?>
      <tr><td colspan="9" class="text-muted">No activity recorded yet.</td></tr>
    <?php } ?>
    <?php foreach ($jopAuditRows as $row) { ?>
      <tr class="zop-audit-row" data-search="<?php echo jop_e(strtolower(substr((string)$row['created_at'], 0, 16) . ' ' . (int)$row['orders_id'] . ' ' . $row['admin_name'] . ' ' . $row['action'] . ' ' . $row['tender'] . ' ' . $row['reference'])); ?>">
        <td><?php echo jop_e(substr((string)$row['created_at'], 0, 16)); ?></td>
        <td><a href="<?php echo zen_href_link(FILENAME_ORDERS, 'oID=' . (int)$row['orders_id'] . '&action=edit'); ?>"><?php echo (int)$row['orders_id']; ?></a></td>
        <td><?php echo jop_e($row['admin_name']); ?></td>
        <td><span class="zop-badge"><?php echo jop_e($row['action']); ?></span></td>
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
<?php } ?>
</div>
<script>
(function () {
  var form = document.getElementById('zopSettingsForm');
  if (form) {
    var search = document.getElementById('zopSettingsSearch');
    var count = document.getElementById('zopSettingsCount');
    var noResults = document.getElementById('zopSettingsNoResults');
    var sections = Array.prototype.slice.call(form.querySelectorAll('.zop-section'));
    var initialOpen = sections.map(function (s) { return s.open; });
    function applySearch() {
      var q = (search.value || '').trim().toLowerCase();
      var terms = q === '' ? [] : q.split(/\s+/);
      var matches = 0;
      sections.forEach(function (section, i) {
        var sectionMatches = 0;
        section.querySelectorAll('.zop-row').forEach(function (row) {
          var hay = row.getAttribute('data-search') || '';
          var show = terms.every(function (t) { return hay.indexOf(t) !== -1; });
          row.style.display = show ? '' : 'none';
          if (show) { sectionMatches++; matches++; }
        });
        section.style.display = sectionMatches > 0 ? '' : 'none';
        section.open = terms.length > 0 ? sectionMatches > 0 : initialOpen[i];
      });
      count.textContent = terms.length === 0 ? '' :
        matches + (matches === 1 ? ' setting matches' : ' settings match');
      noResults.hidden = !(terms.length > 0 && matches === 0);
    }
    if (search) {
      search.addEventListener('input', applySearch);
      search.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') e.preventDefault();
      });
    }
    var expand = document.getElementById('zopSettingsExpand');
    var collapse = document.getElementById('zopSettingsCollapse');
    if (expand) expand.addEventListener('click', function () {
      sections.forEach(function (s) { s.open = true; });
    });
    if (collapse) collapse.addEventListener('click', function () {
      sections.forEach(function (s) { s.open = false; });
    });
    var saveBar = document.getElementById('zopSettingsSavebar');
    var dirtyLabel = document.getElementById('zopSettingsDirty');
    var inputs = Array.prototype.slice.call(
      form.querySelectorAll('[name="record_profiles"],[name="restricted_profiles"],'
        + '[name="receipt_default"],[name="status_processing_id"],[name="status_completed_id"]'));
    function inputState(el) {
      return el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value;
    }
    var initial = inputs.map(inputState);
    var submitting = false;
    function isDirty() {
      return inputs.some(function (el, i) { return inputState(el) !== initial[i]; });
    }
    function refreshDirty() {
      var dirty = isDirty();
      dirtyLabel.textContent = dirty ? 'Unsaved changes — press Save Settings' : 'No unsaved changes';
      saveBar.classList.toggle('zop-dirty-on', dirty);
    }
    inputs.forEach(function (el) {
      el.addEventListener('input', refreshDirty);
      el.addEventListener('change', refreshDirty);
    });
    form.addEventListener('submit', function () { submitting = true; });
    window.addEventListener('beforeunload', function (e) {
      if (!submitting && isDirty()) {
        e.preventDefault();
        e.returnValue = '';
      }
    });
    refreshDirty();
  }

  var auditSearch = document.getElementById('zopAuditSearch');
  if (auditSearch) {
    var auditCount = document.getElementById('zopAuditCount');
    var auditNoResults = document.getElementById('zopAuditNoResults');
    var auditRows = Array.prototype.slice.call(document.querySelectorAll('.zop-audit-row'));
    auditSearch.addEventListener('input', function () {
      var q = (auditSearch.value || '').trim().toLowerCase();
      var terms = q === '' ? [] : q.split(/\s+/);
      var matches = 0;
      auditRows.forEach(function (row) {
        var hay = row.getAttribute('data-search') || '';
        var show = terms.every(function (t) { return hay.indexOf(t) !== -1; });
        row.style.display = show ? '' : 'none';
        if (show) matches++;
      });
      auditCount.textContent = terms.length === 0 ? '' :
        matches + (matches === 1 ? ' row matches' : ' rows match');
      auditNoResults.hidden = !(terms.length > 0 && matches === 0);
    });
    auditSearch.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') e.preventDefault();
    });
  }
})();
</script>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
