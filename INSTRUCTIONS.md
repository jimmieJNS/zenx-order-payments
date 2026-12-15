# zenX Order Payments — Instructions

## Where it is

**Customers → Orders → Edit** any order. Under the order totals there
is an **Order Payments** panel showing the order total, amount paid,
balance due, and every payment/refund recorded so far.

Settings and the audit log: **Tools → Order Payments**.

## Record a payment the customer made after ordering

1. Open the order (Orders → Edit).
2. In the Order Payments panel, **Record Payment**: the amount is
   pre-filled with the balance due — type a smaller amount for a
   deposit or partial payment.
3. Pick the **Type** (Cash, Check, Zelle, Debit, Credit Card, PayPal,
   ACH, Store Credit, House Credit, Gift Certificate).
4. Add a **Reference** if you have one: check number, Zelle or
   terminal reference. For cards, **brand + last 4 only** — never a
   full card number, expiry or CVV.
5. Optional: choose a status move (leave unchanged / Processing /
   Completed when the balance hits $0) and tick **Email receipt to
   customer** if you want one sent.
6. Click **Record Payment**. The balance due updates immediately.

This is **record-only**: it records money already received. It does
**not** charge a card or contact PayPal. Take the money first
(terminal, cash, Zelle, check…), then record it here.

## Overpayments

If the amount is more than the balance due, the form stops you. If
the customer really paid that much, tick **Confirm overpayment** and
submit again; the balance will show negative (money owed back /
store credit to sort out separately).

## Refunds, adjustments, deleting rows

**Record Refund** appears under Record Payment for admin profiles
allowed restricted actions (Tools → Order Payments settings).
Adjustment tender and the Delete buttons on history rows need the
same restricted permission, ask for confirmation, and are written to
the audit log. Deleting a row recalculates the balance due.

## Permissions

Tools → Order Payments → Settings: comma-separated admin profile IDs
allowed to record payments, and the (usually smaller) list allowed
refunds/adjustments/deletes. 1 = Superuser. Other profiles can view
the panel but not record.

## Good to know

- Existing Super Orders payment rows show in the history and count
  toward the balance, including purchase-order payments.
- Refreshing after recording cannot double-record (idempotency key).
- Order totals are never changed by recording a payment.
- The audit log (Tools → Order Payments) is append-only: who recorded
  what, when, and the balance before/after.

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
