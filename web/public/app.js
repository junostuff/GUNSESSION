"use strict";
const ROLE = { shooter: "Schütze", range_officer: "Beauftragter", admin: "Betreiber" };
const STATUS = { pending: "Wartet auf Freigabe", active: "Aktiv", disabled: "Gesperrt" };
const JOB_STATE = {
  verified: "Paket geprüft", backup: "Datenbank-Backup", applying: "Dateien werden entpackt", migrating: "Datenbank wird migriert",
  health_check: "Funktionsprüfung", done: "Fertig", failed: "Fehlgeschlagen", rolled_back: "Zurückgesetzt",
};
const JOB_END = ["done", "failed", "rolled_back"];
const state = { user: null, club: { club_name: "Schießbuch" } };
const auth = { mode: "login", totp: false, msg: null, ok: false, token: null };
const root = document.getElementById("app");
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const RANK = { user: 1, staff: 2, admin: 3 };
const modRoutes = [];
let modulesLoaded = false;

function h(tag, attrs, ...kids) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (k.startsWith("on") && typeof v === "function") el.addEventListener(k.slice(2), v);
    else if (k === "class") el.className = v;
    else if (v === true) el.setAttribute(k, "");
    else if (v !== false && v != null) el.setAttribute(k, v);
  }
  for (const kid of kids.flat(Infinity)) if (kid != null && kid !== false) el.append(kid);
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
  if (body instanceof FormData) {
    opt.body = body;
  } else if (body !== undefined) {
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
    const fallback = res.status === 413 ? "Die Datei ist größer als das erlaubte Upload-Limit." : "Fehler " + res.status;
    const err = new Error(e && e.message ? e.message : fallback);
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

/* ---------- Module ---------- */
async function loadModules() {
  if (modulesLoaded) return;
  modulesLoaded = true;
  let list = [];
  try { list = await api("GET", "modules/ui"); } catch (e) { return; }
  await Promise.all(list.map((m) => new Promise((resolve) => {
    const s = document.createElement("script");
    s.src = m.script;
    s.onload = resolve;
    s.onerror = resolve;
    document.head.append(s);
  })));
}

/* ---------- Anmeldung ---------- */
function renderAuth() {
  const mode = auth.mode;
  const goto = (m) => { Object.assign(auth, { mode: m, msg: null, totp: false }); render(); };
  let form;
  let tabs = null;
  if (mode === "forgot") {
    form = h("form", { onsubmit: onForgot },
      h("p", { class: "muted" }, "Gib deine E-Mail-Adresse ein. Wenn ein aktives Konto existiert, schicken wir dir einen Link zum Zurücksetzen."),
      ...field("E-Mail", "email", "email", { required: true, autocomplete: "username" }),
      msgBox(auth.msg, auth.ok),
      h("button", { type: "submit" }, "Link anfordern"),
      h("button", { type: "button", class: "secondary", onclick: () => goto("login") }, "Zurück zur Anmeldung"));
  } else if (mode === "reset") {
    form = h("form", { onsubmit: onReset },
      h("p", { class: "muted" }, "Lege ein neues Passwort fest."),
      ...field("Neues Passwort (mindestens 12 Zeichen)", "new", "password", { required: true, minlength: 12, autocomplete: "new-password" }),
      ...field("Neues Passwort wiederholen", "new_confirm", "password", { required: true, minlength: 12, autocomplete: "new-password" }),
      msgBox(auth.msg, auth.ok),
      h("button", { type: "submit" }, "Passwort speichern"),
      h("button", { type: "button", class: "secondary", onclick: () => { location.hash = "#/"; goto("login"); } }, "Abbrechen"));
  } else {
    const isLogin = mode === "login";
    form = h("form", { onsubmit: isLogin ? onLogin : onRegister, autocomplete: "on" },
      ...(isLogin ? [] : [
        ...field("Vorname", "first_name", "text", { required: true, maxlength: 80, autocomplete: "given-name" }),
        ...field("Nachname", "last_name", "text", { required: true, maxlength: 80, autocomplete: "family-name" }),
        ...field("Mitgliedsnummer (optional)", "member_no", "text", { maxlength: 40 }),
      ]),
      ...field("E-Mail", "email", "email", { required: true, autocomplete: "username" }),
      ...field(isLogin ? "Passwort" : "Passwort (mindestens 12 Zeichen)", "password", "password",
        isLogin ? { required: true, autocomplete: "current-password" } : { required: true, minlength: 12, autocomplete: "new-password" }),
      isLogin ? null : field("Passwort wiederholen", "password_confirm", "password", { required: true, minlength: 12, autocomplete: "new-password" }),
      isLogin && auth.totp ? field("Code der Authenticator-App", "totp", "text", { required: true, inputmode: "numeric", maxlength: 10, autocomplete: "one-time-code" }) : null,
      msgBox(auth.msg, auth.ok),
      h("button", { type: "submit" }, isLogin ? "Anmelden" : "Registrieren"),
      isLogin ? h("button", { type: "button", class: "secondary small", onclick: () => goto("forgot") }, "Passwort vergessen?") : null,
    );
    const tab = (m, text) => h("button", { type: "button", class: auth.mode === m ? "" : "secondary", onclick: () => goto(m) }, text);
    tabs = h("div", { class: "tabs" }, tab("login", "Anmelden"), tab("register", "Registrieren"));
  }
  root.replaceChildren(h("div", { class: "auth" },
    h("h1", {}, state.club.club_name),
    h("div", { class: "card" }, tabs, form),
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
    await loadModules();
    location.hash = "#/";
    render();
  } catch (err) {
    if (err.code === "totp_required") { auth.totp = true; auth.msg = "Bitte den Code deiner Authenticator-App eingeben."; auth.ok = true; }
    else { auth.msg = err.message; auth.ok = false; }
    renderAuth();
  }
}

async function onForgot(e) {
  e.preventDefault();
  const f = new FormData(e.target);
  try {
    const r = await api("POST", "auth/forgot", { email: f.get("email") });
    Object.assign(auth, { mode: "login", msg: r.message, ok: true });
  } catch (err) {
    Object.assign(auth, { msg: err.message, ok: false });
  }
  renderAuth();
}

async function onReset(e) {
  e.preventDefault();
  const f = new FormData(e.target);
  if (f.get("new") !== f.get("new_confirm")) {
    Object.assign(auth, { msg: "Die beiden Passwörter stimmen nicht überein.", ok: false });
    return renderAuth();
  }
  try {
    await api("POST", "auth/reset", { token: auth.token, new: f.get("new"), new_confirm: f.get("new_confirm") });
    Object.assign(auth, { mode: "login", msg: "Passwort geändert. Du kannst dich jetzt anmelden.", ok: true, token: null });
    location.hash = "#/";
  } catch (err) {
    Object.assign(auth, { msg: err.message, ok: false });
  }
  renderAuth();
}

async function onRegister(e) {
  e.preventDefault();
  const f = new FormData(e.target);
  if (f.get("password") !== f.get("password_confirm")) {
    Object.assign(auth, { msg: "Die beiden Passwörter stimmen nicht überein.", ok: false });
    return renderAuth();
  }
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
const myRank = () => (isAdmin() ? 3 : isStaff() ? 2 : 1);

window.SB = {
  h, api, field, msgBox, state, isStaff, isAdmin,
  register: (route) => { modRoutes.push(route); },
};

function routes() {
  const r = [{ path: "/", label: "Übersicht", view: viewHome }];
  for (const m of modRoutes) if ((RANK[m.role] || 1) <= myRank()) r.push(m);
  if (isStaff()) r.push({ path: "/users", label: "Mitglieder", view: viewUsers });
  if (isAdmin()) r.push({ path: "/club", label: "Verein", view: viewClub });
  if (isAdmin()) r.push({ path: "/system", label: "System", view: viewSystem });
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
  if (!modRoutes.length) c.append(h("div", { class: "grid" }, cards));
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
  const [s, mail] = await Promise.all([api("GET", "club/settings"), api("GET", "system/smtp")]);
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

  const mout = h("div", {});
  const secSel = h("select", { name: "security", id: "security" },
    ...[["starttls", "STARTTLS (meist Port 587)"], ["ssl", "SSL/TLS (meist Port 465)"], ["none", "Unverschlüsselt (nicht empfohlen)"]]
      .map(([v, t]) => h("option", Object.assign({ value: v }, v === mail.security ? { selected: true } : {}), t)));
  const mform = h("form", { onsubmit: async (e) => {
    e.preventDefault();
    const f = new FormData(e.target);
    const body = {
      host: f.get("host"), port: Number(f.get("port")), security: f.get("security"),
      username: f.get("username") || null, from_email: f.get("from_email"),
      from_name: f.get("from_name") || null, base_url: f.get("base_url"),
    };
    if (f.get("password")) body.password = f.get("password");
    try {
      await api("PUT", "system/smtp", body);
      mout.replaceChildren(msgBox("Gespeichert.", true));
      e.target.elements.password.value = "";
    } catch (err) { mout.replaceChildren(msgBox(err.message, false)); }
  } },
    ...field("SMTP-Server", "host", "text", { required: true, maxlength: 253, value: mail.host, placeholder: "smtp.example.org" }),
    ...field("Port", "port", "number", { required: true, min: 1, max: 65535, value: mail.port }),
    h("label", { for: "security" }, "Verschlüsselung"), secSel,
    ...field("Benutzername (leer, wenn keine Anmeldung nötig)", "username", "text", { maxlength: 254, value: mail.username || "", autocomplete: "off" }),
    ...field(mail.has_password ? "Passwort (leer lassen = unverändert)" : "Passwort", "password", "password", { autocomplete: "new-password" }),
    ...field("Absender-Adresse", "from_email", "email", { required: true, maxlength: 254, value: mail.from_email }),
    ...field("Absender-Name (optional)", "from_name", "text", { maxlength: 80, value: mail.from_name || "" }),
    ...field("Adresse dieser Seite (für Links in Mails)", "base_url", "url", { required: true, maxlength: 200, value: mail.base_url, placeholder: "https://schiessbuch.example.org" }),
    mout, h("button", { type: "submit" }, "Speichern"));

  const tout = h("div", {});
  const tform = h("form", { onsubmit: async (e) => {
    e.preventDefault();
    const f = new FormData(e.target);
    tout.replaceChildren(msgBox("Sende ...", true));
    try {
      await api("POST", "system/smtp/test", { to: f.get("to") });
      tout.replaceChildren(msgBox("Testmail wurde angenommen. Bitte Postfach prüfen.", true));
    } catch (err) { tout.replaceChildren(msgBox(err.message, false)); }
  } },
    ...field("Testmail senden an", "to", "email", { required: true, maxlength: 254 }),
    tout, h("button", { type: "submit", class: "secondary" }, "Testmail senden"));

  c.replaceChildren(
    h("div", { class: "card" }, h("h2", {}, "Vereinsdaten"), form),
    h("div", { class: "card" }, h("h2", {}, "E-Mail-Versand (SMTP)"),
      h("p", { class: "muted" }, "Wird für „Passwort vergessen“ gebraucht. Speichere zuerst, dann sende eine Testmail."), mform, tform));
}

/* ---------- System: Updates und Module aus dem Repository ---------- */
async function watchJob(id, out) {
  for (let i = 0; i < 180; i++) {
    let j = null;
    try { j = await api("GET", "system/updates/" + id); } catch (e) { j = null; }
    if (j) {
      const end = JOB_END.includes(j.state);
      out.replaceChildren(msgBox((JOB_STATE[j.state] || j.state) + ": " + j.message, !end || j.state === "done"));
      if (end) return j;
    } else {
      out.replaceChildren(msgBox("Server wird umgestellt, bitte warten ...", true));
    }
    await sleep(2000);
  }
  throw new Error("Zeitüberschreitung beim Warten auf das Update");
}

async function viewSystem(c) {
  const info = await api("GET", "system/info");
  const rows = [
    ["Kern-Version", info.version], ["PHP", info.php_version], ["PostgreSQL", info.db_version],
    ["Letztes Update", info.last_update_at ? new Date(info.last_update_at).toLocaleString("de-DE") : "–"],
  ];
  const versionCard = h("div", { class: "card" }, h("h2", {}, "Version"),
    h("table", {}, h("tbody", {}, rows.map(([k, v]) => h("tr", {}, h("th", {}, k), h("td", {}, String(v)))))));

  const out = h("div", {});
  const body = h("div", {});
  const reloadBtn = () => h("button", { type: "button", onclick: () => location.reload() }, "Seite neu laden");
  const start = async (path, question, after) => {
    if (!confirm(question)) return;
    out.replaceChildren(msgBox("Update wird vorbereitet ...", true));
    try {
      const job = await api("POST", path);
      const j = await watchJob(job.id, out);
      if (after) await after(j);
    } catch (err) {
      out.replaceChildren(msgBox(err.message, false));
    }
  };
  const modAct = async (fn) => {
    try { await fn(); await viewSystem(c); }
    catch (err) { out.replaceChildren(msgBox(err.message, false)); }
  };

  async function load() {
    body.replaceChildren(h("p", { class: "muted" }, "Prüfe GitHub ..."));
    let p;
    try { p = await api("GET", "system/repo"); }
    catch (err) { body.replaceChildren(msgBox(err.message, false)); return; }
    const core = p.core;
    const coreBtn = core.target ? h("button", { type: "button", onclick: () => start("system/repo/core",
      "Kern jetzt auf " + core.target + " aktualisieren? Währenddessen ist die Seite kurz im Wartungsmodus.",
      async (j) => {
        if (j.state !== "done") return;
        out.append(reloadBtn(), " ",
          h("button", { type: "button", class: "secondary", onclick: async () => {
            if (!confirm("Auf die vorherige Version zurücksetzen? Datenbank-Änderungen bleiben bestehen.")) return;
            try {
              await api("POST", "system/updates/" + j.id + "/rollback");
              out.replaceChildren(msgBox("Zurückgesetzt. Seite wird neu geladen.", true));
              setTimeout(() => location.reload(), 1500);
            } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
          } }, "Zurücksetzen"));
      }) }, "Kern aktualisieren") : null;
    const coreLine = h("p", {}, "Kern: installiert ", h("strong", {}, core.installed), ", im Repository ", h("strong", {}, core.available), ". ",
      core.target ? "Update auf " + core.target + " verfügbar. " : "Der Kern ist aktuell. ", coreBtn);

    const repoMods = new Map(p.modules.map((m) => [m.key, m]));
    const instMap = new Map(info.modules.map((m) => [m.key, m]));
    const keys = [...new Set([...repoMods.keys(), ...instMap.keys()])].sort();
    const STAT = { new: "Nicht installiert", update: "Update verfügbar", current: "Aktuell" };
    const modRow = (key) => {
      const r = repoMods.get(key);
      const i = instMap.get(key);
      const btns = [];
      if (r && r.status !== "current") {
        btns.push(h("button", { class: "small", onclick: () => start("system/repo/modules/" + key,
          (i ? "Modul " + key + " aktualisieren?" : "Modul " + key + " installieren?"),
          async (j) => { if (j.state === "done") out.append(reloadBtn()); }) }, i ? "Aktualisieren" : "Installieren"));
      }
      if (i) {
        btns.push(h("button", { class: "small secondary", onclick: () => modAct(() => api("PUT", "system/modules/" + key, { enabled: !i.enabled })) }, i.enabled ? "Ausschalten" : "Einschalten"));
        btns.push(h("button", { class: "small danger", onclick: () => confirm("Modul " + key + " entfernen? Die Daten des Moduls bleiben in der Datenbank erhalten.") && modAct(() => api("DELETE", "system/modules/" + key)) }, "Entfernen"));
      }
      return h("tr", {}, h("td", {}, key), h("td", {}, i ? i.version : "–"),
        h("td", {}, r ? STAT[r.status] : "Nur lokal"),
        h("td", {}, i ? h("span", { class: "badge " + (i.enabled ? "active" : "disabled") }, i.enabled ? "Aktiv" : "Aus") : "–"),
        h("td", { class: "actions" }, btns));
    };
    const modTable = keys.length
      ? h("div", { class: "scroll" }, h("table", {},
        h("thead", {}, h("tr", {}, ["Modul", "Installiert", "Repository", "Status", ""].map((x) => h("th", {}, x)))),
        h("tbody", {}, keys.map(modRow))))
      : h("p", { class: "muted" }, "Keine Module im Repository gefunden.");
    body.replaceChildren(
      h("p", { class: "muted" }, "Quelle: " + p.repo + " (" + p.branch + "), ohne Signaturprüfung."),
      coreLine, h("h3", {}, "Module"), modTable,
      h("button", { type: "button", class: "secondary", onclick: () => load() }, "Erneut prüfen"));
  }

  c.replaceChildren(versionCard, h("div", { class: "card" }, h("h2", {}, "Updates und Module aus dem Repository"), body, out));
  load();
}

async function viewProfile(c) {
  const u = state.user;
  const out = h("div", {});
  const form = h("form", { onsubmit: async (e) => {
    e.preventDefault();
    const f = new FormData(e.target);
    if (f.get("new") !== f.get("new_confirm")) {
      out.replaceChildren(msgBox("Die beiden neuen Passwörter stimmen nicht überein.", false));
      return;
    }
    try {
      await api("POST", "auth/me/password", { current: f.get("current"), new: f.get("new"), new_confirm: f.get("new_confirm") });
      e.target.reset();
      out.replaceChildren(msgBox("Passwort geändert.", true));
    } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
  } },
    ...field("Aktuelles Passwort", "current", "password", { required: true, autocomplete: "current-password" }),
    ...field("Neues Passwort (mindestens 12 Zeichen)", "new", "password", { required: true, minlength: 12, autocomplete: "new-password" }),
    ...field("Neues Passwort wiederholen", "new_confirm", "password", { required: true, minlength: 12, autocomplete: "new-password" }),
    out, h("button", { type: "submit" }, "Passwort ändern"));

  const tfBox = h("div", {});
  const tfOut = h("div", {});
  const showTf = (enabled) => {
    if (enabled) {
      tfBox.replaceChildren(
        h("p", {}, "Die Zwei-Faktor-Anmeldung ist ", h("strong", {}, "eingeschaltet"), "."),
        h("form", { onsubmit: async (e) => {
          e.preventDefault();
          const f = new FormData(e.target);
          try {
            await api("POST", "auth/2fa/disable", { password: f.get("password"), code: f.get("code").replace(/\s/g, "") });
            showTf(false);
            tfOut.replaceChildren(msgBox("2FA ausgeschaltet.", true));
          } catch (err) { tfOut.replaceChildren(msgBox(err.message, false)); }
        } },
          ...field("Passwort", "tf_password", "password", { required: true, name: "password", autocomplete: "current-password" }),
          ...field("Aktueller Code", "tf_code", "text", { required: true, name: "code", inputmode: "numeric", maxlength: 10, autocomplete: "one-time-code" }),
          h("button", { type: "submit", class: "danger" }, "2FA ausschalten")));
    } else {
      tfBox.replaceChildren(
        h("p", { class: "muted" }, "Schützt dein Konto zusätzlich mit einem Code aus einer Authenticator-App (z. B. Aegis, FreeOTP oder Google Authenticator)."),
        h("form", { onsubmit: async (e) => {
          e.preventDefault();
          const f = new FormData(e.target);
          try {
            const r = await api("POST", "auth/2fa/setup", { password: f.get("password") });
            tfOut.replaceChildren();
            tfBox.replaceChildren(
              h("p", {}, "1. Lege in der Authenticator-App einen neuen Eintrag an (zeitbasiert, 6 Stellen) und gib diesen Schlüssel ein:"),
              h("p", {}, h("code", {}, r.secret)),
              h("p", { class: "muted" }, "Oder öffne diesen Link auf dem Handy: ", h("a", { href: r.uri }, "In App öffnen")),
              h("p", {}, "2. Gib danach den angezeigten 6-stelligen Code ein, um die Einrichtung abzuschließen:"),
              h("form", { onsubmit: async (ev) => {
                ev.preventDefault();
                const g = new FormData(ev.target);
                try {
                  await api("POST", "auth/2fa/enable", { code: g.get("code").replace(/\s/g, "") });
                  showTf(true);
                  tfOut.replaceChildren(msgBox("2FA ist jetzt aktiv. Bei der nächsten Anmeldung wird der Code abgefragt.", true));
                } catch (err) { tfOut.replaceChildren(msgBox(err.message, false)); }
              } },
                ...field("Code", "tf_enable_code", "text", { required: true, name: "code", inputmode: "numeric", maxlength: 10, autocomplete: "one-time-code" }),
                h("button", { type: "submit" }, "Aktivieren"),
                h("button", { type: "button", class: "secondary", onclick: () => viewProfile(c) }, "Abbrechen")));
          } catch (err) { tfOut.replaceChildren(msgBox(err.message, false)); }
        } },
          ...field("Passwort zur Bestätigung", "tf_password", "password", { required: true, name: "password", autocomplete: "current-password" }),
          h("button", { type: "submit" }, "2FA einrichten")));
    }
  };
  showTf((await api("GET", "auth/2fa")).enabled);

  c.replaceChildren(
    h("div", { class: "card" }, h("h2", {}, "Mein Konto"),
      h("p", {}, u.first_name + " " + u.last_name), h("p", { class: "muted" }, u.email + (u.member_no ? " · Mitgl.-Nr. " + u.member_no : "") + " · " + ROLE[u.role])),
    h("div", { class: "card" }, h("h2", {}, "Passwort ändern"), form),
    h("div", { class: "card" }, h("h2", {}, "Zwei-Faktor-Anmeldung (2FA)"), tfBox, tfOut));
}

/* ---------- Start ---------- */
window.addEventListener("hashchange", () => { if (state.user) render(); });
(async function init() {
  try { state.club = await api("GET", "club/public"); } catch (e) { /* Standardname */ }
  try { state.user = await api("GET", "auth/me"); } catch (e) { state.user = null; }
  const m = /^#\/reset\/([0-9a-f]{64})$/.exec(location.hash);
  if (m && !state.user) Object.assign(auth, { mode: "reset", token: m[1] });
  if (state.user) await loadModules();
  render();
})();
