<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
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
 * Record Payment / Record Refund are RECORD ONLY: entering
 * "Credit Card" / "PayPal" there records money already taken
 * elsewhere. The gateway refund sections are payment-type aware:
 * Authorize.Net Refund / Void shows only when the order has an
 * Authorize.Net charge, PayPal Refund only when it has a PayPal
 * capture (mixed payments show each section for its portion), and
 * other tenders (Zelle/cash/check/House Credit/store credit) get
 * Record Refund guidance with no gateway button. Gateway buttons
 * use the credentials already configured in Modules > Payment and
 * only record ledger / Zen Books entries after gateway approval.
 * Never enter a full card number, expiry or CVV — brand + last 4 only.
 *
 * @license GNU General Public License v2.0
 */
class ZenxOrderPaymentsManager
{
    private static $schemaReady = false;
    private static $profileCache = null;
    /** Test double for the gateway HTTP call: fn(string $url, string $json): string */
    private static $gatewayTransport = null;
    /** Test double for PayPal HTTP: fn(string $url, array $headers, string $body): array{0:int,1:string} */
    private static $paypalTransport = null;

    public static function setGatewayTransportForTest($transport)
    {
        self::$gatewayTransport = $transport;
    }

    public static function setPaypalTransportForTest($transport)
    {
        self::$paypalTransport = $transport;
    }

    /** Tender label => restricted (refund/adjustment-level permission)? */
    /** General default tender list. Shops edit it in Settings
     *  (comma-separated; prefix a tender with * for restricted-only). */
    public static function defaultTenders(): string
    {
        return 'Cash, Check, Zelle, Debit, Credit Card, PayPal, ACH, Store Credit, House Credit, Gift Certificate, *Adjustment';
    }

    public static function tenders()
    {
        $raw = trim(self::setting('tenders', ''));
        if ($raw === '') $raw = self::defaultTenders();
        $out = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if ($part === '') continue;
            $restricted = $part[0] === '*';
            $name = trim(ltrim($part, '*'));
            if ($name !== '') $out[$name] = $restricted;
        }
        return $out !== [] ? $out : ['Cash' => false, 'Adjustment' => true];
    }

    /** Editable customer-email wording; blank setting = general default.
     *  Placeholders: {order_id} {store_name} {amount} {method}. */
    public static function wording(string $key, string $default, array $vars = []): string
    {
        $v = trim(self::setting($key, ''));
        if ($v === '') $v = $default;
        return $vars ? strtr($v, $vars) : $v;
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
        return "'" . str_replace(['\\', "'"], ['\\\\', "''"], self::str($s)) . "'";
    }

    /** Scalar request/DB value as string; arrays/objects become '' (never a warning). */
    public static function str($v)
    {
        return is_scalar($v) ? (string)$v : '';
    }

    /** Cut to a column length without splitting a UTF-8 character. */
    private static function cut($s, $len)
    {
        $s = self::str($s);
        return function_exists('mb_substr') ? mb_substr($s, 0, $len, 'UTF-8') : substr($s, 0, $len);
    }

    /**
     * Read a typed money amount strictly. Readable: 12, 12.5, 12.50,
     * 1,250.00, $12.50, $ 12.50. Anything whose shape is unclear
     * (1.234,50 / 12,50 / 12.5O / 12 50 / 1e3 / 10.999 / -5 / empty)
     * is refused with a message naming the field - never saved as a
     * different amount. Returns [ok, value, message].
     */
    public static function parseAmount($raw, $field = 'Amount')
    {
        $typed = trim(self::str($raw));
        $show = $typed === '' ? '(blank)' : '"' . self::cut($typed, 40) . '"';
        $refuse = static function ($why) use ($field, $show) {
            return [false, 0.0, $field . ' ' . $show . ' ' . $why
                . ' Type it like 12.50 (thousands commas are fine, like 1,250.00). Nothing was recorded.'];
        };
        if ($typed === '') {
            return $refuse('is empty and could not be read.');
        }
        $v = $typed;
        if (strpos($v, '$') === 0) {
            $v = trim(substr($v, 1));
        }
        if (!preg_match('/^(?:[1-9]\d{0,2}(?:,\d{3})+|\d+)(?:\.\d{1,2})?$/', $v)) {
            return $refuse('could not be read as an amount.');
        }
        $amount = round((float)str_replace(',', '', $v), 2);
        if ($amount <= 0) {
            return [false, 0.0, $field . ' must be more than $0.00. Nothing was recorded.'];
        }
        if ($amount > 9999999999.99) {
            return $refuse('is too large to record.');
        }
        return [true, $amount, ''];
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
            "CREATE TABLE IF NOT EXISTS {$p}zenx_order_payments_audit (audit_id INT AUTO_INCREMENT PRIMARY KEY, orders_id INT NOT NULL DEFAULT 0, admin_id INT NOT NULL DEFAULT 0, admin_name VARCHAR(100) DEFAULT '', action VARCHAR(40) NOT NULL, tender VARCHAR(30) DEFAULT '', amount DECIMAL(14,2) NOT NULL DEFAULT 0, reference VARCHAR(64) DEFAULT '', balance_before DECIMAL(14,2) NOT NULL DEFAULT 0, balance_after DECIMAL(14,2) NOT NULL DEFAULT 0, detail TEXT, idempotency_key VARCHAR(64) DEFAULT NULL, created_at DATETIME NULL, UNIQUE KEY uq_idempotency (idempotency_key), KEY idx_orders (orders_id), KEY idx_created (created_at)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}zenx_order_payments_settings (setting_key VARCHAR(120) PRIMARY KEY, setting_value TEXT) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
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
            self::q("INSERT IGNORE INTO {$p}zenx_order_payments_settings (setting_key, setting_value) VALUES (" . self::sqlStr($k) . ", " . self::sqlStr($v) . ")");
        }
        self::$schemaReady = true;
    }

    public static function setting($key, $default = '')
    {
        self::ensureSchema();
        $r = self::q("SELECT setting_value FROM " . self::pfx() . "zenx_order_payments_settings WHERE setting_key = " . self::sqlStr($key) . " LIMIT 1");
        return (!$r->EOF) ? (string)$r->fields['setting_value'] : $default;
    }

    public static function setSetting($key, $value)
    {
        self::ensureSchema();
        self::q("INSERT INTO " . self::pfx() . "zenx_order_payments_settings (setting_key, setting_value) VALUES (" . self::sqlStr($key) . ", " . self::sqlStr($value) . ") ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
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
        self::syncGatewayLedger($o->fields);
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
        $balance = round($total - $applied, 2);
        if (!isset($o->fields['balance_due']) || $o->fields['balance_due'] === null || $o->fields['balance_due'] === ''
            || abs($balance - round((float)$o->fields['balance_due'], 2)) > 0.004) {
            self::q("UPDATE " . TABLE_ORDERS . " SET balance_due = " . number_format($balance, 2, '.', '') . " WHERE orders_id = $ordersId");
            $o->fields['balance_due'] = $balance;
        }
        return [
            'order' => $o->fields,
            'payments' => $payments,
            'refunds' => $refunds,
            'total' => $total,
            'paid' => round($paid, 2),
            'refunded' => round($refunded, 2),
            'applied' => $applied,
            'balance' => $balance,
            'stored_balance' => round((float)$o->fields['balance_due'], 2),
        ];
    }


    /**
     * v1.0.11: ledger approved Authorize.Net gateway transactions
     * that checkout captured but nobody recorded, so Amount paid /
     * Balance due (panel and invoice PDF) match reality instead of
     * showing $0 paid on a paid order. Runs from summary(), i.e.
     * whenever the panel/invoice is viewed; each transaction is
     * ledgered once (dedupe by TransID in the reference, or by
     * amount + card last-4 for rows recorded by hand/POS before
     * this sync existed). Held-for-review (response 4) and
     * auth-only transactions are not money received and are
     * skipped. Ledger + audit only - no Zen Books entry (the sale
     * itself is already in the books; books entries here are for
     * refunds recorded through this panel).
     */
    private static function syncGatewayLedger(array $order): void
    {
        try {
            $ordersId = (int)$order['orders_id'];
            $p = self::pfx();
            $table = $p . 'authorizenet_accept';
            if (self::q("SHOW TABLES LIKE '" . str_replace('_', '\\_', $table) . "'")->EOF) {
                return;
            }
            $txns = [];
            $r = self::q("SELECT * FROM {$table} WHERE orders_id = $ordersId AND response_code = 1 ORDER BY id");
            while (!$r->EOF) {
                $txns[] = $r->fields;
                $r->MoveNext();
            }
            if (!$txns) {
                return;
            }
            $existingPay = [];
            $r = self::q("SELECT payment_number, payment_amount FROM {$p}zenx_order_payments WHERE orders_id = $ordersId");
            while (!$r->EOF) {
                $existingPay[] = $r->fields;
                $r->MoveNext();
            }
            $existingRef = [];
            $r = self::q("SELECT refund_number, refund_amount FROM {$p}zenx_order_refunds WHERE orders_id = $ordersId");
            while (!$r->EOF) {
                $existingRef[] = $r->fields;
                $r->MoveNext();
            }
            $already = static function (array $rows, string $numKey, string $amtKey, string $transId, float $amount, string $last4): bool {
                foreach ($rows as $row) {
                    $num = (string)$row[$numKey];
                    if ($transId !== '' && strpos($num, $transId) !== false) {
                        return true;
                    }
                    if ($last4 !== '' && abs(round((float)$row[$amtKey], 2) - $amount) < 0.005
                        && strpos($num, $last4) !== false) {
                        return true;
                    }
                }
                return false;
            };
            foreach ($txns as $t) {
                $type = (string)$t['transaction_type'];
                $isCapture = $type === 'authCaptureTransaction';
                $isRefund = $type === 'refundTransaction' || $type === 'voidTransaction';
                if (!$isCapture && !$isRefund) {
                    continue;
                }
                $amount = round((float)$t['amount'], 2);
                if ($amount <= 0) {
                    continue;
                }
                $transId = (string)$t['trans_id'];
                $last4 = substr(preg_replace('/\D/', '', (string)$t['account_number']), -4);
                $brand = trim((string)$t['account_type']);
                $reference = self::cut(trim(($brand !== '' ? $brand . ' ' : '')
                    . ($last4 !== '' ? 'XXXX' . $last4 . ' ' : '') . $transId), 32);
                $when = !empty($t['date_added']) && $t['date_added'] > '2001-01-01'
                    ? (string)$t['date_added'] : date('Y-m-d H:i:s');
                $name = self::cut($order['customers_name'] ?? '', 40);
                if ($isCapture) {
                    if ($already($existingPay, 'payment_number', 'payment_amount', $transId, $amount, $last4)) {
                        continue;
                    }
                    self::q("INSERT INTO {$p}zenx_order_payments (orders_id, payment_number, payment_name, payment_amount, payment_type, date_posted, last_modified, purchase_order_id)
                        VALUES ($ordersId, " . self::sqlStr($reference) . ", " . self::sqlStr($name) . ", "
                        . number_format($amount, 2, '.', '') . ", 'Credit Card', " . self::sqlStr($when) . ", NOW(), 0)");
                    $existingPay[] = ['payment_number' => $reference, 'payment_amount' => $amount];
                    self::audit($ordersId, 'gateway_sync_payment', 'Credit Card', $amount, $reference, 0, 0,
                        'Authorize.Net capture auto-recorded (TransID ' . $transId . ')', '');
                } else {
                    if ($already($existingRef, 'refund_number', 'refund_amount', $transId, $amount, $last4)) {
                        continue;
                    }
                    self::q("INSERT INTO {$p}zenx_order_refunds (payment_id, orders_id, refund_number, refund_name, refund_amount, refund_type, date_posted, last_modified)
                        VALUES (0, $ordersId, " . self::sqlStr($reference) . ", " . self::sqlStr($name) . ", "
                        . number_format($amount, 2, '.', '') . ", 'Credit Card', " . self::sqlStr($when) . ", NOW())");
                    $existingRef[] = ['refund_number' => $reference, 'refund_amount' => $amount];
                    self::audit($ordersId, 'gateway_sync_refund', 'Credit Card', $amount, $reference, 0, 0,
                        'Authorize.Net ' . ($type === 'voidTransaction' ? 'void' : 'refund')
                        . ' auto-recorded (TransID ' . $transId . ')', '');
                }
            }
        } catch (Throwable $e) {
            // Display must never fatal because the gateway mirror is absent.
        }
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
        $adminName = self::cut($_SESSION['admin_name'] ?? '', 100);
        self::q("INSERT INTO " . self::pfx() . "zenx_order_payments_audit
            (orders_id, admin_id, admin_name, action, tender, amount, reference, balance_before, balance_after, detail, idempotency_key, created_at)
            VALUES (" . (int)$ordersId . ", $adminId, " . self::sqlStr($adminName) . ", " . self::sqlStr($action) . ", "
            . self::sqlStr(self::cut($tender, 30)) . ", " . number_format((float)$amount, 2, '.', '') . ", " . self::sqlStr(self::cut($reference, 64)) . ", "
            . number_format((float)$before, 2, '.', '') . ", " . number_format((float)$after, 2, '.', '') . ", "
            . self::sqlStr($detail) . ", " . ($idemKey !== '' ? self::sqlStr($idemKey) : 'NULL') . ", NOW())");
    }

    private static function idemSeen($idemKey)
    {
        $idemKey = self::cut($idemKey, 64);
        if ($idemKey === '') {
            return false;
        }
        $r = self::q("SELECT audit_id FROM " . self::pfx() . "zenx_order_payments_audit WHERE idempotency_key = " . self::sqlStr($idemKey) . " LIMIT 1");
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
        $tender = self::str($in['tender'] ?? '');
        [$amountOk, $amount, $amountMsg] = self::parseAmount($in['amount'] ?? '', $isRefund ? 'Refund amount' : 'Amount');
        $name = self::cut(trim(self::str($in['name'] ?? '')), 40);
        $reference = self::cut(trim(self::str($in['reference'] ?? '')), 32);
        $brand = self::cut(trim(self::str($in['card_brand'] ?? '')), 20);
        $last4 = preg_replace('/\D/', '', self::str($in['card_last4'] ?? ''));
        $idem = self::cut(trim(self::str($in['idempotency_key'] ?? '')), 64);
        $confirmOverpay = !empty($in['confirm_overpay']);
        $statusChoice = self::str($in['status_choice'] ?? 'none');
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
        if (!$amountOk) {
            return ['ok' => false, 'message' => $amountMsg, 'balance' => null];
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
            $ledgerNumber = self::cut($ledgerNumber, 32);
        }
        $p = self::pfx();
        if ($isRefund) {
            self::q("INSERT INTO {$p}zenx_order_refunds (payment_id, orders_id, refund_number, refund_name, refund_amount, refund_type, date_posted, last_modified)
                     VALUES (0, $ordersId, " . self::sqlStr($ledgerNumber) . ", " . self::sqlStr($name) . ", "
                     . number_format($amount, 2, '.', '') . ", " . self::sqlStr(self::cut($tender, 20)) . ", NOW(), NOW())");
        } else {
            self::q("INSERT INTO {$p}zenx_order_payments (orders_id, payment_number, payment_name, payment_amount, payment_type, date_posted, last_modified, purchase_order_id)
                     VALUES ($ordersId, " . self::sqlStr($ledgerNumber) . ", " . self::sqlStr($name) . ", "
                     . number_format($amount, 2, '.', '') . ", " . self::sqlStr(self::cut($tender, 20)) . ", NOW(), NOW(), 0)");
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
        $idem = self::cut($idem, 64);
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

    // -----------------------------------------------------------------
    // Branded documents (invoice PDF/email, sales receipt, refund/void)
    // Light design: store name/address/phone left, logo right, navy
    // #173f63 table header. Everything store-neutral: name, address and
    // phone come from the store's own Zen Cart settings, the logo from
    // the store's template/email header image when one is on disk.
    // -----------------------------------------------------------------

    private static function brandName()
    {
        return defined('STORE_NAME') ? trim((string)STORE_NAME) : 'Store';
    }

    /** Store address lines from STORE_NAME_ADDRESS, name/phone deduped. */
    private static function brandAddressLines()
    {
        if (!defined('STORE_NAME_ADDRESS')) return [];
        $raw = str_replace(['<br>', '<br/>', '<br />', '<BR>', '<BR/>', '<BR />'], "\n", (string)STORE_NAME_ADDRESS);
        $phoneDigits = preg_replace('/\D/', '', self::storePhone());
        $nameNorm = preg_replace('/[^a-z0-9]/', '', strtolower(self::brandName()));
        $lines = [];
        foreach (explode("\n", strip_tags($raw)) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $norm = preg_replace('/[^a-z0-9]/', '', strtolower($line));
            if ($norm === $nameNorm) continue;
            // First address line is usually the store name again (maybe
            // worded slightly differently); drop near-duplicates of it.
            if ($lines === [] && $nameNorm !== '' && similar_text($norm, $nameNorm) / max(1, strlen($nameNorm)) > 0.72
                && !preg_match('/^\d/', $line)) {
                continue;
            }
            if ($phoneDigits !== '' && preg_replace('/\D/', '', $line) === $phoneDigits) continue;
            $lines[] = $line;
        }
        return $lines;
    }

    /**
     * Store logo on disk + its public URL, or null. Prefers a plain
     * template logo (zenX template setting / HEADER_LOGO_IMAGE) over
     * the wide email header banner, which already contains the store
     * name/address as part of the image.
     * Returns ['path'=>filesystem path, 'url'=>public URL] or null.
     */
    private static function brandLogo()
    {
        static $cache = false;
        if ($cache !== false) return $cache;
        $cache = null;
        if (!defined('DIR_FS_CATALOG')) return $cache;
        $candidates = []; // catalog-relative paths, best first
        // Core email logo first, so receipts/invoices use the exact
        // same logo file as the core email shell.
        if (defined('EMAIL_LOGO_FILENAME') && trim((string)EMAIL_LOGO_FILENAME) !== '') {
            $candidates[] = 'email/' . ltrim(trim((string)EMAIL_LOGO_FILENAME), '/');
        }
        foreach (['ZENX_TPL_LOGO_FILE', 'HEADER_LOGO_IMAGE'] as $const) {
            if (!defined($const)) continue;
            $file = trim((string)constant($const));
            if ($file === '' || strpos($file, '..') !== false) continue;
            if (strpos($file, '/') !== false) {
                $candidates[] = ltrim($file, '/');
            } else {
                foreach ((array)glob(DIR_FS_CATALOG . 'includes/templates/*/images/' . $file) as $hit) {
                    $candidates[] = substr($hit, strlen(DIR_FS_CATALOG));
                }
                $candidates[] = 'images/' . $file;
            }
        }
        $candidates[] = 'email/header-zenx.jpg';
        $candidates[] = 'email/header.jpg';
        $candidates[] = 'email/header.png';
        foreach (array_unique($candidates) as $rel) {
            $path = DIR_FS_CATALOG . $rel;
            if (!is_file($path) || !is_readable($path)) continue;
            $info = @getimagesize($path);
            if ($info === false || empty($info[0])) continue;
            $url = (defined('HTTP_CATALOG_SERVER') ? HTTP_CATALOG_SERVER : '')
                . (defined('DIR_WS_CATALOG') ? DIR_WS_CATALOG : '/')
                . implode('/', array_map('rawurlencode', explode('/', str_replace('\\', '/', $rel))));
            $cache = ['path' => $path, 'url' => $url, 'width' => (int)$info[0], 'height' => (int)$info[1]];
            return $cache;
        }
        return $cache;
    }

    /** Public URL for a product image file ('' when none on file). */
    private static function productImageUrl($imageFile)
    {
        $imageFile = trim((string)$imageFile);
        if ($imageFile === '' || strpos($imageFile, '..') !== false) return '';
        $dir = defined('DIR_WS_IMAGES') ? DIR_WS_IMAGES : 'images/';
        return (defined('HTTP_CATALOG_SERVER') ? HTTP_CATALOG_SERVER : '')
            . (defined('DIR_WS_CATALOG') ? DIR_WS_CATALOG : '/') . $dir
            . implode('/', array_map('rawurlencode', explode('/', str_replace('\\', '/', $imageFile))));
    }

    private static function badgeHtml($balance)
    {
        return $balance <= 0.004
            ? '<span style="display:inline-block;background:#1b6e2a;color:#ffffff;font-weight:bold;padding:5px 14px;border-radius:999px;font-size:13px">PAID IN FULL</span>'
            : '<span style="display:inline-block;background:#b00020;color:#ffffff;font-weight:bold;padding:5px 14px;border-radius:999px;font-size:13px">BALANCE DUE ' . self::money($balance) . '</span>';
    }

    /**
     * Branded document header + title row (HTML email fragment).
     * Left: store name/address/phone. Right: store logo.
     * Then the document title, meta line and optional badge.
     */
    private static function brandHeaderHtml($title, $meta = '', $badge = '', $withHeader = true)
    {
        $logo = self::brandLogo();
        $phone = self::storePhone();
        $left = '<div style="font-size:20px;font-weight:bold;color:#173f63;line-height:1.2">' . self::e(self::brandName()) . '</div>';
        foreach (self::brandAddressLines() as $line) {
            $left .= '<div style="font-size:12px;color:#43586b;line-height:1.35">' . self::e($line) . '</div>';
        }
        if ($phone !== '') {
            $left .= '<div style="font-size:12px;color:#43586b;line-height:1.35">' . self::e($phone) . '</div>';
        }
        $right = $logo !== null
            ? '<img src="' . self::e($logo['url']) . '" alt="' . self::e(self::brandName()) . '" style="max-width:230px;max-height:72px;width:auto;height:auto">'
            : '';
        // Sent mail goes through zen_mail(), whose core email
        // template already renders the store header once; email
        // callers pass $withHeader=false. Previews keep it.
        $headerHtml = $withHeader
            ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;border-bottom:3px solid #173f63;margin:0 0 14px"><tr>'
            . '<td style="vertical-align:top;padding:0 12px 10px 0">' . $left . '</td>'
            . '<td style="vertical-align:top;text-align:right;padding:0 0 10px">' . $right . '</td>'
            . '</tr></table>'
            : '';
        return $headerHtml
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;margin:0 0 12px"><tr>'
            . '<td style="vertical-align:middle"><span style="font-size:24px;font-weight:bold;color:#173f63">' . self::e($title) . '</span>'
            . ($meta !== '' ? '<div style="color:#43586b;font-size:13px;margin-top:2px">' . self::e($meta) . '</div>' : '')
            . '</td>'
            . ($badge !== '' ? '<td style="vertical-align:middle;text-align:right;padding-left:12px">' . $badge . '</td>' : '')
            . '</tr></table>';
    }

    private static function brandFooterHtml($question = 'Questions about this document?')
    {
        $phone = self::storePhone();
        $addr = self::brandAddressLines();
        return '<p style="margin:14px 0 4px">' . self::e($question)
            . ($phone !== '' ? ' Call us at <strong>' . self::e($phone) . '</strong>' : '')
            . (defined('STORE_OWNER_EMAIL_ADDRESS') ? ($phone !== '' ? ' or reply to this email' : ' Reply to this email') : '') . '.</p>'
            . '<p style="margin:0;color:#43586b;font-size:13px"><strong style="color:#173f63">' . self::e(self::brandName()) . '</strong>'
            . ($addr ? '<br>' . self::e(implode(', ', $addr)) : '')
            . ($phone !== '' ? '<br>' . self::e($phone) : '') . '</p>';
    }

    /**
     * Branded items table: image / qty / item / model / price / total.
     * Rows are orders_products rows with optional _attrs (strings) and
     * _product_image (products.products_image).
     */
    private static function itemsTableHtml(array $items)
    {
        $th = 'padding:9px 8px;color:#ffffff;font-size:12px;letter-spacing:.04em;text-transform:uppercase';
        $html = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;margin:0 0 14px">'
            . '<thead><tr style="background:#173f63">'
            . '<th style="' . $th . ';text-align:left;border-radius:6px 0 0 0">Image</th>'
            . '<th style="' . $th . ';text-align:center">Qty</th>'
            . '<th style="' . $th . ';text-align:left">Item</th>'
            . '<th style="' . $th . ';text-align:left">Model</th>'
            . '<th style="' . $th . ';text-align:right">Price</th>'
            . '<th style="' . $th . ';text-align:right;border-radius:0 6px 0 0">Total</th>'
            . '</tr></thead><tbody>';
        $i = 0;
        foreach ($items as $it) {
            $qty = (float)$it['products_quantity'];
            $line = round((float)$it['final_price'] * $qty + (float)($it['onetime_charges'] ?? 0), 2);
            $imgUrl = self::productImageUrl($it['_product_image'] ?? '');
            $img = $imgUrl !== ''
                ? '<img src="' . self::e($imgUrl) . '" alt="" width="54" height="54" style="width:54px;height:54px;object-fit:contain;border:1px solid #d7e1ec;border-radius:6px;background:#ffffff">'
                : '<div style="width:54px;height:54px;border:1px solid #d7e1ec;border-radius:6px;background:#eef3f8;color:#8aa5bd;text-align:center;line-height:54px;font-size:18px">&mdash;</div>';
            $attrs = $it['_attrs'] ?? [];
            $td = 'padding:8px;border-bottom:1px solid #e3ebf3;vertical-align:top' . ($i % 2 ? ';background:#f4f8fc' : '');
            $html .= '<tr>'
                . '<td style="' . $td . ';width:62px">' . $img . '</td>'
                . '<td style="' . $td . ';text-align:center">' . self::receiptQty($qty) . '</td>'
                . '<td style="' . $td . '"><strong>' . self::e($it['products_name']) . '</strong>'
                . ($attrs ? '<br><span style="color:#5a6b7a;font-size:12px">' . self::e(implode('; ', $attrs)) . '</span>' : '')
                . '</td>'
                . '<td style="' . $td . ';color:#43586b;font-size:12px;word-break:break-word">' . self::e(trim((string)($it['products_model'] ?? ''))) . '</td>'
                . '<td style="' . $td . ';text-align:right;white-space:nowrap">' . self::money($it['final_price']) . '</td>'
                . '<td style="' . $td . ';text-align:right;white-space:nowrap"><strong>' . self::money($line) . '</strong></td></tr>';
            $i++;
        }
        return $html . '</tbody></table>';
    }

    /** Order totals + amount paid / balance due, right-aligned table. */
    private static function totalsTableHtml(array $totals, array $summary)
    {
        $html = '<table role="presentation" cellspacing="0" cellpadding="0" style="border-collapse:collapse;margin:0 0 14px auto;min-width:290px">';
        foreach ($totals as $t) {
            $title = trim(html_entity_decode(strip_tags((string)$t['title']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $text = trim(html_entity_decode(strip_tags((string)$t['text']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($text === '') $text = self::money($t['value']);
            $isTotal = (($t['class'] ?? '') === 'ot_total');
            $style = 'padding:5px 8px;text-align:right' . ($isTotal ? ';border-top:2px solid #173f63;font-size:16px;color:#173f63' : '');
            $html .= '<tr><td style="' . $style . '">' . ($isTotal ? '<strong>' : '') . self::e($title) . ($isTotal ? '</strong>' : '') . '</td>'
                . '<td style="' . $style . ';width:130px;white-space:nowrap">' . ($isTotal ? '<strong>' : '') . self::e($text) . ($isTotal ? '</strong>' : '') . '</td></tr>';
        }
        $html .= '<tr><td style="padding:5px 8px;text-align:right">Amount paid</td>'
            . '<td style="padding:5px 8px;text-align:right;width:130px;white-space:nowrap">' . self::money($summary['applied']) . '</td></tr>'
            . '<tr><td style="padding:6px 8px;text-align:right;background:#eaf1f8;border-radius:6px 0 0 6px"><strong>Balance due</strong></td>'
            . '<td style="padding:6px 8px;text-align:right;width:130px;white-space:nowrap;background:#eaf1f8;border-radius:0 6px 6px 0"><strong>'
            . self::money(max(0, $summary['balance'])) . '</strong></td></tr></table>';
        return $html;
    }

    /**
     * Build the store sales receipt for an order.
     * Returns ['subject'=>, 'text'=>, 'html'=>fragment, 'order'=>row, 'summary'=>]
     * or null when the order does not exist. $paymentNote is an optional
     * "payment just received" line (used by the Record Payment checkbox).
     */
    public static function buildSalesReceipt($ordersId, $paymentNote = '', $withHeader = true)
    {
        self::ensureSchema();
        $ordersId = (int)$ordersId;
        $summary = self::summary($ordersId);
        if ($summary === null) {
            return null;
        }
        $r = self::q("SELECT * FROM " . TABLE_ORDERS . " WHERE orders_id = $ordersId LIMIT 1");
        $o = $r->fields;
        $store = defined('STORE_NAME') ? STORE_NAME : 'Store';
        $storeAddress = defined('STORE_NAME_ADDRESS') ? trim(strip_tags(str_replace(['<br>', '<br/>', '<br />'], "
", STORE_NAME_ADDRESS))) : '';
        $datePurchased = !empty($o['date_purchased']) ? date('F j, Y', strtotime($o['date_purchased'])) : '';
        $balance = $summary['balance'];
        $paidInFull = $balance <= 0.004;

        // Items (with product image for the branded table)
        $items = [];
        $itemsText = '';
        $pr = self::q("SELECT op.*, p.products_image AS _product_image FROM " . TABLE_ORDERS_PRODUCTS . " op"
            . " LEFT JOIN " . (defined('TABLE_PRODUCTS') ? TABLE_PRODUCTS : self::pfx() . 'products') . " p ON p.products_id = op.products_id"
            . " WHERE op.orders_id = $ordersId ORDER BY op.orders_products_id");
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
            $it['_attrs'] = $attrs;
            $items[] = $it;
            $model = trim((string)$it['products_model']);
            $itemsText .= self::receiptQty($qty) . ' x ' . $it['products_name']
                . ($model !== '' ? ' (' . $model . ')' : '')
                . ($attrs ? ' [' . implode('; ', $attrs) . ']' : '')
                . ' @ ' . self::money($it['final_price']) . ' = ' . self::money($line) . "\n";
            $pr->MoveNext();
        }
        $itemsHtml = self::itemsTableHtml($items);

        // Order totals (subtotal, shipping, tax, discounts, total...)
        $totals = [];
        $totalsText = '';
        $tr = self::q("SELECT title, text, value, class FROM " . TABLE_ORDERS_TOTAL . " WHERE orders_id = $ordersId ORDER BY sort_order, orders_total_id");
        while (!$tr->EOF) {
            $totals[] = $tr->fields;
            $title = trim(html_entity_decode(strip_tags((string)$tr->fields['title']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $text = trim(html_entity_decode(strip_tags((string)$tr->fields['text']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($text === '') $text = self::money($tr->fields['value']);
            $totalsText .= $title . ' ' . $text . "\n";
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

        $phone = self::storePhone();
        $html = self::brandHeaderHtml('Sales Receipt',
                'Order #' . $ordersId . ($datePurchased !== '' ? ' - ' . $datePurchased : ''),
                self::badgeHtml($balance), $withHeader)
            . '<p style="margin:0 0 12px">Hello ' . self::e($o['customers_name']) . ',<br>'
            . 'Thank you for shopping with ' . self::e($store) . '. '
            . ($paymentNote !== '' ? self::e($paymentNote) . ' ' : '')
            . 'Here is your sales receipt.</p>'
            . $itemsHtml
            . self::totalsTableHtml($totals, $summary)
            . '<h2 style="font-size:16px;color:#173f63;margin:14px 0 6px">Payments</h2>'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;margin:0 0 14px">'
            . '<thead><tr style="background:#173f63">'
            . '<th style="padding:7px 8px;color:#ffffff;font-size:12px;text-align:left;border-radius:6px 0 0 0">Date</th>'
            . '<th style="padding:7px 8px;color:#ffffff;font-size:12px;text-align:left">Description</th>'
            . '<th style="padding:7px 8px;color:#ffffff;font-size:12px;text-align:right;border-radius:0 6px 0 0">Amount</th></tr></thead>'
            . '<tbody>' . $payHtml . '</tbody></table>'
            . (!empty($o['payment_method']) ? '<p style="margin:0 0 6px"><strong>Payment method:</strong> ' . self::e($o['payment_method']) . '</p>' : '')
            . (!empty($o['shipping_method']) ? '<p style="margin:0 0 14px"><strong>Shipping / pickup:</strong> ' . self::e(html_entity_decode(strip_tags((string)$o['shipping_method']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) . '</p>' : '')
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;margin:0 0 6px"><tr>'
            . '<td style="vertical-align:top;padding-right:14px;width:50%"><strong style="color:#173f63">Billed to</strong><br>' . self::receiptAddress($o, 'billing_') . '</td>'
            . '<td style="vertical-align:top;width:50%"><strong style="color:#173f63">Deliver to</strong><br>' . self::receiptAddress($o, 'delivery_') . '</td>'
            . '</tr></table>'
            . self::brandFooterHtml('Questions about this receipt?');

        $text = "SALES RECEIPT
" . $store . "
"
            . ($storeAddress !== '' ? $storeAddress . "
" : '')
            . ($phone !== '' ? $phone . "\n" : '') . "\n"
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
            . "\nQuestions about this receipt?" . ($phone !== '' ? " Call $phone." : '') . "\n";

        return [
            'subject' => self::wording('receipt_subject', 'Sales Receipt - Order #{order_id} - {store_name}', ['{order_id}' => $ordersId, '{store_name}' => $store]),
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
        $idemKey = self::cut($idemKey, 64);
        $paymentNote = self::str($paymentNote);
        $ordersId = (int)$ordersId;
        if ($idemKey !== '' && self::idemSeen($idemKey)) {
            return ['ok' => true, 'message' => 'Sales receipt already sent (duplicate submit ignored).'];
        }
        $receipt = self::buildSalesReceipt($ordersId, $paymentNote, false); // core email shell adds header
        if ($receipt === null) {
            return ['ok' => false, 'message' => 'Order not found.'];
        }
        $to = trim(self::str($toOverride));
        if ($to === '') {
            $to = trim((string)$receipt['order']['customers_email_address']);
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !function_exists('zen_mail')) {
            return ['ok' => false, 'message' => 'No valid customer email address for this receipt.'];
        }
        $store = defined('STORE_NAME') ? STORE_NAME : 'Store';
        $from = defined('EMAIL_FROM') ? EMAIL_FROM : $to;
        $htmlMsg = ['RECEIPT_BODY' => $receipt['html'], 'EMAIL_TO_ADDRESS' => $to];
        try {
            $sent = zen_mail((string)$receipt['order']['customers_name'], $to, $receipt['subject'],
                $receipt['text'], $store, $from, $htmlMsg, 'sales_receipt');
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Sales receipt email could not be sent.'];
        }
        if ($sent === false) {
            return ['ok' => false, 'message' => 'Sales receipt email could not be sent (email sending may be disabled).'];
        }
        $s = $receipt['summary'];
        self::audit($ordersId, 'send_sales_receipt', '', $s['applied'], '', $s['balance'], $s['balance'],
            'Sales receipt emailed to ' . $to, $idemKey);
        return ['ok' => true, 'message' => 'Sales receipt emailed to ' . $to . '.'];
    }


    // -----------------------------------------------------------------
    // Invoice PDF: download (save) + email to customer with attachment
    // -----------------------------------------------------------------

    /** Plain-text address lines for the PDF (billing_/delivery_ prefix). */
    private static function pdfAddressLines(array $o, $prefix)
    {
        $lines = [];
        foreach (['name', 'company', 'street_address', 'suburb'] as $k) {
            $v = trim((string)($o[$prefix . $k] ?? ''));
            if ($v !== '') $lines[] = $v;
        }
        $city = trim((string)($o[$prefix . 'city'] ?? ''));
        $state = trim((string)($o[$prefix . 'state'] ?? ''));
        $zip = trim((string)($o[$prefix . 'postcode'] ?? ''));
        $csz = trim($city . ($state !== '' ? ', ' . $state : '') . ' ' . $zip);
        if ($csz !== '') $lines[] = $csz;
        $country = trim((string)($o[$prefix . 'country'] ?? ''));
        if ($country !== '' && strcasecmp($country, 'United States') !== 0) $lines[] = $country;
        return $lines;
    }

    /** Convert UTF-8 to WinAnsi so core PDF fonts can render it. */
    private static function pdfText($s)
    {
        // orders_total text stores the discount minus as an HTML entity
        // (&#8209;); decode entities first so they never print literally.
        $s = html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace(["\r\n", "\r", "\u{2014}", "\u{2013}", "\u{2011}", "\u{2212}", "\u{2019}", "\u{2018}", "\u{201C}", "\u{201D}", "\u{2022}", "\u{00A0}"],
            ["\n", "\n", '-', '-', '-', '-', "'", "'", '"', '"', '-', ' '], $s);
        // Convert exactly once: text already converted to Windows-1252
        // (by pdfWrap/pdfWidth on its way here) is no longer valid
        // UTF-8, and converting it again drops accented letters
        // (Facade with a cedilla printed without it).
        if (function_exists('iconv') && (!function_exists('mb_check_encoding') || mb_check_encoding($s, 'UTF-8'))) {
            $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
            if ($converted !== false) $s = $converted;
        }
        return preg_replace('/[^\x20-\x7E\xA0-\xFF\n]/', '', $s);
    }

    private static function pdfEscape($s)
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::pdfText($s));
    }

    /** Approximate Helvetica text width in points. */
    private static function pdfWidth($s, $size, $bold = false)
    {
        return strlen(self::pdfText($s)) * $size * ($bold ? 0.56 : 0.52);
    }

    /** Word-wrap to a point width; returns array of lines. */
    private static function pdfWrap($s, $size, $maxWidth, $bold = false)
    {
        $lines = [];
        foreach (explode("\n", self::pdfText($s)) as $paragraph) {
            $words = preg_split('/\s+/', trim($paragraph));
            $line = '';
            foreach ($words as $word) {
                if ($word === '') continue;
                // Break a single word wider than the column (long URLs/models)
                while (self::pdfWidth($word, $size, $bold) > $maxWidth && strlen($word) > 1) {
                    $cut = max(1, (int)floor(strlen($word) * $maxWidth / self::pdfWidth($word, $size, $bold)));
                    if ($line !== '') { $lines[] = $line; $line = ''; }
                    $lines[] = substr($word, 0, $cut);
                    $word = substr($word, $cut);
                }
                $try = $line === '' ? $word : $line . ' ' . $word;
                if (self::pdfWidth($try, $size, $bold) > $maxWidth && $line !== '') {
                    $lines[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $lines[] = $line;
        }
        return $lines === [] ? [''] : $lines;
    }

    /**
     * Any image file as embeddable JPEG bytes for the hand-rolled PDF.
     * JPEGs pass through (optionally downscaled); PNG/GIF convert via
     * GD on a white background. $maxDim > 0 downscales the long side
     * (product thumbnails, so a big catalog photo cannot bloat the PDF).
     * Returns ['bytes'=>, 'width'=>, 'height'=>] or null.
     */
    private static function pdfImageBytes($path, $maxDim = 0)
    {
        if (!is_file($path) || !is_readable($path)) return null;
        $info = @getimagesize($path);
        if ($info === false || empty($info[0]) || empty($info[1])) return null;
        $w = (int)$info[0]; $h = (int)$info[1];
        $needsScale = $maxDim > 0 && max($w, $h) > $maxDim;
        if (($info[2] ?? 0) === IMAGETYPE_JPEG && !$needsScale) {
            $bytes = @file_get_contents($path);
            return ($bytes !== false && $bytes !== '')
                ? ['bytes' => $bytes, 'width' => $w, 'height' => $h] : null;
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return null;
        $img = @imagecreatefromstring((string)@file_get_contents($path));
        if ($img === false) return null;
        $scale = $needsScale ? $maxDim / max($w, $h) : 1.0;
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));
        $flat = imagecreatetruecolor($nw, $nh);
        $white = imagecolorallocate($flat, 255, 255, 255);
        imagefill($flat, 0, 0, $white);
        imagecopyresampled($flat, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($flat, null, 85);
        $bytes = ob_get_clean();
        imagedestroy($img);
        imagedestroy($flat);
        return ($bytes !== false && $bytes !== '')
            ? ['bytes' => $bytes, 'width' => $nw, 'height' => $nh] : null;
    }

    /** Store logo as embeddable JPEG bytes (same source as HTML docs). */
    private static function pdfLogo()
    {
        $logo = self::brandLogo();
        return $logo === null ? null : self::pdfImageBytes($logo['path']);
    }

    /** Product thumbnail for the invoice table, or null when no image. */
    private static function pdfProductImage($imageFile)
    {
        static $cache = [];
        $imageFile = trim((string)$imageFile);
        if ($imageFile === '' || !defined('DIR_FS_CATALOG')) return null;
        if (array_key_exists($imageFile, $cache)) return $cache[$imageFile];
        $dir = defined('DIR_WS_IMAGES') ? DIR_WS_IMAGES : 'images/';
        $base = realpath(DIR_FS_CATALOG . $dir);
        $path = $base === false ? false : realpath($base . '/' . $imageFile);
        // Never follow a stored image path outside the images folder.
        $result = ($path !== false && strpos($path, $base) === 0)
            ? self::pdfImageBytes($path, 160) : null;
        $cache[$imageFile] = $result;
        return $result;
    }

    /**
     * Build a real PDF invoice for an order (no external library needed).
     * Returns ['filename'=>, 'bytes'=>, 'order'=>row, 'summary'=>] or null.
     */
    public static function buildInvoicePdf($ordersId)
    {
        self::ensureSchema();
        $ordersId = (int)$ordersId;
        $summary = self::summary($ordersId);
        if ($summary === null) {
            return null;
        }
        $r = self::q("SELECT * FROM " . TABLE_ORDERS . " WHERE orders_id = $ordersId LIMIT 1");
        $o = $r->fields;
        $store = defined('STORE_NAME') ? STORE_NAME : 'Store';
        $storeAddress = defined('STORE_NAME_ADDRESS')
            ? trim(strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", STORE_NAME_ADDRESS))) : '';
        $datePurchased = !empty($o['date_purchased']) ? date('F j, Y', strtotime($o['date_purchased'])) : '';
        $balance = $summary['balance'];
        $paidInFull = $balance <= 0.004;

        $items = [];
        $pr = self::q("SELECT op.*, p.products_image AS _product_image FROM " . TABLE_ORDERS_PRODUCTS . " op"
            . " LEFT JOIN " . (defined('TABLE_PRODUCTS') ? TABLE_PRODUCTS : self::pfx() . 'products') . " p ON p.products_id = op.products_id"
            . " WHERE op.orders_id = $ordersId ORDER BY op.orders_products_id");
        while (!$pr->EOF) {
            $it = $pr->fields;
            $attrs = [];
            $ar = self::q("SELECT products_options, products_options_values FROM " . TABLE_ORDERS_PRODUCTS_ATTRIBUTES
                . " WHERE orders_id = $ordersId AND orders_products_id = " . (int)$it['orders_products_id']
                . " ORDER BY orders_products_attributes_id");
            while (!$ar->EOF) {
                $attrs[] = trim($ar->fields['products_options'] . ': ' . $ar->fields['products_options_values']);
                $ar->MoveNext();
            }
            $it['_attrs'] = $attrs;
            $items[] = $it;
            $pr->MoveNext();
        }
        $totals = [];
        $tr = self::q("SELECT title, text, value, class FROM " . TABLE_ORDERS_TOTAL
            . " WHERE orders_id = $ordersId ORDER BY sort_order, orders_total_id");
        while (!$tr->EOF) {
            $totals[] = $tr->fields;
            $tr->MoveNext();
        }

        // --- tiny PDF writer (Letter, Helvetica core fonts) ---
        $pages = [];
        $content = '';
        $y = 0.0;
        $left = 48.0;
        $right = 564.0;
        $newPage = static function () use (&$pages, &$content, &$y) {
            if ($content !== '') $pages[] = $content;
            $content = '';
            $y = 744.0;
        };
        // $color: [r,g,b] 0-1, or null for the legacy gray level.
        $text = static function ($x, $yy, $s, $size = 10, $bold = false, $gray = 0.0, $color = null) use (&$content) {
            $fill = $color !== null
                ? sprintf('%.3F %.3F %.3F rg', $color[0], $color[1], $color[2])
                : sprintf('%.3F g', $gray);
            $content .= sprintf("BT /%s %.1F Tf %s %.1F %.1F Td (%s) Tj ET\n",
                $bold ? 'F2' : 'F1', $size, $fill, $x, $yy, self::pdfEscape($s));
        };
        $textRight = static function ($xRight, $yy, $s, $size = 10, $bold = false, $gray = 0.0, $color = null) use ($text) {
            $text($xRight - self::pdfWidth($s, $size, $bold), $yy, $s, $size, $bold, $gray, $color);
        };
        $rect = static function ($x, $yy, $w, $h, $color) use (&$content) {
            $content .= sprintf("%.3F %.3F %.3F rg %.1F %.1F %.1F %.1F re f 0 g\n",
                $color[0], $color[1], $color[2], $x, $yy, $w, $h);
        };
        $navy = [0x17 / 255, 0x3f / 255, 0x63 / 255];
        $white = [1.0, 1.0, 1.0];
        $line = static function ($x1, $yy, $x2, $gray = 0.8, $width = 0.7) use (&$content) {
            $content .= sprintf("%.3F G %.1F w %.1F %.1F m %.1F %.1F l S\n", $gray, $width, $x1, $yy, $x2, $yy);
        };
        $ensure = static function ($needed) use (&$y, $newPage) {
            if ($y - $needed < 56) $newPage();
        };

        $logo = self::pdfLogo();
        // Product thumbnails, deduped: name => image, plus per-line map.
        $pdfImages = [];   // XObject name => ['bytes','width','height']
        $itemImageName = []; // orders_products_id => XObject name
        if ($logo !== null) $pdfImages['Im1'] = $logo;
        $imgSeq = 1;
        $seenImage = [];
        foreach ($items as $it) {
            $thumb = self::pdfProductImage($it['_product_image'] ?? '');
            if ($thumb === null) continue;
            $key = md5($thumb['bytes']);
            if (!isset($seenImage[$key])) {
                $imgSeq++;
                $seenImage[$key] = 'Im' . $imgSeq;
                $pdfImages[$seenImage[$key]] = $thumb;
            }
            $itemImageName[(int)$it['orders_products_id']] = $seenImage[$key];
        }
        $newPage();
        // Header: store name/address/phone left, logo right, then the
        // invoice title/order/badge stacked under the logo.
        $headerTop = $y + 8;
        $text($left, $y, $store, 16, true, 0.0, $navy);
        $leftY = $y - 16;
        foreach (self::brandAddressLines() as $addrLine) {
            $text($left, $leftY, $addrLine, 9.5, false, 0.3);
            $leftY -= 12;
        }
        $phone = self::storePhone();
        if ($phone !== '') {
            $text($left, $leftY, $phone, 9.5, false, 0.3);
            $leftY -= 12;
        }
        $rightY = $headerTop;
        if ($logo !== null) {
            $logoW = 210.0;
            $logoH = $logoW * $logo['height'] / max(1, $logo['width']);
            if ($logoH > 64.0) { $logoH = 64.0; $logoW = $logoH * $logo['width'] / max(1, $logo['height']); }
            $content .= sprintf("q %.1F 0 0 %.1F %.1F %.1F cm /Im1 Do Q\n",
                $logoW, $logoH, $right - $logoW, $rightY - $logoH);
            $rightY -= $logoH + 6;
        }
        $rightY -= 16;
        $textRight($right, $rightY, 'INVOICE', 20, true, 0.0, $navy);
        $rightY -= 16;
        $textRight($right, $rightY, 'Order #' . $ordersId, 11, true);
        if ($datePurchased !== '') {
            $rightY -= 14;
            $textRight($right, $rightY, $datePurchased, 10, false, 0.3);
        }
        // Balance badge: filled pill, white bold text.
        $badge = $paidInFull ? 'PAID IN FULL' : 'BALANCE DUE ' . self::money($balance);
        $badgeW = self::pdfWidth($badge, 10.5, true) + 24;
        $rightY -= 26;
        $rect($right - $badgeW, $rightY - 5, $badgeW, 20,
            $paidInFull ? [0x1b / 255, 0x6e / 255, 0x2a / 255] : [0xb0 / 255, 0x00, 0x20 / 255]);
        $textRight($right - 12, $rightY, $badge, 10.5, true, 0.0, $white);
        $y = min($leftY, $rightY - 8) - 4;
        $rect($left, $y, $right - $left, 2.2, $navy);
        $y -= 20;

        // Billed to / Deliver to
        $colW = 250;
        $billLines = self::pdfAddressLines($o, 'billing_');
        $delLines = self::pdfAddressLines($o, 'delivery_');
        if ($delLines === []) $delLines = $billLines;
        $text($left, $y, 'Billed to', 10.5, true, 0.0, $navy);
        $text($left + 266, $y, 'Deliver to', 10.5, true, 0.0, $navy);
        $y -= 14;
        $addrStartY = $y;
        foreach ($billLines as $addrLine) {
            foreach (self::pdfWrap($addrLine, 10, $colW) as $wrapped) {
                $text($left, $y, $wrapped, 10);
                $y -= 13;
            }
        }
        $billEndY = $y;
        $y = $addrStartY;
        foreach ($delLines as $addrLine) {
            foreach (self::pdfWrap($addrLine, 10, $colW) as $wrapped) {
                $text($left + 266, $y, $wrapped, 10);
                $y -= 13;
            }
        }
        $y = min($billEndY, $y);
        $contact = [];
        if (!empty($o['customers_telephone'])) $contact[] = 'Phone: ' . $o['customers_telephone'];
        if (!empty($o['customers_email_address'])) $contact[] = 'Email: ' . $o['customers_email_address'];
        foreach ($contact as $contactLine) {
            $text($left, $y, $contactLine, 9.5, false, 0.3);
            $y -= 12;
        }
        $y -= 8;

        // Items table: image / qty / item / model / price / total,
        // navy header row with white text.
        $imgX = $left + 4;
        $qtyRight = 132.0;
        $itemX = 140.0;
        $modelX = 338.0;
        $priceRight = 492.0;
        $totalRight = $right;
        $drawItemsHeader = static function () use (&$content, &$y, $left, $right, $text, $textRight, $rect, $navy, $white, $imgX, $qtyRight, $itemX, $modelX, $priceRight, $totalRight) {
            $rect($left, $y - 5, $right - $left, 20, $navy);
            $text($imgX, $y, 'IMAGE', 8.5, true, 0.0, $white);
            $textRight($qtyRight, $y, 'QTY', 8.5, true, 0.0, $white);
            $text($itemX, $y, 'ITEM', 8.5, true, 0.0, $white);
            $text($modelX, $y, 'MODEL', 8.5, true, 0.0, $white);
            $textRight($priceRight, $y, 'PRICE', 8.5, true, 0.0, $white);
            $textRight($totalRight - 4, $y, 'TOTAL', 8.5, true, 0.0, $white);
            $y -= 24;
        };
        $ensure(44);
        $drawItemsHeader();
        $rowIndex = 0;
        foreach ($items as $it) {
            $qty = (float)$it['products_quantity'];
            $lineTotal = round((float)$it['final_price'] * $qty + (float)$it['onetime_charges'], 2);
            $nameLines = self::pdfWrap((string)$it['products_name'], 10, 188, true);
            $wrappedSubs = [];
            foreach ($it['_attrs'] as $attr) {
                foreach (self::pdfWrap($attr, 8.5, 188) as $wrapped) $wrappedSubs[] = $wrapped;
            }
            $modelLines = self::pdfWrap(trim((string)$it['products_model']), 8.5, 84);
            $imgName = $itemImageName[(int)$it['orders_products_id']] ?? null;
            $textH = count($nameLines) * 12.5 + count($wrappedSubs) * 10.5;
            $rowH = max($imgName !== null ? 44 : 16, $textH + 6, count($modelLines) * 10.5 + 6);
            if ($y - $rowH < 56) {
                $newPage();
                $drawItemsHeader();
            }
            if ($rowIndex % 2 === 1) {
                $rect($left, $y - $rowH + 8, $right - $left, $rowH, [0xf4 / 255, 0xf8 / 255, 0xfc / 255]);
            }
            if ($imgName !== null) {
                $thumb = $pdfImages[$imgName];
                $box = 40.0;
                $scale = min($box / max(1, $thumb['width']), $box / max(1, $thumb['height']));
                $iw = $thumb['width'] * $scale;
                $ih = $thumb['height'] * $scale;
                $content .= sprintf("q %.1F 0 0 %.1F %.1F %.1F cm /%s Do Q\n",
                    $iw, $ih, $imgX + ($box - $iw) / 2, $y + 8 - $ih, $imgName);
            } else {
                $rect($imgX, $y - 34, 42, 42, [0xee / 255, 0xf3 / 255, 0xf8 / 255]);
                $text($imgX + 17, $y - 18, '-', 14, false, 0.55);
            }
            $rowY = $y;
            foreach ($nameLines as $nameLine) {
                $text($itemX, $rowY, $nameLine, 10, true);
                $rowY -= 12.5;
            }
            foreach ($wrappedSubs as $subLine) {
                $text($itemX, $rowY, $subLine, 8.5, false, 0.35);
                $rowY -= 10.5;
            }
            $modelY = $y;
            foreach ($modelLines as $modelLine) {
                if ($modelLine !== '') $text($modelX, $modelY, $modelLine, 8.5, false, 0.25);
                $modelY -= 10.5;
            }
            $textRight($qtyRight, $y, self::receiptQty($qty), 10);
            $textRight($priceRight, $y, self::money($it['final_price']), 10);
            $textRight($totalRight - 4, $y, self::money($lineTotal), 10, true);
            $y -= $rowH;
            $line($left, $y + 4, $right, 0.88, 0.5);
            $rowIndex++;
        }
        $y -= 6;

        // Totals block (right)
        $totalsRows = [];
        foreach ($totals as $totalRow) {
            $title = trim(strip_tags((string)$totalRow['title']));
            $value = trim(strip_tags((string)$totalRow['text']));
            if ($value === '') $value = self::money($totalRow['value']);
            $totalsRows[] = [$title, $value, $totalRow['class'] === 'ot_total'];
        }
        $totalsRows[] = ['Amount paid', self::money($summary['applied']), false];
        $totalsRows[] = ['Balance due', self::money(max(0, $balance)), true];
        // Keep the totals block together instead of orphaning Balance due.
        $ensure(min(190, count($totalsRows) * 16 + 8));
        foreach ($totalsRows as [$title, $value, $isTotal]) {
            $size = $isTotal ? 11 : 10;
            // Wrap long titles (freight lines) inside the page instead of
            // running off the left edge; value stays on the first line.
            $titleLines = self::pdfWrap($title, $size, 330, $isTotal);
            $ensure(count($titleLines) * 13 + 6);
            if ($isTotal) $rect(364, $y + 11, $right - 364, 1.6, $navy);
            $rowY = $y;
            foreach ($titleLines as $titleLine) {
                $textRight($priceRight, $rowY, $titleLine, $size, $isTotal, 0.0, $isTotal ? $navy : null);
                $rowY -= 13;
            }
            $textRight($totalRight - 4, $y, $value, $size, $isTotal, 0.0, $isTotal ? $navy : null);
            $y = $rowY - 2;
        }
        $y -= 8;

        // Payments recorded
        $payRows = [];
        foreach ($summary['payments'] as $pay) {
            $when = !empty($pay['date_posted']) ? date('M j, Y', strtotime($pay['date_posted'])) : '';
            $label = trim($pay['payment_type'] . ($pay['payment_number'] !== '' ? ' ' . $pay['payment_number'] : ''));
            $payRows[] = [$when, $label, self::money($pay['payment_amount'])];
        }
        foreach ($summary['refunds'] as $ref) {
            $when = !empty($ref['date_posted']) ? date('M j, Y', strtotime($ref['date_posted'])) : '';
            $label = 'Refund - ' . trim($ref['refund_type'] . ($ref['refund_number'] !== '' ? ' ' . $ref['refund_number'] : ''));
            $payRows[] = [$when, $label, '-' . self::money($ref['refund_amount'])];
        }
        if ($payRows !== []) {
            $ensure(30 + count($payRows) * 13);
            $text($left, $y, 'Payments', 11, true, 0.0, $navy);
            $y -= 16;
            foreach ($payRows as [$when, $label, $amount]) {
                $labelLines = self::pdfWrap($label, 9.5, 310);
                $ensure(count($labelLines) * 13 + 2);
                $text($left + 4, $y, $when, 9.5, false, 0.25);
                $rowY = $y;
                foreach ($labelLines as $labelLine) {
                    $text($left + 110, $rowY, $labelLine, 9.5);
                    $rowY -= 13;
                }
                $textRight($totalRight - 4, $y, $amount, 9.5);
                $y = $rowY;
            }
            $y -= 6;
        }

        foreach (['payment_method' => 'Payment method: ', 'shipping_method' => 'Shipping / pickup: '] as $field => $prefix) {
            if (empty($o[$field])) continue;
            $footerLines = self::pdfWrap($prefix . strip_tags((string)$o[$field]), 9.5, $right - $left);
            $ensure(count($footerLines) * 13 + 4);
            foreach ($footerLines as $footerLine) {
                $text($left, $y, $footerLine, 9.5, false, 0.25);
                $y -= 13;
            }
            $y -= 1;
        }
        $ensure(30);
        $y -= 6;
        $text($left, $y, 'Thank you for your business.', 10, false, 0.25);
        $pages[] = $content;

        // Assemble PDF objects
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $pageObjNums = [];
        $nextObj = 5;
        foreach ($pages as $i => $pageContent) {
            $pageObjNums[$i] = $nextObj;
            $kids[] = $nextObj . ' 0 R';
            $nextObj += 2;
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pages) . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $imageObjs = [];
        foreach ($pdfImages as $imgName => $img) {
            $imageObjs[$imgName] = $nextObj;
            $objects[$nextObj] = '<< /Type /XObject /Subtype /Image /Width ' . $img['width']
                . ' /Height ' . $img['height'] . ' /ColorSpace /DeviceRGB /BitsPerComponent 8'
                . ' /Filter /DCTDecode /Length ' . strlen($img['bytes']) . " >>\nstream\n"
                . $img['bytes'] . "\nendstream";
            $nextObj++;
        }
        $xobjectDict = '';
        foreach ($imageObjs as $imgName => $objNum) {
            $xobjectDict .= ' /' . $imgName . ' ' . $objNum . ' 0 R';
        }
        foreach ($pages as $i => $pageContent) {
            $pageObj = $pageObjNums[$i];
            $streamObj = $pageObj + 1;
            $objects[$pageObj] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] '
                . '/Resources << /Font << /F1 3 0 R /F2 4 0 R >>'
                . ($xobjectDict !== '' ? ' /XObject <<' . $xobjectDict . ' >>' : '')
                . ' >> /Contents ' . $streamObj . ' 0 R >>';
            $objects[$streamObj] = '<< /Length ' . strlen($pageContent) . " >>\nstream\n" . $pageContent . 'endstream';
        }
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= $num . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xrefPos = strlen($pdf);
        $maxObj = max(array_keys($objects));
        $pdf .= "xref\n0 " . ($maxObj + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $maxObj; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size " . ($maxObj + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF\n";

        return [
            'filename' => 'Invoice-Order-' . $ordersId . '.pdf',
            'bytes' => $pdf,
            'order' => $o,
            'summary' => $summary,
            'items' => $items,
            'totals' => $totals,
        ];
    }

    /** Stream the invoice PDF as a download (Save As) and stop. */
    public static function streamInvoicePdf($ordersId)
    {
        $invoice = self::buildInvoicePdf($ordersId);
        if ($invoice === null) {
            return false;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $invoice['filename'] . '"');
        header('Content-Length: ' . strlen($invoice['bytes']));
        header('Cache-Control: private, no-store');
        echo $invoice['bytes'];
        exit;
    }

    /**
     * Email the invoice PDF to the customer as an attachment.
     * $toOverride lets staff send to a corrected address.
     */
    public static function sendInvoicePdf($ordersId, $toOverride = '', $idemKey = '')
    {
        $idemKey = self::cut($idemKey, 64);
        $ordersId = (int)$ordersId;
        if ($idemKey !== '' && self::idemSeen($idemKey)) {
            return ['ok' => true, 'message' => 'Invoice PDF already sent (duplicate submit ignored).'];
        }
        $invoice = self::buildInvoicePdf($ordersId);
        if ($invoice === null) {
            return ['ok' => false, 'message' => 'Order not found.'];
        }
        $o = $invoice['order'];
        $to = trim(self::str($toOverride));
        if ($to === '') {
            $to = trim((string)$o['customers_email_address']);
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !function_exists('zen_mail')) {
            return ['ok' => false, 'message' => 'No valid customer email address for this invoice.'];
        }
        $store = defined('STORE_NAME') ? STORE_NAME : 'Store';
        $from = defined('EMAIL_FROM') ? EMAIL_FROM : $to;
        $balance = $invoice['summary']['balance'];
        $balanceLine = $balance <= 0.004
            ? 'This invoice is paid in full.'
            : 'Balance due: ' . self::money($balance) . '.';
        $subject = self::wording('invoice_subject', 'Invoice - Order #{order_id} - {store_name}', ['{order_id}' => $ordersId, '{store_name}' => $store]);
        $addrText = implode(', ', self::brandAddressLines());
        $phone = self::storePhone();
        $text = 'Hello ' . $o['customers_name'] . ",\n\n"
            . 'Attached is your invoice (PDF) for order #' . $ordersId . ' from ' . $store . ".\n"
            . $balanceLine . "\n\n"
            . 'Thank you for your business.' . "\n"
            . $store . ($addrText !== '' ? "\n" . $addrText : '') . ($phone !== '' ? "\n" . $phone : '') . "\n";
        $datePurchased = !empty($o['date_purchased']) ? date('F j, Y', strtotime($o['date_purchased'])) : '';
        $html = self::brandHeaderHtml('Invoice',
                'Order #' . $ordersId . ($datePurchased !== '' ? ' - ' . $datePurchased : ''),
                self::badgeHtml($balance), false)
            . '<p style="margin:0 0 10px">Hello ' . self::e($o['customers_name']) . ',</p>'
            . '<p style="margin:0 0 12px">Attached is your invoice (PDF) for <strong>order #'
            . $ordersId . '</strong> from ' . self::e($store) . '. '
            . '<strong>' . self::e($balanceLine) . '</strong></p>'
            . self::itemsTableHtml($invoice['items'] ?? [])
            . self::totalsTableHtml($invoice['totals'] ?? [], $invoice['summary'])
            . '<p style="margin:0">Thank you for your business.</p>'
            . self::brandFooterHtml('Questions about this invoice?');
        $attachments = [[
            'raw_data' => $invoice['bytes'],
            'name' => $invoice['filename'],
            'mime_type' => 'application/pdf',
        ]];
        try {
            $sent = zen_mail((string)$o['customers_name'], $to, $subject, $text, $store, $from,
                ['RECEIPT_BODY' => $html, 'EMAIL_TO_ADDRESS' => $to], 'sales_receipt', $attachments);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Invoice PDF email could not be sent.'];
        }
        if ($sent === false) {
            return ['ok' => false, 'message' => 'Invoice PDF email could not be sent (email sending may be disabled).'];
        }
        self::audit($ordersId, 'send_invoice_pdf', '', $invoice['summary']['applied'], '',
            $balance, $balance, 'Invoice PDF emailed to ' . $to, $idemKey);
        return ['ok' => true, 'message' => 'Invoice PDF emailed to ' . $to . '.'];
    }

    /**
     * Invoice PDF buttons: Save PDF (download) + Email PDF to customer.
     * Used on the order-edit page and on the printable invoice page.
     */
    public static function invoicePdfButtons($ordersId, $customerEmail = '')
    {
        $ordersId = (int)$ordersId;
        $token = self::e($_SESSION['securityToken'] ?? '');
        $idem = bin2hex(random_bytes(16));
        $btn = 'class="btn btn-default btn-sm" role="button" style="margin:0 6px 6px 0"';
        $confirmEmail = $customerEmail !== '' ? $customerEmail : 'the customer email on this order';
        return '<span class="zenx-invoice-pdf noprint" style="display:inline-block">'
            . '<a ' . $btn . ' href="' . zen_href_link(FILENAME_ORDERS, 'oID=' . $ordersId . '&action=edit&zenx_invoice_pdf=1') . '">Save Invoice PDF</a>'
            . '<form method="post" action="' . zen_href_link(FILENAME_ORDERS, 'oID=' . $ordersId . '&action=edit') . '" '
            . 'style="display:inline" onsubmit="return confirm(\'Email the invoice PDF for order #' . $ordersId
            . ' to ' . self::e(addslashes($confirmEmail)) . '?\')">'
            . '<input type="hidden" name="securityToken" value="' . $token . '">'
            . '<input type="hidden" name="oID" value="' . $ordersId . '">'
            . '<input type="hidden" name="zenx_op_action" value="send_invoice_pdf">'
            . '<input type="hidden" name="zenx_op_idempotency_key" value="' . $idem . '">'
            . '<button type="submit" class="btn btn-primary btn-sm" style="margin:0 6px 6px 0">Email Invoice PDF</button>'
            . '</form></span>';
    }


    private static function sendReceipt(array $order, $amount, $tender, $balanceAfter)
    {
        $note = 'We received your payment of ' . self::money($amount) . ' (' . $tender . ').';
        $result = self::sendSalesReceipt((int)$order['orders_id'], '', $note);
        return !empty($result['ok']);
    }


    /** Store customer-service phone from Zen Cart config ('' when unset). */
    private static function storePhone()
    {
        return defined('STORE_TELEPHONE_CUSTSERVICE') ? trim((string)STORE_TELEPHONE_CUSTSERVICE) : '';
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
        $o = self::q("SELECT customers_id, customers_email_address FROM " . TABLE_ORDERS . " WHERE orders_id = $ordersId LIMIT 1");
        if ($o->EOF) {
            return '';
        }
        $customersId = (int)$o->fields['customers_id'];
        // Preserve the orders-list filters that rode in on the edit URL.
        $keep = [];
        foreach (['statusFilterSelect', 'search', 'search_orders_products', 'cID', 'page'] as $k) {
            if (isset($_GET[$k]) && is_scalar($_GET[$k]) && $_GET[$k] !== '') {
                $keep[$k] = (string)$_GET[$k];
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
        $h .= self::invoicePdfButtons($ordersId, (string)($o->fields['customers_email_address'] ?? ''));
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
            . '<h3 style="margin:0 0 8px">Order Payments <small style="font-weight:normal;color:#555">(record money already received; gateway refund buttons below match how this order was paid)</small></h3>'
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

        if ($canRestricted) {
            $h .= self::gatewayForms($ordersId, $token, $s);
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
            . '<input type="hidden" name="zenx_op_action" value="delete_' . $kind . '">'
            . '<input type="hidden" name="zenx_op_row_id" value="' . $rowId . '">'
            . '<input type="hidden" name="zenx_op_idempotency_key" value="' . $idem . '">'
            . '<button type="submit" class="btn btn-default btn-xs">Delete</button></form>';
    }


    /** Sales receipt email: preview + send to the customer (or a corrected address). */
    private static function salesReceiptForm($ordersId, $token, array $s)
    {
        $idem = bin2hex(random_bytes(16));
        $email = self::e($s['order']['customers_email_address'] ?? '');
        $receipt = self::buildSalesReceipt($ordersId);
        $last = self::q("SELECT detail, created_at FROM " . self::pfx() . "zenx_order_payments_audit"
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
            // The receipt fragment carries its own branded header
            // (store name/address/phone + logo), so the preview shows
            // it as-is in a light holder.
            $preview = '<details style="margin-top:8px"><summary class="btn btn-default btn-sm" style="cursor:pointer;font-weight:600;display:inline-block;padding:6px 16px;border:1px solid #8aa5bd;border-radius:999px;background:#e8eff6;color:#173a56;list-style:none">Preview sales receipt email</summary>'
                . '<div style="background:#fff;color:#172b3a;border:1px solid #c9d4e0;border-radius:6px;padding:14px 18px;margin-top:8px;max-width:680px;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.45">'
                . $receipt['html'] . '</div></details>';
        }
        return '<form method="post" action="' . zen_href_link(FILENAME_ORDERS, 'oID=' . $ordersId . '&action=edit') . '" '
            . 'style="border-top:1px solid #dde6ef;padding-top:10px;margin-top:10px" '
            . 'onsubmit="return confirm(\'Email the sales receipt for order #' . (int)$ordersId . ' to the address shown?\')">'
            . '<input type="hidden" name="securityToken" value="' . $token . '">'
            . '<input type="hidden" name="oID" value="' . (int)$ordersId . '">'
            . '<input type="hidden" name="zenx_op_action" value="send_sales_receipt">'
            . '<input type="hidden" name="zenx_op_idempotency_key" value="' . $idem . '">'
            . '<strong>Sales Receipt Email</strong> '
            . '<label>Send to <input type="text" name="zenx_op_receipt_email" size="34" maxlength="96" value="' . $email . '"></label> '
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
            . '<input type="hidden" name="zenx_op_action" value="record_' . $kind . '">'
            . '<input type="hidden" name="zenx_op_idempotency_key" value="' . $idem . '">'
            . '<strong>' . ($isRefund ? 'Record Refund' : 'Record Payment') . '</strong> '
            . '<label>Amount $ <input type="text" name="zenx_op_amount" size="9" value="'
            . ($defaultAmount > 0 ? number_format($defaultAmount, 2, '.', '') : '') . '" required></label> '
            . '<label>Type <select name="zenx_op_tender" required><option value="">-- Select --</option>';
        foreach (self::tenders() as $tender => $restricted) {
            if ($restricted && !$canRestricted) {
                continue;
            }
            $label = $tender . (in_array($tender, ['Credit Card', 'PayPal'], true) ? ' (record only)' : '');
            $h .= '<option value="' . self::e($tender) . '">' . self::e($label) . '</option>';
        }
        $h .= '</select></label> '
            . '<label>Reference <input type="text" name="zenx_op_reference" size="14" maxlength="32" placeholder="check # / Zelle / terminal ref"></label> '
            . '<label>Card brand <input type="text" name="zenx_op_card_brand" size="9" maxlength="20" placeholder="Visa"></label> '
            . '<label>Last 4 <input type="text" name="zenx_op_card_last4" size="5" maxlength="4" inputmode="numeric"></label> '
            . '<label>Name <input type="text" name="zenx_op_name" size="14" maxlength="40" value="' . self::e($s['order']['customers_name']) . '"></label><br>'
            . '<label style="font-weight:normal"><input type="checkbox" name="zenx_op_confirm_overpay" value="1"> Confirm overpayment (amount more than balance due)</label> ';
        if (!$isRefund) {
            $h .= '<label style="font-weight:normal">Status after: <select name="zenx_op_status_choice">'
                . '<option value="none">Leave status unchanged</option>'
                . '<option value="processing">Processing (balance remains)</option>'
                . '<option value="completed">Completed (only if balance reaches $0)</option>'
                . '</select></label> '
                . '<label style="font-weight:normal"><input type="checkbox" name="zenx_op_send_receipt" value="1"'
                . ($receiptDefault ? ' checked' : '') . '> Email sales receipt to customer</label> ';
        }
        $h .= '<button type="submit" class="btn btn-primary btn-sm">' . ($isRefund ? 'Record Refund' : 'Record Payment') . '</button>'
            . '<div style="color:#555;font-size:12px;margin-top:4px">Record only — no card is charged. Never enter a full card number, expiry or CVV; brand + last 4 only.</div>'
            . '</form>';
        return $h;
    }


    // -----------------------------------------------------------------
    // Authorize.Net gateway refund / void
    // -----------------------------------------------------------------

    /** Gateway settings from the Accept.js module config (never printed). */
    private static function gatewayConfig()
    {
        $keys = [
            'login' => 'MODULE_PAYMENT_AUTHORIZENET_ACCEPT_LOGIN',
            'txnkey' => 'MODULE_PAYMENT_AUTHORIZENET_ACCEPT_TXNKEY',
            'mode' => 'MODULE_PAYMENT_AUTHORIZENET_ACCEPT_TESTMODE',
            'status' => 'MODULE_PAYMENT_AUTHORIZENET_ACCEPT_STATUS',
        ];
        $out = [];
        foreach ($keys as $name => $key) {
            if (defined($key)) {
                $out[$name] = trim((string)constant($key));
            } else {
                $r = self::q("SELECT configuration_value FROM " . TABLE_CONFIGURATION
                    . " WHERE configuration_key = " . self::sqlStr($key) . " LIMIT 1");
                $out[$name] = $r->EOF ? '' : trim((string)$r->fields['configuration_value']);
            }
        }
        if ($out['mode'] === '') {
            $out['mode'] = 'Production';
        }
        return $out;
    }

    /**
     * The order's Authorize.Net charge, if any.
     * Primary source: the Accept.js plugin's transaction table.
     * Fallback (older AIM orders): TransID in status history + card last4.
     * Returns ['trans_id','last4','amount','refunded','voided','held','source'] or null.
     */
    public static function gatewayCharge($ordersId, array $summary = null)
    {
        self::ensureSchema();
        $ordersId = (int)$ordersId;
        $p = self::pfx();
        $table = $p . 'authorizenet_accept';
        $exists = !self::q("SHOW TABLES LIKE '" . str_replace('_', '\\_', $table) . "'")->EOF;
        if ($exists) {
            $capture = null;
            $captureHeld = null;
            $authOnly = null;
            $authHeld = null;
            $txns = [];
            $r = self::q("SELECT * FROM {$table} WHERE orders_id = $ordersId ORDER BY id");
            while (!$r->EOF) {
                $txns[] = $r->fields;
                $r->MoveNext();
            }
            foreach ($txns as $t) {
                $code = (int)$t['response_code'];
                if ($code !== 1 && $code !== 4) {
                    continue;
                }
                if ($t['transaction_type'] === 'authCaptureTransaction') {
                    if ($code === 1) { $capture = $t; } else { $captureHeld = $t; }
                } elseif ($t['transaction_type'] === 'authOnlyTransaction') {
                    if ($code === 1) { $authOnly = $t; } else { $authHeld = $t; }
                }
            }
            // A capture is the money that moved; an auth-only row beside
            // it must not become the refund target or reset the refunded
            // total. Auth-only is used only when there is no capture
            // (the void case).
            $charge = $capture !== null ? $capture : ($captureHeld !== null ? $captureHeld : ($authOnly !== null ? $authOnly : $authHeld));
            $refunded = 0.0;
            $voided = false;
            if ($charge !== null) {
                foreach ($txns as $t) {
                    if ((int)$t['response_code'] === 1
                        && (string)$t['ref_trans_id'] === (string)$charge['trans_id']) {
                        if ($t['transaction_type'] === 'refundTransaction') {
                            $refunded += (float)$t['amount'];
                        } elseif ($t['transaction_type'] === 'voidTransaction') {
                            $voided = true;
                        }
                    }
                }
            }
            if ($charge !== null) {
                return [
                    'trans_id' => (string)$charge['trans_id'],
                    'last4' => substr(preg_replace('/\D/', '', (string)$charge['account_number']), -4),
                    'amount' => round((float)$charge['amount'], 2),
                    'refunded' => round($refunded, 2),
                    'voided' => $voided,
                    'held' => ((int)$charge['response_code'] === 4),
                    'source' => 'accept',
                ];
            }
        }
        // Fallback: payment module is Authorize.Net and history carries a TransID.
        $o = self::q("SELECT order_total, payment_module_code, cc_number FROM " . TABLE_ORDERS . " WHERE orders_id = $ordersId LIMIT 1");
        if ($o->EOF || stripos((string)$o->fields['payment_module_code'], 'authorizenet') === false) {
            return null;
        }
        $h = self::q("SELECT comments FROM " . TABLE_ORDERS_STATUS_HISTORY
            . " WHERE orders_id = $ordersId AND comments LIKE '%TransID:%' ORDER BY orders_status_history_id DESC LIMIT 1");
        if ($h->EOF || !preg_match('/TransID:\s*([0-9]{6,})/', (string)$h->fields['comments'], $m)) {
            return null;
        }
        $ledgerRefunded = $summary !== null ? (float)$summary['refunded'] : 0.0;
        return [
            'trans_id' => $m[1],
            'last4' => substr(preg_replace('/\D/', '', (string)$o->fields['cc_number']), -4),
            'amount' => round((float)$o->fields['order_total'], 2),
            'refunded' => round($ledgerRefunded, 2),
            'voided' => false,
            'held' => false,
            'source' => 'history',
        ];
    }

    /** One createTransactionRequest call. Returns parsed result array. */
    private static function gatewayCall(array $transactionRequest, $ordersId, $kind)
    {
        $cfg = self::gatewayConfig();
        if ($cfg['login'] === '' || $cfg['txnkey'] === '') {
            return ['ok' => false, 'message' => 'Authorize.Net credentials are not configured (Modules > Payment > Authorize.Net Accept.js). Nothing was sent.'];
        }
        if ($cfg['mode'] === 'Test') {
            $transactionRequest['transactionSettings'] = ['setting' => [
                ['settingName' => 'testRequest', 'settingValue' => 'true'],
            ]];
        }
        $payload = ['createTransactionRequest' => [
            'merchantAuthentication' => ['name' => $cfg['login'], 'transactionKey' => $cfg['txnkey']],
            'refId' => substr('o' . (int)$ordersId . '-' . substr($kind, 0, 6), 0, 20),
            'transactionRequest' => $transactionRequest,
        ]];
        $url = ($cfg['mode'] === 'Sandbox')
            ? 'https://apitest.authorize.net/xml/v1/request.api'
            : 'https://api.authorize.net/xml/v1/request.api';
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $raw = '';
        $commError = '';
        if (self::$gatewayTransport !== null) {
            $raw = (string)call_user_func(self::$gatewayTransport, $url, $json);
        } else {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
            ]);
            $raw = curl_exec($ch);
            if ($raw === false) {
                $commError = curl_error($ch);
                $raw = '';
            }
            curl_close($ch);
        }
        if ($raw === '') {
            return ['ok' => false, 'message' => 'Could not reach Authorize.Net' . ($commError !== '' ? ' (' . $commError . ')' : '')
                . '. Nothing was recorded — check the Merchant Interface before retrying, in case the request went through.'];
        }
        $data = json_decode(ltrim($raw, "\xEF\xBB\xBF"), true);
        if (!is_array($data)) {
            return ['ok' => false, 'message' => 'Authorize.Net returned an unreadable response. Nothing was recorded — check the Merchant Interface before retrying.'];
        }
        $txn = $data['transactionResponse'] ?? [];
        $responseCode = (int)($txn['responseCode'] ?? 0);
        $errors = $txn['errors'][0] ?? null;
        $messages = $data['messages']['message'][0] ?? null;
        $reason = (string)($errors['errorText'] ?? ($txn['messages'][0]['description'] ?? ($messages['text'] ?? '')));
        $reasonCode = (string)($errors['errorCode'] ?? ($messages['code'] ?? ''));
        return [
            'ok' => ($responseCode === 1),
            'response_code' => $responseCode,
            'trans_id' => (string)($txn['transId'] ?? ''),
            'auth_code' => (string)($txn['authCode'] ?? ''),
            'account_number' => (string)($txn['accountNumber'] ?? ''),
            'account_type' => (string)($txn['accountType'] ?? ''),
            'message' => $reason !== '' ? $reason . ($reasonCode !== '' ? ' (' . $reasonCode . ')' : '') : 'Gateway response code ' . $responseCode,
            'mode' => $cfg['mode'],
        ];
    }


    /**
     * Customer refund/void notice email. Sent only after gateway approval
     * (when the notify checkbox is on). Returns [sent bool, note string].
     * $method e.g. 'your card XXXX3007 via Authorize.Net' / 'PayPal'.
     * $partial adds the restocking/shipping note.
     */
    public static function sendRefundNotice($ordersId, $amount, $method, $isVoid = false, $partial = false, $toOverride = '', $noteOverride = '', $fromOverride = '')
    {
        $ordersId = (int)$ordersId;
        $o = self::q("SELECT customers_name, customers_email_address FROM " . TABLE_ORDERS
            . " WHERE orders_id = $ordersId LIMIT 1");
        if ($o->EOF) {
            return [false, ' Customer email not sent (order not found).'];
        }
        $to = trim(self::str($toOverride)) !== '' ? trim(self::str($toOverride))
            : trim((string)$o->fields['customers_email_address']);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !function_exists('zen_mail')) {
            return [false, ' Customer email not sent (no valid email on file).'];
        }
        $store = defined('STORE_NAME') ? STORE_NAME : 'Store';
        $phone = self::storePhone();
        $from = trim(self::str($fromOverride)) !== '' ? trim(self::str($fromOverride)) : (defined('EMAIL_FROM') ? EMAIL_FROM : $to);
        $amt = self::money($amount);
        $title = $isVoid ? 'Payment Voided' : 'Refund Issued';
        $partialNote = '';
        if ($noteOverride !== '') {
            $partialNote = $noteOverride;
        } elseif ($partial && !$isVoid) {
            $partialNote = self::wording('refund_partial_note', 'This is a partial refund. Any restocking fee and the original shipping charges are not included in the refund amount.');
        }
        $timing = $isVoid
            ? self::wording('void_timing_note', 'The charge was cancelled before settlement, so you will not be charged. If you see a pending hold from us, your bank should release it within 3-5 business days.')
            : self::wording('refund_timing_note', 'Please allow 3-5 business days for the refund to appear, depending on your bank or PayPal.');
        $html = self::brandHeaderHtml($title, 'Order #' . $ordersId,
                '<span style="display:inline-block;background:#173f63;color:#ffffff;font-weight:bold;padding:5px 14px;border-radius:999px;font-size:13px">'
                . self::e($amt) . '</span>', false)
            . '<p style="margin:0 0 12px">Hello ' . self::e($o->fields['customers_name']) . ',</p>'
            . '<div style="background:#eaf1f8;border-left:4px solid #173f63;border-radius:0 6px 6px 0;padding:12px 14px;margin:0 0 12px">'
            . 'We have ' . ($isVoid ? 'voided' : 'refunded') . ' <strong style="color:#173f63;font-size:16px">' . $amt
            . '</strong> for order #' . $ordersId . ' to ' . self::e($method) . '.</div>'
            . ($partialNote !== '' ? '<p style="margin:0 0 12px">' . self::e($partialNote) . '</p>' : '')
            . '<p style="margin:0 0 4px">' . self::e($timing) . '</p>'
            . self::brandFooterHtml('Questions?');
        $addrText = implode(', ', self::brandAddressLines());
        $text = strtoupper($title) . "\n" . $store
            . ($addrText !== '' ? "\n" . $addrText : '')
            . ($phone !== '' ? "\n" . $phone : '') . "\n\n"
            . 'Hello ' . $o->fields['customers_name'] . ",\n\n"
            . 'We have ' . ($isVoid ? 'voided' : 'refunded') . ' ' . $amt . ' for order #' . $ordersId
            . ' to ' . $method . ".\n\n"
            . ($partialNote !== '' ? $partialNote . "\n\n" : '')
            . $timing . "\n\n"
            . "Questions?" . ($phone !== '' ? " Call us at $phone or reply" : " Reply") . " to this email.\n"
            . $store . "\n";
        $subject = self::wording($isVoid ? 'void_subject' : 'refund_subject', ($isVoid ? 'Void' : 'Refund') . ' - Order #{order_id} - {store_name}', ['{order_id}' => $ordersId, '{store_name}' => $store]);
        try {
            $sent = zen_mail((string)$o->fields['customers_name'], $to, $subject, $text, $store, $from,
                ['RECEIPT_BODY' => $html, 'EMAIL_TO_ADDRESS' => $to], 'sales_receipt');
        } catch (Throwable $e) {
            return [false, ' Customer email could not be sent.'];
        }
        if ($sent === false) {
            return [false, ' Customer email could not be sent (email sending may be disabled).'];
        }
        return [true, ' Customer emailed at ' . $to . '.'];
    }

    /** Notify-customer checkbox shared by the gateway forms (default on). */
    private static function notifyCheckbox()
    {
        return '<label style="font-weight:normal"><input type="checkbox" name="zenx_op_notify_customer" value="1" checked> Email customer</label> ';
    }

    /** Zen Books register entry for a gateway refund (skipped if Books absent). */
    private static function booksRefundEntry($ordersId, $customerName, $amount, $newTransId, $origTransId, $gateway = 'Authorize.Net')
    {
        $p = self::pfx();
        $table = $p . 'zenx_checks_register_entries';
        if (self::q("SHOW TABLES LIKE '" . str_replace('_', '\\_', $table) . "'")->EOF
            || self::q("SHOW TABLES LIKE '" . str_replace('_', '\\_', $p . 'zenx_checks_bank_accounts') . "'")->EOF) {
            return ' Zen Books not installed, no books entry.';
        }
        $sourceRef = ($gateway === 'PayPal' ? 'paypal-refund-' : 'authnet-refund-') . $newTransId;
        $dup = self::q("SELECT entry_id FROM {$table} WHERE source_ref = " . self::sqlStr($sourceRef) . " LIMIT 1");
        if (!$dup->EOF) {
            return ' Zen Books entry already exists.';
        }
        $acct = self::q("SELECT account_id FROM " . $p . "zenx_checks_bank_accounts WHERE name = " . self::sqlStr(trim(self::setting('books_bank_account_name', 'Operating')) !== '' ? trim(self::setting('books_bank_account_name', 'Operating')) : 'Operating') . " AND active = 1 LIMIT 1");
        if ($acct->EOF) {
            $acct = self::q("SELECT account_id FROM " . $p . "zenx_checks_bank_accounts WHERE account_type = 'bank' AND active = 1 ORDER BY sort_order, account_id LIMIT 1");
        }
        if ($acct->EOF) {
            return ' No Zen Books bank account found — enter the refund in Zen Books manually.';
        }
        $memo = $gateway . ' refund order #' . (int)$ordersId . ' trans ' . $newTransId . ' (orig ' . $origTransId . ')';
        self::q("INSERT INTO {$table} (account_id, entry_date, type, payee_or_source, memo, amount_cents, source_ref, status, created_by_admin_id, date_added)
                 VALUES (" . (int)$acct->fields['account_id'] . ", CURDATE(), 'withdrawal', "
                 . self::sqlStr(self::cut($customerName, 200)) . ", " . self::sqlStr(self::cut($memo, 255)) . ", "
                 . (-(int)round($amount * 100)) . ", " . self::sqlStr($sourceRef) . ", 'uncleared', "
                 . (int)($_SESSION['admin_id'] ?? 0) . ", NOW())");
        return ' Zen Books withdrawal entered (' . (trim(self::setting('books_bank_account_name', 'Operating')) ?: 'Operating') . ', uncleared).';
    }

    /**
     * Gateway refund (full/partial) or void of the order's Authorize.Net
     * charge. Ledger + books + audit are written ONLY on gateway approval.
     * $kind = 'refund'|'void'.
     */
    public static function gatewayRefundVoid($kind, $ordersId, $amount, $idem, $notifyCustomer = true)
    {
        $idem = self::cut($idem, 64);
        self::ensureSchema();
        $ordersId = (int)$ordersId;
        $isVoid = ($kind === 'void');
        if (!self::canRestricted()) {
            return ['ok' => false, 'message' => 'Gateway refunds/voids need a restricted-permission admin profile.', 'balance' => null];
        }
        if (self::idemSeen($idem)) {
            $s = self::summary($ordersId);
            return ['ok' => true, 'message' => 'Already done (double-submit ignored).', 'balance' => $s ? $s['balance'] : null];
        }
        $before = self::summary($ordersId);
        if ($before === null) {
            return ['ok' => false, 'message' => 'Order not found.', 'balance' => null];
        }
        $charge = self::gatewayCharge($ordersId, $before);
        if ($charge === null || $charge['trans_id'] === '') {
            return ['ok' => false, 'message' => 'No Authorize.Net transaction found for this order. Use Record Refund after refunding in the Merchant Interface.', 'balance' => $before['balance']];
        }
        if ($charge['voided']) {
            return ['ok' => false, 'message' => 'This transaction was already voided.', 'balance' => $before['balance']];
        }
        $remaining = round($charge['amount'] - $charge['refunded'], 2);
        if ($isVoid) {
            $amount = $remaining;
            if ($amount <= 0) {
                return ['ok' => false, 'message' => 'Nothing left to void (already fully refunded).', 'balance' => $before['balance']];
            }
        } else {
            [$amountOk, $amount, $amountMsg] = self::parseAmount($amount, 'Refund amount');
            if (!$amountOk) {
                return ['ok' => false, 'message' => $amountMsg, 'balance' => $before['balance']];
            }
            if ($amount > $remaining + 0.004) {
                return ['ok' => false, 'message' => 'Refund amount is more than the refundable amount ($' . number_format($remaining, 2)
                    . ' of $' . number_format($charge['amount'], 2) . ' charged).', 'balance' => $before['balance']];
            }
            if (strlen($charge['last4']) !== 4) {
                return ['ok' => false, 'message' => 'Card last-4 not on file for this transaction — refund in the Merchant Interface, then Record Refund here.', 'balance' => $before['balance']];
            }
        }

        // transactionRequest keys in Authorize.Net schema order.
        if ($isVoid) {
            $request = ['transactionType' => 'voidTransaction', 'refTransId' => $charge['trans_id']];
        } else {
            $request = [
                'transactionType' => 'refundTransaction',
                'amount' => number_format($amount, 2, '.', ''),
                'payment' => ['creditCard' => ['cardNumber' => $charge['last4'], 'expirationDate' => 'XXXX']],
                'refTransId' => $charge['trans_id'],
            ];
        }
        $result = self::gatewayCall($request, $ordersId, $kind);
        if (empty($result['ok'])) {
            self::audit($ordersId, 'gateway_' . $kind . '_failed', 'Credit Card', $amount, $charge['trans_id'],
                $before['balance'], $before['balance'],
                'Authorize.Net ' . $kind . ' NOT approved: ' . $result['message'], '');
            $hint = '';
            if (!$isVoid && stripos($result['message'], 'settled') !== false) {
                $hint = ' The charge has not settled yet — use Void instead, or refund after settlement.';
            }
            if ($isVoid && stripos($result['message'], 'settled') !== false) {
                $hint = ' The charge already settled — use Refund instead.';
            }
            return ['ok' => false, 'message' => 'Authorize.Net did not approve the ' . $kind . ': ' . $result['message'] . $hint
                . ' Nothing was recorded.', 'balance' => $before['balance']];
        }

        $newTransId = $result['trans_id'] !== '' ? $result['trans_id'] : $charge['trans_id'];
        $p = self::pfx();
        $ledgerNumber = self::cut('AuthNet ' . $newTransId, 32);
        self::q("INSERT INTO {$p}zenx_order_refunds (payment_id, orders_id, refund_number, refund_name, refund_amount, refund_type, date_posted, last_modified)
                 VALUES (0, $ordersId, " . self::sqlStr($ledgerNumber) . ", "
                 . self::sqlStr(self::cut($before['order']['customers_name'], 40)) . ", "
                 . number_format($amount, 2, '.', '') . ", 'Credit Card', NOW(), NOW())");
        $balanceAfter = self::recalculate($ordersId);

        // Mirror into the Accept.js transaction table so its history stays true.
        $anaTable = $p . 'authorizenet_accept';
        if (!self::q("SHOW TABLES LIKE '" . str_replace('_', '\\_', $anaTable) . "'")->EOF) {
            $cols = [];
            $cr = self::q("SHOW COLUMNS FROM {$anaTable}");
            while (!$cr->EOF) {
                $cols[] = $cr->fields['Field'];
                $cr->MoveNext();
            }
            $values = [
                'orders_id' => $ordersId,
                'session_id' => '',
                'transaction_type' => $isVoid ? 'voidTransaction' : 'refundTransaction',
                'trans_id' => $newTransId,
                'ref_trans_id' => $charge['trans_id'],
                'response_code' => 1,
                'response_text' => $result['message'],
                'auth_code' => $result['auth_code'],
                'account_type' => $result['account_type'],
                'account_number' => $result['account_number'] !== '' ? $result['account_number'] : 'XXXX' . $charge['last4'],
                'amount' => number_format($amount, 2, '.', ''),
                'currency' => 'USD',
                'payment_source' => 'admin',
                'date_added' => date('Y-m-d H:i:s'),
            ];
            $use = array_intersect_key($values, array_flip($cols));
            $names = implode(', ', array_keys($use));
            $vals = implode(', ', array_map(static function ($v) {
                return is_numeric($v) ? $v : self::sqlStr($v);
            }, $use));
            self::q("INSERT INTO {$anaTable} ({$names}) VALUES ({$vals})");
        }

        $emailNote = ' Customer email not sent (notify unchecked).';
        $notified = 0;
        if ($notifyCustomer) {
            [$sent, $emailNote] = self::sendRefundNotice($ordersId, $amount,
                'your card XXXX' . $charge['last4'] . ' via Authorize.Net', $isVoid,
                !$isVoid && $amount < $charge['amount'] - 0.004);
            $notified = $sent ? 1 : 0;
        }
        $comment = ($isVoid ? 'VOIDED' : 'REFUND INITIATED') . ' via Authorize.Net (Order Payments panel). Trans ID: ' . $newTransId
            . ' Amount: $' . number_format($amount, 2) . ' (orig trans ' . $charge['trans_id'] . ').' . $emailNote;
        self::q("INSERT INTO " . TABLE_ORDERS_STATUS_HISTORY . " (orders_id, orders_status_id, date_added, customer_notified, comments)
                 VALUES ($ordersId, " . (int)$before['order']['orders_status'] . ", NOW(), $notified, " . self::sqlStr($comment) . ")");

        // A void cancels an unsettled charge: no money settles, so no books
        // withdrawal (the EPX deposit will simply never include it).
        $booksNote = $isVoid
            ? ' No Zen Books entry (unsettled void — no money moved).'
            : self::booksRefundEntry($ordersId, $before['order']['customers_name'], $amount, $newTransId, $charge['trans_id']);

        self::audit($ordersId, 'gateway_' . $kind, 'Credit Card', $amount, $ledgerNumber,
            $before['balance'], $balanceAfter,
            'Authorize.Net ' . $kind . ' approved, trans ' . $newTransId . ' orig ' . $charge['trans_id']
            . ' mode ' . $result['mode'] . '.' . $booksNote . $emailNote, $idem);

        return ['ok' => true,
            'message' => 'Authorize.Net ' . $kind . ' approved: $' . number_format($amount, 2)
                . ' to card XXXX' . $charge['last4'] . ' (trans ' . $newTransId . ').'
                . ' Recorded in Order Payments.' . $booksNote . $emailNote
                . ' Balance due now $' . number_format($balanceAfter, 2) . '.',
            'balance' => $balanceAfter];
    }

    /** Visible Authorize.Net refund/void forms in the panel. */
    private static function gatewayForm($ordersId, $token, array $s)
    {
        $charge = self::gatewayCharge($ordersId, $s);
        if ($charge === null) {
            return '';
        }
        $cfg = self::gatewayConfig();
        $remaining = round($charge['amount'] - $charge['refunded'], 2);
        $h = '<div style="border-top:1px solid #dde6ef;padding-top:10px;margin-top:10px">'
            . '<strong>Authorize.Net Refund / Void</strong> '
            . '<span style="color:#43586b;font-size:12px">This one moves money at the gateway — no need to log in to Authorize.Net. '
            . 'Charged ' . self::money($charge['amount']) . ' to card XXXX' . self::e($charge['last4'])
            . ' (trans ' . self::e($charge['trans_id']) . ')'
            . ($charge['refunded'] > 0 ? ', already refunded ' . self::money($charge['refunded']) : '')
            . ($charge['held'] ? ', held for review at the gateway' : '')
            . ($cfg['mode'] !== 'Production' ? ' — gateway mode: ' . self::e($cfg['mode']) : '')
            . '.</span>';
        if ($charge['voided']) {
            return $h . '<div style="color:#43586b;font-size:12px;margin-top:4px">This transaction was voided.</div></div>';
        }
        if ($remaining <= 0) {
            return $h . '<div style="color:#43586b;font-size:12px;margin-top:4px">Fully refunded — nothing left to refund.</div></div>';
        }
        if ($cfg['login'] === '' || $cfg['txnkey'] === '') {
            return $h . '<div style="color:#b00020;font-size:12px;margin-top:4px">Authorize.Net credentials are not configured, so the buttons are unavailable.</div></div>';
        }
        $action = zen_href_link(FILENAME_ORDERS, 'oID=' . $ordersId . '&action=edit');
        $refundIdem = bin2hex(random_bytes(16));
        $h .= '<form method="post" action="' . $action . '" style="margin-top:8px" '
            . 'onsubmit="var a=this.querySelector(\'[name=zenx_op_amount]\').value;'
            . 'if(!confirm(\'Refund $\'+a+\' to the customer card for order #' . (int)$ordersId . '? This sends real money back through Authorize.Net.\'))return false;'
            . 'this.querySelector(\'button\').disabled=true;return true;">'
            . '<input type="hidden" name="securityToken" value="' . $token . '">'
            . '<input type="hidden" name="oID" value="' . (int)$ordersId . '">'
            . '<input type="hidden" name="zenx_op_action" value="gateway_refund">'
            . '<input type="hidden" name="zenx_op_idempotency_key" value="' . $refundIdem . '">'
            . '<label>Refund amount $ <input type="text" name="zenx_op_amount" size="9" value="'
            . number_format($remaining, 2, '.', '') . '" required></label> '
            . self::notifyCheckbox()
            . '<button type="submit" class="btn btn-danger btn-sm">Refund via Authorize.Net</button>'
            . '<div style="color:#555;font-size:12px;margin-top:4px;flex:0 0 100%">Full or partial. Works after the charge settles (usually next day); '
            . 'before settlement use Void. On approval the refund is recorded here and in Zen Books automatically.</div>'
            . '</form>';
        $voidIdem = bin2hex(random_bytes(16));
        $h .= '<form method="post" action="' . $action . '" style="margin-top:8px" '
            . 'onsubmit="if(!confirm(\'Void the $' . number_format($remaining, 2, '.', '') . ' Authorize.Net charge for order #' . (int)$ordersId
            . '? Only works before settlement; the customer is never charged.\'))return false;'
            . 'this.querySelector(\'button\').disabled=true;return true;">'
            . '<input type="hidden" name="securityToken" value="' . $token . '">'
            . '<input type="hidden" name="oID" value="' . (int)$ordersId . '">'
            . '<input type="hidden" name="zenx_op_action" value="gateway_void">'
            . '<input type="hidden" name="zenx_op_idempotency_key" value="' . $voidIdem . '">'
            . self::notifyCheckbox()
            . '<button type="submit" class="btn btn-default btn-sm">Void via Authorize.Net (unsettled only)</button>'
            . '</form></div>';
        return $h;
    }

    // -----------------------------------------------------------------
    // PayPal gateway refund (payment-type aware)
    // -----------------------------------------------------------------

    /** PayPal Restful settings (never printed). */
    private static function paypalConfig()
    {
        $get = static function ($key) {
            if (defined($key)) {
                return trim((string)constant($key));
            }
            $r = self::q("SELECT configuration_value FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_key = " . self::sqlStr($key) . " LIMIT 1");
            return $r->EOF ? '' : trim((string)$r->fields['configuration_value']);
        };
        $server = strtolower($get('MODULE_PAYMENT_PAYPALR_SERVER'));
        $sandbox = ($server === 'sandbox');
        return [
            'sandbox' => $sandbox,
            'client_id' => $get($sandbox ? 'MODULE_PAYMENT_PAYPALR_CLIENTID_S' : 'MODULE_PAYMENT_PAYPALR_CLIENTID_L'),
            'secret' => $get($sandbox ? 'MODULE_PAYMENT_PAYPALR_SECRET_S' : 'MODULE_PAYMENT_PAYPALR_SECRET_L'),
            'status' => $get('MODULE_PAYMENT_PAYPALR_STATUS'),
        ];
    }

    /**
     * The order's PayPal capture, if any. Sources: the paypal table
     * (Restful writes txn_id=capture id; older WPP/EC IPN rows too),
     * else a "Transaction ID:" history comment on a PayPal-module order.
     * Returns ['capture_id','amount','refunded','source'] or null.
     * 'paid_via_paypal' is true when the module/ledger says PayPal even
     * if no capture id is on file (manual PayPal payment).
     */
    public static function paypalCapture($ordersId, array $summary = null)
    {
        self::ensureSchema();
        $ordersId = (int)$ordersId;
        $p = self::pfx();
        $o = self::q("SELECT order_total, payment_module_code, payment_method FROM " . TABLE_ORDERS . " WHERE orders_id = $ordersId LIMIT 1");
        if ($o->EOF) {
            return null;
        }
        $modulePaypal = stripos((string)$o->fields['payment_module_code'], 'paypal') !== false;
        $ledgerPaypal = 0.0;
        if ($summary !== null) {
            foreach ($summary['payments'] as $pay) {
                if (stripos((string)$pay['payment_type'], 'paypal') !== false) {
                    $ledgerPaypal += (float)$pay['payment_amount'];
                }
            }
        }
        $capture = null;
        $table = $p . 'paypal';
        if (!self::q("SHOW TABLES LIKE '" . str_replace('_', '\\_', $table) . "'")->EOF) {
            $r = self::q("SELECT txn_id, mc_gross, payment_status FROM {$table}"
                . " WHERE order_id = $ordersId AND txn_id <> '' AND mc_gross > 0"
                . " AND payment_status IN ('Completed','Captured','Processed')"
                . " ORDER BY paypal_ipn_id DESC LIMIT 1");
            if (!$r->EOF) {
                $capture = [
                    'capture_id' => (string)$r->fields['txn_id'],
                    'amount' => round((float)$r->fields['mc_gross'], 2),
                    'source' => 'paypal_table',
                ];
            }
        }
        if ($capture === null && $modulePaypal) {
            $h = self::q("SELECT comments FROM " . TABLE_ORDERS_STATUS_HISTORY
                . " WHERE orders_id = $ordersId AND comments LIKE '%Transaction ID:%'"
                . " ORDER BY orders_status_history_id ASC");
            while (!$h->EOF) {
                if (preg_match('/Transaction ID:\s*([A-Za-z0-9]{8,})/', (string)$h->fields['comments'], $m)) {
                    $capture = [
                        'capture_id' => $m[1],
                        'amount' => round((float)$o->fields['order_total'], 2),
                        'source' => 'history',
                    ];
                    break;
                }
                $h->MoveNext();
            }
        }
        if ($capture === null) {
            if (!$modulePaypal && $ledgerPaypal <= 0) {
                return null;
            }
            return [
                'capture_id' => '',
                'amount' => round($ledgerPaypal > 0 ? $ledgerPaypal : (float)$o->fields['order_total'], 2),
                'refunded' => 0.0,
                'source' => 'manual',
                'paid_via_paypal' => true,
            ];
        }
        // Already-refunded: ledger PayPal refunds (this panel / Record
        // Refund) plus old-style "REFUND INITIATED ... Gross Refund Amt"
        // history from the retired WPP/EC admin refund.
        $refunded = 0.0;
        if ($summary !== null) {
            foreach ($summary['refunds'] as $ref) {
                if (stripos((string)$ref['refund_type'], 'paypal') !== false) {
                    $refunded += (float)$ref['refund_amount'];
                }
            }
        }
        $h = self::q("SELECT comments FROM " . TABLE_ORDERS_STATUS_HISTORY
            . " WHERE orders_id = $ordersId AND comments LIKE '%REFUND INITIATED%'");
        while (!$h->EOF) {
            if (preg_match('/Gross Refund Amt:\s*([0-9]+(?:\.[0-9]+)?)/', (string)$h->fields['comments'], $m)) {
                $refunded += (float)$m[1];
            }
            $h->MoveNext();
        }
        $capture['refunded'] = round($refunded, 2);
        $capture['paid_via_paypal'] = true;
        return $capture;
    }

    /** One PayPal HTTP call. Returns [status, decoded array|null, raw]. */
    private static function paypalHttp($url, array $headers, $body)
    {
        if (self::$paypalTransport !== null) {
            $res = call_user_func(self::$paypalTransport, $url, $headers, $body);
            $status = (int)($res[0] ?? 0);
            $raw = (string)($res[1] ?? '');
            $data = json_decode($raw, true);
            return [$status, is_array($data) ? $data : null, $raw];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($raw === false) {
            $raw = '';
            $status = 0;
        }
        curl_close($ch);
        $data = json_decode((string)$raw, true);
        return [$status, is_array($data) ? $data : null, (string)$raw];
    }

    /**
     * PayPal full/partial refund of the order's capture. Ledger + books
     * + audit written ONLY on PayPal approval (COMPLETED or PENDING).
     * PayPal-Request-Id carries the form idempotency key.
     */
    public static function paypalRefund($ordersId, $amount, $idem, $notifyCustomer = true)
    {
        $idem = self::cut($idem, 64);
        self::ensureSchema();
        $ordersId = (int)$ordersId;
        if (!self::canRestricted()) {
            return ['ok' => false, 'message' => 'Gateway refunds need a restricted-permission admin profile.', 'balance' => null];
        }
        if (self::idemSeen($idem)) {
            $s = self::summary($ordersId);
            return ['ok' => true, 'message' => 'Already done (double-submit ignored).', 'balance' => $s ? $s['balance'] : null];
        }
        $before = self::summary($ordersId);
        if ($before === null) {
            return ['ok' => false, 'message' => 'Order not found.', 'balance' => null];
        }
        $capture = self::paypalCapture($ordersId, $before);
        if ($capture === null || $capture['capture_id'] === '') {
            return ['ok' => false, 'message' => 'No PayPal capture ID on file for this order. Refund in PayPal, then use Record Refund here.', 'balance' => $before['balance']];
        }
        $remaining = round($capture['amount'] - $capture['refunded'], 2);
        [$amountOk, $amount, $amountMsg] = self::parseAmount($amount, 'Refund amount');
        if (!$amountOk) {
            return ['ok' => false, 'message' => $amountMsg, 'balance' => $before['balance']];
        }
        if ($amount > $remaining + 0.004) {
            return ['ok' => false, 'message' => 'Refund amount is more than the refundable PayPal amount ($'
                . number_format($remaining, 2) . ' of $' . number_format($capture['amount'], 2) . ' captured).',
                'balance' => $before['balance']];
        }
        $cfg = self::paypalConfig();
        if ($cfg['client_id'] === '' || $cfg['secret'] === '') {
            return ['ok' => false, 'message' => 'PayPal credentials are not configured (Modules > Payment > PayPal Restful). Nothing was sent.', 'balance' => $before['balance']];
        }
        $host = $cfg['sandbox'] ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
        [$authStatus, $auth] = self::paypalHttp($host . '/v1/oauth2/token', [
            'Authorization: Basic ' . base64_encode($cfg['client_id'] . ':' . $cfg['secret']),
            'Content-Type: application/x-www-form-urlencoded',
        ], 'grant_type=client_credentials');
        $accessToken = (string)($auth['access_token'] ?? '');
        if ($authStatus !== 200 || $accessToken === '') {
            self::audit($ordersId, 'gateway_paypal_refund_failed', 'PayPal', $amount, $capture['capture_id'],
                $before['balance'], $before['balance'], 'PayPal auth failed (HTTP ' . $authStatus . ').', '');
            return ['ok' => false, 'message' => 'Could not authenticate with PayPal (HTTP ' . $authStatus
                . '). Check the PayPal Restful credentials. Nothing was recorded.', 'balance' => $before['balance']];
        }
        $requestId = preg_replace('/[^A-Za-z0-9\-]/', '', (string)$idem);
        if ($requestId === '') {
            $requestId = bin2hex(random_bytes(16));
        }
        $payload = json_encode([
            'amount' => ['currency_code' => 'USD', 'value' => number_format($amount, 2, '.', '')],
            'invoice_id' => (string)$ordersId,
            'note_to_payer' => 'Refund for order #' . $ordersId,
        ], JSON_UNESCAPED_SLASHES);
        [$status, $data] = self::paypalHttp(
            $host . '/v2/payments/captures/' . rawurlencode($capture['capture_id']) . '/refund',
            [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json',
                'PayPal-Request-Id: ' . $requestId,
                'Prefer: return=representation',
            ],
            $payload
        );
        $refundId = (string)($data['id'] ?? '');
        $refundStatus = strtoupper((string)($data['status'] ?? ''));
        if (($status !== 200 && $status !== 201) || $refundId === ''
            || !in_array($refundStatus, ['COMPLETED', 'PENDING'], true)) {
            $reason = (string)($data['message'] ?? ($data['details'][0]['description'] ?? ('HTTP ' . $status)));
            $issue = (string)($data['details'][0]['issue'] ?? ($data['name'] ?? ''));
            self::audit($ordersId, 'gateway_paypal_refund_failed', 'PayPal', $amount, $capture['capture_id'],
                $before['balance'], $before['balance'],
                'PayPal refund NOT approved: ' . $reason . ($issue !== '' ? ' (' . $issue . ')' : ''), '');
            return ['ok' => false, 'message' => 'PayPal did not approve the refund: ' . $reason
                . ($issue !== '' ? ' (' . $issue . ')' : '')
                . ' Nothing was recorded — check PayPal before retrying, in case it went through.',
                'balance' => $before['balance']];
        }

        $p = self::pfx();
        $ledgerNumber = self::cut('PayPal ' . $refundId, 32);
        self::q("INSERT INTO {$p}zenx_order_refunds (payment_id, orders_id, refund_number, refund_name, refund_amount, refund_type, date_posted, last_modified)
                 VALUES (0, $ordersId, " . self::sqlStr($ledgerNumber) . ", "
                 . self::sqlStr(self::cut($before['order']['customers_name'], 40)) . ", "
                 . number_format($amount, 2, '.', '') . ", 'PayPal', NOW(), NOW())");
        $balanceAfter = self::recalculate($ordersId);

        $emailNote = ' Customer email not sent (notify unchecked).';
        $notified = 0;
        if ($notifyCustomer) {
            [$sent, $emailNote] = self::sendRefundNotice($ordersId, $amount, 'PayPal', false,
                $amount < $capture['amount'] - 0.004);
            $notified = $sent ? 1 : 0;
        }
        $comment = 'REFUND via PayPal (Order Payments panel). Refund ID: ' . $refundId
            . ' Amount: $' . number_format($amount, 2) . ' (capture ' . $capture['capture_id']
            . ', status ' . $refundStatus . ').' . $emailNote;
        self::q("INSERT INTO " . TABLE_ORDERS_STATUS_HISTORY . " (orders_id, orders_status_id, date_added, customer_notified, comments)
                 VALUES ($ordersId, " . (int)$before['order']['orders_status'] . ", NOW(), $notified, " . self::sqlStr($comment) . ")");

        $booksNote = self::booksRefundEntry($ordersId, $before['order']['customers_name'], $amount,
            $refundId, $capture['capture_id'], 'PayPal');

        self::audit($ordersId, 'gateway_paypal_refund', 'PayPal', $amount, $ledgerNumber,
            $before['balance'], $balanceAfter,
            'PayPal refund ' . $refundStatus . ', refund ' . $refundId . ' capture ' . $capture['capture_id']
            . ($cfg['sandbox'] ? ' sandbox' : ' live') . '.' . $booksNote . $emailNote, $idem);

        return ['ok' => true,
            'message' => 'PayPal refund ' . strtolower($refundStatus) . ': $' . number_format($amount, 2)
                . ' (refund ' . $refundId . '). Recorded in Order Payments.' . $booksNote . $emailNote
                . ' Balance due now $' . number_format($balanceAfter, 2) . '.',
            'balance' => $balanceAfter];
    }

    /** Visible PayPal refund form (only for PayPal-paid orders). */
    private static function paypalForm($ordersId, $token, array $s)
    {
        $capture = self::paypalCapture($ordersId, $s);
        if ($capture === null) {
            return '';
        }
        $cfg = self::paypalConfig();
        $h = '<div style="border-top:1px solid #dde6ef;padding-top:10px;margin-top:10px">'
            . '<strong>PayPal Refund</strong> '
            . '<span style="color:#43586b;font-size:12px">This one moves money at PayPal — no need to log in to PayPal. ';
        if ($capture['capture_id'] === '') {
            return $h . 'Paid via PayPal, but no capture ID is on file (manual/off-site payment), '
                . 'so refund in PayPal first, then use Record Refund below.</span></div>';
        }
        $remaining = round($capture['amount'] - $capture['refunded'], 2);
        $h .= 'Captured ' . self::money($capture['amount']) . ' (capture ' . self::e($capture['capture_id']) . ')'
            . ($capture['refunded'] > 0 ? ', already refunded ' . self::money($capture['refunded']) : '')
            . ($cfg['sandbox'] ? ' — PayPal sandbox mode' : '')
            . '.</span>';
        if ($remaining <= 0) {
            return $h . '<div style="color:#43586b;font-size:12px;margin-top:4px">Fully refunded — nothing left to refund.</div></div>';
        }
        if ($cfg['client_id'] === '' || $cfg['secret'] === '') {
            return $h . '<div style="color:#b00020;font-size:12px;margin-top:4px">PayPal credentials are not configured, so the button is unavailable.</div></div>';
        }
        $idem = bin2hex(random_bytes(16));
        $h .= '<form method="post" action="' . zen_href_link(FILENAME_ORDERS, 'oID=' . $ordersId . '&action=edit') . '" style="margin-top:8px" '
            . 'onsubmit="var a=this.querySelector(\'[name=zenx_op_amount]\').value;'
            . 'if(!confirm(\'Refund $\'+a+\' to the customer via PayPal for order #' . (int)$ordersId . '? This sends real money back through PayPal.\'))return false;'
            . 'this.querySelector(\'button\').disabled=true;return true;">'
            . '<input type="hidden" name="securityToken" value="' . $token . '">'
            . '<input type="hidden" name="oID" value="' . (int)$ordersId . '">'
            . '<input type="hidden" name="zenx_op_action" value="paypal_refund">'
            . '<input type="hidden" name="zenx_op_idempotency_key" value="' . $idem . '">'
            . '<label>Refund amount $ <input type="text" name="zenx_op_amount" size="9" value="'
            . number_format($remaining, 2, '.', '') . '" required></label> '
            . self::notifyCheckbox()
            . '<button type="submit" class="btn btn-danger btn-sm">Refund via PayPal</button>'
            . '<div style="color:#555;font-size:12px;margin-top:4px;flex:0 0 100%">Full or partial, up to the captured amount. '
            . 'On approval the refund is recorded here and in Zen Books automatically.</div>'
            . '</form></div>';
        return $h;
    }

    /**
     * Payment-type-aware gateway sections: Authorize.Net only for
     * Authorize.Net charges, PayPal only for PayPal captures (mixed
     * payments show both, each for its portion). Other tenders get
     * Record Refund guidance and no gateway button.
     */
    private static function gatewayForms($ordersId, $token, array $s)
    {
        $authnet = self::gatewayForm($ordersId, $token, $s);
        $paypal = self::paypalForm($ordersId, $token, $s);
        if ($authnet !== '' || $paypal !== '') {
            $h = $authnet . $paypal;
            // Mixed tender: some money came in outside a gateway.
            $gatewayPaid = 0.0;
            $charge = self::gatewayCharge($ordersId, $s);
            if ($charge !== null) {
                $gatewayPaid += $charge['amount'];
            }
            $capture = self::paypalCapture($ordersId, $s);
            if ($capture !== null && $capture['capture_id'] !== '') {
                $gatewayPaid += $capture['amount'];
            }
            if ($s['applied'] > $gatewayPaid + 0.004) {
                $h .= '<div style="color:#43586b;font-size:12px;margin-top:6px">Part of this order was paid outside '
                    . 'Authorize.Net/PayPal (cash, Zelle, check, House Credit or store credit). Refund that portion '
                    . 'the same way it was paid, then use Record Refund below.</div>';
            }
            return $h;
        }
        $method = trim((string)($s['order']['payment_method'] ?? ''));
        $types = [];
        foreach ($s['payments'] as $pay) {
            $t = trim((string)$pay['payment_type']);
            if ($t !== '' && !in_array($t, $types, true)) {
                $types[] = $t;
            }
        }
        $paidHow = $method !== '' ? $method : ($types ? implode(', ', $types) : 'no gateway payment on file');
        return '<div style="border-top:1px solid #dde6ef;padding-top:10px;margin-top:10px">'
            . '<strong>Refund</strong> '
            . '<span style="color:#43586b;font-size:12px">Paid via ' . self::e($paidHow)
            . ' — no Authorize.Net/PayPal gateway charge on this order, so there is no gateway refund button. '
            . 'Refund the customer the same way they paid (Zelle back, cash, check, House Credit or store credit), '
            . 'then use Record Refund below so the ledger and balance stay straight.</span></div>';
    }

    /** Handle a panel POST. Returns result array or null if not our POST. */
    public static function handlePost($ordersId)
    {
        if (empty($_POST['zenx_op_action'])) {
            return null;
        }
        if (!isset($_POST['securityToken']) || !is_scalar($_POST['securityToken'])
            || !hash_equals(self::str($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
            return ['ok' => false, 'message' => 'Security token mismatch — reload the order page and try again.', 'balance' => null];
        }
        $action = self::str($_POST['zenx_op_action']);
        $idem = self::cut($_POST['zenx_op_idempotency_key'] ?? '', 64);
        if ($action === 'delete_payment' || $action === 'delete_refund') {
            return self::deleteRow($action === 'delete_refund' ? 'refund' : 'payment', $ordersId, is_scalar($_POST['zenx_op_row_id'] ?? null) ? (int)$_POST['zenx_op_row_id'] : 0, $idem);
        }
        if ($action === 'send_sales_receipt') {
            if (!self::canRecord()) {
                return ['ok' => false, 'message' => 'Your admin profile is not allowed to email sales receipts.', 'balance' => null];
            }
            $result = self::sendSalesReceipt($ordersId, self::str($_POST['zenx_op_receipt_email'] ?? ''), '', $idem);
            $result['balance'] = null;
            return $result;
        }
        if ($action === 'send_invoice_pdf') {
            if (!self::canRecord()) {
                return ['ok' => false, 'message' => 'Your admin profile is not allowed to email invoices.', 'balance' => null];
            }
            $result = self::sendInvoicePdf($ordersId, self::str($_POST['zenx_op_invoice_email'] ?? ''), $idem);
            $result['balance'] = null;
            return $result;
        }
        if ($action === 'gateway_refund' || $action === 'gateway_void') {
            return self::gatewayRefundVoid($action === 'gateway_void' ? 'void' : 'refund', $ordersId,
                $_POST['zenx_op_amount'] ?? '', $idem, !empty($_POST['zenx_op_notify_customer']));
        }
        if ($action === 'paypal_refund') {
            return self::paypalRefund($ordersId, $_POST['zenx_op_amount'] ?? '', $idem, !empty($_POST['zenx_op_notify_customer']));
        }
        if ($action === 'record_payment' || $action === 'record_refund') {
            return self::record($action === 'record_refund' ? 'refund' : 'payment', $ordersId, [
                'tender' => $_POST['zenx_op_tender'] ?? '',
                'amount' => $_POST['zenx_op_amount'] ?? '',
                'name' => $_POST['zenx_op_name'] ?? '',
                'reference' => $_POST['zenx_op_reference'] ?? '',
                'card_brand' => $_POST['zenx_op_card_brand'] ?? '',
                'card_last4' => $_POST['zenx_op_card_last4'] ?? '',
                'idempotency_key' => $idem,
                'confirm_overpay' => !empty($_POST['zenx_op_confirm_overpay']),
                'status_choice' => $_POST['zenx_op_status_choice'] ?? 'none',
                'send_receipt' => !empty($_POST['zenx_op_send_receipt']),
            ]);
        }
        return null;
    }

    public static function recentAudit($limit = 50)
    {
        self::ensureSchema();
        $rows = [];
        $r = self::q("SELECT * FROM " . self::pfx() . "zenx_order_payments_audit ORDER BY audit_id DESC LIMIT " . max(1, (int)$limit));
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        return $rows;
    }
}
