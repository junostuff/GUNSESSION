<?php
declare(strict_types=1);

namespace Schiessbuch;

use PDO;
use RuntimeException;

final class Env
{
    private static array $v = [];

    public static function load(): void
    {
        $file = getenv('SCHIESSBUCH_ENV') ?: '/var/www/schiessbuch/shared/.env';
        $lines = is_readable($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
        if ($lines === false) {
            throw new RuntimeException('Konfiguration nicht lesbar: ' . $file);
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $val] = explode('=', $line, 2);
            self::$v[trim($k)] = trim($val, " \t\"'");
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::$v[$key] ?? $default;
    }

    public static function base(): string
    {
        return rtrim(self::get('APP_BASE', '/var/www/schiessbuch') ?? '/var/www/schiessbuch', '/');
    }
}

final class Db
{
    private static ?PDO $pdo = null;

    /** @return array{host:string,port:int,user:string,pass:string,name:string} */
    public static function conn(): array
    {
        $u = parse_url(Env::get('DATABASE_URL', '') ?? '');
        if (!is_array($u) || !isset($u['host'], $u['path'])) {
            throw new RuntimeException('DATABASE_URL ungültig');
        }
        return [
            'host' => $u['host'],
            'port' => (int)($u['port'] ?? 5432),
            'user' => rawurldecode($u['user'] ?? ''),
            'pass' => rawurldecode($u['pass'] ?? ''),
            'name' => ltrim($u['path'], '/'),
        ];
    }

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $c = self::conn();
        $dsn = 'pgsql:host=' . $c['host'] . ';port=' . $c['port'] . ';dbname=' . $c['name'];
        $pdo = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations('
            . 'module text, file text, applied_at timestamptz DEFAULT now(), PRIMARY KEY(module, file))');
        $pdo->exec('CREATE TABLE IF NOT EXISTS system_modules('
            . 'key text PRIMARY KEY, version text NOT NULL, enabled boolean NOT NULL DEFAULT true, '
            . "depends jsonb NOT NULL DEFAULT '[]', installed_at timestamptz NOT NULL DEFAULT now())");
        self::$pdo = $pdo;
        return $pdo;
    }
}

final class Http
{
    public static function send(int $code, mixed $data = null): void
    {
        http_response_code($code);
        header('Cache-Control: no-store');
        if ($code !== 204 && $data !== null) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }

    public static function json(int $code, mixed $data = null): never
    {
        self::send($code, $data);
        exit;
    }

    public static function error(int $code, string $errCode, string $message): never
    {
        self::json($code, ['error' => ['code' => $errCode, 'message' => $message]]);
    }
}

final class Auth
{
    private static function b64d(string $s): string
    {
        $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        return $r === false ? '' : $r;
    }

    /**
     * Prüft das Session-Cookie (JWT HS256, gleiche Signatur wie die bestehende API) und verlangt die Rolle admin.
     * @return array{id:string,email:string,role:string,status:string}
     */
    public static function admin(): array
    {
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)
            && ($_SERVER['HTTP_X_SB_CSRF'] ?? '') !== '1') {
            Http::error(403, 'csrf', 'Anfrage abgelehnt (CSRF-Schutz)');
        }
        $secret = (string)Env::get('APP_SECRET', '');
        if ($secret === '') {
            Http::error(500, 'internal_error', 'Server nicht konfiguriert');
        }
        $p = explode('.', (string)($_COOKIE['sb_session'] ?? ''));
        if (count($p) !== 3) {
            Http::error(401, 'unauthorized', 'Nicht angemeldet');
        }
        $calc = hash_hmac('sha256', $p[0] . '.' . $p[1], $secret, true);
        if (!hash_equals($calc, self::b64d($p[2]))) {
            Http::error(401, 'unauthorized', 'Sitzung ungültig');
        }
        $h = json_decode(self::b64d($p[0]), true);
        $pl = json_decode(self::b64d($p[1]), true);
        if (!is_array($h) || ($h['alg'] ?? '') !== 'HS256' || !is_array($pl)
            || (int)($pl['exp'] ?? 0) < time()
            || !preg_match('/^[0-9a-f-]{36}$/', (string)($pl['sub'] ?? ''))) {
            Http::error(401, 'unauthorized', 'Sitzung abgelaufen');
        }
        $st = Db::pdo()->prepare('SELECT id::text AS id, email, role::text AS role, status::text AS status '
            . 'FROM users WHERE id = CAST(:id AS uuid)');
        $st->execute([':id' => $pl['sub']]);
        $u = $st->fetch();
        if (!$u || $u['status'] !== 'active') {
            Http::error(401, 'unauthorized', 'Nicht angemeldet');
        }
        if ($u['role'] !== 'admin') {
            Http::error(403, 'forbidden', 'Keine Berechtigung');
        }
        return $u;
    }
}

final class Audit
{
    public static function log(?string $actor, string $action, string $entity, ?string $entityId = null, array $details = []): void
    {
        $st = Db::pdo()->prepare('INSERT INTO audit_log(actor_id, action, entity, entity_id, details) '
            . 'VALUES (CAST(:a AS uuid), :ac, :e, :i, CAST(:d AS jsonb))');
        $st->execute([
            ':a' => $actor,
            ':ac' => $action,
            ':e' => $entity,
            ':i' => $entityId,
            ':d' => json_encode($details === [] ? new \stdClass() : $details, JSON_UNESCAPED_UNICODE),
        ]);
    }
}
