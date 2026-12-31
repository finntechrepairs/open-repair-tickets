/* The "request a repair" form. */
"use strict";
(function () {
  const pick = (list) => [["", tr("Choose…")], ...list.map((x) => [x, x])];
  const f = {
    name: field(tr("Your name"), "", { required: true, maxlength: 120, autocomplete: "name" }),
    email: field(tr("Email address"), "", { type: "email", required: true, autocomplete: "email" }),
    phone: field(tr("Phone (optional)"), "", { type: "tel", maxlength: 40, autocomplete: "tel" }),
    type: field(tr("What is it?"), "", { required: true, choices: pick(BOOT.devices) }),
    model: field(tr("Make and model"), "", { required: true, maxlength: 160 }),
    serial: field(tr("Serial number (optional)"), "", { maxlength: 80, autocomplete: "off" }),
    fault: field(tr("What's wrong with it?"), "", { area: true, rows: 5, required: true, maxlength: 5000 }),
    value: field(tr("Roughly what is it worth? (optional)"), "", {
      inputmode: "decimal",
      placeholder: BOOT.symbol,
      help: tr("Helps us choose the right cover if we send it back"),
    }),
  };
  if (BOOT.returns.length)
    f.return = field(tr("How would you like it back?"), "", { required: true, choices: pick(BOOT.returns) });
  const trap = h(
    "div",
    { class: "trap", "aria-hidden": "true" },
    field(tr("Website"), "", { tabindex: -1, autocomplete: "off", name: "website" }),
  );
  const check = spamCheck("request"),
    err = h("p", { class: "error", role: "alert" }),
    go = h("button", { class: "btn primary wide" }, tr("Send my request"));
  const form = h(
    "form",
    { class: "panel" },
    f.name,
    f.email,
    f.phone,
    f.type,
    f.model,
    f.serial,
    f.fault,
    f.value,
    f.return,
    trap,
    check,
    go,
    err,
  );
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    err.textContent = "";
    if (check.on && !check.token()) {
      err.textContent = tr("Please complete the spam check first.");
      return;
    }
    go.disabled = true;
    try {
      const j = await ask("send", {
        ...Object.fromEntries(Object.entries(f).map(([k, x]) => [k, x.box.value])),
        website: $("input", trap).value,
        made: BOOT.made,
        check: check.token(),
      });
      shell(
        "",
        h(
          "div",
          { class: "center" },
          h(
            "div",
            { class: "panel narrow" },
            h("h1", null, tr("Thank you")),
            h("p", null, tr("Your repair number is")),
            h("p", { class: "amount" }, j.id),
            h(
              "p",
              { class: "muted" },
              j.emailed
                ? tr("We've emailed it to you too. We'll be in touch.")
                : tr("Please write it down, as our email to you did not send."),
            ),
            h(
              "a",
              { class: "btn primary wide", href: "../" },
              BOOT.photos ? tr("See my repair and add photos") : tr("See my repair"),
            ),
          ),
        ),
      );
      scrollTo(0, 0);
    } catch (x) {
      err.textContent = x.message;
      go.disabled = false;
      check.again();
    }
  });
  shell(
    "",
    h("h1", null, tr("Request a repair")),
    BOOT.intro && h("p", { class: "said", dir: "auto" }, BOOT.intro),
    h("p", null, tr("Already have a repair number?") + " ", h("a", { href: "../" }, tr("Check your repair"))),
    form,
  );
})();
