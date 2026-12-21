<?php
declare(strict_types=1);

namespace Schiessbuch;

use PDO;
use Throwable;

/**
 * Mandantenfähigkeit (TENANCY=multi): je Verein ein Schema t_<kürzel> mit eigener Datenbankrolle.
 * Das Schema control.tenants ordnet Hostnamen den Mandanten zu. Ein Mandant ist der Betreiber-Mandant (is_platform):
 * nur dort sind Kern-/Modul-Updates und die Betreiber-Übersicht erreichbar.
 * Migrationen laufen je Mandant beim ersten Zugriff nach einem Update (synced_stamp).
 */
final class Tenancy
{
    private static ?array $current = null;

    public static function enabled(): bool
    {
        return Env::get('TENANCY', 'single') === 'multi';
    }

    public static function current(): ?array
    {
        return self::$current;
    }

    public static function isPlatform(): bool
    {
        return self::$current !== null && self::$current['is_platform'];
    }

    public static function normalizeHost(string $h): string
    {
        $h = strtolower(trim($h));
        $h = preg_replace('/:[0-9]+$/', '', $h) ?? $h;
        return rtrim($h, '.');
    }

    /** Routen, die nur der Betreiber-Mandant nutzen darf. */
    public static function platformOnly(string $method, string $path): bool
    {
        if (preg_match('#^/(system/(updates|repo)|platform)(/|$)#', $path)) {
            return true;
        }
        return preg_match('#^/system/modules#', $path) === 1 && in_array($method, ['POST', 'DELETE'], true);
    }

    private static function map(array $r): array
    {
        return [
            'id' => (int)$r['id'],
            'slug' => (string)$r['slug'],
            'host' => (string)$r['host'],
            'schema' => (string)$r['schema_name'],
            'role' => (string)$r['role_name'],
            'is_platform' => $r['is_platform'] === true || $r['is_platform'] === 't',
            'status' => (string)$r['status'],
            'stamp' => $r['synced_stamp'] === null ? null : (string)$r['synced_stamp'],
        ];
    }

    private static function control(): PDO
    {
        Db::useTenant(null);
        return Db::pdo();
    }

    public static function find(string $by, string $value): ?array
    {
        $col = $by === 'slug' ? 'slug' : 'host';
        $st = self::control()->prepare('SELECT id, slug, host, schema_name, role_name, is_platform, status, synced_stamp '
            . 'FROM control.tenants WHERE ' . $col . ' = :v');
        $st->execute([':v' => $value]);
        $r = $st->fetch();
        return $r ? self::map($r) : null;
    }

    /** @return list<array> */
    public static function all(): array
    {
        $rows = self::control()->query('SELECT id, slug, host, schema_name, role_name, is_platform, status, synced_stamp '
            . "FROM control.tenants WHERE status = 'active' ORDER BY id")->fetchAll();
        return array_map([self::class, 'map'], $rows);
    }

    /** Anzahl aktiver Vereine ohne den Betreiber-Mandanten. */
    public static function clubCount(): int
    {
        return (int)self::control()->query("SELECT count(*) FROM control.tenants WHERE status = 'active' AND NOT is_platform")->fetchColumn();
    }

    /** Erkennt den Mandanten am Hostnamen und schaltet die Verbindung um. */
    public static function boot(string $host): ?array
    {
        $t = self::find('host', self::normalizeHost($host));
        if ($t === null || $t['status'] !== 'active') {
            return null;
        }
        self::activate($t);
        return $t;
    }

    public static function activate(array $t): void
    {
        $mods = self::platformModules();
        $stamp = self::stamp($mods);
        if ($t['stamp'] !== $stamp) {
            self::sync($t, $mods, $stamp);
        }
        Db::useTenant($t['schema'], $t['role']);
        self::$current = $t;
    }

    /** Führt für jeden aktiven Mandanten die Funktion aus (Betreiberzugriff vorher und nachher). */
    public static function each(callable $fn): void
    {
        foreach (self::all() as $t) {
            self::activate($t);
            try {
                $fn($t);
            } finally {
                Db::useTenant(null);
                self::$current = null;
            }
        }
    }

    /** Modulstand des Betreiber-Mandanten: Vorlage für alle Mandanten. */
    private static function platformModules(): array
    {
        $pdo = self::control();
        $p = $pdo->query('SELECT schema_name FROM control.tenants WHERE is_platform LIMIT 1')->fetchColumn();
        if (!is_string($p) || !preg_match('/^[a-z][a-z0-9_]{1,40}$/', $p)) {
            return [];
        }
        try {
            return $pdo->query('SELECT key, version, depends::text AS depends FROM "' . $p . '".system_modules ORDER BY key')->fetchAll();
        } catch (Throwable) {
            return [];
        }
    }

    private static function stamp(array $mods): string
    {
        $n = count(glob(Env::base() . '/current/migrations/*/*.sql') ?: []);
        return substr(sha1((new Updater())->currentVersion() . '|' . $n . '|' . json_encode($mods)), 0, 32);
    }

    /** Legt Tabellen an bzw. migriert und gleicht die Modulliste mit dem Betreiber-Mandanten ab. */
    private static function sync(array $t, array $mods, string $stamp): void
    {
        $pdo = self::control();
        $lock = 7100 + (int)$t['id'];
        $pdo->query('SELECT pg_advisory_lock(' . $lock . ')');
        try {
            $st = $pdo->prepare('SELECT synced_stamp FROM control.tenants WHERE id = :i');
            $st->execute([':i' => $t['id']]);
            if ($st->fetchColumn() === $stamp) {
                return;
            }
            Db::useTenant($t['schema'], $t['role']);
            $base = Env::base();
            Migrations::run($base . '/current/migrations');
            foreach ($mods as $m) {
                $key = (string)$m['key'];
                if (!preg_match('/^[a-z][a-z0-9_]{1,30}$/', $key)) {
                    continue;
                }
                $dir = $base . '/shared/modules/' . $key . '/current/migrations';
                if (is_dir($dir)) {
                    Migrations::runModule($key, $dir);
                }
                Db::pdo()->prepare('INSERT INTO system_modules(key, version, enabled, depends) '
                    . 'VALUES (:k, :v, true, CAST(:d AS jsonb)) '
                    . 'ON CONFLICT (key) DO UPDATE SET version = EXCLUDED.version, depends = EXCLUDED.depends')
                    ->execute([':k' => $key, ':v' => (string)$m['version'], ':d' => (string)$m['depends']]);
            }
            Db::useTenant(null);
            Db::pdo()->prepare('UPDATE control.tenants SET synced_stamp = :s WHERE id = :i')
                ->execute([':s' => $stamp, ':i' => $t['id']]);
        } finally {
            $pdo = self::control();
            $pdo->query('SELECT pg_advisory_unlock(' . $lock . ')');
        }
    }

    public static function overview(): array
    {
        $cur = self::$current;
        $rows = self::control()->query('SELECT slug, host, status, is_platform, created_at FROM control.tenants ORDER BY id')->fetchAll();
        $clubs = self::clubCount();
        if ($cur !== null) {
            Db::useTenant($cur['schema'], $cur['role']);
        }
        return [
            'clubs' => $clubs,
            'tenants' => array_map(static fn(array $r): array => [
                'slug' => $r['slug'],
                'host' => $r['host'],
                'status' => $r['status'],
                'is_platform' => $r['is_platform'] === true || $r['is_platform'] === 't',
                'created_at' => gmdate('c', (int)strtotime((string)$r['created_at'])),
            ], $rows),
            'license' => License::status(),
            'channel' => Channel::current(),
        ];
    }

    public static function register(Router $r): void
    {
        $r->add('GET', '/platform/overview', static fn(Request $req): array => Tenancy::overview(), 'admin');
    }
}
