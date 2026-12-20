"use strict";
const ROLE = { shooter: "Schütze", range_officer: "Beauftragter", admin: "Betreiber" };
const STATUS = { pending: "Wartet auf Freigabe", active: "Aktiv", disabled: "Gesperrt" };
const state = { user: null, club: { club_name: "Schießbuch" } };
const auth = { mode: "login", totp: false, msg: null, ok: false };
const root = document.getElementById("app");

function h(tag, attrs, ...kids) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (k.startsWith("on") && typeof v === "function") el.addEventListener(k.slice(2), v);
    else if (k === "class") el.className = v;
    else if (v === true) el.setAttribute(k, "");
    else if (v !== false && v != null) el.setAttribute(k, v);
  }
  for (const kid of kids.flat()) if (kid != null && kid !== false) el.append(kid);
  return el;
}

let refreshing = null;
function tryRefresh() {
  if (!refreshing) {
    refreshing = fetch("/api/v1/auth/refresh", {
      method: "POST", credentials: "same-origin",
      headers: { "X-SB-CSRF": "1", "Content-Type": "application/json" }, body: "{}",
    }).then((r) => r.ok).catch(() => false).finally(() => { refreshing = null; });
  }
  return refreshing;
}

async function api(method, path, body, retry = true) {
  const opt = { method, credentials: "same-origin", headers: { "X-SB-CSRF": "1" } };
  if (body !== undefined) {
    opt.headers["Content-Type"] = "application/json";
    opt.body = JSON.stringify(body);
  }
  const res = await fetch("/api/v1/" + path, opt);
  if (res.status === 401 && retry && !path.startsWith("auth/login") && !path.startsWith("auth/refresh")
      && !path.startsWith("auth/logout") && await tryRefresh()) {
    return api(method, path, body, false);
  }
  let data = null;
  try { data = await res.json(); } catch (e) { /* leer */ }
  if (!res.ok) {
    const e = data && data.error;
    const err = new Error(e && e.message ? e.message : "Fehler " + res.status);
    err.status = res.status;
    err.code = e && e.code ? e.code : "";
    throw err;
  }
  return data;
}

function msgBox(text, ok) {
  return text ? h("div", { class: "msg " + (ok ? "ok" : "err") }, text) : null;
}

function field(label, name, type, extra) {
  return [h("label", { for: name }, label), h("input", Object.assign({ id: name, name, type: type || "text" }, extra || {}))];
}

function setTitle() {
  document.title = state.club.club_name + " – Schießbuch";
}

/* ---------- Anmeldung ---------- */
function renderAuth() {
  const isLogin = auth.mode === "login";
  const form = h("form", { onsubmit: isLogin ? onLogin : onRegister, autocomplete: "on" },
    ...(isLogin ? [] : [
      ...field("Vorname", "first_name", "text", { required: true, maxlength: 80, autocomplete: "given-name" }),
      ...field("Nachname", "last_name", "text", { required: true, maxlength: 80, autocomplete: "family-name" }),
      ...field("Mitgliedsnummer (optional)", "member_no", "text", { maxlength: 40 }),
    ]),
    ...field("E-Mail", "email", "email", { required: true, autocomplete: "username" }),
    ...field(isLogin ? "Passwort" : "Passwort (mindestens 12 Zeichen)", "password", "password",
      isLogin ? { required: true, autocomplete: "current-password" } : { required: true, minlength: 12, autocomplete: "new-password" }),
    isLogin && auth.totp ? field("Code der Authenticator-App", "totp", "text", { required: true, inputmode: "numeric", maxlength: 10, autocomplete: "one-time-code" }) : null,
    msgBox(auth.msg, auth.ok),
    h("button", { type: "submit" }, isLogin ? "Anmelden" : "Registrieren"),
  );
  const tab = (mode, text) => h("button", { type: "button", class: auth.mode === mode ? "" : "secondary",
    onclick: () => { Object.assign(auth, { mode, msg: null, totp: false }); render(); } }, text);
  root.replaceChildren(h("div", { class: "auth" },
    h("h1", {}, state.club.club_name),
    h("div", { class: "card" }, h("div", { class: "tabs" }, tab("login", "Anmelden"), tab("register", "Registrieren")), form),
  ));
}

async function onLogin(e) {
  e.preventDefault();
  const f = new FormData(e.target);
  const btn = e.target.querySelector("button[type=submit]");
  btn.disabled = true;
  try {
    const r = await api("POST", "auth/login", {
      email: f.get("email"), password: f.get("password"), totp: f.get("totp") || null, client_type: "web" });
    state.user = r.user;
    auth.msg = null; auth.totp = false;
    location.hash = "#/";
    render();
  } catch (err) {
    if (err.code === "totp_required") { auth.totp = true; auth.msg = "Bitte den Code deiner Authenticator-App eingeben."; auth.ok = true; }
    else { auth.msg = err.message; auth.ok = false; }
    renderAuth();
  }
}

async function onRegister(e) {
  e.preventDefault();
  const f = new FormData(e.target);
  try {
    const r = await api("POST", "auth/register", {
      email: f.get("email"), password: f.get("password"), first_name: f.get("first_name"),
      last_name: f.get("last_name"), member_no: f.get("member_no") || null });
    Object.assign(auth, { mode: "login", msg: r.message, ok: true });
  } catch (err) {
    Object.assign(auth, { msg: err.message, ok: false });
  }
  renderAuth();
}

/* ---------- Rahmen ---------- */
const isStaff = () => state.user.role === "admin" || state.user.role === "range_officer";
const isAdmin = () => state.user.role === "admin";

function routes() {
  const r = [{ path: "/", label: "Übersicht", view: viewHome }];
  if (isStaff()) r.push({ path: "/users", label: "Mitglieder", view: viewUsers });
  if (isAdmin()) r.push({ path: "/club", label: "Verein", view: viewClub });
  r.push({ path: "/profile", label: "Mein Konto", view: viewProfile });
  return r;
}

async function render() {
  setTitle();
  if (!state.user) return renderAuth();
  const list = routes();
  const cur = (location.hash.slice(1) || "/");
  const route = list.find((x) => x.path === cur) || list[0];
  const content = h("main", {});
  root.replaceChildren(
    h("header", { class: "top" },
      h("h1", {}, state.club.club_name),
      h("span", { class: "who" }, state.user.first_name + " " + state.user.last_name + " · " + ROLE[state.user.role]),
      h("button", { class: "secondary small", onclick: logout }, "Abmelden")),
    h("nav", { class: "main" }, list.map((x) => h("a", { href: "#" + x.path, class: x.path === route.path ? "active" : "" }, x.label))),
    content,
  );
  try { await route.view(content); }
  catch (err) { content.replaceChildren(msgBox(err.message, false)); }
}

async function logout() {
  try { await api("POST", "auth/logout"); } catch (e) { /* egal */ }
  state.user = null;
  Object.assign(auth, { mode: "login", msg: null, totp: false });
  render();
}

/* ---------- Ansichten ---------- */
async function viewHome(c) {
  const cards = [
    h("div", { class: "card" }, h("h2", {}, "Meine Termine"), h("p", { class: "muted" }, "Hier erscheinen deine bestätigten Trainings, sobald die Terminverwaltung freigeschaltet ist.")),
    h("div", { class: "card" }, h("h2", {}, "Meine Waffen"), h("p", { class: "muted" }, "Die persönliche Waffenbibliothek folgt in einer der nächsten Ausbaustufen.")),
  ];
  const head = h("div", { class: "card" }, h("h2", {}, "Willkommen, " + state.user.first_name + "!"),
    h("p", {}, "Du bist angemeldet als ", h("strong", {}, ROLE[state.user.role]), "."));
  c.replaceChildren(head);
  if (isStaff()) {
    const pend = await api("GET", "users?status=pending");
    if (pend.length) c.append(h("div", { class: "card" }, h("h2", {}, "Offene Registrierungen"),
      h("p", {}, pend.length + (pend.length === 1 ? " Konto wartet" : " Konten warten") + " auf Freigabe. "),
      h("a", { href: "#/users" }, "Jetzt prüfen")));
  }
  c.append(h("div", { class: "grid" }, cards));
}

async function viewUsers(c) {
  const q = h("input", { type: "search", placeholder: "Name, E-Mail oder Mitgliedsnr. suchen" });
  const st = h("select", {}, h("option", { value: "" }, "Alle Status"),
    ...Object.entries(STATUS).map(([k, v]) => h("option", { value: k }, v)));
  const body = h("tbody", {});
  const info = h("div", {});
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
  function row(u) {
    const self = u.id === state.user.id;
    const canManage = isAdmin() || u.role === "shooter";
    const btns = [];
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
  c.replaceChildren(h("div", { class: "card" }, h("h2", {}, "Mitglieder"),
    h("div", { class: "toolbar" }, q, st), info,
    h("div", { class: "scroll" }, h("table", {},
      h("thead", {}, h("tr", {}, ["Name", "E-Mail", "Mitgl.-Nr.", "Rolle", "Status", ""].map((x) => h("th", {}, x)))), body))));
  await load();
}

async function viewClub(c) {
  const s = await api("GET", "club/settings");
  const out = h("div", {});
  const form = h("form", { onsubmit: async (e) => {
    e.preventDefault();
    const f = new FormData(e.target);
    try {
      await api("PUT", "club/settings", { club_name: f.get("club_name"), address: f.get("address") || null });
      state.club.club_name = f.get("club_name").trim();
      setTitle();
      document.querySelector("header.top h1").textContent = state.club.club_name;
      out.replaceChildren(msgBox("Gespeichert.", true));
    } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
  } },
    ...field("Vereinsname", "club_name", "text", { required: true, maxlength: 120, value: s.club_name }),
    ...field("Adresse", "address", "text", { maxlength: 300, value: s.address || "" }),
    out, h("button", { type: "submit" }, "Speichern"));
  c.replaceChildren(h("div", { class: "card" }, h("h2", {}, "Vereinsdaten"), form));
}

async function viewProfile(c) {
  const u = state.user;
  const out = h("div", {});
  const form = h("form", { onsubmit: async (e) => {
    e.preventDefault();
    const f = new FormData(e.target);
    try {
      await api("POST", "auth/me/password", { current: f.get("current"), new: f.get("new") });
      e.target.reset();
      out.replaceChildren(msgBox("Passwort geändert.", true));
    } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
  } },
    ...field("Aktuelles Passwort", "current", "password", { required: true, autocomplete: "current-password" }),
    ...field("Neues Passwort (mindestens 12 Zeichen)", "new", "password", { required: true, minlength: 12, autocomplete: "new-password" }),
    out, h("button", { type: "submit" }, "Passwort ändern"));
  c.replaceChildren(
    h("div", { class: "card" }, h("h2", {}, "Mein Konto"),
      h("p", {}, u.first_name + " " + u.last_name), h("p", { class: "muted" }, u.email + (u.member_no ? " · Mitgl.-Nr. " + u.member_no : "") + " · " + ROLE[u.role])),
    h("div", { class: "card" }, h("h2", {}, "Passwort ändern"), form));
}

/* ---------- Start ---------- */
window.addEventListener("hashchange", () => { if (state.user) render(); });
(async function init() {
  try { state.club = await api("GET", "club/public"); } catch (e) { /* Standardname */ }
  try { state.user = await api("GET", "auth/me"); } catch (e) { state.user = null; }
  render();
})();
