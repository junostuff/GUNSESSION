(function () {
  "use strict";
  const SB = window.SB;
  const { h, api, field, msgBox } = SB;
  const BASE = "vereinswaffen/";
  const KIND = { kurz: "Kurzwaffe", lang: "Langwaffe" };
  const STATUS = { available: "Verfügbar", maintenance: "In Wartung", retired: "Ausgemustert" };
  let editing = null;

  const select = (name, id, options, value) => h("select", { name, id },
    options.map(([v, t]) => h("option", Object.assign({ value: v }, v === value ? { selected: true } : {}), t)));

  async function viewClubWeapons(c) {
    const staff = SB.isStaff();
    const weapons = await api("GET", BASE + "weapons");
    const out = h("div", {});
    const reload = () => viewClubWeapons(c);
    const cards = [];

    if (staff) {
      const e = editing;
      const form = h("form", { onsubmit: async (ev) => {
        ev.preventDefault();
        const f = new FormData(form);
        const body = {
          label: f.get("label"), manufacturer: f.get("manufacturer") || null, model: f.get("model") || null,
          caliber: f.get("caliber"), kind: f.get("kind"), serial_no: f.get("serial_no") || null, wbk_no: f.get("wbk_no") || null,
          location: f.get("location") || null, status: f.get("status"), note: f.get("note") || null };
        try {
          if (editing) await api("PUT", BASE + "weapons/" + editing.id, body);
          else await api("POST", BASE + "weapons", body);
          editing = null;
          await reload();
        } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
      } },
        ...field("Bezeichnung (z. B. Vereinspistole 1)", "label", "text", { required: true, maxlength: 80, value: e ? e.label : "" }),
        ...field("Hersteller (optional)", "manufacturer", "text", { maxlength: 80, value: (e && e.manufacturer) || "" }),
        ...field("Modell (optional)", "model", "text", { maxlength: 80, value: (e && e.model) || "" }),
        ...field("Kaliber", "caliber", "text", { required: true, maxlength: 30, value: e ? e.caliber : "" }),
        h("label", { for: "kind" }, "Art"), select("kind", "kind", Object.entries(KIND), e ? e.kind : "kurz"),
        ...field("Seriennummer (optional, nur für Beauftragte sichtbar)", "serial_no", "text", { maxlength: 60, value: (e && e.serial_no) || "" }),
        ...field("WBK-Eintrag (optional, nur für Beauftragte sichtbar)", "wbk_no", "text", { maxlength: 40, value: (e && e.wbk_no) || "" }),
        ...field("Lagerort (optional, nur für Beauftragte sichtbar)", "location", "text", { maxlength: 80, value: (e && e.location) || "" }),
        h("label", { for: "status" }, "Status"), select("status", "status", Object.entries(STATUS), e ? e.status : "available"),
        ...field("Hinweis für Mitglieder (optional)", "note", "text", { maxlength: 300, value: (e && e.note) || "" }),
        out,
        h("button", { type: "submit" }, e ? "Änderung speichern" : "Waffe anlegen"),
        e ? h("button", { type: "button", class: "secondary", onclick: () => { editing = null; reload(); } }, "Abbrechen") : null);
      cards.push(h("div", { class: "card" }, h("h2", {}, e ? "Vereinswaffe bearbeiten" : "Neue Vereinswaffe"), form));
    }

    const rows = weapons.map((w) => h("tr", {},
      h("td", {}, w.label), h("td", {}, [w.manufacturer, w.model].filter(Boolean).join(" ") || "–"),
      h("td", {}, w.caliber), h("td", {}, KIND[w.kind]),
      staff ? h("td", {}, w.serial_no || "–") : null,
      staff ? h("td", {}, w.location || "–") : null,
      staff ? h("td", {}, h("span", { class: "badge " + (w.status === "available" ? "active" : w.status === "maintenance" ? "pending" : "disabled") }, STATUS[w.status])) : null,
      h("td", {}, w.note || ""),
      staff ? h("td", { class: "actions" },
        h("button", { class: "small secondary", onclick: () => { editing = w; reload(); window.scrollTo(0, 0); } }, "Bearbeiten"),
        h("button", { class: "small danger", onclick: async () => {
          if (!confirm(w.label + " löschen? Bestehende Einträge im Schießbuch behalten ihre Waffenangabe.")) return;
          try { await api("DELETE", BASE + "weapons/" + w.id); if (editing && editing.id === w.id) editing = null; await reload(); }
          catch (err) { out.replaceChildren(msgBox(err.message, false)); }
        } }, "Löschen")) : null));
    const head = ["Bezeichnung", "Hersteller / Modell", "Kaliber", "Art"].concat(staff ? ["Seriennr.", "Lagerort", "Status"] : []).concat(["Hinweis"]).concat(staff ? [""] : []);
    cards.push(h("div", { class: "card" }, h("h2", {}, "Vereinswaffen"),
      staff ? null : h("p", { class: "muted" }, "Diese Waffen kannst du beim Eintrag im Schießbuch und beim Einchecken im Feld Waffe auswählen."),
      weapons.length ? h("div", { class: "scroll" }, h("table", {},
        h("thead", {}, h("tr", {}, head.map((x) => h("th", {}, x)))), h("tbody", {}, rows)))
        : h("p", { class: "muted" }, "Noch keine Vereinswaffen eingetragen.")));
    c.replaceChildren(...cards);
  }

  SB.register({ path: "/clubweapons", label: "Vereinswaffen", role: "user", view: (c) => { editing = null; return viewClubWeapons(c); } });
})();
