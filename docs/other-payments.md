# PayPal and other ways to pay

Card payments through [Stripe](stripe.md) are the only kind built in. This page shows two ways to take payments through PayPal or anything else:

1. **Without changing anything:** tell customers how to pay, and mark the invoice as paid yourself.
2. **By adding it to your own copy,** with the help of an AI coding assistant. The prompt to give it is below.

The second way is not built in for a reason. Every payment company works differently and changes often, and code that moves money has to be tested against a real account with that company. Only somebody who has one can do that.

## 1. Without changing anything

This works today, for PayPal, a bank app, or anything else:

1. Switch on **Make PDF invoices** under **Settings**, **Invoices**. See [Tax and invoices](invoices.md#your-own-invoices).
2. Under **How to pay you**, write how, such as your PayPal address or payment link. It is printed on every invoice that has not been paid.
3. Make the invoice on the ticket. The customer gets it by email and on their repair page.
4. When the money arrives, press **Mark as paid** and choose **Another way**.

Nothing is checked for you: you look at your PayPal account and press the button. For most small shops that is enough.

## 2. Adding it to your own copy

This makes the ticket change to **Paid** by itself, as it does with Stripe. It is a real piece of programming. An AI coding assistant can do most of it, but you are the one who has to test it and who answers for it.

### Before you start

- **A copy of your website's files and your data folder.** See [Backups](privacy-and-security.md#backups).
- **A test copy of the app.** Never try this on the site your customers use. [CONTRIBUTING.md](../CONTRIBUTING.md) shows how to run a copy on your own computer. Payment companies send their notices over the internet, so to test those you need the test copy on a web address with https, such as a subdomain of your site.
- **A business account with the payment company, and its test mode.** PayPal calls this a sandbox. You make test keys in its developer pages.
- **An AI coding assistant that can read and change files,** and Git, so that you can see and undo every change.
- **Time to test.** Plan for an afternoon at least.

### Steps

1. Download the code, or fork it on GitHub, and open the folder in your coding assistant.
2. Paste the prompt below. Fill in the two gaps at the top first.
3. Answer its questions. **Never paste a live key, a password or anything from your data folder into a chat.** Keys are typed into the app's own Settings page.
4. Read what it changed. Ask it to explain anything you don't follow.
5. Run the tests it wrote, and the ones that were there: `tests/run.sh`, then `extras`, `money`, `bookings` and `attacks`. All must pass.
6. Put the result on your test copy and go through the list under [Test it yourself](#test-it-yourself) with test keys and test money.
7. Only then copy it to your real site. Start with one small real payment of your own, and refund it.

### The prompt

Copy all of it.

```text
You are working in a copy of Open Repair Tickets, a ticket system for repair
shops written in plain PHP 8.1+ with no libraries, no build step and no
database. I run a repair shop and want to add a payment method to my own copy.

Payment method to add: [for example PayPal]
My country and currency: [for example United Kingdom, GBP]

Before writing any code:

1. Read CONTRIBUTING.md and SECURITY.md in full, then repairs/lib/pay.php,
   repairs/pay/index.php, repairs/pay/webhook.php, repairs/assets/payments.js,
   the "pay_" actions and save_settings() in repairs/lib/staff-api.php, the
   Payments page in repairs/assets/settings.js, and tests/fakes.py with the
   payment checks in tests/test_server.py. The Stripe code is the model for
   how a payment method behaves here.
2. Read the payment company's current official documentation for creating a
   payment request or order, being told when it is paid (webhooks), checking
   that a notice is genuine, reading a payment's state back, cancelling an
   unpaid request, refunds and disputes, and its test mode. Do not rely on
   what you remember about its API. Tell me which pages you used.
3. Ask me anything you need to know, then show me a plan and wait for my
   answer. Say plainly if this payment method cannot meet one of the rules
   below.

Rules. They are what keeps the existing Stripe code safe, and the new code
must keep every one:

- Use only PHP's curl extension and the helpers already in the app. Add no
  library and no build step.
- Add the new method beside Stripe in its own file under repairs/lib/. Do not
  change how Stripe payments work. A shop must be able to use either, both or
  neither, and everything must work as before while the new one is off.
- Card or account details never reach this server. The customer pays on the
  payment company's own page and comes back.
- The payment company is the only authority on what has been paid. Never mark
  anything paid because a browser came back from a payment page or said so.
  Mark it paid only after this server has read the state back from the
  company's API, and check that the amount, the currency and test or live
  mode are exactly what was asked for.
- Check that every notice (webhook) is genuine in the way the company's
  documentation says, and refuse it if the check fails. After a genuine
  notice, still read the state back from the API before changing anything.
- Notices arrive twice, late and out of order. Handling one twice must change
  nothing and send no second email.
- Making a payment request must be safe to repeat: a double press or a lost
  answer must never make two. Use the company's own way of making a request
  repeatable if it has one, as the Stripe code does with its keys.
- If a notice never arrives, the payment must still be found. Follow the
  existing sweep and "Check" button.
- Money is a whole number of pennies or cents, never a decimal. The server
  works out every amount. The browser sends the total it showed, and the
  server refuses if they differ (see check_total()).
- Keep test and live apart, with separate keys, as Stripe does. In test mode
  emails go to the shop and not to the customer.
- Keys are saved only from the Settings page, by an owner who has typed their
  password. Never show a saved key again, and never put one in a reply, a
  log, an error message, a test or the repository. Use the least powerful
  kind of key the company offers.
- Change saved data only inside Files::change() or Files::locked(). Locks are
  not re-entrant, so never take the same lock twice.
- Every request that changes something is a POST with the X-ORT header, as
  the existing ones are. Staff may ask for and cancel payments. Only owners
  may change keys and settings.
- Customers see only what Payments::forCustomer() and Tickets::forCustomer()
  list. Keep anything new private unless a customer needs it.
- Keep the limits on repeated attempts, the spam check and the security
  headers. If the Content-Security-Policy in repairs/lib/boot.php must
  change, make the smallest change, tell me what and why, and never allow
  scripts from another website on the staff pages.
- Tax: use Tax::work(). A payment keeps the tax it was made with.
- Refunds and disputes are made in the payment company's own dashboard. The
  app only shows them, as it does for Stripe.
- If the shop uses bookings with a fee up front, read repairs/lib/book.php.
  Ask me whether the new method should be offered there. If yes, a fee that
  is paid must go through book_settle() exactly as a Stripe fee does.
- Wrap all wording in tr(), in whole sentences, and add it to every file in
  repairs/assets/lang/. Run python3 tests/test_languages.py.
- Add text to pages with h(), never as HTML.
- Match the formatting: Prettier for PHP, JavaScript and CSS, Black for the
  tests.

Tests. Add a stand-in for the payment company to tests/fakes.py that is
strict about what the real one is strict about, and a test file that covers
at least: a payment from start to paid; a wrong amount, wrong currency and
wrong mode; a forged notice, a changed notice, a repeated notice and one that
never comes; a double press; the company not answering, and answering after
the change was made; cancelling; a refund; a customer who is not logged in, a
staff login and an owner login; and that no key appears in any page, reply,
log or email. Run every existing suite (tests/run.sh with no name, then
extras, money, bookings and attacks) and show me the results. Do not weaken
or delete an existing test to make it pass.

When you have finished, give me:
- a list of every file you added or changed, and why;
- anything you could not test without a real account;
- the exact steps for me to test it with test keys, and what I should see;
- what to add to my privacy policy about what is sent to the payment company;
- a short guide for docs/, written like docs/stripe.md.

Work in small steps and stop to ask me when something is unclear. Do not
guess how the payment company behaves.
```

### Test it yourself

With test keys, on your test copy, check each of these with your own eyes:

- A payment from a ticket: the customer's email, paying, and the ticket changing to **Paid**.
- Pay, then close the browser before it returns to your site. The ticket must still change to Paid.
- Open the "you have paid" return address by hand without paying. Nothing must change.
- Cancel a request, then try its link.
- Press the button twice quickly. There must be one request.
- Refund a test payment in the payment company's dashboard. The ticket must show it.
- Your Stripe payments, if you use them, still work.
- Log in as staff, not as an owner. The keys must not be shown or changeable.
- Search your data folder and your web server's log for part of your test key. Apart from the one file where the key is kept, it must not be there.

### Afterwards

- **You now run your own version.** Updates to Open Repair Tickets will not have your changes. Keep yours in Git and bring each new version into it, then test payments again.
- **Update your privacy policy.** Customers' names, email addresses and what they paid for now go to another company.
- **Ask somebody who knows PHP to read the code** before you trust it with real money, if you can.
- If it works well, you are welcome to [share it](../CONTRIBUTING.md).

The people who make Open Repair Tickets have not tested what an assistant writes for you, and cannot say it is safe. See the [licence](../LICENSE): the app comes with no warranty.
