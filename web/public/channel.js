"use strict";
/* Update-Kanal und Zweigwahl. Betreiber: Kern aus beta, rc oder approved installieren (auch Downgrade). Verein: Kanal für die eigenen Module. */
(function () {
  const NAMES = { beta: "Beta - neueste Entwicklung, nur zum Testen", rc: "Release Candidate - fertig, im Praxistest", approved: "Approved - freigegeben, für den Echtbetrieb" };
  const STEPS = { verified: "Vorbereitet", backup: "Datenbank-Backup", applying: "Dateien werden entpackt", migrating: "Datenbank wird migriert", health_check: "Funktionsprüfung" };
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

  function options(h, info) {
    return info.channels.map((k) => h("option", Object.assign({ value: k }, k === info.channel ? { selected: true } : {}), NAMES[k] || k));
  }

  function settingsCard(c, info) {
    const { h, api, msgBox } = window.SB;
    const out = h("div", {});
    const club = info.scope === "club";
    const sel = h("select", { id: "update_channel" }, ...options(h, info));
    const save = async () => {
      try {
        await api("PUT", "system/repo/channel", { channel: sel.value });
        if (typeof window.viewSystem === "function") await window.viewSystem(c);
      } catch (err) {
        out.replaceChildren(msgBox(err.message, false));
      }
    };
    return h("div", { class: "card" },
      h("h2", {}, club ? "Update-Kanal" : "Standard-Kanal"),
      h("p", { class: "muted" }, club
        ? "Der Kanal gilt für die Module dieses Vereins. Standard ist der Kanal des Betreibers. Kern-Updates macht der Betreiber."
        : "Der Kanal gilt für die Prüfung auf Updates und die Module des Betreiber-Bereichs. Den Kern aus einem anderen Zweig installierst du in der Karte darunter."),
      h("label", { for: "update_channel" }, "Kanal"), sel, out,
      h("div", { class: "btnrow" }, h("button", { type: "button", onclick: save }, "Kanal speichern")));
  }

  function branchCard(c, info) {
    const { h, api, msgBox } = window.SB;
    const sel = h("select", { id: "branch_sel" }, ...options(h, info));
    const out = h("div", {});
    const act = h("div", { class: "btnrow" });
    const say = (text, ok) => out.replaceChildren(msgBox(text, ok));

    async function watch(id) {
      for (let i = 0; i < 150; i++) {
        await sleep(2000);
        let j = null;
        try { j = await api("GET", "system/updates/" + id); } catch (e) { continue; }
        if (j.state === "done") { say(j.message || "Fertig.", true); setTimeout(() => location.reload(), 2500); return; }
        if (j.state === "failed" || j.state === "rolled_back") { say(j.message || "Fehlgeschlagen.", false); return; }
        out.replaceChildren(h("p", { class: "muted" }, (STEPS[j.state] || j.state) + (j.message ? ": " + j.message : "")));
      }
      say("Zeitüberschreitung. Den Stand siehst du im Reiter System nach dem Neuladen.", false);
    }

    async function install(dir, core) {
      const down = dir === "downgrade";
      if (down && !window.confirm("Downgrade von " + core.installed + " auf " + core.downgrade_to + ".\n\nDie Datenbank wird nicht zurückgesetzt, neuere Tabellen und Spalten bleiben bestehen. Vor dem Wechsel wird ein Backup erstellt, bei einem Fehler wird es zurückgespielt. Während des Wechsels ist die Anwendung kurz nicht erreichbar.\n\nFortfahren?")) return;
      act.replaceChildren();
      try {
        const r = await api("POST", "system/repo/core", { channel: sel.value, downgrade: down });
        out.replaceChildren(h("p", { class: "muted" }, "Wechsel gestartet ..."));
        await watch(r.id);
      } catch (err) {
        say(err.message, false);
      }
    }

    async function check() {
      act.replaceChildren();
      out.replaceChildren(h("p", { class: "muted" }, "Prüfe ..."));
      try {
        const r = await api("GET", "system/repo?channel=" + encodeURIComponent(sel.value));
        const core = r.core;
        const dir = core.direction;
        const head = "Installiert: " + core.installed + ". Im Zweig " + sel.value + ": " + core.available + ". ";
        if (dir === "upgrade") {
          say(head + "Ein Update ist verfügbar.", true);
          act.append(h("button", { type: "button", onclick: () => install(dir, core) }, "Auf " + core.target + " aktualisieren"));
        } else if (dir === "downgrade") {
          say(head + "Der Zweig ist älter als die installierte Version. Das wäre ein Downgrade.", false);
          act.append(h("button", { type: "button", class: "danger", onclick: () => install(dir, core) }, "Auf " + core.downgrade_to + " zurückstufen"));
        } else if (dir === "rebuild") {
          say(head + "Gleiche Versionsnummer, aber der Code unterscheidet sich.", true);
          act.append(h("button", { type: "button", onclick: () => install(dir, core) }, "Code aus diesem Zweig installieren"));
        } else {
          say(head + "Der Stand ist identisch, es gibt nichts zu installieren.", true);
          act.append(h("button", { type: "button", class: "secondary", onclick: async () => {
            try {
              await api("PUT", "system/repo/channel", { channel: sel.value });
              if (typeof window.viewSystem === "function") await window.viewSystem(c);
            } catch (err) { say(err.message, false); }
          } }, "Zweig als Standard übernehmen"));
        }
      } catch (err) {
        say(err.message, false);
      }
    }

    return h("div", { class: "card" },
      h("h2", {}, "Version aus Zweig installieren"),
      h("p", { class: "muted" }, "Wähle den Zweig, aus dem der Kern kommen soll, und prüfe ihn. Neuere Versionen werden als Update installiert, ältere als Downgrade nach ausdrücklicher Bestätigung. Der Zweig wird erst nach erfolgreicher Installation als Standard gespeichert."),
      h("label", { for: "branch_sel" }, "Zweig"), sel,
      h("div", { class: "btnrow" }, h("button", { type: "button", class: "secondary", onclick: check }, "Prüfen")),
      out, act);
  }

  document.addEventListener("DOMContentLoaded", () => {
    const orig = window.viewSystem;
    if (typeof orig !== "function" || !window.SB) return;
    window.viewSystem = async function (c) {
      await orig(c);
      let info;
      try { info = await window.SB.api("GET", "system/repo/channel"); } catch (e) { return; }
      c.append(settingsCard(c, info));
      if (info.scope !== "club") c.append(branchCard(c, info));
    };
  });
})();
