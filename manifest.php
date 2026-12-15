<?php
/**
 * @license GNU General Public License v2.0
 */
return [
    'pluginVersion' => 'v1.0.0',
    'pluginName' => 'zenX Order Payments',
    'pluginDescription' => 'Record later customer payments and refunds on the admin order-edit page: balance due, payment history, partial payments, Cash/Check/Zelle/Debit/Card/PayPal/ACH/Store Credit/House Credit tenders, overpayment guard, optional receipt email and an append-only audit log. Record-only — it does not charge cards. Compatible with existing Super Orders so_payments/so_refunds ledger rows.',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'zcVersions' => ['v2.2.0', 'v2.2.1', 'v2.2.2'],
    'changelog' => 'v1.0.0 2026-12-14: initial release; 2026-12-14 vanilla-stock fix (still v1.0.0, never published): integer pluginId, DB_PREFIX/core-table constants with legacy-table adoption where the plugin owns tables, guarded optional dependencies, complete Install/Upgrade/Uninstall/Purge/External-services documentation',
    'pluginGroups' => [],
];
