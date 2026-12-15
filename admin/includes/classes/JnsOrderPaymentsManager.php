<?php
/**
 * zenX Order Payments manager.
 *
 * Restores later-payment recording on the admin order-edit page:
 * a panel under the order totals showing order total, amount paid,
 * balance due and payment/refund history, with Record Payment and
 * Record Refund forms.
 *
 * Ledger compatibility: payments and refunds are written to the
 * long-standing so_payments / so_refunds tables (Super Orders), so
 * existing rows, reports and balance calculations keep working.
 * Amount applied = all so_payments (including purchase-order
 * payments) minus all so_refunds; balance due = order total minus
 * amount applied, stored back to orders.balance_due immediately.
 * Order totals are never changed by this plugin.
 *
 * RECORD ONLY: entering "Credit Card" / "PayPal" here records money
 * already taken elsewhere (terminal, cash drawer, Zelle, check...).
 * It does NOT charge a card or contact any gateway. Never enter a
 * full card number, expiry or CVV — brand + last 4 only.
 *
 * @license GNU General Public License v2.0
 */
class JnsOrderPaymentsManager
{
    private static $schemaReady = false;
    private static $profileCache = null;

    /** Tender label => restricted (refund/adjustment-level permission)? */
    public static function tenders()
    {
        return [
            'Cash' => false,
            'Check' => false,
            'Zelle' => false,
            'Debit' => false,
            'Credit Card' => false,
            'PayPal' => false,
            'ACH' => false,
            'Store Credit' => false,
            'House Credit' => false,
            'Gift Certificate' => false,
            'Adjustment' => true,
        ];
    }

    private static function pfx()
    {
        return defined('DB_PREFIX') ? DB_PREFIX : '';
    }

    public static function q($sql)
    {
        global $db;
        return $db->Execute($sql);
    }

    private static function sqlStr($s)
    {
        return "'" . str_replace("'", "''", (string)$s) . "'";
    }

    public static function ensureSchema()
    {
        if (self::$schemaReady) {
            return;
        }
        $p = self::pfx();
        // Adopt unprefixed ledger/plugin tables left by a pre-fix build.
        if ($p !== '') {
            foreach (['so_payments','so_refunds','so_payment_types','so_purchase_orders','jns_order_payments_audit','jns_order_payments_settings'] as $name) {
                $prefixed = self::q("SHOW TABLES LIKE '" . str_replace('_', '\\_', $p . $name) . "'");
                if (!$prefixed->EOF) continue;
                $legacy = self::q("SHOW TABLES LIKE '" . str_replace('_', '\\_', $name) . "'");
                if (!$legacy->EOF) self::q("RENAME TABLE `" . $name . "` TO `" . $p . $name . "`");
            }
        }
        $tables = [
            // Ledger tables (created only if the store does not already have them).
            "CREATE TABLE IF NOT EXISTS {$p}so_payments (payment_id INT AUTO_INCREMENT PRIMARY KEY, orders_id INT NOT NULL DEFAULT 0, payment_number VARCHAR(32) DEFAULT '', payment_name VARCHAR(40) DEFAULT '', payment_amount DECIMAL(14,2) NOT NULL DEFAULT 0, payment_type VARCHAR(20) DEFAULT '', date_posted DATETIME NULL, last_modified DATETIME NULL, purchase_order_id INT NOT NULL DEFAULT 0, KEY idx_orders (orders_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}so_refunds (refund_id INT AUTO_INCREMENT PRIMARY KEY, payment_id INT NOT NULL DEFAULT 0, orders_id INT NOT NULL DEFAULT 0, refund_number VARCHAR(32) DEFAULT '', refund_name VARCHAR(40) DEFAULT '', refund_amount DECIMAL(14,2) NOT NULL DEFAULT 0, refund_type VARCHAR(20) DEFAULT '', date_posted DATETIME NULL, last_modified DATETIME NULL, KEY idx_orders (orders_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}so_payment_types (payment_type_id INT AUTO_INCREMENT PRIMARY KEY, language_id INT NOT NULL DEFAULT 1, payment_type_code VARCHAR(4) DEFAULT '', payment_type_full VARCHAR(20) DEFAULT '') ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}so_purchase_orders (purchase_order_id INT AUTO_INCREMENT PRIMARY KEY, orders_id INT NOT NULL DEFAULT 0, po_number VARCHAR(32) DEFAULT '', date_posted DATETIME NULL, last_modified DATETIME NULL) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
            // Append-only audit + idempotency (unique key blocks double-submit).
            "CREATE TABLE IF NOT EXISTS {$p}jns_order_payments_audit (audit_id INT AUTO_INCREMENT PRIMARY KEY, orders_id INT NOT NULL DEFAULT 0, admin_id INT NOT NULL DEFAULT 0, admin_name VARCHAR(100) DEFAULT '', action VARCHAR(40) NOT NULL, tender VARCHAR(30) DEFAULT '', amount DECIMAL(14,2) NOT NULL DEFAULT 0, reference VARCHAR(64) DEFAULT '', balance_before DECIMAL(14,2) NOT NULL DEFAULT 0, balance_after DECIMAL(14,2) NOT NULL DEFAULT 0, detail TEXT, idempotency_key VARCHAR(64) DEFAULT NULL, created_at DATETIME NULL, UNIQUE KEY uq_idempotency (idempotency_key), KEY idx_orders (orders_id), KEY idx_created (created_at)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}jns_order_payments_settings (setting_key VARCHAR(120) PRIMARY KEY, setting_value TEXT) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($tables as $sql) {
            self::q($sql);
        }
        // A pre-existing Super Orders install may lack columns this plugin
        // writes; add any that are missing instead of failing on insert.
        $expectedColumns = [
            'so_payments' => ['orders_id' => "INT NOT NULL DEFAULT 0", 'payment_number' => "VARCHAR(32) DEFAULT ''",
                'payment_name' => "VARCHAR(40) DEFAULT ''", 'payment_amount' => "DECIMAL(14,2) NOT NULL DEFAULT 0",
                'payment_type' => "VARCHAR(20) DEFAULT ''", 'date_posted' => "DATETIME NULL",
                'last_modified' => "DATETIME NULL", 'purchase_order_id' => "INT NOT NULL DEFAULT 0"],
            'so_refunds' => ['payment_id' => "INT NOT NULL DEFAULT 0", 'orders_id' => "INT NOT NULL DEFAULT 0",
                'refund_number' => "VARCHAR(32) DEFAULT ''", 'refund_name' => "VARCHAR(40) DEFAULT ''",
                'refund_amount' => "DECIMAL(14,2) NOT NULL DEFAULT 0", 'refund_type' => "VARCHAR(20) DEFAULT ''",
                'date_posted' => "DATETIME NULL", 'last_modified' => "DATETIME NULL"],
            'so_payment_types' => ['language_id' => "INT NOT NULL DEFAULT 1",
                'payment_type_code' => "VARCHAR(4) DEFAULT ''", 'payment_type_full' => "VARCHAR(20) DEFAULT ''"],
            'so_purchase_orders' => ['orders_id' => "INT NOT NULL DEFAULT 0",
                'po_number' => "VARCHAR(32) DEFAULT ''", 'date_posted' => "DATETIME NULL", 'last_modified' => "DATETIME NULL"],
        ];
        foreach ($expectedColumns as $table => $columns) {
            $existing = [];
            $cq = self::q("SHOW COLUMNS FROM {$p}{$table}");
            while (!$cq->EOF) { $existing[] = $cq->fields['Field']; $cq->MoveNext(); }
            foreach ($columns as $column => $definition) {
                if (!in_array($column, $existing, true)) {
                    self::q("ALTER TABLE {$p}{$table} ADD {$column} {$definition}");
                }
            }
        }
        // orders.balance_due column (present on Super Orders stores).
        $col = self::q("SHOW COLUMNS FROM " . TABLE_ORDERS . " LIKE 'balance_due'");
        if ($col->EOF) {
            self::q("ALTER TABLE " . TABLE_ORDERS . " ADD balance_due DECIMAL(14,2) NOT NULL DEFAULT 0");
        }
        // Seed tender types other tools may look up (existing rows untouched).
        $seedTypes = [
            'CA' => 'Cash', 'CK' => 'Check', 'ZL' => 'Zelle', 'DB' => 'Debit',
            'CC' => 'Credit Card', 'PP' => 'PayPal', 'ACH' => 'ACH',
            'SC' => 'Store Credit', 'HC' => 'House Credit',
            'GC' => 'Gift Certificate', 'ADJ' => 'Adjustment',
        ];
        foreach ($seedTypes as $code => $full) {
            $exists = self::q("SELECT payment_type_id FROM {$p}so_payment_types WHERE payment_type_full = " . self::sqlStr($full) . " LIMIT 1");
            if ($exists->EOF) {
                self::q("INSERT INTO {$p}so_payment_types (language_id, payment_type_code, payment_type_full) VALUES (1, " . self::sqlStr($code) . ", " . self::sqlStr($full) . ")");
            }
        }
        $seeds = [
            'record_profiles' => '1',       // admin profiles allowed to record payments
            'restricted_profiles' => '1',   // profiles allowed refunds/adjustments/deletes
            'receipt_default' => '0',       // receipt email checkbox pre-ticked?
            // Status ids are resolved by name below (ids differ per store).
            'status_processing_id' => (string)self::statusIdByName(['Processing'], 2),
            'status_completed_id' => (string)self::statusIdByName(['Completed', 'Delivered', 'Shipped'], 0),
        ];
        foreach ($seeds as $k => $v) {
            self::q("INSERT IGNORE INTO {$p}jns_order_payments_settings (setting_key, setting_value) VALUES (" . self::sqlStr($k) . ", " . self::sqlStr($v) . ")");
        }
        self::$schemaReady = true;
    }

    /** Orders-status id for the first matching status name, else $fallback. */
    private static function statusIdByName(array $names, $fallback)
    {
        $quoted = implode(',', array_map(function ($n) {
            return "'" . str_replace("'", "''", strtolower($n)) . "'";
        }, $names));
        $r = self::q("SELECT orders_status_id FROM " . TABLE_ORDERS_STATUS
            . " WHERE LOWER(orders_status_name) IN (" . $quoted . ") ORDER BY orders_status_id LIMIT 1");
        return $r->EOF ? (int)$fallback : (int)$r->fields['orders_status_id'];
    }

    public static function setting($key, $default = '')
    {
        self::ensureSchema();
        $r = self::q("SELECT setting_value FROM " . self::pfx() . "jns_order_payments_settings WHERE setting_key = " . self::sqlStr($key) . " LIMIT 1");
        return (!$r->EOF) ? (string)$r->fields['setting_value'] : $default;
    }

    public static function setSetting($key, $value)
    {
        self::ensureSchema();
        self::q("INSERT INTO " . self::pfx() . "jns_order_payments_settings (setting_key, setting_value) VALUES (" . self::sqlStr($key) . ", " . self::sqlStr($value) . ") ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    }

    public static function adminProfile()
    {
        if (self::$profileCache !== null) {
            return self::$profileCache;
        }
        $adminId = (int)($_SESSION['admin_id'] ?? 0);
        $profile = 0;
        if ($adminId > 0) {
            $r = self::q("SELECT admin_profile FROM " . TABLE_ADMIN . " WHERE admin_id = $adminId LIMIT 1");
            if (!$r->EOF) {
                $profile = (int)$r->fields['admin_profile'];
            }
        }
        self::$profileCache = $profile;
        return $profile;
    }

    private static function profileAllowed($settingKey)
    {
        if (empty($_SESSION['admin_id'])) {
            return false;
        }
        $allowed = array_filter(array_map('intval', explode(',', self::setting($settingKey, '1'))));
        return in_array(self::adminProfile(), $allowed, true);
    }

    public static function canRecord()
    {
        return self::profileAllowed('record_profiles');
    }

    public static function canRestricted()
    {
        return self::profileAllowed('restricted_profiles');
    }

    /** Order + ledger summary. Returns null if the order does not exist. */
    public static function summary($ordersId)
    {
        self::ensureSchema();
        $ordersId = (int)$ordersId;
        $p = self::pfx();
        $o = self::q("SELECT orders_id, customers_id, customers_name, customers_email_address, orders_status, order_total, balance_due, currency, payment_method FROM " . TABLE_ORDERS . " WHERE orders_id = $ordersId LIMIT 1");
        if ($o->EOF) {
            return null;
        }
        $payments = [];
        $r = self::q("SELECT * FROM {$p}so_payments WHERE orders_id = $ordersId ORDER BY date_posted, payment_id");
        while (!$r->EOF) {
            $payments[] = $r->fields;
            $r->MoveNext();
        }
        $refunds = [];
        $r = self::q("SELECT * FROM {$p}so_refunds WHERE orders_id = $ordersId ORDER BY date_posted, refund_id");
        while (!$r->EOF) {
            $refunds[] = $r->fields;
            $r->MoveNext();
        }
        $paid = 0.0;
        foreach ($payments as $pay) {
            $paid += (float)$pay['payment_amount'];
        }
        $refunded = 0.0;
        foreach ($refunds as $ref) {
            $refunded += (float)$ref['refund_amount'];
        }
        $total = round((float)$o->fields['order_total'], 2);
        $applied = round($paid - $refunded, 2);
        return [
            'order' => $o->fields,
            'payments' => $payments,
            'refunds' => $refunds,
            'total' => $total,
            'paid' => round($paid, 2),
            'refunded' => round($refunded, 2),
            'applied' => $applied,
            'balance' => round($total - $applied, 2),
            'stored_balance' => round((float)$o->fields['balance_due'], 2),
        ];
    }

    /** Recalculate from the ledger and store orders.balance_due. Returns balance. */
    public static function recalculate($ordersId)
    {
        $s = self::summary($ordersId);
        if ($s === null) {
            return null;
        }
        self::q("UPDATE " . TABLE_ORDERS . " SET balance_due = " . number_format($s['balance'], 2, '.', '') . " WHERE orders_id = " . (int)$ordersId);
        return $s['balance'];
    }

    private static function audit($ordersId, $action, $tender, $amount, $reference, $before, $after, $detail, $idemKey)
    {
        $adminId = (int)($_SESSION['admin_id'] ?? 0);
        $adminName = (string)($_SESSION['admin_name'] ?? '');
        self::q("INSERT INTO " . self::pfx() . "jns_order_payments_audit
            (orders_id, admin_id, admin_name, action, tender, amount, reference, balance_before, balance_after, detail, idempotency_key, created_at)
            VALUES (" . (int)$ordersId . ", $adminId, " . self::sqlStr($adminName) . ", " . self::sqlStr($action) . ", "
            . self::sqlStr($tender) . ", " . number_format((float)$amount, 2, '.', '') . ", " . self::sqlStr($reference) . ", "
            . number_format((float)$before, 2, '.', '') . ", " . number_format((float)$after, 2, '.', '') . ", "
            . self::sqlStr($detail) . ", " . ($idemKey !== '' ? self::sqlStr($idemKey) : 'NULL') . ", NOW())");
    }

    private static function idemSeen($idemKey)
    {
        if ($idemKey === '') {
            return false;
        }
        $r = self::q("SELECT audit_id FROM " . self::pfx() . "jns_order_payments_audit WHERE idempotency_key = " . self::sqlStr($idemKey) . " LIMIT 1");
        return !$r->EOF;
    }

    /**
     * Record a payment or refund. $kind = 'payment'|'refund'.
     * Returns ['ok'=>bool, 'message'=>string, 'balance'=>float|null].
     */
    public static function record($kind, $ordersId, array $in)
    {
        self::ensureSchema();
        $ordersId = (int)$ordersId;
        $isRefund = ($kind === 'refund');
        $tender = (string)($in['tender'] ?? '');
        $amount = round((float)str_replace([',', '$'], '', (string)($in['amount'] ?? '')), 2);
        $name = substr(trim((string)($in['name'] ?? '')), 0, 40);
        $reference = substr(trim((string)($in['reference'] ?? '')), 0, 32);
        $brand = substr(trim((string)($in['card_brand'] ?? '')), 0, 20);
        $last4 = preg_replace('/\D/', '', (string)($in['card_last4'] ?? ''));
        $idem = substr(trim((string)($in['idempotency_key'] ?? '')), 0, 64);
        $confirmOverpay = !empty($in['confirm_overpay']);
        $statusChoice = (string)($in['status_choice'] ?? 'none');
        $sendReceipt = !empty($in['send_receipt']);

        if (!self::canRecord()) {
            return ['ok' => false, 'message' => 'Your admin profile is not allowed to record order payments.', 'balance' => null];
        }
        $tenders = self::tenders();
        if (!isset($tenders[$tender])) {
            return ['ok' => false, 'message' => 'Pick a payment type.', 'balance' => null];
        }
        if (($isRefund || $tenders[$tender]) && !self::canRestricted()) {
            return ['ok' => false, 'message' => 'Refunds and adjustments need a restricted-permission admin profile.', 'balance' => null];
        }
        if ($amount <= 0) {
            return ['ok' => false, 'message' => 'Amount must be more than $0.00.', 'balance' => null];
        }
        if ($last4 !== '' && strlen($last4) !== 4) {
            return ['ok' => false, 'message' => 'Card last-4 must be exactly 4 digits (never enter a full card number).', 'balance' => null];
        }
        if (preg_match('/\d{13,}/', $reference . $name)) {
            return ['ok' => false, 'message' => 'That looks like a full card number. Enter brand + last 4 only.', 'balance' => null];
        }
        if (self::idemSeen($idem)) {
            $s = self::summary($ordersId);
            return ['ok' => true, 'message' => 'Already recorded (double-submit ignored).', 'balance' => $s ? $s['balance'] : null];
        }
        $before = self::summary($ordersId);
        if ($before === null) {
            return ['ok' => false, 'message' => 'Order not found.', 'balance' => null];
        }
        $balanceBefore = $before['balance'];
        if (!$isRefund && $amount > $balanceBefore + 0.004 && !$confirmOverpay) {
            return ['ok' => false, 'message' => 'Amount is more than the balance due ($' . number_format($balanceBefore, 2) . '). Tick "confirm overpayment" if that is really what was received.', 'balance' => $balanceBefore];
        }
        if ($isRefund && $amount > $before['applied'] + 0.004 && !$confirmOverpay) {
            return ['ok' => false, 'message' => 'Refund is more than the amount paid so far ($' . number_format($before['applied'], 2) . '). Tick "confirm overpayment" to record it anyway.', 'balance' => $balanceBefore];
        }

        // Compose the ledger reference: check/Zelle/terminal ref, or brand+last4.
        $ledgerNumber = $reference;
        if ($last4 !== '') {
            $ledgerNumber = trim(($brand !== '' ? $brand . ' ' : '') . 'XXXX' . $last4 . ($reference !== '' ? ' ' . $reference : ''));
            $ledgerNumber = substr($ledgerNumber, 0, 32);
        }
        $p = self::pfx();
        if ($isRefund) {
            self::q("INSERT INTO {$p}so_refunds (payment_id, orders_id, refund_number, refund_name, refund_amount, refund_type, date_posted, last_modified)
                     VALUES (0, $ordersId, " . self::sqlStr($ledgerNumber) . ", " . self::sqlStr($name) . ", "
                     . number_format($amount, 2, '.', '') . ", " . self::sqlStr(substr($tender, 0, 20)) . ", NOW(), NOW())");
        } else {
            self::q("INSERT INTO {$p}so_payments (orders_id, payment_number, payment_name, payment_amount, payment_type, date_posted, last_modified, purchase_order_id)
                     VALUES ($ordersId, " . self::sqlStr($ledgerNumber) . ", " . self::sqlStr($name) . ", "
                     . number_format($amount, 2, '.', '') . ", " . self::sqlStr(substr($tender, 0, 20)) . ", NOW(), NOW(), 0)");
        }
        $balanceAfter = self::recalculate($ordersId);

        // Optional status move: never backwards from Completed/Shipped/Delivered.
        $statusNote = '';
        $currentStatus = (int)$before['order']['orders_status'];
        $processingId = (int)self::setting('status_processing_id', '2');
        $completedId = (int)self::setting('status_completed_id', '5');
        $targetStatus = 0;
        if ($statusChoice === 'processing' && $balanceAfter > 0.004) {
            $targetStatus = $processingId;
        } elseif ($statusChoice === 'completed' && abs($balanceAfter) <= 0.004) {
            $targetStatus = $completedId;
        }
        if ($targetStatus > 0 && $targetStatus !== $currentStatus) {
            $protected = [$completedId, 3, 6]; // Completed / Delivered / Shipped
            if (!in_array($currentStatus, $protected, true) || $targetStatus === $completedId) {
                self::q("UPDATE " . TABLE_ORDERS . " SET orders_status = $targetStatus, last_modified = NOW() WHERE orders_id = $ordersId");
                $comment = ($isRefund ? 'Refund' : 'Payment') . ' recorded: $' . number_format($amount, 2) . ' ' . $tender
                    . '. Balance due $' . number_format($balanceAfter, 2) . '.';
                self::q("INSERT INTO " . TABLE_ORDERS_STATUS_HISTORY . " (orders_id, orders_status_id, date_added, customer_notified, comments)
                         VALUES ($ordersId, $targetStatus, NOW(), 0, " . self::sqlStr($comment) . ")");
                $statusNote = ' Order status updated.';
            } else {
                $statusNote = ' Status left unchanged (order already Completed/Shipped).';
            }
        }

        self::audit($ordersId, $isRefund ? 'record_refund' : 'record_payment', $tender, $amount, $ledgerNumber,
            $balanceBefore, $balanceAfter, trim($name . ' ' . $statusNote), $idem);

        $receiptNote = '';
        if ($sendReceipt && !$isRefund) {
            $receiptNote = self::sendReceipt($before['order'], $amount, $tender, $balanceAfter)
                ? ' Receipt emailed to customer.'
                : ' Receipt email could not be sent.';
        }
        return [
            'ok' => true,
            'message' => ($isRefund ? 'Refund' : 'Payment') . ' recorded: $' . number_format($amount, 2) . ' ' . $tender
                . '. Balance due now $' . number_format($balanceAfter, 2) . '.' . $statusNote . $receiptNote,
            'balance' => $balanceAfter,
        ];
    }

    /** Delete a payment/refund row (restricted, audited). */
    public static function deleteRow($kind, $ordersId, $rowId, $idem)
    {
        self::ensureSchema();
        $ordersId = (int)$ordersId;
        $rowId = (int)$rowId;
        if (!self::canRestricted()) {
            return ['ok' => false, 'message' => 'Deleting payment rows needs a restricted-permission admin profile.', 'balance' => null];
        }
        if (self::idemSeen($idem)) {
            return ['ok' => true, 'message' => 'Already done (double-submit ignored).', 'balance' => null];
        }
        $before = self::summary($ordersId);
        if ($before === null) {
            return ['ok' => false, 'message' => 'Order not found.', 'balance' => null];
        }
        $p = self::pfx();
        if ($kind === 'refund') {
            $r = self::q("SELECT * FROM {$p}so_refunds WHERE refund_id = $rowId AND orders_id = $ordersId LIMIT 1");
            if ($r->EOF) {
                return ['ok' => false, 'message' => 'Refund row not found.', 'balance' => null];
            }
            $detail = 'Deleted refund #' . $rowId . ' $' . $r->fields['refund_amount'] . ' ' . $r->fields['refund_type'] . ' ' . $r->fields['refund_number'];
            self::q("DELETE FROM {$p}so_refunds WHERE refund_id = $rowId AND orders_id = $ordersId");
            $amount = (float)$r->fields['refund_amount'];
            $tender = (string)$r->fields['refund_type'];
        } else {
            $r = self::q("SELECT * FROM {$p}so_payments WHERE payment_id = $rowId AND orders_id = $ordersId LIMIT 1");
            if ($r->EOF) {
                return ['ok' => false, 'message' => 'Payment row not found.', 'balance' => null];
            }
            $detail = 'Deleted payment #' . $rowId . ' $' . $r->fields['payment_amount'] . ' ' . $r->fields['payment_type'] . ' ' . $r->fields['payment_number'];
            self::q("DELETE FROM {$p}so_payments WHERE payment_id = $rowId AND orders_id = $ordersId");
            $amount = (float)$r->fields['payment_amount'];
            $tender = (string)$r->fields['payment_type'];
        }
        $after = self::recalculate($ordersId);
        self::audit($ordersId, $kind === 'refund' ? 'delete_refund' : 'delete_payment', $tender, $amount, '', $before['balance'], $after, $detail, $idem);
        return ['ok' => true, 'message' => $detail . '. Balance due now $' . number_format($after, 2) . '.', 'balance' => $after];
    }

    private static function sendReceipt(array $order, $amount, $tender, $balanceAfter)
    {
        $to = (string)($order['customers_email_address'] ?? '');
        if ($to === '' || !function_exists('zen_mail')) {
            return false;
        }
        $store = defined('STORE_NAME') ? STORE_NAME : 'Store';
        $from = defined('EMAIL_FROM') ? EMAIL_FROM : $to;
        $subject = 'Payment received for order #' . (int)$order['orders_id'];
        $text = "Hello " . (string)$order['customers_name'] . ",\n\n"
            . "We received your payment of $" . number_format($amount, 2) . " (" . $tender . ") for order #"
            . (int)$order['orders_id'] . ".\n"
            . "Remaining balance: $" . number_format($balanceAfter, 2) . "\n\n"
            . "Thank you,\n" . $store . "\n";
        try {
            zen_mail((string)$order['customers_name'], $to, $subject, $text, $store, $from, [], 'default');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function e($s)
    {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    }

    private static function money($v)
    {
        return '$' . number_format((float)$v, 2);
    }

    /** Panel HTML for the order-edit page. */
    public static function renderPanel($ordersId)
    {
        self::ensureSchema();
        $s = self::summary($ordersId);
        if ($s === null) {
            return '';
        }
        $ordersId = (int)$ordersId;
        $token = self::e($_SESSION['securityToken'] ?? '');
        $canRecord = self::canRecord();
        $canRestricted = self::canRestricted();
        $balance = $s['balance'];
        $balanceColor = $balance > 0.004 ? '#b00020' : ($balance < -0.004 ? '#7a4d00' : '#1b6e2a');

        $h = '<div class="row noprint" id="zenx-order-payments" style="margin:12px 0">'
            . '<div class="panel panel-default" style="border:1px solid #c9d4e0;border-radius:8px;padding:14px 16px;background:#fbfdff">'
            . '<h3 style="margin:0 0 8px">Order Payments <small style="font-weight:normal;color:#555">(record money already received — this does not charge a card)</small></h3>'
            . '<table class="table table-condensed" style="max-width:560px;margin-bottom:8px"><tbody>'
            . '<tr><td>Order total</td><td class="text-right">' . self::money($s['total']) . '</td></tr>'
            . '<tr><td>Amount paid</td><td class="text-right">' . self::money($s['applied']) . '</td></tr>'
            . '<tr><td><strong>Balance due</strong></td><td class="text-right"><strong style="color:' . $balanceColor . '">' . self::money($balance) . '</strong></td></tr>'
            . '</tbody></table>';

        // History
        if ($s['payments'] || $s['refunds']) {
            $h .= '<table class="table table-condensed table-striped" style="margin-bottom:10px"><thead><tr>'
                . '<th>Date</th><th>Type</th><th>Reference</th><th>Name</th><th class="text-right">Amount</th><th></th></tr></thead><tbody>';
            foreach ($s['payments'] as $pay) {
                $h .= '<tr><td>' . self::e(substr((string)$pay['date_posted'], 0, 16)) . '</td>'
                    . '<td>' . self::e($pay['payment_type']) . ((int)$pay['purchase_order_id'] > 0 ? ' (PO)' : '') . '</td>'
                    . '<td>' . self::e($pay['payment_number']) . '</td><td>' . self::e($pay['payment_name']) . '</td>'
                    . '<td class="text-right">' . self::money($pay['payment_amount']) . '</td><td>'
                    . ($canRestricted ? self::deleteForm($ordersId, 'payment', (int)$pay['payment_id'], $token) : '')
                    . '</td></tr>';
            }
            foreach ($s['refunds'] as $ref) {
                $h .= '<tr><td>' . self::e(substr((string)$ref['date_posted'], 0, 16)) . '</td>'
                    . '<td>Refund — ' . self::e($ref['refund_type']) . '</td>'
                    . '<td>' . self::e($ref['refund_number']) . '</td><td>' . self::e($ref['refund_name']) . '</td>'
                    . '<td class="text-right">-' . self::money($ref['refund_amount']) . '</td><td>'
                    . ($canRestricted ? self::deleteForm($ordersId, 'refund', (int)$ref['refund_id'], $token) : '')
                    . '</td></tr>';
            }
            $h .= '</tbody></table>';
        } else {
            $h .= '<p style="color:#555">No payments recorded yet.</p>';
        }

        if (!$canRecord) {
            $h .= '<p style="color:#555">Your admin profile can view payments but not record them.</p></div></div>';
            return $h;
        }

        $h .= self::recordForm($ordersId, 'payment', $balance, $token, $canRestricted, $s);
        if ($canRestricted) {
            $h .= self::recordForm($ordersId, 'refund', max(0, $s['applied']), $token, $canRestricted, $s);
        }
        $h .= '</div></div>';
        return $h;
    }

    private static function deleteForm($ordersId, $kind, $rowId, $token)
    {
        $idem = bin2hex(random_bytes(16));
        return '<form method="post" action="' . self::e(zen_href_link(FILENAME_ORDERS, 'oID=' . $ordersId . '&action=edit')) . '" '
            . 'onsubmit="return confirm(\'Delete this ' . $kind . ' row? The balance will be recalculated and the deletion logged.\')" style="display:inline">'
            . '<input type="hidden" name="securityToken" value="' . $token . '">'
            . '<input type="hidden" name="jns_op_action" value="delete_' . $kind . '">'
            . '<input type="hidden" name="jns_op_row_id" value="' . $rowId . '">'
            . '<input type="hidden" name="jns_op_idempotency_key" value="' . $idem . '">'
            . '<button type="submit" class="btn btn-default btn-xs">Delete</button></form>';
    }

    private static function recordForm($ordersId, $kind, $defaultAmount, $token, $canRestricted, array $s)
    {
        $isRefund = ($kind === 'refund');
        $idem = bin2hex(random_bytes(16));
        $receiptDefault = self::setting('receipt_default', '0') === '1';
        $h = '<form method="post" action="' . self::e(zen_href_link(FILENAME_ORDERS, 'oID=' . $ordersId . '&action=edit')) . '" '
            . 'style="border-top:1px solid #dde6ef;padding-top:10px;margin-top:10px">'
            . '<input type="hidden" name="securityToken" value="' . $token . '">'
            . '<input type="hidden" name="jns_op_action" value="record_' . $kind . '">'
            . '<input type="hidden" name="jns_op_idempotency_key" value="' . $idem . '">'
            . '<strong>' . ($isRefund ? 'Record Refund' : 'Record Payment') . '</strong> '
            . '<label>Amount $ <input type="text" name="jns_op_amount" size="9" value="'
            . ($defaultAmount > 0 ? number_format($defaultAmount, 2, '.', '') : '') . '" required></label> '
            . '<label>Type <select name="jns_op_tender" required><option value="">-- Select --</option>';
        foreach (self::tenders() as $tender => $restricted) {
            if ($restricted && !$canRestricted) {
                continue;
            }
            $label = $tender . (in_array($tender, ['Credit Card', 'PayPal'], true) ? ' (record only)' : '');
            $h .= '<option value="' . self::e($tender) . '">' . self::e($label) . '</option>';
        }
        $h .= '</select></label> '
            . '<label>Reference <input type="text" name="jns_op_reference" size="14" maxlength="32" placeholder="check # / Zelle / terminal ref"></label> '
            . '<label>Card brand <input type="text" name="jns_op_card_brand" size="9" maxlength="20" placeholder="Visa"></label> '
            . '<label>Last 4 <input type="text" name="jns_op_card_last4" size="5" maxlength="4" inputmode="numeric"></label> '
            . '<label>Name <input type="text" name="jns_op_name" size="14" maxlength="40" value="' . self::e($s['order']['customers_name']) . '"></label><br>'
            . '<label style="font-weight:normal"><input type="checkbox" name="jns_op_confirm_overpay" value="1"> Confirm overpayment (amount more than balance due)</label> ';
        if (!$isRefund) {
            $h .= '<label style="font-weight:normal">Status after: <select name="jns_op_status_choice">'
                . '<option value="none">Leave status unchanged</option>'
                . '<option value="processing">Processing (balance remains)</option>'
                . '<option value="completed">Completed (only if balance reaches $0)</option>'
                . '</select></label> '
                . '<label style="font-weight:normal"><input type="checkbox" name="jns_op_send_receipt" value="1"'
                . ($receiptDefault ? ' checked' : '') . '> Email receipt to customer</label> ';
        }
        $h .= '<button type="submit" class="btn btn-primary btn-sm">' . ($isRefund ? 'Record Refund' : 'Record Payment') . '</button>'
            . '<div style="color:#555;font-size:12px;margin-top:4px">Record only — no card is charged. Never enter a full card number, expiry or CVV; brand + last 4 only.</div>'
            . '</form>';
        return $h;
    }

    /** Handle a panel POST. Returns result array or null if not our POST. */
    public static function handlePost($ordersId)
    {
        if (empty($_POST['jns_op_action'])) {
            return null;
        }
        if (!isset($_POST['securityToken']) || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
            return ['ok' => false, 'message' => 'Security token mismatch — reload the order page and try again.', 'balance' => null];
        }
        $action = (string)$_POST['jns_op_action'];
        $idem = (string)($_POST['jns_op_idempotency_key'] ?? '');
        if ($action === 'delete_payment' || $action === 'delete_refund') {
            return self::deleteRow($action === 'delete_refund' ? 'refund' : 'payment', $ordersId, (int)($_POST['jns_op_row_id'] ?? 0), $idem);
        }
        if ($action === 'record_payment' || $action === 'record_refund') {
            return self::record($action === 'record_refund' ? 'refund' : 'payment', $ordersId, [
                'tender' => $_POST['jns_op_tender'] ?? '',
                'amount' => $_POST['jns_op_amount'] ?? '',
                'name' => $_POST['jns_op_name'] ?? '',
                'reference' => $_POST['jns_op_reference'] ?? '',
                'card_brand' => $_POST['jns_op_card_brand'] ?? '',
                'card_last4' => $_POST['jns_op_card_last4'] ?? '',
                'idempotency_key' => $idem,
                'confirm_overpay' => !empty($_POST['jns_op_confirm_overpay']),
                'status_choice' => $_POST['jns_op_status_choice'] ?? 'none',
                'send_receipt' => !empty($_POST['jns_op_send_receipt']),
            ]);
        }
        return null;
    }

    public static function recentAudit($limit = 50)
    {
        self::ensureSchema();
        $rows = [];
        $r = self::q("SELECT * FROM " . self::pfx() . "jns_order_payments_audit ORDER BY audit_id DESC LIMIT " . max(1, (int)$limit));
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        return $rows;
    }
}
