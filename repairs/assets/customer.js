/* The customer's page: find a repair, then follow it. */
"use strict";
(function () {
  const steps = ["received", "diagnosing", "quote_sent", "awaiting_parts", "in_progress", "ready"];
  let v = null;
  const take = (j) => {
    v = j.view;
    ask.code = j.code;
  };

  function find(message) {
    const typed = new URLSearchParams(location.search).get("r") || "";
    const number = field(tr("Repair number"), /^[\w -]{1,20}$/.test(typed) ? typed : "", {
      required: true,
      autocapitalize: "characters",
      autocomplete: "off",
      placeholder: BOOT.prefix + "-",
      dir: "ltr",
    });
    const email = field(tr("Email address"), "", {
      type: "email",
      required: true,
      autocomplete: "email",
      help: tr("The one you gave us"),
    });
    const check = spamCheck("open"),
      err = h("p", { class: "error", role: "alert" }, message),
      go = h("button", { class: "btn primary wide" }, tr("See my repair"));
    const form = h(
      "form",
      { class: "panel narrow" },
      h("h1", null, tr("Check your repair")),
      h("p", { class: "muted" }, tr("See how it's going, send a message or answer a quote.")),
      number,
      email,
      check,
      go,
      err,
      BOOT.request && h("p", null, tr("Need something repaired?") + " ", h("a", { href: "request/" }, tr("Request a repair"))),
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
        ask.code = "1";
        take(await ask("open", { number: number.box.value, email: email.box.value, check: check.token() }));
        draw();
      } catch (x) {
        err.textContent = x.message;
        go.disabled = false;
        check.again();
      }
    });
    shell("", h("div", { class: "center" }, form));
  }
  async function act(btn, action, body, said) {
    await busy(btn, async () => {
      try {
        take(await ask(action, body));
        draw();
        toast(said);
      } catch (e) {
        if (e.kind === "ended") return find(e.message);
        throw e;
      }
    });
  }
  const part = (title, ...kids) => h("section", null, h("h2", null, title), ...kids);

  function draw() {
    const now = v.stage === "completed" ? steps.length : steps.indexOf(v.stage);
    const bills = v.payments.filter((p) => !p.url || p.url !== v.book.booking?.pay); // that one is with the booking
    shell(
      tr("Repairs"),
      h(
        "div",
        { class: "row head" },
        h("div", null, h("div", { class: "muted" }, v.id), h("h1", null, v.device || tr("Your repair"))),
        button(
          tr("Close"),
          async () => {
            // Only say it is closed once the server has closed it.
            try {
              await ask("leave", {});
            } catch (e) {
              if (e.kind !== "ended") return toast(tr("That didn't close. Check your connection and press Close again."), true);
            }
            history.replaceState(null, "", location.pathname);
            find();
          },
          "small",
        ),
      ),
      part(
        tr("Progress"),
        v.stage === "cancelled"
          ? h("p", { class: "banner bad" }, BOOT.stages.cancelled)
          : h(
              "ol",
              { class: "steps" },
              steps.map((k, i) =>
                h(
                  "li",
                  { class: i < now ? "done" : i === now ? "now" : "", "aria-current": i === now ? "step" : null },
                  BOOT.stages[k],
                ),
              ),
            ),
        v.stage !== "cancelled" && h("p", null, tr("Now:") + " ", h("b", null, BOOT.stages[v.stage])),
      ),
      v.quote && quote(),
      (v.book.booking || v.book.can) && part(tr("Your booking"), booking()),
      bills.length > 0 && part(tr("Payments"), bills.map(payment)),
      v.invoices.length > 0 && part(tr("Invoices"), v.invoices.slice().reverse().map(invoice)),
      part(tr("Messages"), messages(), write()),
      BOOT.photos && part(tr("Photos"), photos()),
    );
  }
  function quote() {
    const q = v.quote;
    if (!q.open)
      return part(
        tr("Your quote"),
        h(
          "p",
          { class: "banner " + (q.decision === "approved" ? "good" : "bad") },
          q.decision === "approved"
            ? tr("You approved the quote of {0}.", q.shown)
            : tr("You declined the quote of {0}.", q.shown),
        ),
      );
    const note = h("textarea", { rows: 2, placeholder: tr("Add a note (optional)"), "aria-label": tr("Note") });
    const say = (what, sure) => (e) => {
      if (confirm(sure)) act(e.target, "answer", { what, amount: q.amount, note: note.value }, tr("Thank you. We've been told."));
    };
    return part(
      tr("Your quote"),
      h(
        "div",
        { class: "panel" },
        h("p", { class: "amount" }, q.shown),
        q.taxes.length > 0 && h("p", { class: "small muted" }, q.taxes.join(". ")),
        note,
        h(
          "div",
          { class: "row" },
          button(tr("Approve"), say("approved", tr("Approve this repair for {0}?", q.shown)), "primary"),
          button(tr("Decline"), say("declined", tr("Decline this quote?"))),
        ),
      ),
    );
  }
  function booking() {
    const { booking: b, can, fee } = v.book,
      slot = h("div", { class: "panel" });
    const end = async (e) => {
      if (confirm(b.state === "booked" ? tr("Cancel this booking?") : tr("Give up this time?")))
        act(e.target, "unbook", {}, tr("Your booking is cancelled"));
    };
    function show() {
      empty(slot).append(
        ...[
          !b && h("p", null, tr("You have not booked a time.")),
          b?.state === "booked" &&
            h("p", { class: "booked" }, h("b", null, Times.full(b.start)), " " + tr("to {0}", Times.clock(b.end))),
          b?.state === "booked" && b.note && h("p", { class: "said", dir: "auto" }, b.note),
          b?.state === "held" && h("p", { class: "booked" }, h("b", null, Times.full(b.start))),
          b?.state === "held" &&
            h(
              "p",
              { class: "banner warn" },
              tr("Pay the {0} fee by {1} to keep it. After that, others can book it.", b.amount, Times.until(b.until)),
            ),
          b?.state === "lost" &&
            h(
              "p",
              { class: "banner bad" },
              tr(
                "We have your fee, thank you. It came too late for {0}, and somebody else has that time. Please choose another. There is nothing more to pay for it.",
                Times.full(b.start),
              ),
            ),
          h(
            "div",
            { class: "row" },
            b?.pay && h("a", { class: "btn primary", href: b.pay }, tr("Pay {0} now", b.amount)),
            can &&
              (!b || b.change) &&
              button(
                b && b.state !== "lost" ? tr("Change time") : tr("Choose a time"),
                choose,
                b && b.state !== "lost" ? "" : "primary",
              ),
            b?.state === "booked" && h("a", { class: "btn", href: "index.php?api=ics" }, tr("Add to my calendar")),
            b?.change && b.state !== "lost" && button(tr("Cancel booking"), end),
          ),
          b?.pay &&
            h(
              "p",
              { class: "small muted" },
              tr("You pay on a secure page run by Stripe. This website never sees your card details."),
            ),
          b &&
            !b.change &&
            can &&
            h("p", { class: "small muted" }, tr("To change it this close to the time, send us a message.")),
        ].filter(Boolean),
      );
    }
    async function choose(e) {
      await busy(e.target, async () => {
        const { times } = await ask("times"),
          pick = Times.picker(times);
        const held = b?.state === "held";
        empty(slot).append(
          pick,
          (!held && Times.feeText(fee)) || "",
          h(
            "div",
            { class: "row" },
            button(
              fee && !held ? tr("Book and pay {0}", fee.shown) : tr("Book this time"),
              (x) => {
                if (!pick.start) return toast(tr("Choose a time first."), true);
                busy(x.target, async () => {
                  try {
                    const j = await ask("book", { start: pick.start, fee: fee?.total });
                    take(j);
                    draw();
                    if (j.pay && !held) location.href = j.pay;
                    else toast(tr("Booked"));
                  } catch (err) {
                    if (err.kind === "ended") return find(err.message);
                    if (err.kind === "taken") pick.fresh((await ask("times")).times);
                    throw err;
                  }
                });
              },
              "primary",
            ),
            button(tr("Back"), show),
          ),
        );
      });
    }
    show();
    return slot;
  }
  /** Somebody may have gone off to pay. When they come back, show whether their time is theirs. */
  document.addEventListener("visibilitychange", async () => {
    if (document.visibilityState !== "visible" || v?.book.booking?.state !== "held") return;
    try {
      const j = await ask("me");
      if (j.view && j.view.book.booking?.state !== "held") {
        take(j);
        draw();
      }
    } catch {
      /* it will show when the page is next loaded */
    }
  });
  function payment(p) {
    const paid =
      p.refunded === "all"
        ? tr("Refunded")
        : tr("Paid on {0}{1}", day(p.paid_at), p.refunded ? tr(", {0} refunded", p.refunded) : "");
    return h(
      "div",
      { class: "panel" },
      h(
        "div",
        { class: "row" },
        h("div", null, h("div", null, p.label), h("div", { class: "amount" }, p.amount)),
        p.state === "open"
          ? h("a", { class: "btn primary", href: p.url }, tr("Pay now"))
          : h("span", { class: "tag good" }, paid),
      ),
      p.state === "open" &&
        h(
          "p",
          { class: "small muted" },
          tr("You pay on a secure page run by Stripe. This website never sees your card details."),
        ),
    );
  }
  function invoice(i) {
    return h(
      "div",
      { class: "panel" },
      h(
        "div",
        { class: "row" },
        h(
          "div",
          null,
          h("div", null, i.credit ? tr("Credit note {0}", i.number) : tr("Invoice {0}", i.number)),
          h("div", { class: "amount" }, i.amount),
          h(
            "div",
            { class: "small muted" },
            i.state === "open" ? tr("Pay by {0}", day(Date.parse(i.due + "T12:00") / 1000)) : day(i.made),
          ),
        ),
        i.state === "paid" && h("span", { class: "tag good" }, tr("Paid")),
        i.state === "cancelled" && h("span", { class: "tag" }, tr("Cancelled")),
        h("a", { class: "btn small", href: "index.php?api=invoice&n=" + i.n }, tr("Download PDF")),
      ),
    );
  }
  function messages() {
    return h(
      "ol",
      { class: "history" },
      !v.history.length && h("li", null, tr("Nothing yet. We'll post updates here.")),
      v.history
        .slice()
        .reverse()
        .map((x) =>
          h(
            "li",
            { class: x.mine ? "customer" : "reply" },
            h("div", { class: "small muted" }, day(x.ts) + ", " + (x.mine ? tr("you") : BOOT.shop)),
            x.stage && h("b", null, BOOT.stages[x.stage]),
            x.text && h("div", { class: "said", dir: "auto" }, x.text),
          ),
        ),
    );
  }
  function write() {
    const text = h("textarea", {
      rows: 3,
      maxlength: 2000,
      placeholder: tr("Write us a message"),
      "aria-label": tr("Your message"),
    });
    return h(
      "div",
      null,
      text,
      button(tr("Send message"), (e) => {
        if (text.value.trim()) act(e.target, "message", { text: text.value }, tr("Sent"));
      }),
    );
  }
  function photos() {
    const url = (p, small) => "index.php?api=photo&f=" + p.id + (small ? "&thumb=1" : "");
    const pick = h("input", {
      type: "file",
      accept: "image/jpeg,image/png,image/webp,image/heic,image/heif",
      multiple: true,
      hidden: true,
      onchange: () => {
        send([...pick.files]);
        pick.value = "";
      },
    });
    const drop = h(
      "button",
      { type: "button", class: "dropzone", onclick: () => pick.click() },
      tr("Add photos, up to 15 MB each"),
    );
    async function send(files) {
      drop.disabled = true;
      let sent = 0,
        last = "";
      for (const f of files) {
        drop.textContent = tr("Sending {0}…", f.name);
        try {
          if (f.size > 15 * 1048576) throw new Error(tr("{0} is too big. The limit is 15 MB.", f.name));
          const d = new FormData();
          d.append("file", f);
          take(await ask("upload", d));
          sent++;
        } catch (e) {
          if (e.kind === "ended") return find(e.message);
          last = e.message;
          if (["full", "limit"].includes(e.kind)) break;
        }
      }
      draw();
      if (last) toast(last, true);
      else if (sent) toast(sent === 1 ? tr("Photo sent") : tr("{0} photos sent", sent));
    }
    return h(
      "div",
      null,
      v.photos.length > 0 &&
        h(
          "div",
          { class: "files" },
          v.photos.map((p) =>
            h(
              "figure",
              null,
              h(
                "a",
                { href: url(p), target: "_blank", rel: "noopener", title: p.name },
                p.thumb ? h("img", { src: url(p, true), alt: p.name, loading: "lazy" }) : h("span", null, p.name),
              ),
            ),
          ),
        ),
      drop,
      pick,
    );
  }

  (async () => {
    try {
      const j = await ask("me");
      const typed = (new URLSearchParams(location.search).get("r") || "").toUpperCase();
      if (j.view && (!typed || typed === j.view.id)) {
        take(j);
        draw();
      } else find();
    } catch {
      find();
    }
  })();
})();
