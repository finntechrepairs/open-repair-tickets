# Card payments with Stripe

This is optional. Until you add a Stripe key, nothing about payments shows on your tickets or your customers' pages.

Want PayPal or something else instead? See [PayPal and other ways to pay](other-payments.md).

## How it works

You can ask a customer for:

- **a fixed fee**, such as a diagnostic fee, with one press
- **the bill**, which starts from the labour, parts and postage on the ticket. You check every line before it goes.

Each one is a Stripe invoice in your own Stripe account. The customer gets an email with a link and can also pay from their repair page. They pay on Stripe's website, so card numbers never reach yours. The money goes to your Stripe balance, and the ticket changes to **Paid** by itself.

This app takes no cut. Stripe charges you for each payment, and invoices can cost a little more than ordinary card payments, so check [Stripe's prices](https://stripe.com/pricing) for your country.

## Before you start

- You need a Stripe account, in a [country Stripe supports](https://stripe.com/global).
- Your website must be on the internet with https. Stripe cannot send payment notices to a site on your own computer.
- Emails must already [work](email.md).

## 1. Try it with test money

1. In the [Stripe dashboard](https://dashboard.stripe.com), switch to a **sandbox** using the account menu.
2. Open **Developers**, then **API keys**, and press **Create secret key**.
3. Say you are building your own integration, and choose **custom permissions**. Set these four and leave everything else at None:

   | Permission | Set to |
   |---|---|
   | Customers | Write |
   | Invoices | Write |
   | Charges | Read |
   | Webhook Endpoints | Write |

4. Copy the key. It starts with `rk_test_`.
5. On your ticket board, open **Settings**, **Payments**, paste it under **Test key**, type your password and press **Check and save**.

The app checks the key and tells Stripe where to send payment notices. You do not need to set up a webhook yourself.

<img src="images/stripe-settings.png" width="320" alt="The Payments page in Settings, with boxes for a test key and a live key">

Now open a ticket and send a payment request. In test mode the email comes to you and not to the customer. Pay with the card number `4242 4242 4242 4242`, any future date and any three digits. The ticket should change to **Paid** within a few seconds.

Do not test with a real card. Stripe's terms do not allow it, even with a live key.

## 2. Check what your invoices say

Invoices come from your Stripe account, so they show the business name and address you gave Stripe.

- Check your name, support email and address under [Public business information](https://dashboard.stripe.com/settings/public). **If you work from home, check whether customers would see your home address.**
- The law where you live may require certain details on an invoice, such as your legal name or an address for legal documents. You can add text to the bottom of every invoice under **Settings**, **Invoices**, **Every invoice**.

## 3. Go live

1. Finish activating your Stripe account, then make a key the same way in your live account. It starts with `rk_live_`.
2. Paste it under **Live key**.
3. Press **Go live**.

The app refuses a live key that can do everything (`sk_live_`). With a limited key, much less can go wrong if someone ever gets into your website.

## Everyday use

| To do this | Do this |
|---|---|
| Set a fixed fee | **Settings**, **Payments**, **Your fee** |
| Ask for the fee before somebody can book | [Your fee up front](bookings.md#your-fee-up-front) |
| Send a customer their link again | **Email again** or **Copy link** on the ticket |
| Cancel a request | **Cancel** on the ticket. The link stops working |
| Refund | **Refund or view in Stripe** on the ticket, then refund it there. The ticket updates by itself |
| Record a payment made another way | Open the invoice in Stripe and mark it as paid outside Stripe. Or cancel the bill and make [your own invoice](invoices.md#your-own-invoices) |

If a customer disputes a payment with their bank, you are emailed and the ticket is marked **Disputed**. Reply in Stripe before its deadline.

If a notice from Stripe goes missing, the app checks unpaid requests itself about every ten minutes while the ticket board is open.

## Tax

If you [switch tax on](invoices.md#tax), it is worked out on your fee and your bills:

- **Tax added on top** is a line of its own on the Stripe invoice.
- **Tax already in your prices** is said at the bottom of it.
- Your tax number is at the top.

The app does not use Stripe Tax, which Stripe charges for. To Stripe, your tax is only part of the price, so Stripe's own tax reports leave it out. Use the app's [list of invoices](invoices.md#the-list-of-invoices) instead. Ask your accountant whether these invoices meet the rules where you are.

## Limits

- Each currency has a smallest amount, such as £1, €1 or $1. Stripe treats tiny invoices as paid without charging anyone, so the app does not let you send one.
- Changing your currency affects new requests only.
- To delete a ticket that has an unpaid request, cancel the request first. Invoices stay in Stripe after a ticket is deleted.
