<?php
declare(strict_types=1);

namespace Schiessbuch;

use PDO;
use RuntimeException;
use Throwable;

/** Fehler bei der Vereinsverwaltung. Der Code steuert den HTTP-Status. */
final class TenantException extends RuntimeException
{
}

/**
 * Mandantenfähigkeit (TENANCY=multi): je Verein ein Schema t_<kürzel> mit eigener Datenbankrolle.
 * Das Schema control.tenants ordnet Hostnamen den Mandanten zu. Ein Mandant ist der Betreiber-Mandant (is_platform):
 * nur dort sind Kern-/Modul-Updates, die Vereinsverwaltung und die Betreiber-Übersicht erreichbar.
 * Migrationen laufen je Mandant beim ersten Zugriff nach einem Update (synced_stamp).
 */
final class Tenancy
{
    private const SLUG = '/^[a-z][a-z0-9]{1,30}$/';
    private const HOST = '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/';
    private const IDENT = '/^[a-z][a-z0-9_]{1,40}$/';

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

    /** Stellt den Zugriff auf den Mandanten der laufenden Anfrage wieder her. */
    private static function restore(?array $prev): void
    {
        self::$current = $prev;
        if ($prev !== null) {
            Db::useTenant($prev['schema'], $prev['role']);
        } else {
            Db::useTenant(null);
        }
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
        if (!is_string($p) || !preg_match(self::IDENT, $p)) {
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

    private static function appUser(): string
    {
        $u = Db::conn()['user'];
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $u)) {
            throw new RuntimeException('Datenbankbenutzer ungültig');
        }
        return $u;
    }

    private static function initAdmin(string $club, string $email, string $first, string $last, string $pw): void
    {
        $pdo = Db::pdo();
        $pdo->prepare('UPDATE club_settings SET club_name = :n WHERE id = 1')->execute([':n' => $club]);
        $pdo->prepare("INSERT INTO users(email, password_hash, first_name, last_name, role, status, approved_at) "
            . "VALUES (:e, :h, :f, :l, 'admin', 'active', now()) ON CONFLICT (email) DO NOTHING")
            ->execute([':e' => $email, ':h' => password_hash($pw, PASSWORD_ARGON2ID), ':f' => $first, ':l' => $last]);
        Audit::log(null, 'init', 'system', null, ['admin' => $email]);
    }

    /** Legt einen Verein mit Schema, Rolle und erstem Administrator an und liefert die Zugangsdaten. */
    public static function createClub(string $slug, string $host, string $club, string $email, string $first, string $last, ?string $password): array
    {
        $slug = strtolower(trim($slug));
        $host = self::normalizeHost($host);
        $email = strtolower(trim($email));
        if (!preg_match(self::SLUG, $slug)) {
            throw new TenantException('Kürzel: a-z und 0-9, 2 bis 31 Zeichen, mit einem Buchstaben beginnen.', 422);
        }
        if (!preg_match(self::HOST, $host) || !str_contains($host, '.')) {
            throw new TenantException('Hostname ungültig (Beispiel: verein1.gunsession.de).', 422);
        }
        if (!preg_match('/^[^@ ]+@[^@ ]+[.][^@ ]+$/', $email)) {
            throw new TenantException('E-Mail-Adresse ungültig.', 422);
        }
        $pw = ($password !== null && $password !== '') ? $password : bin2hex(random_bytes(10));
        if (strlen($pw) < 12) {
            throw new TenantException('Das Passwort braucht mindestens 12 Zeichen.', 422);
        }
        $prev = self::$current;
        $pdo = self::control();
        if (self::find('slug', $slug) !== null || self::find('host', $host) !== null) {
            throw new TenantException('Kürzel oder Hostname ist schon vergeben.', 409);
        }
        if (!License::allowsNewClub(self::clubCount())) {
            throw new TenantException('Die Lizenz erlaubt keine weiteren Vereine.', 403);
        }
        $name = 't_' . $slug;
        $app = self::appUser();
        $madeRole = false;
        $madeSchema = false;
        $madeRow = false;
        try {
            $exists = (bool)$pdo->query("SELECT 1 FROM pg_roles WHERE rolname = '" . $name . "'")->fetchColumn();
            if (!$exists) {
                $pdo->exec('CREATE ROLE "' . $name . '" NOLOGIN');
                $madeRole = true;
                $pdo->exec('GRANT "' . $name . '" TO "' . $app . '" WITH INHERIT TRUE, SET TRUE');
            } elseif (!$pdo->query("SELECT pg_has_role('" . $app . "', '" . $name . "', 'MEMBER')")->fetchColumn()) {
                throw new TenantException('Die Datenbankrolle ' . $name . ' existiert bereits und gehört nicht zu dieser Installation.', 409);
            }
            $pdo->exec('CREATE SCHEMA "' . $name . '" AUTHORIZATION "' . $name . '"');
            $madeSchema = true;
            $pdo->prepare('INSERT INTO control.tenants(slug, host, schema_name, role_name) VALUES (:s, :h, :n, :r)')
                ->execute([':s' => $slug, ':h' => $host, ':n' => $name, ':r' => $name]);
            $madeRow = true;
            $t = self::find('slug', $slug);
            if ($t === null) {
                throw new RuntimeException('Verein wurde nicht angelegt');
            }
            self::activate($t);
            self::initAdmin($club, $email, $first, $last, $pw);
        } catch (Throwable $e) {
            try {
                $c = self::control();
                if ($madeRow) {
                    $c->prepare('DELETE FROM control.tenants WHERE slug = :s')->execute([':s' => $slug]);
                }
                if ($madeSchema) {
                    $c->exec('DROP SCHEMA IF EXISTS "' . $name . '" CASCADE');
                }
                if ($madeRole) {
                    $c->exec('DROP ROLE IF EXISTS "' . $name . '"');
                }
            } catch (Throwable) {
            }
            throw $e;
        } finally {
            self::restore($prev);
        }
        return ['slug' => $slug, 'host' => $host, 'admin_email' => $email, 'admin_password' => $pw];
    }

    /** Sichert das Schema eines Vereins als Datei in shared/backups (wird nicht automatisch gelöscht). */
    private static function dump(string $schema, string $slug): string
    {
        $c = Db::conn();
        $dir = Env::base() . '/shared/backups';
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new TenantException('Sicherungsordner nicht anlegbar', 500);
        }
        $f = $dir . '/club-' . $slug . '-' . date('YmdHis') . '.dump';
        $p = proc_open(['/usr/bin/pg_dump', '-Fc', '-n', $schema, '-h', $c['host'], '-p', (string)$c['port'], '-U', $c['user'], '-f', $f, $c['name']],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PGPASSWORD' => $c['pass'], 'PATH' => '/usr/bin:/bin', 'LANG' => 'C']);
        if (!is_resource($p)) {
            throw new TenantException('Die Sicherung konnte nicht gestartet werden', 500);
        }
        stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($p) !== 0) {
            @unlink($f);
            throw new TenantException('Die Sicherung ist fehlgeschlagen, es wurde nichts gelöscht: ' . trim((string)$err), 500);
        }
        chmod($f, 0600);
        return $f;
    }

    /** Löscht einen Verein endgültig. Vorher wird das Schema gesichert. */
    public static function deleteClub(string $slug): array
    {
        $prev = self::$current;
        $t = self::find('slug', $slug);
        if ($t === null) {
            self::restore($prev);
            throw new TenantException('Verein nicht gefunden.', 404);
        }
        if ($t['is_platform']) {
            self::restore($prev);
            throw new TenantException('Der Betreiber-Mandant kann nicht gelöscht werden.', 409);
        }
        if (!preg_match(self::IDENT, $t['schema']) || !preg_match(self::IDENT, $t['role'])) {
            self::restore($prev);
            throw new RuntimeException('Ungültiger Mandantenname');
        }
        try {
            $file = self::dump($t['schema'], $slug);
            $pdo = self::control();
            $pdo->beginTransaction();
            try {
                $pdo->prepare('DELETE FROM control.tenants WHERE id = :i')->execute([':i' => $t['id']]);
                $pdo->exec('DROP SCHEMA IF EXISTS "' . $t['schema'] . '" CASCADE');
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            $roleDropped = true;
            try {
                $pdo->exec('DROP ROLE IF EXISTS "' . $t['role'] . '"');
            } catch (Throwable) {
                $roleDropped = false;
            }
        } finally {
            self::restore($prev);
        }
        return ['deleted' => $slug, 'backup' => basename($file), 'role_dropped' => $roleDropped];
    }

    public static function setStatus(string $slug, string $status): void
    {
        if (!in_array($status, ['active', 'suspended'], true)) {
            throw new TenantException('status muss active oder suspended sein.', 422);
        }
        $prev = self::$current;
        $st = self::control()->prepare('UPDATE control.tenants SET status = :s WHERE slug = :n AND NOT is_platform RETURNING id');
        $st->execute([':s' => $status, ':n' => $slug]);
        $ok = (bool)$st->fetch();
        self::restore($prev);
        if (!$ok) {
            throw new TenantException('Verein nicht gefunden.', 404);
        }
    }

    public static function overview(): array
    {
        $prev = self::$current;
        $rows = self::control()->query('SELECT slug, host, status, is_platform, created_at FROM control.tenants ORDER BY id')->fetchAll();
        $clubs = self::clubCount();
        self::restore($prev);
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
        if (!self::enabled()) {
            return;
        }
        $r->add('GET', '/platform/overview', static fn(Request $req): array => Tenancy::overview(), 'admin');

        $r->add('POST', '/platform/clubs', static function (Request $req): never {
            try {
                $out = Tenancy::createClub(
                    $req->str('slug', 2, 31),
                    $req->str('host', 3, 253),
                    $req->str('club_name', 1, 120),
                    $req->str('admin_email', 3, 254),
                    $req->str('first_name', 1, 80),
                    $req->str('last_name', 1, 80),
                    $req->optStr('password', 256)
                );
            } catch (TenantException $e) {
                Http::error($e->getCode() ?: 400, 'tenant_error', $e->getMessage());
            }
            Audit::log($req->user['id'], 'club_create', 'tenant', $out['slug'], ['host' => $out['host']]);
            Http::json(201, $out);
        }, 'admin');

        $r->add('PUT', '/platform/clubs/{slug}', static function (Request $req, array $p): never {
            try {
                Tenancy::setStatus((string)$p['slug'], $req->str('status', 1, 20));
            } catch (TenantException $e) {
                Http::error($e->getCode() ?: 400, 'tenant_error', $e->getMessage());
            }
            Audit::log($req->user['id'], 'club_status', 'tenant', (string)$p['slug'], ['status' => $req->str('status', 1, 20)]);
            Http::json(200, ['ok' => true]);
        }, 'admin');

        $r->add('DELETE', '/platform/clubs/{slug}', static function (Request $req, array $p): never {
            $slug = (string)$p['slug'];
            if ((string)($req->query['confirm'] ?? '') !== $slug) {
                Http::error(422, 'confirm_required', 'Zur Bestätigung muss ?confirm=<Kürzel> angegeben werden.');
            }
            try {
                $out = Tenancy::deleteClub($slug);
            } catch (TenantException $e) {
                Http::error($e->getCode() ?: 400, 'tenant_error', $e->getMessage());
            }
            Audit::log($req->user['id'], 'club_delete', 'tenant', $slug, ['backup' => $out['backup']]);
            Http::json(200, $out);
        }, 'admin');
    }
}
