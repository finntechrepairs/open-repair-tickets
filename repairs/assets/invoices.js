/* Tax, the lines of a bill or an invoice, the "Invoice" box in a ticket, and the owner's list of invoices. */
"use strict";
const Invoices = (function () {
  const newId = () => Array.from(crypto.getRandomValues(new Uint8Array(8)), (b) => b.toString(16).padStart(2, "0")).join("");

  /* ---- tax: the same sums as lib/tax.php, which has the last word ---- */
  const WHOLE = 100000; // rates are thousandths of a percent
  const percent = (r) => String(r / 1000) + "%";
  /** A word in the middle of a sentence. German and others keep their capital letters. */
  const mid = (s) => (document.documentElement.lang === "en" ? s.toLowerCase() : s);
  const taxName = (t) => t.name + " " + percent(t.rate);
  /** Each line has p, its amount, t, whether it is taxed, and perhaps q, how many. */
  function work(lines) {
    const on = BOOT.tax.on,
      inside = BOOT.tax.mode === "in";
    let taxed = 0,
      rest = 0,
      any = false;
    for (const l of lines) {
      const n = l.p * (l.q || 1);
      if (on && l.t !== false) {
        taxed += n;
        any = true;
      } else rest += n;
    }
    const rates = any ? BOOT.tax.rates : [],
      whole = WHOLE + (inside ? rates.reduce((s, r) => s + r.rate, 0) : 0);
    const taxes = rates.map((r) => ({
      name: r.name,
      rate: r.rate,
      amount: Math.sign(taxed) * Math.floor((2 * Math.abs(taxed) * r.rate + whole) / (2 * whole)),
    }));
    const tax = taxes.reduce((s, t) => s + t.amount, 0),
      total = taxed + rest + (inside ? 0 : tax);
    return { taxed: any, net: total - tax, taxes, tax, total };
  }
  /** The same for a quote, of which only some may be taxed. */
  const workQuote = (quote, taxed) =>
    work([
      ...(taxed === 0 && quote !== 0 ? [] : [{ p: taxed ?? quote, t: true }]),
      ...(taxed == null ? [] : [{ p: quote - taxed, t: false }]),
    ]);
  const includes = (taxes) => taxes.map((t) => tr("Includes {0}: {1}", taxName(t), money(t.amount)));

  /* ---- the lines of a bill or an invoice ---- */

  /** Lines to fill in, starting from what is on the ticket. fee is the Stripe fee already paid, if there is one. */
  function editor(t, { many, fee }) {
    const rows = [],
      lines = h("div"),
      sums = h("div"),
      hint = h("p", { class: "small warn-text" }),
      wide = many || BOOT.tax.on;
    const quoted = t.price ? t.price.total : t.quote;
    const read = () =>
      rows.map((r) => ({
        d: r.d.value.trim(),
        p: readMoney(r.p.value),
        q: r.q ? Number(r.q.value) || 0 : 1,
        t: r.t ? r.t.checked : true,
      }));
    const result = () => work(read().map((l) => ({ ...l, p: l.p || 0 })));
    function count() {
      const w = result();
      empty(sums).append(
        ...(w.taxed
          ? [
              h("p", { class: "row small" }, h("span", null, tr("Total before tax")), h("span", null, money(w.net))),
              ...w.taxes.map((x) =>
                h("p", { class: "row small" }, h("span", null, taxName(x)), h("span", null, money(x.amount))),
              ),
            ]
          : []),
        h("p", { class: "row total" }, h("span", null, tr("Total")), h("b", null, money(w.total))),
      );
      hint.textContent =
        quoted != null && quoted !== w.total
          ? w.total > quoted
            ? tr("You quoted {0}, so this is {1} more.", money(quoted), money(w.total - quoted))
            : tr("You quoted {0}, so this is {1} less.", money(quoted), money(quoted - w.total))
          : "";
    }
    function add(d = "", p = null, q = 1, taxed = t.taxed !== 0) {
      const r = {
        d: h("input", { value: d, placeholder: tr("What it's for"), "aria-label": tr("What it's for"), maxlength: 200 }),
        p: h("input", {
          value: plain(p),
          placeholder: many ? tr("Price each") : tr("Amount"),
          "aria-label": many ? tr("Price each") : tr("Amount"),
          inputmode: "decimal",
          oninput: count,
        }),
        q: many && h("input", { type: "number", min: 1, max: 999, value: q, "aria-label": tr("How many"), oninput: count }),
        t: BOOT.tax.on && h("input", { type: "checkbox", checked: taxed, onchange: count }),
      };
      const line = h(
        "div",
        { class: wide ? "bill-line more" : "bill-line" },
        r.d,
        r.q,
        r.p,
        r.t && h("label", { class: "tick" }, r.t, tr("Tax")),
        h(
          "button",
          {
            type: "button",
            class: "btn small",
            "aria-label": tr("Remove line"),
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
    /** One line for the quoted price, or two when only some of it is taxed. */
    function asQuoted() {
      const some = BOOT.tax.on && t.taxed > 0 && t.taxed < t.quote;
      add(t.quote ? tr("Repair") : "", some ? t.taxed : t.quote);
      if (some) add(tr("Repair, not taxed"), t.quote - t.taxed, 1, false);
    }
    if (t.labour) add(tr("Labour"), t.labour);
    for (const p of t.parts) {
      if (!p.cost) continue;
      if (many) add(p.name, p.cost, p.qty);
      else add(p.name + (p.qty > 1 ? " x" + p.qty : ""), p.cost * p.qty);
    }
    if (t.postage) add(tr("Return postage"), t.postage);
    const start = rows.length > 0;
    if (!start) asQuoted();
    const swap =
      start &&
      t.quote > 0 &&
      button(
        tr("Use the quoted price instead"),
        () => {
          rows.length = 0;
          empty(lines);
          asQuoted();
          swap.remove();
        },
        "small",
      );
    const left = fee ? fee.amount - fee.refunded : 0;
    const less =
      fee &&
      button(
        tr("Take off the {0} already paid", money(left)),
        () => {
          // Where tax goes on top, lines are before tax, so what is taken off has to be too.
          const before = BOOT.tax.on && BOOT.tax.mode === "on" && fee.tax ? Math.round((fee.net * left) / fee.amount) : left;
          add(tr("Less {0} already paid", fee.label.toLowerCase()), -before, 1, !!fee.tax);
          less.remove();
        },
        "small",
      );
    return {
      node: [
        lines,
        h(
          "div",
          { class: "row" },
          button(tr("Add a line"), () => add().d.focus(), "small"),
          swap,
          less,
        ),
        sums,
        hint,
      ],
      result,
      /** The lines to send, or null after saying what is missing. */
      send() {
        const l = read();
        if (!l.length || l.some((x) => !x.d || !x.p || !Number.isInteger(x.q) || x.q < 1)) {
          toast(tr("Every line needs a description and an amount."), true);
          return null;
        }
        return l;
      },
    };
  }

  /* ---- the box in a ticket ---- */
  let refresh = null,
    made = false;
  const file = (id, n) => "index.php?api=inv_pdf&id=" + encodeURIComponent(id) + "&n=" + n;

  /** fee gives the Stripe fee already paid, when somebody starts an invoice. */
  async function draw(t, slot, fee) {
    refresh = null;
    made = false;
    let items = [],
      billed = false,
      editing = false;
    const list = h("div"),
      b = Staff.box(tr("Invoice"), list);
    const take = (j) => {
      items = j.items;
      billed = j.billed;
      made = items.some((i) => i.kind === "invoice" && i.state !== "cancelled");
    };
    try {
      take(await ask("inv_show", { id: t.id }));
      if (!slot.isConnected) return; // the ticket has been closed or drawn again since
    } catch (e) {
      list.append(h("p", { class: "small bad-text" }, e.message));
      slot.append(b);
      return;
    }
    if (!BOOT.invoices && !items.length) return; // a shop that does not make its own never sees this box
    async function run(btn, action, body, said) {
      await busy(btn, async () => {
        const j = await ask(action, { id: t.id, ...body });
        take(j);
        toast(
          j.emailed === false ? tr("Saved, but the email did not send. Check your email settings.") : said,
          j.emailed === false,
        );
        show();
        Staff.changed(j.ticket);
        Payments.again();
      });
    }
    const word = (i) =>
      i.kind === "credit"
        ? ["", ""]
        : i.state === "cancelled"
          ? [tr("Cancelled"), ""]
          : i.total === 0
            ? [tr("Nothing to pay"), "good"]
            : i.state === "paid"
              ? [tr("Paid"), "good"]
              : i.late
                ? [tr("Overdue"), "bad"]
                : [tr("Unpaid"), "warn"];
    function row(i) {
      const [text, tone] = word(i),
        now = i.kind === "invoice" && i.state !== "cancelled",
        slip = h("div");
      const title = i.kind === "credit" ? tr("Credit note {0}", i.number) : tr("Invoice {0}", i.number);
      return h(
        "div",
        { class: "payment" },
        h(
          "div",
          { class: "row" },
          h("b", null, title + " " + money(i.total, i.symbol)),
          text && h("span", { class: "tag " + tone }, text),
        ),
        h(
          "div",
          { class: "small muted" },
          [
            day(i.made),
            i.other && (i.kind === "credit" ? tr("cancels {0}", i.other) : tr("credit note {0}", i.other)),
            i.paid_how && tr("paid by {0}", mid(BOOT.ways[i.paid_how])),
            i.emailed ? tr("emailed {0}", when(i.emailed)) : tr("not emailed yet"),
          ]
            .filter(Boolean)
            .join(", "),
        ),
        slip,
        h(
          "div",
          { class: "row does" },
          h("a", { class: "btn small", href: file(t.id, i.n) }, tr("Download PDF")),
          t.customer.email &&
            button(
              i.emailed ? tr("Email again") : tr("Email it"),
              (e) => run(e.target, "inv_email", { n: i.n }, tr("Sent")),
              "small",
            ),
          now &&
            i.total > 0 &&
            (i.state === "paid"
              ? button(
                  tr("Not paid after all"),
                  (e) => {
                    if (confirm(tr("Mark {0} as not paid?", i.number)))
                      run(e.target, "inv_paid", { n: i.n, how: "" }, tr("Saved"));
                  },
                  "small",
                )
              : button(tr("Mark as paid"), () => pay(i, slip), "small primary")),
          now &&
            button(
              tr("Cancel"),
              (e) => {
                if (confirm(tr("Cancel invoice {0}? It stays in your records, and a credit note is made for it.", i.number)))
                  run(e.target, "inv_cancel", { n: i.n }, tr("Cancelled"));
              },
              "small danger",
            ),
        ),
      );
    }
    function pay(i, slip) {
      const how = field(tr("How they paid"), "cash", { choices: Object.entries(BOOT.ways) }),
        on = field(tr("Date"), today(), { type: "date", max: today() });
      empty(slip).append(
        h(
          "div",
          { class: "ask" },
          h("div", { class: "pair" }, how, on),
          h(
            "div",
            { class: "row" },
            button(
              tr("Mark as paid"),
              (e) => run(e.target, "inv_paid", { n: i.n, how: how.box.value, on: on.box.value }, tr("Saved")),
              "primary",
            ),
            button(tr("Cancel"), () => empty(slip)),
          ),
        ),
      );
    }
    function show() {
      editing = false;
      empty(list).append(
        ...[
          ...items.slice().reverse().map(row),
          BOOT.invoices &&
            !made &&
            (billed
              ? h("p", { class: "small muted" }, tr("This repair is billed through Stripe, which makes its own invoice."))
              : h("div", { class: "row" }, button(tr("Make an invoice"), form, items.length ? "" : "primary"))),
        ].filter(Boolean),
      );
    }
    function form() {
      editing = true;
      const ed = editor(t, { many: true, fee: fee() }),
        last = items.findLast((i) => i.kind === "invoice"),
        pid = newId();
      const name = field(tr("Invoice to"), last?.to.name ?? t.customer.name, { maxlength: 120 }),
        address = field(tr("Their address (optional)"), last?.to.address ?? "", { area: true, rows: 3, maxlength: 400 }),
        supply = field(tr("When the work was done"), last?.supply ?? today(), { type: "date" }),
        paid = field(tr("Paid?"), "", { choices: [["", tr("Not yet")], ...Object.entries(BOOT.ways)] }),
        note = field(tr("Note on this invoice (optional)"), last?.note ?? "", { area: true, rows: 2, maxlength: 1000 }),
        tell = h("input", { type: "checkbox", checked: !!t.customer.email, disabled: !t.customer.email });
      const go = button(
        tr("Make the invoice"),
        () => {
          const lines = ed.send();
          if (!lines) return;
          const total = ed.result().total;
          if (confirm(tr("Make an invoice for {0}? It cannot be changed afterwards, only cancelled.", money(total))))
            run(
              go,
              "inv_make",
              {
                pid,
                lines,
                total,
                name: name.box.value,
                address: address.box.value,
                supply: supply.box.value,
                paid: paid.box.value,
                note: note.box.value,
                email: tell.checked,
              },
              tr("Saved"),
            );
        },
        "primary",
      );
      empty(list).append(
        spain(),
        h("p", { class: "small muted" }, tr("Check every line. This is what the customer sees.")),
        name,
        address,
        ...ed.node.filter(Boolean),
        h("div", { class: "pair" }, supply, paid),
        note,
        h("label", { class: "tick" }, tell, tr("Email it to the customer")),
        h("div", { class: "row" }, go, button(tr("Back"), show)),
      );
    }
    refresh = async () => {
      if (editing) return;
      try {
        take(await ask("inv_show", { id: t.id }));
        show();
      } catch {
        /* keep what is shown */
      }
    };
    show();
    slot.append(b);
    if (made) Payments.again();
  }

  /* ---- the owner's list ---- */
  let all = null,
    month = "";
  const books = async () => {
    all = (await ask("inv_list")).items;
  };
  const kinds = () => ({ invoice: tr("Invoice"), credit: tr("Credit note"), stripe: tr("Stripe invoice") });
  function list(q) {
    const months = [...new Set(all.map((x) => x.date.slice(0, 7)))].sort().reverse();
    if (!months.includes(month)) month = "";
    q = q.toLowerCase();
    const rows = all.filter(
      (x) => (!month || x.date.startsWith(month)) && (!q || (x.number + " " + x.ticket + " " + x.name).toLowerCase().includes(q)),
    );
    const name = (m) => new Date(m + "-15T12:00").toLocaleDateString(LOCALE, { month: "long", year: "numeric" });
    const pick = h(
      "select",
      {
        "aria-label": tr("Month"),
        onchange: () => {
          month = pick.value;
          Staff.draw();
        },
      },
      h("option", { value: "" }, tr("Every month")),
      months.map((m) => h("option", { value: m }, name(m))),
    );
    pick.value = month;
    const sums = {};
    for (const x of rows) {
      const s = (sums[x.currency] ||= { symbol: BOOT.symbols[x.currency], net: 0, tax: 0, total: 0, owed: 0 });
      s.net += x.net;
      s.tax += x.tax;
      s.total += x.total;
      if (x.state === "open") s.owed += x.total;
    }
    const state = (x) =>
      x.kind === "credit"
        ? ["", ""]
        : x.state === "cancelled"
          ? [tr("Cancelled"), ""]
          : x.refunded
            ? [x.refunded >= x.total ? tr("Refunded") : tr("{0} refunded", money(x.refunded, BOOT.symbols[x.currency])), "warn"]
            : x.state === "paid"
              ? [tr("Paid"), "good"]
              : x.late
                ? [tr("Overdue"), "bad"]
                : [tr("Unpaid"), "warn"];
    return h(
      "div",
      { class: "listing" },
      h(
        "div",
        { class: "row tools" },
        pick,
        h(
          "a",
          { class: "btn", href: "index.php?api=inv_csv" + (month ? "&m=" + month : "") },
          tr("Download as a spreadsheet (CSV)"),
        ),
      ),
      Object.values(sums).map((s) =>
        h(
          "div",
          { class: "tiles" },
          [
            [tr("Before tax"), s.net],
            [tr("Tax"), s.tax],
            [tr("Total"), s.total],
            [tr("Unpaid"), s.owed],
          ].map(([k, n]) => h("div", { class: "tile" }, h("b", null, money(n, s.symbol)), h("span", null, k))),
        ),
      ),
      rows.length
        ? h(
            "ul",
            { class: "look books" },
            rows.map((x) => {
              const [text, tone] = state(x),
                sign = BOOT.symbols[x.currency];
              return h(
                "li",
                null,
                h(
                  "div",
                  null,
                  h("b", null, x.number),
                  " ",
                  text && h("span", { class: "tag " + tone }, text),
                  h("div", { class: "small muted" }, [kinds()[x.kind], day(x.ts), x.ticket, x.name].filter(Boolean).join(", ")),
                ),
                h(
                  "div",
                  { class: "row" },
                  h(
                    "div",
                    { class: "sum" },
                    h("b", null, money(x.total, sign)),
                    x.tax !== 0 && h("div", { class: "small muted" }, tr("tax {0}", money(x.tax, sign))),
                  ),
                  Staff.has(x.ticket) && button(tr("Ticket"), () => Staff.openTicket(x.ticket), "small"),
                  x.kind !== "stripe" && h("a", { class: "btn small", href: file(x.ticket, x.n) }, "PDF"),
                ),
              );
            }),
          )
        : h("p", { class: "blank" }, all.length ? tr("Nothing matches.") : tr("No invoices yet.")),
      h(
        "p",
        { class: "small muted foot-note" },
        tr(
          "By the date each was made, paid or not. A cancelled invoice and its credit note cancel out. Refunds made in Stripe are shown but not taken off, and tests are left out.",
        ),
      ),
    );
  }
  /** A warning for shops in Spain, or nothing. */
  const spain = () =>
    BOOT.spain
      ? h(
          "p",
          { class: "banner warn", id: "spain" },
          tr(
            "Your time zone is in Spain. This app does not meet Spain's rules for invoicing software (VERI*FACTU), which businesses there must follow before 6 October 2028. Plan to make your invoices another way.",
          ) + " ",
          h(
            "a",
            {
              href: "https://sede.agenciatributaria.gob.es/Sede/iva/sistemas-informaticos-facturacion-verifactu.html",
              target: "_blank",
              rel: "noopener noreferrer",
            },
            tr("What the tax agency says"),
          ),
        )
      : "";
  return { work, workQuote, includes, taxName, editor, draw, again: () => refresh?.(), made: () => made, books, list, spain };
})();
