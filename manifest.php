<?php
/**
 * @license GNU General Public License v2.0
 */
return [
    'pluginVersion' => 'v1.0.7',
    'pluginName' => 'zenX Order Payments',
    'pluginDescription' => 'Record later customer payments and refunds on the admin order-edit page: balance due, payment history, partial payments, Cash/Check/Zelle/Debit/Card/PayPal/ACH/Store Credit/House Credit tenders, overpayment guard, optional receipt email, Save Invoice PDF download + Email Invoice PDF to the customer (attachment), and an append-only audit log. Record Payment/Refund are record-only; the Authorize.Net Refund/Void buttons contact the gateway with the Accept.js module credentials and record ledger + Zen Books entries only on approval. Existing Super Orders ledger rows are copied into the zenx_ tables on upgrade.',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'zcVersions' => ['v220', 'v221', 'v222'],
    'changelog' => 'v1.0.7 2026-12-18: Invoice PDF - Save Invoice PDF button downloads a real PDF invoice and Email Invoice PDF emails it to the customer as an attachment; buttons on the admin order-edit page and on the printable invoice page; PDF shows items, totals, payments recorded, amount paid and balance due, no external PDF library needed; v1.0.6 2026-12-17: plugin folder and internal names renamed to zenX (ZenxOrderPayments folder, zenx_* classes/functions/admin page/CSS/JS/session/language names), with installer migration from the pre-rename registration, admin page and stored setting helpers - configuration keys, tables, settings and data unchanged, delete the old plugin folder after installing; v1.0.5 2026-12-17: database tables renamed to zenx_ prefix (installer migrates legacy table names preserving data; uninstall/purge lists zenx_ tables only). v1.0.4 2026-12-17: payment-type-aware refund panel — Authorize.Net section only for Authorize.Net charges, new PayPal full/partial refund (Restful credentials, PayPal-Request-Id idempotency) only for PayPal captures, mixed payments show each gateway for its portion, other tenders get Record Refund guidance with no gateway button; v1.0.2 2026-12-17: Authorize.Net full/partial refund + void buttons in the panel (visible, not buried under Additional Payment Options), gateway approval required before ledger/Zen Books/audit recording, Accept.js transaction history mirrored; v1.0.1 2026-12-16: ledger tables renamed to zenx_order_payments/zenx_order_refunds/zenx_payment_types/zenx_purchase_orders (existing so_* data copied on upgrade, old tables left in place); v1.0.0 2026-12-14: initial release',
    'pluginGroups' => [],
];
