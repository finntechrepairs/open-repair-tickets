/* The "Card payments" box in a ticket. Shown only when Stripe is set up. */
"use strict";
const Payments = (function () {
  const newId = () => Array.from(crypto.getRandomValues(new Uint8Array(8)), (b) => b.toString(16).padStart(2, "0")).join("");

  let refresh = null;

  /** Returns a function that gives the fee the customer has paid, if they have. */
  async function draw(t, slot) {
    refresh = null;
    let mode = "off",
      items = [],
      editing = false;
    const paidFee = () =>
      items.find((i) => i.kind === "fee" && i.state === "paid" && i.refunded < i.amount && i.symbol === BOOT.symbol);
    const list = h("div"),
      b = Staff.box(tr("Card payments"), list);
    async function run(btn, action, body, said) {
      await busy(btn, async () => {
        try {
          const j = await ask(action, { id: t.id, ...body });
          mode = j.mode;
          items = j.items;
          toast(
            j.note || (j.emailed === false ? tr("Made, but the email did not send. Press Email again.") : said),
            j.emailed === false,
          );
        } catch (e) {
          oops(e);
          try {
            ({ mode, items } = await ask("pay_list", { id: t.id }));
          } catch {
            /* keep what is shown */
          }
        }
        show();
        Staff.load();
        Invoices.again();
      });
    }
    const mine = () => (mode === "test" ? tr("yourself a test") : t.customer.email);
    function ready() {
      if (t.customer.email) return true;
      toast(tr("Add the customer's email address first."), true);
      return false;
    }

    // The fee as the customer pays it: with tax, if the shop charges tax on it.
    const feeLines = [{ p: BOOT.fee.amount, t: BOOT.fee.taxed && t.taxed !== 0 }];
    const fee = Invoices.work(feeLines).total;
    function show() {
      editing = false;
      const waiting = (k) => items.some((i) => i.kind === k && ["open", "making"].includes(i.state));
      const feeDone = waiting("fee") || items.some((i) => i.kind === "fee" && i.state === "paid" && i.refunded < i.amount);
      empty(list).append(
        ...[
          mode === "test" &&
            h("p", { class: "banner warn" }, tr("Test mode. No real money moves, and the emails come to you, not the customer.")),
          ...items.slice().reverse().map(row),
          mode !== "off" &&
            h(
              "div",
              { class: "row" },
              BOOT.fee.amount > 0 &&
                !feeDone &&
                button(
                  tr("Ask for the {0} ({1})", BOOT.fee.label.toLowerCase(), money(fee)),
                  (e) => {
                    if (ready() && confirm(tr("Email {0} a link to pay {1}?", mine(), money(fee))))
                      run(e.target, "pay_ask", { kind: "fee", pid: newId(), total: fee }, tr("Sent"));
                  },
                  items.length ? "" : "primary",
                ),
              !waiting("bill") && !(mode === "live" && Invoices.made()) && button(tr("Make the bill"), bill),
            ),
        ].filter(Boolean),
      );
    }
    function row(i) {
      const amount = money(i.amount, i.symbol);
      const [word, tone] = i.disputed
        ? [tr("Disputed"), "bad"]
        : i.state === "paid"
          ? i.refunded >= i.amount
            ? [tr("Refunded"), "warn"]
            : i.refunded
              ? [tr("{0} refunded", money(i.refunded, i.symbol)), "warn"]
              : [tr("Paid"), "good"]
          : { open: [tr("Waiting to be paid"), "warn"], making: [tr("Not finished"), "bad"], void: [tr("Cancelled"), ""] }[
              i.state
            ];
      const facts = [
        i.number,
        i.state === "paid"
          ? tr("paid {0}", when(i.paid_at))
          : i.emailed
            ? tr("emailed {0}", when(i.emailed))
            : i.state === "open" && tr("not emailed yet"),
      ]
        .filter(Boolean)
        .join(", ");
      const again = (action, said) => (e) => run(e.target, action, { pid: i.id }, said);
      return h(
        "div",
        { class: "payment" },
        h("div", { class: "row" }, h("b", null, i.label + " " + amount), h("span", { class: "tag " + tone }, word)),
        facts && h("div", { class: "small muted" }, facts),
        i.kind === "bill" &&
          h(
            "ul",
            { class: "small muted" },
            i.lines.map((l) => h("li", null, l.d + ": " + money(l.p, i.symbol))),
            i.tax_mode === "in" && Invoices.includes(i.taxes).map((x) => h("li", null, x)),
          ),
        i.error && h("p", { class: "small bad-text" }, i.error),
        i.disputed &&
          h("p", { class: "small bad-text" }, tr("The customer's bank is reversing this. Reply in Stripe before its deadline.")),
        h(
          "div",
          { class: "row" },
          i.state === "making" && button(tr("Try again"), again("pay_retry", tr("Sent")), "small primary"),
          i.state === "open" && button(i.emailed ? tr("Email again") : tr("Email it"), again("pay_email", tr("Sent")), "small"),
          i.state === "open" &&
            button(
              tr("Copy link"),
              async () => {
                try {
                  const { link } = await ask("pay_link", { id: t.id, pid: i.id });
                  try {
                    await navigator.clipboard.writeText(link);
                    toast(tr("Link copied"));
                  } catch {
                    prompt(tr("Copy this link:"), link);
                  }
                } catch (e) {
                  oops(e);
                }
              },
              "small",
            ),
          ["open", "paid"].includes(i.state) && button(tr("Check with Stripe"), again("pay_check", tr("Up to date")), "small"),
          i.state === "paid" &&
            i.live &&
            h(
              "a",
              {
                class: "btn small",
                href: "https://dashboard.stripe.com/invoices/" + i.invoice,
                target: "_blank",
                rel: "noopener noreferrer",
              },
              tr("Refund or view in Stripe"),
            ),
          ["open", "making"].includes(i.state) &&
            button(
              tr("Cancel"),
              (e) => {
                if (confirm(tr("Cancel this {0} request? The customer's link will stop working.", amount)))
                  run(e.target, "pay_cancel", { pid: i.id }, tr("Cancelled"));
              },
              "small danger",
            ),
        ),
      );
    }

    /* The bill starts from what is on the ticket, and a person checks it. */
    function bill() {
      const ed = Invoices.editor(t, { many: false, fee: paidFee() }),
        pid = newId();
      editing = true;
      empty(list).append(
        h("p", { class: "small muted" }, tr("Check every line. This is what the customer sees and pays.")),
        ...ed.node.filter(Boolean),
        h(
          "div",
          { class: "row" },
          button(
            tr("Send this bill"),
            (e) => {
              const lines = ready() && ed.send();
              if (!lines) return;
              const total = ed.result().total;
              if (confirm(tr("Email {0} a bill for {1}?", mine(), money(total))))
                run(e.target, "pay_ask", { kind: "bill", pid, lines, total }, tr("Sent"));
            },
            "primary",
          ),
          button(tr("Back"), show),
        ),
      );
    }
    refresh = () => {
      if (!editing) show();
    };
    try {
      ({ mode, items } = await ask("pay_list", { id: t.id }));
    } catch (e) {
      list.append(h("p", { class: "small bad-text" }, e.message));
      slot.append(b);
      return paidFee;
    }
    if (!slot.isConnected || (mode === "off" && !items.length)) return paidFee; // a shop that does not use Stripe never sees this box
    show();
    slot.append(b);
    return paidFee;
  }
  return { draw, again: () => refresh?.() };
})();
