(function () {
  "use strict";
  const SB = window.SB;
  if (!SB) return;
  const { api } = SB;
  const nativeFetch = window.fetch.bind(window);

  const lane = document.cookie.match(/(?:^|; )sb_gast_lane=([0-9a-f]{32})/);
  if (lane) {
    document.cookie = "sb_gast_lane=; Max-Age=0; path=/";
    sessionStorage.setItem("sb_lane", lane[1]);
    location.hash = "#/stand";
  }

  async function offerGuest(token) {
    let r;
    try {
      const res = await nativeFetch("/api/v1/gast/resolve/" + token, { credentials: "same-origin" });
      if (!res.ok) return false;
      r = await res.json();
    } catch (e) { return false; }
    if (!r || !r.host) return false;
    if (!confirm("Dieser Stand gehört zu „" + r.club + "“ (" + r.range + ", Bahn " + r.lane + "). Als Gast dort anmelden?")) return false;
    try {
      const t = await api("POST", "gast/ticket", { host: r.host, lane: token });
      location.href = t.url;
      return true;
    } catch (err) { alert(err.message); return false; }
  }

  window.fetch = async function (input, init) {
    const res = await nativeFetch(input, init);
    try {
      const url = typeof input === "string" ? input : (input && input.url) || "";
      const m = /\/api\/v1\/schiessbuch\/lanes\/by-tag\/([0-9a-f]{32})(?:\?|$)/.exec(url);
      if (m && res.status === 404 && await offerGuest(m[1])) return new Promise(() => {});
    } catch (e) { /* normale Antwort */ }
    return res;
  };
})();
