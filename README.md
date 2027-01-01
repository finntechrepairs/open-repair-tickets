# Open Repair Tickets

A free ticket system for people who repair phones, graphics cards, consoles, computers and other devices. It runs on your own website, so there is no subscription and nobody else holds your customers' details.

![The ticket board, with repairs in columns from Received to Ready](docs/images/board.png)

## What it does

**For you**

- A board and a list of every repair, with search, due dates and priorities
- Parts, labour and postage on each ticket, with what is left over from your quote
- Photos and files, private notes and a full history
- Emails to the customer when you change the stage, send a quote or write to them
- Your own currency, from a list of 22: pounds, euros, dollars and more
- In English, Spanish, French, German or Arabic, for you and your customers
- Logins for staff, with optional two-step login

**For your customers**

- A page where they enter their repair number and email address to see how it is going
- Messages, photos, and buttons to approve or decline your quote
- An optional form to request a repair, and to choose a time if you take bookings

**Card payments, if you want them**

- Connect your own [Stripe](https://stripe.com) account to send a fixed fee or a bill
- Customers pay on Stripe's page, and the ticket changes to Paid by itself
- Leave it off and everything else works the same
- PayPal and others are not built in. There is a [guide to taking them, or adding one to your own copy](docs/other-payments.md)

![Three phone screens: a customer's repair with a quote to approve, the request form, and moving a ticket to a new stage](docs/images/phones.png)

## More you can switch on

Each of these is off until you switch it on in Settings, so a new shop starts simple.

### Bookings

Customers choose a time on the request form or on their repair page. Time to clear up is kept free after each booking, and you get a calendar of the week. If you take cards, customers can pay your fee to book: their time is held for 30 minutes while they pay. See [Bookings](docs/bookings.md).

![The calendar: a week of bookings, each with its clearing up time, and an afternoon blocked out](docs/images/calendar.png)

![Three phone screens: choosing a time with the fee shown, the time held until it is paid, and the booking confirmed](docs/images/booking-phones.png)

### Dashboard, people and stock

A dashboard of what needs attention, with warnings for repairs that are stuck in one stage, and what each month came to. Assign repairs to people. Keep count of your parts, with a warning when one runs low. See [Extras](docs/using.md#extras).

![The dashboard: how many repairs are open, which need attention, and the figures for each month](docs/images/dashboard.png)

### Tax and PDF invoices

Enter your own tax rates, in your prices or added on top. Make numbered PDF invoices and credit notes in all five languages, and download a spreadsheet for your accounts. See [Tax and invoices](docs/invoices.md).

<img src="docs/images/invoice.png" width="560" alt="An invoice with two taxed lines, one line without tax, the totals, and how to pay">

## What it costs

Nothing. There is no paid version. You need a website to put it on, and if you choose to take cards, Stripe charges its own [fee on each payment](https://stripe.com/pricing).

## What you need

- A website with **https** and **PHP 8.1 or newer**. Most shared hosting has both.
- The PHP extensions `mbstring`, `fileinfo`, `openssl` and `curl`, which are usually on already. `gd` is optional and makes small previews of photos.

There is no database to set up, and nothing else to install.

## Start here

1. [Download the latest version](https://github.com/finntechrepairs/open-repair-tickets/archive/refs/heads/main.zip) and unzip it.
2. In the `repairs` folder, copy `config.sample.php` to `config.php`. Open it and make up a setup code.
3. Upload the `repairs` folder to your website.
4. Open `https://your-website/repairs/setup/` and fill in the form.

The [install guide](docs/install.md) goes through each step.

## Guides

| Guide | What is in it |
|---|---|
| [Installing](docs/install.md) | Shared hosting, your own server, moving, updating |
| [Using it](docs/using.md) | Tickets, quotes, messages, the dashboard, stock, staff logins |
| [Email](docs/email.md) | Getting emails to arrive |
| [Tax and invoices](docs/invoices.md) | Your tax rates, PDF invoices, credit notes, the spreadsheet |
| [Bookings](docs/bookings.md) | Opening hours, the calendar, a fee up front |
| [Card payments](docs/stripe.md) | Connecting Stripe, testing, refunds |
| [PayPal and other ways to pay](docs/other-payments.md) | Taking them without code, and a prompt for adding one to your own copy |
| [Making it yours](docs/customising.md) | Colours, stage names, the request form, changing the code |
| [Privacy, security and backups](docs/privacy-and-security.md) | What is stored, what you are responsible for |
| [Fixing problems](docs/troubleshooting.md) | What to try first |

## Good to know

- It is made for one shop. In testing the board opened quickly with 2,000 tickets.
- **In Spain,** it does not meet the rules for invoicing software (VERI\*FACTU), and warns shops there. See [the rules in six countries](docs/invoices.md#the-rules-in-six-countries).
- It does not know tax rates or rules. You enter your own rates, and should [check its invoices fit the law where you are](docs/invoices.md).
- It comes in English, Spanish, French, German and Arabic. Only the English was written by a person: the other four are machine translations that no native speaker has checked yet, so [corrections are welcome](docs/customising.md#language). The guides are in English.
- Take regular backups. They are yours to make: [how to back up](docs/privacy-and-security.md#backups).

## Helping out

Bug reports, ideas and changes are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md). If you find a security problem, please follow [SECURITY.md](SECURITY.md) instead of opening an issue.

## Licence

[MIT](LICENSE). Use it, change it and share it for free, including in a business. It comes with no warranty. The fonts in `repairs/lib/fonts` are Noto Sans, under the [SIL Open Font License](repairs/lib/fonts/OFL.txt).

## Credits

Created by [FinnTechRepairs](https://finntechrepairs.co.uk), from the ticket system used in the shop.
