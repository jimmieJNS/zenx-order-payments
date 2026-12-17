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

Payments/refunds are written to the long-standing `zenx_order_payments` /
`zenx_order_refunds` ledger tables (Super Orders), so existing payment rows,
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
Navigation: the order-edit page shows Back to Orders / Customers / This Customer buttons at the top, and the Order Payments panel repeats them with Previous/Next Order buttons, preserving orders-list filters from the edit URL.
