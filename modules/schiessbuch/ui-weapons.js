  /* Meine Waffen mit frei wählbarer Reihenfolge (UiPatch setzt diesen Block vor die Registrierung). */
  async function viewWeaponsOrdered(c) {
    const weapons = await api("GET", BASE + "weapons?own=1");
    const out = h("div", {});
    const move = async (i, d) => {
      const ids = weapons.map((w) => w.id);
      const j = i + d;
      if (j < 0 || j >= ids.length) return;
      [ids[i], ids[j]] = [ids[j], ids[i]];
      try { await api("PUT", BASE + "weapons/order", { ids }); await viewWeaponsOrdered(c); }
      catch (err) { out.replaceChildren(msgBox(err.message, false)); }
    };
    const form = h("form", { onsubmit: async (ev) => {
      ev.preventDefault();
      const f = new FormData(form);
      try {
        await api("POST", BASE + "weapons", {
          label: f.get("label"), manufacturer: f.get("manufacturer") || null, model: f.get("model") || null,
          caliber: f.get("caliber"), kind: f.get("kind"), wbk_no: f.get("wbk_no") || null });
        await viewWeaponsOrdered(c);
      } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
    } },
      ...field("Bezeichnung (z. B. Sportpistole)", "label", "text", { required: true, maxlength: 80 }),
      ...field("Hersteller (optional)", "manufacturer", "text", { maxlength: 80 }),
      ...field("Modell (optional)", "model", "text", { maxlength: 80 }),
      ...field("Kaliber", "caliber", "text", { required: true, maxlength: 30 }),
      h("label", { for: "kind" }, "Art"), select("kind", "kind", [["kurz", "Kurzwaffe"], ["lang", "Langwaffe"]], "kurz"),
      ...field("WBK-Nummer (optional)", "wbk_no", "text", { maxlength: 40 }),
      out, h("button", { type: "submit" }, "Waffe anlegen"));
    const arrow = (txt, title, disabled, fn) => h("button",
      Object.assign({ type: "button", class: "small secondary", title, onclick: fn }, disabled ? { disabled: true } : {}), txt);
    const rows = weapons.map((w, i) => h("tr", {},
      h("td", {}, arrow("▲", "Nach oben", i === 0, () => move(i, -1)), " ", arrow("▼", "Nach unten", i === weapons.length - 1, () => move(i, 1))),
      h("td", {}, w.label), h("td", {}, [w.manufacturer, w.model].filter(Boolean).join(" ") || "–"),
      h("td", {}, w.caliber), h("td", {}, KIND[w.kind]), h("td", {}, w.wbk_no || "–"),
      h("td", { class: "actions" }, h("button", { class: "small danger", onclick: async () => {
        if (!confirm(w.label + " löschen? Bestehende Einträge behalten ihre Waffenangabe.")) return;
        try { await api("DELETE", BASE + "weapons/" + w.id); await viewWeaponsOrdered(c); }
        catch (err) { out.replaceChildren(msgBox(err.message, false)); }
      } }, "Löschen"))));
    c.replaceChildren(
      h("div", { class: "card" }, h("h2", {}, "Meine Waffen"),
        weapons.length ? h("div", {},
          h("p", { class: "muted" }, "Die Reihenfolge bestimmt die Auswahl beim Eintrag und beim Einchecken. Vereinswaffen stehen immer darunter."),
          h("div", { class: "scroll" }, h("table", {},
            h("thead", {}, h("tr", {}, ["Reihenfolge", "Bezeichnung", "Hersteller / Modell", "Kaliber", "Art", "WBK", ""].map((x) => h("th", {}, x)))),
            h("tbody", {}, rows))))
          : h("p", { class: "muted" }, "Noch keine Waffen angelegt.")),
      h("div", { class: "card" }, h("h2", {}, "Neue Waffe"), form));
  }
