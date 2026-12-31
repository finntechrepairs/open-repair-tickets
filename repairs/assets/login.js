/* The staff log-in page. */
"use strict";
(function () {
  function login() {
    const name = field("Login name", "", { autocomplete: "username", autocapitalize: "none", required: true });
    const pass = field("Password", "", { type: "password", autocomplete: "current-password", required: true });
    const code = field("6-digit code", "", {
      inputmode: "numeric",
      autocomplete: "one-time-code",
      maxlength: 7,
      help: "From your authenticator app",
    });
    code.hidden = true;
    const err = h("p", { class: "error", role: "alert" });
    const go = h("button", { class: "btn primary wide" }, "Log in");
    const form = h(
      "form",
      { class: "panel narrow" },
      h("h1", null, "Repair tickets"),
      h("p", { class: "muted" }, BOOT.shop),
      name,
      pass,
      code,
      go,
      err,
      h("p", null, h("a", { href: "#forgot", onclick: forgot }, "Can't log in?")),
    );
    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      go.disabled = true;
      err.textContent = "";
      try {
        await ask("login", { name: name.box.value, pass: pass.box.value, code: code.box.value });
        location.reload();
      } catch (x) {
        const first = x.kind === "code" && code.hidden;
        if (x.kind === "code") {
          code.hidden = false;
          code.box.value = "";
          code.box.focus();
        }
        err.textContent = first ? "" : x.message;
        go.disabled = false;
      }
    });
    show(form);
    name.box.focus();
  }
  function forgot(e) {
    e.preventDefault();
    const code = field("The code you put in the file", "", { required: true, autocomplete: "off" });
    const name = field("Login name", "", { autocomplete: "username", autocapitalize: "none", required: true });
    const pass = field("New password", "", {
      type: "password",
      autocomplete: "new-password",
      minlength: BOOT.min,
      required: true,
      help: "At least " + BOOT.min + " characters",
    });
    const err = h("p", { class: "error", role: "alert" }),
      go = h("button", { class: "btn primary wide" }, "Set the new password");
    const form = h(
      "form",
      { class: "panel narrow" },
      h("h1", null, "Can't log in?"),
      h("p", { class: "muted" }, "Staff: ask the owner to remove your login and make a new one."),
      h("p", { class: "muted" }, "Owner: this resets your password and turns two-step login off."),
      h(
        "ol",
        { class: "steps-list" },
        h("li", null, "In your host's file manager, open the app's data folder. Its path is in config.php."),
        h(
          "li",
          null,
          "Make a file there called ",
          h("code", null, "reset-login.txt"),
          " and type a code of at least 10 characters in it.",
        ),
        h("li", null, "Fill this in. The file is deleted for you."),
      ),
      code,
      name,
      pass,
      go,
      err,
      h(
        "p",
        null,
        h(
          "a",
          {
            href: "#login",
            onclick: (x) => {
              x.preventDefault();
              login();
            },
          },
          "Back to log in",
        ),
      ),
    );
    form.addEventListener("submit", async (x) => {
      x.preventDefault();
      go.disabled = true;
      err.textContent = "";
      try {
        await ask("reset", { code: code.box.value, name: name.box.value, pass: pass.box.value });
        location.reload();
      } catch (y) {
        err.textContent = y.message;
        go.disabled = false;
      }
    });
    show(form);
  }
  function show(form) {
    let c = $(".center");
    if (!c) {
      c = h("div", { class: "center" });
      document.body.append(c);
    }
    empty(c).append(form);
  }
  login();
})();
