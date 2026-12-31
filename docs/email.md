# Email

The app sends emails to customers and to your shop. Check they work before you rely on them: open **Settings**, **Email** and press **Send a test email**.

## If it does not arrive, or goes to spam

By default the app asks your web server to send the email. This works on many hosts, but other email services often distrust it. Using an SMTP account fixes most problems. You can use:

- a mailbox that comes with your hosting, such as `repairs@your-website`
- your normal email provider, if it allows SMTP
- an email sending service

Look for "SMTP settings" in your provider's help pages, then fill in:

| Setting | Usually |
|---|---|
| Send with | An SMTP account |
| From address | The address of that account |
| SMTP server | Something like `smtp.example.com` |
| Port and security | 587 with STARTTLS, or 465 with TLS |
| User name | The whole email address |
| Password | The password, or an **app password** |

Many providers do not accept your normal password here. They make you create a separate app password in your account's security settings.

Press **Save**, then test again. If it fails, the reason is shown at the top of the Email page.

## Still going to spam?

The From address should belong to the account that sends the email. If you use your own domain, ask your provider how to set up SPF and DKIM for it. These records prove that your emails are really from you.

## Which emails are sent

| When | To |
|---|---|
| You create a ticket with the box ticked, or a customer uses the request form | Customer |
| You move a ticket and press **Move and email them** | Customer |
| You press **Send to customer** | Customer |
| You ask for a payment | Customer (in test mode, only you) |
| A customer sends a request, message or photos, or answers a quote | Shop |
| A payment is made or disputed | Shop |

Customers' replies go to your shop email address.
