# Changes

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
