<?php
declare(strict_types=1);

namespace Schiessbuch;

use PDO;
use RuntimeException;

final class Env
{
    private static array $v = [];

    private static function file(): string
    {
        return getenv('SCHIESSBUCH_ENV') ?: '/var/www/schiessbuch/shared/.env';
    }

    public static function load(): void
    {
        $file = self::file();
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

    /** Setzt einen Standardwert nur im Speicher, wenn die .env den Schlüssel nicht enthält. */
    public static function fallback(string $key, string $value): void
    {
        if ((self::$v[$key] ?? '') === '') {
            self::$v[$key] = $value;
        }
    }

    /** Überschreibt einen Wert nur für diese Anfrage (z. B. Update-Kanal eines Vereins), ohne die .env zu ändern. */
    public static function override(string $key, string $value): void
    {
        self::$v[$key] = $value;
    }

    /** Schreibt einen Schlüssel dauerhaft in die .env (atomar) und im Speicher. */
    public static function set(string $key, string $value): void
    {
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $key) || preg_match('/[\r\n]/', $value)) {
            throw new RuntimeException('Ungültiger Konfigurationswert');
        }
        $file = self::file();
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new RuntimeException('Konfiguration nicht lesbar: ' . $file);
        }
        $out = [];
        $done = false;
        foreach ($lines as $l) {
            if (str_starts_with($l, $key . '=')) {
                if (!$done) {
                    $out[] = $key . '=' . $value;
                    $done = true;
                }
                continue;
            }
            $out[] = $l;
        }
        if (!$done) {
            $out[] = $key . '=' . $value;
        }
        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, implode("\n", $out) . "\n") === false) {
            throw new RuntimeException('Konfiguration nicht schreibbar');
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            throw new RuntimeException('Konfiguration konnte nicht ersetzt werden');
        }
        self::$v[$key] = $value;
    }

    public static function base(): string
    {
        return rtrim(self::get('APP_BASE', '/var/www/schiessbuch') ?? '/var/www/schiessbuch', '/');
    }
}

final class Db
{
    private static ?PDO $pdo = null;
    private static ?string $schema = null;
    private static ?string $role = null;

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

    /**
     * Schaltet die Verbindung auf einen Mandanten um (Schema im Suchpfad plus eigene Datenbankrolle)
     * oder mit null zurück auf den Betreiberzugriff (control-Schema). Nur im Modus TENANCY=multi sinnvoll.
     */
    public static function useTenant(?string $schema, ?string $role = null): void
    {
        foreach ([$schema, $role] as $n) {
            if ($n !== null && !preg_match('/^[a-z][a-z0-9_]{1,40}$/', $n)) {
                throw new RuntimeException('Ungültiger Mandantenname');
            }
        }
        if (($schema === null) !== ($role === null)) {
            throw new RuntimeException('Schema und Rolle gehören zusammen');
        }
        self::$schema = $schema;
        self::$role = $role;
        if (self::$pdo !== null) {
            self::scope(self::$pdo);
        }
    }

    private static function base(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations('
            . 'module text, file text, applied_at timestamptz DEFAULT now(), PRIMARY KEY(module, file))');
        $pdo->exec('CREATE TABLE IF NOT EXISTS system_modules('
            . 'key text PRIMARY KEY, version text NOT NULL, enabled boolean NOT NULL DEFAULT true, '
            . "depends jsonb NOT NULL DEFAULT '[]', installed_at timestamptz NOT NULL DEFAULT now())");
    }

    private static function scope(PDO $pdo): void
    {
        $pdo->exec('RESET ROLE');
        if (self::$schema === null) {
            if (Env::get('TENANCY', 'single') === 'multi') {
                $pdo->exec('SET search_path TO public');
            } else {
                self::base($pdo);
            }
            return;
        }
        $pdo->exec('SET search_path TO "' . self::$schema . '", public');
        $pdo->exec('SET ROLE "' . self::$role . '"');
        self::base($pdo);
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
        self::$pdo = $pdo;
        self::scope($pdo);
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
