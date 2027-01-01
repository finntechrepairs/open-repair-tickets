# Making it yours

Most things can be changed in **Settings**, without touching any code.

## Name, colours and look

Under **Settings**, **Shop** you can set your shop name, a dark or light theme and an accent colour. Text on the accent colour turns black or white by itself so it stays readable. Your shop name on customer pages links to your website, and you can add a link to your privacy policy.

## Language

The app comes in English, Spanish, French, German and Arabic. You choose one at the top of the setup page, which starts in your browser's language if the app has it. To change it later, go to **Settings**, **Shop**, **Language**.

The language is for the whole shop: your pages, your customers' pages, the emails they get and error messages. Arabic pages read right to left.

Things to know:

- **The translations have not been checked by native speakers.** The English wording was written by a person. The Spanish, French, German and Arabic were translated by machine. Please read your customer emails once before relying on them, and send corrections as a pull request or an issue on GitHub.
- Stage names, kinds of device, ways to get it back and the fee's name are your own lists. They start in your language. If you change the language later, any list you have not edited changes with it, and any you have edited stays as you wrote it.
- Messages and history already on a ticket stay in the language they were written in.
- Amounts are written the same way in every language, such as 1,250.50.
- The guides are in English only.

### Correcting or adding a language

Each language is one file in `repairs/assets/lang/`, named with its language code, such as `es.js`. English is built into the code and has no file.

To correct a translation, open the file in a text editor. Each line has the English wording on the left and the translation on the right. Change the right-hand side and save.

To add a language:

1. Copy `es.js` to a new file named with the [code of your language](https://en.wikipedia.org/wiki/List_of_ISO_639_language_codes), such as `it.js` for Italian.
2. Change `"@name"` near the top to the language's own name, such as `"Italiano"`. For a language written right to left, add the line `"@dir": "rtl",` under it, as `ar.js` has.
3. Translate the right-hand side of every line. Leave the left-hand side alone.
4. Keep `{0}`, `{1}` and so on: they are where a name, number or date goes. You can move them within the sentence.
5. Keep file names and product names as they are, such as `config.php`, Stripe and SMTP.

The new language then appears on the setup page and in Settings. If you have Python, `python3 tests/test_languages.py` checks that a file is complete and that no placeholder was lost.

## Currency

You choose your currency on the setup page. To change it, go to **Settings**, **Shop**, **Currency**. It is used for quotes, parts, bills and emails, on your pages and the customer's.

The list has 22 currencies: British pound, euro, US, Canadian, Australian, New Zealand, Singapore and Hong Kong dollars, Swiss franc, Swedish krona, Norwegian krone, Danish krone, Polish zloty, Czech koruna, Romanian leu, Mexican peso, Brazilian real, South African rand, Malaysian ringgit, UAE dirham, Indian rupee and Algerian dinar.

Four things to know:

- Changing the currency changes the symbol, not the numbers. A quote of 150 stays 150.
- A card payment you have already asked for keeps the currency it was asked in.
- A currency being on the list does not mean you can take card payments in your country. Stripe only opens accounts for businesses in [the countries it lists](https://stripe.com/global). In December 2026 that list did not include Algeria, for example, so a shop there can use the dinar for quotes, bills and emails, but not the card payments.
- Currencies with no smaller unit, such as the Japanese yen, are not supported yet. To add another currency that has one, see [Changing the code](#changing-the-code), and if you take card payments check that [Stripe supports it](https://docs.stripe.com/currencies) and what its smallest payment is.

## Repair numbers

Choose 2 to 6 letters or numbers for the start, such as `FIX` for `FIX-7K2M9Q`. The rest is random, so nobody can work out other customers' numbers or how many repairs you do. Letters and numbers that look alike are left out. Existing tickets keep their numbers.

## Names of the stages

You can rename all eight, for example "Awaiting parts" to "Parts on order". Customers see the names too. The app still treats them by position:

- the third one is where customers can answer a quote
- the last two count as finished

## Your lists

Edit the kinds of device and the ways an item goes back to the customer, one on each line. They appear on tickets and on the request form.

## The request form

Under **Settings**, **Customers**, tick **Let customers request a repair online**. The form is at `/repairs/request/`. Use the text above the form to say what you repair, how long it takes and any fee.

The form has some protection against spam built in: a hidden box, a minimum time to fill it in, and limits of 5 requests an hour from one place and 100 a day in total. If you put the form on a busy site, add the spam check below as well.

It can also let customers [choose a time](bookings.md).

## The spam check

[Cloudflare Turnstile](https://developers.cloudflare.com/turnstile/) checks that a person is there, usually without puzzles. It has a free plan, and your website does not need to use Cloudflare.

1. In your Cloudflare account, open **Turnstile** and add a widget for your website's address.
2. Copy the site key and the secret key into **Settings**, **Customers**, **Spam check**.
3. Open your customer page in a private window and check you can still get in.

It is then used on the request form and when customers open a repair. If you use it, mention it in your privacy policy.

## Is your site behind Cloudflare?

If your website's DNS in Cloudflare shows an orange cloud, set **Is your website behind Cloudflare?** to Yes. Without this, the limits on repeated attempts treat all your visitors as one person, and a busy day could lock customers out.

Only choose Yes if it is true. With Yes, the app believes Cloudflare about who each visitor is, and only when the request really came from one of Cloudflare's own addresses (or from a proxy on your own server, such as a Cloudflare tunnel). The list of Cloudflare's addresses is in `lib/guard.php`; Cloudflare publishes it at <https://www.cloudflare.com/ips/> and last changed it in 2023.

If your server runs its own proxy in front of PHP (for example nginx passing requests to Apache), also make sure the server only accepts visitors that come through Cloudflare. Your host can tell you how. Otherwise somebody who finds your server's own address could get around the limits.

## Changing the code

You are welcome to. It is plain PHP, JavaScript and CSS with no build step, so you can edit a file and reload the page.

| To change | Look in |
|---|---|
| What emails say | `lib/mail.php`, and the end of `lib/pay.php` for payment emails |
| Colours and layout | `assets/style.css` |
| The ticket board | `assets/staff.js` and `lib/staff-api.php` |
| Tax and invoices | `assets/invoices.js`, `lib/tax.php`, and `lib/invoices.php`, where `invoice_pdf()` is what an invoice looks like |
| The dashboard and stock | `assets/shop.js`, `lib/dash.php` and `lib/stock.php` |
| The customer page | `assets/customer.js` and `index.php` |
| The request form | `assets/request.js` and `request/index.php` |
| Currencies | `ORT_CURRENCIES` near the top of `lib/boot.php` (symbol, and the smallest card payment in pennies or cents), and the names in `assets/setup.js` |
| Wording in another language | `assets/lang/`, one file for each language |

Two things to know:

- Updating replaces the files you changed. Keep a copy, or use Git.
- Browsers remember scripts and styles between visits. After changing one, raise `ORT_VERSION` in `lib/boot.php` so everyone gets the new one.

[CONTRIBUTING.md](../CONTRIBUTING.md) explains how the code fits together and how to run the tests.
