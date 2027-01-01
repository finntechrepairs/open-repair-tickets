# Contributing

Thank you. Bug reports, ideas and changes from other repairers are welcome.

## Reporting a problem

Open an issue and say what you did, what happened, and your PHP version. Never include customers' details, passwords, keys or your data folder. For security problems, follow [SECURITY.md](SECURITY.md).

## Trying it on your own computer

You need PHP 8.1 or newer.

```bash
cd repairs
cp config.sample.php config.php     # put in a setup code
php -S localhost:8000
```

Then open `http://localhost:8000/setup/`. https is not needed on `localhost`.

## How it fits together

| | |
|---|---|
| `index.php`, `request/`, `pay/` | What customers use |
| `staff/`, `setup/` | What the shop uses |
| `lib/boot.php` | Loaded first by every page: settings, money, input and output |
| `lib/files.php`, `lib/tickets.php` | Reading and writing the data folder |
| `lib/guard.php` | Limits, spam check, logins |
| `lib/pay.php` | Everything to do with Stripe |
| `lib/tax.php`, `lib/invoices.php` | Tax, and the app's own invoices |
| `lib/book.php` | Opening hours, free times, held times, and the emails about them |
| `lib/pdf.php`, `lib/fonts/` | Writes PDF files, including Arabic |
| `lib/stock.php`, `lib/dash.php` | Stock, and what the dashboard adds up |
| `assets/common.js` | Helpers every page uses |
| `assets/times.js` | Choosing a time, in the shop's time zone |
| `assets/lang/` | The wording in each language other than English |

Some rules keep it safe and simple:

- **No other libraries and no build step.** Anyone should be able to edit a file and see the change.
- **Money is a whole number** of pennies or cents, never a decimal. Tax rates are whole thousandths of a percent.
- **The server decides what something costs.** The browser does the same sums to show them, and sends the total it showed. If they differ, nothing is made.
- **An invoice never changes.** It keeps a copy of everything printed on it. Add to that copy; do not read Settings when drawing one.
- **Change data only inside `Tickets::change()` or `Files::change()`.** They stop two people overwriting each other. When a change touches both a ticket and the stock, use `change_with_stock()`, which puts the stock back if the ticket cannot be saved.
- **Give out times only inside `Bookings::take()`.** It looks for a free time and takes it in one step, so nobody can get in between. Anything that runs out is checked against the clock when it is read, as nothing runs in the background.
- **Customers see only what `Tickets::forCustomer()` lists.** A new field stays private until it is added there.
- **Add text to pages with `h()`**, which never treats it as HTML.
- **Wrap wording in `tr("...")`**, in PHP and in JavaScript, so that it can be translated. Write a whole sentence with `{0}`, `{1}` where a name or number goes, such as `tr("Moved to {0}", stage)`. Do not join pieces of a sentence together, because other languages order them differently. Then add the new wording to each file in `assets/lang/`. `python3 tests/test_languages.py` lists anything missing.
- **Never put a key or password in a reply, a log or an error message.**
- **Write for busy people.** Short, plain words, and errors that say what to do next.

## Tests

You need Python 3 and `openssl`. No accounts are used: Stripe, Turnstile and the mail server are stand-ins.

```bash
tests/run.sh                 # the server
tests/run.sh extras          # the dashboard, people and stock
tests/run.sh money           # tax and invoices
tests/run.sh bookings        # times, held times and fees up front
tests/run.sh attacks         # attacks from the security reviews
tests/run.sh browser         # a real browser (pip install playwright, then playwright install chromium)
python3 tests/test_languages.py   # the language files (no server needed)
ORT_PHP=8.1 tests/run.sh     # Apache with that PHP version (needs Docker)
```

Please add a test for what you change, and run them before sending a pull request. The code is formatted with Prettier (and its `@prettier/plugin-php`), and the tests with Black. The settings are in `.prettierrc.json` and `pyproject.toml`.

By contributing you agree that your work is shared under the [MIT licence](LICENSE).
