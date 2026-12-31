/* The "Card payments" box in a ticket. Shown only when Stripe is set up. */
"use strict";
const Payments = (function () {
  const newId = () => Array.from(crypto.getRandomValues(new Uint8Array(8)), (b) => b.toString(16).padStart(2, "0")).join("");

  async function draw(t, slot) {
    let mode = "off",
      items = [];
    const list = h("div"),
      b = Staff.box("Card payments", list);
    async function run(btn, action, body, said) {
      await busy(btn, async () => {
        try {
          const j = await ask(action, { id: t.id, ...body });
          mode = j.mode;
          items = j.items;
          toast(
            j.note || (j.emailed === false ? "Made, but the email did not send. Press Email again." : said),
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
      });
    }
    const mine = () => (mode === "test" ? "yourself a test" : t.customer.email);
    function ready() {
      if (t.customer.email) return true;
      toast("Add the customer's email address first.", true);
      return false;
    }

    function show() {
      const waiting = (k) => items.some((i) => i.kind === k && ["open", "making"].includes(i.state));
      const feeDone = waiting("fee") || items.some((i) => i.kind === "fee" && i.state === "paid" && i.refunded < i.amount);
      empty(list).append(
        ...[
          mode === "test" &&
            h("p", { class: "banner warn" }, "Test mode. No real money moves, and the emails come to you, not the customer."),
          ...items.slice().reverse().map(row),
          mode !== "off" &&
            h(
              "div",
              { class: "row" },
              BOOT.fee.amount > 0 &&
                !feeDone &&
                button(
                  "Ask for the " + BOOT.fee.label.toLowerCase() + " (" + money(BOOT.fee.amount) + ")",
                  (e) => {
                    if (ready() && confirm("Email " + mine() + " a link to pay " + money(BOOT.fee.amount) + "?"))
                      run(e.target, "pay_ask", { kind: "fee", pid: newId() }, "Sent");
                  },
                  items.length ? "" : "primary",
                ),
              !waiting("bill") && button("Make the bill", bill),
            ),
        ].filter(Boolean),
      );
    }
    function row(i) {
      const amount = money(i.amount, i.symbol);
      const [word, tone] = i.disputed
        ? ["Disputed", "bad"]
        : i.state === "paid"
          ? i.refunded >= i.amount
            ? ["Refunded", "warn"]
            : i.refunded
              ? [money(i.refunded, i.symbol) + " refunded", "warn"]
              : ["Paid", "good"]
          : { open: ["Waiting to be paid", "warn"], making: ["Not finished", "bad"], void: ["Cancelled", ""] }[i.state];
      const facts = [
        i.number,
        i.state === "paid"
          ? "paid " + when(i.paid_at)
          : i.emailed
            ? "emailed " + when(i.emailed)
            : i.state === "open" && "not emailed yet",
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
          ),
        i.error && h("p", { class: "small bad-text" }, i.error),
        i.disputed &&
          h("p", { class: "small bad-text" }, "The customer's bank is reversing this. Reply in Stripe before its deadline."),
        h(
          "div",
          { class: "row" },
          i.state === "making" && button("Try again", again("pay_retry", "Sent"), "small primary"),
          i.state === "open" && button(i.emailed ? "Email again" : "Email it", again("pay_email", "Sent"), "small"),
          i.state === "open" &&
            button(
              "Copy link",
              async () => {
                try {
                  const { link } = await ask("pay_link", { id: t.id, pid: i.id });
                  try {
                    await navigator.clipboard.writeText(link);
                    toast("Link copied");
                  } catch {
                    prompt("Copy this link:", link);
                  }
                } catch (e) {
                  oops(e);
                }
              },
              "small",
            ),
          ["open", "paid"].includes(i.state) && button("Check with Stripe", again("pay_check", "Up to date"), "small"),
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
              "Refund or view in Stripe",
            ),
          ["open", "making"].includes(i.state) &&
            button(
              "Cancel",
              (e) => {
                if (confirm("Cancel this " + amount + " request? The customer's link will stop working."))
                  run(e.target, "pay_cancel", { pid: i.id }, "Cancelled");
              },
              "small danger",
            ),
        ),
      );
    }

    /* The bill starts from what is on the ticket, and a person checks it. */
    function bill() {
      const rows = [],
        lines = h("div"),
        total = h("b"),
        hint = h("p", { class: "small warn-text" }),
        pid = newId();
      const sum = () => rows.reduce((s, r) => s + (readMoney(r.p.value) || 0), 0);
      function count() {
        const s = sum(),
          q = t.quote;
        total.textContent = money(s);
        hint.textContent =
          q != null && q !== s
            ? "You quoted " + money(q) + ", so this is " + money(Math.abs(s - q)) + (s > q ? " more." : " less.")
            : "";
      }
      function add(d = "", p = null) {
        const r = {
          d: h("input", { value: d, placeholder: "What it's for", "aria-label": "What it's for", maxlength: 200 }),
          p: h("input", { value: plain(p), placeholder: "Amount", "aria-label": "Amount", inputmode: "decimal", oninput: count }),
        };
        const line = h(
          "div",
          { class: "bill-line" },
          r.d,
          r.p,
          h(
            "button",
            {
              type: "button",
              class: "btn small",
              "aria-label": "Remove line",
              onclick: () => {
                rows.splice(rows.indexOf(r), 1);
                line.remove();
                count();
              },
            },
            "×",
          ),
        );
        rows.push(r);
        lines.append(line);
        count();
        return r;
      }
      if (t.labour) add("Labour", t.labour);
      t.parts.forEach((p) => p.cost && add(p.name + (p.qty > 1 ? " x" + p.qty : ""), p.cost * p.qty));
      if (t.postage) add("Return postage", t.postage);
      if (!rows.length) add(t.quote ? "Repair" : "", t.quote);
      const fee = items.find((i) => i.kind === "fee" && i.state === "paid" && i.refunded < i.amount && i.symbol === BOOT.symbol);
      const less =
        fee &&
        button(
          "Take off the " + money(fee.amount - fee.refunded) + " already paid",
          () => {
            add("Less " + fee.label.toLowerCase() + " already paid", fee.refunded - fee.amount);
            less.remove();
          },
          "small",
        );
      empty(list).append(
        h("p", { class: "small muted" }, "Check every line. This is what the customer sees and pays."),
        lines,
        h(
          "div",
          { class: "row" },
          button("Add a line", () => add().d.focus(), "small"),
          less || "",
        ),
        h("p", { class: "row total" }, h("span", null, "Total"), total),
        hint,
        h(
          "div",
          { class: "row" },
          button(
            "Send this bill",
            (e) => {
              if (!ready()) return;
              const send = rows.map((r) => ({ d: r.d.value.trim(), p: readMoney(r.p.value) }));
              if (!send.length || send.some((l) => !l.d || !l.p))
                return toast("Every line needs a description and an amount.", true);
              if (confirm("Email " + mine() + " a bill for " + money(sum()) + "?"))
                run(e.target, "pay_ask", { kind: "bill", pid, lines: send }, "Sent");
            },
            "primary",
          ),
          button("Back", show),
        ),
      );
    }
    try {
      ({ mode, items } = await ask("pay_list", { id: t.id }));
    } catch (e) {
      list.append(h("p", { class: "small bad-text" }, e.message));
      slot.append(b);
      return;
    }
    if (mode === "off" && !items.length) return; // a shop that does not use Stripe never sees this box
    show();
    slot.append(b);
  }
  return { draw };
})();
