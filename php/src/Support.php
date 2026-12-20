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
