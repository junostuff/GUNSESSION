(function () {
  "use strict";
  const SB = window.SB;
  const { h, api, field, msgBox } = SB;
  const BASE = "termine/";
  const DAYS = ["So", "Mo", "Di", "Mi", "Do", "Fr", "Sa"];
  const FREQ = { weekly: "wöchentlich", monthly: "monatlich", yearly: "jährlich" };
  let editing = null;
  let past = false;

  const today = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  const pad = (n) => String(n).padStart(2, "0");
  const day = (s) => {
    const [y, m, d] = s.split("-").map(Number);
    return DAYS[new Date(y, m - 1, d).getDay()] + ", " + pad(d) + "." + pad(m) + "." + y;
  };
  const dmy = (s) => s.split("-").reverse().join(".");
  const when = (e) => day(e.event_date) + (e.time_from ? ", " + e.time_from + (e.time_to ? "–" + e.time_to : "") + " Uhr" : "");
  const select = (name, id, opts, cur) => h("select", { name, id }, ...opts.map(([v, t]) => h("option", Object.assign({ value: v }, v === cur ? { selected: true } : {}), t)));

  function eventCard(e, reload, out) {
    const people = h("div", {});
    const note = h("input", { type: "text", maxlength: 200, placeholder: "Anmerkung (optional)", value: e.my_comment || "" });
    const fail = (err) => out.replaceChildren(msgBox(err.message, false));
    const answer = async (response) => {
      try { await api("PUT", BASE + "events/" + e.id + "/rsvp", { response, comment: note.value.trim() || null }); await reload(); }
      catch (err) { fail(err); }
    };
    const withdraw = async () => {
      try { await api("DELETE", BASE + "events/" + e.id + "/rsvp"); await reload(); }
      catch (err) { fail(err); }
    };
    const showPeople = async () => {
      if (people.childNodes.length) { people.replaceChildren(); return; }
      try {
        const r = await api("GET", BASE + "events/" + e.id + "/rsvp");
        const li = (x) => h("li", {}, x.name + (x.comment ? " – " + x.comment : ""));
        people.replaceChildren(
          h("p", {}, h("strong", {}, "Zugesagt (" + r.yes.length + ")")),
          r.yes.length ? h("ul", {}, r.yes.map(li)) : h("p", { class: "muted" }, "Noch niemand."),
          h("p", {}, h("strong", {}, "Abgesagt (" + r.no_count + ")")),
          r.no && r.no.length ? h("ul", {}, r.no.map(li)) : null);
      } catch (err) { fail(err); }
    };
    const del = async (scope, msg) => {
      if (!confirm(msg)) return;
      try {
        await api("DELETE", BASE + "events/" + e.id + (scope ? "?scope=" + scope : ""));
        if (editing && editing.id === e.id) editing = null;
        await reload();
      } catch (err) { fail(err); }
    };
    const pause = async () => {
      const v = prompt("Bis wann soll die Serie „" + e.title + "“ ausgesetzt werden? Termine bis einschließlich diesem Tag entfallen (TT.MM.JJJJ):");
      if (!v) return;
      const m = v.trim().match(/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/);
      const iso = m ? m[3] + "-" + pad(m[2]) + "-" + pad(m[1]) : (/^\d{4}-\d{2}-\d{2}$/.test(v.trim()) ? v.trim() : null);
      if (!iso) { fail(new Error("Bitte das Datum als TT.MM.JJJJ eingeben.")); return; }
      if (iso < today()) { fail(new Error("Das Datum darf nicht in der Vergangenheit liegen.")); return; }
      if (!confirm("Alle Termine der Serie bis einschließlich " + dmy(iso) + " entfallen. Zu- und Absagen dazu gehen verloren. Fortfahren?")) return;
      try { await api("POST", BASE + "events/" + e.id + "/pause", { until: iso }); await reload(); }
      catch (err) { fail(err); }
    };
    const resume = async () => {
      if (!confirm("Die Pause der Serie „" + e.title + "“ jetzt beenden? Der nächste reguläre Termin gilt wieder, spätere Termine der Serie werden ersetzt und ihre Zu- und Absagen gehen verloren.")) return;
      try { await api("POST", BASE + "events/" + e.id + "/resume", {}); await reload(); }
      catch (err) { fail(err); }
    };

    const mine = e.my_response
      ? h("span", { class: "badge " + (e.my_response === "yes" ? "active" : "disabled") }, e.my_response === "yes" ? "Du hast zugesagt" : "Du hast abgesagt")
      : null;
    const answers = e.is_past ? null : [
      h("label", { for: "note-" + e.id }, "Anmerkung zu deiner Antwort"),
      h("div", {}, note),
      h("div", { class: "btnrow" },
        h("button", { type: "button", class: e.my_response === "yes" ? "" : "secondary", onclick: () => answer("yes") }, e.my_response === "yes" ? "✔ Zugesagt" : "Zusagen"),
        h("button", { type: "button", class: e.my_response === "no" ? "danger" : "secondary", onclick: () => answer("no") }, e.my_response === "no" ? "✖ Abgesagt" : "Absagen"),
        e.my_response ? h("button", { type: "button", class: "secondary", onclick: withdraw }, "Antwort zurücknehmen") : null),
    ];
    note.id = "note-" + e.id;
    const serial = !!e.series_id && !e.is_past;
    const paused = !!(e.series_id && e.paused_until && e.paused_until >= today());

    return h("div", { class: "card" },
      h("h2", {}, e.title, e.is_today ? [" ", h("span", { class: "badge pending" }, "Heute")] : null),
      h("p", {}, h("strong", {}, when(e))),
      e.series_id ? h("p", { class: "muted" }, "↻ Serie, " + (FREQ[e.freq] || "") + (e.repeat_until ? " bis " + dmy(e.repeat_until) : "")) : null,
      paused ? h("p", { class: "muted" }, "⏸ Ausgesetzt bis " + dmy(e.paused_until)) : null,
      h("p", {}, "Ort: " + e.location),
      e.note ? h("p", { style: "white-space: pre-wrap" }, e.note) : null,
      h("p", { class: "muted" }, "Angelegt von " + (e.author || "–") + " · " + e.yes_count + " Zusagen · " + e.no_count + " Absagen"),
      mine ? h("p", {}, mine) : null,
      answers,
      h("div", { class: "btnrow" },
        h("button", { type: "button", class: "small secondary", onclick: showPeople }, "Teilnehmer"),
        e.can_edit ? h("button", { type: "button", class: "small secondary", onclick: () => { editing = e; reload(); window.scrollTo(0, 0); } }, "Bearbeiten") : null,
        e.can_edit && serial ? h("button", { type: "button", class: "small secondary", onclick: pause }, paused ? "Pause ändern" : "Serie aussetzen") : null,
        e.can_edit && serial && paused ? h("button", { type: "button", class: "small secondary", onclick: resume }, "Pause beenden") : null,
        e.can_edit && serial ? h("button", { type: "button", class: "small secondary", onclick: () => del("this", "Nur den Termin am " + day(e.event_date) + " entfallen lassen? Zu- und Absagen gehen verloren, die Serie läuft danach weiter.") }, "Termin entfallen lassen") : null,
        e.can_edit && serial ? h("button", { type: "button", class: "small danger", onclick: () => del("series", "Serie „" + e.title + "“ beenden? Dieser und alle künftigen Termine werden gelöscht, vergangene bleiben sichtbar.") }, "Serie beenden") : null,
        e.can_edit && !serial ? h("button", { type: "button", class: "small danger", onclick: () => del(null, "Termin „" + e.title + "“ löschen? Zu- und Absagen gehen verloren.") }, "Löschen") : null),
      people);
  }

  async function viewTermine(c) {
    const list = await api("GET", BASE + "events" + (past ? "?scope=past" : ""));
    const out = h("div", {});
    const reload = () => viewTermine(c);
    const ed = editing;
    const edSeries = !!(ed && ed.series_id && !ed.is_past);
    const showRepeat = !ed || edSeries;

    const form = h("form", { onsubmit: async (ev) => {
      ev.preventDefault();
      const f = new FormData(form);
      const body = {
        title: f.get("title"), event_date: f.get("event_date"), time_from: f.get("time_from") || null, time_to: f.get("time_to") || null,
        location: f.get("location"), note: f.get("note") || null };
      const series = !ed || f.get("scope") === "series";
      if (showRepeat && series) {
        body.repeat = f.get("repeat") || null;
        body.repeat_until = f.get("repeat_until") || null;
      }
      if (edSeries) body.scope = f.get("scope") || "this";
      try {
        if (editing) await api("PUT", BASE + "events/" + editing.id, body);
        else await api("POST", BASE + "events", body);
        editing = null;
        await reload();
      } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
    } },
      ...field("Titel", "title", "text", { required: true, maxlength: 120, value: ed ? ed.title : "" }),
      ...field("Datum", "event_date", "date", { required: true, value: ed ? ed.event_date : today() }),
      ...field("Von (optional)", "time_from", "time", { value: (ed && ed.time_from) || "" }),
      ...field("Bis (optional)", "time_to", "time", { value: (ed && ed.time_to) || "" }),
      ...field("Ort", "location", "text", { required: true, maxlength: 120, value: ed ? ed.location : "" }),
      ...field("Hinweis (optional)", "note", "text", { maxlength: 500, value: (ed && ed.note) || "" }),
      edSeries ? [h("label", { for: "scope" }, "Änderung gilt für"),
        select("scope", "scope", [["this", "Nur diesen Termin"], ["series", "Diesen und alle künftigen Termine der Serie"]], "this")] : null,
      showRepeat ? [h("label", { for: "repeat" }, "Wiederholung"),
        select("repeat", "repeat", edSeries ? [["weekly", "Wöchentlich"], ["monthly", "Monatlich"], ["yearly", "Jährlich"]]
          : [["", "Keine"], ["weekly", "Wöchentlich"], ["monthly", "Monatlich"], ["yearly", "Jährlich"]], (ed && ed.freq) || "")] : null,
      ...(showRepeat ? field("Wiederholen bis (optional)", "repeat_until", "date", { value: (ed && ed.repeat_until) || "" }) : []),
      edSeries ? h("p", { class: "muted" }, "Wiederholung und Enddatum gelten nur bei der Auswahl für die ganze Serie.") : null,
      out,
      h("button", { type: "submit" }, ed ? "Änderung speichern" : "Termin anlegen"),
      ed ? h("button", { type: "button", class: "secondary", onclick: () => { editing = null; reload(); } }, "Abbrechen") : null);

    const cards = [
      h("div", { class: "card" },
        h("details", { open: !!ed }, h("summary", {}, ed ? "Termin bearbeiten" : "Neuen Termin anlegen"), form)),
      h("div", { class: "btnrow" },
        h("button", { type: "button", class: past ? "secondary" : "", onclick: () => { past = false; reload(); } }, "Kommende Termine"),
        h("button", { type: "button", class: past ? "" : "secondary", onclick: () => { past = true; reload(); } }, "Vergangene Termine")),
    ];
    if (!list.length) {
      cards.push(h("div", { class: "card" }, h("p", { class: "muted" }, past ? "Keine vergangenen Termine." : "Keine kommenden Termine.")));
    }
    for (const e of list) cards.push(eventCard(e, reload, out));
    c.replaceChildren(...cards);
  }

  async function homeCard() {
    let list;
    try { list = await api("GET", BASE + "events"); } catch (err) { return null; }
    if (!list.length) return null;
    return h("div", { class: "card" }, h("h2", {}, "Nächste Termine"),
      h("ul", {}, list.slice(0, 3).map((e) => h("li", {},
        h("strong", {}, day(e.event_date) + (e.time_from ? " " + e.time_from : "")), " " + e.title + ", " + e.location + " ",
        e.my_response ? h("span", { class: "badge " + (e.my_response === "yes" ? "active" : "disabled") }, e.my_response === "yes" ? "zugesagt" : "abgesagt")
          : h("span", { class: "badge pending" }, "offen")))),
      h("a", { href: "#/termine" }, "Alle Termine ansehen"));
  }

  SB.register({ path: "/termine", label: "Termine", role: "user", view: (c) => { editing = null; past = false; return viewTermine(c); } });

  /* Der alte Termine-Reiter des Schießbuchs wird ausgeblendet, die Startseite bekommt die Karte Nächste Termine. */
  const origRoutes = window.routes;
  if (typeof origRoutes === "function") {
    window.routes = function () {
      return origRoutes()
        .filter((r) => r.path === "/termine" || !/termin|session/i.test(r.path + " " + r.label))
        .map((r) => (r.path !== "/" ? r : Object.assign({}, r, {
          view: async (c) => {
            await r.view(c);
            const card = await homeCard();
            if (card && c.firstChild) c.firstChild.after(card);
          },
        })));
    };
  }
})();
