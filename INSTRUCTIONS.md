# zenX Order Payments — Instructions

## Where it is

**Customers → Orders → Edit** any order. Under the order totals there
is an **Order Payments** panel showing the order total, amount paid,
balance due, and every payment/refund recorded so far.

Settings and the audit log: **Tools → zenX Order Payments**.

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

**Record Payment / Record Refund are record-only**: they record money
already received/refunded and do **not** charge a card or contact
PayPal. Take the money first (terminal, cash, Zelle, check…), then
record it here. The separate Authorize.Net Refund / Void and PayPal
Refund sections further down DO contact the gateway — that is the
only money-moving part of this plugin.

## Overpayments

If the amount is more than the balance due, the form stops you. If
the customer really paid that much, tick **Confirm overpayment** and
submit again; the balance will show negative (money owed back /
store credit to sort out separately).

## Refunds, adjustments, deleting rows

**Record Refund** appears under Record Payment for admin profiles
allowed restricted actions (Tools → zenX Order Payments settings).
Adjustment tender and the Delete buttons on history rows need the
same restricted permission, ask for confirmation, and are written to
the audit log. Deleting a row recalculates the balance due.

## Permissions

Tools → zenX Order Payments → Settings: comma-separated admin profile IDs
allowed to record payments, and the (usually smaller) list allowed
refunds/adjustments/deletes. 1 = Superuser. Other profiles can view
the panel but not record.

## Good to know

- Existing Super Orders payment rows show in the history and count
  toward the balance, including purchase-order payments.
- Refreshing after recording cannot double-record (idempotency key).
- Order totals are never changed by recording a payment.
- The audit log (Tools → zenX Order Payments) is append-only: who recorded
  what, when, and the balance before/after.
## Getting back

Use **Back to Orders**, **Customers**, or **This Customer** at the top of the order page, or the same buttons plus **Previous/Next Order** at the top of the Order Payments panel. No need to scroll to the main menu or use the browser back button.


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

## Upgrading from v1.0.5 or earlier (plugin renamed in v1.0.6)

v1.0.6 and later ship under the plugin folder `ZenxOrderPayments` (earlier releases used a different folder name). Upload the new `zc_plugins/ZenxOrderPayments/vX.Y.Z/` folder, then install/upgrade it in Admin > Modules > Plugin Manager. The installer migrates the old registration automatically: the old plugin entry and admin page are removed, admin-profile access moves to the new zenX Order Payments page, and stored setting helpers are rewritten to the new names. Configuration keys, tables, settings and data are unchanged, so no setup is lost. After the new version shows as installed and enabled, delete the old plugin folder from `zc_plugins/`.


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

## Preview button (v1.0.10)

**Preview sales receipt email** on the order page is a pill/bubble button; click it to open or close the receipt preview. Nothing is sent by previewing.

## v1.0.10 (2026-12-23)

Zen Cart 2.0.0-2.2.3 compatibility: manifest widened; installer already used direct SQL only; admin order notifiers used exist in 2.0.0.

## Gateway captures count as paid (v1.0.11)

No settings. Orders paid by Authorize.Net at checkout now show the
capture in Amount paid / payment history automatically; you no
longer need to record card payments by hand for them to count.

## Invoice PDF logo and wrapping (v1.0.12)

The invoice PDF header embeds the store email header image (`email/header-zenx.jpg` or `email/header.jpg`) as the logo, falling back to store-name text when no image exists. Long totals titles such as freight lines wrap inside the page, HTML entities in totals text (for example the discount minus) are decoded, and payment/shipping footer lines wrap.


## Amounts that cannot be read are refused (v1.0.13)

Type amounts like `12.50` (thousands commas are fine: `1,250.00`;
a leading `$` is fine). An amount whose shape is unclear —
`1.234,50`, `12,50`, `12.5O`, `12 50`, `1e3`, `10.999`, a negative
amount, or a blank — is refused with a message naming the Amount
field and nothing is recorded, in Record Payment, Record Refund and
the gateway refund forms alike. It is never saved as a different
amount. Accented letters (Façade, Côté) print correctly on the
invoice PDF and sales receipt.


## v1.0.14 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.

## v1.0.16 (2026-12-30)

Sent sales-receipt, invoice and refund/void emails start at their title/badge; the core zen_mail sales-receipt template renders the store identity/logo header once, so it is no longer duplicated (admin preview still shows the header). Logo resolution prefers the core email logo (EMAIL_LOGO_FILENAME), so receipts, invoice PDF and core mail use the same logo file.

## v1.0.15 (2026-12-30)

- Branded customer documents: the invoice PDF, invoice email, sales
  receipt email and refund/void email share one light design — store
  name/address/phone (from your store settings) on the left, store
  logo (template logo or email header image) on the right, a navy
  items table with product image / qty / item / model / price / total,
  a totals block and a PAID IN FULL / BALANCE DUE badge. Product
  thumbnails are embedded in the invoice PDF (downscaled; a light
  placeholder when a line has no image). The invoice email now shows
  the items and totals as well as attaching the PDF. No settings or
  payment behaviour changes.

## v1.0.17 (2026-12-30)

Hardcoded-settings audit: tender list, receipt/invoice/refund/void email subjects, partial-refund and refund/void timing notes, and the Zen Books bank account name are now settings (Settings > Tenders & Email Wording, general default shown beside each field, blank = default). Existing values/behavior unchanged.
