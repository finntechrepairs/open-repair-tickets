# Privacy, security and backups

You run this app yourself, so you are responsible for the details it holds. This page tells you what they are. It is not legal advice.

## What is stored

Everything is in the data folder on your own hosting. Nothing is sent to the people who made this app, and it does not contact them.

| What | Where in the data folder | How long |
|---|---|---|
| Names, emails, phone numbers, device details, messages | `tickets/` | Until you delete the ticket |
| Photos and files | `files/` | Until you delete them or the ticket |
| What was asked for and paid | `payments/` | Until you delete the ticket |
| Invoices: names, addresses, email addresses and what was repaired | `invoices/` | Until you delete the file yourself, even after the ticket is deleted |
| Bookings: repair numbers and times, and what you blocked out | `bookings.json` | About 13 months after the booking |
| Your stock, and who changed it and for which repair number | `stock.json` | The last 20 changes to each item |
| Staff login names, and passwords in a form that cannot be read back | `users.json` | Until you remove the person |
| Settings, including your email password | `settings.json` | Until you change them |
| Stripe keys | `stripe.json` | Until you remove them |
| Counts of recent attempts, with visitors' addresses turned into codes | `limits/` | Up to about a day after they are needed |

Three cookies are used, and all are needed for the app to work. `ort_staff` keeps staff logged in, and `ort_known` remembers that a browser has logged in before. `ort_repair` lets a customer see their repair for an hour.

Photos keep any hidden details the phone saved in them, which can include where they were taken.

## Who else gets details

Only the services you switch on:

- **Your web host**, and whoever carries your email
- **Stripe**, if you take cards: the customer's name, email address, repair number and what the payment is for
- **Cloudflare**, if you use the spam check: the visitor's address and browser details

## Your part

- Tell customers what you keep and why, usually in a privacy policy. You can link to yours from every customer page.
- Delete details you no longer need. The app never deletes a ticket by itself.
- If a customer asks for their details to be deleted, archive the ticket and press **Delete for good**. Check your email inbox, your backups and Stripe too. You may have to keep some records, such as for tax. [Invoices the app made](invoices.md#good-to-know) are kept when a ticket is deleted.

## Backups

**The app does not make backups.** Copy the whole data folder somewhere safe and regularly, using your hosting control panel, an FTP program or your server's own backups. Its path is in `config.php`.

Treat the copy like cash. It holds your customers' details, your email password and your Stripe keys.

To restore, put the folder back and make sure `config.php` has its path. If the `repairs` folder is lost, follow [Moving to another host](install.md#moving-to-another-host).

## How it is protected

- The data folder must be outside your website, and can only be opened by the web server's own user.
- Passwords are stored as hashes. Two-step login is available, and each code works once.
- Logins end after two weeks away, and after three months in any case. Adding people, changing two-step login, Stripe keys and where emails go all need a password.
- Logins, repair lookups, uploads and requests are limited. After too many attempts the visitor has to wait.
- Customers need both the repair number and the email address. A wrong guess never says which part was wrong.
- Uploads are checked by what is in them, stored under made-up names, and never run.
- Pages only run their own scripts, cannot be framed by other sites, and refuse to work without https.
- Payment notices must carry Stripe's signature, and the app then checks with Stripe before marking anything as paid.

## What you should do

1. Use a long password that you use nowhere else, and turn on two-step login.
2. Keep PHP up to date, and install new versions of this app.
3. Give each person their own login, and remove it when they leave.
4. Use a limited Stripe key, never the full one.

No website is perfectly safe. If you think someone has got in, change your password, remove your Stripe keys in Stripe and in Settings, and change your email password. If customers' details may have been seen, check what the law where you live requires you to do.
