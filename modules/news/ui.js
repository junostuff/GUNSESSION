(function () {
  "use strict";
  const SB = window.SB;
  const { h, api, field, msgBox } = SB;
  const BASE = "news/";
  const STAT = { active: "Aktiv", scheduled: "Geplant", expired: "Abgelaufen" };
  let editing = null;

  const today = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  const fmt = (s) => (s ? s.split("-").reverse().join(".") : "");

  function article(n, staff) {
    const meta = "Seit " + fmt(n.starts_on) + (n.ends_on ? ", gültig bis " + fmt(n.ends_on) : "") + (n.author ? " · " + n.author : "")
      + (staff && !n.ends_on ? " · ohne Enddatum" : "");
    return h("div", { class: "news-item", style: "margin-bottom: 1.2rem" },
      h("h3", {}, n.title,
        n.pinned ? [" ", h("span", { class: "badge pending" }, "Angepinnt")] : null,
        staff && n.status !== "active" ? [" ", h("span", { class: "badge disabled" }, STAT[n.status])] : null),
      h("p", { style: "white-space: pre-wrap" }, n.body),
      h("p", { class: "muted" }, meta));
  }

  async function viewNews(c) {
    const staff = SB.isStaff();
    const list = await api("GET", BASE + "news" + (staff ? "?all=1" : ""));
    const out = h("div", {});
    const reload = () => viewNews(c);
    const cards = [];

    if (staff) {
      const e = editing;
      const pinBox = h("input", Object.assign({ type: "checkbox", id: "pinned", name: "pinned" }, e && e.pinned ? { checked: true } : {}));
      const noEnd = h("input", Object.assign({ type: "checkbox", id: "no_end", name: "no_end" }, !e || !e.ends_on ? { checked: true } : {}));
      const ends = h("input", Object.assign({ type: "date", id: "ends_on", name: "ends_on", value: e && e.ends_on ? e.ends_on : "" }, noEnd.checked ? { disabled: true } : {}));
      noEnd.addEventListener("change", () => { ends.disabled = noEnd.checked; });
      const form = h("form", { onsubmit: async (ev) => {
        ev.preventDefault();
        const f = new FormData(form);
        if (!noEnd.checked && !f.get("ends_on")) {
          out.replaceChildren(msgBox("Bitte ein Enddatum wählen oder „Ohne Enddatum“ ankreuzen.", false));
          return;
        }
        const body = {
          title: f.get("title"), body: f.get("body"), pinned: pinBox.checked,
          starts_on: f.get("starts_on"), ends_on: noEnd.checked ? null : f.get("ends_on") };
        try {
          if (editing) await api("PUT", BASE + "news/" + editing.id, body);
          else await api("POST", BASE + "news", body);
          editing = null;
          await reload();
        } catch (err) { out.replaceChildren(msgBox(err.message, false)); }
      } },
        ...field("Titel", "title", "text", { required: true, maxlength: 120, value: e ? e.title : "" }),
        h("label", { for: "body" }, "Text"),
        h("textarea", { id: "body", name: "body", rows: 6, maxlength: 5000, required: true }, e ? e.body : ""),
        h("label", { for: "pinned" }, pinBox, " Anpinnen (immer oben)"),
        ...field("Beginn", "starts_on", "date", { required: true, value: e ? e.starts_on : today() }),
        h("label", { for: "ends_on" }, "Ende"), ends,
        h("label", { for: "no_end" }, noEnd, " Ohne Enddatum"),
        out,
        h("button", { type: "submit" }, e ? "Änderung speichern" : "News veröffentlichen"),
        e ? h("button", { type: "button", class: "secondary", onclick: () => { editing = null; reload(); } }, "Abbrechen") : null);
      cards.push(h("div", { class: "card" }, h("h2", {}, e ? "News bearbeiten" : "Neue News"), form));
    }

    const items = list.map((n) => h("div", {},
      article(n, staff),
      staff ? h("p", { class: "actions" },
        h("button", { class: "small secondary", onclick: () => { editing = n; reload(); window.scrollTo(0, 0); } }, "Bearbeiten"), " ",
        h("button", { class: "small danger", onclick: async () => {
          if (!confirm("News „" + n.title + "“ löschen?")) return;
          try { await api("DELETE", BASE + "news/" + n.id); if (editing && editing.id === n.id) editing = null; await reload(); }
          catch (err) { out.replaceChildren(msgBox(err.message, false)); }
        } }, "Löschen")) : null,
      h("hr", {})));
    cards.push(h("div", { class: "card" }, h("h2", {}, "News"),
      list.length ? items : h("p", { class: "muted" }, "Zurzeit gibt es keine News.")));
    c.replaceChildren(...cards);
  }

  async function homeCard() {
    let list;
    try { list = await api("GET", BASE + "news?limit=5"); } catch (err) { return null; }
    if (!list.length) return null;
    return h("div", { class: "card" }, h("h2", {}, "News"),
      list.map((n) => article(n, false)),
      h("a", { href: "#/news" }, "Alle News ansehen"));
  }

  SB.register({ path: "/news", label: "News", role: "user", view: (c) => { editing = null; return viewNews(c); } });

  const origRoutes = window.routes;
  if (typeof origRoutes === "function") {
    window.routes = function () {
      return origRoutes().map((r) => (r.path !== "/" ? r : Object.assign({}, r, {
        view: async (c) => {
          await r.view(c);
          const card = await homeCard();
          if (card && c.firstChild) c.firstChild.after(card);
        },
      })));
    };
  }
})();
