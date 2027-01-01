/* Open Repair Tickets: helpers used by every page.
   Text is always added as text, never as HTML, so nothing a customer types
   can run as code. */
"use strict";

/* Wording. The tr function gives its text in the shop's language, with {0}, {1} and so on replaced by what follows.
 * The page loads a file from assets/lang/ that sets ORT_LANG. Anything that file lacks stays in English. */
const LANG = window.ORT_LANG || {};
const tr = (s, ...a) => (LANG[s] || s).replace(/\{(\d+)\}/g, (m, i) => (i in a ? a[i] : m));
/* Dates follow the shop's language. In English they follow the browser, as British and American dates differ. */
const LOCALE = document.documentElement.lang === "en" ? undefined : document.documentElement.lang;
const BOOT = JSON.parse(document.body.dataset.boot);
const $ = (sel, from = document) => from.querySelector(sel);

/** Make an element: h("p", {class: "muted"}, "Hello ", h("b", null, "there")). */
function h(tag, attrs, ...kids) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v == null || v === false) continue;
    if (k === "class") n.className = v;
    else if (k.startsWith("on")) n.addEventListener(k.slice(2), v);
    else if (k === "value" || k === "checked" || k === "disabled") n[k] = v;
    else n.setAttribute(k, v === true ? "" : v);
  }
  n.append(...kids.flat(5).filter((x) => x != null && x !== false && x !== ""));
  return n;
}
const empty = (n) => {
  n.replaceChildren();
  return n;
};
const button = (text, onclick, cls = "") => h("button", { type: "button", class: "btn " + cls, onclick }, text);

/** A label with its box. opts.choices makes a drop-down, opts.area a larger box. Read it with .box.value */
function field(label, value, opts = {}) {
  const { choices, area, help, ...attrs } = opts;
  const box = choices
    ? h(
        "select",
        attrs,
        choices.map(([v, t]) => h("option", { value: v, selected: v === value }, t)),
      )
    : h(area ? "textarea" : "input", attrs);
  if (!choices || choices.some(([v]) => v === value)) box.value = value ?? "";
  const n = h("label", { class: "field" }, h("span", null, label), box, help && h("small", null, help));
  n.box = box;
  return n;
}
function toast(text, bad) {
  $(".toast")?.remove();
  const t = h("div", { class: "toast" + (bad ? " bad" : ""), role: bad ? "alert" : "status" }, text);
  document.body.append(t);
  setTimeout(() => t.remove(), bad ? 6000 : 2600);
}
const oops = (e) => toast(e.message, true);

/** Ask the server. Give a body to change something. Throws an Error whose message can be shown. */
async function ask(action, body, opts = {}) {
  const init = { credentials: "same-origin", headers: {} };
  if (body !== undefined) {
    init.method = "POST";
    init.headers["X-ORT"] = ask.code || "1";
    if (body instanceof FormData) init.body = body;
    else {
      init.headers["Content-Type"] = "application/json";
      init.body = JSON.stringify(body);
    }
  }
  let r, j;
  try {
    r = await fetch("index.php?api=" + action + (opts.query || ""), init);
  } catch {
    throw new Error(tr("No connection. Check your internet and try again."));
  }
  try {
    j = await r.json();
  } catch {
    throw new Error(
      r.status === 413
        ? tr("That file is too big for this website.")
        : tr("The website did not answer properly ({0}). Please try again.", r.status),
    );
  }
  if (!r.ok || !j.ok) {
    const e = new Error(j.error || tr("Something went wrong."));
    e.kind = j.kind;
    e.status = r.status;
    throw e;
  }
  return j;
}
/** Run a button's job once at a time, showing any problem. */
async function busy(btn, job) {
  if (btn.disabled) return;
  btn.disabled = true;
  try {
    return await job();
  } catch (e) {
    oops(e);
  } finally {
    btn.disabled = false;
  }
}

/* Money is kept in whole pennies or cents. */
const money = (n, symbol = BOOT.symbol) =>
  (n < 0 ? "-" : "") +
  symbol +
  (Math.abs(n) / 100).toLocaleString("en-GB", { minimumFractionDigits: n % 100 ? 2 : 0, maximumFractionDigits: 2 });
const plain = (n) => (n == null ? "" : (n / 100).toFixed(2).replace(/\.00$/, ""));
function readMoney(v) {
  let s = String(v).replace(/[^\d.,-]/g, "");
  s = /^-?\d+,\d{1,2}$/.test(s) ? s.replace(",", ".") : s.replace(/,/g, "");
  return /^-?\d{1,7}(\.\d{1,2})?$/.test(s) ? Math.round(Number(s) * 100) : null;
}
/** Today where this person is, such as 2027-01-31. */
const today = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
const day = (ts) => new Date(ts * 1000).toLocaleDateString(LOCALE, { day: "numeric", month: "short", year: "numeric" });
const when = (ts) =>
  new Date(ts * 1000).toLocaleString(LOCALE, { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" });

/** Cloudflare's spam check, if the shop uses it. .token() gives the answer; .again() asks afresh. */
function spamCheck(action) {
  const n = h("div", { class: "check" });
  let token = "",
    id = null;
  n.token = () => token;
  n.on = !!BOOT.check;
  n.again = () => {
    token = "";
    if (id !== null) turnstile.reset(id);
  };
  if (n.on)
    (function draw() {
      if (!window.turnstile || !n.isConnected) return setTimeout(draw, 150);
      id = turnstile.render(n, {
        sitekey: BOOT.check,
        action,
        theme: document.documentElement.dataset.theme,
        callback: (t) => {
          token = t;
        },
        "expired-callback": () => {
          token = "";
        },
        "error-callback": () => {
          token = "";
        },
      });
    })();
  return n;
}
/** The frame around every customer page. */
function shell(title, ...kids) {
  let w = $(".wrap");
  if (!w) {
    w = h("div", { class: "wrap" });
    document.body.append(w);
  }
  empty(w).append(
    h(
      "header",
      { class: "brand" },
      BOOT.home ? h("a", { href: BOOT.home }, BOOT.shop) : h("b", null, BOOT.shop),
      title && h("span", null, title),
    ),
    h("main", null, ...kids),
    BOOT.privacy ? h("footer", { class: "foot" }, h("a", { href: BOOT.privacy }, tr("Privacy policy"))) : "",
  );
  return w;
}
