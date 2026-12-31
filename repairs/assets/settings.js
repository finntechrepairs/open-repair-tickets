/* Settings. The owner sees everything; staff see only their own login. */
"use strict";
const Settings = (function () {
  let d = null; // what the server last said
  const page = { at: "" };
  const box = (...a) => Staff.box(...a);

  /** A group of settings that is saved together. */
  function group(title, fields, before = [], after = []) {
    // Some changes need your password. The server says which, and the box for it appears then.
    const now = field("Your password, to make this change", "", { type: "password", autocomplete: "current-password" });
    now.hidden = true;
    const save = button(
      "Save",
      () =>
        busy(save, async () => {
          const out = {};
          for (const [k, f] of Object.entries(fields)) {
            const b = f.box;
            out[k] = b.type === "checkbox" ? b.checked : b.value;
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
          Object.assign(BOOT, d.boot);
          $(".top h1 span").textContent = BOOT.shop;
          toast("Saved");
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
    field(label, "", { type: "password", autocomplete: "off", placeholder: isSet ? "Saved. Type here to change it" : "", help });
  const link = (text, href) => h("a", { href, target: "_blank", rel: "noopener noreferrer" }, text);

  const pages = {
    Shop: () => {
      const s = d.settings;
      return [
        group("Your shop", {
          shop_name: field("Shop name", s.shop_name, { maxlength: 80 }),
          shop_email: field("Shop email", s.shop_email, {
            type: "email",
            help: "Alerts come here, and customers' replies go here.",
          }),
          home_url: field("Your website", s.home_url, {
            type: "url",
            placeholder: "https://",
            help: "Your shop name links here on customer pages.",
          }),
          privacy_url: field("Privacy policy", s.privacy_url, {
            type: "url",
            placeholder: "https://",
            help: "Linked at the bottom of customer pages.",
          }),
          currency: field("Currency", s.currency, {
            choices: Object.entries(d.currencies).map(([k, v]) => [k, k.toUpperCase() + " (" + v + ")"]),
            help: "Shown on quotes, bills and emails. Amounts already on tickets keep their numbers and are not converted.",
          }),
          prefix: field("Repair numbers start with", s.prefix, {
            maxlength: 6,
            help: "Such as FIX for FIX-7K2M9Q. Existing numbers stay as they are.",
          }),
          timezone: field("Time zone", s.timezone, {
            choices: [...new Set([s.timezone, "UTC", ...(Intl.supportedValuesOf?.("timeZone") || [])])].map((z) => [
              z,
              z.replace(/_/g, " "),
            ]),
          }),
        }),
        group(
          "Look",
          {
            theme: field("Theme", s.theme, {
              choices: [
                ["dark", "Dark"],
                ["light", "Light"],
              ],
            }),
            accent: field("Accent colour", s.accent, { type: "color" }),
          },
          [],
          [h("p", { class: "small muted" }, "Reload the page to see a new look.")],
        ),
        group("Your lists", {
          devices: field("Kinds of device, one on each line", s.devices.join("\n"), { area: true, rows: 7 }),
          returns: field("Ways to get it back, one on each line", s.returns.join("\n"), { area: true, rows: 3 }),
        }),
        stageNames(s),
      ];
    },
    Customers: () => {
      const s = d.settings,
        base = s.url + "/";
      return [
        box(
          "Links for your website",
          h("p", null, "Check a repair: ", link(base, base)),
          h("p", null, "Request a repair: ", s.request_on ? link(base + "request/", base + "request/") : "switched off below"),
          h("p", { class: "small muted" }, "Add these to your website's menu."),
        ),
        s.request_on &&
          !s.turnstile_site &&
          h(
            "p",
            { class: "banner warn" },
            "The request form is on without the spam check below. Robots can then fill your board with junk requests and close the form to real customers for the day, so add the spam check.",
          ),
        group("Customer pages", {
          photos_on: tick("Let customers send photos", s.photos_on),
          request_on: tick(
            "Let customers request a repair online",
            s.request_on,
            "Each request becomes a ticket, and the customer is emailed their repair number.",
          ),
          request_intro: field("Text above the request form", s.request_intro, {
            area: true,
            rows: 5,
            help: "For example what you repair, how long it takes and any fee.",
          }),
        }),
        group(
          "Spam check",
          {
            turnstile_site: field("Turnstile site key", s.turnstile_site, { autocomplete: "off" }),
            turnstile_secret: secret("Turnstile secret key", s.turnstile_secret),
          },
          [
            h(
              "p",
              { class: "small muted" },
              "Optional but worth having if you switch on the request form. Cloudflare Turnstile is free: ",
              link("get keys", "https://dash.cloudflare.com/?to=/:account/turnstile"),
              ". Clear the site key to turn it off.",
            ),
          ],
        ),
        group("Web address", {
          url: field("Address of this app", s.url, {
            type: "url",
            help: "Used for links in emails. Change it only if you move the app.",
          }),
          proxy: field("Is your website behind Cloudflare?", s.proxy, {
            choices: [
              ["none", "No, or not sure"],
              ["cloudflare", "Yes, its DNS shows an orange cloud"],
            ],
            help: "This makes the limits on repeated attempts count each visitor correctly. Choosing yes when it isn't lets people get around them.",
          }),
        }),
      ];
    },
    Email: () => {
      const s = d.settings,
        m = d.mail;
      const test = button("Send a test email", () =>
        busy(test, async () => {
          try {
            toast("Sent to " + (await ask("mail_test", {})).to);
          } finally {
            d = await ask("settings", {});
            draw();
          }
        }),
      );
      return [
        box(
          "Is it working?",
          h(
            "p",
            { class: m.error ? "bad-text" : "" },
            !m.ts
              ? "Nothing has been sent yet."
              : m.error
                ? "The last email failed on " + when(m.ts) + ": " + m.error
                : "The last email went on " + when(m.ts) + ".",
          ),
          test,
        ),
        group(
          "How email is sent",
          {
            mail_how: field("Send with", s.mail_how, {
              choices: [
                ["php", "This web server"],
                ["smtp", "An SMTP account (more reliable)"],
              ],
            }),
            mail_from: field("From address", s.mail_from, {
              type: "email",
              placeholder: s.shop_email,
              help: "Leave empty to use your shop email. It should belong to the account or domain that sends it.",
            }),
            mail_host: field("SMTP server", s.mail_host, { placeholder: "smtp.example.com", autocomplete: "off" }),
            mail_port: field("Port", s.mail_port, { type: "number" }),
            mail_secure: field("Security", s.mail_secure, {
              choices: [
                ["starttls", "STARTTLS (usually port 587)"],
                ["tls", "TLS (usually port 465)"],
                ["none", "None, for a mail server on this machine only"],
              ],
            }),
            mail_user: field("User name", s.mail_user, { autocomplete: "off" }),
            mail_pass: secret("Password", s.mail_pass, 'Many providers need an "app password" here, not your normal one.'),
          },
          [h("p", { class: "small muted" }, "If you choose this web server, leave the SMTP boxes empty.")],
        ),
      ];
    },
    Payments: () => {
      const s = d.settings,
        p = d.stripe;
      return [
        box(
          "Card payments with Stripe",
          h(
            "p",
            { class: p.mode === "test" ? "banner warn" : "" },
            {
              off: "Off. This is optional, and everything else works without it.",
              test: "Test mode. No real money moves, and emails come only to you.",
              live: "Live. Customers can pay for real.",
            }[p.mode],
          ),
          h(
            "div",
            { class: "row" },
            [
              ["test", "Use test mode"],
              ["live", "Go live"],
              ["off", "Turn off"],
            ]
              .filter(([k]) => k !== p.mode && (k === "off" || p[k].set))
              .map(([k, v]) =>
                button(
                  v,
                  (e) => {
                    if (k !== "live" || confirm("Go live? From now on customers are emailed and pay real money."))
                      stripe(e.target, "pay_mode", { mode: k }, "Changed");
                  },
                  k === "live" ? "primary" : "",
                ),
              ),
          ),
        ),
        keyBox("test", "Test key", p),
        keyBox("live", "Live key", p),
        box(
          "Making a key",
          h(
            "ol",
            { class: "steps-list" },
            h("li", null, "In Stripe, open Developers, then API keys, and press Create secret key."),
            h(
              "li",
              null,
              "Say you're building your own integration, choose custom permissions, and set these four. Leave the rest at None:",
              h(
                "ul",
                null,
                p.needs.map((x) => h("li", null, x)),
              ),
            ),
            h("li", null, "Copy the key and paste it above. Start with a test key."),
          ),
          h("p", { class: "small muted" }, "The app never shows a saved key again, and never sees card numbers."),
        ),
        group("Your fee", {
          fee_label: field("What it's called", s.fee_label, { maxlength: 60 }),
          fee_amount: field("Amount", plain(s.fee_amount || null), {
            inputmode: "decimal",
            placeholder: "No fee",
            help: "A fixed fee you can ask for with one press, such as a diagnostic fee. Leave empty for none.",
          }),
          fee_note: field("Text in the fee email", s.fee_note, {
            area: true,
            rows: 4,
            help: "For example what it covers and when you refund it.",
          }),
        }),
        group("Your bills", {
          bill_note: field("Text in the bill email", s.bill_note, { area: true, rows: 3 }),
          due_days: field("Days to pay", s.due_days, { type: "number", min: 1, max: 90 }),
          invoice_footer: field("Text at the bottom of every invoice", s.invoice_footer, {
            area: true,
            rows: 3,
            help: "The law where you are may say what an invoice must show, such as your legal name, address or tax number. Tax is not worked out for you.",
          }),
        }),
      ];
    },
    Logins: () => [...mine(), people()],
  };
  function stageNames(s) {
    const f = Object.entries(s.labels).map(([k, v]) => {
      const x = field("", v, { maxlength: 30, "aria-label": "Name of stage " + v });
      x.key = k;
      return x;
    });
    const save = button(
      "Save",
      () =>
        busy(save, async () => {
          d = await ask("settings_save", { labels: Object.fromEntries(f.map((x) => [x.key, x.box.value])) });
          Object.assign(BOOT, d.boot);
          toast("Saved");
          draw();
          Staff.load();
        }),
      "primary",
    );
    return box(
      "Names of the stages",
      h(
        "p",
        { class: "small muted" },
        "In order. Customers see these too. Keep the meaning of the third one (the customer can answer a quote there) and the last two (finished).",
      ),
      f,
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
        h("p", null, "Saved, ending " + k.last4 + "."),
        h(
          "p",
          { class: "small muted" },
          k.heard ? "Last payment notice from Stripe: " + when(k.heard) : "No payment notices from Stripe yet.",
        ),
        k.moved &&
          h("p", { class: "banner warn" }, "Your app's address has changed, so Stripe is sending notices to the old one."),
        h(
          "div",
          { class: "row" },
          k.moved && button("Tell Stripe the new address", (e) => stripe(e.target, "pay_move", { which: w }, "Done"), "primary"),
          button(
            "Remove this key",
            (e) => {
              if (confirm("Remove the " + w + " key from this website?"))
                stripe(e.target, "pay_key_remove", { which: w }, "Removed");
            },
            "danger",
          ),
        ),
      );
    const key = secret("Starts with rk_" + w + "_", false),
      now = field("Your password", "", { type: "password", autocomplete: "current-password" }),
      err = h("p", { class: "error", role: "alert" }),
      go = h("button", { class: "btn" }, "Check and save");
    return h(
      "form",
      {
        onsubmit: async (e) => {
          e.preventDefault();
          go.disabled = true;
          err.textContent = "Checking with Stripe…";
          try {
            d = await ask("pay_key", { which: w, key: key.box.value, now: now.box.value });
            toast("Key saved");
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
    const now = field("Current password", "", { type: "password", autocomplete: "current-password" }),
      next = field("New password", "", { type: "password", autocomplete: "new-password" });
    const go = button(
      "Change password",
      () =>
        busy(go, async () => {
          await ask("my_password", { now: now.box.value, new: next.box.value });
          now.box.value = next.box.value = "";
          toast("Changed. Your other devices are logged out.");
        }),
      "primary",
    );
    return [
      box(
        "Your login",
        h("div", { class: "row" }, h("span", null, "Logged in as ", h("b", null, BOOT.me.name)), button("Log out", Staff.logOut)),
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
      const pass = field("Current password", "", { type: "password", autocomplete: "current-password" });
      const off = button(
        "Turn off",
        () =>
          busy(off, async () => {
            await ask("totp_off", { now: pass.box.value });
            BOOT.me.totp = false;
            toast("Turned off");
            draw();
          }),
        "danger",
      );
      slot.append(h("p", null, "On. Logging in needs a code from your phone."), pass, off);
    } else {
      const on = button(
        "Set it up",
        () =>
          busy(on, async () => {
            const { key, link: url } = await ask("totp_new", {}),
              code = field("Then type the 6-digit code it shows", "", {
                inputmode: "numeric",
                autocomplete: "one-time-code",
                maxlength: 7,
              }),
              now = field("And your current password", "", { type: "password", autocomplete: "current-password" });
            const go = button(
              "Turn on",
              () =>
                busy(go, async () => {
                  await ask("totp_on", { key, code: code.box.value, now: now.box.value });
                  BOOT.me.totp = true;
                  toast("Two-step login is on");
                  draw();
                }),
              "primary",
            );
            empty(slot).append(
              h("p", null, "In an authenticator app, add an account and type this key:"),
              h("p", null, h("code", { class: "key" }, key.match(/.{4}/g).join(" "))),
              h("p", null, "On your phone? ", h("a", { href: url }, "Open it in your authenticator app"), "."),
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
          "Recommended. After your password, you type a code from an app on your phone, so a stolen password is not enough.",
        ),
        on,
      );
    }
    return box("Two-step login", slot);
  }
  function people() {
    const name = field("Login name", "", { autocomplete: "off", autocapitalize: "none" }),
      pass = field("Password", "", {
        type: "password",
        autocomplete: "new-password",
        help: "At least 10 characters. They can change it here once they log in.",
      }),
      role = field("They are", "staff", {
        choices: [
          ["staff", "Staff: tickets and payments"],
          ["owner", "Owner: settings and deleting too"],
        ],
      }),
      now = field("Your own password", "", {
        type: "password",
        autocomplete: "current-password",
        help: "To check that it is really you adding them.",
      });
    const add = button(
      "Add",
      () =>
        busy(add, async () => {
          d = await ask("user_add", {
            name: name.box.value,
            pass: pass.box.value,
            role: role.box.value,
            now: now.box.value,
          });
          toast("Added");
          draw();
        }),
      "primary",
    );
    return box(
      "People who can log in",
      d.users.map((u) =>
        h(
          "div",
          { class: "row person" },
          h(
            "span",
            null,
            h("b", null, u.name),
            " ",
            h("span", { class: "muted" }, (u.role === "owner" ? "Owner" : "Staff") + (u.totp ? ", two-step on" : "")),
          ),
          u.name !== BOOT.me.name &&
            button(
              "Remove",
              (e) => {
                if (confirm("Remove " + u.name + "? They are logged out at once."))
                  busy(e.target, async () => {
                    d = await ask("user_remove", { name: u.name });
                    draw();
                  });
              },
              "small danger",
            ),
        ),
      ),
      h("details", null, h("summary", null, "Add someone"), name, pass, role, now, add),
    );
  }

  function draw() {
    if (!BOOT.me.owner) return Staff.sidePanel(BOOT.shop, "Your login", ...mine());
    page.at = pages[page.at] ? page.at : "Shop";
    const top = $(".panel-body .tabs") && page.last === page.at ? $(".panel-body").scrollTop : 0;
    page.last = page.at;
    Staff.sidePanel(
      BOOT.shop,
      "Settings",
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
            k,
          ),
        ),
      ),
      ...pages[page.at](),
      h("p", { class: "small muted" }, "Open Repair Tickets " + BOOT.version + ". Free and open source."),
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
