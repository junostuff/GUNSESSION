"use strict";
/* Update-Kanal wählen: Betreiber für Kern und Betreiber-Module, Verein für die eigenen Module. */
(function () {
  const NAMES = { beta: "Beta - neueste Entwicklung, nur zum Testen", rc: "Release Candidate - fertig, im Praxistest", approved: "Approved - freigegeben, für den Echtbetrieb" };

  async function channelCard(c) {
    const { h, api, msgBox } = window.SB;
    const out = h("div", {});
    let info;
    try { info = await api("GET", "system/repo/channel"); } catch (e) { return null; }
    const club = info.scope === "club";
    const sel = h("select", { id: "update_channel" },
      ...info.channels.map((k) => h("option", Object.assign({ value: k }, k === info.channel ? { selected: true } : {}), NAMES[k] || k)));
    const save = async () => {
      try {
        await api("PUT", "system/repo/channel", { channel: sel.value });
        if (typeof window.viewSystem === "function") await window.viewSystem(c);
      } catch (err) {
        out.replaceChildren(msgBox(err.message, false));
      }
    };
    return h("div", { class: "card" },
      h("h2", {}, "Update-Kanal"),
      h("p", { class: "muted" }, club
        ? "Der Kanal gilt für die Module dieses Vereins. Standard ist der Kanal des Betreibers. Kern-Updates macht der Betreiber."
        : "Der Kanal gilt für das Kern-Update und die Module des Betreiber-Bereichs. Die Vereine wählen für ihre Module selbst."),
      h("label", { for: "update_channel" }, "Kanal"), sel, out,
      h("div", { class: "btnrow" }, h("button", { type: "button", onclick: save }, "Kanal speichern")));
  }

  document.addEventListener("DOMContentLoaded", () => {
    const orig = window.viewSystem;
    if (typeof orig !== "function" || !window.SB) return;
    window.viewSystem = async function (c) {
      await orig(c);
      const card = await channelCard(c);
      if (card) c.append(card);
    };
  });
})();
