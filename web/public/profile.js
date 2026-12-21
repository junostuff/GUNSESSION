"use strict";
/* Namen und Stammdaten: Jeder Benutzer ändert seine eigenen Daten unter Mein Konto, der Betreiber (Rolle admin) die Daten aller Mitglieder. */
(function () {
  function userForm(o) {
    const { h, field, msgBox } = window.SB;
    const u = o.user;
    const out = h("div", {});
    return h("form", { onsubmit: async (e) => {
      e.preventDefault();
      const f = new FormData(e.target);
      const body = { first_name: f.get("first_name"), last_name: f.get("last_name"), member_no: f.get("member_no") || null, email: f.get("email") };
      if (o.self) body.current_password = f.get("current_password") || "";
      try {
        const r = await o.save(body);
        out.replaceChildren(msgBox("Gespeichert.", true));
        if (o.done) await o.done(r);
      } catch (err) {
        out.replaceChildren(msgBox(err.message, false));
      }
    } },
      ...field("Vorname", o.prefix + "first", "text", { name: "first_name", required: true, maxlength: 80, value: u.first_name }),
      ...field("Nachname", o.prefix + "last", "text", { name: "last_name", required: true, maxlength: 80, value: u.last_name }),
      ...field("Mitgliedsnummer (optional)", o.prefix + "no", "text", { name: "member_no", maxlength: 40, value: u.member_no || "" }),
      ...field("E-Mail", o.prefix + "mail", "email", { name: "email", required: true, maxlength: 254, value: u.email }),
      o.self ? field("Aktuelles Passwort (nur nötig, wenn du die E-Mail-Adresse änderst)", o.prefix + "pw", "password", { name: "current_password", autocomplete: "current-password" }) : null,
      out,
      h("button", { type: "submit" }, "Speichern"));
  }

  function refreshHeader() {
    const s = window.SB.state;
    const who = document.querySelector("header.top .who");
    if (who && typeof ROLE !== "undefined") who.textContent = s.user.first_name + " " + s.user.last_name + " · " + ROLE[s.user.role];
  }

  function selfCard() {
    const { h, api, state } = window.SB;
    return h("div", { class: "card" }, h("h2", {}, "Meine Daten"),
      userForm({
        prefix: "me_", self: true, user: state.user,
        save: (b) => api("PUT", "auth/me", b),
        done: (r) => { Object.assign(state.user, r); refreshHeader(); },
      }));
  }

  async function viewUsers(c) {
    const { h, api, msgBox, isAdmin, state } = window.SB;
    const q = h("input", { type: "search", placeholder: "Name, E-Mail oder Mitgliedsnr. suchen" });
    const st = h("select", {}, h("option", { value: "" }, "Alle Status"),
      ...Object.entries(STATUS).map(([k, v]) => h("option", { value: k }, v)));
    const body = h("tbody", {});
    const info = h("div", {});
    const editBox = h("div", {});
    async function load() {
      const p = new URLSearchParams();
      if (q.value.trim()) p.set("q", q.value.trim());
      if (st.value) p.set("status", st.value);
      const rows = await api("GET", "users?" + p);
      body.replaceChildren(...rows.map(row));
      info.replaceChildren(h("p", { class: "muted" }, rows.length + " Einträge"));
    }
    async function act(u, action, text) {
      if (text && !confirm(text)) return;
      try { await api("POST", "users/" + u.id + "/" + action); await load(); }
      catch (err) { info.replaceChildren(msgBox(err.message, false)); }
    }
    function edit(u) {
      editBox.replaceChildren(h("div", { class: "card" },
        h("h2", {}, "Mitglied bearbeiten"),
        userForm({ prefix: "ue_", self: false, user: u, save: (b) => api("PUT", "users/" + u.id, b), done: () => load() }),
        h("div", { class: "btnrow" }, h("button", { type: "button", class: "secondary", onclick: () => editBox.replaceChildren() }, "Schließen"))));
      window.scrollTo({ top: 0, behavior: "smooth" });
    }
    function row(u) {
      const self = u.id === state.user.id;
      const canManage = isAdmin() || u.role === "shooter";
      const btns = [];
      if (isAdmin()) btns.push(h("button", { class: "small secondary", onclick: () => edit(u) }, "Bearbeiten"));
      if (canManage && !self) {
        if (u.status === "pending") btns.push(h("button", { class: "small", onclick: () => act(u, "approve") }, "Freigeben"));
        if (u.status !== "disabled") btns.push(h("button", { class: "small danger", onclick: () => act(u, "disable", u.first_name + " " + u.last_name + " sperren?") }, "Sperren"));
        if (u.status === "disabled") btns.push(h("button", { class: "small", onclick: () => act(u, "enable") }, "Entsperren"));
      }
      let roleCell = ROLE[u.role];
      if (isAdmin() && !self) {
        roleCell = h("select", { onchange: async (e) => {
          try { await api("PUT", "users/" + u.id + "/role", { role: e.target.value }); await load(); }
          catch (err) { info.replaceChildren(msgBox(err.message, false)); await load(); }
        } }, ...Object.entries(ROLE).map(([k, v]) => h("option", Object.assign({ value: k }, k === u.role ? { selected: true } : {}), v)));
      }
      return h("tr", {},
        h("td", {}, u.last_name + ", " + u.first_name), h("td", {}, u.email), h("td", {}, u.member_no || "–"),
        h("td", {}, roleCell), h("td", {}, h("span", { class: "badge " + u.status }, STATUS[u.status])),
        h("td", { class: "actions" }, btns));
    }
    let t; q.addEventListener("input", () => { clearTimeout(t); t = setTimeout(() => load().catch(() => {}), 250); });
    st.addEventListener("change", () => load().catch(() => {}));
    c.replaceChildren(editBox, h("div", { class: "card" }, h("h2", {}, "Mitglieder"),
      h("div", { class: "toolbar" }, q, st), info,
      h("div", { class: "scroll" }, h("table", {},
        h("thead", {}, h("tr", {}, ["Name", "E-Mail", "Mitgl.-Nr.", "Rolle", "Status", ""].map((x) => h("th", {}, x)))), body))));
    await load();
  }

  document.addEventListener("DOMContentLoaded", () => {
    if (!window.SB) return;
    const origProfile = window.viewProfile;
    if (typeof origProfile === "function") {
      window.viewProfile = async function (c) {
        await origProfile(c);
        c.prepend(selfCard());
      };
    }
    if (typeof window.viewUsers === "function") window.viewUsers = viewUsers;
  });
})();
