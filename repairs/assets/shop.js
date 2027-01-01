/* The dashboard and the stock list. Both are off until the owner turns them on in Settings. */
"use strict";
const Shop = (function () {
  let stock = { items: [], types: [] },
    months = null,
    lowOnly = false;
  const box = (...a) => Staff.box(...a);
  const count = (n) => n.toLocaleString(LOCALE);

  /** Fetch what a view needs, then show it. */
  async function fresh(view) {
    const jobs = [];
    if (BOOT.stock) jobs.push(ask("stock").then((j) => (stock = j)));
    if (view === "dash" && BOOT.me.owner) jobs.push(ask("months").then((j) => (months = j)));
    await Promise.all(jobs);
  }

  /* ---- the dashboard ---- */

  /** Why a repair needs somebody to look at it, most pressing first. */
  function reasons(t) {
    return [
      t.waiting && [6, "hot", tr("New from customer")],
      t.book?.lost && [6, "bad", tr("Needs a new time")],
      t.late && [5, "bad", tr("Late")],
      t.stage === "quote_sent" && t.decision === "approved" && [4, "good", tr("Quote approved, not started")],
      t.stage === "quote_sent" && t.decision === "declined" && [4, "bad", tr("Quote declined")],
      t.stuck && [3, "warn", tr("Stuck")],
    ].filter(Boolean);
  }
  const inStage = (t) => {
    const n = Math.floor((Date.now() / 1000 - t.since) / 86400);
    return n < 1
      ? tr("{0} since today", BOOT.stages[t.stage])
      : n === 1
        ? tr("{0} for 1 day", BOOT.stages[t.stage])
        : tr("{0} for {1} days", BOOT.stages[t.stage], n);
  };
  const press = (go) => ({
    tabindex: 0,
    onclick: go,
    onkeydown: (e) => {
      if (e.key === "Enter") go();
    },
  });
  const counts = (title, rows) =>
    box(
      title,
      rows.length
        ? h(
            "ul",
            { class: "counts" },
            rows.map(([k, n]) => h("li", null, h("span", null, k), h("b", null, count(n)))),
          )
        : h("p", { class: "muted" }, tr("Nothing here")),
    );

  function dashboard(tickets) {
    const active = tickets.filter((t) => !t.archived && !BOOT.finished.includes(t.stage));
    const top = (t) => Math.max(...reasons(t).map(([n]) => n));
    const urgent = { urgent: 2, high: 1 };
    const look = active
      .filter((t) => reasons(t).length)
      .sort((a, b) => (urgent[b.priority] || 0) - (urgent[a.priority] || 0) || top(b) - top(a) || a.since - b.since);
    const low = stock.items.filter((i) => i.is_low);
    const tile = (n, text, bad) =>
      h("div", { class: "tile" + (bad && n ? " " + bad : "") }, h("b", null, count(n)), h("span", null, text));
    const people = {};
    for (const t of active) people[t.who] = (people[t.who] || 0) + 1;
    return h(
      "div",
      { class: "listing dash" },
      h(
        "div",
        { class: "tiles" },
        tile(active.length, tr("Open repairs")),
        tile(look.length, tr("Need attention"), "warn"),
        tile(active.filter((t) => t.late).length, tr("Late"), "bad"),
        BOOT.stock && tile(low.length, tr("Parts running low"), "warn"),
      ),
      BOOT.book.on && Calendar.next(tickets),
      box(
        tr("Needs attention"),
        look.length
          ? h(
              "ul",
              { class: "look" },
              look.slice(0, 50).map((t) =>
                h(
                  "li",
                  { "data-id": t.id, ...press(() => Staff.openTicket(t.id)) },
                  h(
                    "div",
                    null,
                    h("b", null, t.device || tr("No device yet")),
                    h("div", { class: "small muted" }, [t.id, t.name, inStage(t), t.who].filter(Boolean).join(", ")),
                  ),
                  h(
                    "div",
                    { class: "tags" },
                    ["high", "urgent"].includes(t.priority) && h("span", { class: "tag" }, BOOT.priorities[t.priority]),
                    reasons(t).map(([, cls, text]) => h("span", { class: "tag " + cls }, text)),
                  ),
                ),
              ),
            )
          : h("p", { class: "muted" }, tr("Nothing needs attention.")),
        look.length > 50 && h("p", { class: "small muted" }, tr("Showing the first 50 of {0}.", look.length)),
      ),
      h(
        "div",
        { class: "halves" },
        counts(
          tr("Open repairs by stage"),
          Object.entries(BOOT.stages)
            .map(([k, v]) => [v, active.filter((t) => t.stage === k).length])
            .filter(([, n]) => n),
        ),
        BOOT.assign &&
          counts(
            tr("Open repairs by person"),
            Object.entries(people)
              .sort((a, b) => b[1] - a[1])
              .map(([k, n]) => [k || tr("Nobody yet"), n]),
          ),
        BOOT.stock &&
          counts(
            tr("Parts running low"),
            low.slice(0, 20).map((i) => [i.name, i.qty]),
          ),
      ),
      BOOT.me.owner && months && money12(),
    );
  }
  function money12() {
    // Months from before the shop's first figures would only be rows of zeros.
    const last = months.months.findLastIndex((m) => m.done || m.cards.length);
    const rows = months.months.slice(0, Math.max(1, last + 1));
    const taxed = rows.some((m) => m.tax);
    const unpriced = rows.reduce((n, m) => n + m.unpriced, 0);
    const name = (m) => new Date(m + "-15T12:00").toLocaleDateString(LOCALE, { month: "short", year: "numeric" });
    return box(
      tr("Month by month"),
      h(
        "div",
        { class: "scroll" },
        h(
          "table",
          { class: "months" },
          h(
            "thead",
            null,
            h(
              "tr",
              null,
              [
                tr("Month"),
                tr("Completed"),
                taxed ? tr("Price before tax") : tr("Price"),
                taxed && tr("Tax"),
                tr("Costs"),
                tr("Left over"),
                months.cards && (months.test ? tr("Test card payments") : tr("Card payments")),
              ]
                .filter(Boolean)
                .map((x) => h("th", null, x)),
            ),
          ),
          h(
            "tbody",
            null,
            rows.map((m) =>
              h(
                "tr",
                null,
                h("td", null, name(m.month)),
                h("td", null, count(m.done)),
                h("td", null, money(m.price)),
                taxed && h("td", null, money(m.tax)),
                h("td", null, money(m.cost)),
                h("td", { class: m.price < m.cost ? "bad-text" : "" }, money(m.price - m.cost)),
                months.cards && h("td", null, m.cards.join(" + ") || money(0)),
              ),
            ),
          ),
        ),
      ),
      h(
        "p",
        { class: "small muted" },
        tr(
          "Repairs count in the month they were moved to {0}. Price is the quoted price on the ticket. Costs are its parts, labour and postage.",
          BOOT.stages.completed,
        ),
      ),
      unpriced > 0 &&
        h(
          "p",
          { class: "small warn-text" },
          unpriced === 1
            ? tr("1 completed repair has no price or a declined quote, so only its costs are counted.")
            : tr("{0} completed repairs have no price or a declined quote, so only their costs are counted.", unpriced),
        ),
      months.cards &&
        h(
          "p",
          { class: "small muted" },
          tr(
            "Card payments count in the month they were paid, less refunds and without disputed ones. Don't add them to the price: they are usually for the same repairs.",
          ),
        ),
    );
  }

  /* ---- the stock list ---- */
  function shelf(q) {
    q = q.toLowerCase();
    const list = stock.items.filter((i) => (!lowOnly || i.is_low) && (!q || (i.name + " " + i.sku).toLowerCase().includes(q)));
    return h(
      "div",
      { class: "listing" },
      h(
        "div",
        { class: "row tools" },
        button(tr("Add an item"), () => editItem(null), "primary"),
        button(tr("Repair types"), types),
        h(
          "button",
          {
            type: "button",
            class: "chip",
            "aria-pressed": String(lowOnly),
            onclick: () => {
              lowOnly = !lowOnly;
              Staff.draw();
            },
          },
          tr("Running low {0}", count(stock.items.filter((i) => i.is_low).length)),
        ),
      ),
      list.length
        ? h(
            "table",
            null,
            h(
              "thead",
              null,
              h(
                "tr",
                null,
                [tr("Item"), tr("In stock"), "", tr("Cost each")].map((x) => h("th", null, x)),
              ),
            ),
            h(
              "tbody",
              null,
              list.map((i) =>
                h(
                  "tr",
                  { "data-item": i.id, ...press(() => editItem(i)) },
                  h("td", null, i.name, i.sku && h("div", { class: "small muted" }, i.sku)),
                  h("td", null, count(i.qty)),
                  h("td", null, i.is_low && h("span", { class: "tag warn" }, i.qty ? tr("Low") : tr("None left"))),
                  h("td", null, money(i.cost)),
                ),
              ),
            ),
          )
        : h(
            "p",
            { class: "blank" },
            stock.items.length ? tr("Nothing matches.") : tr("No stock yet. Press Add an item to list your first part."),
          ),
    );
  }
  /** Do something to the stock, show the new list, then whatever comes next. */
  const change = (btn, action, body, said, then) =>
    busy(btn, async () => {
      stock = await ask(action, body);
      toast(said);
      Staff.draw();
      then(stock.made);
    });
  const again = (id) => {
    const i = stock.items.find((x) => x.id === id);
    if (i) editItem(i);
    else Staff.close();
  };

  function editItem(i) {
    const f = {
      name: field(tr("Name"), i?.name, { maxlength: 160 }),
      sku: field(tr("Part number or where it is kept"), i?.sku, { maxlength: 80 }),
      cost: field(tr("Cost each"), i ? plain(i.cost) : "", { inputmode: "decimal", placeholder: BOOT.symbol.trim() }),
      low: field(tr("Warn me at this many"), i?.low, {
        inputmode: "numeric",
        help: tr("You are told when this many are left, or fewer. Leave empty for no warning."),
      }),
    };
    if (!i) f.qty = field(tr("How many you have"), "", { inputmode: "numeric" });
    const save = button(
      i ? tr("Save") : tr("Add"),
      () =>
        change(
          save,
          "stock_save",
          { item: i?.id || "", ...Object.fromEntries(Object.entries(f).map(([k, x]) => [k, x.box.value])) },
          tr("Saved"),
          again,
        ),
      "primary",
    );
    const body = Staff.sidePanel(
      tr("Stock"),
      i ? i.name : tr("New item"),
      i && shelfCount(i),
      box(tr("Details"), f.name, f.sku, h("div", { class: "pair" }, f.cost, f.low), f.qty, save),
    );
    if (!i) return f.name.box.focus();
    const list = h("ol", { class: "history" }, h("li", { class: "muted" }, tr("Loading…")));
    body.append(box(tr("Last changes"), list));
    ask("stock_log", undefined, { query: "&item=" + encodeURIComponent(i.id) })
      .then(({ log }) =>
        empty(list).append(
          ...log.map((x) =>
            h(
              "li",
              null,
              h("div", { class: "small muted" }, [when(x.ts), x.by].join(", ")),
              h("div", null, (x.change > 0 ? "+" : "−") + count(Math.abs(x.change)) + ", " + x.why + ". "),
              h("div", { class: "small muted" }, tr("{0} left", count(x.now))),
            ),
          ),
          ...(log.length ? [] : [h("li", { class: "muted" }, tr("No changes yet"))]),
        ),
      )
      .catch(oops);
    if (BOOT.me.owner)
      body.append(
        box(
          tr("Delete this item"),
          h("p", { class: "small muted" }, tr("Tickets that already use it keep their parts and costs.")),
          button(
            tr("Delete for good"),
            (e) => {
              if (confirm(tr("Delete {0}? This cannot be undone.", i.name)))
                change(e.target, "stock_remove", { item: i.id }, tr("Deleted"), Staff.close);
            },
            "danger",
          ),
        ),
      );
  }
  function shelfCount(i) {
    const more = field(tr("More have arrived"), "", { inputmode: "numeric", placeholder: tr("How many") }),
      real = field(tr("I have counted them"), "", { inputmode: "numeric", placeholder: tr("How many") });
    const go = (action, f) => (e) => change(e.target, action, { item: i.id, n: f.box.value }, tr("Saved"), () => again(i.id));
    return box(
      tr("In stock"),
      h(
        "p",
        { class: "row" },
        h("b", { class: "amount" }, count(i.qty)),
        i.is_low && h("span", { class: "tag warn" }, i.qty ? tr("Low") : tr("None left")),
      ),
      h("div", { class: "with-btn" }, more, button(tr("Add to stock"), go("stock_add", more))),
      h("div", { class: "with-btn" }, real, button(tr("Correct the count"), go("stock_count", real))),
    );
  }

  /* ---- repair types ---- */
  function types() {
    Staff.sidePanel(
      tr("Stock"),
      tr("Repair types"),
      h(
        "p",
        { class: "muted" },
        tr("A repair type is a list of parts you often use together. Add it to a ticket and all its parts go on at once."),
      ),
      stock.types.map((t) =>
        box(
          t.name,
          h(
            "ul",
            { class: "counts" },
            t.parts.map((p) =>
              h("li", null, h("span", null, stock.items.find((i) => i.id === p.item)?.name), h("b", null, count(p.qty))),
            ),
          ),
          h(
            "div",
            { class: "row" },
            button(tr("Change"), () => editType(t), "small"),
            button(
              tr("Delete"),
              (e) => {
                if (confirm(tr("Delete {0}? This cannot be undone.", t.name)))
                  change(e.target, "stock_type_remove", { type: t.id }, tr("Deleted"), types);
              },
              "small danger",
            ),
          ),
        ),
      ),
      stock.items.length
        ? button(tr("Add a repair type"), () => editType(null), "primary")
        : h("p", { class: "muted" }, tr("Add some items to your stock first.")),
    );
  }
  function editType(t) {
    const name = field(tr("Name"), t?.name, { maxlength: 120, placeholder: tr("Such as a screen replacement") }),
      want = new Map((t?.parts || []).map((p) => [p.item, p.qty])),
      list = h("div");
    const show = () =>
      empty(list).append(
        ...[...want].map(([id, n]) => {
          const label = stock.items.find((i) => i.id === id)?.name || "";
          const qty = h("input", {
            type: "number",
            min: 1,
            max: 999,
            value: n,
            "aria-label": tr("How many of {0}", label),
            oninput: () => want.set(id, qty.value),
          });
          return h(
            "div",
            { class: "bill-line" },
            h("span", null, label),
            qty,
            button(tr("Remove"), () => (want.delete(id), show())),
          );
        }),
      );
    show();
    const save = button(
      tr("Save"),
      () =>
        change(
          save,
          "stock_type",
          { type: t?.id || "", name: name.box.value, parts: [...want].map(([item, qty]) => ({ item, qty: String(qty) })) },
          tr("Saved"),
          types,
        ),
      "primary",
    );
    Staff.sidePanel(
      tr("Repair types"),
      t ? t.name : tr("New repair type"),
      box(
        tr("Details"),
        name,
        list,
        finder(
          () => stock.items.filter((i) => !want.has(i.id)).map((i) => [i.name, i.sku, () => (want.set(i.id, 1), show())]),
          tr("Find a part to add"),
        ),
        save,
      ),
    );
    name.box.focus();
  }

  /** A search box with the best matches under it. Each row is [text, smaller text, what pressing it does]. */
  function finder(rows, label) {
    const hits = h("div", { class: "hits" });
    const q = h("input", { type: "search", placeholder: label, "aria-label": label, oninput: () => look() });
    function look() {
      const s = q.value.trim().toLowerCase();
      const found = s ? rows().filter(([a, b]) => (a + " " + b).toLowerCase().includes(s)) : [];
      empty(hits).append(
        ...found.slice(0, 8).map(([a, b, go]) =>
          h(
            "button",
            {
              type: "button",
              onclick: (e) => {
                q.value = "";
                go(e.currentTarget);
                look();
              },
            },
            h("span", null, a),
            b && h("small", null, b),
          ),
        ),
        ...(s && !found.length ? [h("p", { class: "small muted" }, tr("Nothing matches."))] : []),
      );
    }
    return h("div", { class: "finder" }, q, hits);
  }

  /* ---- stock on a ticket ---- */

  /** The box that puts parts from stock on a ticket. add(button, action, body) does it. */
  function picker(add) {
    return finder(
      () => [
        ...stock.types.map((t) => [t.name, tr("Repair type, adds all its parts"), (b) => add(b, "part_type", { type: t.id })]),
        ...stock.items.map((i) => [
          i.name,
          [i.sku, tr("{0} in stock", count(i.qty))].filter(Boolean).join(", "),
          (b) => add(b, "part", { stock: i.id, qty: 1 }),
        ]),
      ],
      tr("Add a part or repair type from stock"),
    );
  }
  /** How many of an item are on the shelf now. */
  const left = (id) => stock.items.find((i) => i.id === id)?.qty || 0;
  return { fresh, dashboard, shelf, picker, left };
})();
