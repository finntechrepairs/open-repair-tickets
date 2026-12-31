/* First-time setup. */
"use strict";
(function () {
  const names = {
    gbp: "British pound",
    eur: "Euro",
    usd: "US dollar",
    cad: "Canadian dollar",
    aud: "Australian dollar",
    nzd: "New Zealand dollar",
    sgd: "Singapore dollar",
    hkd: "Hong Kong dollar",
    chf: "Swiss franc",
    sek: "Swedish krona",
    nok: "Norwegian krone",
    dkk: "Danish krone",
    pln: "Polish zloty",
    czk: "Czech koruna",
    ron: "Romanian leu",
    mxn: "Mexican peso",
    brl: "Brazilian real",
    zar: "South African rand",
    myr: "Malaysian ringgit",
    aed: "UAE dirham",
    inr: "Indian rupee",
  };
  const code = field("Setup code", "", { required: true, autocomplete: "off", help: "The one you put in config.php" });
  const shop = field("Shop name", "", { required: true, maxlength: 80 });
  const email = field("Shop email address", "", {
    type: "email",
    required: true,
    help: "Alerts come here, and customers' replies go here",
  });
  // Nothing is chosen to begin with, so no shop ends up in the wrong currency by leaving this alone.
  const currency = field("Currency", "", {
    required: true,
    choices: [["", "Choose your currency"]].concat(
      Object.keys(BOOT.currencies)
        .map((c) => [c, names[c] + " (" + c.toUpperCase() + ", " + BOOT.currencies[c] + ")"])
        .sort((a, b) => a[1].localeCompare(b[1])),
    ),
    help: "Shown on quotes, bills and emails. You can change it later under Settings.",
  });
  const name = field("Your login name", "", { required: true, autocomplete: "username", autocapitalize: "none" });
  const pass = field("Your password", "", {
    type: "password",
    required: true,
    minlength: BOOT.min,
    autocomplete: "new-password",
    help: "At least " + BOOT.min + " characters",
  });
  const data = field("Data folder (optional)", "", {
    spellcheck: "false",
    help: "Where tickets and photos are kept. Leave this empty and a new folder is made just outside your website. Fill it in only if your host tells you to use another place.",
  });
  const err = h("p", { class: "error", role: "alert" }),
    go = h("button", { class: "btn primary wide" }, "Set up");
  const form = h(
    "form",
    { class: "panel narrow" },
    h("h1", null, "Set up your repair tickets"),
    code,
    shop,
    email,
    currency,
    name,
    pass,
    data,
    !BOOT.photos &&
      h("p", { class: "muted" }, 'This server has no "gd" extension, so photos will work but without small previews.'),
    go,
    err,
  );
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    go.disabled = true;
    err.textContent = "";
    try {
      const j = await ask("go", {
        code: code.box.value,
        shop: shop.box.value,
        email: email.box.value,
        currency: currency.box.value,
        name: name.box.value,
        pass: pass.box.value,
        data: data.box.value,
        url: location.origin + location.pathname.replace(/setup\/(index\.php)?$/, ""),
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
      });
      if (j.saved) return location.replace("../staff/");
      empty(form).append(
        h("h1", null, "One last step"),
        h("p", null, "The web server is not allowed to change config.php. Replace everything in that file with this:"),
        h("pre", null, j.config),
        h("p", null, h("a", { class: "btn primary wide", href: "../staff/" }, "I've done that")),
      );
    } catch (x) {
      err.textContent = x.message;
      go.disabled = false;
    }
  });
  document.body.append(h("div", { class: "center" }, form));
  code.box.focus();
})();
