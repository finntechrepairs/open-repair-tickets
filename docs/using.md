# Using it

![A ticket open beside the board, showing the customer's approval and the details of the device](images/ticket.png)

## Tickets

Press **New ticket**, fill in what you know and press **Create ticket**. Only you decide what is required, so an empty one is fine. Leave the box ticked to email the customer their repair number.

If you switch on the [request form](customising.md#the-request-form), customers' requests appear as tickets by themselves.

### Moving a ticket on

Open the ticket and change the stage at the top. With a mouse you can also drag its card to another column. You are then asked whether to email the customer, and can add a note. **The customer sees that note either way**, on their page.

| Stage | What it is for |
|---|---|
| Received, Diagnosing | It has arrived, and you are finding the fault |
| Quote sent | The customer can approve or decline your price |
| Awaiting parts, In progress | You are repairing it |
| Ready | It can be collected or posted |
| Completed, Cancelled | Finished. Hidden until you press **Finished** |

You can [rename them](customising.md#names-of-the-stages).

### Labels on the cards

- **New from customer:** they have written, sent a photo or answered a quote since you last opened the ticket
- **Quote approved** or **Quote declined**
- **Due** and **Late:** from the date on the ticket
- **Paid**, **unpaid** and **refunded:** if you use card payments
- **Booked**, **Held** and **Needs a new time:** if you take [bookings](bookings.md)

## Quotes

1. Under **Parts and cost**, add your parts, labour and postage. Only you see these, unless you put them on a bill or an invoice.
2. Fill in **Price quoted to the customer** and press **Save amounts**.
3. Change the stage to **Quote sent** and press **Move and email them**.

The customer sees the price and two buttons. You are emailed their answer, and it shows on the ticket. If you change the price afterwards, their old answer is cleared and they are asked again.

An approval is a record of what they pressed and when. Whether that is enough for your terms is up to you.

## Messages

Under **Messages and history**, **Send to customer** emails them and shows the message on their page. **Save private note** keeps it to the shop. If an email fails, the history says so.

Customers can write back on their page, or reply to the email. Email replies go to your shop's inbox and do not appear on the ticket.

## Photos and files

You can add photos, PDFs, text and zip files. Customers never see the files you add. Customers can add up to 20 photos of their own to a repair.

## Archiving and deleting

**Archive** takes a ticket off the board and closes the customer's page for it. Press **Archived** at the top to find it again.

To delete a ticket with its messages and photos, archive it first, then press **Delete for good**. Only an owner can do this, and it cannot be undone.

## Extras

Three parts of the app are off until an owner ticks them under **Settings**, **Extras**. Switching one off again hides it and keeps what is in it.

### The dashboard

![The dashboard: how many repairs are open, which need attention, and the figures for each month](images/dashboard.png)

**Needs attention** lists open repairs that are waiting for you, urgent ones first:

- **New from customer:** they have written, sent a photo or answered a quote
- **Late:** the date on the ticket has passed
- **Quote approved, not started** and **Quote declined:** the customer has answered, and the ticket is still at the quote stage
- **Stuck:** it has been in the same stage for too long
- **Needs a new time:** the customer paid to book just after their time had gone to somebody else

If you take [bookings](bookings.md), the next few are listed above it under **Coming up**.

You choose how long is too long for each stage, under **Settings**, **Extras**. A new shop starts with 3 days for Received and Diagnosing, 5 for In progress, 7 for Quote sent, and 14 for Awaiting parts and Ready. Only moving a ticket to another stage starts the count again. A note does not.

**Month by month** is shown to owners only, for the last 12 months:

| Column | What it adds up |
|---|---|
| Completed | Repairs moved to Completed that month, if they are still there |
| Price | The quoted price on those tickets, before tax |
| Tax | The tax on those prices, if you [charge it](invoices.md#tax) |
| Costs | Their parts, labour and postage |
| Left over | Price less costs |
| Card payments | Payments through Stripe that month, less anything refunded since. Disputed payments are left out |

Before you rely on it:

- **It is a guide, not your accounts.** It goes by quotes, and knows nothing about rent or tools. For your tax, use the [list of invoices](invoices.md#the-list-of-invoices).
- If you charged something other than the quote, change the quoted price on the ticket.
- Don't add card payments to the price. They are usually for the same repairs.
- A ticket you delete for good leaves the figures too.

### Assigning repairs

Open a ticket and choose a person under the stage. Their name shows on the card, and you can show one person's repairs with the menu at the top of the board. The app does not tell them, and customers never see it.

If you remove somebody's login, their repairs keep their name until you choose someone else.

### Stock

Press **Stock**, then **Add an item**. Give it a name, what it costs you, how many you have, and how many are left when you want a warning.

On a ticket, under **Parts and cost**, search your stock and press an item. It goes on the ticket at its cost and comes off the shelf.

- **Not enough on the shelf?** The ticket takes what there is, and the part shows as Needed. When more arrive, press **Take the rest** on the ticket.
- **Taking a part off a ticket** asks whether to put it back in stock, or whether it was used or broken.
- **More have arrived** adds to the count. **I have counted them** corrects it. The last 20 changes to each item are listed, with who made them and for which ticket.
- Cancelling, archiving or deleting a ticket does not put its parts back. Take them off the ticket first if you still have them.

When an item drops to your warning level it is marked **Low**, and the shop gets one email. Untick **Email me when a part runs low** to stop the emails.

**Repair types** are lists of parts that go together, such as a screen and its adhesive. Add the repair type to a ticket and all its parts go on at once.

The list holds up to 2,000 items.

## Logins

Under **Settings**, **Logins**, an owner can add other people. You are asked for your own password when you do.

| | Staff | Owner |
|---|---|---|
| Tickets, messages, files | Yes | Yes |
| Ask for card payments and cancel them | Yes | Yes |
| Stock: add, count and use | Yes | Yes |
| The calendar: book, move, cancel, block out time | Yes | Yes |
| Make, cancel and email invoices, and mark them as paid | Yes | Yes |
| Month by month figures, the list of invoices, deleting stock items | No | Yes |
| Settings, Stripe keys, logins, deleting for good | No | Yes |

Give each person their own login. The history shows who did what, and you can remove one person without changing anyone else's password.

**Two-step login** asks for a code from an app on your phone as well as your password. It is worth setting up, because this page is open to the internet and holds your customers' details.

If you can't log in, press **Can't log in?** on the login page and follow the steps.

## On a phone

Everything works in a phone's browser. Add the ticket board to your home screen from the browser's menu to open it like an app.
