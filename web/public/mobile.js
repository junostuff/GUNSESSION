"use strict";
/* Mobile Ansicht: Das Hauptmenü (nav.main) wird auf schmalen Bildschirmen als Dropdown hinter einer Schaltfläche gezeigt. */
(function () {
  function sync() {
    const nav = document.querySelector("nav.main");
    if (!nav) return;
    let btn = nav.previousElementSibling;
    if (!btn || !btn.classList.contains("navtoggle")) {
      btn = document.createElement("button");
      btn.type = "button";
      btn.className = "navtoggle";
      btn.setAttribute("aria-expanded", "false");
      btn.addEventListener("click", () => {
        const open = nav.classList.toggle("open");
        btn.setAttribute("aria-expanded", open ? "true" : "false");
      });
      nav.addEventListener("click", (e) => {
        if (e.target.closest && e.target.closest("a")) {
          nav.classList.remove("open");
          btn.setAttribute("aria-expanded", "false");
        }
      });
      nav.before(btn);
    }
    const a = nav.querySelector("a.active");
    const text = "Menü: " + (a ? a.textContent.trim() : "Seite wählen");
    if (btn.textContent !== text) btn.textContent = text;
  }

  let queued = false;
  function queue() {
    if (queued) return;
    queued = true;
    requestAnimationFrame(() => { queued = false; sync(); });
  }

  document.addEventListener("click", (e) => {
    const nav = document.querySelector("nav.main.open");
    if (nav && !nav.contains(e.target) && !(e.target.closest && e.target.closest(".navtoggle"))) {
      nav.classList.remove("open");
      const b = nav.previousElementSibling;
      if (b && b.classList.contains("navtoggle")) b.setAttribute("aria-expanded", "false");
    }
  });

  new MutationObserver(queue).observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ["class"] });
  queue();
})();
