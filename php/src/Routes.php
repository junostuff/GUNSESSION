<?php
declare(strict_types=1);

namespace Schiessbuch;

final class CoreRoutes
{
    private const EMAIL = '/^[^@ ]+@[^@ ]+[.][^@ ]+$/';

    public static function register(Router $r): void
    {
        self::auth($r);
        self::users($r);
        self::club($r);
    }

    private static function uuid(string $s): string
    {
        return preg_match('/^[0-9a-f-]{36}$/', $s) ? $s : Http::error(404, 'not_found', 'Nicht gefunden');
    }

    private static function publicUser(array $u): array
    {
        return [
            'id' => $u['id'],
            'email' => $u['email'],
            'first_name' => $u['first_name'],
            'last_name' => $u['last_name'],
            'member_no' => $u['member_no'],
            'role' => $u['role'],
            'status' => $u['status'],
        ];
    }

    private static function auth(Router $r): void
    {
        $r->add('POST', '/auth/login', static function (Request $req): array {
            $email = strtolower($req->str('email', 1, 254));
            $password = $req->str('password', 1, 256, false);
            $client = $req->optStr('client_type', 10) ?? 'web';
            if (!in_array($client, ['web', 'app'], true)) {
                Http::error(422, 'validation_error', 'client_type muss web oder app sein');
            }
            $device = $req->optStr('device_name', 80) ?? ($client === 'web' ? 'Browser' : 'App');
            $ip = $req->ip();
            if (Auth::tooMany('e:' . $email, 5) || Auth::tooMany('i:' . $ip, 30)) {
                Http::error(429, 'too_many_attempts', 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.');
            }
            $st = Db::pdo()->prepare('SELECT id::text AS id, password_hash, status::text AS status, totp_enabled, totp_secret '
                . 'FROM users WHERE email = :e');
            $st->execute([':e' => $email]);
            $u = $st->fetch() ?: null;
            $hash = $u['password_hash'] ?? password_hash('dummy-password-for-timing', PASSWORD_ARGON2ID);
            $ok = password_verify($password, $hash);
            if ($u === null || !$ok) {
                Auth::hit('e:' . $email);
                Auth::hit('i:' . $ip);
                Audit::log(null, 'login_failed', 'user', null, ['email' => $email, 'ip' => $ip]);
                Http::error(401, 'invalid_credentials', 'E-Mail oder Passwort falsch');
            }
            if ($u['status'] === 'pending') {
                Http::error(403, 'account_pending', 'Dein Konto wartet noch auf Freigabe durch den Verein.');
            }
            if ($u['status'] !== 'active') {
                Http::error(403, 'account_disabled', 'Dein Konto ist gesperrt.');
            }
            if ($u['totp_enabled'] === true || $u['totp_enabled'] === 't') {
                $code = $req->optStr('totp', 10);
                if ($code === null) {
                    Http::error(401, 'totp_required', 'Code der Authenticator-App erforderlich');
                }
                if (!Totp::verify((string)$u['totp_secret'], $code)) {
                    Auth::hit('e:' . $email);
                    Auth::hit('i:' . $ip);
                    Audit::log($u['id'], 'login_failed_totp', 'user', $u['id'], ['ip' => $ip]);
                    Http::error(401, 'totp_invalid', 'Code falsch');
                }
            }
            $s = Auth::issue($u['id'], $device, $client);
            Audit::log($u['id'], 'login', 'user', $u['id'], ['ip' => $ip, 'client' => $client]);
            $user = self::publicUser((array)Auth::userById($u['id']));
            if ($client === 'web') {
                Auth::setCookies($s['access'], $s['refresh']);
                return ['user' => $user, 'tokens' => null];
            }
            return ['user' => $user, 'tokens' => [
                'access_token' => $s['access'],
                'refresh_token' => $s['refresh'],
                'expires_in' => Auth::ACCESS_TTL,
            ]];
        });

        $r->add('POST', '/auth/refresh', static function (Request $req): array {
            $tok = $req->json()['refresh_token'] ?? ($_COOKIE['sb_refresh'] ?? null);
            if (!is_string($tok) || !preg_match('/^[0-9a-f]{64}$/', $tok)) {
                Http::error(401, 'unauthorized', 'Sitzung ungültig');
            }
            $s = Auth::refresh($tok);
            if ($s['client_type'] === 'web') {
                Auth::setCookies($s['access'], $s['refresh']);
                return ['expires_in' => Auth::ACCESS_TTL];
            }
            return ['access_token' => $s['access'], 'refresh_token' => $s['refresh'], 'expires_in' => Auth::ACCESS_TTL];
        });

        $r->add('POST', '/auth/logout', static function (Request $req): ?array {
            Auth::logout();
            return null;
        });

        $r->add('POST', '/auth/register', static function (Request $req): never {
            $ip = $req->ip();
            if (Auth::tooMany('r:' . $ip, 10)) {
                Http::error(429, 'too_many_attempts', 'Zu viele Anfragen. Bitte später erneut versuchen.');
            }
            Auth::hit('r:' . $ip);
            $email = strtolower($req->str('email', 3, 254));
            if (!preg_match(CoreRoutes::EMAIL, $email)) {
                Http::error(422, 'validation_error', 'E-Mail-Adresse ungültig');
            }
            $password = $req->str('password', 12, 256, false);
            $first = $req->str('first_name', 1, 80);
            $last = $req->str('last_name', 1, 80);
            $no = $req->optStr('member_no', 40);
            $st = Db::pdo()->prepare('INSERT INTO users(email, password_hash, first_name, last_name, member_no) '
                . 'VALUES (:e, :h, :f, :l, :m) ON CONFLICT (email) DO NOTHING RETURNING id::text AS id');
            $st->execute([':e' => $email, ':h' => password_hash($password, PASSWORD_ARGON2ID), ':f' => $first, ':l' => $last, ':m' => $no]);
            $row = $st->fetch();
            if (!$row) {
                Http::error(409, 'email_taken', 'Diese E-Mail-Adresse ist bereits registriert.');
            }
            Audit::log($row['id'], 'register', 'user', $row['id'], ['ip' => $ip]);
            Http::json(201, ['ok' => true, 'message' => 'Registrierung eingegangen. Der Verein schaltet dein Konto frei.']);
        });

        $r->add('GET', '/auth/me', static fn(Request $req): array => self::publicUser((array)$req->user), 'user');

        $r->add('POST', '/auth/me/password', static function (Request $req): ?array {
            $current = $req->str('current', 1, 256, false);
            $new = $req->str('new', 12, 256, false);
            $pdo = Db::pdo();
            $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = CAST(:u AS uuid)');
            $st->execute([':u' => $req->user['id']]);
            if (!password_verify($current, (string)$st->fetchColumn())) {
                Http::error(400, 'wrong_password', 'Das aktuelle Passwort ist falsch.');
            }
            $pdo->prepare('UPDATE users SET password_hash = :h WHERE id = CAST(:u AS uuid)')
                ->execute([':h' => password_hash($new, PASSWORD_ARGON2ID), ':u' => $req->user['id']]);
            $pdo->prepare('UPDATE auth_devices SET revoked_at = now() WHERE user_id = CAST(:u AS uuid) '
                . 'AND id <> CAST(:d AS uuid) AND revoked_at IS NULL')
                ->execute([':u' => $req->user['id'], ':d' => $req->deviceId]);
            Audit::log($req->user['id'], 'password_change', 'user', $req->user['id']);
            return null;
        }, 'user');

        $r->add('GET', '/auth/devices', static function (Request $req): array {
            $st = Db::pdo()->prepare('SELECT id::text AS id, name, client_type, last_used_at FROM auth_devices '
                . 'WHERE user_id = CAST(:u AS uuid) AND revoked_at IS NULL ORDER BY last_used_at DESC');
            $st->execute([':u' => $req->user['id']]);
            return array_map(static fn(array $d): array => [
                'id' => $d['id'],
                'name' => $d['name'],
                'client_type' => $d['client_type'],
                'last_used_at' => gmdate('c', (int)strtotime((string)$d['last_used_at'])),
                'current' => $d['id'] === $req->deviceId,
            ], $st->fetchAll());
        }, 'user');

        $r->add('DELETE', '/auth/devices/{id}', static function (Request $req, array $p): ?array {
            $id = self::uuid($p['id']);
            $st = Db::pdo()->prepare('UPDATE auth_devices SET revoked_at = now() WHERE id = CAST(:i AS uuid) '
                . 'AND user_id = CAST(:u AS uuid) AND revoked_at IS NULL RETURNING id');
            $st->execute([':i' => $id, ':u' => $req->user['id']]);
            if (!$st->fetch()) {
                Http::error(404, 'not_found', 'Gerät nicht gefunden');
            }
            if ($id === $req->deviceId) {
                Auth::clearCookies();
            }
            return null;
        }, 'user');
    }

    private static function transition(Request $req, string $id, string $new, array $from, string $action): ?array
    {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT role::text AS role, status::text AS status FROM users WHERE id = CAST(:i AS uuid) FOR UPDATE');
        $st->execute([':i' => $id]);
        $row = $st->fetch();
        if (!$row) {
            Http::error(404, 'not_found', 'Benutzer nicht gefunden');
        }
        if ($req->user['role'] !== 'admin' && $row['role'] !== 'shooter') {
            Http::error(403, 'forbidden', 'Keine Berechtigung für dieses Konto');
        }
        if (!in_array($row['status'], $from, true)) {
            Http::error(409, 'conflict', 'Aktion im aktuellen Status nicht möglich');
        }
        if ($new === 'disabled' && $id === $req->user['id']) {
            Http::error(400, 'invalid_request', 'Das eigene Konto kann nicht gesperrt werden.');
        }
        if ($new === 'active' && $row['status'] === 'pending') {
            $pdo->prepare("UPDATE users SET status = 'active', approved_by = CAST(:a AS uuid), approved_at = now() "
                . 'WHERE id = CAST(:i AS uuid)')->execute([':a' => $req->user['id'], ':i' => $id]);
        } else {
            $pdo->prepare('UPDATE users SET status = CAST(:s AS user_status) WHERE id = CAST(:i AS uuid)')
                ->execute([':s' => $new, ':i' => $id]);
        }
        if ($new === 'disabled') {
            $pdo->prepare('UPDATE auth_devices SET revoked_at = now() WHERE user_id = CAST(:i AS uuid) AND revoked_at IS NULL')
                ->execute([':i' => $id]);
        }
        $pdo->commit();
        Audit::log($req->user['id'], $action, 'user', $id);
        return null;
    }

    private static function users(Router $r): void
    {
        $r->add('GET', '/users', static function (Request $req): array {
            $sql = 'SELECT id::text AS id, email, first_name, last_name, member_no, role::text AS role, '
                . 'status::text AS status, created_at FROM users WHERE true';
            $p = [];
            $q = trim((string)($req->query['q'] ?? ''));
            if ($q !== '') {
                $sql .= " AND ((first_name || ' ' || last_name) ILIKE :q1 OR email ILIKE :q2 OR member_no ILIKE :q3)";
                $like = '%' . $q . '%';
                $p[':q1'] = $like;
                $p[':q2'] = $like;
                $p[':q3'] = $like;
            }
            $status = (string)($req->query['status'] ?? '');
            if (in_array($status, ['pending', 'active', 'disabled'], true)) {
                $sql .= ' AND status = CAST(:s AS user_status)';
                $p[':s'] = $status;
            }
            $sql .= " ORDER BY (status = 'pending') DESC, last_name, first_name LIMIT 500";
            $st = Db::pdo()->prepare($sql);
            $st->execute($p);
            return array_map(static fn(array $u): array => self::publicUser($u) + [
                'created_at' => gmdate('c', (int)strtotime((string)$u['created_at'])),
            ], $st->fetchAll());
        }, 'staff');

        $r->add('POST', '/users/{id}/approve', static fn(Request $req, array $p): ?array =>
            self::transition($req, self::uuid($p['id']), 'active', ['pending'], 'user_approve'), 'staff');
        $r->add('POST', '/users/{id}/disable', static fn(Request $req, array $p): ?array =>
            self::transition($req, self::uuid($p['id']), 'disabled', ['pending', 'active'], 'user_disable'), 'staff');
        $r->add('POST', '/users/{id}/enable', static fn(Request $req, array $p): ?array =>
            self::transition($req, self::uuid($p['id']), 'active', ['disabled'], 'user_enable'), 'staff');

        $r->add('PUT', '/users/{id}/role', static function (Request $req, array $p): ?array {
            $id = self::uuid($p['id']);
            $role = $req->str('role', 1, 20);
            if (!in_array($role, ['shooter', 'range_officer', 'admin'], true)) {
                Http::error(422, 'validation_error', 'role ist ungültig');
            }
            if ($id === $req->user['id']) {
                Http::error(400, 'invalid_request', 'Die eigene Rolle kann nicht geändert werden.');
            }
            $st = Db::pdo()->prepare('UPDATE users SET role = CAST(:r AS user_role) WHERE id = CAST(:i AS uuid) RETURNING id');
            $st->execute([':r' => $role, ':i' => $id]);
            if (!$st->fetch()) {
                Http::error(404, 'not_found', 'Benutzer nicht gefunden');
            }
            Audit::log($req->user['id'], 'user_role', 'user', $id, ['role' => $role]);
            return null;
        }, 'admin');
    }

    private static function club(Router $r): void
    {
        $r->add('GET', '/club/public', static function (Request $req): array {
            $row = Db::pdo()->query('SELECT club_name, (logo_path IS NOT NULL) AS has_logo FROM club_settings WHERE id = 1')->fetch();
            return ['club_name' => $row['club_name'], 'has_logo' => $row['has_logo'] === true || $row['has_logo'] === 't'];
        });

        $r->add('GET', '/club/settings', static function (Request $req): array {
            $row = Db::pdo()->query('SELECT club_name, address, checkin_dedupe_minutes, auto_confirm FROM club_settings WHERE id = 1')->fetch();
            return [
                'club_name' => $row['club_name'],
                'address' => $row['address'],
                'checkin_dedupe_minutes' => (int)$row['checkin_dedupe_minutes'],
                'auto_confirm' => $row['auto_confirm'] === true || $row['auto_confirm'] === 't',
            ];
        }, 'staff');

        $r->add('PUT', '/club/settings', static function (Request $req): ?array {
            $name = $req->str('club_name', 1, 120);
            $address = $req->optStr('address', 300);
            $j = $req->json();
            $dedupe = $j['checkin_dedupe_minutes'] ?? null;
            if ($dedupe !== null && (!is_int($dedupe) || $dedupe < 0 || $dedupe > 1440)) {
                Http::error(422, 'validation_error', 'checkin_dedupe_minutes: 0 bis 1440');
            }
            $auto = $j['auto_confirm'] ?? null;
            if ($auto !== null && !is_bool($auto)) {
                Http::error(422, 'validation_error', 'auto_confirm muss true oder false sein');
            }
            Db::pdo()->prepare('UPDATE club_settings SET club_name = :n, address = :a, '
                . 'checkin_dedupe_minutes = COALESCE(CAST(:d AS integer), checkin_dedupe_minutes), '
                . 'auto_confirm = COALESCE(CAST(:c AS boolean), auto_confirm), updated_at = now() WHERE id = 1')
                ->execute([':n' => $name, ':a' => $address, ':d' => $dedupe, ':c' => $auto === null ? null : ($auto ? 'true' : 'false')]);
            Audit::log($req->user['id'], 'club_update', 'club_settings', '1', ['club_name' => $name]);
            return null;
        }, 'admin');
    }
}

final class SystemRoutes
{
    private static function view(array $j): array
    {
        return array_intersect_key(
            $j,
            array_flip(['id', 'kind', 'target_version', 'state', 'message', 'started_at', 'finished_at'])
        );
    }

    private static function afterResponse(callable $fn): void
    {
        ignore_user_abort(true);
        set_time_limit(900);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        $fn();
    }

    public static function register(Router $r): void
    {
        $r->add('GET', '/system/info', static function (Request $req): array {
            $u = new Updater();
            return [
                'version' => $u->currentVersion(),
                'php_version' => PHP_VERSION,
                'db_version' => (string)Db::pdo()->query('SHOW server_version')->fetchColumn(),
                'modules' => Modules::all(),
                'last_update_at' => $u->lastUpdate(),
            ];
        }, 'admin');

        $r->add('POST', '/system/updates', static function (Request $req): never {
            $u = new Updater();
            $job = $u->prepare('core', $req->user['id']);
            Audit::log($req->user['id'], 'update_upload', 'system', $job['id'], ['version' => $job['target_version']]);
            Http::send(202, self::view($job));
            self::afterResponse(static fn() => $u->apply($job['id']));
            exit;
        }, 'admin');

        $r->add('GET', '/system/updates/{id}', static function (Request $req, array $p): array {
            $job = (new Updater())->load($p['id']);
            return $job === null ? Http::error(404, 'not_found', 'Update nicht gefunden') : self::view($job);
        }, 'admin');

        $r->add('POST', '/system/updates/{id}/rollback', static function (Request $req, array $p): never {
            $new = (new Updater())->rollback($p['id'], $req->user['id']);
            Http::json(202, self::view($new));
        }, 'admin');

        $r->add('GET', '/system/modules', static fn(Request $req): array => Modules::all(), 'admin');

        $r->add('POST', '/system/modules', static function (Request $req): never {
            $u = new Updater();
            $job = $u->prepare('module', $req->user['id']);
            Audit::log($req->user['id'], 'module_upload', 'system', $job['id'], ['module' => $job['module'], 'version' => $job['target_version']]);
            Http::send(202, self::view($job));
            self::afterResponse(static fn() => Modules::apply($u, $job['id']));
            exit;
        }, 'admin');

        $r->add('PUT', '/system/modules/{key}', static function (Request $req, array $p): array {
            $enabled = $req->json()['enabled'] ?? null;
            if (!is_bool($enabled)) {
                Http::error(422, 'validation_error', 'enabled muss true oder false sein');
            }
            $mod = Modules::setEnabled($p['key'], $enabled);
            Audit::log($req->user['id'], $enabled ? 'module_enable' : 'module_disable', 'module', $p['key']);
            return $mod;
        }, 'admin');

        $r->add('DELETE', '/system/modules/{key}', static function (Request $req, array $p): ?array {
            Modules::remove($p['key']);
            Audit::log($req->user['id'], 'module_remove', 'module', $p['key']);
            return null;
        }, 'admin');
    }
}
