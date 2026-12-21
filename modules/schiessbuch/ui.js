(function () {
  "use strict";
  const SB = window.SB;
  const { h, api, field, msgBox } = SB;
  const BASE = "schiessbuch/";
  const ACT = { training: "Training", competition: "Wettkampf" };
  const ST = { pending: "Wartet auf Bestätigung", confirmed: "Bestätigt", rejected: "Abgelehnt" };
  const KIND = { kurz: "Kurzwaffe", lang: "Langwaffe" };
  let editing = null;
  let standSession = null;
  let showPast = false;
  let catalogAssoc = null;
  let prefill = null;

  const today = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  const fmtDate = (s) => s.split("-").reverse().join(".");
  const hhmm = (iso) => { const d = new Date(iso); return String(d.getHours()).padStart(2, "0") + ":" + String(d.getMinutes()).padStart(2, "0"); };
  const localDate = (iso) => { const d = new Date(iso); return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };
  const badge = (st) => h("span", { class: "badge " + (st === "confirmed" ? "active" : st === "rejected" ? "disabled" : "pending") }, ST[st]);
  const select = (name, id, options, value) => h("select", { name, id },
    options.map(([v, t]) => h("option", Object.assign({ value: v }, v === value ? { selected: true } : {}), t)));

  /* ---------- Verband und Disziplin ---------- */
  const cache = { assocs: null, disc: new Map() };
  const loadAssocs = async () => {
    if (!cache.assocs) cache.assocs = await api("GET", BASE + "associations");
    return cache.assocs;
  };
  const loadDisc = async (assoc, kind) => {
    const k = assoc + "|" + kind;
    if (!cache.disc.has(k)) cache.disc.set(k, await api("GET", BASE + "disciplines?association=" + encodeURIComponent(assoc) + "&kind=" + kind));
    return cache.disc.get(k);
  };
  const shorten = (s) => (s.length > 70 ? s.slice(0, 67) + "…" : s);

  /* ctx: weapon() liefert {id, kind, label, caliber}, range() den Schießstand, initial den gespeicherten Disziplin-Text. */
  function disciplinePicker(ctx) {
    const uid = Math.random().toString(36).slice(2, 7);
    const hidden = h("input", { type: "hidden", name: "discipline" });
    const assocSel = h("select", { id: "d_assoc_" + uid });
    const discSel = h("select", { id: "d_disc_" + uid });
    const free = h("input", { type: "text", id: "d_free_" + uid, maxlength: 120, placeholder: "Disziplin eintragen" });
    const chips = h("div", {});
    let assocs = [];
    let touched = false;
    let seq = 0;

    const sync = () => {
      const noAssoc = assocSel.value === "";
      const isFree = noAssoc || discSel.value === "__free";
      discSel.hidden = noAssoc;
      discSel.required = !noAssoc;
      free.hidden = !isFree;
      free.required = isFree;
      if (isFree) hidden.value = free.value.trim();
      else {
        const o = discSel.selectedOptions[0];
        hidden.value = o && o.dataset.text ? o.dataset.text : "";
      }
    };

    const fillDisc = async (wanted) => {
      if (assocSel.value === "") { sync(); return; }
      const mySeq = ++seq;
      const list = await loadDisc(assocSel.value, ctx.weapon().kind || "kurz");
      if (mySeq !== seq) return;
      const prev = wanted || discSel.value;
      const groups = new Map();
      for (const d of list) {
        if (!groups.has(d.grp)) groups.set(d.grp, []);
        groups.get(d.grp).push(d);
      }
      const key = assocSel.value.toUpperCase();
      const opts = [h("option", { value: "" }, "Bitte wählen …")];
      for (const [g, items] of groups) {
        opts.push(h("optgroup", { label: g }, items.map((d) => h("option",
          { value: d.code, "data-text": (key + " " + d.code + " · " + g + " · " + d.name).slice(0, 120) }, d.code + " " + d.name))));
      }
      opts.push(h("option", { value: "__free" }, "Eigene Eingabe …"));
      discSel.replaceChildren(...opts);
      discSel.value = prev;
      if (discSel.selectedIndex < 0) discSel.value = "";
      sync();
    };

    const apply = async (text) => {
      const m = /^([A-Z][A-Z0-9_]*) (\S+) · /.exec(text);
      if (m && assocs.some((a) => a.key === m[1].toLowerCase())) {
        assocSel.value = m[1].toLowerCase();
        await fillDisc(m[2]);
        if (discSel.value === m[2]) return;
      }
      assocSel.value = "";
      free.value = text;
      sync();
    };

    const refreshSuggest = async () => {
      const w = ctx.weapon();
      if (!w.kind) return;
      const p = new URLSearchParams({ weapon_kind: w.kind, range: ctx.range() || "" });
      if (w.id) p.set("weapon_id", w.id);
      else { p.set("weapon_label", w.label || ""); p.set("caliber", w.caliber || ""); }
      let list = [];
      try { list = await api("GET", BASE + "disciplines/suggest?" + p); } catch (e) { list = []; }
      chips.replaceChildren(
        list.length ? h("span", { class: "muted" }, "Vorschläge: ") : null,
        ...list.map((s) => h("button", { type: "button", class: "small secondary",
          title: s.reason + ", " + s.n + "×, zuletzt " + fmtDate(s.last_used),
          onclick: () => { touched = true; apply(s.discipline); } }, shorten(s.discipline))));
      if (!touched && list.length && !hidden.value) await apply(list[0].discipline);
    };

    const refresh = async () => { await fillDisc(); await refreshSuggest(); };

    assocSel.addEventListener("change", () => { touched = true; fillDisc(); });
    discSel.addEventListener("change", () => { touched = true; sync(); });
    free.addEventListener("input", () => { touched = true; sync(); });

    (async () => {
      try { assocs = await loadAssocs(); } catch (e) { assocs = []; }
      assocSel.replaceChildren(...assocs.map((a) => h("option", { value: a.key }, a.name)), h("option", { value: "" }, "Anderer Verband / frei"));
      if (ctx.initial) { touched = true; await apply(ctx.initial); }
      else assocSel.value = assocs.length ? assocs[0].key : "";
      await refresh();
    })();

    const el = h("div", {},
      h("label", { for: assocSel.id }, "Verband"), assocSel,
      h("label", { for: discSel.id }, "Disziplin"), discSel, free, chips, hidden);
    sync();
    return { el, refresh };
  }

  const weaponOf = (weapons, wSel, other) => () => {
    const w = weapons.find((x) => x.id === wSel.value);
    if (w) return { id: w.id, kind: w.kind, label: w.label, caliber: w.caliber };
    const q = (id) => other.querySelector("#" + id);
    return { id: null, kind: q("w_kind").value, label: q("w_label").value.trim(), caliber: q("w_cal").value.trim() };
  };
  const watchWeapon = (wSel, other, picker) => {
    wSel.addEventListener("change", () => picker.refresh());
    for (const id of ["w_kind", "w_label", "w_cal"]) other.querySelector("#" + id).addEventListener("change", () => picker.refresh());
  };

  async function viewBook(c) {
    const [weapons, sum, entries] = await Promise.all([
      api("GET", BASE + "weapons"), api("GET", BASE + "summary"), api("GET", BASE + "entries")]);
    const e = editing;
    const pf = e ? null : prefill;
    prefill = null;
    const out = h("div", {});

    const wOpts = weapons.map((w) => [w.id, w.label + " (" + w.caliber + ")"]).concat([["", "Andere Waffe …"]]);
    const wSel = select("weapon_id", "weapon_id", wOpts, e ? (e.weapon_id || "") : wOpts[0][0]);
    const other = h("div", {},
      ...field("Waffe (Bezeichnung)", "w_label", "text", { maxlength: 80, value: e && !e.weapon_id ? e.weapon_label : "" }),
      ...field("Kaliber", "w_cal", "text", { maxlength: 30, value: e && !e.weapon_id ? e.caliber : "" }),
      h("label", { for: "w_kind" }, "Art"),
      select("weapon_kind", "w_kind", [["kurz", "Kurzwaffe"], ["lang", "Langwaffe"]], e ? e.weapon_kind : "kurz"));
    const sync = () => { other.hidden = wSel.value !== ""; };
    wSel.addEventListener("change", sync);
    sync();

    const picker = disciplinePicker({
      weapon: weaponOf(weapons, wSel, other),
      range: () => (form.elements.range_name ? form.elements.range_name.value : ""),
      initial: e ? e.discipline : "",
    });
    watchWeapon(wSel, other, picker);

    const form = h("form", { onsubmit: async (ev) => {
      ev.preventDefault();
      const f = new FormData(form);
      const body = {
        shot_date: f.get("shot_date"), time_from: f.get("time_from") || null, time_to: f.get("time_to") || null,
        activity: f.get("activity"), discipline: f.get("discipline"), shots: Number(f.get("shots")),
        score: f.get("score") === "" ? null : Number(f.get("score")), range_name: f.get("range_name"), note: f.get("note") || null,
      };
      if (f.get("weapon_id")) body.weapon_id = f.get("weapon_id");
      else { body.weapon_label = f.get("w_label"); body.caliber = f.get("w_cal"); body.weapon_kind = f.get("weapon_kind"); }
      try {
        if (editing) await api("PUT", BASE + "entries/" + editing.id, body);
        else await api("POST", BASE + "entries", body);
        editing = null;
        await viewBook(c);
      } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
    } },
      ...field("Datum", "shot_date", "date", { required: true, max: today(), value: e ? e.shot_date : (pf ? pf.date : today()) }),
      ...field("Von (optional)", "time_from", "time", { value: (e && e.time_from) || (pf ? pf.from : "") }),
      ...field("Bis (optional)", "time_to", "time", { value: (e && e.time_to) || (pf ? pf.to : "") }),
      h("label", { for: "activity" }, "Art"),
      select("activity", "activity", Object.entries(ACT), e ? e.activity : "training"),
      ...field("Schießstand", "range_name", "text", { required: true, maxlength: 120, value: e ? e.range_name : (pf ? pf.range : SB.state.club.club_name) }),
      h("label", { for: "weapon_id" }, "Waffe"), wSel, other,
      picker.el,
      ...field("Schusszahl", "shots", "number", { required: true, min: 0, max: 10000, value: e ? e.shots : "" }),
      ...field("Ergebnis (optional)", "score", "number", { min: 0, value: e && e.score != null ? e.score : "" }),
      ...field("Notiz (optional)", "note", "text", { maxlength: 500, value: (e && e.note) || "" }),
      out,
      h("button", { type: "submit" }, e ? "Änderung speichern" : "Eintrag speichern"),
      e ? h("button", { type: "button", class: "secondary", onclick: async () => { editing = null; await viewBook(c); } }, "Abbrechen") : null);
    form.elements.range_name.addEventListener("change", () => picker.refresh());

    const sumCard = h("div", { class: "card" }, h("h2", {}, "Übersicht der letzten 12 Monate"),
      h("p", {}, h("strong", {}, String(sum.total_12m)), " bestätigte Einträge. ",
        sum.meets_18 ? "Die Zahl 18 ist erreicht." : "Bis 18 fehlen " + (18 - sum.total_12m) + "."),
      h("p", {}, sum.all_months_covered ? "In jedem der letzten 12 Monate gibt es einen bestätigten Eintrag."
        : "Nicht in jedem der letzten 12 Monate gibt es einen bestätigten Eintrag."),
      h("p", {}, sum.months.flatMap((m) => [h("span", { class: "badge " + (m.count > 0 ? "active" : "disabled"), title: m.month },
        m.month.slice(5) + "/" + m.month.slice(2, 4) + ": " + m.count), " "])),
      h("p", { class: "muted" }, sum.note),
      h("a", { href: "/api/v1/" + BASE + "export", download: "" }, "Bestätigte Einträge als CSV exportieren"),
      " · ",
      h("a", { href: "/api/v1/" + BASE + "export.pdf", target: "_blank", rel: "noopener" }, "Auszug als PDF"),
      " · ",
      h("a", { href: "/api/v1/" + BASE + "export.pdf?type=besitz", target: "_blank", rel: "noopener" }, "Besitznachweis (24 Monate) als PDF"));

    const rows = entries.map((en) => h("tr", {},
      h("td", {}, fmtDate(en.shot_date)), h("td", {}, en.discipline),
      h("td", {}, en.weapon_label + " (" + en.caliber + ")"), h("td", {}, String(en.shots)),
      h("td", {}, en.range_name),
      h("td", {}, badge(en.status), en.reject_reason ? h("div", { class: "muted" }, en.reject_reason) : null),
      h("td", { class: "actions" }, en.status === "confirmed" ? null : [
        h("button", { class: "small secondary", onclick: async () => { editing = en; await viewBook(c); window.scrollTo(0, 0); } }, "Bearbeiten"),
        h("button", { class: "small danger", onclick: async () => {
          if (!confirm("Eintrag vom " + fmtDate(en.shot_date) + " löschen?")) return;
          try { await api("DELETE", BASE + "entries/" + en.id); await viewBook(c); }
          catch (err) { out.replaceChildren(msgBox(err.message, false)); }
        } }, "Löschen")])));
    const list = h("div", { class: "card" }, h("h2", {}, "Meine Einträge"),
      entries.length ? h("div", { class: "scroll" }, h("table", {},
        h("thead", {}, h("tr", {}, ["Datum", "Disziplin", "Waffe", "Schüsse", "Stand", "Status", ""].map((x) => h("th", {}, x)))),
        h("tbody", {}, rows)))
        : h("p", { class: "muted" }, "Noch keine Einträge."));

    c.replaceChildren(sumCard, h("div", { class: "card" }, h("h2", {}, e ? "Eintrag bearbeiten" : "Neuer Eintrag"), form), list);
  }

  async function viewWeapons(c) {
    const weapons = await api("GET", BASE + "weapons");
    const out = h("div", {});
    const form = h("form", { onsubmit: async (ev) => {
      ev.preventDefault();
      const f = new FormData(form);
      try {
        await api("POST", BASE + "weapons", {
          label: f.get("label"), manufacturer: f.get("manufacturer") || null, model: f.get("model") || null,
          caliber: f.get("caliber"), kind: f.get("kind"), wbk_no: f.get("wbk_no") || null });
        await viewWeapons(c);
      } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
    } },
      ...field("Bezeichnung (z. B. Sportpistole)", "label", "text", { required: true, maxlength: 80 }),
      ...field("Hersteller (optional)", "manufacturer", "text", { maxlength: 80 }),
      ...field("Modell (optional)", "model", "text", { maxlength: 80 }),
      ...field("Kaliber", "caliber", "text", { required: true, maxlength: 30 }),
      h("label", { for: "kind" }, "Art"), select("kind", "kind", [["kurz", "Kurzwaffe"], ["lang", "Langwaffe"]], "kurz"),
      ...field("WBK-Nummer (optional)", "wbk_no", "text", { maxlength: 40 }),
      out, h("button", { type: "submit" }, "Waffe anlegen"));
    const rows = weapons.map((w) => h("tr", {},
      h("td", {}, w.label), h("td", {}, [w.manufacturer, w.model].filter(Boolean).join(" ") || "–"),
      h("td", {}, w.caliber), h("td", {}, KIND[w.kind]), h("td", {}, w.wbk_no || "–"),
      h("td", { class: "actions" }, h("button", { class: "small danger", onclick: async () => {
        if (!confirm(w.label + " löschen? Bestehende Einträge behalten ihre Waffenangabe.")) return;
        try { await api("DELETE", BASE + "weapons/" + w.id); await viewWeapons(c); }
        catch (err) { out.replaceChildren(msgBox(err.message, false)); }
      } }, "Löschen"))));
    c.replaceChildren(
      h("div", { class: "card" }, h("h2", {}, "Meine Waffen"),
        weapons.length ? h("div", { class: "scroll" }, h("table", {},
          h("thead", {}, h("tr", {}, ["Bezeichnung", "Hersteller / Modell", "Kaliber", "Art", "WBK", ""].map((x) => h("th", {}, x)))),
          h("tbody", {}, rows))) : h("p", { class: "muted" }, "Noch keine Waffen angelegt.")),
      h("div", { class: "card" }, h("h2", {}, "Neue Waffe"), form));
  }

  async function viewConfirm(c) {
    const list = await api("GET", BASE + "entries/pending");
    const out = h("div", {});
    const act = async (fn) => {
      try { await fn(); await viewConfirm(c); }
      catch (err) { out.replaceChildren(msgBox(err.message, false)); }
    };
    const rows = list.map((en) => h("tr", {},
      h("td", {}, fmtDate(en.shot_date)), h("td", {}, en.member + (en.member_no ? " (" + en.member_no + ")" : "")),
      h("td", {}, en.discipline), h("td", {}, en.weapon_label + " (" + en.caliber + ")"),
      h("td", {}, String(en.shots)), h("td", {}, en.range_name),
      h("td", { class: "actions" },
        h("button", { class: "small", onclick: () => act(() => api("POST", BASE + "entries/" + en.id + "/confirm")) }, "Bestätigen"),
        h("button", { class: "small danger", onclick: () => {
          const reason = prompt("Grund der Ablehnung:");
          if (reason && reason.trim()) act(() => api("POST", BASE + "entries/" + en.id + "/reject", { reason: reason.trim() }));
        } }, "Ablehnen"))));
    c.replaceChildren(h("div", { class: "card" }, h("h2", {}, "Einträge zur Bestätigung"), out,
      list.length ? h("div", { class: "scroll" }, h("table", {},
        h("thead", {}, h("tr", {}, ["Datum", "Mitglied", "Disziplin", "Waffe", "Schüsse", "Stand", ""].map((x) => h("th", {}, x)))),
        h("tbody", {}, rows))) : h("p", { class: "muted" }, "Keine offenen Einträge.")));
  }

  /* ---------- Termine und Check-in ---------- */
  function weaponInputs(weapons) {
    const wOpts = weapons.map((w) => [w.id, w.label + " (" + w.caliber + ")"]).concat([["", "Andere Waffe …"]]);
    const wSel = select("weapon_id", "weapon_id", wOpts, wOpts[0][0]);
    const other = h("div", {},
      ...field("Waffe (Bezeichnung)", "w_label", "text", { maxlength: 80 }),
      ...field("Kaliber", "w_cal", "text", { maxlength: 30 }),
      h("label", { for: "w_kind" }, "Art"),
      select("weapon_kind", "w_kind", [["kurz", "Kurzwaffe"], ["lang", "Langwaffe"]], "kurz"));
    const sync = () => { other.hidden = wSel.value !== ""; };
    wSel.addEventListener("change", sync);
    sync();
    const nodes = [h("label", { for: "weapon_id" }, "Waffe"), wSel, other];
    nodes.wSel = wSel;
    nodes.other = other;
    return nodes;
  }

  function checkinForm(s, weapons, done, fail) {
    const wi = weaponInputs(weapons);
    const picker = disciplinePicker({ weapon: weaponOf(weapons, wi.wSel, wi.other), range: () => s.range_name, initial: "" });
    watchWeapon(wi.wSel, wi.other, picker);
    const form = h("form", { onsubmit: async (ev) => {
      ev.preventDefault();
      const f = new FormData(form);
      const body = {
        activity: f.get("activity"), discipline: f.get("discipline"), shots: Number(f.get("shots")),
        score: f.get("score") === "" ? null : Number(f.get("score")), note: f.get("note") || null,
      };
      if (f.get("weapon_id")) body.weapon_id = f.get("weapon_id");
      else { body.weapon_label = f.get("w_label"); body.caliber = f.get("w_cal"); body.weapon_kind = f.get("weapon_kind"); }
      try { await api("POST", BASE + "sessions/" + s.id + "/checkin", body); await done(); }
      catch (err) { fail(err); }
    } },
      h("label", { for: "activity" }, "Art"),
      select("activity", "activity", Object.entries(ACT), "training"),
      ...wi,
      picker.el,
      ...field("Schusszahl", "shots", "number", { required: true, min: 0, max: 10000 }),
      ...field("Ergebnis (optional)", "score", "number", { min: 0 }),
      ...field("Notiz (optional)", "note", "text", { maxlength: 500 }),
      h("button", { type: "submit" }, "Einchecken"));
    return form;
  }

  async function viewSessions(c) {
    if (standSession) return viewStand(c);
    const staff = SB.isStaff();
    const [list, weapons] = await Promise.all([
      api("GET", BASE + "sessions" + (showPast ? "?scope=past" : "")), api("GET", BASE + "weapons")]);
    const out = h("div", {});
    const fail = (err) => out.replaceChildren(msgBox(err.message, false));
    const reload = () => viewSessions(c);
    const cards = [];

    if (staff) {
      const form = h("form", { onsubmit: async (ev) => {
        ev.preventDefault();
        const f = new FormData(form);
        try {
          await api("POST", BASE + "sessions", {
            title: f.get("title"), session_date: f.get("session_date"), time_from: f.get("time_from") || null,
            time_to: f.get("time_to") || null, range_name: f.get("range_name"), note: f.get("note") || null });
          await reload();
        } catch (err) { fail(err); }
      } },
        ...field("Titel (z. B. Freitagstraining)", "title", "text", { required: true, maxlength: 120 }),
        ...field("Datum", "session_date", "date", { required: true, value: today() }),
        ...field("Von (optional)", "time_from", "time"),
        ...field("Bis (optional)", "time_to", "time"),
        ...field("Schießstand", "range_name", "text", { required: true, maxlength: 120, value: SB.state.club.club_name }),
        ...field("Notiz (optional)", "note", "text", { maxlength: 500 }),
        h("button", { type: "submit" }, "Termin anlegen"));
      cards.push(h("div", { class: "card" }, h("h2", {}, "Neuer Termin"), form));
    }

    const rows = list.map((s) => {
      const when = fmtDate(s.session_date) + (s.time_from ? ", " + s.time_from + (s.time_to ? "–" + s.time_to : "") : "");
      let action;
      if (s.my_entry) action = badge(s.my_status);
      else if (s.is_today) action = h("details", {}, h("summary", {}, "Einchecken"), checkinForm(s, weapons, reload, fail));
      else action = h("span", { class: "muted" }, s.session_date > today() ? "Noch nicht möglich" : "Vorbei");
      const adminBtns = staff ? [
        h("button", { class: "small", onclick: () => { standSession = s; viewSessions(c); } }, "Am Stand"),
        h("button", { class: "small danger", onclick: async () => {
          if (!confirm("Termin " + s.title + " löschen?")) return;
          try { await api("DELETE", BASE + "sessions/" + s.id); await reload(); } catch (err) { fail(err); }
        } }, "Löschen")] : null;
      return h("tr", {},
        h("td", {}, when), h("td", {}, s.title, s.note ? h("div", { class: "muted" }, s.note) : null),
        h("td", {}, s.range_name), h("td", {}, String(s.checkins)), h("td", {}, action),
        staff ? h("td", { class: "actions" }, adminBtns) : null);
    });
    const head = ["Wann", "Termin", "Stand", "Eingecheckt", ""].concat(staff ? [""] : []);
    cards.push(h("div", { class: "card" }, h("h2", {}, showPast ? "Vergangene Termine" : "Kommende Termine"), out,
      list.length ? h("div", { class: "scroll" }, h("table", {},
        h("thead", {}, h("tr", {}, head.map((x) => h("th", {}, x)))), h("tbody", {}, rows)))
        : h("p", { class: "muted" }, showPast ? "Keine vergangenen Termine." : "Keine Termine geplant."),
      staff ? h("button", { class: "secondary small", onclick: () => { showPast = !showPast; reload(); } },
        showPast ? "Kommende Termine" : "Vergangene Termine") : null));
    c.replaceChildren(...cards);
  }

  async function viewStand(c) {
    const s = standSession;
    const rows = await api("GET", BASE + "sessions/" + s.id + "/entries");
    const out = h("div", {});
    const act = async (fn) => {
      try { await fn(); } catch (err) { out.replaceChildren(msgBox(err.message, false)); return; }
      await viewStand(c);
    };
    const pending = rows.filter((x) => x.status === "pending").length;
    const trs = rows.map((en) => h("tr", {},
      h("td", {}, en.member + (en.member_no ? " (" + en.member_no + ")" : "")), h("td", {}, en.discipline),
      h("td", {}, en.weapon_label + " (" + en.caliber + ")"), h("td", {}, String(en.shots)),
      h("td", {}, badge(en.status), en.reject_reason ? h("div", { class: "muted" }, en.reject_reason) : null),
      h("td", { class: "actions" }, en.status === "pending" ? [
        h("button", { class: "small", onclick: () => act(() => api("POST", BASE + "entries/" + en.id + "/confirm")) }, "Bestätigen"),
        h("button", { class: "small danger", onclick: () => {
          const reason = prompt("Grund der Ablehnung:");
          if (reason && reason.trim()) act(() => api("POST", BASE + "entries/" + en.id + "/reject", { reason: reason.trim() }));
        } }, "Ablehnen")] : null)));
    c.replaceChildren(h("div", { class: "card" },
      h("h2", {}, s.title + " am " + fmtDate(s.session_date)),
      h("p", { class: "muted" }, rows.length + " eingecheckt, " + pending + " offen."),
      out,
      h("button", { class: "secondary", onclick: () => { standSession = null; viewSessions(c); } }, "Zurück zu den Terminen"),
      pending > 0 ? h("button", { onclick: () => {
        if (!confirm(pending + " offene Einträge bestätigen? Eigene Einträge werden übersprungen.")) return;
        act(() => api("POST", BASE + "sessions/" + s.id + "/confirm-all"));
      } }, "Alle offenen bestätigen") : null,
      rows.length ? h("div", { class: "scroll" }, h("table", {},
        h("thead", {}, h("tr", {}, ["Mitglied", "Disziplin", "Waffe", "Schüsse", "Status", ""].map((x) => h("th", {}, x)))),
        h("tbody", {}, trs))) : h("p", { class: "muted" }, "Noch niemand eingecheckt.")));
  }

  /* ---------- Stand, Bahnen und NFC ---------- */
  window.SBNfc = (token) => {
    sessionStorage.setItem("sb_lane", token);
    if (location.hash === "#/stand") {
      const m = document.querySelector("main");
      if (m) viewLanes(m).catch(() => {});
    } else {
      location.hash = "#/stand";
    }
  };
  setTimeout(() => { if (sessionStorage.getItem("sb_lane")) location.hash = "#/stand"; }, 0);

  async function viewLanes(c) {
    const staff = SB.isStaff();
    const admin = SB.isAdmin();
    const out = h("div", {});
    const tok = sessionStorage.getItem("sb_lane");
    sessionStorage.removeItem("sb_lane");
    const [ranges, mine, live, link] = await Promise.all([
      api("GET", BASE + "ranges" + (admin ? "?tags=1" : "")),
      api("GET", BASE + "occupancy/mine"),
      staff ? api("GET", BASE + "occupancy/live") : Promise.resolve([]),
      admin ? api("GET", BASE + "display-link") : Promise.resolve(null),
    ]);
    let scanned = null;
    if (tok) {
      try { scanned = await api("GET", BASE + "lanes/by-tag/" + tok); }
      catch (err) { out.replaceChildren(msgBox(err.message, false)); }
    }
    const reload = () => viewLanes(c);
    const act = async (fn) => {
      try { await fn(); await reload(); }
      catch (err) { out.replaceChildren(msgBox(err.message, false)); }
    };
    const checkin = (lane) => act(() => api("POST", BASE + "lanes/" + lane.id + "/checkin"));
    const checkout = async (open) => {
      try {
        const r = await api("POST", BASE + "occupancy/" + open.id + "/checkout");
        prefill = { date: localDate(r.started_at), from: hhmm(r.started_at), to: hhmm(r.ended_at), range: r.range_name };
        editing = null;
        location.hash = "#/book";
      } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
    };
    const forceOut = (o) => {
      if (!confirm(o.member + " von Bahn " + o.lane_label + " (" + o.range_name + ") ausbuchen?")) return;
      act(() => api("POST", BASE + "occupancy/" + o.id + "/checkout"));
    };
    const writeTag = (r, l) => {
      if (!window.SBApp || !window.SBApp.hasNfc()) {
        out.replaceChildren(msgBox("Tags lassen sich nur in der Android-App mit NFC beschreiben.", false));
        return;
      }
      window.SBNfcWritten = (ok, msg) => out.replaceChildren(msgBox(ok ? "Tag beschrieben: " + r.name + ", Bahn " + l.label + "." : msg, ok));
      out.replaceChildren(msgBox("Bitte jetzt das Tag an die Rückseite des Handys halten …", true));
      window.SBApp.writeTag("schiessbuch://lane/" + l.token);
    };

    const parts = [out];
    if (scanned) {
      const here = mine.open && mine.open.lane_id === scanned.lane.id;
      parts.push(h("div", { class: "card" }, h("h2", {}, "Bahn " + scanned.lane.label + " – " + scanned.lane.range_name),
        here ? h("button", { onclick: () => checkout(mine.open) }, "Abmelden und Eintrag anlegen")
          : scanned.blocked ? h("p", { class: "muted" }, "Diese Bahn ist gesperrt.")
            : scanned.occupied ? h("p", { class: "muted" }, "Diese Bahn ist gerade belegt.")
              : h("button", { onclick: () => checkin(scanned.lane) }, "Hier anmelden")));
    }
    if (mine.open) {
      parts.push(h("div", { class: "card" }, h("h2", {}, "Mein Platz"),
        h("p", {}, "Du bist an Bahn " + mine.open.lane_label + " (" + mine.open.range_name + ") seit " + hhmm(mine.open.started_at) + " Uhr angemeldet."),
        h("button", { onclick: () => checkout(mine.open) }, "Abmelden und Eintrag anlegen")));
    }
    if (staff) {
      const liveRows = live.map((o) => h("tr", {},
        h("td", {}, o.member + (o.member_no ? " (" + o.member_no + ")" : "")), h("td", {}, o.range_name),
        h("td", {}, o.lane_label), h("td", {}, hhmm(o.started_at)),
        h("td", { class: "actions" }, h("button", { class: "small danger", onclick: () => forceOut(o) }, "Ausbuchen"))));
      const liveTable = h("div", { class: "scroll" }, h("table", {},
        h("thead", {}, h("tr", {}, ["Mitglied", "Stand", "Bahn", "Seit", ""].map((x) => h("th", {}, x)))),
        h("tbody", {}, liveRows)));
      parts.push(h("div", { class: "card" }, h("h2", {}, "Aktuell am Stand"),
        live.length ? liveTable : h("p", { class: "muted" }, "Niemand angemeldet."),
        h("button", { class: "secondary small", onclick: reload }, "Aktualisieren")));
    }

    for (const [idx, r] of ranges.entries()) {
      const rows = r.lanes.map((l) => {
        const status = l.blocked ? h("span", { class: "badge disabled" }, "Gesperrt")
          : l.mine ? h("span", { class: "badge active" }, "Du")
            : l.occupied ? h("span", { class: "badge pending" }, staff && l.occupant ? l.occupant : "Belegt")
              : h("span", { class: "muted" }, l.active ? "Frei" : "Ausgeblendet");
        const btns = [];
        const occ = staff && l.occupied && !l.mine ? live.find((o) => o.range_name === r.name && o.lane_label === l.label) : null;
        if (l.active && l.mine) btns.push(h("button", { class: "small", onclick: () => checkout(mine.open) }, "Abmelden"));
        else if (l.active && !l.occupied && !l.blocked) btns.push(h("button", { class: "small", onclick: () => checkin(l) }, "Anmelden"));
        if (occ) btns.push(h("button", { class: "small danger", onclick: () => forceOut(occ) }, "Ausbuchen"));
        if (staff && l.active) {
          btns.push(h("button", { class: "small secondary",
            onclick: () => act(() => api("PUT", BASE + "lanes/" + l.id + "/block", { blocked: !l.blocked })) }, l.blocked ? "Freigeben" : "Sperren"));
        }
        if (admin) {
          btns.push(h("button", { class: "small secondary", onclick: () => writeTag(r, l) }, "Tag beschreiben"));
          btns.push(h("button", { class: "small secondary", onclick: () => {
            if (confirm("Neue Tag-Kennung für Bahn " + l.label + " erzeugen? Bereits beschriebene Tags werden ungültig.")) act(() => api("POST", BASE + "lanes/" + l.id + "/token"));
          } }, "Tag erneuern"));
          btns.push(h("button", { class: "small secondary", onclick: () => act(() => api("PUT", BASE + "lanes/" + l.id, { active: !l.active })) }, l.active ? "Ausblenden" : "Einblenden"));
        }
        return h("tr", {}, h("td", {}, "Bahn " + l.label), h("td", {}, status), h("td", { class: "actions" }, btns));
      });
      const laneForm = h("form", { onsubmit: (e) => {
        e.preventDefault();
        const f = new FormData(e.target);
        act(() => api("POST", BASE + "ranges/" + r.id + "/lanes", { label: f.get("label") }));
      } },
        ...field("Neue Bahn (z. B. 1 oder 25 m links)", "lane_" + r.id, "text", { name: "label", required: true, maxlength: 40 }),
        h("button", { type: "submit", class: "small" }, "Bahn anlegen"),
        h("button", { type: "button", class: "small secondary", onclick: () => act(() => api("PUT", BASE + "ranges/" + r.id, { active: !r.active })) },
          r.active ? "Stand ausblenden" : "Stand einblenden"),
        h("button", { type: "button", class: "small secondary", disabled: idx === 0,
          onclick: () => act(() => api("PUT", BASE + "ranges/" + r.id + "/move", { direction: "up" })) }, "↑ Stand nach oben"),
        h("button", { type: "button", class: "small secondary", disabled: idx === ranges.length - 1,
          onclick: () => act(() => api("PUT", BASE + "ranges/" + r.id + "/move", { direction: "down" })) }, "↓ Stand nach unten"));
      parts.push(h("div", { class: "card" }, h("h2", {}, r.name + (r.active ? "" : " (ausgeblendet)")),
        r.note ? h("p", { class: "muted" }, r.note) : null,
        r.lanes.length ? h("div", { class: "scroll" }, h("table", {}, h("tbody", {}, rows))) : h("p", { class: "muted" }, "Keine Bahnen angelegt."),
        admin ? laneForm : null));
    }
    if (!ranges.length) parts.push(h("div", { class: "card" }, h("p", { class: "muted" }, "Es sind noch keine Stände angelegt.")));
    if (admin) {
      const base = location.origin + "/api/v1/" + BASE + "display/";
      const on = !!(link && link.token);
      const isPublic = on && link.public;
      const secretUrl = on ? base + link.token + "/page" : null;
      const openUrl = base + "public/page";
      const togglePublic = () => {
        if (!isPublic && !confirm("Die Anzeige ist dann für jeden mit der Adresse ohne Anmeldung sichtbar. Namen werden nicht angezeigt. Fortfahren?")) return;
        act(() => api("PUT", BASE + "display-link", { public: !isPublic }));
      };
      parts.push(h("div", { class: "card" }, h("h2", {}, "Anzeige im Gastraum"),
        h("p", { class: "muted" }, "Zeigt je Bahn nur Frei, In Benutzung oder Gesperrt, keine Namen."),
        on ? null : h("p", { class: "muted" }, "Die Anzeige ist ausgeschaltet."),
        on ? h("p", {}, "Geheimer Link: ", h("a", { href: secretUrl, target: "_blank", rel: "noopener" }, secretUrl)) : null,
        isPublic ? h("p", {}, "Offene Adresse, ohne Anmeldung für alle erreichbar: ", h("a", { href: openUrl, target: "_blank", rel: "noopener" }, openUrl)) : null,
        h("button", { class: "small", onclick: () => act(() => api("POST", BASE + "display-link")) }, on ? "Neuen geheimen Link erzeugen" : "Anzeige einschalten"),
        on ? h("button", { class: "small secondary", onclick: togglePublic }, isPublic ? "Offene Adresse abschalten" : "Offen für alle schalten") : null,
        on ? h("button", { class: "small secondary", onclick: () => act(() => api("DELETE", BASE + "display-link")) }, "Ausschalten") : null));
      parts.push(h("div", { class: "card" }, h("h2", {}, "Neuer Stand"), h("form", { onsubmit: (e) => {
        e.preventDefault();
        const f = new FormData(e.target);
        act(() => api("POST", BASE + "ranges", { name: f.get("name"), note: f.get("note") || null }));
      } },
        ...field("Name (z. B. 25-m-Stand)", "range_new_name", "text", { name: "name", required: true, maxlength: 80 }),
        ...field("Notiz (optional)", "range_new_note", "text", { name: "note", maxlength: 200 }),
        h("button", { type: "submit" }, "Stand anlegen"))));
    }
    c.replaceChildren(...parts);
  }

  /* ---------- Disziplinkatalog (nur Betreiber) ---------- */
  async function viewCatalog(c) {
    cache.assocs = null;
    cache.disc.clear();
    const assocs = await api("GET", BASE + "associations");
    const key = assocs.some((a) => a.key === catalogAssoc) ? catalogAssoc : (assocs[0] ? assocs[0].key : "");
    catalogAssoc = key;
    const out = h("div", {});
    const act = async (fn) => {
      try { await fn(); await viewCatalog(c); }
      catch (err) { out.replaceChildren(msgBox(err.message, false)); }
    };
    const list = key ? await api("GET", BASE + "disciplines?association=" + encodeURIComponent(key) + "&all=1") : [];
    const sel = h("select", { onchange: (e) => { catalogAssoc = e.target.value; viewCatalog(c); } },
      assocs.map((a) => h("option", Object.assign({ value: a.key }, a.key === key ? { selected: true } : {}), a.name)));
    const rows = list.map((d) => h("tr", {},
      h("td", {}, d.code), h("td", {}, d.grp), h("td", {}, KIND[d.kind]), h("td", {}, d.name),
      h("td", {}, h("span", { class: "badge " + (d.active ? "active" : "disabled") }, d.active ? "Aktiv" : "Aus")),
      h("td", { class: "actions" }, h("button", { class: "small secondary",
        onclick: () => act(() => api("PUT", BASE + "disciplines/" + d.id, { active: !d.active })) }, d.active ? "Ausblenden" : "Einblenden"))));
    const addForm = h("form", { onsubmit: (e) => {
      e.preventDefault();
      const f = new FormData(e.target);
      act(() => api("POST", BASE + "disciplines", { association: key, code: f.get("code"), grp: f.get("grp"), kind: f.get("kind"), name: f.get("name") }));
    } },
      ...field("Kennziffer", "n_code", "text", { name: "code", required: true, maxlength: 12 }),
      ...field("Gruppe (z. B. 25 m Präzision)", "n_grp", "text", { name: "grp", required: true, maxlength: 60 }),
      h("label", { for: "n_kind" }, "Waffenart"), select("kind", "n_kind", [["kurz", "Kurzwaffe"], ["lang", "Langwaffe"]], "kurz"),
      ...field("Bezeichnung", "n_name", "text", { name: "name", required: true, maxlength: 100 }),
      h("button", { type: "submit" }, "Disziplin hinzufügen"));
    const assocForm = h("form", { onsubmit: (e) => {
      e.preventDefault();
      const f = new FormData(e.target);
      act(async () => { await api("POST", BASE + "associations", { key: f.get("key"), name: f.get("name") }); catalogAssoc = f.get("key"); });
    } },
      ...field("Kürzel (z. B. dsb)", "a_key", "text", { name: "key", required: true, maxlength: 20, pattern: "[a-z][a-z0-9_]{1,19}" }),
      ...field("Name des Verbands", "a_name", "text", { name: "name", required: true, maxlength: 120 }),
      h("button", { type: "submit" }, "Verband anlegen"));
    c.replaceChildren(
      h("div", { class: "card" }, h("h2", {}, "Disziplinkatalog"), out, h("div", { class: "toolbar" }, sel),
        h("p", { class: "muted" }, list.length + " Disziplinen. Ausgeblendete erscheinen nicht in der Auswahl; bestehende Einträge bleiben unverändert."),
        list.length ? h("div", { class: "scroll" }, h("table", {},
          h("thead", {}, h("tr", {}, ["Nr.", "Gruppe", "Art", "Bezeichnung", "Status", ""].map((x) => h("th", {}, x)))),
          h("tbody", {}, rows))) : null),
      key ? h("div", { class: "card" }, h("h2", {}, "Eigene Disziplin zu diesem Verband"), addForm) : null,
      h("div", { class: "card" }, h("h2", {}, "Neuer Verband"), assocForm));
  }

  /* ---------- CSV-Import (nur Betreiber) ---------- */
  async function viewImport(c) {
    const staff = SB.isStaff();
    let members = [];
    if (staff) {
      try { members = (await api("GET", "users?status=active")).filter((u) => u.id !== SB.state.user.id); }
      catch (e) { members = []; }
    }
    const out = h("div", {});
    const sample = "\ufeffDatum;Waffenart;Disziplin;Waffe;Kaliber;Schüsse;Schießstand\r\n"
      + "07.01.2025;Kurzwaffe;2.40 Sportpistole;Sportpistole;.22 lr;50;Vereinsstand\r\n"
      + "28.01.2025;Langwaffe;1.35 Kleinkaliber Gewehr;Kleinkalibergewehr;.22 lr;40;Vereinsstand\r\n";
    const sampleLink = h("a", { href: URL.createObjectURL(new Blob([sample], { type: "text/csv;charset=utf-8" })),
      download: "schiessbuch-import-beispiel.csv" }, "Beispieldatei herunterladen");

    const form = h("form", { onsubmit: (ev) => ev.preventDefault() },
      h("p", { class: "muted" }, "Pflichtspalte ist \"Datum\" (TT.MM.JJJJ oder JJJJ-MM-TT). Weitere Spalten: Waffenart (Kurzwaffe, Langwaffe oder "
        + "\"Kurzwaffe + Langwaffe\"), Disziplin, Waffe, Kaliber, Schüsse, Schießstand, Ergebnis, Von, Bis, Notiz. "
        + "Was in der Datei fehlt, nehmen die Standardwerte unten."),
      ...field("CSV-Datei", "file", "file", { accept: ".csv,.txt,text/csv" }),
      h("label", { for: "weapon_kind" }, "Waffenart, wenn die Datei keine Spalte hat"),
      select("weapon_kind", "weapon_kind", [["", "(keine)"], ["kurz", "Kurzwaffe"], ["lang", "Langwaffe"]], ""),
      ...field("Disziplin Kurzwaffe", "discipline_kurz", "text", { maxlength: 120, placeholder: "2.40 Sportpistole" }),
      ...field("Waffe Kurzwaffe", "weapon_kurz", "text", { maxlength: 80 }),
      ...field("Kaliber Kurzwaffe", "caliber_kurz", "text", { maxlength: 30, placeholder: ".22 lr" }),
      ...field("Disziplin Langwaffe", "discipline_lang", "text", { maxlength: 120, placeholder: "1.35 Kleinkaliber Gewehr" }),
      ...field("Waffe Langwaffe", "weapon_lang", "text", { maxlength: 80 }),
      ...field("Kaliber Langwaffe", "caliber_lang", "text", { maxlength: 30, placeholder: ".22 lr" }),
      ...field("Schüsse je Eintrag", "shots", "number", { min: 0, max: 10000 }),
      ...field("Schießstand", "range_name", "text", { maxlength: 120, value: SB.state.club.club_name }),
      staff ? [h("label", { for: "user_id" }, "Importieren für"),
        select("user_id", "user_id", [["", "Mich selbst"]].concat(members.map((u) => [u.id, u.last_name + ", " + u.first_name])), ""),
        h("label", {}, h("input", { type: "checkbox", name: "confirm" }), " Als bestätigt importieren (nur für andere Mitglieder)")] : null,
      h("p", {}, sampleLink),
      h("button", { type: "button", onclick: () => run(true) }, "Prüfen"));

    const readFile = async () => {
      const file = form.elements.file.files[0];
      if (!file) throw new Error("Bitte eine CSV-Datei wählen.");
      const buf = await file.arrayBuffer();
      try { return new TextDecoder("utf-8", { fatal: true }).decode(buf); }
      catch (e) { return new TextDecoder("windows-1252").decode(buf); }
    };

    const show = (r) => {
      const parts = [];
      const text = r.dry_run
        ? "Prüfung: " + r.to_import + " Einträge würden angelegt, " + r.duplicates + " Duplikate übersprungen, " + r.error_count + " Fehler."
        : "Import: " + r.imported + " Einträge angelegt, " + r.duplicates + " Duplikate übersprungen, " + r.error_count + " Fehler.";
      parts.push(msgBox(text, r.ok));
      if (r.errors.length) {
        parts.push(h("div", { class: "scroll" }, h("table", {},
          h("thead", {}, h("tr", {}, ["Zeile", "Meldung"].map((x) => h("th", {}, x)))),
          h("tbody", {}, r.errors.map((e) => h("tr", {}, h("td", {}, String(e.line)), h("td", {}, e.message)))))));
        if (r.error_count > r.errors.length) parts.push(h("p", { class: "muted" }, "Es werden nur die ersten " + r.errors.length + " Fehler angezeigt."));
      }
      if (r.dry_run && r.preview.length) {
        parts.push(h("div", { class: "scroll" }, h("table", {},
          h("thead", {}, h("tr", {}, ["Datum", "Waffenart", "Disziplin", "Waffe", "Schüsse", "Stand"].map((x) => h("th", {}, x)))),
          h("tbody", {}, r.preview.map((e) => h("tr", {}, h("td", {}, fmtDate(e.date)), h("td", {}, KIND[e.kind]),
            h("td", {}, e.discipline), h("td", {}, e.label + " (" + e.caliber + ")"), h("td", {}, String(e.shots)), h("td", {}, e.range)))))));
        if (r.to_import > r.preview.length) parts.push(h("p", { class: "muted" }, "Vorschau der ersten " + r.preview.length + " von " + r.to_import + " Einträgen."));
      }
      if (r.dry_run && r.ok && r.to_import > 0) {
        parts.push(h("button", { type: "button", onclick: () => {
          if (confirm(r.to_import + " Einträge jetzt importieren?")) run(false);
        } }, "Jetzt importieren"));
      }
      out.replaceChildren(...parts);
    };

    const run = async (dry) => {
      try {
        const csv = await readFile();
        const f = new FormData(form);
        const defaults = {};
        for (const k of ["weapon_kind", "discipline_kurz", "weapon_kurz", "caliber_kurz", "discipline_lang", "weapon_lang", "caliber_lang", "shots", "range_name"]) {
          const v = f.get(k);
          if (v) defaults[k] = String(v);
        }
        const body = { csv, dry_run: dry, defaults,
          user_id: staff && f.get("user_id") ? f.get("user_id") : null, confirm: staff && f.get("confirm") === "on" };
        show(await api("POST", BASE + "import", body));
      } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
    };

    c.replaceChildren(h("div", { class: "card" }, h("h2", {}, "CSV-Import"), form, out));
  }

  SB.register({ path: "/sessions", label: "Termine", role: "user", view: (c) => { standSession = null; return viewSessions(c); } });
  SB.register({ path: "/stand", label: "Stand", role: "user", view: viewLanes });
  SB.register({ path: "/book", label: "Schießbuch", role: "user", view: viewBook });
  SB.register({ path: "/weapons", label: "Waffen", role: "user", view: viewWeapons });
  SB.register({ path: "/import", label: "CSV-Import", role: "admin", view: viewImport });
  SB.register({ path: "/disciplines", label: "Disziplinen", role: "admin", view: viewCatalog });
  SB.register({ path: "/confirm", label: "Bestätigen", role: "staff", view: viewConfirm });
})();
