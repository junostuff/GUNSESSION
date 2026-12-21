<?php
declare(strict_types=1);

namespace Schiessbuch;

use PDOException;

/**
 * Gastbesuche zwischen Vereinen derselben Installation (TENANCY=multi).
 * Verein B stellt dem angemeldeten Schützen ein kurzes, einmaliges und signiertes Ticket aus.
 * Verein A löst es ein, legt ein Gastkonto an (Rolle Schütze, Zusatz im Nachnamen, kein Passwort-Login) und meldet ihn an.
 * Einträge entstehen und bleiben im Schema von Verein A. Verein verein B sieht sie nicht.
 * Ein unbekannter Tag wird über seine Kennung in den anderen Vereinen nachgeschlagen (resolve).
 */
final class GastRoutes
{
    private const TTL = 300;
    private const SLUG = '/^[a-z][a-z0-9]{1,30}$/';
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    private static function flag(mixed $v): bool
    {
        return $v === true || $v === 't';
    }

    private static function key(): string
    {
        return hash('sha256', 'gunsession-guest|' . Db::conn()['pass'], true);
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function sign(array $payload): string
    {
        $body = self::b64((string)json_encode($payload));
        return $body . '.' . self::b64(hash_hmac('sha256', $body, self::key(), true));
    }

    private static function open(string $ticket): ?array
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 2) {
            return null;
        }
        if (!hash_equals(self::b64(hash_hmac('sha256', $parts[0], self::key(), true)), $parts[1])) {
            return null;
        }
        $raw = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $p = $raw === false ? null : json_decode($raw, true);
        return is_array($p) ? $p : null;
    }

    private static function requireMulti(): array
    {
        $t = Tenancy::enabled() ? Tenancy::current() : null;
        if ($t === null) {
            Http::error(404, 'not_available', 'Gastbesuche gibt es nur, wenn mehrere Vereine auf demselben Server laufen.');
        }
        return $t;
    }

    /** Sucht einen Verein und stellt danach den Zugriff auf den aktuellen Verein wieder her. */
    private static function lookup(string $by, string $value): ?array
    {
        $prev = Tenancy::current();
        $t = Tenancy::find($by, $value);
        if ($prev !== null) {
            Tenancy::activate($prev);
        }
        return $t;
    }

    /** Alle aktiven Vereine, danach Zugriff auf den aktuellen Verein wiederherstellen. */
    private static function tenants(): array
    {
        $prev = Tenancy::current();
        $all = Tenancy::all();
        if ($prev !== null) {
            Tenancy::activate($prev);
        }
        return $all;
    }

    /** Führt eine Funktion im Schema eines anderen Vereins aus und kehrt danach zum aktuellen Verein zurück. */
    private static function inTenant(array $tenant, callable $fn): mixed
    {
        $prev = Tenancy::current();
        Tenancy::activate($tenant);
        try {
            return $fn();
        } finally {
            if ($prev !== null) {
                Tenancy::activate($prev);
            }
        }
    }

    private static function enabled(): bool
    {
        return self::flag(Db::pdo()->query('SELECT enabled FROM gs_settings WHERE id = 1')->fetchColumn());
    }

    private static function acceptsGuests(array $tenant): bool
    {
        return (bool)self::inTenant($tenant, static function (): bool {
            try {
                return self::flag(Db::pdo()->query('SELECT enabled FROM gs_settings WHERE id = 1')->fetchColumn());
            } catch (PDOException) {
                return false;
            }
        });
    }

    private static function isGuest(string $userId): bool
    {
        $st = Db::pdo()->prepare('SELECT 1 FROM gs_guests WHERE user_id = CAST(:u AS uuid)');
        $st->execute([':u' => $userId]);
        return (bool)$st->fetchColumn();
    }

    private static function page(int $code, string $message): never
    {
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Gastzugang</title><body style="font-family:sans-serif;padding:24px"><h2>Gastzugang</h2><p>'
            . htmlspecialchars($message, ENT_QUOTES) . '</p><p><a href="/">Zur Startseite</a></p></body>';
        exit;
    }

    private static function https(): bool
    {
        return ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
    }

    public static function register(Router $r): void
    {
        $r->add('GET', '/gast/status', static function (Request $req): array {
            $st = Db::pdo()->prepare('SELECT home_club FROM gs_guests WHERE user_id = CAST(:u AS uuid)');
            $st->execute([':u' => $req->user['id']]);
            $g = $st->fetch();
            return [
                'multi' => Tenancy::enabled(),
                'enabled' => self::enabled(),
                'guest' => $g ? ['home_club' => $g['home_club']] : null,
            ];
        }, 'user');

        $r->add('PUT', '/gast/settings', static function (Request $req): ?array {
            $enabled = $req->json()['enabled'] ?? null;
            if (!is_bool($enabled)) {
                Http::error(422, 'validation_error', 'enabled muss true oder false sein');
            }
            Db::pdo()->prepare('UPDATE gs_settings SET enabled = CAST(:e AS boolean), updated_at = now() WHERE id = 1')
                ->execute([':e' => $enabled ? 'true' : 'false']);
            Audit::log($req->user['id'], $enabled ? 'guests_enable' : 'guests_disable', 'gs_settings', '1');
            return null;
        }, 'admin');

        // Unbekannten Tag in den anderen Vereinen suchen, die Gäste zulassen.
        $r->add('GET', '/gast/resolve/{token}', static function (Request $req, array $p): array {
            $cur = self::requireMulti();
            $uid = (string)$req->user['id'];
            if (!preg_match('/^[0-9a-f]{32}$/', (string)$p['token'])) {
                Http::error(404, 'not_found', 'Dieses Tag ist unbekannt.');
            }
            if (self::isGuest($uid)) {
                Http::error(404, 'not_found', 'Dieses Tag ist unbekannt.');
            }
            if (Auth::tooMany('gv:' . $uid, 60)) {
                Http::error(429, 'too_many_attempts', 'Zu viele Anfragen. Bitte später erneut versuchen.');
            }
            Auth::hit('gv:' . $uid);
            $token = (string)$p['token'];
            foreach (self::tenants() as $t) {
                if ($t['slug'] === $cur['slug'] || $t['is_platform']) {
                    continue;
                }
                $hit = self::inTenant($t, static function () use ($token): ?array {
                    try {
                        $pdo = Db::pdo();
                        if (!self::flag($pdo->query('SELECT enabled FROM gs_settings WHERE id = 1')->fetchColumn())) {
                            return null;
                        }
                        $st = $pdo->prepare('SELECT l.label, r.name AS range_name FROM sb_lanes l JOIN sb_ranges r ON r.id = l.range_id '
                            . 'WHERE l.tag_token = :t AND l.active AND r.active');
                        $st->execute([':t' => $token]);
                        $row = $st->fetch();
                        if (!$row) {
                            return null;
                        }
                        $club = (string)$pdo->query('SELECT club_name FROM club_settings WHERE id = 1')->fetchColumn();
                        return ['club' => $club, 'range' => (string)$row['range_name'], 'lane' => (string)$row['label']];
                    } catch (PDOException) {
                        return null;
                    }
                });
                if ($hit !== null) {
                    return $hit + ['host' => $t['host']];
                }
            }
            Http::error(404, 'not_found', 'Dieses Tag ist unbekannt.');
        }, 'user');

        // Verein B: Ticket für den angemeldeten Schützen ausstellen.
        $r->add('POST', '/gast/ticket', static function (Request $req): array {
            $cur = self::requireMulti();
            $uid = (string)$req->user['id'];
            if (self::isGuest($uid)) {
                Http::error(403, 'forbidden', 'Als Gast kannst du dich nicht bei einem weiteren Verein anmelden.');
            }
            if (Auth::tooMany('gt:' . $uid, 20)) {
                Http::error(429, 'too_many_attempts', 'Zu viele Anfragen. Bitte später erneut versuchen.');
            }
            Auth::hit('gt:' . $uid);
            $host = (string)preg_replace('#^https?://#i', '', trim($req->str('host', 3, 253)));
            $host = Tenancy::normalizeHost(explode('/', $host)[0]);
            $target = self::lookup('host', $host);
            if ($target === null || $target['status'] !== 'active' || $target['is_platform'] || $target['slug'] === $cur['slug']
                || !self::acceptsGuests($target)) {
                Http::error(404, 'not_found', 'Dieser Verein wurde nicht gefunden oder nimmt keine Gäste an.');
            }
            $lane = $req->optStr('lane', 32);
            if ($lane !== null && !preg_match('/^[0-9a-f]{32}$/', $lane)) {
                Http::error(422, 'validation_error', 'lane ist ungültig');
            }
            $ticket = self::sign([
                'v' => 1,
                'src' => $cur['slug'],
                'uid' => $uid,
                'tgt' => $target['slug'],
                'exp' => time() + self::TTL,
                'n' => bin2hex(random_bytes(12)),
            ]);
            $url = (self::https() ? 'https' : 'http') . '://' . $target['host'] . '/api/v1/gast/redeem?t=' . $ticket
                . ($lane !== null ? '&lane=' . $lane : '');
            Audit::log($uid, 'guest_ticket', 'user', $uid, ['target' => $target['slug']]);
            return ['url' => $url, 'expires_in' => self::TTL];
        }, 'user');

        // Verein A: Ticket einlösen, Gastkonto anlegen oder aktualisieren, anmelden.
        $r->add('GET', '/gast/redeem', static function (Request $req): never {
            self::redeem($req);
        }, null);
    }

    private static function redeem(Request $req): never
    {
        $ip = $req->ip();
        if (Auth::tooMany('gr:' . $ip, 20)) {
            self::page(429, 'Zu viele Versuche. Bitte später erneut versuchen.');
        }
        Auth::hit('gr:' . $ip);
        $cur = Tenancy::enabled() ? Tenancy::current() : null;
        if ($cur === null) {
            self::page(404, 'Gastbesuche sind hier nicht verfügbar.');
        }
        $p = self::open((string)($req->query['t'] ?? ''));
        if ($p === null || ($p['v'] ?? 0) !== 1 || !is_string($p['src'] ?? null) || !is_string($p['uid'] ?? null)
            || !is_string($p['n'] ?? null) || !preg_match(self::SLUG, $p['src']) || !preg_match(self::UUID, $p['uid'])
            || !preg_match('/^[0-9a-f]{24}$/', $p['n'])) {
            self::page(400, 'Das Ticket ist ungültig.');
        }
        if (($p['tgt'] ?? '') !== $cur['slug'] || (int)($p['exp'] ?? 0) < time()) {
            self::page(400, 'Das Ticket ist abgelaufen oder gilt für einen anderen Verein.');
        }
        if (!self::enabled()) {
            self::page(403, 'Dieser Verein nimmt zurzeit keine Gäste an.');
        }
        $st = Db::pdo()->prepare('INSERT INTO gs_used(nonce) VALUES (:n) ON CONFLICT DO NOTHING RETURNING nonce');
        $st->execute([':n' => $p['n']]);
        if (!$st->fetch()) {
            self::page(400, 'Das Ticket wurde schon verwendet. Bitte ein neues anfordern.');
        }
        Db::pdo()->exec("DELETE FROM gs_used WHERE used_at < now() - interval '1 day'");

        $src = self::lookup('slug', $p['src']);
        if ($src === null || $src['status'] !== 'active' || $src['slug'] === $cur['slug']) {
            self::page(400, 'Der Heimatverein wurde nicht gefunden.');
        }
        $home = self::inTenant($src, static function () use ($p): ?array {
            $pdo = Db::pdo();
            $q = $pdo->prepare("SELECT first_name, last_name, member_no FROM users WHERE id = CAST(:u AS uuid) AND status = 'active'");
            $q->execute([':u' => $p['uid']]);
            $u = $q->fetch();
            if (!$u) {
                return null;
            }
            $u['club'] = (string)$pdo->query('SELECT club_name FROM club_settings WHERE id = 1')->fetchColumn();
            return $u;
        });
        if ($home === null) {
            self::page(403, 'Dein Konto beim Heimatverein ist nicht aktiv.');
        }

        $first = (string)$home['first_name'];
        $last = $home['last_name'] . ' (Gast, ' . $home['club'] . ')';
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT g.user_id::text AS user_id, u.status::text AS status FROM gs_guests g JOIN users u ON u.id = g.user_id '
            . 'WHERE g.home_slug = :s AND g.home_user_id = CAST(:h AS uuid) FOR UPDATE OF g');
        $q->execute([':s' => $p['src'], ':h' => $p['uid']]);
        $row = $q->fetch();
        if ($row) {
            if ($row['status'] !== 'active') {
                $pdo->rollBack();
                self::page(403, 'Dein Gastzugang bei diesem Verein ist gesperrt.');
            }
            $uid = (string)$row['user_id'];
            $pdo->prepare('UPDATE users SET first_name = :f, last_name = :l, member_no = :m WHERE id = CAST(:u AS uuid)')
                ->execute([':f' => $first, ':l' => $last, ':m' => $home['member_no'], ':u' => $uid]);
            $pdo->prepare('UPDATE gs_guests SET home_club = :c, last_login_at = now() WHERE user_id = CAST(:u AS uuid)')
                ->execute([':c' => $home['club'], ':u' => $uid]);
        } else {
            $ins = $pdo->prepare('INSERT INTO users(email, password_hash, first_name, last_name, member_no, role, status, approved_at) '
                . "VALUES (:e, :h, :f, :l, :m, 'shooter', 'active', now()) RETURNING id::text AS id");
            $ins->execute([
                ':e' => 'gast.' . bin2hex(random_bytes(8)) . '@guest.invalid',
                ':h' => password_hash(bin2hex(random_bytes(32)), PASSWORD_ARGON2ID),
                ':f' => $first, ':l' => $last, ':m' => $home['member_no'],
            ]);
            $uid = (string)$ins->fetchColumn();
            $pdo->prepare('INSERT INTO gs_guests(user_id, home_slug, home_user_id, home_club, last_login_at) '
                . 'VALUES (CAST(:u AS uuid), :s, CAST(:h AS uuid), :c, now())')
                ->execute([':u' => $uid, ':s' => $p['src'], ':h' => $p['uid'], ':c' => $home['club']]);
        }
        $pdo->commit();

        $s = Auth::issue($uid, 'Gast-Anmeldung', 'web');
        Auth::setCookies($s['access'], $s['refresh']);
        Audit::log($uid, 'guest_login', 'user', $uid, ['home' => $p['src']]);

        $lane = (string)($req->query['lane'] ?? '');
        if (preg_match('/^[0-9a-f]{32}$/', $lane)) {
            setcookie('sb_gast_lane', $lane, [
                'expires' => time() + 600, 'path' => '/', 'secure' => self::https(), 'httponly' => false, 'samesite' => 'Lax']);
        }
        header('Location: /', true, 302);
        exit;
    }
}
