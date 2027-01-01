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

### The rules in six countries

Every country has its own list of what an invoice must show. These are the main points for the countries this app's languages and currencies are most used in, with the official page for each. They were checked on 1 January 2027, they are not the whole law, and they are not legal advice.

What an invoice from this app shows: your name, address and tax number, the customer's name and address, a number, the date, the date of the work, each line with its quantity, price and tax rate, the total before tax, each tax, and the total. There is no box for a customer's tax number. Anything else you must show, such as a company number, can go under **Business name and address** or in the text at the bottom of every invoice.

- **United Kingdom:** HMRC lists [what a full VAT invoice must show](https://www.gov.uk/hmrc-internal-manuals/vat-trader-records/vatrec5010). That includes the price of each item without VAT.
- **Spain:** the [invoicing rules](https://www.boe.es/eli/es/rd/2012/11/30/1619) (article 6) ask for the price of each item without tax, and the customer's address. Up to 400 euros with VAT, or 3,000 euros for some trades, a simplified invoice is allowed. **This app does not meet Spain's rules for invoicing software** (known as VERI\*FACTU), which need linked records of every invoice and a QR code on it. The [tax agency says](https://sede.agenciatributaria.gob.es/Sede/iva/sistemas-informaticos-facturacion-verifactu.html) businesses must use software that meets them before 6 October 2028, and there are large fines. Before then, plan to make your invoices another way.
- **France:** the government's list of [what an invoice must show](https://entreprendre.service-public.gouv.fr/vosdroits/F31808) includes the price of each item without tax, the tax rate on each line, your SIREN number, and, for a sole trader, the words "Entrepreneur individuel" or "EI". An invoice to a business also needs the date payment is due and the rate of your late payment penalties. If you do not charge VAT, it must say "TVA non applicable, art. 293 B du code général des impôts". Invoices between French businesses are becoming electronic: for small businesses from 1 September 2027. A PDF from this app will not do for those.
- **Germany:** [section 14 of the VAT Act](https://www.gesetze-im-internet.de/ustg_1980/__14.html) asks for the amount before tax for each tax rate, the rate and the tax, but not for a price without tax on each line. It does ask for the customer's full name and address. Invoices to other German businesses must now be e-invoices in a set format, which a PDF is not. Smaller businesses have until the end of 2027 to send them, and invoices to private customers are not covered.
- **Algeria:** [decree 05-468](https://www.commerce.gov.dz/fr/reglementation/recueil/conditions-et-modalites-d-etablissement-de-la-facture) asks for your commercial register number and your statistical identification number, prices without tax, and the total with all taxes **in figures and in words**. This app writes the total in figures only, so add the words yourself, for example in the note on the invoice. A consumer must be given an invoice if they ask for one.
- **United States:** there is no national sales tax, and each state has its own rules. Many want sales tax shown on its own line, apart from the price: [Washington](https://dor.wa.gov/forms-publications/publications-subject/tax-topics/sales-tax-not-listed-invoice) and [New York](https://www.tax.ny.gov/pdf/memos/sales/m79_15s.pdf) are two. So choose **Are before tax, which is added on top**, and check with your own state.

**Prices that include tax:** several of these countries ask for the price of each item without tax. Invoices from this app show that only when tax is added on top. When your prices include tax, each line shows the price with tax in it, and the amount before tax is given once, for the whole invoice. If your customers are businesses that claim the tax back, adding tax on top is the safer choice.

### If your shop is in Spain

When your time zone under **Settings**, **Shop** is in Spain, the app warns you under **Settings**, **Invoices** and each time you make an invoice. It goes by the time zone only, so shops elsewhere that use the Spanish wording are not warned. Nothing is blocked: tickets, quotes, bookings and Stripe bills are not part of this, and it is for you to decide, with your adviser, how to make your invoices.

### Everywhere

- **Deleting a ticket keeps its invoices,** because most places make you keep them for some years. When you no longer have to, delete the file with the repair's number from `invoices/` in your data folder.
- **If you go back to an old backup,** check the next number under **Settings**, **Invoices**, or you could use a number twice.
- **Languages:** an invoice is in your shop's language. It can show Latin, Greek, Cyrillic and Arabic letters. If you type anything else, such as Chinese, you are asked to write it another way.
- The PDF does not meet any e-invoicing standard, such as Factur-X or Peppol.
