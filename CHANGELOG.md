# Changes

## 1.4.1

- **Shops in Spain are warned** that the app does not meet Spain's rules for invoicing software (VERI\*FACTU), under **Settings**, **Invoices** and when making an invoice. It goes by the shop's time zone, and nothing is blocked.
- A new guide, [PayPal and other ways to pay](docs/other-payments.md), with a prompt for adding another payment method to your own copy.
- The invoices guide now lists [what six countries ask an invoice to show](docs/invoices.md#the-rules-in-six-countries).

## 1.4.0

**Bookings.** Off until an owner switches them on under **Settings**, **Bookings**, so nothing changes when you update. The new guide is [Bookings](docs/bookings.md).

- **Customers choose a time** on the request form or on their own repair page, and can move or cancel it up to the notice you set. They get an email with a file for their calendar.
- **Time to clear up** is kept free after every booking, so you can clean up and write down the parts you used.
- **Your fee up front:** if you use Stripe, customers can be asked to pay your fee to book. Their time is held for 30 minutes while they pay, then others can have it.
- **A calendar** of each week for you and your staff. Book somebody in, move or cancel a booking, and block out time.
- The dashboard lists the next few bookings under **Coming up**.

The app never refunds a fee by itself, and the law may limit what you can keep when somebody cancels. See [Can you keep the fee if they cancel?](docs/bookings.md#can-you-keep-the-fee-if-they-cancel)

Updating: upload the new `repairs` folder as usual.

If you change the code: there is one new file in `lib/`, `book.php`, and two in `assets/`, `times.js` and `calendar.js`.

## 1.3.0

**Tax and invoices.** Both are off until an owner switches them on under **Settings**, **Invoices**, so nothing changes when you update. The new guide is [Tax and invoices](docs/invoices.md).

- **Tax:** enter your own rates, such as VAT, GST, or a state and a county tax. Choose whether your prices include tax or have it added on top. It is worked out on quotes, your fee, bills and invoices, and customers always see the whole price.
- **PDF invoices** for repairs that are not billed through Stripe, in all five languages. They have numbers without gaps, can be emailed or downloaded by the customer, and can be marked as paid. An invoice cannot be changed: cancelling one makes a credit note.
- **A list of invoices** for owners, with totals for each month and a spreadsheet (CSV) for your accounts. It includes Stripe invoices.
- The dashboard's **Price** is now before tax, with tax beside it.
- Bills can start from the quoted price with one press.

The app does not know tax rates or rules. Check its invoices with your accountant before you rely on them.

**Moved:** the days to pay and the text at the bottom of invoices are now under **Settings**, **Invoices**. What you had there is kept.

Updating: upload the new `repairs` folder as usual.

If you change the code: there are new files in `lib/` (`tax.php`, `invoices.php`, `pdf.php` and the fonts) and one in `assets/`, `invoices.js`.

## 1.2.0

Three new extras for busier shops. **All are off until an owner switches them on** under **Settings**, **Extras**, so nothing changes when you update.

- **Dashboard:** open repairs, a list of the ones that need attention, and what each of the last 12 months came to. A repair is called stuck when it has been in one stage for longer than you allow, and you set the days for each stage. Only owners see the money.
- **Assign repairs to people:** choose who is doing each repair, and show one person's repairs on the board.
- **Stock:** a count of your parts. Adding one to a ticket takes it off the shelf, and you are warned, by email too if you like, when one runs low. **Repair types** put a whole list of parts on a ticket at once.

The figures are a guide and do not work out tax. See [Extras](docs/using.md#extras) for exactly what they add up.

Existing tickets work as they are. Updating: upload the new `repairs` folder as usual.

If you change the code: there are two new files in `lib/`, `stock.php` and `dash.php`, and one in `assets/`, `shop.js`.

## 1.1.2

- The second way to get a repair back now starts as **Send it back to me**. It used to say "Post it back to me", which is British wording that was not clear elsewhere. The note under the value box on the request form says "send it back" too.
- A shop that has never edited this list gets the new wording straight away if it is in English. Shops in other languages, and shops that have edited the list, keep what they have: change it under **Settings**, **Shop**, **Your lists**.
- Fixed: the lines a new bill starts with (Labour, Return postage, Repair, and the fee already paid) stayed in English in the other four languages.

## 1.1.1

- Added the **Algerian dinar** (DZD) to the currencies, which makes 22. Amounts show as `DZD 1,500`. The smallest card payment in dinars is DZD 200.
- Stripe does not open accounts for businesses in Algeria (as of December 2026), so a shop there can use the dinar for quotes, bills and emails, but cannot take card payments through the app.

## 1.1.0

The app now comes in **Spanish, French, German and Arabic** as well as English.

- Choose the language at the top of the setup page, or under **Settings**, **Shop**, **Language**. It covers your pages, your customers' pages, emails and error messages.
- Arabic pages read right to left.
- Stage names and your other lists follow the language, unless you have edited them.
- The four new languages are machine translations that no native speaker has checked yet. Corrections are welcome: each language is one file in `assets/lang/`. See [Language](docs/customising.md#language).
- To add a language of your own, copy one of those files and translate it. No other change is needed.

Also fixed: an unclear "something went wrong" message if a login was removed at the very moment it was being used to log in.

If you change the code: wording is now wrapped in `tr("...")`, with `{0}` where a name or number goes.

Updating from 1.0: upload the new `repairs` folder as usual. Your shop stays in English until you change it.

## 1.0.4

- The setup page no longer starts on British pounds. You now choose your currency, so a shop cannot end up in pounds by leaving the box alone.
- The currency list shows each currency's symbol and is in alphabetical order.
- The guides now say where the currency is chosen and changed: **Settings**, **Shop**, **Currency**.

## 1.0.3

Fixes from an independent review. None was rated critical or high. **Please update.** Customers who have a repair open in their browser will need to enter their repair number again, once.

Limits that could be got around, or used against you:

- With **Is your website behind Cloudflare?** set to Yes, anybody who reached your server directly could claim to be a new visitor each time, and so never reach a limit. Cloudflare's word is now taken only from Cloudflare's own addresses.
- On some servers every IPv4 visitor was counted as one person, so one visitor's wrong guesses could lock everybody out for a while.
- A stranger who knew a repair number could stop its owner opening it, by guessing 20 times an hour. Guesses are now counted for each place they come from.
- Junk requests could use up the day's shared allowance for photos, or hold the "forgotten password" reset shut. Only real photos count now, one place can send 60 a day, and the reset is limited for each visitor only. The reset code must now be at least 16 characters.
- The setup code could be guessed without limit. It is now 30 wrong codes an hour.
- Twenty photos for each repair was the limit, but several sent at the same moment could pass it.

Logins and visits that stayed open when they should have ended:

- A login that was being checked at the moment its password was changed, or its login removed, could stay logged in.
- A browser that had once logged in kept its pass around the limit on guesses after the password changed.
- **Close** on the customer page only forgot the visit in that browser. A copy of the cookie kept working for up to an hour. Close now ends every copy, and the page only says it is closed once the server has closed it.

Smaller things:

- A password with a certain unusable character gave a different error for a real login name than for a made-up one.
- The setup page showed where your website is on the server before the setup code was given. The **Data folder** box is now empty, and can stay empty.
- Settings now warns you if the request form is on without the spam check.
- A badly formed web address after `#` on the staff board could stop the board from refreshing itself.

## 1.0.2

Security fixes from a second review. **Please update.**

- A specially written email address on the request form could pass commands to your email server. Only plain addresses are accepted now.
- Somebody at an unlocked computer could send your saved email password to their own server, swap in their own Stripe key so that customers paid them, or change where your emails link to. These changes now ask for your password.
- A stranger could stop you logging in by guessing at your login name 100 times an hour. A browser you have logged in from before is no longer affected.
- Photos are now opened one at a time, and not at all above 40 megapixels, so several large ones cannot use up the server's memory.

## 1.0.1

Security fixes. **Please update.** Upload the new `repairs` folder over the old one; your tickets and settings stay as they are.

- Turning on two-step login, or adding somebody who can log in, now asks for your password. Before, a person at an unlocked computer could do either and keep their way in.
- Six-digit codes can be guessed only ten times an hour, even from many places at once.
- A removed login can no longer come back by changing its password at the same moment.
- Logins end after three months, even if used every day.
- On PHP 8.4 and newer, login names could be found by timing the answers.
- Junk that fails the spam check no longer uses up the daily limit on repair requests, which could close the form to everyone.
- Very large requests, floods from many addresses, and endless messages or photos are turned away sooner.
- The app notices if somebody tampers with the connection to your email server before it is encrypted.

## 1.0.0

The first public version.

- Ticket board and list, parts and costs, files, messages and history
- Customer page with quotes, messages and photos
- Optional request form and spam check
- Optional card payments through Stripe
- Staff logins with optional two-step login

Tested on PHP 8.1, 8.3 and 8.5 with Apache, and on nginx with PHP 8.5.
