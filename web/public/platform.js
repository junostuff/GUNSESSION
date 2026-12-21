"use strict";
/* Betreiber-Bereich: Reiter Vereine (nur im Mehrmandanten-Betrieb und nur im Betreiber-Mandanten sichtbar). */
(function () {
  if (!window.SB || typeof window.routes !== "function") return;
  const { h, api, field, msgBox } = window.SB;
  const st = { known: false, platform: false, loading: false };
  const STATUS = { active: "Aktiv", suspended: "Gesperrt" };
  const orig = window.routes;

  function detect() {
    if (st.loading) return;
    st.loading = true;
    api("GET", "platform/overview")
      .then(() => { st.platform = true; }, () => { st.platform = false; })
      .then(() => {
        st.known = true;
        st.loading = false;
        if (st.platform && typeof window.render === "function") window.render();
      });
  }

  async function viewClubs(c) {
    const out = h("div", {});
    const info = h("div", {});
    const body = h("tbody", {});
    const base = location.hostname.split(".").slice(1).join(".");

    const show = (msg, ok) => out.replaceChildren(...(msg ? [msgBox(msg, ok)] : []));
    const run = async (fn) => {
      try {
        const msg = await fn();
        await load();
        show(msg, true);
      } catch (err) {
        show(err.message, false);
      }
    };

    function remove(t) {
      const typed = prompt("Verein " + t.slug + " endgültig löschen? Alle Daten dieses Vereins werden entfernt, vorher wird eine Sicherung auf dem Server angelegt. Zur Bestätigung das Kürzel eingeben:");
      if (typed !== t.slug) return;
      run(async () => {
        const r = await api("DELETE", "platform/clubs/" + encodeURIComponent(t.slug) + "?confirm=" + encodeURIComponent(t.slug));
        return "Verein " + t.slug + " gelöscht. Sicherung auf dem Server: " + r.backup;
      });
    }

    function row(t) {
      const btns = [];
      if (!t.is_platform) {
        const next = t.status === "active" ? "suspended" : "active";
        btns.push(h("button", { class: "small secondary", onclick: () => run(async () => {
          await api("PUT", "platform/clubs/" + encodeURIComponent(t.slug), { status: next });
          return null;
        }) }, t.status === "active" ? "Sperren" : "Aktivieren"));
        btns.push(h("button", { class: "small danger", onclick: () => remove(t) }, "Löschen"));
      }
      return h("tr", {},
        h("td", {}, t.slug),
        h("td", {}, h("a", { href: location.protocol + "//" + t.host + "/", target: "_blank", rel: "noopener" }, t.host)),
        h("td", {}, t.is_platform ? "Betreiber" : "Verein"),
        h("td", {}, h("span", { class: "badge " + (t.status === "active" ? "active" : "disabled") }, STATUS[t.status] || t.status)),
        h("td", { class: "actions" }, btns));
    }

    async function load() {
      const o = await api("GET", "platform/overview");
      info.replaceChildren(h("p", {}, "Vereine: ", h("strong", {}, String(o.clubs)), " von höchstens ", h("strong", {}, String(o.license.max_clubs)),
        " · Lizenz: " + o.license.state + " · Update-Kanal: " + o.channel));
      body.replaceChildren(...o.tenants.map(row));
    }

    const form = h("form", { onsubmit: async (e) => {
      e.preventDefault();
      const f = new FormData(e.target);
      const btn = e.target.querySelector("button[type=submit]");
      btn.disabled = true;
      try {
        const r = await api("POST", "platform/clubs", {
          slug: f.get("slug"), host: f.get("host"), club_name: f.get("club_name"), admin_email: f.get("admin_email"),
          first_name: f.get("first_name"), last_name: f.get("last_name"), password: f.get("password") || null });
        e.target.reset();
        await load();
        show("Verein " + r.slug + " angelegt. Anmeldung unter " + location.protocol + "//" + r.host + "/ mit " + r.admin_email
          + " und dem Passwort " + r.admin_password + " (wird nur jetzt angezeigt).", true);
      } catch (err) {
        show(err.message, false);
      }
      btn.disabled = false;
    } },
      ...field("Kürzel (a-z, 0-9)", "slug", "text", { required: true, minlength: 2, maxlength: 31, pattern: "[a-z][a-z0-9]{1,30}", autocomplete: "off" }),
      ...field("Adresse (Hostname)", "host", "text", { required: true, maxlength: 253, placeholder: base ? "verein1." + base : "verein1.example.org", autocomplete: "off" }),
      ...field("Vereinsname", "club_name", "text", { required: true, maxlength: 120 }),
      ...field("E-Mail des Administrators", "admin_email", "email", { required: true, maxlength: 254, autocomplete: "off" }),
      ...field("Vorname", "first_name", "text", { required: true, maxlength: 80, autocomplete: "off" }),
      ...field("Nachname", "last_name", "text", { required: true, maxlength: 80, autocomplete: "off" }),
      ...field("Passwort (leer lassen = wird erzeugt)", "password", "text", { minlength: 12, maxlength: 256, autocomplete: "off" }),
      h("button", { type: "submit" }, "Verein anlegen"));

    const slugInput = form.querySelector("#slug");
    const hostInput = form.querySelector("#host");
    let hostTouched = false;
    hostInput.addEventListener("input", () => { hostTouched = true; });
    slugInput.addEventListener("input", () => {
      if (!hostTouched && base) hostInput.value = slugInput.value.toLowerCase() + "." + base;
    });

    c.replaceChildren(
      h("div", { class: "card" }, h("h2", {}, "Vereine"), info,
        h("div", { class: "scroll" }, h("table", {},
          h("thead", {}, h("tr", {}, ["Kürzel", "Adresse", "Art", "Status", ""].map((x) => h("th", {}, x)))), body)), out),
      h("div", { class: "card" }, h("h2", {}, "Neuen Verein anlegen"), form));
    await load();
  }

  window.SB.register({ path: "/clubs", label: "Vereine", role: "admin", view: viewClubs });
  window.routes = function () {
    if (!st.known) detect();
    const r = orig();
    return st.platform ? r : r.filter((x) => x.path !== "/clubs");
  };
})();
