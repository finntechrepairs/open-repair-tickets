/* Choosing a time. Days and times are always shown as they are at the shop, wherever the person looking is. */
"use strict";
const Times = (function () {
  let zone = BOOT.book.zone;
  try {
    new Intl.DateTimeFormat("en", { timeZone: zone });
  } catch {
    zone = undefined; // a zone this browser has never heard of
  }
  const show = (ts, opts) => new Date(ts * 1000).toLocaleString(LOCALE, { timeZone: zone, ...opts });
  const clock = (ts) => show(ts, { hour: "numeric", minute: "2-digit" });
  const short = (ts) => show(ts, { weekday: "short", day: "numeric", month: "short" });
  /** Such as Tuesday 5 January 2027, 10:00. */
  const full = (ts) => tr("{0}, {1}", show(ts, { weekday: "long", day: "numeric", month: "long", year: "numeric" }), clock(ts));
  /** The date at the shop, such as 2027-01-31. */
  const date = (ts) => new Date(ts * 1000).toLocaleDateString("en-CA", { timeZone: zone });
  /** How long a time is held for, on the clock of the person looking. */
  const until = (ts) => new Date(ts * 1000).toLocaleTimeString(LOCALE, { hour: "numeric", minute: "2-digit" });

  /** Days to press, and the times on that day. times is {"2027-01-31": [when it starts, …]}. Read it with .start,
   *  which is null until a time is chosen. Pressing the chosen time again lets go of it. */
  function picker(times, onpick = () => {}) {
    const strip = h("div", { class: "days", role: "group", "aria-label": tr("Day") }),
      slots = h("div", { class: "slots", role: "group", "aria-label": tr("Time") }),
      n = h("div", { class: "times" }, strip, slots);
    let day = "";
    n.start = null;
    const press = (row, on) => {
      for (const b of row.children) b.setAttribute("aria-pressed", String(b.value === on));
    };
    const pick = (ts) => {
      n.start = ts;
      press(slots, String(ts));
      onpick(ts);
    };
    function open(d) {
      day = d;
      press(strip, d);
      empty(slots).append(
        ...times[d].map((ts) =>
          h(
            "button",
            {
              type: "button",
              value: String(ts),
              "aria-pressed": String(ts === n.start),
              onclick: () => pick(n.start === ts ? null : ts),
            },
            clock(ts),
          ),
        ),
      );
    }
    n.fresh = (t) => {
      times = t;
      const days = Object.keys(times);
      if (n.start && !days.some((d) => times[d].includes(n.start))) pick(null);
      empty(strip).append(
        ...days.map((d) =>
          h(
            "button",
            { type: "button", value: d, "aria-pressed": "false", onclick: () => open(d) },
            h("small", null, show(times[d][0], { weekday: "short" })),
            show(times[d][0], { day: "numeric", month: "short" }),
          ),
        ),
      );
      if (days.length) open(times[day] ? day : days[0]);
      else empty(slots).append(h("p", { class: "muted" }, tr("There are no free times at the moment.")));
    };
    n.fresh(times);
    const now = Math.floor(Date.now() / 1000);
    if (zone && clock(now) !== until(now))
      n.append(h("p", { class: "small muted" }, tr("Times are in the time zone of the shop.")));
    return n;
  }
  /** What a customer is told about a fee before they book. */
  const feeText = (fee) =>
    fee &&
    h(
      "div",
      { class: "banner warn" },
      h(
        "p",
        null,
        tr("Booking a time needs a payment first: {0}, {1}.", fee.label, fee.shown) + " ",
        tr("You pay it on the next page. We hold your time for 30 minutes while you do."),
      ),
      fee.taxes.length > 0 && h("p", { class: "small" }, fee.taxes.join(". ")),
      h("p", { class: "said", dir: "auto" }, fee.terms),
    );
  return { clock, short, full, date, until, picker, feeText };
})();
