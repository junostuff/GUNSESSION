"use strict";
/* Hauptmenü: Verwaltung (Beauftragte, Betreiber) und Admin (Betreiber) als aufklappbare Gruppen.
   Die Menüpunkte werden nach dem Rendern anhand von Pfad oder Beschriftung in Gruppen verschoben. */
(function () {
  const SB = window.SB;
  if (!SB) return;

  /* Die Einchecken-Seite (Pfad /stand) bleibt im Hauptmenü. */
  const KEEP = ["#/stand"];

  const GROUPS = [
    { label: "Verwaltung", admin: false, sections: [{ title: null, items: [
      { re: /best[aä]tig/i }, { re: /import/i }, { path: "/clubweapons" }, { re: /^disziplin/i },
      { re: /st[aä]nd|bahn/i }, { path: "/auszug" }, { path: "/users" }] }] },
    { label: "Admin", admin: true, sections: [
      { title: "Verein", items: [{ path: "/club", text: "Vereinsdaten und E-Mail" }] },
      { title: "System", items: [{ path: "/system", text: "Updates und Module" }, { path: "/clubs", text: "Vereine (Mandanten)" }] },
    ] },
  ];

  const css = document.createElement("style");
  css.textContent = [
    "nav.main .navgroup{position:relative}",
    "nav.main .navbtn{background:transparent;color:var(--text);padding:.35rem .8rem;border-radius:6px;font-weight:400}",
    "nav.main .navbtn::after{content:'\\25BE';margin-left:.35rem;color:var(--accent)}",
    "nav.main .navbtn:hover,nav.main .navgroup.open .navbtn{background:var(--soft)}",
    "nav.main .navgroup.active .navbtn{background:var(--accent);color:var(--accent-text)}",
    "nav.main .navgroup.active .navbtn::after{color:var(--accent-text)}",
    "nav.main .navmenu{display:none;position:absolute;top:100%;left:0;min-width:230px;background:var(--card);border:1px solid var(--line);border-radius:8px;padding:.3rem;box-shadow:0 12px 24px rgba(0,0,0,.6);z-index:40}",
    "nav.main .navgroup.open .navmenu{display:block}",
    "@media (hover:hover) and (min-width:761px){nav.main .navgroup:hover .navmenu{display:block}}",
    "nav.main .navmenu a{display:block;white-space:nowrap}",
    "nav.main .navsec{padding:.5rem .8rem .15rem;font-size:.75rem;text-transform:uppercase;letter-spacing:.06em;color:var(--muted)}",
    "nav.main .navsec:not(:first-child){border-top:1px solid var(--line);margin-top:.3rem}",
    "@media (max-width:760px){",
    "nav.main .navgroup{border-bottom:1px solid var(--line)}",
    "nav.main .navbtn{width:100%;text-align:left;border-radius:0;padding:.85rem 1rem;display:flex;justify-content:space-between}",
    "nav.main .navmenu{position:static;border:0;box-shadow:none;border-radius:0;padding:0 0 0 .8rem;min-width:0}",
    "nav.main .navmenu a{border-bottom:0}",
    "}",
  ].join("\n");
  document.head.append(css);

  function closeAll() {
    document.querySelectorAll("nav.main .navgroup.open").forEach((g) => {
      g.classList.remove("open");
      const b = g.querySelector(".navbtn");
      if (b) b.setAttribute("aria-expanded", "false");
    });
  }

  function build(nav) {
    if (nav.dataset.grouped) return;
    nav.dataset.grouped = "1";
    if (!SB.state || !SB.state.user) return;
    const links = Array.from(nav.children).filter((n) => n.tagName === "A");
    const used = new Set();
    const find = (it) => links.find((a) => !used.has(a) && !KEEP.includes(a.getAttribute("href"))
      && (it.path ? a.getAttribute("href") === "#" + it.path : it.re.test(a.textContent)));
    const before = nav.querySelector('a[href="#/profile"]');
    for (const g of GROUPS) {
      if (g.admin ? !SB.isAdmin() : !SB.isStaff()) continue;
      const menu = document.createElement("div");
      menu.className = "navmenu";
      let count = 0;
      for (const s of g.sections) {
        const found = [];
        for (const it of s.items) {
          const a = find(it);
          if (a) { used.add(a); found.push([a, it]); }
        }
        if (!found.length) continue;
        if (s.title) {
          const t = document.createElement("div");
          t.className = "navsec";
          t.textContent = s.title;
          menu.append(t);
        }
        for (const [a, it] of found) {
          if (it.text) a.textContent = it.text;
          menu.append(a);
          count++;
        }
      }
      if (!count) continue;
      const box = document.createElement("div");
      box.className = "navgroup";
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "navbtn";
      btn.textContent = g.label;
      btn.setAttribute("aria-expanded", "false");
      btn.addEventListener("click", (e) => {
        e.stopPropagation();
        const open = !box.classList.contains("open");
        closeAll();
        if (open) {
          box.classList.add("open");
          btn.setAttribute("aria-expanded", "true");
        }
      });
      if (menu.querySelector("a.active")) box.classList.add("active");
      box.append(btn, menu);
      nav.insertBefore(box, before);
    }
    nav.addEventListener("click", (e) => {
      if (e.target.closest && e.target.closest(".navmenu a")) closeAll();
    });
  }

  document.addEventListener("click", (e) => {
    if (!(e.target.closest && e.target.closest(".navgroup"))) closeAll();
  });
  document.addEventListener("keydown", (e) => { if (e.key === "Escape") closeAll(); });

  let queued = false;
  const run = () => {
    queued = false;
    const nav = document.querySelector("nav.main");
    if (nav) build(nav);
  };
  new MutationObserver(() => {
    if (!queued) { queued = true; queueMicrotask(run); }
  }).observe(document.getElementById("app") || document.body, { childList: true });
  run();
})();
