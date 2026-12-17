<?php
/**
 * @license GNU General Public License v2.0
 */
return [
    'pluginVersion' => 'v1.0.1',
    'pluginName' => 'zenX Order Payments',
    'pluginDescription' => 'Record later customer payments and refunds on the admin order-edit page: balance due, payment history, partial payments, Cash/Check/Zelle/Debit/Card/PayPal/ACH/Store Credit/House Credit tenders, overpayment guard, optional receipt email and an append-only audit log. Record-only — it does not charge cards. Existing Super Orders ledger rows are copied into the zenx_ tables on upgrade.',
    'pluginAuthor' => 'zenX',
    'pluginId' => '0',
    'zcVersions' => ['v2.2.0', 'v2.2.1', 'v2.2.2'],
    'changelog' => 'v1.0.1 2026-12-16: ledger tables renamed to zenx_order_payments/zenx_order_refunds/zenx_payment_types/zenx_purchase_orders (existing so_* data copied on upgrade, old tables left in place); v1.0.0 2026-12-14: initial release',
    'pluginGroups' => [],
];
