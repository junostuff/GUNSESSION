/* ---------- Auszüge: alle Einträge je Mitglied, Behördenauskunft ---------- */
  (() => {
    const css = document.createElement("style");
    css.textContent = "@media print{header.top,nav.main,.noprint{display:none!important}body,.card{background:#fff!important;border:0!important;box-shadow:none!important}*{color:#000!important}table{font-size:11px}}";
    document.head.append(css);
  })();

  const azQuery = (o) => new URLSearchParams(Object.entries(o).filter(([, v]) => v)).toString();
  const azStatus = (id) => select("status", id, [["", "Alle Status"], ["confirmed", "Bestätigt"], ["pending", "Offen"], ["rejected", "Abgelehnt"]], "");

  function azTable(rows, withMember) {
    const head = ["Datum"].concat(withMember ? ["Mitglied"] : [], ["Art", "Disziplin", "Waffe", "Schüsse", "Schießstand", "Status"]);
    const body = rows.map((e) => h("tr", {},
      h("td", {}, fmtDate(e.shot_date) + (e.time_from ? " " + e.time_from : "")),
      withMember ? h("td", {}, e.member + (e.member_no ? " (" + e.member_no + ")" : "") + (e.guest_of ? " – Gast von " + e.guest_of : "")) : null,
      h("td", {}, ACT[e.activity] || e.activity), h("td", {}, e.discipline),
      h("td", {}, e.weapon_label + " (" + e.caliber + ")"), h("td", {}, String(e.shots)), h("td", {}, e.range_name),
      h("td", {}, ST[e.status] + (e.confirmer ? ", " + e.confirmer + " " + e.confirmed_on : ""))));
    return h("div", { class: "scroll" }, h("table", {},
      h("thead", {}, h("tr", {}, head.map((x) => h("th", {}, x)))), h("tbody", {}, body)));
  }

  async function viewAuszug(c) {
    const users = await api("GET", "users");
    const memberSel = h("select", { id: "az_user" }, users.map((u) =>
      h("option", { value: u.id }, u.last_name + ", " + u.first_name + (u.member_no ? " (" + u.member_no + ")" : ""))));
    const from = h("input", { type: "date", id: "az_from" });
    const to = h("input", { type: "date", id: "az_to" });
    const st = azStatus("az_status");
    const out = h("div", {});
    const result = h("div", {});
    const params = () => ({ user_id: memberSel.value, from: from.value, to: to.value, status: st.value });
    const show = async () => {
      out.replaceChildren();
      try {
        const r = await api("GET", BASE + "auszug?" + azQuery(params()));
        result.replaceChildren(h("div", { class: "card" },
          h("h2", {}, "Alle Einträge: " + r.member.name + (r.member.member_no ? " (" + r.member.member_no + ")" : "")),
          h("p", { class: "muted" }, r.entries.length + " Einträge, " + r.period),
          h("button", { class: "noprint", type: "button", onclick: () => window.print() }, "Drucken"),
          r.entries.length ? azTable(r.entries, false) : h("p", { class: "muted" }, "Keine Einträge.")));
      } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
    };
    const cards = [h("div", { class: "card noprint" }, h("h2", {}, "Alle Einträge eines Mitglieds"),
      h("p", { class: "muted" }, "Ohne Zeitbegrenzung, auf Wunsch gefiltert. Gäste stehen mit ihrem Namen in der Liste."),
      h("label", { for: "az_user" }, "Mitglied"), memberSel,
      h("label", { for: "az_from" }, "Von (optional)"), from,
      h("label", { for: "az_to" }, "Bis (optional)"), to,
      h("label", { for: "az_status" }, "Status"), st,
      out,
      h("button", { type: "button", onclick: show }, "Anzeigen"), " ",
      h("button", { type: "button", class: "secondary", onclick: () => window.open("/api/v1/" + BASE + "auszug.pdf?" + azQuery(params()), "_blank") }, "PDF"))];
    cards.push(result);

    if (SB.isAdmin()) {
      const reason = h("input", { type: "text", id: "bh_reason", maxlength: 200, placeholder: "z. B. Aktenzeichen und Behörde" });
      const bFrom = h("input", { type: "date", id: "bh_from" });
      const bTo = h("input", { type: "date", id: "bh_to" });
      const bSt = azStatus("bh_status");
      const bOut = h("div", {});
      const bResult = h("div", {});
      const bp = () => ({ reason: reason.value.trim(), from: bFrom.value, to: bTo.value, status: bSt.value });
      const need = () => {
        if (reason.value.trim().length < 5) {
          bOut.replaceChildren(msgBox("Bitte den Anlass oder das Aktenzeichen der Behörde angeben (mindestens 5 Zeichen).", false));
          return false;
        }
        bOut.replaceChildren();
        return true;
      };
      cards.push(h("div", { class: "card noprint" }, h("h2", {}, "Behördenauskunft: alle Einträge des Vereins"),
        h("p", { class: "muted" }, "Alle Einträge aller Mitglieder und Gäste, auch offene und abgelehnte. Jeder Abruf wird mit Anlass im unveränderlichen Protokoll gespeichert. Der Anlass steht in der Adresse des Abrufs, bitte keine Namen einsetzen."),
        h("label", { for: "bh_reason" }, "Anlass / Aktenzeichen (Pflicht)"), reason,
        h("label", { for: "bh_from" }, "Von (optional)"), bFrom,
        h("label", { for: "bh_to" }, "Bis (optional)"), bTo,
        h("label", { for: "bh_status" }, "Status"), bSt,
        bOut,
        h("button", { type: "button", onclick: async () => {
          if (!need()) return;
          try {
            const r = await api("GET", BASE + "behoerde?" + azQuery(bp()));
            bResult.replaceChildren(h("div", { class: "card" }, h("h2", {}, "Auskunft an die Behörde: " + r.club),
              h("p", { class: "muted" }, r.count + " Einträge, " + r.members + " Mitglieder (davon " + r.guests + " Gäste), " + r.period + ". Anlass: " + r.reason),
              h("button", { class: "noprint", type: "button", onclick: () => window.print() }, "Drucken"),
              r.entries.length ? azTable(r.entries, true) : h("p", { class: "muted" }, "Keine Einträge.")));
          } catch (err) { bOut.replaceChildren(msgBox(err.message, false)); }
        } }, "Anzeigen"), " ",
        h("button", { type: "button", class: "secondary", onclick: () => { if (need()) window.open("/api/v1/" + BASE + "behoerde.pdf?" + azQuery(bp()), "_blank"); } }, "PDF"), " ",
        h("button", { type: "button", class: "secondary", onclick: () => { if (need()) window.open("/api/v1/" + BASE + "behoerde.csv?" + azQuery(bp()), "_blank"); } }, "CSV")));
      cards.push(bResult);
    }
    c.replaceChildren(...cards);
  }

  SB.register({ path: "/auszug", label: "Auszüge", role: "staff", view: viewAuszug });
