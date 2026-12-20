<?php
declare(strict_types=1);

namespace Schiessbuch;

/**
 * Einrichtung im Browser (SB_MODE=web): legt Verein und ersten Betreiber an.
 * Erlaubt nur, solange INSTALL_MODE=web, ein SETUP_TOKEN gesetzt ist und noch kein Betreiber existiert.
 */
final class Setup
{
    private const EMAIL = '/^[^@ ]+@[^@ ]+[.][^@ ]+$/';

    private static function adminExists(): bool
    {
        return (bool)Db::pdo()->query("SELECT 1 FROM users WHERE role = 'admin' LIMIT 1")->fetchColumn();
    }

    public static function needed(): bool
    {
        if (Env::get('INSTALL_MODE') !== 'web' || (Env::get('SETUP_TOKEN') ?? '') === '') {
            return false;
        }
        return !self::adminExists();
    }

    /** Entfernt das Token aus der .env, damit die Einrichtung nicht noch einmal möglich ist. */
    private static function dropToken(): void
    {
        $file = getenv('SCHIESSBUCH_ENV') ?: Env::base() . '/shared/.env';
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return;
        }
        $out = [];
        foreach ($lines as $l) {
            if (str_starts_with($l, 'SETUP_TOKEN=')) {
                continue;
            }
            if (str_starts_with($l, 'INSTALL_MODE=')) {
                $l = 'INSTALL_MODE=done';
            }
            $out[] = $l;
        }
        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, implode("\n", $out) . "\n") !== false) {
            @chmod($tmp, 0600);
            @rename($tmp, $file);
        }
    }

    public static function register(Router $r): void
    {
        $r->add('GET', '/setup/status', static fn(Request $req): array => ['needed' => Setup::needed()]);

        $r->add('POST', '/setup', static function (Request $req): never {
            $ip = $req->ip();
            if (Auth::tooMany('s:' . $ip, 10)) {
                Http::error(429, 'too_many_attempts', 'Zu viele Versuche. Bitte später erneut versuchen.');
            }
            if (!Setup::needed()) {
                Http::error(409, 'already_setup', 'Die Einrichtung ist bereits abgeschlossen.');
            }
            $token = $req->str('token', 1, 200, false);
            if (!hash_equals((string)Env::get('SETUP_TOKEN'), trim($token))) {
                Auth::hit('s:' . $ip);
                Http::error(403, 'invalid_token', 'Das Setup-Token ist falsch.');
            }
            $club = $req->str('club_name', 1, 120);
            $first = $req->str('first_name', 1, 80);
            $last = $req->str('last_name', 1, 80);
            $email = strtolower($req->str('email', 3, 254));
            if (!preg_match(Setup::EMAIL, $email)) {
                Http::error(422, 'validation_error', 'E-Mail-Adresse ungültig');
            }
            $password = $req->str('password', 12, 256, false);

            $pdo = Db::pdo();
            $pdo->beginTransaction();
            $pdo->query('SELECT pg_advisory_xact_lock(7001)');
            if (Setup::adminExists()) {
                $pdo->rollBack();
                Http::error(409, 'already_setup', 'Die Einrichtung ist bereits abgeschlossen.');
            }
            $pdo->prepare('UPDATE club_settings SET club_name = :n, updated_at = now() WHERE id = 1')->execute([':n' => $club]);
            $st = $pdo->prepare("INSERT INTO users(email, password_hash, first_name, last_name, role, status, approved_at) "
                . "VALUES (:e, :h, :f, :l, 'admin', 'active', now()) "
                . "ON CONFLICT (email) DO UPDATE SET role = 'admin', status = 'active', password_hash = EXCLUDED.password_hash, "
                . 'first_name = EXCLUDED.first_name, last_name = EXCLUDED.last_name, approved_at = now() '
                . 'RETURNING id::text AS id');
            $st->execute([':e' => $email, ':h' => password_hash($password, PASSWORD_ARGON2ID), ':f' => $first, ':l' => $last]);
            $id = (string)$st->fetchColumn();
            $pdo->commit();

            Audit::log($id, 'setup', 'system', null, ['ip' => $ip, 'club' => $club]);
            Setup::dropToken();
            Http::json(200, ['ok' => true]);
        });
    }

    public static function page(): never
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo <<<'HTML'
<!doctype html>
<html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Schießbuch einrichten</title><link rel="stylesheet" href="/app.css"></head>
<body><div class="auth"><h1>Schießbuch einrichten</h1>
<div class="card"><p id="info" class="muted">Lege den Verein und das Betreiber-Konto an. Das Setup-Token steht in /root/credentials.txt.</p>
<form id="f" hidden>
<label for="token">Setup-Token</label><input id="token" required autocomplete="off">
<label for="club">Vereinsname</label><input id="club" required maxlength="120">
<label for="fn">Vorname</label><input id="fn" required maxlength="80" autocomplete="given-name">
<label for="ln">Nachname</label><input id="ln" required maxlength="80" autocomplete="family-name">
<label for="em">E-Mail</label><input id="em" type="email" required autocomplete="username">
<label for="pw">Passwort (mindestens 12 Zeichen)</label><input id="pw" type="password" required minlength="12" autocomplete="new-password">
<label for="pw2">Passwort wiederholen</label><input id="pw2" type="password" required minlength="12" autocomplete="new-password">
<div id="out"></div>
<button type="submit">Einrichten</button></form></div></div>
<script>
(function () {
  var $ = function (i) { return document.getElementById(i); };
  function call(m, p, b) {
    return fetch('/api/v1/' + p, {
      method: m, credentials: 'same-origin',
      headers: { 'X-SB-CSRF': '1', 'Content-Type': 'application/json' },
      body: b ? JSON.stringify(b) : undefined
    }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (d) {
        if (!r.ok) { throw new Error(d && d.error ? d.error.message : 'Fehler ' + r.status); }
        return d;
      });
    });
  }
  function show(t, ok) { $('out').className = 'msg ' + (ok ? 'ok' : 'err'); $('out').textContent = t; }
  call('GET', 'setup/status').then(function (s) {
    if (s.needed) { $('f').hidden = false; }
    else { $('info').textContent = 'Die Einrichtung ist bereits abgeschlossen. Melde dich auf der Startseite an.'; }
  }).catch(function (e) { $('info').textContent = e.message; });
  $('f').addEventListener('submit', function (e) {
    e.preventDefault();
    if ($('pw').value !== $('pw2').value) { show('Die Passwörter stimmen nicht überein.', false); return; }
    var b = $('f').querySelector('button'); b.disabled = true;
    call('POST', 'setup', {
      token: $('token').value.trim(), club_name: $('club').value, first_name: $('fn').value,
      last_name: $('ln').value, email: $('em').value, password: $('pw').value
    }).then(function () {
      $('f').hidden = true;
      $('info').innerHTML = 'Fertig! Der Verein ist eingerichtet. <a href="/">Zur Anmeldung</a>';
    }).catch(function (err) { show(err.message, false); b.disabled = false; });
  });
})();
</script></body></html>
HTML;
        exit;
    }
}
