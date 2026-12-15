# zenX Order Payments

Record later customer payments and refunds right on the admin
order-edit page (Customers → Orders → Edit), in an **Order Payments**
panel under the order totals:

- Order total, amount paid, and **balance due** at a glance
- Full payment/refund history for the order
- **Record Payment**: partial or full, amount pre-filled with the
  balance due. Tenders: Cash, Check, Zelle, Debit, Credit Card,
  PayPal, ACH, Store Credit, House Credit, Gift Certificate,
  Adjustment (restricted).
- **Record Refund** (restricted profiles only)
- Reference fields: check number / Zelle / terminal reference, and
  card brand + last 4 only
- Overpayment guard with explicit confirmation
- Optional order-status move (Processing while a balance remains,
  Completed only when the balance reaches $0; never moves a
  Completed/Shipped order backwards)
- Optional customer receipt email (off by default)
- Append-only audit log: who, when, tender, amount, reference,
  balance before/after (Tools → Order Payments)
- Double-submit protection (idempotency key) and admin security token
- Admin-profile permissions: who may record, who may refund/adjust/delete

## Record-only — it does not charge cards

Entering "Credit Card" or "PayPal" records money **already taken**
elsewhere (card terminal, cash drawer, Zelle, check, PayPal account).
No gateway is contacted. Never enter a full card number, expiry or
CVV — brand + last 4 only. Charging a new card through a gateway is
a separate feature and is not part of this plugin.

## Compatibility

Payments/refunds are written to the long-standing `so_payments` /
`so_refunds` ledger tables (Super Orders), so existing payment rows,
reports and balance calculations keep working:
amount applied = all payments (including purchase-order payments)
minus refunds; balance due = order total − amount applied, stored to
`orders.balance_due` immediately. Order totals are never changed.
On a store without those tables they are created empty.

No core files are modified: the panel is injected by an observer
(`NOTIFY_ADMIN_ORDERS_CONTENT_UNDER_PRODUCTS`) and its form is handled
on `NOTIFY_ADMIN_ORDER_PREDISPLAY_HOOK`.

## Install

Zen Cart v2.2.0–v2.2.2 encapsulated plugin: copy `JnsOrderPayments`
into `zc_plugins/`, then Admin → Modules → Plugin Manager → install
**zenX Order Payments**. Settings and the audit log live at
Tools → Order Payments. Uninstalling keeps the ledger and audit data.

## License

GNU General Public License v2.0 — see LICENSE.

## Install

1. Back up your store files and database first, and test on a copy of your store if you can.
2. Unzip the package and upload the `JnsOrderPayments` folder into your Zen Cart `zc_plugins/` directory so the plugin files sit at exactly `zc_plugins/JnsOrderPayments/v1.0.0/` (with `manifest.php` inside that `v1.0.0` folder). Do not copy its `admin/` or `catalog/` files into your store's core folders — this is an encapsulated plugin and no core files are edited.
3. In Zen Cart admin go to **Modules > Plugin Manager**, find **zenX Order Payments**, and click **Install**.
4. If your admin profile does not see the new menu item, go to **Admin > Admins > Admin Profiles**, edit your profile, and tick the new page (the Superuser profile is granted automatically).
5. Open **Tools > Order Payments** and set which admin profiles may record payments and which (usually fewer) may refund/adjust/delete. Default is profile 1 (Superuser) for both. The panel then appears on **Customers > Orders > Edit**.

## Upgrade

1. Back up files and database.
2. Replace the contents of `zc_plugins/JnsOrderPayments/v1.0.0/` with the new package's `v1.0.0` contents (or, for a future version, upload the new version folder beside the old one, e.g. `zc_plugins/JnsOrderPayments/v1.1.0/`).
3. In **Modules > Plugin Manager**, run **Upgrade** if offered, otherwise **Install** again. The installer is idempotent: existing tables, settings and data are kept, and only missing pieces are created.
- If your store already has Super Orders `so_payments`/`so_refunds` tables, they are reused as-is (missing columns this plugin needs are added; existing rows are never rewritten). On a store with a `DB_PREFIX`, unprefixed ledger/plugin tables left by a pre-fix build are adopted (renamed) automatically.
- The Processing/Completed status ids offered by the panel are seeded by matching status **names**; check them in Tools > Order Payments after upgrading if your store renamed those statuses.

## Uninstall

In **Modules > Plugin Manager**, select **zenX Order Payments** and click **Uninstall**, then delete the `zc_plugins/JnsOrderPayments/` folder if Plugin Manager leaves it behind. Uninstalling removes the admin page registration only and deliberately keeps the payment ledger, audit log and settings (below).

## Purge / data retention

Retained after uninstall: tables `prefix_so_payments`, `prefix_so_refunds`, `prefix_so_payment_types` and `prefix_so_purchase_orders` (the payment/refund ledger — these may pre-date this plugin if you use Super Orders), `prefix_jns_order_payments_audit`, `prefix_jns_order_payments_settings`, and the `balance_due` column this plugin adds to `prefix_orders` if it was missing.

To purge only this plugin's own data, uninstall first, then run:

```sql
DROP TABLE IF EXISTS prefix_jns_order_payments_audit, prefix_jns_order_payments_settings;
```

Do **not** drop the `so_*` tables or the `orders.balance_due` column unless you are certain nothing else (Super Orders, reports, other plugins) uses them — dropping them destroys payment history. If you are certain, they can be removed with `DROP TABLE` / `ALTER TABLE prefix_orders DROP COLUMN balance_due`. In the SQL below, replace `prefix_` with your store's actual `DB_PREFIX` value from `includes/configure.php` (on many stores it is empty, in which case delete `prefix_` entirely). Take a database backup before running any purge SQL; purging is permanent and cannot be undone by reinstalling.

## External services

No payment gateway or other external service is contacted — this plugin is record-only and never charges a card or contacts PayPal/Zelle/etc.; it records money already taken elsewhere. The only outbound communication is the optional receipt email, sent through your own store's mail setup (`zen_mail`) only when the admin ticks **Email receipt to customer** (off by default). Never enter a full card number, expiry or CVV in the reference field — brand + last 4 only.
