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

  // Booking a time, if the shop takes bookings.
  const some = Object.keys(BOOT.times).length > 0;
  const slots =
    BOOT.book.on &&
    some &&
    Times.picker(BOOT.times, (start) => {
      go.textContent = start && BOOT.fee ? tr("Send my request and pay {0}", BOOT.fee.shown) : tr("Send my request");
    });
  const book =
    BOOT.book.on &&
    (some || BOOT.must) &&
    h(
      "fieldset",
      { class: "box" },
      h("legend", null, BOOT.must && some ? tr("Choose a time") : tr("Choose a time (optional)")),
      some ? slots : h("p", null, tr("There are no free times at the moment. Send your request and we'll arrange one with you.")),
      BOOT.bookNote && h("p", { class: "said small", dir: "auto" }, BOOT.bookNote),
      some && Times.feeText(BOOT.fee),
    );
  let asked = Date.now();
  async function refresh() {
    if (!slots || document.visibilityState !== "visible" || Date.now() - asked < 60000) return;
    asked = Date.now();
    try {
      slots.fresh((await ask("times")).times);
    } catch {
      /* the ones shown will do, as the time is checked when it is sent */
    }
  }
  document.addEventListener("visibilitychange", refresh);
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
    book,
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
    if (slots && BOOT.must && !slots.start) {
      err.textContent = tr("Please choose a time.");
      slots.scrollIntoView({ block: "center" });
      return;
    }
    go.disabled = true;
    try {
      const j = await ask("send", {
        ...Object.fromEntries(Object.entries(f).map(([k, x]) => [k, x.box.value])),
        website: $("input", trap).value,
        made: BOOT.made,
        check: check.token(),
        ...(slots?.start && { start: slots.start, fee: BOOT.fee?.total }),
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
            j.booking && h("p", null, j.pay ? tr("We are holding this time for you:") : tr("You are booked in:")),
            j.booking && h("p", { class: "booked" }, h("b", null, Times.full(j.booking.start))),
            j.pay &&
              h(
                "p",
                { class: "banner warn" },
                tr("Pay the {0} fee by {1} to keep it. After that, others can book it.", j.amount, Times.until(j.booking.until)),
              ),
            j.pay && h("a", { class: "btn primary wide", href: j.pay }, tr("Pay {0} now", j.amount)),
            j.why && h("p", { class: "banner bad" }, tr("Your request is in, but your time is not booked.") + " " + j.why),
            j.why && h("p", null, tr("You can choose a time on your repair page.")),
            h(
              "a",
              { class: "btn wide" + (j.pay ? "" : " primary"), href: "../" },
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
