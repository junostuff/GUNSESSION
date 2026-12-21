(function () {
  "use strict";
  const SB = window.SB;
  const { h, api, field, msgBox } = SB;
  const BASE = "gast/";

  const lane = document.cookie.match(/(?:^|; )sb_gast_lane=([0-9a-f]{32})/);
  if (lane) {
    document.cookie = "sb_gast_lane=; Max-Age=0; path=/";
    sessionStorage.setItem("sb_lane", lane[1]);
    setTimeout(() => { location.hash = "#/stand"; }, 0);
  }

  async function viewGast(c) {
    const s = await api("GET", BASE + "status");
    const cards = [];
    if (!s.multi) {
      c.replaceChildren(h("div", { class: "card" }, h("h2", {}, "Gastbesuch"),
        h("p", { class: "muted" }, "Gastbesuche gibt es nur, wenn mehrere Vereine auf demselben Server laufen.")));
      return;
    }
    if (SB.isAdmin()) {
      const box = h("input", Object.assign({ type: "checkbox", id: "gs_enabled" }, s.enabled ? { checked: true } : {}));
      const out = h("div", {});
      cards.push(h("div", { class: "card" }, h("h2", {}, "Gäste bei uns"),
        h("p", { class: "muted" }, "Mitglieder anderer Vereine dieses Servers können sich als Gast anmelden. Ihre Einträge bleiben in unserer Kladde, der Heimatverein sieht sie nicht. Gastkonten lassen sich unter Mitglieder sperren."),
        h("label", { for: "gs_enabled" }, box, " Gäste aus anderen Vereinen zulassen"),
        out,
        h("button", { type: "button", onclick: async () => {
          try { await api("PUT", BASE + "settings", { enabled: box.checked }); out.replaceChildren(msgBox("Gespeichert.", true)); }
          catch (err) { out.replaceChildren(msgBox(err.message, false)); }
        } }, "Speichern")));
    }
    if (s.guest) {
      cards.push(h("div", { class: "card" }, h("h2", {}, "Gastbesuch"),
        h("p", {}, "Du bist hier als Gast von ", h("strong", {}, s.guest.home_club), " angemeldet. Deine Einträge bei diesem Verein bleiben hier.")));
    } else {
      const out = h("div", {});
      const form = h("form", { onsubmit: async (ev) => {
        ev.preventDefault();
        const f = new FormData(form);
        out.replaceChildren(msgBox("Ticket wird angefordert …", true));
        try {
          const r = await api("POST", BASE + "ticket", { host: f.get("host") });
          location.href = r.url;
        } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
      } },
        ...field("Adresse des anderen Vereins (z. B. verein2.gunsession.de)", "host", "text", { required: true, maxlength: 253, autocapitalize: "off", autocomplete: "off" }),
        out, h("button", { type: "submit" }, "Als Gast anmelden"));
      cards.push(h("div", { class: "card" }, h("h2", {}, "Gastbesuch bei einem anderen Verein"),
        h("p", { class: "muted" }, "Du wirst dort als Gast angemeldet. Die Standaufsicht des besuchten Vereins bestätigt deine Einträge. Dein Heimatverein sieht sie nicht."),
        form));
    }
    c.replaceChildren(...cards);
  }

  SB.register({ path: "/gast", label: "Gastbesuch", role: "user", view: viewGast });
})();
