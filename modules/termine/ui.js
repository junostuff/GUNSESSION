(function () {
  "use strict";
  const SB = window.SB;
  const { h, api, field, msgBox } = SB;
  const BASE = "termine/";
  const DAYS = ["So", "Mo", "Di", "Mi", "Do", "Fr", "Sa"];
  let editing = null;
  let past = false;

  const today = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  const pad = (n) => String(n).padStart(2, "0");
  const day = (s) => {
    const [y, m, d] = s.split("-").map(Number);
    return DAYS[new Date(y, m - 1, d).getDay()] + ", " + pad(d) + "." + pad(m) + "." + y;
  };
  const when = (e) => day(e.event_date) + (e.time_from ? ", " + e.time_from + (e.time_to ? "–" + e.time_to : "") + " Uhr" : "");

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

    return h("div", { class: "card" },
      h("h2", {}, e.title, e.is_today ? [" ", h("span", { class: "badge pending" }, "Heute")] : null),
      h("p", {}, h("strong", {}, when(e))),
      h("p", {}, "Ort: " + e.location),
      e.note ? h("p", { style: "white-space: pre-wrap" }, e.note) : null,
      h("p", { class: "muted" }, "Angelegt von " + (e.author || "–") + " · " + e.yes_count + " Zusagen · " + e.no_count + " Absagen"),
      mine ? h("p", {}, mine) : null,
      answers,
      h("div", { class: "btnrow" },
        h("button", { type: "button", class: "small secondary", onclick: showPeople }, "Teilnehmer"),
        e.can_edit ? h("button", { type: "button", class: "small secondary", onclick: () => { editing = e; reload(); window.scrollTo(0, 0); } }, "Bearbeiten") : null,
        e.can_edit ? h("button", { type: "button", class: "small danger", onclick: async () => {
          if (!confirm("Termin „" + e.title + "“ löschen? Zu- und Absagen gehen verloren.")) return;
          try { await api("DELETE", BASE + "events/" + e.id); if (editing && editing.id === e.id) editing = null; await reload(); }
          catch (err) { fail(err); }
        } }, "Löschen") : null),
      people);
  }

  async function viewTermine(c) {
    const list = await api("GET", BASE + "events" + (past ? "?scope=past" : ""));
    const out = h("div", {});
    const reload = () => viewTermine(c);
    const ed = editing;

    const form = h("form", { onsubmit: async (ev) => {
      ev.preventDefault();
      const f = new FormData(form);
      const body = {
        title: f.get("title"), event_date: f.get("event_date"), time_from: f.get("time_from") || null, time_to: f.get("time_to") || null,
        location: f.get("location"), note: f.get("note") || null };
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
