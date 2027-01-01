/* Settings. The owner sees everything; staff see only their own login. */
"use strict";
const Settings = (function () {
  let d = null; // what the server last said
  const page = { at: "" };
  const box = (...a) => Staff.box(...a);

  /** A group of settings that is saved together. */
  function group(title, fields, before = [], after = []) {
    // Some changes need your password. The server says which, and the box for it appears then.
    const now = field(tr("Your password, to make this change"), "", { type: "password", autocomplete: "current-password" });
    now.hidden = true;
    const save = button(
      tr("Save"),
      () =>
        busy(save, async () => {
          const out = {};
          for (const [k, f] of Object.entries(fields)) {
            const b = f.box || {};
            out[k] = f.read ? f.read() : b.type === "checkbox" ? b.checked : b.value;
          }
          if (!now.hidden) out.now = now.box.value;
          try {
            d = await ask("settings_save", out);
          } catch (e) {
            if (e.kind === "confirm") {
              now.hidden = false;
              now.box.focus();
            }
            throw e;
          }
          const now_on = d.boot;
          if (
            (out.language && out.language !== document.documentElement.lang) ||
            ["dash", "assign", "stock", "books"].some((k) => BOOT[k] !== now_on[k]) ||
            BOOT.book.on !== now_on.book.on
          )
            return location.reload(); // a different language, or different buttons at the top
          Object.assign(BOOT, d.boot);
          $(".top h1 span").textContent = BOOT.shop;
          toast(tr("Saved"));
          draw();
          Staff.load();
        }),
      "primary",
    );
    return box(title, ...before, ...Object.values(fields), now, save, ...after);
  }
  const tick = (label, on, help) => {
    const b = h("input", { type: "checkbox", checked: on }),
      n = h("div", { class: "field" }, h("label", { class: "tick" }, b, label), help && h("small", null, help));
    n.box = b;
    return n;
  };
  const secret = (label, isSet, help) =>
    field(label, "", {
      type: "password",
      autocomplete: "off",
      placeholder: isSet ? tr("Saved. Type here to change it") : "",
      help,
    });
  const link = (text, href) => h("a", { href, target: "_blank", rel: "noopener noreferrer" }, text);

  const pages = {
    Shop: () => {
      const s = d.settings;
      return [
        group(tr("Your shop"), {
          shop_name: field(tr("Shop name"), s.shop_name, { maxlength: 80 }),
          shop_email: field(tr("Shop email"), s.shop_email, {
            type: "email",
            help: tr("Alerts come here, and customers' replies go here."),
          }),
          home_url: field(tr("Your website"), s.home_url, {
            type: "url",
            placeholder: "https://",
            help: tr("Your shop name links here on customer pages."),
          }),
          privacy_url: field(tr("Privacy policy"), s.privacy_url, {
            type: "url",
            placeholder: "https://",
            help: tr("Linked at the bottom of customer pages."),
          }),
          currency: field(tr("Currency"), s.currency, {
            choices: Object.entries(d.currencies).map(([k, v]) => [k, k.toUpperCase() + " (" + v + ")"]),
            help: tr("Shown on quotes, bills and emails. Amounts already on tickets keep their numbers and are not converted."),
          }),
          language: field(tr("Language"), s.language, {
            choices: Object.entries(d.languages),
            help: tr(
              "For your pages, your customers' pages and the emails they get. Stage names and lists you have changed yourself stay as you wrote them.",
            ),
          }),
          prefix: field(tr("Repair numbers start with"), s.prefix, {
            maxlength: 6,
            help: tr("Such as FIX for FIX-7K2M9Q. Existing numbers stay as they are."),
          }),
          timezone: field(tr("Time zone"), s.timezone, {
            choices: [...new Set([s.timezone, "UTC", ...(Intl.supportedValuesOf?.("timeZone") || [])])].map((z) => [
              z,
              z.replace(/_/g, " "),
            ]),
          }),
        }),
        group(
          tr("Look"),
          {
            theme: field(tr("Theme"), s.theme, {
              choices: [
                ["dark", tr("Dark")],
                ["light", tr("Light")],
              ],
            }),
            accent: field(tr("Accent colour"), s.accent, { type: "color" }),
          },
          [],
          [h("p", { class: "small muted" }, tr("Reload the page to see a new look."))],
        ),
        group(tr("Your lists"), {
          devices: field(tr("Kinds of device, one on each line"), s.devices.join("\n"), { area: true, rows: 7 }),
          returns: field(tr("Ways to get it back, one on each line"), s.returns.join("\n"), { area: true, rows: 3 }),
        }),
        stageNames(s),
      ];
    },
    Customers: () => {
      const s = d.settings,
        base = s.url + "/";
      return [
        box(
          tr("Links for your website"),
          h("p", null, tr("Check a repair:") + " ", link(base, base)),
          h(
            "p",
            null,
            tr("Request a repair:") + " ",
            s.request_on ? link(base + "request/", base + "request/") : tr("switched off below"),
          ),
          h("p", { class: "small muted" }, tr("Add these to your website's menu.")),
        ),
        s.request_on &&
          !s.turnstile_site &&
          h(
            "p",
            { class: "banner warn" },
            tr(
              "The request form is on without the spam check below. Robots can then fill your board with junk requests and close the form to real customers for the day, so add the spam check.",
            ),
          ),
        group(tr("Customer pages"), {
          photos_on: tick(tr("Let customers send photos"), s.photos_on),
          request_on: tick(
            tr("Let customers request a repair online"),
            s.request_on,
            tr("Each request becomes a ticket, and the customer is emailed their repair number."),
          ),
          request_intro: field(tr("Text above the request form"), s.request_intro, {
            area: true,
            rows: 5,
            help: tr("For example what you repair, how long it takes and any fee."),
          }),
        }),
        group(
          tr("Spam check"),
          {
            turnstile_site: field(tr("Turnstile site key"), s.turnstile_site, { autocomplete: "off" }),
            turnstile_secret: secret(tr("Turnstile secret key"), s.turnstile_secret),
          },
          [
            h(
              "p",
              { class: "small muted" },
              tr("Optional but worth having if you switch on the request form. Cloudflare Turnstile is free:") + " ",
              link(tr("get keys"), "https://dash.cloudflare.com/?to=/:account/turnstile"),
              tr(". Clear the site key to turn it off."),
            ),
          ],
        ),
        group(tr("Web address"), {
          url: field(tr("Address of this app"), s.url, {
            type: "url",
            help: tr("Used for links in emails. Change it only if you move the app."),
          }),
          proxy: field(tr("Is your website behind Cloudflare?"), s.proxy, {
            choices: [
              ["none", tr("No, or not sure")],
              ["cloudflare", tr("Yes, its DNS shows an orange cloud")],
            ],
            help: tr(
              "This makes the limits on repeated attempts count each visitor correctly. Choosing yes when it isn't lets people get around them.",
            ),
          }),
        }),
      ];
    },
    Email: () => {
      const s = d.settings,
        m = d.mail;
      const test = button(tr("Send a test email"), () =>
        busy(test, async () => {
          try {
            toast(tr("Sent to {0}", (await ask("mail_test", {})).to));
          } finally {
            d = await ask("settings", {});
            draw();
          }
        }),
      );
      return [
        box(
          tr("Is it working?"),
          h(
            "p",
            { class: m.error ? "bad-text" : "" },
            !m.ts
              ? tr("Nothing has been sent yet.")
              : m.error
                ? tr("The last email failed on {0}: {1}", when(m.ts), m.error)
                : tr("The last email went on {0}.", when(m.ts)),
          ),
          test,
        ),
        group(
          tr("How email is sent"),
          {
            mail_how: field(tr("Send with"), s.mail_how, {
              choices: [
                ["php", tr("This web server")],
                ["smtp", tr("An SMTP account (more reliable)")],
              ],
            }),
            mail_from: field(tr("From address"), s.mail_from, {
              type: "email",
              placeholder: s.shop_email,
              help: tr("Leave empty to use your shop email. It should belong to the account or domain that sends it."),
            }),
            mail_host: field(tr("SMTP server"), s.mail_host, { placeholder: "smtp.example.com", autocomplete: "off" }),
            mail_port: field(tr("Port"), s.mail_port, { type: "number" }),
            mail_secure: field(tr("Security"), s.mail_secure, {
              choices: [
                ["starttls", tr("STARTTLS (usually port 587)")],
                ["tls", tr("TLS (usually port 465)")],
                ["none", tr("None, for a mail server on this machine only")],
              ],
            }),
            mail_user: field(tr("User name"), s.mail_user, { autocomplete: "off" }),
            mail_pass: secret(
              tr("Password"),
              s.mail_pass,
              tr('Many providers need an "app password" here, not your normal one.'),
            ),
          },
          [h("p", { class: "small muted" }, tr("If you choose this web server, leave the SMTP boxes empty."))],
        ),
      ];
    },
    Payments: () => {
      const s = d.settings,
        p = d.stripe;
      return [
        box(
          tr("Card payments with Stripe"),
          h(
            "p",
            { class: p.mode === "test" ? "banner warn" : "" },
            {
              off: tr("Off. This is optional, and everything else works without it."),
              test: tr("Test mode. No real money moves, and emails come only to you."),
              live: tr("Live. Customers can pay for real."),
            }[p.mode],
          ),
          h(
            "div",
            { class: "row" },
            [
              ["test", tr("Use test mode")],
              ["live", tr("Go live")],
              ["off", tr("Turn off")],
            ]
              .filter(([k]) => k !== p.mode && (k === "off" || p[k].set))
              .map(([k, v]) =>
                button(
                  v,
                  (e) => {
                    if (k !== "live" || confirm(tr("Go live? From now on customers are emailed and pay real money.")))
                      stripe(e.target, "pay_mode", { mode: k }, tr("Changed"));
                  },
                  k === "live" ? "primary" : "",
                ),
              ),
          ),
        ),
        keyBox("test", tr("Test key"), p),
        keyBox("live", tr("Live key"), p),
        box(
          tr("Making a key"),
          h(
            "ol",
            { class: "steps-list" },
            h("li", null, tr("In Stripe, open Developers, then API keys, and press Create secret key.")),
            h(
              "li",
              null,
              tr(
                "Say you're building your own integration, choose custom permissions, and set these four. Leave the rest at None:",
              ),
              h(
                "ul",
                null,
                p.needs.map((x) => h("li", null, x)),
              ),
            ),
            h("li", null, tr("Copy the key and paste it above. Start with a test key.")),
          ),
          h("p", { class: "small muted" }, tr("The app never shows a saved key again, and never sees card numbers.")),
        ),
        group(tr("Your fee"), {
          fee_label: field(tr("What it's called"), s.fee_label, { maxlength: 60 }),
          fee_amount: field(tr("Amount"), plain(s.fee_amount || null), {
            inputmode: "decimal",
            placeholder: tr("No fee"),
            help: tr("A fixed fee you can ask for with one press, such as a diagnostic fee. Leave empty for none."),
          }),
          fee_note: field(tr("Text in the fee email"), s.fee_note, {
            area: true,
            rows: 4,
            help: tr("For example what it covers and when you refund it."),
          }),
          ...(BOOT.tax.on && { fee_taxed: tick(tr("Charge tax on the fee"), s.fee_taxed) }),
        }),
        group(tr("Your bills"), {
          bill_note: field(tr("Text in the bill email"), s.bill_note, {
            area: true,
            rows: 3,
            help: tr("The text and days to pay on the invoice itself are under Invoices."),
          }),
        }),
      ];
    },
    Invoices: () => {
      const s = d.settings,
        next = field(tr("Next number"), d.next, {
          inputmode: "numeric",
          help: tr("If you have made invoices before, carry on from your own numbers. It can only go up."),
        });
      const go = button(tr("Save"), () =>
        busy(go, async () => {
          d = await ask("inv_next", { next: next.box.value });
          toast(tr("Saved"));
          draw();
        }),
      );
      return [
        group(
          tr("Tax"),
          {
            tax_on: tick(
              tr("Work out tax"),
              s.tax_on,
              tr("Only for a business that has to charge it, for example because it is registered for VAT or GST."),
            ),
            tax_mode: field(tr("The prices you type"), s.tax_mode, {
              choices: [
                ["in", tr("Include tax")],
                ["on", tr("Are before tax, which is added on top")],
              ],
            }),
            tax_rates: rates(s.tax_rates),
            tax_id: field(tr("Your tax number, as it should appear"), s.tax_id, {
              maxlength: 60,
              placeholder: tr("Such as VAT number GB123456789"),
            }),
          },
          [],
          [
            h(
              "p",
              { class: "small muted" },
              tr(
                "Check the rates yourself, as the app does not know them. All of them apply to every taxed price. Prices already on tickets keep the tax they have.",
              ),
            ),
          ],
        ),
        Invoices.spain(),
        group(
          tr("Your own invoices"),
          {
            invoice_on: tick(
              tr("Make PDF invoices"),
              s.invoice_on,
              tr("For repairs paid in cash, by bank transfer and so on. Bills sent through Stripe already have an invoice."),
            ),
            invoice_from: field(tr("Business name and address"), s.invoice_from, {
              area: true,
              rows: 4,
              maxlength: 400,
              help: tr("Shown under your shop name. Your customers will see it."),
            }),
            invoice_pay: field(tr("How to pay you"), s.invoice_pay, {
              area: true,
              rows: 3,
              maxlength: 600,
              help: tr("Such as your bank details. Shown on invoices that have not been paid."),
            }),
            invoice_prefix: field(tr("Invoice numbers start with"), s.invoice_prefix, { maxlength: 12 }),
            paper: field(tr("Paper"), s.paper, {
              choices: [
                ["a4", "A4"],
                ["letter", "US Letter"],
              ],
            }),
          },
          [],
          [],
        ),
        box(tr("Invoice numbers"), next, go),
        group(tr("Every invoice"), {
          due_days: field(tr("Days to pay"), s.due_days, { type: "number", min: 1, max: 90 }),
          invoice_footer: field(tr("Text at the bottom of every invoice"), s.invoice_footer, {
            area: true,
            rows: 3,
            help: tr(
              "Used on Stripe's invoices too. The law where you are may say what an invoice must show, such as your legal name or address.",
            ),
          }),
        }),
      ];
    },
    Bookings: () => {
      const s = d.settings,
        whole = (min, max) => ({ type: "number", min, max });
      const fee = !s.fee_amount
        ? tr("You have not set a fee yet. Do that first, under Payments, Your fee.")
        : d.stripe.mode !== "live"
          ? tr("This needs card payments to be live, under Payments. Until then, customers can book without paying.")
          : "";
      return [
        s.book_on &&
          !s.request_on &&
          h(
            "p",
            { class: "banner warn" },
            tr(
              "Your request form is off, so only customers who already have a repair number can book. Switch it on under Customers.",
            ),
          ),
        group(tr("Bookings"), {
          book_on: tick(
            tr("Let customers book a time"),
            s.book_on,
            tr("On the request form and on their own repair page. You get a calendar too."),
          ),
          book_must: tick(
            tr("Everybody who sends the request form has to choose a time"),
            s.book_must,
            tr("When there are no free times left, they can send the form without one."),
          ),
        }),
        group(tr("When you are open"), { book_hours: hours(s.book_hours), book_closed: closed(s.book_closed) }),
        group(tr("Each booking"), {
          book_length: field(tr("How long it lasts, in minutes"), s.book_length, whole(15, 480)),
          book_buffer: field(tr("Time to clear up after it, in minutes"), s.book_buffer, {
            ...whole(0, 240),
            help: tr("Nobody can book this time. Use it to clean up and write down the parts you used."),
          }),
          book_places: field(tr("How many at the same time"), s.book_places, {
            ...whole(1, 20),
            help: tr("1 if you see one customer at a time."),
          }),
          book_notice: field(tr("Notice you need, in hours"), s.book_notice, {
            ...whole(0, 336),
            help: tr("Customers cannot book, move or cancel closer to the time than this."),
          }),
          book_ahead: field(tr("How many days ahead they can book"), s.book_ahead, whole(1, 90)),
          book_note: field(tr("What customers should know"), s.book_note, {
            area: true,
            rows: 4,
            maxlength: 1000,
            help: tr("For example where to come and what to bring. Shown when they choose a time, and in their email."),
          }),
        }),
        group(
          tr("Fee up front"),
          {
            book_fee: tick(
              tr("Customers pay your fee to book"),
              s.book_fee,
              tr(
                "Their time is held for 30 minutes while they pay, then others can book it. Times you give out yourself need no fee.",
              ),
            ),
            book_terms: field(tr("What happens to the fee if they cancel"), s.book_terms, {
              area: true,
              rows: 4,
              maxlength: 1000,
              help: tr("Customers see this before they pay. The app never refunds the fee by itself."),
            }),
          },
          [
            fee && h("p", { class: "banner warn" }, fee),
            !fee &&
              h(
                "p",
                null,
                tr("{0}: {1}", s.fee_label, money(s.fee_amount)) +
                  (s.tax_on && s.fee_taxed && s.tax_mode === "on" ? " " + tr("plus tax") : ""),
              ),
            h(
              "p",
              { class: "small muted" },
              tr(
                "The law where you are may limit what you can keep when somebody cancels, so check before you call a fee non-refundable.",
              ),
            ),
          ],
        ),
      ];
    },
    Extras: () => {
      const s = d.settings;
      return [
        group(tr("Extras"), {
          dash_on: tick(
            tr("Dashboard"),
            s.dash_on,
            tr("What needs attention, how much is open and, for owners only, what each month came to."),
          ),
          assign_on: tick(tr("Assign repairs to people"), s.assign_on, tr("Choose from the people who can log in.")),
          stock_on: tick(tr("Stock"), s.stock_on, tr("Keep count of your parts. Adding one to a ticket takes it out of stock.")),
          stock_mail: tick(tr("Email me when a part runs low"), s.stock_mail),
        }),
        s.dash_on && stuckDays(s),
      ];
    },
    Logins: () => [...mine(), people()],
  };
  function stageNames(s) {
    const f = Object.entries(s.labels).map(([k, v]) => {
      const x = field("", v, { maxlength: 30, "aria-label": tr("Name of stage {0}", v) });
      x.key = k;
      return x;
    });
    const save = button(
      tr("Save"),
      () =>
        busy(save, async () => {
          d = await ask("settings_save", { labels: Object.fromEntries(f.map((x) => [x.key, x.box.value])) });
          Object.assign(BOOT, d.boot);
          toast(tr("Saved"));
          draw();
          Staff.load();
        }),
      "primary",
    );
    return box(
      tr("Names of the stages"),
      h(
        "p",
        { class: "small muted" },
        tr(
          "In order. Customers see these too. Keep the meaning of the third one (the customer can answer a quote there) and the last two (finished).",
        ),
      ),
      f,
      save,
    );
  }
  /** When the shop is open on each day, typed as 9:00-17:00. */
  function hours(all) {
    const names = {
      mon: tr("Monday"),
      tue: tr("Tuesday"),
      wed: tr("Wednesday"),
      thu: tr("Thursday"),
      fri: tr("Friday"),
      sat: tr("Saturday"),
      sun: tr("Sunday"),
    };
    const f = Object.entries(names).map(([k, v]) => {
      const x = field(v, all[k].map((r) => r.join("-")).join(", "), { maxlength: 200, placeholder: tr("Closed"), dir: "ltr" });
      x.key = k;
      return x;
    });
    const n = h(
      "div",
      { class: "field hours" },
      f,
      h(
        "small",
        null,
        tr("Such as 9:00-17:00, or 9:00-12:30, 13:30-17:00 with a lunch break. Leave a day empty if you are closed."),
      ),
    );
    n.read = () => Object.fromEntries(f.map((x) => [x.key, x.box.value]));
    return n;
  }
  /** Days the shop is closed, each from one day to another. */
  function closed(list) {
    const rows = h("div"),
      kept = [];
    function add(a = "", z = "") {
      const r = {
        from: h("input", { type: "date", value: a, "aria-label": tr("First day closed") }),
        to: h("input", { type: "date", value: z, "aria-label": tr("Last day closed") }),
      };
      const line = h(
        "div",
        { class: "bill-line closed" },
        r.from,
        r.to,
        h(
          "button",
          {
            type: "button",
            class: "btn small",
            "aria-label": tr("Remove these days"),
            onclick: () => {
              kept.splice(kept.indexOf(r), 1);
              line.remove();
            },
          },
          "×",
        ),
      );
      kept.push(r);
      rows.append(line);
      return r;
    }
    list.forEach(([a, z]) => add(a, z));
    const n = h(
      "div",
      { class: "field" },
      h("span", null, tr("Days you are closed, such as holidays")),
      rows,
      button(tr("Add days"), () => add().from.focus(), "small"),
      h("small", null, tr("The first day and the last. For one day, leave the last one empty. Bookings already made stay.")),
    );
    n.read = () => kept.map((r) => ({ from: r.from.value, to: r.to.value }));
    return n;
  }
  /** A list of taxes, each with a name and a rate. */
  function rates(list) {
    const rows = h("div"),
      kept = [];
    function add(name = "", rate = null) {
      const r = {
        name: h("input", { value: name, placeholder: tr("Such as VAT"), "aria-label": tr("Name of the tax"), maxlength: 24 }),
        rate: h("input", {
          value: rate == null ? "" : String(rate / 1000),
          placeholder: "%",
          "aria-label": tr("Rate, as a percentage"),
          inputmode: "decimal",
        }),
      };
      const line = h(
        "div",
        { class: "bill-line" },
        r.name,
        r.rate,
        h(
          "button",
          {
            type: "button",
            class: "btn small",
            "aria-label": tr("Remove this tax"),
            onclick: () => {
              kept.splice(kept.indexOf(r), 1);
              line.remove();
            },
          },
          "×",
        ),
      );
      kept.push(r);
      rows.append(line);
      return r;
    }
    list.forEach((x) => add(x.name, x.rate));
    if (!list.length) add();
    const n = h(
      "div",
      { class: "field" },
      h("span", null, tr("Taxes and their rates")),
      rows,
      button(tr("Add another tax"), () => add().name.focus(), "small"),
    );
    n.read = () => kept.map((r) => ({ name: r.name.value, rate: r.rate.value }));
    return n;
  }
  function stuckDays(s) {
    const f = Object.entries(s.stuck).map(([k, v]) => {
      const x = field(s.labels[k], v, { type: "number", min: 0, max: 365 });
      x.key = k;
      return x;
    });
    const save = button(
      tr("Save"),
      () =>
        busy(save, async () => {
          d = await ask("settings_save", { stuck: Object.fromEntries(f.map((x) => [x.key, x.box.value])) });
          toast(tr("Saved"));
          draw();
          Staff.load();
        }),
      "primary",
    );
    return box(
      tr("When a repair is stuck"),
      h("p", { class: "small muted" }, tr("How many days it can stay in each stage before you are warned. 0 means never.")),
      h("div", { class: "pair" }, f),
      save,
    );
  }
  async function stripe(btn, action, body, said) {
    await busy(btn, async () => {
      d = await ask(action, body);
      toast(said);
      draw();
    });
  }
  function keyBox(w, title, p) {
    const k = p[w];
    if (k.set)
      return box(
        title,
        h("p", null, tr("Saved, ending {0}.", k.last4)),
        h(
          "p",
          { class: "small muted" },
          k.heard ? tr("Last payment notice from Stripe: {0}", when(k.heard)) : tr("No payment notices from Stripe yet."),
        ),
        k.moved &&
          h("p", { class: "banner warn" }, tr("Your app's address has changed, so Stripe is sending notices to the old one.")),
        h(
          "div",
          { class: "row" },
          k.moved &&
            button(tr("Tell Stripe the new address"), (e) => stripe(e.target, "pay_move", { which: w }, tr("Done")), "primary"),
          button(
            tr("Remove this key"),
            (e) => {
              if (confirm(tr("Remove the {0} key from this website?", w)))
                stripe(e.target, "pay_key_remove", { which: w }, tr("Removed"));
            },
            "danger",
          ),
        ),
      );
    const key = secret(tr("Starts with rk_{0}_", w), false),
      now = field(tr("Your password"), "", { type: "password", autocomplete: "current-password" }),
      err = h("p", { class: "error", role: "alert" }),
      go = h("button", { class: "btn" }, tr("Check and save"));
    return h(
      "form",
      {
        onsubmit: async (e) => {
          e.preventDefault();
          go.disabled = true;
          err.textContent = tr("Checking with Stripe…");
          try {
            d = await ask("pay_key", { which: w, key: key.box.value, now: now.box.value });
            toast(tr("Key saved"));
            draw();
          } catch (x) {
            err.textContent = x.message;
            key.box.value = "";
            go.disabled = false;
          }
        },
      },
      box(title, key, now, go, err),
    );
  }

  /* ---- logins ---- */
  function mine() {
    const now = field(tr("Current password"), "", { type: "password", autocomplete: "current-password" }),
      next = field(tr("New password"), "", { type: "password", autocomplete: "new-password" });
    const go = button(
      tr("Change password"),
      () =>
        busy(go, async () => {
          await ask("my_password", { now: now.box.value, new: next.box.value });
          now.box.value = next.box.value = "";
          toast(tr("Changed. Your other devices are logged out."));
        }),
      "primary",
    );
    return [
      box(
        tr("Your login"),
        h(
          "div",
          { class: "row" },
          h("span", null, tr("Logged in as") + " ", h("b", null, BOOT.me.name)),
          button(tr("Log out"), Staff.logOut),
        ),
        now,
        next,
        go,
      ),
      twoStep(),
    ];
  }
  function twoStep() {
    const slot = h("div");
    if (BOOT.me.totp) {
      const pass = field(tr("Current password"), "", { type: "password", autocomplete: "current-password" });
      const off = button(
        tr("Turn off"),
        () =>
          busy(off, async () => {
            await ask("totp_off", { now: pass.box.value });
            BOOT.me.totp = false;
            toast(tr("Turned off"));
            draw();
          }),
        "danger",
      );
      slot.append(h("p", null, tr("On. Logging in needs a code from your phone.")), pass, off);
    } else {
      const on = button(
        tr("Set it up"),
        () =>
          busy(on, async () => {
            const { key, link: url } = await ask("totp_new", {}),
              code = field(tr("Then type the 6-digit code it shows"), "", {
                inputmode: "numeric",
                autocomplete: "one-time-code",
                maxlength: 7,
              }),
              now = field(tr("And your current password"), "", { type: "password", autocomplete: "current-password" });
            const go = button(
              tr("Turn on"),
              () =>
                busy(go, async () => {
                  await ask("totp_on", { key, code: code.box.value, now: now.box.value });
                  BOOT.me.totp = true;
                  toast(tr("Two-step login is on"));
                  draw();
                }),
              "primary",
            );
            empty(slot).append(
              h("p", null, tr("In an authenticator app, add an account and type this key:")),
              h("p", null, h("code", { class: "key" }, key.match(/.{4}/g).join(" "))),
              h("p", null, tr("On your phone?") + " ", h("a", { href: url }, tr("Open it in your authenticator app")), "."),
              code,
              now,
              go,
            );
          }),
        "primary",
      );
      slot.append(
        h(
          "p",
          { class: "small muted" },
          tr("Recommended. After your password, you type a code from an app on your phone, so a stolen password is not enough."),
        ),
        on,
      );
    }
    return box(tr("Two-step login"), slot);
  }
  function people() {
    const name = field(tr("Login name"), "", { autocomplete: "off", autocapitalize: "none" }),
      pass = field(tr("Password"), "", {
        type: "password",
        autocomplete: "new-password",
        help: tr("At least 10 characters. They can change it here once they log in."),
      }),
      role = field(tr("They are"), "staff", {
        choices: [
          ["staff", tr("Staff: tickets and payments")],
          ["owner", tr("Owner: settings and deleting too")],
        ],
      }),
      now = field(tr("Your own password"), "", {
        type: "password",
        autocomplete: "current-password",
        help: tr("To check that it is really you adding them."),
      });
    const add = button(
      tr("Add"),
      () =>
        busy(add, async () => {
          d = await ask("user_add", {
            name: name.box.value,
            pass: pass.box.value,
            role: role.box.value,
            now: now.box.value,
          });
          toast(tr("Added"));
          draw();
        }),
      "primary",
    );
    return box(
      tr("People who can log in"),
      d.users.map((u) =>
        h(
          "div",
          { class: "row person" },
          h(
            "span",
            null,
            h("b", null, u.name),
            " ",
            h("span", { class: "muted" }, (u.role === "owner" ? tr("Owner") : tr("Staff")) + (u.totp ? tr(", two-step on") : "")),
          ),
          u.name !== BOOT.me.name &&
            button(
              tr("Remove"),
              (e) => {
                if (confirm(tr("Remove {0}? They are logged out at once.", u.name)))
                  busy(e.target, async () => {
                    d = await ask("user_remove", { name: u.name });
                    draw();
                  });
              },
              "small danger",
            ),
        ),
      ),
      h("details", null, h("summary", null, tr("Add someone")), name, pass, role, now, add),
    );
  }

  const pageNames = {
    Shop: tr("Shop"),
    Customers: tr("Customers"),
    Email: tr("Email"),
    Payments: tr("Payments"),
    Invoices: tr("Invoices"),
    Bookings: tr("Bookings"),
    Extras: tr("Extras"),
    Logins: tr("Logins"),
  };
  function draw() {
    if (BOOT.assign && d?.users) BOOT.people = d.users.map((u) => u.name);
    if (!BOOT.me.owner) return Staff.sidePanel(BOOT.shop, tr("Your login"), ...mine());
    page.at = pages[page.at] ? page.at : "Shop";
    const top = $(".panel-body .tabs") && page.last === page.at ? $(".panel-body").scrollTop : 0;
    page.last = page.at;
    Staff.sidePanel(
      BOOT.shop,
      tr("Settings"),
      h(
        "nav",
        { class: "seg tabs" },
        Object.keys(pages).map((k) =>
          h(
            "button",
            {
              type: "button",
              "aria-pressed": String(k === page.at),
              onclick: () => {
                page.at = k;
                draw();
              },
            },
            pageNames[k],
          ),
        ),
      ),
      ...pages[page.at](),
      h("p", { class: "small muted" }, tr("Open Repair Tickets {0}. Free and open source.", BOOT.version)),
    ).scrollTop = top;
  }
  async function open() {
    Staff.close();
    if (BOOT.me.owner) {
      try {
        d = await ask("settings", {});
      } catch (e) {
        return oops(e);
      }
    }
    draw();
  }
  return { open };
})();
