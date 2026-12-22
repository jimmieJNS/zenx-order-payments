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
  balance before/after (Tools → zenX Order Payments)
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

Zen Cart v2.2.0–v2.2.2 encapsulated plugin: copy `ZenxOrderPayments`
into `zc_plugins/`, then Admin → Modules → Plugin Manager → install
**zenX Order Payments**. Settings and the audit log live at
Tools → zenX Order Payments. Uninstalling keeps the ledger and audit data.

## Upgrading from v1.0.5 or earlier (plugin renamed in v1.0.7)

v1.0.7 ships under the new plugin folder `ZenxOrderPayments` (earlier releases used a different folder name). Upload `zc_plugins/ZenxOrderPayments/v1.0.7/`, then install it in Admin > Modules > Plugin Manager. The installer migrates the old registration automatically: the old plugin entry and admin page are removed, admin-profile access moves to the new zenX Order Payments page, and stored setting helpers are rewritten to the new names. Configuration keys, tables, settings and data are unchanged, so no setup is lost. After the new version shows as installed and enabled, delete the old plugin folder from `zc_plugins/`.

## License

GNU General Public License v2.0 — see LICENSE.
Navigation: the order-edit page shows Back to Orders / Customers / This Customer buttons at the top, and the Order Payments panel repeats them with Previous/Next Order buttons, preserving orders-list filters from the edit URL.


## Authorize.Net refund / void (v1.0.2)

On an order paid by Authorize.Net, the panel shows **Authorize.Net
Refund / Void** (restricted profiles): charged amount, card last 4 and
transaction ID are pre-filled. Enter a full or partial refund amount
(or Void for an unsettled charge), confirm, and the gateway is called
with the credentials already configured in Modules > Payment >
Authorize.Net (Accept.js) — no Merchant Interface login needed.
Only on gateway approval is the refund recorded in the ledger, a Zen
Books withdrawal entered (Operating, uncleared; voids get no books
entry because no money settled), the Accept.js transaction history
mirrored, and the audit log written. A declined/error response
records nothing and shows the gateway's reason. Refunds work after
settlement; before settlement, void instead.

## Payment-type-aware refunds (v1.0.3)

Gateway refund sections match how the order was paid: **Authorize.Net
Refund / Void** only when the order has an Authorize.Net charge,
**PayPal Refund** only when it has a PayPal capture (full/partial,
using the PayPal Restful credentials already configured — no PayPal
login needed; PayPal-Request-Id idempotency, ledger + zenX Zen Books +
audit only on approval). Mixed payments show each gateway section
for its portion. Zelle/cash/check/House Credit/store credit orders
show Record Refund guidance with no gateway button: refund the
customer the same way they paid, then Record Refund.

## Customer refund email (v1.0.4)

Gateway refunds/voids (Authorize.Net and PayPal) email the customer on approval: amount, order number, refund method, a restocking/shipping note on partial refunds, and 3-5 business days timing, under the store email header. The **Email customer** checkbox on each gateway form is on by default; uncheck it to skip the email. The order-history entry records whether the customer was notified.


## Invoice PDF (v1.0.7)

On the admin order-edit page (top buttons and the Order Payments
panel) and on the printable invoice page:

- **Save Invoice PDF** downloads a real PDF invoice file
  (`Invoice-Order-<id>.pdf`) you can save or print - no more
  saving the invoice web page.
- **Email Invoice PDF** emails that PDF to the customer as an
  attachment (confirm first; nothing is sent until you click).

The PDF shows the store, billed-to / deliver-to, every item with
model and attributes, order totals, payments recorded, amount
paid, and balance due (or PAID IN FULL). Sends are written to the
audit log. No external PDF library is required.


## Admin page layout (v1.0.8)

Tools > zenX Order Payments is now tabbed: **Overview** (summary cards and
where payments are recorded), **Settings** (Permissions, Receipt Email and
Order Status Moves sections, with a settings search, Expand all / Collapse
all, and a sticky Save Settings bar that warns about unsaved changes), and
**Audit Log** (recent activity with a search box). Layout only — settings,
data, orders and payment behaviour are unchanged.

## Preview button (v1.0.9)

**Preview sales receipt email** on the order page is a pill/bubble button; click it to open or close the receipt preview. Nothing is sent by previewing.
