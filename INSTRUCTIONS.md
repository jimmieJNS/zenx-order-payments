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
## Getting back

Use **Back to Orders**, **Customers**, or **This Customer** at the top of the order page, or the same buttons plus **Previous/Next Order** at the top of the Order Payments panel. No need to scroll to the main menu or use the browser back button.
