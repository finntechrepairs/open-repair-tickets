/* First-time setup. */
"use strict";
(function () {
  const names = {
    gbp: tr("British pound"),
    eur: tr("Euro"),
    usd: tr("US dollar"),
    cad: tr("Canadian dollar"),
    aud: tr("Australian dollar"),
    nzd: tr("New Zealand dollar"),
    sgd: tr("Singapore dollar"),
    hkd: tr("Hong Kong dollar"),
    chf: tr("Swiss franc"),
    sek: tr("Swedish krona"),
    nok: tr("Norwegian krone"),
    dkk: tr("Danish krone"),
    pln: tr("Polish zloty"),
    czk: tr("Czech koruna"),
    ron: tr("Romanian leu"),
    mxn: tr("Mexican peso"),
    brl: tr("Brazilian real"),
    zar: tr("South African rand"),
    myr: tr("Malaysian ringgit"),
    aed: tr("UAE dirham"),
    inr: tr("Indian rupee"),
    dzd: tr("Algerian dinar"),
  };
  const language = field(tr("Language"), BOOT.language, {
    choices: Object.entries(BOOT.languages),
    help: tr("For your pages, your customers' pages and the emails they get. You can change it later under Settings."),
  });
  language.box.addEventListener("change", () => location.replace("?lang=" + encodeURIComponent(language.box.value)));
  const code = field(tr("Setup code"), "", { required: true, autocomplete: "off", help: tr("The one you put in config.php") });
  const shop = field(tr("Shop name"), "", { required: true, maxlength: 80 });
  const email = field(tr("Shop email address"), "", {
    type: "email",
    required: true,
    help: tr("Alerts come here, and customers' replies go here"),
  });
  // Nothing is chosen to begin with, so no shop ends up in the wrong currency by leaving this alone.
  const currency = field(tr("Currency"), "", {
    required: true,
    choices: [["", tr("Choose your currency")]].concat(
      Object.keys(BOOT.currencies)
        .map((c) => [c, names[c] + " (" + c.toUpperCase() + ", " + BOOT.currencies[c] + ")"])
        .sort((a, b) => a[1].localeCompare(b[1])),
    ),
    help: tr("Shown on quotes, bills and emails. You can change it later under Settings."),
  });
  const name = field(tr("Your login name"), "", { required: true, autocomplete: "username", autocapitalize: "none" });
  const pass = field(tr("Your password"), "", {
    type: "password",
    required: true,
    minlength: BOOT.min,
    autocomplete: "new-password",
    help: tr("At least {0} characters", BOOT.min),
  });
  const data = field(tr("Data folder (optional)"), "", {
    spellcheck: "false",
    help: tr(
      "Where tickets and photos are kept. Leave this empty and a new folder is made just outside your website. Fill it in only if your host tells you to use another place.",
    ),
  });
  const err = h("p", { class: "error", role: "alert" }),
    go = h("button", { class: "btn primary wide" }, tr("Set up"));
  const form = h(
    "form",
    { class: "panel narrow" },
    h("h1", null, tr("Set up your repair tickets")),
    language,
    code,
    shop,
    email,
    currency,
    name,
    pass,
    data,
    !BOOT.photos &&
      h("p", { class: "muted" }, tr('This server has no "gd" extension, so photos will work but without small previews.')),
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
        language: language.box.value,
        name: name.box.value,
        pass: pass.box.value,
        data: data.box.value,
        url: location.origin + location.pathname.replace(/setup\/(index\.php)?$/, ""),
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
      });
      if (j.saved) return location.replace("../staff/");
      empty(form).append(
        h("h1", null, tr("One last step")),
        h("p", null, tr("The web server is not allowed to change config.php. Replace everything in that file with this:")),
        h("pre", null, j.config),
        h("p", null, h("a", { class: "btn primary wide", href: "../staff/" }, tr("I've done that"))),
      );
    } catch (x) {
      err.textContent = x.message;
      go.disabled = false;
    }
  });
  document.body.append(h("div", { class: "center" }, form));
  code.box.focus();
})();
