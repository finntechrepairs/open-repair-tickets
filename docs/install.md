# Installing

- [Shared hosting](#shared-hosting), such as cPanel or Plesk
- [Your own server](#your-own-server), with nginx or Apache
- [After setup](#after-setup)
- [Updating](#updating)
- [Moving to another host](#moving-to-another-host)
- [Removing it](#removing-it)

It can sit beside a WordPress site or any other website. It uses its own folder and changes nothing else.

## Shared hosting

You will need your hosting control panel or an FTP program.

1. **Check PHP.** In your control panel, find the PHP version for your website and choose 8.1 or newer.
2. **Check https.** Open your website with `https://` at the start. If it does not work, turn on the free SSL certificate in your control panel first.
3. **Download and unzip.** [Get the latest version](https://github.com/finntechrepairs/open-repair-tickets/archive/refs/heads/main.zip) and unzip it on your computer.
4. **Make the config file.** In the `repairs` folder, copy `config.sample.php` and call the copy `config.php`. Open it in a text editor and make up a setup code of at least 12 characters:

   ```php
   'setup_code' => 'put-your-own-code-here',
   ```

   The code stops anyone else from setting up your site before you do. It is forgotten afterwards.
5. **Upload.** Put the whole `repairs` folder in your website's folder, usually `public_html`. You can rename it first, for example to `my-repairs`.
6. **Open the setup page.** Go to `https://your-website/repairs/setup/`, type your setup code and fill in the form. You choose your [language](customising.md#language) and [currency](customising.md#currency) here, and can change both later.

### The data folder

Your tickets and photos are kept in a separate folder that visitors cannot open. Leave the **Data folder** box empty and the app makes one just outside your website, such as `/home/you/repair-tickets-data`. Fill it in only if your host tells you to use another place.

The app refuses any folder inside your website, because anyone might be able to open your customers' details there. If your host gives you nowhere outside the website, this app is not safe to use on that hosting.

### If setup asks you to paste something

Some servers do not let a website change its own files. The setup page then shows you the text to put in `config.php`. Replace everything in the file with it.

## Your own server

These steps are for Debian or Ubuntu. Change the paths and the PHP version to match yours.

```bash
sudo apt install php-fpm php-mbstring php-curl php-gd
sudo cp -r repairs /var/www/html/repairs
cd /var/www/html/repairs
sudo cp config.sample.php config.php
sudo nano config.php          # put in a setup code

# a data folder that only the web server can open
sudo mkdir -m 700 /var/www/repair-tickets-data
sudo chown www-data:www-data /var/www/repair-tickets-data
```

**nginx.** Add this inside the `server` block of your https site, then run `sudo nginx -t && sudo systemctl reload nginx`:

```nginx
location /repairs/ {
    index index.php;
    client_max_body_size 34m;

    location ~ ^/repairs/(lib/|\.) { return 404; }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
}
```

**Apache.** Nothing extra is needed if PHP already works.

Then open `https://your-website/repairs/setup/`. As `config.php` belongs to root, the setup page will ask you to paste its new contents yourself.

## After setup

Open **Settings** on the ticket board and go through these:

1. **Email:** press **Send a test email** and check it arrives, and not in your spam folder. If not, see [Email](email.md).
2. **Shop:** set how repair numbers start, your devices and your colours.
3. **Customers:** copy the two links into your website's menu. Switch on the request form if you want it.
4. **Logins:** set up two-step login.
5. **Payments:** only if you want to take cards. See [Card payments](stripe.md).

Then make a pretend ticket with your own email address and try it from the customer's side.

| Page | Address |
|---|---|
| Your ticket board | `/repairs/staff/` |
| Customers check a repair | `/repairs/` |
| Customers request a repair | `/repairs/request/` |

## Updating

1. [Back up](privacy-and-security.md#backups) first.
2. [Download the new version](https://github.com/finntechrepairs/open-repair-tickets/archive/refs/heads/main.zip) and read what changed in `CHANGELOG.md`.
3. Upload the new `repairs` folder over the old one. It does not contain a `config.php`, so yours stays.

Your tickets and settings are in the data folder and are not touched. If you changed the code yourself, your changes will be replaced, so keep a copy of them.

## Moving to another host

1. Copy the data folder from the old host to the new one, outside the website.
2. Upload a fresh `repairs` folder with a new `config.php` and setup code, as if installing.
3. Open the setup page, type the code, and give the path of the data folder you copied. The app finds your tickets in it and ignores the rest of the form.
4. If the web address changed, log in and correct it under **Settings**, **Customers**, **Web address**. If you use Stripe, open **Payments** next and press **Tell Stripe the new address**.

## Removing it

If you use Stripe, remove your keys under **Settings**, **Payments** first, so Stripe stops sending notices. Then delete the `repairs` folder. Your customers' details stay in the data folder until you delete that too.
