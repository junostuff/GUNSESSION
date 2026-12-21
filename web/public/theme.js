"use strict";
/* Farbschema: Standard sind die Logo-Farben. Der Betreiber ändert sie unter System, gespeichert wird je Verein auf dem Server. */
(function () {
  const KEY = "gs_theme";
  const DEFAULTS = { bg: "#05080f", card: "#0e141e", text: "#e8ecf1", accent: "#fd8702" };
  const LABELS = {
    bg: "Hintergrund",
    card: "Karten und Menüleiste",
    text: "Schrift",
    accent: "Akzent (Buttons, Rahmen, Links)",
  };
  const HEX = /^#[0-9a-f]{6}$/i;

  function lum(hex) {
    const n = parseInt(hex.slice(1), 16);
    const c = [(n >> 16) & 255, (n >> 8) & 255, n & 255].map((v) => {
      v /= 255;
      return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
  }

  function apply(t) {
    const c = Object.assign({}, DEFAULTS, t || {});
    const s = document.documentElement.style;
    for (const k of Object.keys(DEFAULTS)) {
      if (HEX.test(c[k])) s.setProperty("--" + k, c[k]);
    }
    s.setProperty("--accent-text", lum(c.accent) > 0.35 ? "#0b0f17" : "#ffffff");
    s.colorScheme = lum(c.bg) < 0.4 ? "dark" : "light";
    return c;
  }

  function saved() {
    try { return JSON.parse(localStorage.getItem(KEY) || "null") || {}; } catch (e) { return {}; }
  }

  apply(saved());
  fetch("/api/v1/theme", { credentials: "same-origin", headers: { "X-SB-CSRF": "1" } })
    .then((r) => (r.ok ? r.json() : null))
    .then((t) => {
      if (!t || !t.colors) return;
      try { localStorage.setItem(KEY, JSON.stringify(t.colors)); } catch (e) { /* egal */ }
      apply(t.colors);
    })
    .catch(() => {});

  function themeCard() {
    const { h, api, msgBox } = window.SB;
    const cur = Object.assign({}, DEFAULTS, saved());
    const out = h("div", {});
    const inputs = {};
    const collect = () => {
      const o = {};
      for (const k of Object.keys(DEFAULTS)) o[k] = inputs[k].value;
      return o;
    };
    const rows = Object.keys(DEFAULTS).map((k) => {
      const inp = h("input", { type: "color", id: "theme_" + k, value: HEX.test(cur[k]) ? cur[k] : DEFAULTS[k] });
      inputs[k] = inp;
      inp.addEventListener("input", () => apply(collect()));
      return h("div", { class: "colorrow" }, h("label", { for: "theme_" + k }, LABELS[k]), inp);
    });
    const save = async (colors, text) => {
      try {
        const r = await api("PUT", "theme", { colors });
        try { localStorage.setItem(KEY, JSON.stringify(r.colors || {})); } catch (e) { /* egal */ }
        out.replaceChildren(msgBox(text, true));
      } catch (err) {
        out.replaceChildren(msgBox(err.message, false));
      }
    };
    return h("div", { class: "card" },
      h("h2", {}, "Farben"),
      h("p", { class: "muted" }, "Standard sind die Farben aus dem Logo. Änderungen sind sofort sichtbar und gelten für alle Benutzer dieses Vereins, sobald du speicherst."),
      ...rows,
      out,
      h("div", { class: "btnrow" },
        h("button", { type: "button", onclick: () => save(collect(), "Farben gespeichert.") }, "Speichern"),
        h("button", { type: "button", class: "secondary", onclick: () => {
          for (const k of Object.keys(DEFAULTS)) inputs[k].value = DEFAULTS[k];
          apply(DEFAULTS);
          save({}, "Logo-Farben wiederhergestellt.");
        } }, "Logo-Farben wiederherstellen")));
  }

  document.addEventListener("DOMContentLoaded", () => {
    const orig = window.viewSystem;
    if (typeof orig !== "function" || !window.SB) return;
    window.viewSystem = async function (c) {
      await orig(c);
      c.append(themeCard());
    };
  });
})();
