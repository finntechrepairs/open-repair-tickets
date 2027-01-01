# Tax and invoices

Both are optional, and off until an owner switches them on under **Settings**, **Invoices**.

**This app does the sums, and you are responsible for the tax.** It does not know tax rates or rules, and nobody has checked it against the law in any country. If you are registered for tax, show your accountant an invoice from it before you rely on it.

## Tax

1. Open **Settings**, **Invoices** and tick **Work out tax**. Only do this if you have to charge tax.
2. Choose whether the prices you type **include tax**, or are **before tax, which is added on top**.
3. Add your tax and its rate, such as `VAT` and `20`. You can have up to five, for example a state tax and a county tax.
4. Fill in your tax number as it should appear, such as `VAT number GB123456789`.

Every rate applies to the whole taxed amount, and no tax is charged on another tax. Each is rounded to the nearest penny or cent once, on the total and not on each line.

| | You type | The customer pays | Of which VAT at 20% |
|---|---|---|---|
| Prices include tax | 120 | 120 | 20 |
| Tax is added on top | 120 | 144 | 24 |

Customers always see the whole price, with the tax in it shown underneath.

### When only some of a repair is taxed

- **On a quote,** fill in **How much of it is taxed**. Leave it empty for all of it, or type 0 for none.
- **On a bill or an invoice,** untick **Tax** on the lines that are not taxed.

### When a rate changes

A price keeps the tax it was given when you set it, so a customer's quote never changes by itself. If a ticket's price would come out differently now, the ticket says so and offers **Work out the tax again**. Sending a quote always uses today's rates.

This includes prices you set before you switched tax on. They have no tax until you work it out again.

## Your own invoices

For repairs paid in cash, by card in the shop or by bank transfer, the app can make a PDF invoice.

![An invoice with two taxed lines, one line without tax, the totals, and how to pay](images/invoice.png)

If you bill a repair through [Stripe](stripe.md), Stripe makes the invoice. A repair can have one or the other and never both, so nobody gets two invoices for one job.

### Setting it up

Under **Settings**, **Invoices**:

- **Business name and address** is needed, because customers must be able to tell who the invoice is from. **If you work from home, this shows your home address to your customers.**
- **How to pay you** goes on invoices that have not been paid. You are asked for your password when you change it, so that nobody who borrows your login can send your customers' money somewhere else.
- **Invoice numbers:** if you have made invoices before, set the next number to follow your own.

### Making one

1. Open the ticket and press **Make an invoice**. It starts from the labour, parts and postage on the ticket. Press **Use the quoted price instead** for one line with the price you quoted.
2. Check every line. You are told if the total is different from your quote.
3. If they have already paid, say how.
4. Press **Make the invoice**. Leave the box ticked to email it to the customer.

The customer can also download it from their repair page.

### Changing one

You can't. An invoice that somebody has been given should not change, so it keeps its own copy of everything on it. Press **Cancel** instead, then make another. Cancelling keeps the invoice and makes a **credit note** for the same amount, with the next number.

Numbers follow on without gaps, and a number is never used twice.

### Marking it as paid

Press **Mark as paid** and choose how and when. The PDF then says so. Nothing is checked with your bank.

## The list of invoices

Owners have an **Invoices** button next to the board. It lists your invoices, credit notes and real Stripe invoices, with totals for each month.

**Download as a spreadsheet** gives you the same list as a CSV file, with a column for each tax. Spreadsheets open it, and most accounts software can import one.

- Everything counts on the day it was made, paid or not. The spreadsheet has the day it was paid too, if your accounts work that way.
- A cancelled invoice and its credit note are both listed, and cancel out.
- Money you refund in Stripe has its own column and is not taken off the totals.

## Good to know

- **UK VAT:** HMRC lists [what a full VAT invoice must show](https://www.gov.uk/hmrc-internal-manuals/vat-trader-records/vatrec5010). That includes the price of each item without VAT. Invoices from this app show that only when tax is added on top. When your prices include tax, each line shows the price with tax in it, and the amount before tax is given once, for the whole invoice.
- **Deleting a ticket keeps its invoices,** because most places make you keep them for some years. When you no longer have to, delete the file with the repair's number from `invoices/` in your data folder.
- **If you go back to an old backup,** check the next number under **Settings**, **Invoices**, or you could use a number twice.
- **Languages:** an invoice is in your shop's language. It can show Latin, Greek, Cyrillic and Arabic letters. If you type anything else, such as Chinese, you are asked to write it another way.
- The PDF does not meet any e-invoicing standard, such as Factur-X or Peppol.
