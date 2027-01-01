# Fixing problems

## Setting up

**"This page needs https"**
Open the page with `https://`. If that does not work, turn on SSL for your website in your hosting control panel.

**The setup page shows code, or downloads a file**
PHP is not running for that folder. Check that PHP is turned on for the website. On your own nginx server, check the [settings in the install guide](install.md#your-own-server).

**"The folder could not be made" or "cannot be written to"**
Create the folder yourself in your host's file manager and try again. On your own server, give it to the web server's user, usually with `chown www-data:www-data`.

**"That folder is inside your website"**
Choose a folder beside `public_html`, not in it.

**"The data folder is not where it should be"**
`config.php` has a path that is wrong or that the web server cannot open. Correct it, or [reconnect to the folder](install.md#moving-to-another-host).

## Logging in

**I forgot my password, or lost the phone with my codes**
If you are the owner, press **Can't log in?** on the login page. You will need to put a small file in the data folder, which proves the website is yours. If you are staff, ask the owner to remove your login and make a new one.

**"Too many attempts"**
Wait 15 minutes and try again. If this happens to several people at once and your website uses Cloudflare, see [Is your site behind Cloudflare?](customising.md#is-your-site-behind-cloudflare)

## Emails

**They do not arrive**
See [Email](email.md). The reason for the last failure is at the top of **Settings**, **Email**.

**Links in emails go to the wrong address**
Correct it under **Settings**, **Customers**, **Web address**.

## Bookings

**Customers are offered no times**
Check that the days are filled in under **Settings**, **Bookings**, **When you are open**, that no holiday covers them, and that a booking fits between opening and closing. A long notice also hides the nearest days.

**The times are wrong by an hour or more**
Correct your time zone under **Settings**, **Shop**.

**Nobody is asked for the fee**
It is only asked for when Stripe is live, a fee is set under **Settings**, **Payments**, and the customer has not paid it for that repair already.

## Photos

**"That file is too big"**
Your server's limit may be lower than the app's 30 MB. In your hosting control panel's PHP options, raise `upload_max_filesize` and `post_max_size`. On your own server, change them in `php.ini`, and `client_max_body_size` in nginx.

**There is no small preview**
The server needs the PHP extension `gd`. iPhone HEIC photos and very large photos never have a preview, but you can still open or download them.

## Card payments

**"That key is missing..."**
In Stripe, edit the key and add the permissions it names. Then paste it again.

**A payment does not turn to Paid**
Press **Check with Stripe** on the ticket. If that works, notices are not getting through. Look under **Settings**, **Payments** for when the last notice arrived. If there are none, something in front of your website may be blocking `/repairs/pay/webhook.php`. In Cloudflare, check Security events for blocked requests to it.

**I can't see a payment I made while testing**
Test payments only show in test mode, and real ones only when live.

## Something else

Look in your website's PHP error log, usually called `error_log`. Lines from this app start with `Open Repair Tickets`. If you open an issue, include the message, but **remove names, email addresses and keys first**.
