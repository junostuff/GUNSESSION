<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\Book;

use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Http;
use Schiessbuch\Request;
use Schiessbuch\ScopedRouter;

/** Nur lesende Standanzeige für den Gastraum. Zeigt je Bahn nur frei, belegt oder gesperrt, keine Namen. Erreichbar über einen geheimen Link oder, wenn freigegeben, offen unter /display/public/page. */
final class Display
{
    private const PAGE = <<<'HTML'
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Standübersicht</title>
<style>
:root{--s:40px}
html,body{margin:0;height:100%;overflow:hidden;background:#10161c;color:#fff;font-family:system-ui,Segoe UI,Roboto,sans-serif}
body{display:flex;flex-direction:column;padding:1.5vmin;box-sizing:border-box}
header{font-size:3.5vmin;font-weight:700;margin-bottom:1vmin}
#c{flex:1;min-height:0;display:flex;flex-wrap:wrap;align-content:flex-start;gap:calc(var(--s)*.5) calc(var(--s)*.8);overflow:hidden}
section{display:flex;flex-direction:column;max-width:100%}
h2{margin:0 0 calc(var(--s)*.25);font-size:calc(var(--s)*.7);font-weight:600}
.g{display:flex;flex-wrap:wrap;gap:calc(var(--s)*.25)}
.t{min-width:calc(var(--s)*3);padding:calc(var(--s)*.4) calc(var(--s)*.5);border-radius:calc(var(--s)*.25);text-align:center;box-sizing:border-box}
.t b{display:block;font-size:calc(var(--s)*.9)}
.t span{font-size:calc(var(--s)*.55)}
.free{background:#1e7d3a}
.busy{background:#b3261e}
.blocked{background:#6b6f76}
footer{display:flex;flex-wrap:wrap;gap:3vmin;font-size:2.2vmin;margin-top:.8vmin;opacity:.9}
#e{color:#ffb74d}
</style>
</head>
<body>
<header>Standübersicht</header>
<div id="c"></div>
<footer><span id="u"></span><span id="e"></span></footer>
<script>
(function () {
  var url = location.pathname.replace(/\/page$/, "");
  var T = { free: "Frei", busy: "In Benutzung", blocked: "Gesperrt" };
  var root = document.documentElement;
  var c = document.getElementById("c"), e = document.getElementById("e"), u = document.getElementById("u");
  function el(t, cl, tx) { var n = document.createElement(t); if (cl) n.className = cl; if (tx !== undefined) n.textContent = tx; return n; }
  function fit() {
    var lo = 8, hi = Math.max(16, Math.min(window.innerWidth, window.innerHeight) / 12), i, m;
    for (i = 0; i < 14; i++) {
      m = (lo + hi) / 2;
      root.style.setProperty("--s", m + "px");
      if (c.scrollHeight <= c.clientHeight + 1 && c.scrollWidth <= c.clientWidth + 1) lo = m; else hi = m;
    }
    root.style.setProperty("--s", lo + "px");
  }
  function draw(d) {
    var f = document.createDocumentFragment();
    d.ranges.forEach(function (r) {
      var s = el("section"); s.appendChild(el("h2", "", r.name));
      var g = el("div", "g");
      r.lanes.forEach(function (l) {
        var t = el("div", "t " + l.state);
        t.appendChild(el("b", "", "Bahn " + l.label));
        t.appendChild(el("span", "", T[l.state] || ""));
        g.appendChild(t);
      });
      s.appendChild(g); f.appendChild(s);
    });
    if (!d.ranges.length) f.appendChild(el("p", "", "Keine Bahnen eingerichtet."));
    c.replaceChildren(f);
    fit();
  }
  function load() {
    fetch(url, { cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (d) {
        draw(d); e.textContent = "";
        var n = new Date();
        u.textContent = "Stand " + n.toLocaleTimeString("de-DE", { hour: "2-digit", minute: "2-digit" }) + " Uhr";
      })
      .catch(function () { e.textContent = "Verbindung unterbrochen, Anzeige evtl. veraltet"; });
  }
  var rt;
  window.addEventListener("resize", function () { clearTimeout(rt); rt = setTimeout(fit, 150); });
  load();
  setInterval(load, 10000);
  setInterval(function () {
    fetch(location.href, { cache: "no-store" }).then(function (r) { if (r.ok) location.reload(); }).catch(function () {});
  }, 60000);
})();
</script>
</body>
</html>
HTML;

    private static function flag(mixed $v): bool
    {
        return $v === true || $v === 't';
    }

    private static function check(string $t): void
    {
        $row = Db::pdo()->query('SELECT token, public FROM sb_display WHERE id = 1')->fetch();
        if (!$row) {
            Http::error(404, 'not_found', 'Anzeige nicht gefunden');
        }
        if ($t === 'public' && self::flag($row['public'])) {
            return;
        }
        if (!preg_match('/^[0-9a-f]{32}$/', $t) || !hash_equals((string)$row['token'], $t)) {
            Http::error(404, 'not_found', 'Anzeige nicht gefunden');
        }
    }

    public static function register(ScopedRouter $r): void
    {
        $r->add('GET', '/display/{token}', static function (Request $req, array $p): array {
            self::check($p['token']);
            $pdo = Db::pdo();
            $pdo->exec("UPDATE sb_occupancy SET ended_at = started_at + interval '12 hours' "
                . "WHERE ended_at IS NULL AND started_at < now() - interval '12 hours'");
            $rows = $pdo->query('SELECT r.id::text AS rid, r.name, l.label, '
                . "CASE WHEN l.blocked THEN 'blocked' WHEN o.id IS NOT NULL THEN 'busy' ELSE 'free' END AS state "
                . 'FROM sb_ranges r JOIN sb_lanes l ON l.range_id = r.id '
                . 'LEFT JOIN sb_occupancy o ON o.lane_id = l.id AND o.ended_at IS NULL '
                . 'WHERE r.active AND l.active ORDER BY r.sort_order, r.name, length(l.label), l.label')->fetchAll();
            $out = [];
            foreach ($rows as $row) {
                $out[$row['rid']]['name'] = $row['name'];
                $out[$row['rid']]['lanes'][] = ['label' => $row['label'], 'state' => $row['state']];
            }
            header('Cache-Control: no-store');
            return ['ranges' => array_values($out)];
        }, null);

        $r->add('GET', '/display/{token}/page', static function (Request $req, array $p): never {
            self::check($p['token']);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
            header('Referrer-Policy: no-referrer');
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'");
            echo self::PAGE;
            exit;
        }, null);

        $r->add('GET', '/display-link', static function (Request $req): array {
            $row = Db::pdo()->query('SELECT token, public FROM sb_display WHERE id = 1')->fetch();
            return ['token' => $row ? $row['token'] : null, 'public' => $row ? self::flag($row['public']) : false];
        }, 'admin');

        $r->add('POST', '/display-link', static function (Request $req): array {
            $st = Db::pdo()->prepare('INSERT INTO sb_display(id, token) VALUES (1, :t) '
                . 'ON CONFLICT (id) DO UPDATE SET token = EXCLUDED.token RETURNING token, public');
            $st->execute([':t' => bin2hex(random_bytes(16))]);
            $row = $st->fetch();
            Audit::log($req->user['id'], 'display_link_reset', 'sb_display', '1');
            return ['token' => $row['token'], 'public' => self::flag($row['public'])];
        }, 'admin');

        $r->add('PUT', '/display-link', static function (Request $req): ?array {
            $v = $req->json()['public'] ?? null;
            if (!is_bool($v)) {
                Http::error(422, 'validation_error', 'public muss true oder false sein');
            }
            $st = Db::pdo()->prepare('UPDATE sb_display SET public = CAST(:p AS boolean) WHERE id = 1 RETURNING id');
            $st->execute([':p' => $v ? 'true' : 'false']);
            if (!$st->fetch()) {
                Http::error(404, 'not_found', 'Die Anzeige ist ausgeschaltet. Bitte zuerst einschalten.');
            }
            Audit::log($req->user['id'], $v ? 'display_public_on' : 'display_public_off', 'sb_display', '1');
            return null;
        }, 'admin');

        $r->add('DELETE', '/display-link', static function (Request $req): ?array {
            Db::pdo()->exec('DELETE FROM sb_display WHERE id = 1');
            Audit::log($req->user['id'], 'display_link_off', 'sb_display', '1');
            return null;
        }, 'admin');
    }
}
