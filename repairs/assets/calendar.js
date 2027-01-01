/* Bookings on the staff page: the calendar, and the box in a ticket. Off until the owner turns them on in Settings. */
"use strict";
const Calendar = (function () {
  let week = null,
    from = "";
  const holds = (b) => !b.lost && (!b.until || b.until * 1000 > Date.now());

  /* ---- the calendar ---- */
  async function fresh() {
    week = await ask("book_week", undefined, { query: "&from=" + from });
    from = Object.keys(week.days)[0];
  }
  const go = (days) => {
    const d = new Date(from + "T12:00Z");
    d.setUTCDate(d.getUTCDate() + days);
    from = days ? d.toISOString().slice(0, 10) : "";
    return Staff.load();
  };
  const dayName = (d) => new Date(d + "T12:00").toLocaleDateString(LOCALE, { weekday: "short", day: "numeric", month: "short" });
  const span = (a, z) => tr("{0} to {1}", Times.clock(a), Times.clock(z));

  function view() {
    const all = Object.entries(week.days);
    return h(
      "div",
      { class: "listing" },
      h(
        "div",
        { class: "row tools" },
        button(tr("Block out time"), () => block(), "primary"),
        button(tr("Previous week"), () => go(-7)),
        button(tr("This week"), () => go(0)),
        button(tr("Next week"), () => go(7)),
        h("b", null, tr("{0} to {1}", dayName(all[0][0]), dayName(all[6][0]))),
      ),
      h(
        "div",
        { class: "week" },
        all.map(([d, x]) =>
          h(
            "section",
            { class: d === week.today ? "now" : "", "data-day": d },
            h("h2", null, dayName(d)),
            h("p", { class: "small muted" }, x.open.map(([a, z]) => span(a, z)).join(", ") || tr("Closed")),
            x.items.map(item),
          ),
        ),
      ),
    );
  }
  function item(b) {
    const what = b.ticket ? b.device || b.id : b.label || tr("Blocked out");
    return h(
      "button",
      {
        type: "button",
        class: "slot" + (b.ticket ? "" : " block") + (b.lost ? " lost" : ""),
        "data-id": b.id,
        onclick: () => (b.ticket ? Staff.openTicket(b.id) : blocked(b)),
      },
      h("b", null, b.lost ? h("s", null, span(b.start, b.end)) : span(b.start, b.end)),
      h("span", { dir: "auto" }, what),
      b.ticket && h("small", null, [b.id, b.name, b.who].filter(Boolean).join(", ")),
      b.lost && h("span", { class: "tag bad" }, tr("Needs a new time")),
      !b.lost && b.until > 0 && h("span", { class: "tag warn" }, tr("Held until {0}", Times.until(b.until))),
      b.free > b.end && h("small", null, tr("Clearing up until {0}", Times.clock(b.free))),
    );
  }

  /** Minutes from one time of day to another, such as 09:30 to 11:00. */
  const between = (a, z) => {
    const [x, y] = [a, z].map((t) => t.split(":").reduce((h, m) => h * 60 + Number(m), 0));
    return y - x;
  };
  function block() {
    const f = {
      date: field(tr("Day"), week.today > from ? week.today : from, { type: "date", min: week.today }),
      from: field(tr("From"), "", { type: "time" }),
      to: field(tr("To"), "", { type: "time" }),
      label: field(tr("What for"), "", { maxlength: 80, placeholder: tr("Such as lunch") }),
    };
    const all = h("input", { type: "checkbox", checked: true });
    const save = button(
      tr("Block out"),
      () =>
        busy(save, async () => {
          if (!f.date.box.value || !f.from.box.value || !f.to.box.value) throw new Error(tr("Choose a day and both times."));
          const length = between(f.from.box.value, f.to.box.value);
          if (length < 5) throw new Error(tr("The end has to be after the start."));
          await ask("book_block", {
            date: f.date.box.value,
            time: f.from.box.value,
            length,
            label: f.label.box.value,
            all: all.checked,
          });
          toast(tr("Saved"));
          Staff.close();
          Staff.load();
        }),
      "primary",
    );
    Staff.sidePanel(
      tr("Calendar"),
      tr("Block out time"),
      h(
        "p",
        { class: "muted" },
        tr("Nobody can book this time online. For whole days, list them under Settings, Bookings instead."),
      ),
      Staff.box(
        tr("Details"),
        f.date,
        h("div", { class: "pair" }, f.from, f.to),
        f.label,
        BOOT.book.places > 1 &&
          h("label", { class: "tick" }, all, tr("The whole shop. Untick it to take one of your {0} places.", BOOT.book.places)),
        save,
      ),
    );
    f.from.box.focus();
  }
  function blocked(b) {
    Staff.sidePanel(
      tr("Calendar"),
      b.label || tr("Blocked out"),
      Staff.box(
        tr("Details"),
        h("p", null, Times.full(b.start) + " " + tr("to {0}", Times.clock(b.end))),
        BOOT.book.places > 1 && h("p", { class: "small muted" }, b.all ? tr("The whole shop") : tr("One place")),
        b.start * 1000 > Date.now() - 86400000 &&
          button(
            tr("Remove"),
            (e) =>
              busy(e.target, async () => {
                await ask("book_unblock", { block: b.id });
                toast(tr("Removed"));
                Staff.close();
                Staff.load();
              }),
            "danger",
          ),
      ),
    );
  }

  /* ---- in a ticket ---- */
  async function draw(t, slot) {
    const list = h("div", null, h("p", { class: "muted" }, tr("Loading…")));
    empty(slot).append(Staff.box(tr("Booking"), list));
    let j = null;
    const tell = h("input", { type: "checkbox", checked: true });
    const telling = t.customer.email !== "" && h("label", { class: "tick" }, tell, tr("Email the customer"));
    /** Do something to the booking, then show how it is now. */
    async function act(btn, action, body, said) {
      await busy(btn, async () => {
        const send = (force) => ask(action, { id: t.id, email: tell.checked, force, ...body });
        try {
          j = await send(false);
        } catch (e) {
          if (e.kind !== "clash") throw e;
          if (!confirm(tr("That overlaps another booking. Book it anyway?"))) return;
          j = await send(true);
        }
        toast(
          j.emailed === false ? tr("Saved, but the email did not send. Check your email settings.") : said,
          j.emailed === false,
        );
        show();
        if (j.ticket) Staff.changed(j.ticket);
      });
    }
    function show() {
      const b = j.booking,
        on = b && holds(b);
      empty(list).append(
        ...[
          !b && h("p", { class: "muted" }, tr("Not booked in.")),
          b && on && h("p", { class: "booked" }, h("b", null, Times.full(b.start)), " " + tr("to {0}", Times.clock(b.end))),
          b && on && b.end * 1000 < Date.now() && h("p", { class: "small muted" }, tr("This time has passed.")),
          b?.lost &&
            h(
              "p",
              { class: "banner bad" },
              tr(
                "The customer paid the fee too late for {0}, which somebody else now has. They have been asked to choose a new time.",
                Times.full(b.start),
              ),
            ),
          b &&
            on &&
            b.until > 0 &&
            h("p", { class: "banner warn" }, tr("Held until {0}, waiting for the fee.", Times.until(b.until))),
          b &&
            !on &&
            !b.lost &&
            h("p", { class: "banner warn" }, tr("The fee was not paid in time, so this time is free again.")),
          h(
            "div",
            { class: "row" },
            on && b.until > 0 && button(tr("Keep it without the fee"), (e) => act(e.target, "book_keep", {}, tr("Booked"))),
            BOOT.book.on && !t.archived && button(on ? tr("Change time") : tr("Book a time"), choose, on ? "" : "primary"),
            on &&
              button(
                tr("Cancel booking"),
                (e) => {
                  if (confirm(tr("Cancel this booking?"))) act(e.target, "book_drop", {}, tr("Cancelled"));
                },
                "danger",
              ),
          ),
          b && on && telling,
        ].filter(Boolean),
      );
    }
    function choose() {
      const pick = Times.picker(j.times);
      const f = {
        date: field(tr("Day"), "", { type: "date" }),
        time: field(tr("Time"), "", { type: "time" }),
        length: field(tr("Minutes"), BOOT.book.length, { type: "number", min: 5, max: 1440 }),
      };
      const other = h(
        "details",
        null,
        h("summary", null, tr("Another time")),
        h("p", { class: "small muted" }, tr("Any time you like, even outside your opening hours.")),
        h("div", { class: "pair" }, f.date, f.time),
        f.length,
      );
      empty(list).append(
        pick,
        other,
        telling || "",
        h(
          "div",
          { class: "row" },
          button(
            tr("Book it"),
            (e) => {
              const own = other.open && f.date.box.value && f.time.box.value;
              if (!own && !pick.start) return toast(tr("Choose a time first."), true);
              act(
                e.target,
                "book_set",
                own
                  ? { date: f.date.box.value, time: f.time.box.value, length: Number(f.length.box.value) }
                  : { start: pick.start },
                tr("Booked"),
              );
            },
            "primary",
          ),
          button(tr("Back"), show),
        ),
      );
    }
    try {
      j = await ask("book_show", undefined, { query: "&id=" + encodeURIComponent(t.id) });
      show();
    } catch (e) {
      empty(list).append(h("p", { class: "bad-text" }, e.message));
    }
  }

  /* ---- on the board and the dashboard ---- */
  function tag(b) {
    if (!b) return null;
    if (b.lost) return h("span", { class: "tag bad" }, tr("Needs a new time"));
    if (!holds(b)) return null;
    const at =
      (Times.date(b.start) === Times.date(Date.now() / 1000) ? tr("Today") : Times.short(b.start)) + " " + Times.clock(b.start);
    return h("span", { class: "tag " + (b.until ? "warn" : "booked") }, b.until ? tr("Held: {0}", at) : tr("Booked: {0}", at));
  }
  /** The next few bookings, for the dashboard. */
  function next(tickets) {
    const list = tickets
      .filter((t) => !t.archived && t.book && holds(t.book) && t.book.end * 1000 > Date.now())
      .sort((a, b) => a.book.start - b.book.start);
    return Staff.box(
      tr("Coming up"),
      list.length
        ? h(
            "ul",
            { class: "look" },
            list.slice(0, 8).map((t) =>
              h(
                "li",
                {
                  tabindex: 0,
                  "data-id": t.id,
                  onclick: () => Staff.openTicket(t.id),
                  onkeydown: (e) => {
                    if (e.key === "Enter") Staff.openTicket(t.id);
                  },
                },
                h(
                  "div",
                  null,
                  h("b", null, t.device || tr("No device yet")),
                  h("div", { class: "small muted" }, [t.id, t.name, t.who].filter(Boolean).join(", ")),
                ),
                h("div", { class: "tags" }, tag(t.book)),
              ),
            ),
          )
        : h("p", { class: "muted" }, tr("No bookings yet.")),
      list.length > 8 && h("p", { class: "small muted" }, tr("Showing the first {0} of {1}.", 8, list.length)),
    );
  }
  return { fresh, view, draw, tag, next };
})();
