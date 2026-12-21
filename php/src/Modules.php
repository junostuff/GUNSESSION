<?php
declare(strict_types=1);

namespace Schiessbuch;

use RuntimeException;
use Throwable;

final class Modules
{
    /**
     * Ordner der Module relativ zu APP_BASE. Im Mehrmandanten-Betrieb hat jeder Verein seinen eigenen Ordner,
     * der Betreiber-Mandant und der Einzelbetrieb nutzen shared/modules.
     */
    public static function relRoot(): string
    {
        $t = Tenancy::current();
        if ($t !== null && !$t['is_platform']) {
            return 'shared/tenants/' . $t['slug'] . '/modules';
        }
        return 'shared/modules';
    }

    public static function root(): string
    {
        return Env::base() . '/' . self::relRoot();
    }

    /** @return list<array{key:string,version:string,enabled:bool,depends:list<string>}> */
    public static function all(): array
    {
        $rows = Db::pdo()->query('SELECT key, version, enabled, depends::text AS depends FROM system_modules ORDER BY key')->fetchAll();
        return array_map(static fn(array $r): array => [
            'key' => $r['key'],
            'version' => $r['version'],
            'enabled' => $r['enabled'] === true || $r['enabled'] === 't',
            'depends' => json_decode((string)$r['depends'], true) ?: [],
        ], $rows);
    }

    /** Pfade der aktiven Module, damit der Modul-Loader der App sie einbinden kann ({root}/{key}/current). */
    public static function enabledPaths(): array
    {
        $out = [];
        foreach (self::all() as $m) {
            if ($m['enabled']) {
                $out[$m['key']] = self::root() . '/' . $m['key'] . '/current';
            }
        }
        return $out;
    }

    /** Installiert ein geprüftes Modul-Paket: entpacken, Migrationen, Symlink umschalten, registrieren. */
    public static function apply(Updater $u, string $id): void
    {
        $job = $u->load($id);
        if ($job === null || $job['kind'] !== 'module' || $job['state'] !== 'verified') {
            return;
        }
        $lock = $u->lock();
        if ($lock === null) {
            $u->finish($job, 'failed', 'Ein anderes Update läuft bereits');
            return;
        }
        $dest = null;
        $switched = false;
        try {
            $m = Packages::manifest($u->dir('shared/updates') . '/' . $id . '.zip');
            $key = $m['key'];
            $ver = $m['version'];
            if (isset($m['min_core']) && version_compare($u->currentVersion(), (string)$m['min_core'], '<')) {
                throw new RuntimeException('Benötigt Core ' . $m['min_core'] . ' oder neuer');
            }
            $installed = [];
            foreach (self::all() as $r) {
                $installed[$r['key']] = $r;
            }
            foreach ($m['depends'] ?? [] as $d) {
                if (empty($installed[$d]['enabled'])) {
                    throw new RuntimeException('Abhängigkeit fehlt oder ist deaktiviert: ' . $d);
                }
            }
            if (isset($installed[$key]) && version_compare($ver, $installed[$key]['version'], '<=')) {
                throw new RuntimeException('Version ' . $ver . ' ist nicht neuer als die installierte ' . $installed[$key]['version']);
            }
            $modDir = $u->dir(self::relRoot() . '/' . $key);
            $dest = $modDir . '/' . $ver;
            if (file_exists($dest)) {
                throw new RuntimeException('Version ' . $ver . ' ist bereits entpackt');
            }
            $u->step($job, 'applying', 'Modul wird entpackt');
            Packages::extract($u->dir('shared/updates') . '/' . $id . '.zip', $dest, $m['files'], ['manifest.json']);
            if (is_dir($dest . '/migrations')) {
                $multi = Tenancy::enabled();
                $u->step($job, 'backup', $multi ? 'Sicherung des Vereinsschemas wird erstellt' : 'Datenbank-Backup wird erstellt');
                $job['backup'] = $multi ? Tenancy::backupCurrent($key . '-' . $ver) : $u->backup($key . '-' . $ver);
                $u->step($job, 'migrating', 'Datenbank wird migriert');
                try {
                    Migrations::runModule($key, $dest . '/migrations');
                } catch (Throwable $e) {
                    if (!$multi) {
                        $u->restore($job['backup']);
                    }
                    throw $e;
                }
            }
            $link = $modDir . '/current';
            $tmp = $modDir . '/current.tmp';
            @unlink($tmp);
            if (!symlink($dest, $tmp) || !rename($tmp, $link)) {
                throw new RuntimeException('Symlink konnte nicht umgeschaltet werden');
            }
            $switched = true;
            $st = Db::pdo()->prepare('INSERT INTO system_modules(key, version, enabled, depends) '
                . 'VALUES (:k, :v, true, CAST(:d AS jsonb)) '
                . 'ON CONFLICT (key) DO UPDATE SET version = EXCLUDED.version, depends = EXCLUDED.depends');
            $st->execute([':k' => $key, ':v' => $ver, ':d' => json_encode(array_values($m['depends'] ?? []))]);
            $u->finish($job, 'done', 'Modul ' . $key . ' ' . $ver . ' ist aktiv');
            Audit::log($job['actor'], 'module_installed', 'module', $key, ['version' => $ver]);
        } catch (Throwable $e) {
            if ($dest !== null && !$switched) {
                Packages::rrmdir($dest);
            }
            $u->finish($job, 'failed', $e->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function setEnabled(string $key, bool $enabled): array
    {
        $all = [];
        foreach (self::all() as $r) {
            $all[$r['key']] = $r;
        }
        if (!isset($all[$key])) {
            throw new PackageException('Modul nicht gefunden', 404);
        }
        if ($enabled) {
            foreach ($all[$key]['depends'] as $d) {
                if (empty($all[$d]['enabled'])) {
                    throw new PackageException('Abhängigkeit ist nicht aktiv: ' . $d, 409);
                }
            }
        } else {
            foreach ($all as $r) {
                if ($r['enabled'] && in_array($key, $r['depends'], true)) {
                    throw new PackageException('Wird vom Modul ' . $r['key'] . ' benötigt', 409);
                }
            }
        }
        $st = Db::pdo()->prepare('UPDATE system_modules SET enabled = CAST(:e AS boolean) WHERE key = :k');
        $st->execute([':e' => $enabled ? 'true' : 'false', ':k' => $key]);
        $all[$key]['enabled'] = $enabled;
        return $all[$key];
    }

    /** Entfernt Dateien und Eintrag. Tabellen und Daten des Moduls bleiben erhalten. */
    public static function remove(string $key): void
    {
        $all = [];
        foreach (self::all() as $r) {
            $all[$r['key']] = $r;
        }
        if (!isset($all[$key])) {
            throw new PackageException('Modul nicht gefunden', 404);
        }
        foreach ($all as $r) {
            if ($r['key'] !== $key && in_array($key, $r['depends'], true)) {
                throw new PackageException('Wird vom Modul ' . $r['key'] . ' benötigt', 409);
            }
        }
        Db::pdo()->prepare('DELETE FROM system_modules WHERE key = :k')->execute([':k' => $key]);
        Packages::rrmdir(self::root() . '/' . $key);
    }
}
