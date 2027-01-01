/* The ticket board: columns, list, and one ticket at a time in a side panel.
   Payments are in payments.js and Settings in settings.js. */
"use strict";
const Staff = (function () {
  let tickets = [],
    open = null,
    view = "board";
  const show = { q: "", finished: false, late: false, archived: false, priority: "", who: null };
  const main = h("main", { class: "stage-area" }),
    panel = h("div");
  const finished = (s) => BOOT.finished.includes(s);
  ask.code = BOOT.csrf;

  /* ---- loading ---- */
  async function load() {
    try {
      const list = ask("list");
      if (BOOT.stock || view === "dash") await Shop.fresh(view);
      if (view === "books") await Invoices.books();
      if (view === "cal") await Calendar.fresh();
      const got = await list;
      tickets = got.tickets;
      draw();
      if (got.late && (await ask("book_tidy", {})).freed) load();
    } catch (e) {
      if (e.kind === "login") return location.reload();
      if (!tickets.length) empty(main).append(h("p", { class: "blank" }, e.message, " ", button(tr("Try again"), load)));
      else oops(e);
    }
  }
  /** Another part of the page has changed the open ticket. */
  function changed(t) {
    if (open?.id === t.id) {
      open = t;
      $("#updates")?.replaceWith(updatesBox(t));
    }
    load();
  }
  const has = (id) => tickets.some((t) => t.id === id);
  /** Do something to the open ticket, then show the result everywhere. */
  async function act(btn, action, body, said) {
    return busy(btn, async () => {
      const j = await ask(action, { id: open.id, ...body });
      if (j.ticket) {
        open = j.ticket;
        drawTicket(true);
      }
      if (said) toast(typeof said === "function" ? said(j) : said);
      load();
      return j;
    });
  }

  /* ---- the board and the list ---- */
  function visible() {
    const q = show.q.toLowerCase();
    return tickets.filter(
      (t) =>
        t.archived === show.archived &&
        (show.finished || show.archived || q || !finished(t.stage)) &&
        (!show.late || t.late) &&
        (!show.priority || t.priority === show.priority) &&
        (show.who === null || t.who === show.who) &&
        (!q || (t.id + " " + t.name + " " + t.device + " " + t.fault).toLowerCase().includes(q)),
    );
  }
  const dayMonth = (d) => new Date(d + "T12:00").toLocaleDateString(LOCALE, { day: "numeric", month: "short" });
  function tags(t) {
    return [
      t.waiting && h("span", { class: "tag hot" }, tr("New from customer")),
      t.decision &&
        h(
          "span",
          { class: "tag " + (t.decision === "approved" ? "good" : "bad") },
          t.decision === "approved" ? tr("Quote approved") : tr("Quote declined"),
        ),
      t.due &&
        !finished(t.stage) &&
        h(
          "span",
          { class: "tag " + (t.late ? "bad" : "warn") },
          (t.late ? tr("Late:") + " " : tr("Due") + " ") + dayMonth(t.due),
        ),
      ...t.pay.map(([text, paid]) => h("span", { class: "tag " + (paid ? "good" : "warn") }, text)),
      t.stuck && h("span", { class: "tag warn" }, tr("Stuck")),
      Calendar.tag(t.book),
      BOOT.assign && t.who && h("span", { class: "tag" }, t.who),
      t.parts > 0 && h("span", { class: "tag" }, t.parts === 1 ? tr("1 part") : tr("{0} parts", t.parts)),
      t.files > 0 && h("span", { class: "tag" }, t.files === 1 ? tr("1 file") : tr("{0} files", t.files)),
    ];
  }
  function draw() {
    const shop = ["dash", "stock", "books", "cal"].includes(view);
    filters.hidden = shop;
    const list = shop ? [] : visible(),
      late = tickets.filter((t) => t.late && !t.archived).length;
    $("#count").textContent = tr("{0} open", tickets.filter((t) => !t.archived && !finished(t.stage)).length);
    $("#late").textContent = tr("Late {0}", late);
    $("#late").hidden = !late && !show.late;
    const at = main.firstChild && [main.firstChild.scrollLeft, main.firstChild.scrollTop];
    empty(main).append(
      view === "dash"
        ? Shop.dashboard(tickets)
        : view === "stock"
          ? Shop.shelf(show.q)
          : view === "books"
            ? Invoices.list(show.q)
            : view === "cal"
              ? Calendar.view()
              : !tickets.length
                ? h("p", { class: "blank" }, tr("No tickets yet. Press New ticket to add your first repair."))
                : view === "list" || show.archived
                  ? table(list)
                  : board(list),
    );
    if (at) main.firstChild.scrollTo(at[0], at[1]);
  }
  function board(list) {
    const cols = Object.entries(BOOT.stages).filter(
      ([k]) => show.finished || !finished(k) || (show.q && list.some((t) => t.stage === k)),
    );
    return h(
      "div",
      { class: "board" },
      cols.map(([k, label]) => {
        const mine = list.filter((t) => t.stage === k);
        return h(
          "section",
          { class: "col", "data-stage": k },
          h("h2", null, label, h("span", null, mine.length)),
          h("div", { class: "cards" }, mine.map(card), !mine.length && h("p", { class: "blank" }, tr("Nothing here"))),
        );
      }),
    );
  }
  function card(t) {
    return h(
      "article",
      {
        class: "card " + t.priority,
        tabindex: 0,
        "data-id": t.id,
        onclick: () => {
          if (!dragged) openTicket(t.id);
        },
        onkeydown: (e) => {
          if (e.key === "Enter") openTicket(t.id);
        },
        onpointerdown: grab,
      },
      h(
        "div",
        { class: "row small muted" },
        h("span", null, t.id),
        ["high", "urgent"].includes(t.priority) && h("span", { class: "prio" }, BOOT.priorities[t.priority]),
      ),
      h("b", null, t.device || tr("No device yet")),
      t.name && h("div", { class: "small muted" }, t.name),
      h("div", { class: "tags" }, tags(t)),
    );
  }
  function table(list) {
    list = list.slice().sort((a, b) => b.late - a.late || (a.due || "9").localeCompare(b.due || "9") || b.created - a.created);
    return h(
      "div",
      { class: "listing" },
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
                [tr("Repair"), tr("Device"), tr("Customer"), tr("Stage"), ""].map((x) => h("th", null, x)),
              ),
            ),
            h(
              "tbody",
              null,
              list.map((t) =>
                h(
                  "tr",
                  {
                    tabindex: 0,
                    "data-id": t.id,
                    onclick: () => openTicket(t.id),
                    onkeydown: (e) => {
                      if (e.key === "Enter") openTicket(t.id);
                    },
                  },
                  h("td", null, t.id),
                  h("td", null, t.device || tr("No device yet")),
                  h("td", null, t.name),
                  h("td", null, BOOT.stages[t.stage]),
                  h("td", null, h("div", { class: "tags" }, tags(t))),
                ),
              ),
            ),
          )
        : h("p", { class: "blank" }, tr("Nothing matches.")),
    );
  }

  /* Dragging cards with a mouse. On a touch screen a drag scrolls the board, so stages are changed in the ticket. */
  let drag = null,
    dragged = false;
  function grab(e) {
    dragged = false;
    if (e.pointerType === "mouse" && e.button === 0) {
      drag = { id: e.currentTarget.dataset.id, card: e.currentTarget, x: e.clientX, y: e.clientY };
    }
  }
  addEventListener("pointermove", (e) => {
    if (!drag) return;
    if (!drag.ghost) {
      if (Math.abs(e.clientX - drag.x) + Math.abs(e.clientY - drag.y) < 8) return;
      const r = drag.card.getBoundingClientRect();
      dragged = true;
      drag.ghost = drag.card.cloneNode(true);
      drag.ghost.classList.add("ghost");
      drag.ghost.style.width = r.width + "px";
      drag.dx = e.clientX - r.left;
      drag.dy = e.clientY - r.top;
      document.body.append(drag.ghost);
      drag.card.classList.add("held");
    }
    e.preventDefault();
    drag.ghost.style.transform = `translate(${e.clientX - drag.dx}px,${e.clientY - drag.dy}px)`;
    const over = document.elementFromPoint(e.clientX, e.clientY)?.closest(".col") || null;
    if (over !== drag.over) {
      drag.over?.classList.remove("drop");
      over?.classList.add("drop");
      drag.over = over;
    }
  });
  function letGo(e) {
    if (!drag) return;
    const d = drag;
    drag = null;
    d.ghost?.remove();
    d.card.classList.remove("held");
    d.over?.classList.remove("drop");
    setTimeout(() => {
      dragged = false;
    }, 0);
    const to = d.over?.dataset.stage,
      t = tickets.find((x) => x.id === d.id);
    if (e.type === "pointerup" && d.ghost && t && to && to !== t.stage) openTicket(d.id).then(() => askMove(to));
  }
  addEventListener("pointerup", letGo);
  addEventListener("pointercancel", letGo);

  /* ---- the side panel ---- */
  function sidePanel(small, title, ...kids) {
    const x = h("button", { type: "button", class: "x", "aria-label": tr("Close"), onclick: close }, "×");
    const body = h("div", { class: "panel-body" }, ...kids);
    empty(panel).append(
      h("div", { class: "scrim", onclick: close }),
      h(
        "aside",
        { class: "drawer", role: "dialog", "aria-modal": "true", "aria-label": title },
        h("header", null, h("div", null, h("div", { class: "small muted" }, small), h("h2", null, title)), x),
        body,
      ),
    );
    return body;
  }
  function close() {
    open = null;
    empty(panel);
    if (location.hash) history.replaceState(null, "", location.pathname);
  }
  const box = (title, ...kids) => h("fieldset", { class: "box" }, h("legend", null, title), ...kids);

  /** The customer's news has been read. */
  async function seen() {
    const s = tickets.find((t) => t.id === open.id);
    if (s?.waiting) {
      try {
        await ask("seen", { id: s.id });
        s.waiting = false;
        draw();
      } catch {
        /* it stays marked */
      }
    }
  }
  /** Keep the open ticket in the page address, so a reload comes back to it. */
  const remember = () => history.replaceState(null, "", "#" + open.id);

  async function openTicket(id) {
    try {
      open = (await ask("get", undefined, { query: "&id=" + encodeURIComponent(id) })).ticket;
      drawTicket();
      remember();
      seen();
    } catch (e) {
      if (e.kind === "login") return location.reload();
      oops(e);
    }
  }
  function drawTicket(keepPlace) {
    const t = open,
      at = keepPlace ? $(".panel-body", panel)?.scrollTop : 0;
    const body = sidePanel(
      t.id + (t.source === "form" ? tr(", sent in by the customer") : tr(", added by staff")),
      (t.device.type + " " + t.device.model).trim() || tr("New repair"),
      stageBox(t),
      detailsBox(t),
      h("div", { id: "book-box" }),
      moneyBox(t),
      h("div", { id: "pay-box" }),
      h("div", { id: "inv-box" }),
      filesBox(t),
      updatesBox(t),
      adminBox(t),
    );
    if (BOOT.book.on || tickets.find((x) => x.id === t.id)?.book) Calendar.draw(t, $("#book-box", body));
    const inv = $("#inv-box", body);
    Payments.draw(t, $("#pay-box", body)).then((fee) => Invoices.draw(t, inv, fee));
    body.scrollTop = at || 0;
  }

  function stageBox(t) {
    const stage = h(
      "select",
      {
        "aria-label": tr("Stage"),
        onchange: () => {
          const to = stage.value;
          stage.value = t.status;
          askMove(to);
        },
      },
      Object.entries(BOOT.stages).map(([k, v]) => h("option", { value: k, selected: k === t.status }, v)),
    );
    const prio = h(
      "select",
      { "aria-label": tr("Priority"), onchange: () => act(prio, "save", { priority: prio.value }, tr("Saved")) },
      Object.entries(BOOT.priorities).map(([k, v]) =>
        h("option", { value: k, selected: k === t.priority }, tr("{0} priority", v)),
      ),
    );
    stage.value = t.status;
    prio.value = t.priority;
    // Somebody whose login has been removed stays in the list while the ticket is still theirs.
    const names = [...new Set([...BOOT.people, t.who || ""])].filter(Boolean);
    const who = h(
      "select",
      { "aria-label": tr("Assigned to"), onchange: () => act(who, "save", { who: who.value }, tr("Saved")) },
      h("option", { value: "" }, tr("Not assigned to anybody")),
      names.map((n) => h("option", { value: n }, n === BOOT.me.name ? tr("Assigned to you") : tr("Assigned to {0}", n))),
    );
    who.value = t.who || "";
    return h(
      "div",
      null,
      h("div", { class: "row pair" }, stage, prio),
      BOOT.assign && h("div", { class: "assign" }, who),
      h("div", { id: "move" }),
      t.decision &&
        h(
          "p",
          { class: "banner " + (t.decision.what === "approved" ? "good" : "bad") },
          t.decision.what === "approved"
            ? tr("The customer approved the quote of {0} on {1}.", money(t.decision.amount), day(t.decision.ts))
            : tr("The customer declined the quote of {0} on {1}.", money(t.decision.amount), day(t.decision.ts)),
        ),
    );
  }
  /** Changing stage asks whether to tell the customer. */
  function askMove(to) {
    const t = open,
      slot = t && $("#move", panel);
    if (!slot || to === t.status) return;
    const note = h("textarea", {
      rows: 3,
      "aria-label": tr("Note for the customer"),
      placeholder: tr("Add a note (optional). The customer can see it."),
    });
    const go = (email) => async (e) => {
      const j = await act(e.target, "move", { stage: to, note: note.value, email });
      if (j) {
        const last = j.ticket.history.at(-1);
        toast(
          email && last.emailed === false
            ? tr("Moved, but the email did not send. Check your email settings.")
            : tr("Moved to {0}", BOOT.stages[to]),
          email && last.emailed === false,
        );
      }
    };
    empty(slot).append(
      h(
        "div",
        { class: "ask" },
        h("b", null, tr("Move to {0}?", BOOT.stages[to])),
        to === "quote_sent" &&
          h(
            "p",
            { class: "small muted" },
            t.quote == null
              ? tr("Fill in the quoted price first, under Parts and cost.")
              : tr(
                  "The customer will see the price of {0} and can approve or decline it.",
                  money(Invoices.workQuote(t.quote, t.taxed).total), // worked out afresh when a quote is sent
                ),
          ),
        note,
        h(
          "div",
          { class: "row" },
          t.customer.email && button(tr("Move and email them"), go(true), "primary"),
          button(t.customer.email ? tr("Move only") : tr("Move"), go(false), t.customer.email ? "" : "primary"),
          button(tr("Cancel"), () => empty(slot)),
        ),
      ),
    );
    slot.scrollIntoView({ block: "nearest" });
    note.focus();
  }

  function detailFields(t) {
    const pick = (list, now) => [["", tr("Choose…")], ...[...new Set([...list, now])].filter(Boolean).map((x) => [x, x])];
    const f = {
      name: field(tr("Customer name"), t.customer.name, { maxlength: 120 }),
      email: field(tr("Email"), t.customer.email, { type: "email" }),
      phone: field(tr("Phone"), t.customer.phone, { type: "tel", maxlength: 40 }),
      type: field(tr("Device"), t.device.type, { choices: pick(BOOT.devices, t.device.type) }),
      model: field(tr("Make and model"), t.device.model, { maxlength: 160 }),
      serial: field(tr("Serial number"), t.device.serial, { maxlength: 80 }),
      due: field(tr("Due"), t.due, { type: "date" }),
      fault: field(tr("What's wrong"), t.fault, { area: true, rows: 4 }),
      return: field(tr("How it goes back"), t.return, { choices: pick(BOOT.returns, t.return) }),
      value: field(tr("Worth about"), plain(t.value), { inputmode: "decimal", placeholder: BOOT.symbol.trim() }),
    };
    f.read = () =>
      Object.fromEntries(
        Object.entries(f)
          .filter(([, x]) => x.box)
          .map(([k, x]) => [k, x.box.value]),
      );
    f.layout = [
      f.name,
      h("div", { class: "pair" }, f.email, f.phone),
      h("div", { class: "pair" }, f.type, f.model),
      h("div", { class: "pair" }, f.serial, f.due),
      f.fault,
      h("div", { class: "pair" }, f.return, f.value),
    ];
    return f;
  }
  function detailsBox(t) {
    const f = detailFields(t);
    return box(
      tr("Customer and device"),
      ...f.layout,
      button(tr("Save details"), (e) => act(e.target, "save", f.read(), tr("Saved")), "primary"),
    );
  }
  function newTicket() {
    open = null;
    const f = detailFields({ customer: {}, device: {}, value: null });
    const tell = h("input", { type: "checkbox", checked: true });
    const go = button(
      tr("Create ticket"),
      () =>
        busy(go, async () => {
          const j = await ask("create", { ...f.read(), welcome: tell.checked });
          toast(
            j.emailed === false
              ? tr("Created, but the email did not send. Check your email settings.")
              : tr("Created {0}", j.ticket.id),
            j.emailed === false,
          );
          open = j.ticket;
          drawTicket();
          remember();
          load();
        }),
      "primary",
    );
    sidePanel(
      tr("Repair tickets"),
      tr("New ticket"),
      box(
        tr("Customer and device"),
        ...f.layout,
        h("label", { class: "tick" }, tell, tr("Email the customer their repair number")),
        go,
      ),
    );
    f.name.box.focus();
  }

  function moneyBox(t) {
    const parts = t.parts.map((p) => {
      const state = h(
        "select",
        { "aria-label": tr("State of {0}", p.name), onchange: () => act(state, "part", { part: p.id, state: state.value }) },
        Object.entries(BOOT.partStates).map(([k, v]) => h("option", { value: k, selected: k === p.state }, v)),
      );
      state.value = p.state;
      const row = h(
        "div",
        { class: "part" },
        h("b", null, p.name + (p.qty > 1 ? " x" + p.qty : "")),
        h("span", null, money(p.cost * p.qty)),
        state,
        button(
          tr("Remove"),
          (e) => {
            if (!BOOT.stock || !p.taken) return act(e.target, "part", { part: p.id, remove: true });
            const gone = (restock) => (x) => act(x.target, "part", { part: p.id, remove: true, restock });
            row.replaceChildren(
              h(
                "div",
                { class: "ask wide" },
                h("b", null, tr("Remove {0}?", p.name)),
                h("p", { class: "small muted" }, tr("{0} came out of your stock for this repair.", p.taken)),
                h(
                  "div",
                  { class: "row" },
                  button(tr("Put back in stock"), gone(true), "small primary"),
                  button(tr("It was used or broken"), gone(false), "small"),
                  button(tr("Cancel"), () => drawTicket(true), "small"),
                ),
              ),
            );
          },
          "small",
        ),
        BOOT.stock &&
          p.stock &&
          h(
            "div",
            { class: "row wide" },
            h(
              "span",
              { class: "small " + (p.taken < p.qty ? "warn-text" : "muted") },
              tr("{0} of {1} taken from stock", p.taken, p.qty),
            ),
            p.taken < p.qty &&
              Shop.left(p.stock) > 0 &&
              button(tr("Take the rest"), (e) => act(e.target, "part", { part: p.id, take: true }), "small"),
          ),
      );
      return row;
    });
    const name = h("input", { placeholder: tr("Part name"), "aria-label": tr("Part name"), required: true, maxlength: 160 }),
      cost = h("input", { placeholder: tr("Cost each"), "aria-label": tr("Cost each"), inputmode: "decimal" }),
      qty = h("input", { type: "number", min: 1, max: 999, value: 1, "aria-label": tr("How many") });
    const add = h("button", { class: "btn small" }, tr("Add"));
    const form = h(
      "form",
      {
        class: "add-part",
        onsubmit: (e) => {
          e.preventDefault();
          act(add, "part", { name: name.value, cost: cost.value, qty: qty.value });
        },
      },
      name,
      cost,
      qty,
      add,
    );
    const labour = field(tr("Labour"), plain(t.labour), { inputmode: "decimal" }),
      post = field(tr("Return postage"), plain(t.postage), { inputmode: "decimal" }),
      quote = field(tr("Price quoted to the customer"), plain(t.quote), {
        inputmode: "decimal",
        help: BOOT.tax.on && (BOOT.tax.mode === "in" ? tr("With tax included.") : tr("Before tax, which is added on top.")),
      }),
      taxed = field(tr("How much of it is taxed"), plain(t.taxed ?? null), {
        inputmode: "decimal",
        placeholder: tr("All of it"),
        help: tr("Leave empty for all of it. 0 means no tax."),
      });
    const pays = (taxes, sum) => [...Invoices.includes(taxes), tr("The customer pays {0}", money(sum))].join(". ");
    const live = h("p", { class: "small muted" });
    const preview = () => {
      const q = readMoney(quote.box.value),
        x = taxed.box.value.trim() === "" ? null : readMoney(taxed.box.value),
        w = BOOT.tax.on && q != null && Invoices.workQuote(q, x);
      live.textContent = w ? pays(w.taxes, w.total) : "";
    };
    quote.box.addEventListener("input", preview);
    taxed.box.addEventListener("input", preview);
    preview();
    // The tax is kept as it was when the price was set. Say so if it would come out differently now.
    const due = t.price ? t.price.total : t.quote,
      now = t.quote != null && Invoices.workQuote(t.quote, t.taxed),
      old = now && !t.decision && !finished(t.status) && (now.total !== due || now.tax !== (t.price?.tax || 0));
    const before = due == null ? null : due - (t.price?.tax || 0);
    const total = t.parts.reduce((s, p) => s + p.cost * p.qty, 0) + (t.labour || 0) + (t.postage || 0);
    return box(
      tr("Parts and cost"),
      ...parts,
      BOOT.stock && Shop.picker(act),
      form,
      h("div", { class: "pair" }, labour, post),
      BOOT.tax.on ? h("div", { class: "pair" }, quote, taxed) : quote,
      BOOT.tax.on && live,
      old &&
        h(
          "div",
          { class: "banner warn" },
          h(
            "p",
            null,
            t.price
              ? tr("This price was set with different tax: {0}.", pays(t.price.taxes, due))
              : tr("This price was set without tax, so the customer pays {0}.", money(due)),
          ),
          button(tr("Work out the tax again"), (e) => act(e.target, "save", { retax: true }, tr("Saved")), "small"),
        ),
      button(tr("Save amounts"), (e) =>
        act(
          e.target,
          "save",
          {
            labour: labour.box.value,
            postage: post.box.value,
            quote: quote.box.value,
            ...(BOOT.tax.on && { taxed: taxed.box.value }),
          },
          tr("Saved"),
        ),
      ),
      h("p", { class: "row total" }, h("span", null, tr("Total of the above")), h("b", null, money(total))),
      t.quote != null &&
        h(
          "p",
          { class: "row total" },
          h("span", null, t.price?.tax ? tr("Quoted {0} before tax", money(before)) : tr("Quoted {0}", money(before))),
          h(
            "b",
            { class: before < total ? "bad-text" : "" },
            (before < total ? tr("Short by") + " " : tr("Left over") + " ") + money(Math.abs(before - total)),
          ),
        ),
    );
  }

  function filesBox(t) {
    const url = (f, thumb) => "index.php?api=file&id=" + t.id + "&f=" + f.id + (thumb ? "&thumb=1" : "");
    const pick = h("input", {
      type: "file",
      multiple: true,
      hidden: true,
      onchange: () => {
        send([...pick.files]);
        pick.value = "";
      },
    });
    const drop = h(
      "button",
      {
        type: "button",
        class: "dropzone",
        onclick: () => pick.click(),
        ondragover: (e) => {
          e.preventDefault();
          drop.classList.add("drop");
        },
        ondragleave: () => drop.classList.remove("drop"),
        ondrop: (e) => {
          e.preventDefault();
          drop.classList.remove("drop");
          send([...e.dataTransfer.files]);
        },
      },
      tr("Add photos or files, up to {0} MB each", BOOT.maxMb),
    );
    async function send(files) {
      drop.disabled = true;
      for (const f of files) {
        drop.textContent = tr("Sending {0}…", f.name);
        try {
          if (f.size > BOOT.maxMb * 1048576) throw new Error(tr("{0} is too big. The limit is {1} MB.", f.name, BOOT.maxMb));
          const d = new FormData();
          d.append("id", t.id);
          d.append("file", f);
          const j = await ask("upload", d);
          if (open?.id === t.id) open = j.ticket;
        } catch (e) {
          oops(e);
        }
      }
      if (open?.id === t.id) drawTicket(true);
      load();
    }
    return box(
      tr("Photos and files"),
      t.files.length > 0 &&
        h(
          "div",
          { class: "files" },
          t.files.map((f) =>
            h(
              "figure",
              null,
              h(
                "a",
                { href: url(f), target: "_blank", rel: "noopener", title: f.name },
                f.thumb ? h("img", { src: url(f, true), alt: f.name, loading: "lazy" }) : h("span", null, f.name),
              ),
              h(
                "figcaption",
                null,
                f.from === "customer" ? tr("Customer") : tr("Staff"),
                button(
                  tr("Delete"),
                  (e) => {
                    if (confirm(tr("Delete {0}? This cannot be undone.", f.name)))
                      act(e.target, "unfile", { file: f.id }, tr("Deleted"));
                  },
                  "small",
                ),
              ),
            ),
          ),
        ),
      drop,
      pick,
    );
  }

  function updatesBox(t) {
    const text = h("textarea", {
      rows: 3,
      placeholder: tr("Write to the customer, or a note for yourself"),
      "aria-label": tr("Message or note"),
    });
    const send = (reply) => (e) =>
      act(
        e.target,
        "note",
        { text: text.value, reply },
        reply
          ? (j) =>
              j.ticket.history.at(-1).emailed ? tr("Sent") : tr("Saved, but the email did not send. Check your email settings.")
          : tr("Note saved"),
      );
    const label = (x) =>
      ({
        stage: BOOT.stages[x.stage],
        reply: tr("To the customer"),
        customer: tr("From the customer"),
        note: tr("Private note"),
      })[x.kind] || "";
    const b = box(
      tr("Messages and history"),
      text,
      h(
        "div",
        { class: "row" },
        t.customer.email && button(tr("Send to customer"), send(true), "primary"),
        button(tr("Save private note"), send(false)),
      ),
      h(
        "ol",
        { class: "history" },
        t.history
          .slice()
          .reverse()
          .map((x) =>
            h(
              "li",
              { class: x.kind },
              h("div", { class: "small muted" }, [when(x.ts), label(x), x.by !== "customer" && x.by].filter(Boolean).join(", ")),
              x.text && h("div", { class: "said", dir: "auto" }, x.text),
              x.emailed != null &&
                h(
                  "div",
                  { class: "small " + (x.emailed ? "muted" : "bad-text") },
                  x.emailed ? tr("Emailed") : tr("The email did not send"),
                ),
            ),
          ),
      ),
    );
    b.id = "updates";
    return b;
  }
  function adminBox(t) {
    const note = field(tr("Private note. The customer never sees this."), t.private_note, { area: true, rows: 3 });
    return box(
      tr("Shop only"),
      note,
      h(
        "div",
        { class: "row" },
        button(tr("Save note"), (e) => act(e.target, "save", { private_note: note.box.value }, tr("Saved"))),
        button(t.archived ? tr("Take out of the archive") : tr("Archive"), (e) =>
          act(e.target, "archive", { on: !t.archived }, t.archived ? tr("Back on the board") : tr("Archived")),
        ),
        t.archived &&
          BOOT.me.owner &&
          button(
            tr("Delete for good"),
            (e) => {
              if (
                confirm(
                  tr(
                    "Delete {0}, its messages and its photos? This cannot be undone.\n\nInvoices are kept, here and in Stripe.",
                    t.id,
                  ),
                )
              )
                busy(e.target, async () => {
                  await ask("destroy", { id: t.id });
                  close();
                  toast(tr("Deleted"));
                  load();
                });
            },
            "danger",
          ),
      ),
      !t.archived &&
        h("p", { class: "small muted" }, tr("Archiving takes a ticket off the board and closes the customer's page for it.")),
    );
  }

  /* ---- the page ---- */
  async function logOut() {
    try {
      await ask("logout", {});
    } finally {
      location.reload();
    }
  }
  const chip = (id, text, onclick) =>
    h(
      "button",
      {
        type: "button",
        class: "chip",
        id,
        "aria-pressed": "false",
        onclick: (e) => {
          e.currentTarget.setAttribute("aria-pressed", String(onclick()));
          draw();
        },
      },
      text,
    );
  const views = [
    BOOT.dash && ["dash", tr("Dashboard")],
    ["board", tr("Board")],
    ["list", tr("List")],
    BOOT.book.on && ["cal", tr("Calendar")],
    BOOT.stock && ["stock", tr("Stock")],
    BOOT.books && ["books", tr("Invoices")],
  ]
    .filter(Boolean)
    .map(([k, v]) =>
      h(
        "button",
        {
          type: "button",
          "data-view": k,
          "aria-pressed": String(k === view),
          onclick: () => {
            look(k);
            if (["books", "cal"].includes(k)) return load(); // there is nothing to show until it has come
            draw();
            if (["dash", "stock"].includes(k)) load();
          },
        },
        v,
      ),
    );
  /** Change what the page shows. */
  function look(k) {
    view = k;
    views.forEach((b) => b.setAttribute("aria-pressed", String(b.dataset.view === k)));
    search.placeholder = { stock: tr("Search stock"), books: tr("Search invoices") }[k] || tr("Search repairs");
    search.setAttribute("aria-label", search.placeholder);
  }
  const search = h("input", {
    type: "search",
    placeholder: tr("Search repairs"),
    "aria-label": tr("Search repairs"),
    oninput: () => {
      show.q = search.value.trim();
      if (show.q && ["dash", "cal"].includes(view)) look("list"); // these have nothing to search
      draw();
    },
  });
  const prio = h(
    "select",
    {
      "aria-label": tr("Show by priority"),
      onchange: () => {
        show.priority = prio.value;
        draw();
      },
    },
    h("option", { value: "" }, tr("Any priority")),
    Object.entries(BOOT.priorities)
      .reverse()
      .map(([k, v]) => h("option", { value: k }, v)),
  );
  const whose = h(
    "select",
    {
      "aria-label": tr("Show by person"),
      onchange: () => {
        show.who = whose.value === "*" ? null : whose.value;
        draw();
      },
    },
    h("option", { value: "*" }, tr("Anybody")),
    h("option", { value: "" }, tr("Nobody yet")),
    BOOT.people.map((n) => h("option", { value: n }, n === BOOT.me.name ? tr("{0} (you)", n) : n)),
  );
  whose.value = "*";
  const filters = h(
    "span",
    { class: "filters" },
    chip("late", tr("Late"), () => (show.late = !show.late)),
    chip("fin", tr("Finished"), () => (show.finished = !show.finished)),
    chip("arc", tr("Archived"), () => (show.archived = !show.archived)),
    prio,
    BOOT.assign && whose,
  );
  document.body.classList.add("staff");
  document.body.append(
    h(
      "header",
      { class: "top" },
      h("h1", null, tr("Repair tickets"), h("span", null, BOOT.shop)),
      search,
      button(tr("New ticket"), newTicket, "primary"),
      button(tr("Settings"), () => Settings.open()),
      button(tr("Log out"), logOut, "logout"),
    ),
    h("div", { class: "bar" }, h("div", { class: "seg" }, views), h("span", { id: "count", class: "muted" }), filters),
    main,
    panel,
  );
  main.append(h("p", { class: "blank" }, tr("Loading…")));
  addEventListener("keydown", (e) => {
    if (e.key === "Escape" && panel.firstChild) close();
  });

  // The other files run just after this one, so wait for them.
  addEventListener("DOMContentLoaded", async () => {
    await load();
    const id = location.hash.slice(1);
    if (tickets.some((t) => t.id === id)) openTicket(id);
    const refresh = () => {
      if (document.visibilityState === "visible" && !drag) load();
    };
    const sweep = async () => {
      try {
        if (document.visibilityState === "visible" && (await ask("pay_sweep", {})).checked) load();
      } catch {
        /* it will be tried again */
      }
    };
    setInterval(refresh, 60000);
    setInterval(sweep, 600000);
    sweep();
    document.addEventListener("visibilitychange", refresh);
  });
  return { load, draw, changed, has, openTicket, sidePanel, box, close, logOut };
})();
