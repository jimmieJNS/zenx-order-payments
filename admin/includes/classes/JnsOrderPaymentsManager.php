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
 * zenx_order_payments / zenx_order_refunds tables. On upgrade from
 * a Super Orders store, existing so_* ledger rows are copied over
 * (old tables are left in place, never dropped).
 * Amount applied = all zenx_order_payments (including purchase-order
 * payments) minus all zenx_order_refunds; balance due = order total minus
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
        // Upgrade: copy legacy Super Orders ledger tables into zenx_ tables.
        // Old so_* tables are left in place (never dropped by this plugin).
        $ledgerMap = [
            'so_payments' => 'zenx_order_payments',
            'so_refunds' => 'zenx_order_refunds',
            'so_payment_types' => 'zenx_payment_types',
            'so_purchase_orders' => 'zenx_purchase_orders',
        ];
        foreach ($ledgerMap as $legacy => $current) {
            $curExists = !self::q("SHOW TABLES LIKE '" . str_replace('_', '\\_', $p . $current) . "'")->EOF;
            if ($curExists) {
                continue;
            }
            $legExists = !self::q("SHOW TABLES LIKE '" . str_replace('_', '\\_', $p . $legacy) . "'")->EOF;
            if ($legExists) {
                self::q("CREATE TABLE {$p}{$current} LIKE {$p}{$legacy}");
                self::q("INSERT INTO {$p}{$current} SELECT * FROM {$p}{$legacy}");
            }
        }
        $tables = [
            // Ledger tables (created only if the store does not already have them).
            "CREATE TABLE IF NOT EXISTS {$p}zenx_order_payments (payment_id INT AUTO_INCREMENT PRIMARY KEY, orders_id INT NOT NULL DEFAULT 0, payment_number VARCHAR(32) DEFAULT '', payment_name VARCHAR(40) DEFAULT '', payment_amount DECIMAL(14,2) NOT NULL DEFAULT 0, payment_type VARCHAR(20) DEFAULT '', date_posted DATETIME NULL, last_modified DATETIME NULL, purchase_order_id INT NOT NULL DEFAULT 0, KEY idx_orders (orders_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}zenx_order_refunds (refund_id INT AUTO_INCREMENT PRIMARY KEY, payment_id INT NOT NULL DEFAULT 0, orders_id INT NOT NULL DEFAULT 0, refund_number VARCHAR(32) DEFAULT '', refund_name VARCHAR(40) DEFAULT '', refund_amount DECIMAL(14,2) NOT NULL DEFAULT 0, refund_type VARCHAR(20) DEFAULT '', date_posted DATETIME NULL, last_modified DATETIME NULL, KEY idx_orders (orders_id)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}zenx_payment_types (payment_type_id INT AUTO_INCREMENT PRIMARY KEY, language_id INT NOT NULL DEFAULT 1, payment_type_code VARCHAR(4) DEFAULT '', payment_type_full VARCHAR(20) DEFAULT '') ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}zenx_purchase_orders (purchase_order_id INT AUTO_INCREMENT PRIMARY KEY, orders_id INT NOT NULL DEFAULT 0, po_number VARCHAR(32) DEFAULT '', date_posted DATETIME NULL, last_modified DATETIME NULL) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
            // Append-only audit + idempotency (unique key blocks double-submit).
            "CREATE TABLE IF NOT EXISTS {$p}jns_order_payments_audit (audit_id INT AUTO_INCREMENT PRIMARY KEY, orders_id INT NOT NULL DEFAULT 0, admin_id INT NOT NULL DEFAULT 0, admin_name VARCHAR(100) DEFAULT '', action VARCHAR(40) NOT NULL, tender VARCHAR(30) DEFAULT '', amount DECIMAL(14,2) NOT NULL DEFAULT 0, reference VARCHAR(64) DEFAULT '', balance_before DECIMAL(14,2) NOT NULL DEFAULT 0, balance_after DECIMAL(14,2) NOT NULL DEFAULT 0, detail TEXT, idempotency_key VARCHAR(64) DEFAULT NULL, created_at DATETIME NULL, UNIQUE KEY uq_idempotency (idempotency_key), KEY idx_orders (orders_id), KEY idx_created (created_at)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}jns_order_payments_settings (setting_key VARCHAR(120) PRIMARY KEY, setting_value TEXT) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($tables as $sql) {
            self::q($sql);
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
            $exists = self::q("SELECT payment_type_id FROM {$p}zenx_payment_types WHERE payment_type_full = " . self::sqlStr($full) . " LIMIT 1");
            if ($exists->EOF) {
                self::q("INSERT INTO {$p}zenx_payment_types (language_id, payment_type_code, payment_type_full) VALUES (1, " . self::sqlStr($code) . ", " . self::sqlStr($full) . ")");
            }
        }
        $seeds = [
            'record_profiles' => '1',       // admin profiles allowed to record payments
            'restricted_profiles' => '1',   // profiles allowed refunds/adjustments/deletes
            'receipt_default' => '0',       // receipt email checkbox pre-ticked?
            'status_processing_id' => '2',  // offered while a balance remains
            'status_completed_id' => '5',   // offered only when balance reaches zero
        ];
        foreach ($seeds as $k => $v) {
            self::q("INSERT IGNORE INTO {$p}jns_order_payments_settings (setting_key, setting_value) VALUES (" . self::sqlStr($k) . ", " . self::sqlStr($v) . ")");
        }
        self::$schemaReady = true;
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
        $r = self::q("SELECT * FROM {$p}zenx_order_payments WHERE orders_id = $ordersId ORDER BY date_posted, payment_id");
        while (!$r->EOF) {
            $payments[] = $r->fields;
            $r->MoveNext();
        }
        $refunds = [];
        $r = self::q("SELECT * FROM {$p}zenx_order_refunds WHERE orders_id = $ordersId ORDER BY date_posted, refund_id");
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
            self::q("INSERT INTO {$p}zenx_order_refunds (payment_id, orders_id, refund_number, refund_name, refund_amount, refund_type, date_posted, last_modified)
                     VALUES (0, $ordersId, " . self::sqlStr($ledgerNumber) . ", " . self::sqlStr($name) . ", "
                     . number_format($amount, 2, '.', '') . ", " . self::sqlStr(substr($tender, 0, 20)) . ", NOW(), NOW())");
        } else {
            self::q("INSERT INTO {$p}zenx_order_payments (orders_id, payment_number, payment_name, payment_amount, payment_type, date_posted, last_modified, purchase_order_id)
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
            $r = self::q("SELECT * FROM {$p}zenx_order_refunds WHERE refund_id = $rowId AND orders_id = $ordersId LIMIT 1");
            if ($r->EOF) {
                return ['ok' => false, 'message' => 'Refund row not found.', 'balance' => null];
            }
            $detail = 'Deleted refund #' . $rowId . ' $' . $r->fields['refund_amount'] . ' ' . $r->fields['refund_type'] . ' ' . $r->fields['refund_number'];
            self::q("DELETE FROM {$p}zenx_order_refunds WHERE refund_id = $rowId AND orders_id = $ordersId");
            $amount = (float)$r->fields['refund_amount'];
            $tender = (string)$r->fields['refund_type'];
        } else {
            $r = self::q("SELECT * FROM {$p}zenx_order_payments WHERE payment_id = $rowId AND orders_id = $ordersId LIMIT 1");
            if ($r->EOF) {
                return ['ok' => false, 'message' => 'Payment row not found.', 'balance' => null];
            }
            $detail = 'Deleted payment #' . $rowId . ' $' . $r->fields['payment_amount'] . ' ' . $r->fields['payment_type'] . ' ' . $r->fields['payment_number'];
            self::q("DELETE FROM {$p}zenx_order_payments WHERE payment_id = $rowId AND orders_id = $ordersId");
            $amount = (float)$r->fields['payment_amount'];
            $tender = (string)$r->fields['payment_type'];
        }
        $after = self::recalculate($ordersId);
        self::audit($ordersId, $kind === 'refund' ? 'delete_refund' : 'delete_payment', $tender, $amount, '', $before['balance'], $after, $detail, $idem);
        return ['ok' => true, 'message' => $detail . '. Balance due now $' . number_format($after, 2) . '.', 'balance' => $after];
    }


    /** Address block (HTML) from an order row prefix: customers_/billing_/delivery_. */
    private static function receiptAddress(array $o, $prefix)
    {
        $lines = [];
        foreach (['name', 'company', 'street_address', 'suburb'] as $k) {
            $v = trim((string)($o[$prefix . $k] ?? ''));
            if ($v !== '') $lines[] = self::e($v);
        }
        $city = trim((string)($o[$prefix . 'city'] ?? ''));
        $state = trim((string)($o[$prefix . 'state'] ?? ''));
        $zip = trim((string)($o[$prefix . 'postcode'] ?? ''));
        $csz = trim($city . ($state !== '' ? ', ' . $state : '') . ' ' . $zip);
        if ($csz !== '') $lines[] = self::e($csz);
        $country = trim((string)($o[$prefix . 'country'] ?? ''));
        if ($country !== '' && strcasecmp($country, 'United States') !== 0) $lines[] = self::e($country);
        return implode('<br>', $lines);
    }

    private static function receiptQty($q)
    {
        $q = (float)$q;
        return rtrim(rtrim(number_format($q, 2, '.', ''), '0'), '.');
    }

    /**
     * Build the JNS sales receipt for an order.
     * Returns ['subject'=>, 'text'=>, 'html'=>fragment, 'order'=>row, 'summary'=>]
     * or null when the order does not exist. $paymentNote is an optional
     * "payment just received" line (used by the Record Payment checkbox).
     */
    public static function buildSalesReceipt($ordersId, $paymentNote = '')
    {
        self::ensureSchema();
        $ordersId = (int)$ordersId;
        $summary = self::summary($ordersId);
        if ($summary === null) {
            return null;
        }
        $r = self::q("SELECT * FROM " . TABLE_ORDERS . " WHERE orders_id = $ordersId LIMIT 1");
        $o = $r->fields;
        $store = defined('STORE_NAME') ? STORE_NAME : 'JNS Flooring and Supplies';
        $storeAddress = defined('STORE_NAME_ADDRESS') ? trim(strip_tags(str_replace(['<br>', '<br/>', '<br />'], "
", STORE_NAME_ADDRESS))) : '';
        $datePurchased = !empty($o['date_purchased']) ? date('F j, Y', strtotime($o['date_purchased'])) : '';
        $balance = $summary['balance'];
        $paidInFull = $balance <= 0.004;

        // Items
        $itemsHtml = '';
        $itemsText = '';
        $pr = self::q("SELECT * FROM " . TABLE_ORDERS_PRODUCTS . " WHERE orders_id = $ordersId ORDER BY orders_products_id");
        while (!$pr->EOF) {
            $it = $pr->fields;
            $qty = (float)$it['products_quantity'];
            $line = round((float)$it['final_price'] * $qty + (float)$it['onetime_charges'], 2);
            $attrs = [];
            $ar = self::q("SELECT products_options, products_options_values FROM " . TABLE_ORDERS_PRODUCTS_ATTRIBUTES
                . " WHERE orders_id = $ordersId AND orders_products_id = " . (int)$it['orders_products_id'] . " ORDER BY orders_products_attributes_id");
            while (!$ar->EOF) {
                $attrs[] = trim($ar->fields['products_options'] . ': ' . $ar->fields['products_options_values']);
                $ar->MoveNext();
            }
            $model = trim((string)$it['products_model']);
            $itemsHtml .= '<tr>'
                . '<td style="padding:8px 6px;border-bottom:1px solid #e3ebf3;vertical-align:top">'
                . '<strong>' . self::e($it['products_name']) . '</strong>'
                . ($model !== '' ? '<br><span style="color:#5a6b7a;font-size:12px">Model: ' . self::e($model) . '</span>' : '')
                . ($attrs ? '<br><span style="color:#5a6b7a;font-size:12px">' . self::e(implode('; ', $attrs)) . '</span>' : '')
                . '</td>'
                . '<td style="padding:8px 6px;border-bottom:1px solid #e3ebf3;text-align:center;vertical-align:top">' . self::receiptQty($qty) . '</td>'
                . '<td style="padding:8px 6px;border-bottom:1px solid #e3ebf3;text-align:right;vertical-align:top">' . self::money($it['final_price']) . '</td>'
                . '<td style="padding:8px 6px;border-bottom:1px solid #e3ebf3;text-align:right;vertical-align:top"><strong>' . self::money($line) . '</strong></td></tr>';
            $itemsText .= self::receiptQty($qty) . ' x ' . $it['products_name']
                . ($model !== '' ? ' (' . $model . ')' : '')
                . ($attrs ? ' [' . implode('; ', $attrs) . ']' : '')
                . ' @ ' . self::money($it['final_price']) . ' = ' . self::money($line) . "
";
            $pr->MoveNext();
        }

        // Order totals (subtotal, shipping, tax, discounts, total...)
        $totalsHtml = '';
        $totalsText = '';
        $tr = self::q("SELECT title, text, value, class FROM " . TABLE_ORDERS_TOTAL . " WHERE orders_id = $ordersId ORDER BY sort_order, orders_total_id");
        while (!$tr->EOF) {
            $title = trim(strip_tags((string)$tr->fields['title']));
            $text = trim(strip_tags((string)$tr->fields['text']));
            if ($text === '') $text = self::money($tr->fields['value']);
            $isTotal = ($tr->fields['class'] === 'ot_total');
            $style = 'padding:5px 6px;text-align:right' . ($isTotal ? ';border-top:2px solid #1769c2;font-size:16px' : '');
            $totalsHtml .= '<tr><td style="' . $style . '">' . ($isTotal ? '<strong>' : '') . self::e($title) . ($isTotal ? '</strong>' : '') . '</td>'
                . '<td style="' . $style . ';width:130px">' . ($isTotal ? '<strong>' : '') . self::e($text) . ($isTotal ? '</strong>' : '') . '</td></tr>';
            $totalsText .= $title . ' ' . $text . "
";
            $tr->MoveNext();
        }

        // Payments recorded
        $payHtml = '';
        $payText = '';
        foreach ($summary['payments'] as $pay) {
            $when = !empty($pay['date_posted']) ? date('M j, Y', strtotime($pay['date_posted'])) : '';
            $label = trim($pay['payment_type'] . ($pay['payment_number'] !== '' ? ' ' . $pay['payment_number'] : ''));
            $payHtml .= '<tr><td style="padding:5px 6px">' . self::e($when) . '</td><td style="padding:5px 6px">' . self::e($label) . '</td>'
                . '<td style="padding:5px 6px;text-align:right">' . self::money($pay['payment_amount']) . '</td></tr>';
            $payText .= $when . '  ' . $label . '  ' . self::money($pay['payment_amount']) . "
";
        }
        foreach ($summary['refunds'] as $ref) {
            $when = !empty($ref['date_posted']) ? date('M j, Y', strtotime($ref['date_posted'])) : '';
            $label = 'Refund — ' . trim($ref['refund_type'] . ($ref['refund_number'] !== '' ? ' ' . $ref['refund_number'] : ''));
            $payHtml .= '<tr><td style="padding:5px 6px">' . self::e($when) . '</td><td style="padding:5px 6px">' . self::e($label) . '</td>'
                . '<td style="padding:5px 6px;text-align:right">-' . self::money($ref['refund_amount']) . '</td></tr>';
            $payText .= $when . '  ' . $label . '  -' . self::money($ref['refund_amount']) . "
";
        }
        if ($payHtml === '') {
            $payHtml = '<tr><td colspan="3" style="padding:5px 6px;color:#5a6b7a">No payments recorded yet.</td></tr>';
            $payText = "No payments recorded yet.
";
        }

        $badge = $paidInFull
            ? '<span style="display:inline-block;background:#1b6e2a;color:#fff;font-weight:bold;padding:4px 12px;border-radius:4px">PAID IN FULL</span>'
            : '<span style="display:inline-block;background:#b00020;color:#fff;font-weight:bold;padding:4px 12px;border-radius:4px">BALANCE DUE ' . self::money($balance) . '</span>';

        $html = '<h1 style="margin:4px 0 2px;font-size:24px;color:#000066">Sales Receipt</h1>'
            . '<p style="margin:0 0 10px;color:#43586b">Order #' . $ordersId
            . ($datePurchased !== '' ? ' &middot; ' . self::e($datePurchased) : '') . '</p>'
            . '<p style="margin:0 0 12px">' . $badge . '</p>'
            . '<p style="margin:0 0 12px">Hello ' . self::e($o['customers_name']) . ',<br>'
            . 'Thank you for shopping with ' . self::e($store) . '. '
            . ($paymentNote !== '' ? self::e($paymentNote) . ' ' : '')
            . 'Here is your sales receipt.</p>'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;margin:0 0 14px">'
            . '<thead><tr style="background:#eaf1f8">'
            . '<th style="padding:8px 6px;text-align:left">Item</th>'
            . '<th style="padding:8px 6px;text-align:center">Qty</th>'
            . '<th style="padding:8px 6px;text-align:right">Price</th>'
            . '<th style="padding:8px 6px;text-align:right">Total</th></tr></thead><tbody>'
            . $itemsHtml . '</tbody></table>'
            . '<table role="presentation" cellspacing="0" cellpadding="0" style="border-collapse:collapse;margin:0 0 14px auto;min-width:280px">'
            . $totalsHtml
            . '<tr><td style="padding:5px 6px;text-align:right">Amount paid</td><td style="padding:5px 6px;text-align:right;width:130px">' . self::money($summary['applied']) . '</td></tr>'
            . '<tr><td style="padding:5px 6px;text-align:right"><strong>Balance due</strong></td><td style="padding:5px 6px;text-align:right;width:130px"><strong>' . self::money(max(0, $balance)) . '</strong></td></tr>'
            . '</table>'
            . '<h2 style="font-size:16px;color:#000066;margin:14px 0 6px">Payments</h2>'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;margin:0 0 14px">' . $payHtml . '</table>'
            . (!empty($o['payment_method']) ? '<p style="margin:0 0 6px"><strong>Payment method:</strong> ' . self::e($o['payment_method']) . '</p>' : '')
            . (!empty($o['shipping_method']) ? '<p style="margin:0 0 14px"><strong>Shipping / pickup:</strong> ' . self::e(strip_tags($o['shipping_method'])) . '</p>' : '')
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;margin:0 0 14px"><tr>'
            . '<td style="vertical-align:top;padding-right:14px;width:50%"><strong>Billed to</strong><br>' . self::receiptAddress($o, 'billing_') . '</td>'
            . '<td style="vertical-align:top;width:50%"><strong>Deliver to</strong><br>' . self::receiptAddress($o, 'delivery_') . '</td>'
            . '</tr></table>'
            . '<p style="margin:0 0 4px">Questions about this receipt? Call us at <strong>727-807-9516</strong>'
            . (defined('STORE_OWNER_EMAIL_ADDRESS') ? ' or reply to this email' : '') . '.</p>'
            . '<p style="margin:0;color:#43586b">' . self::e($store)
            . ($storeAddress !== '' ? '<br>' . nl2br(self::e($storeAddress)) : '') . '</p>';

        $text = "SALES RECEIPT
" . $store . "
"
            . ($storeAddress !== '' ? $storeAddress . "
" : '')
            . "727-807-9516

"
            . 'Order #' . $ordersId . ($datePurchased !== '' ? ' - ' . $datePurchased : '') . "
"
            . ($paidInFull ? "PAID IN FULL

" : 'BALANCE DUE ' . self::money($balance) . "

")
            . 'Hello ' . $o['customers_name'] . ",
"
            . 'Thank you for shopping with ' . $store . '. '
            . ($paymentNote !== '' ? $paymentNote . ' ' : '')
            . "Here is your sales receipt.

"
            . $itemsText . "
" . $totalsText
            . 'Amount paid: ' . self::money($summary['applied']) . "
"
            . 'Balance due: ' . self::money(max(0, $balance)) . "

"
            . "Payments:
" . $payText
            . (!empty($o['payment_method']) ? "
Payment method: " . $o['payment_method'] . "
" : '')
            . (!empty($o['shipping_method']) ? 'Shipping / pickup: ' . strip_tags($o['shipping_method']) . "
" : '')
            . "
Questions about this receipt? Call 727-807-9516.
";

        return [
            'subject' => 'Sales Receipt - Order #' . $ordersId . ' - ' . $store,
            'text' => $text,
            'html' => $html,
            'order' => $o,
            'summary' => $summary,
        ];
    }

    /**
     * Email the sales receipt. $toOverride lets staff send to a corrected
     * address; empty uses the order's customer email. Audited; the
     * idempotency key blocks a double-click sending twice.
     */
    public static function sendSalesReceipt($ordersId, $toOverride = '', $paymentNote = '', $idemKey = '')
    {
        $ordersId = (int)$ordersId;
        if ($idemKey !== '' && self::idemSeen($idemKey)) {
            return ['ok' => true, 'message' => 'Sales receipt already sent (duplicate submit ignored).'];
        }
        $receipt = self::buildSalesReceipt($ordersId, $paymentNote);
        if ($receipt === null) {
            return ['ok' => false, 'message' => 'Order not found.'];
        }
        $to = trim((string)$toOverride);
        if ($to === '') {
            $to = trim((string)$receipt['order']['customers_email_address']);
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !function_exists('zen_mail')) {
            return ['ok' => false, 'message' => 'No valid customer email address for this receipt.'];
        }
        $store = defined('STORE_NAME') ? STORE_NAME : 'JNS Flooring and Supplies';
        $from = defined('EMAIL_FROM') ? EMAIL_FROM : $to;
        $htmlMsg = ['RECEIPT_BODY' => $receipt['html'], 'EMAIL_TO_ADDRESS' => $to];
        try {
            zen_mail((string)$receipt['order']['customers_name'], $to, $receipt['subject'],
                $receipt['text'], $store, $from, $htmlMsg, 'sales_receipt');
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Sales receipt email could not be sent.'];
        }
        $s = $receipt['summary'];
        self::audit($ordersId, 'send_sales_receipt', '', $s['applied'], '', $s['balance'], $s['balance'],
            'Sales receipt emailed to ' . $to, $idemKey);
        return ['ok' => true, 'message' => 'Sales receipt emailed to ' . $to . '.'];
    }

    private static function sendReceipt(array $order, $amount, $tender, $balanceAfter)
    {
        $note = 'We received your payment of ' . self::money($amount) . ' (' . $tender . ').';
        $result = self::sendSalesReceipt((int)$order['orders_id'], '', $note);
        return !empty($result['ok']);
    }


    private static function e($s)
    {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    }

    private static function money($v)
    {
        return '$' . number_format((float)$v, 2);
    }


    /** Navigation buttons for the order-edit page (top buttons + payments panel). */
    public static function renderOrderNav($ordersId, $compact = false)
    {
        $ordersId = (int)$ordersId;
        $o = self::q("SELECT customers_id FROM " . TABLE_ORDERS . " WHERE orders_id = $ordersId LIMIT 1");
        if ($o->EOF) {
            return '';
        }
        $customersId = (int)$o->fields['customers_id'];
        // Preserve the orders-list filters that rode in on the edit URL.
        $keep = [];
        foreach (['statusFilterSelect', 'search', 'search_orders_products', 'cID', 'page'] as $k) {
            if (isset($_GET[$k]) && $_GET[$k] !== '') {
                $keep[$k] = $_GET[$k];
            }
        }
        $listParams = http_build_query($keep);
        $editParams = static function ($id) use ($keep) {
            return http_build_query(array_merge($keep, ['oID' => (int)$id, 'action' => 'edit']));
        };
        $prev = self::q("SELECT orders_id FROM " . TABLE_ORDERS . " WHERE orders_id < $ordersId ORDER BY orders_id DESC LIMIT 1");
        $next = self::q("SELECT orders_id FROM " . TABLE_ORDERS . " WHERE orders_id > $ordersId ORDER BY orders_id ASC LIMIT 1");
        $btn = 'class="btn btn-default btn-sm" role="button" style="margin:0 6px 6px 0"';
        $h = '<span class="zenx-order-nav noprint" style="display:inline-block">';
        if (!$compact && !$prev->EOF) {
            $h .= '<a ' . $btn . ' href="' . zen_href_link(FILENAME_ORDERS, $editParams($prev->fields['orders_id'])) . '">&laquo; Previous Order ' . (int)$prev->fields['orders_id'] . '</a>';
        }
        $h .= '<a ' . $btn . ' href="' . zen_href_link(FILENAME_ORDERS, $listParams) . '">Back to Orders</a>'
            . '<a ' . $btn . ' href="' . zen_href_link(FILENAME_CUSTOMERS) . '">Customers</a>';
        if ($customersId > 0) {
            $h .= '<a ' . $btn . ' href="' . zen_href_link(FILENAME_CUSTOMERS, 'cID=' . $customersId . '&action=edit') . '">This Customer</a>';
        }
        if (!$compact && !$next->EOF) {
            $h .= '<a ' . $btn . ' href="' . zen_href_link(FILENAME_ORDERS, $editParams($next->fields['orders_id'])) . '">Next Order ' . (int)$next->fields['orders_id'] . ' &raquo;</a>';
        }
        return $h . '</span>';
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

        $h = '<style>
#zenx-order-payments{color:#172b3a!important;color-scheme:light}
#zenx-order-payments .panel,#zenx-order-payments{background:#fbfdff!important}
#zenx-order-payments h3,#zenx-order-payments h4,#zenx-order-payments p,#zenx-order-payments label,#zenx-order-payments td,#zenx-order-payments th{color:#172b3a!important}
#zenx-order-payments h3{font-size:20px!important;font-weight:700!important;line-height:1.3!important}
#zenx-order-payments h3 small{color:#43586b!important;font-size:13px!important}
#zenx-order-payments table{background:#fff!important;border-collapse:collapse!important}
#zenx-order-payments th,#zenx-order-payments td{background:#fff!important;border-color:#d7e1ec!important;padding:7px 9px!important}
#zenx-order-payments thead th{background:#eaf1f8!important}
#zenx-order-payments form{display:flex!important;flex-wrap:wrap!important;align-items:flex-end!important;gap:10px 14px!important}
#zenx-order-payments form>strong{flex:0 0 100%!important;font-size:15px!important}
#zenx-order-payments label{display:inline-flex!important;flex-direction:column!important;gap:4px!important;font-weight:600!important;margin:0!important}
#zenx-order-payments label:has(>input[type="checkbox"]),#zenx-order-payments label:has(>input[type="radio"]){flex-direction:row!important;align-items:center!important;font-weight:500!important;padding-bottom:7px!important}
#zenx-order-payments input[type="text"],#zenx-order-payments input[type="number"],#zenx-order-payments select,#zenx-order-payments textarea{background:#fff!important;color:#102a43!important;border:1px solid #91a9bf!important;border-radius:6px!important;min-height:34px!important;padding:6px 8px!important;box-shadow:none!important}
#zenx-order-payments input::placeholder{color:#526f84!important;opacity:1!important}
#zenx-order-payments input[type="checkbox"],#zenx-order-payments input[type="radio"]{accent-color:#1769c2!important;width:16px!important;height:16px!important;margin:0!important}
#zenx-order-payments input:focus,#zenx-order-payments select:focus,#zenx-order-payments textarea:focus{border-color:#1769c2!important;outline:2px solid rgba(23,105,194,.25)!important;outline-offset:1px!important}
#zenx-order-payments .btn-default{background:#fff!important;color:#173a56!important;border:1px solid #91a9bf!important}
#zenx-order-payments .btn-default:hover,#zenx-order-payments .btn-default:focus{background:#eaf1f8!important;color:#102a43!important}
#zenx-order-payments .btn-primary{background:#1769c2!important;color:#fff!important;border-color:#1769c2!important}
#zenx-order-payments .btn-danger{background:#b42318!important;color:#fff!important;border-color:#b42318!important}
</style>'
            . '<div class="row noprint" id="zenx-order-payments" style="margin:12px 0">'
            . '<div class="panel panel-default" style="border:1px solid #c9d4e0;border-radius:8px;padding:14px 16px;background:#fbfdff">'
            . '<div class="noprint" style="position:sticky;top:8px;z-index:5;background:#fbfdff;padding:6px 0 2px;margin-bottom:8px;border-bottom:1px solid #dde6ef">' . self::renderOrderNav($ordersId) . '</div>'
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

        $h .= self::salesReceiptForm($ordersId, $token, $s);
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
        return '<form method="post" action="' . zen_href_link(FILENAME_ORDERS, 'oID=' . $ordersId . '&action=edit') . '" '
            . 'onsubmit="return confirm(\'Delete this ' . $kind . ' row? The balance will be recalculated and the deletion logged.\')" style="display:inline">'
            . '<input type="hidden" name="securityToken" value="' . $token . '">'
            . '<input type="hidden" name="oID" value="' . (int)$ordersId . '">'
            . '<input type="hidden" name="jns_op_action" value="delete_' . $kind . '">'
            . '<input type="hidden" name="jns_op_row_id" value="' . $rowId . '">'
            . '<input type="hidden" name="jns_op_idempotency_key" value="' . $idem . '">'
            . '<button type="submit" class="btn btn-default btn-xs">Delete</button></form>';
    }


    /** Sales receipt email: preview + send to the customer (or a corrected address). */
    private static function salesReceiptForm($ordersId, $token, array $s)
    {
        $idem = bin2hex(random_bytes(16));
        $email = self::e($s['order']['customers_email_address'] ?? '');
        $receipt = self::buildSalesReceipt($ordersId);
        $last = self::q("SELECT detail, created_at FROM " . self::pfx() . "jns_order_payments_audit"
            . " WHERE orders_id = " . (int)$ordersId . " AND action = 'send_sales_receipt'"
            . " ORDER BY audit_id DESC LIMIT 1");
        $lastNote = '';
        if (!$last->EOF) {
            $lastNote = '<div style="color:#43586b;font-size:12px;margin-top:4px">Last sent: '
                . self::e(substr((string)$last->fields['created_at'], 0, 16)) . ' — '
                . self::e($last->fields['detail']) . '</div>';
        }
        $preview = '';
        if ($receipt !== null) {
            $logo = (defined('HTTP_CATALOG_SERVER') ? HTTP_CATALOG_SERVER : '')
                . (defined('DIR_WS_CATALOG') ? DIR_WS_CATALOG : '/') . 'email/header-jns.jpg';
            $preview = '<details style="margin-top:8px"><summary style="cursor:pointer;font-weight:600">Preview sales receipt email</summary>'
                . '<div style="background:#fff;border:1px solid #c9d4e0;border-radius:6px;padding:14px 18px;margin-top:8px;max-width:680px">'
                . '<img src="' . self::e($logo) . '" alt="JNS Flooring and Supplies" width="550" height="110" style="max-width:100%;height:auto">'
                . $receipt['html'] . '</div></details>';
        }
        return '<form method="post" action="' . zen_href_link(FILENAME_ORDERS, 'oID=' . $ordersId . '&action=edit') . '" '
            . 'style="border-top:1px solid #dde6ef;padding-top:10px;margin-top:10px" '
            . 'onsubmit="return confirm(\'Email the sales receipt for order #' . (int)$ordersId . ' to the address shown?\')">'
            . '<input type="hidden" name="securityToken" value="' . $token . '">'
            . '<input type="hidden" name="oID" value="' . (int)$ordersId . '">'
            . '<input type="hidden" name="jns_op_action" value="send_sales_receipt">'
            . '<input type="hidden" name="jns_op_idempotency_key" value="' . $idem . '">'
            . '<strong>Sales Receipt Email</strong> '
            . '<label>Send to <input type="text" name="jns_op_receipt_email" size="34" maxlength="96" value="' . $email . '"></label> '
            . '<button type="submit" class="btn btn-primary btn-sm">Email Sales Receipt</button>'
            . '<div style="color:#555;font-size:12px;margin-top:4px;flex:0 0 100%">Full branded receipt: items, totals, payments and balance due. Nothing is sent until you click.</div>'
            . $lastNote . $preview
            . '</form>';
    }

    private static function recordForm($ordersId, $kind, $defaultAmount, $token, $canRestricted, array $s)
    {
        $isRefund = ($kind === 'refund');
        $idem = bin2hex(random_bytes(16));
        $receiptDefault = self::setting('receipt_default', '0') === '1';
        $h = '<form method="post" action="' . zen_href_link(FILENAME_ORDERS, 'oID=' . $ordersId . '&action=edit') . '" '
            . 'style="border-top:1px solid #dde6ef;padding-top:10px;margin-top:10px">'
            . '<input type="hidden" name="securityToken" value="' . $token . '">'
            . '<input type="hidden" name="oID" value="' . (int)$ordersId . '">'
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
                . ($receiptDefault ? ' checked' : '') . '> Email sales receipt to customer</label> ';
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
        if ($action === 'send_sales_receipt') {
            if (!self::canRecord()) {
                return ['ok' => false, 'message' => 'Your admin profile is not allowed to email sales receipts.', 'balance' => null];
            }
            $result = self::sendSalesReceipt($ordersId, (string)($_POST['jns_op_receipt_email'] ?? ''), '', $idem);
            $result['balance'] = null;
            return $result;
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
