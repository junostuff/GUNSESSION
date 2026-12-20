<?php
declare(strict_types=1);

namespace Schiessbuch;

final class Totp
{
    public static function verify(string $secretBase32, string $code, int $window = 1): bool
    {
        if (!preg_match('/^[0-9]{6}$/', $code)) {
            return false;
        }
        $key = self::base32($secretBase32);
        if ($key === '') {
            return false;
        }
        $t = intdiv(time(), 30);
        for ($i = -$window; $i <= $window; $i++) {
            $h = hash_hmac('sha1', pack('J', $t + $i), $key, true);
            $o = ord($h[19]) & 0x0f;
            $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
            if (hash_equals(str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT), $code)) {
                return true;
            }
        }
        return false;
    }

    private static function base32(string $s): string
    {
        $s = strtoupper((string)preg_replace('/[^A-Za-z2-7]/', '', $s));
        if ($s === '') {
            return '';
        }
        $bits = '';
        foreach (str_split($s) as $c) {
            $bits .= str_pad(decbin((int)strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $c)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $b) {
            if (strlen($b) === 8) {
                $out .= chr((int)bindec($b));
            }
        }
        return $out;
    }
}

/**
 * Tokens sind zufällige 256-Bit-Werte. Der Server speichert ausschließlich den SHA-256-Hash.
 * Web: HttpOnly-Cookies. App: Bearer-Token, lokal im Android Keystore.
 */
final class Auth
{
    public const ACCESS_TTL = 900;
    public const APP_REFRESH_TTL = 2592000;
    public const WEB_REFRESH_TTL = 28800;

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function bearerOrCookie(): ?string
    {
        $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (str_starts_with($h, 'Bearer ')) {
            return substr($h, 7);
        }
        $c = $_COOKIE['sb_access'] ?? null;
        return is_string($c) ? $c : null;
    }

    /** Legt ein Gerät mit Refresh-Token an und gibt Access- und Refresh-Token zurück. */
    public static function issue(string $userId, string $name, string $clientType): array
    {
        $refresh = self::newToken();
        $ttl = $clientType === 'web' ? self::WEB_REFRESH_TTL : self::APP_REFRESH_TTL;
        $st = Db::pdo()->prepare('INSERT INTO auth_devices(user_id, name, client_type, refresh_hash, refresh_expires_at) '
            . 'VALUES (CAST(:u AS uuid), :n, :c, :h, now() + make_interval(secs => CAST(:s AS double precision))) '
            . 'RETURNING id::text AS id');
        $st->execute([':u' => $userId, ':n' => $name, ':c' => $clientType, ':h' => self::hash($refresh), ':s' => $ttl]);
        $device = (string)$st->fetchColumn();
        return ['device' => $device, 'access' => self::mint($device), 'refresh' => $refresh];
    }

    private static function mint(string $deviceId): string
    {
        $t = self::newToken();
        $pdo = Db::pdo();
        $pdo->prepare('INSERT INTO auth_access_tokens(token_hash, device_id, expires_at) '
            . 'VALUES (:h, CAST(:d AS uuid), now() + make_interval(secs => CAST(:s AS double precision)))')
            ->execute([':h' => self::hash($t), ':d' => $deviceId, ':s' => self::ACCESS_TTL]);
        $pdo->exec('DELETE FROM auth_access_tokens WHERE expires_at < now() - make_interval(hours => 24)');
        return $t;
    }

    /** Prüft das Access-Token und setzt Benutzer und Gerät am Request. */
    public static function authenticate(Request $req): array
    {
        $tok = self::bearerOrCookie();
        if ($tok === null || !preg_match('/^[0-9a-f]{64}$/', $tok)) {
            Http::error(401, 'unauthorized', 'Nicht angemeldet');
        }
        $st = Db::pdo()->prepare('SELECT u.id::text AS id, u.email, u.first_name, u.last_name, u.member_no, '
            . 'u.role::text AS role, u.status::text AS status, d.id::text AS device_id '
            . 'FROM auth_access_tokens a JOIN auth_devices d ON d.id = a.device_id JOIN users u ON u.id = d.user_id '
            . 'WHERE a.token_hash = :h AND a.expires_at > now() AND d.revoked_at IS NULL');
        $st->execute([':h' => self::hash($tok)]);
        $row = $st->fetch();
        if (!$row || $row['status'] !== 'active') {
            Http::error(401, 'unauthorized', 'Sitzung abgelaufen');
        }
        $req->deviceId = $row['device_id'];
        unset($row['device_id']);
        $req->user = $row;
        return $row;
    }

    /** Tauscht ein Refresh-Token gegen ein neues Paar (Rotation). Ein bereits benutztes Token sperrt das Gerät. */
    public static function refresh(string $token): array
    {
        $pdo = Db::pdo();
        $h = self::hash($token);
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT id::text AS id, user_id::text AS user_id, client_type, '
            . '(refresh_expires_at < now()) AS expired, (revoked_at IS NOT NULL) AS revoked '
            . 'FROM auth_devices WHERE refresh_hash = :h FOR UPDATE');
        $st->execute([':h' => $h]);
        $d = $st->fetch();
        if (!$d) {
            $re = $pdo->prepare('UPDATE auth_devices SET revoked_at = now() WHERE prev_refresh_hash = :h AND revoked_at IS NULL RETURNING id::text AS id, user_id::text AS user_id');
            $re->execute([':h' => $h]);
            $hit = $re->fetch();
            $pdo->commit();
            if ($hit) {
                Audit::log($hit['user_id'], 'refresh_reuse', 'device', $hit['id']);
            }
            Http::error(401, 'unauthorized', 'Sitzung ungültig');
        }
        $isExpired = $d['expired'] === true || $d['expired'] === 't';
        $isRevoked = $d['revoked'] === true || $d['revoked'] === 't';
        $u = $pdo->prepare('SELECT status::text FROM users WHERE id = CAST(:u AS uuid)');
        $u->execute([':u' => $d['user_id']]);
        if ($isExpired || $isRevoked || $u->fetchColumn() !== 'active') {
            $pdo->commit();
            Http::error(401, 'unauthorized', 'Sitzung abgelaufen');
        }
        $new = self::newToken();
        $ttl = $d['client_type'] === 'web' ? self::WEB_REFRESH_TTL : self::APP_REFRESH_TTL;
        $pdo->prepare('UPDATE auth_devices SET prev_refresh_hash = refresh_hash, refresh_hash = :n, last_used_at = now(), '
            . 'refresh_expires_at = now() + make_interval(secs => CAST(:s AS double precision)) WHERE id = CAST(:i AS uuid)')
            ->execute([':n' => self::hash($new), ':s' => $ttl, ':i' => $d['id']]);
        $pdo->commit();
        return [
            'device' => $d['id'],
            'user_id' => $d['user_id'],
            'client_type' => $d['client_type'],
            'access' => self::mint($d['id']),
            'refresh' => $new,
        ];
    }

    public static function logout(): void
    {
        $body = json_decode((string)file_get_contents('php://input'), true);
        $refresh = is_array($body) && is_string($body['refresh_token'] ?? null)
            ? $body['refresh_token'] : (string)($_COOKIE['sb_refresh'] ?? '');
        $access = (string)(self::bearerOrCookie() ?? '');
        Db::pdo()->prepare('UPDATE auth_devices SET revoked_at = now() WHERE revoked_at IS NULL AND (refresh_hash = :r '
            . 'OR id IN (SELECT device_id FROM auth_access_tokens WHERE token_hash = :a))')
            ->execute([':r' => self::hash($refresh), ':a' => self::hash($access)]);
        self::clearCookies();
    }

    public static function userById(string $id): ?array
    {
        $st = Db::pdo()->prepare('SELECT id::text AS id, email, first_name, last_name, member_no, role::text AS role, '
            . 'status::text AS status FROM users WHERE id = CAST(:i AS uuid)');
        $st->execute([':i' => $id]);
        $r = $st->fetch();
        return $r ?: null;
    }

    private static function cookieOptions(int $expires, string $path): array
    {
        $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
        return [
            'expires' => $expires,
            'path' => $path,
            'secure' => Env::get('COOKIE_SECURE') === 'true' || $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    public static function setCookies(string $access, string $refresh): void
    {
        setcookie('sb_access', $access, self::cookieOptions(time() + self::ACCESS_TTL, '/'));
        setcookie('sb_refresh', $refresh, self::cookieOptions(time() + self::WEB_REFRESH_TTL, '/api/v1/auth'));
    }

    public static function clearCookies(): void
    {
        setcookie('sb_access', '', self::cookieOptions(1, '/'));
        setcookie('sb_refresh', '', self::cookieOptions(1, '/api/v1/auth'));
    }

    public static function tooMany(string $key, int $limit): bool
    {
        $st = Db::pdo()->prepare('SELECT count(*) FROM auth_throttle WHERE key = :k AND at > now() - make_interval(mins => 15)');
        $st->execute([':k' => $key]);
        return (int)$st->fetchColumn() >= $limit;
    }

    public static function hit(string $key): void
    {
        $pdo = Db::pdo();
        $pdo->prepare('INSERT INTO auth_throttle(key) VALUES (:k)')->execute([':k' => $key]);
        $pdo->exec('DELETE FROM auth_throttle WHERE at < now() - make_interval(hours => 24)');
    }
}
