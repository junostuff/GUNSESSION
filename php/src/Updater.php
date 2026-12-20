<?php
declare(strict_types=1);

namespace Schiessbuch;

use RuntimeException;
use Throwable;

final class Migrations
{
    /** Führt alle noch nicht angewendeten Migrationen aus {dir}/{modul}/*.sql aus. */
    public static function run(string $dir, ?array $order = null): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        if ($order === null) {
            $order = [];
            foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $d) {
                $order[] = basename($d);
            }
            sort($order);
        }
        $n = 0;
        foreach ($order as $key) {
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{1,30}$/', $key)) {
                throw new RuntimeException('Ungültiger Migrations-Key');
            }
            $n += self::runModule($key, $dir . '/' . $key);
        }
        return $n;
    }

    /** Jede Migration läuft in einer eigenen Transaktion; bereits angewendete Dateien werden übersprungen. */
    public static function runModule(string $key, string $dir): int
    {
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT file FROM schema_migrations WHERE module = :m');
        $st->execute([':m' => $key]);
        $applied = array_column($st->fetchAll(), 'file');
        $files = glob($dir . '/*.sql') ?: [];
        sort($files);
        $n = 0;
        foreach ($files as $f) {
            $name = basename($f);
            if (in_array($name, $applied, true)) {
                continue;
            }
            $pdo->beginTransaction();
            try {
                $pdo->exec((string)file_get_contents($f));
                $pdo->prepare('INSERT INTO schema_migrations(module, file) VALUES (:m, :f)')
                    ->execute([':m' => $key, ':f' => $name]);
                $pdo->commit();
                $n++;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw new RuntimeException('Migration ' . $key . '/' . $name . ' fehlgeschlagen: ' . $e->getMessage(), 0, $e);
            }
        }
        return $n;
    }
}

final class Updater
{
    private const MAX_UPLOAD = 104857600;
    private string $base;

    public function __construct()
    {
        $this->base = Env::base();
    }

    public static function inMaintenance(): bool
    {
        $f = Env::base() . '/shared/maintenance.flag';
        return is_file($f) && (time() - (int)@filemtime($f)) < 1800;
    }

    public function dir(string $sub): string
    {
        $d = $this->base . '/' . $sub;
        if (!is_dir($d) && !mkdir($d, 0750, true) && !is_dir($d)) {
            throw new RuntimeException('Verzeichnis nicht anlegbar: ' . $sub);
        }
        return $d;
    }

    public function currentVersion(): string
    {
        $f = $this->base . '/current/VERSION';
        return is_readable($f) ? trim((string)file_get_contents($f)) : '0.0.0';
    }

    private function newId(): string
    {
        $b = bin2hex(random_bytes(16));
        return substr($b, 0, 8) . '-' . substr($b, 8, 4) . '-4' . substr($b, 13, 3) . '-'
            . '89ab'[random_int(0, 3)] . substr($b, 17, 3) . '-' . substr($b, 20, 12);
    }

    public function save(array $job): void
    {
        $p = $this->dir('shared/updates') . '/' . $job['id'] . '.json';
        file_put_contents($p . '.tmp', json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        rename($p . '.tmp', $p);
    }

    public function load(string $id): ?array
    {
        if (!preg_match('/^[0-9a-f-]{36}$/', $id)) {
            return null;
        }
        $p = $this->dir('shared/updates') . '/' . $id . '.json';
        if (!is_readable($p)) {
            return null;
        }
        $j = json_decode((string)file_get_contents($p), true);
        return is_array($j) ? $j : null;
    }

    public function step(array &$job, string $state, string $msg): void
    {
        $job['state'] = $state;
        $job['message'] = $msg;
        $this->save($job);
    }

    public function finish(array &$job, string $state, string $msg): void
    {
        $job['finished_at'] = date('c');
        $this->step($job, $state, $msg);
    }

    public function lastUpdate(): ?string
    {
        $best = null;
        foreach (glob($this->dir('shared/updates') . '/*.json') ?: [] as $f) {
            $j = json_decode((string)file_get_contents($f), true);
            if (is_array($j) && ($j['state'] ?? '') === 'done' && isset($j['finished_at'])
                && ($best === null || $j['finished_at'] > $best)) {
                $best = $j['finished_at'];
            }
        }
        return $best;
    }

    /** @return resource|null */
    public function lock()
    {
        $h = fopen($this->dir('shared/updates') . '/lock', 'c');
        return ($h !== false && flock($h, LOCK_EX | LOCK_NB)) ? $h : null;
    }

    /**
     * Nimmt Paket und Signatur aus dem Upload entgegen, prüft beides und legt einen Job an.
     * Testmodus: Mit UPDATE_REQUIRE_SIGNATURE=false in der .env entfällt die Signatur (nur für Tests, nie im Echtbetrieb).
     */
    public function prepare(string $type, ?string $actor): array
    {
        $pkg = $_FILES['package'] ?? null;
        $sig = $_FILES['signature'] ?? null;
        $needSig = Env::get('UPDATE_REQUIRE_SIGNATURE', 'true') !== 'false';
        foreach ($needSig ? [$pkg, $sig] : [$pkg] as $f) {
            if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                || !is_uploaded_file((string)$f['tmp_name'])) {
                throw new PackageException($needSig
                    ? 'Upload unvollständig: package und signature sind erforderlich'
                    : 'Upload unvollständig: package ist erforderlich');
            }
        }
        if ($pkg['size'] > self::MAX_UPLOAD || ($needSig && $sig['size'] > 4096)) {
            throw new PackageException('Datei zu groß');
        }
        $id = $this->newId();
        $dir = $this->dir('shared/updates');
        $zip = $dir . '/' . $id . '.zip';
        $sigPath = $dir . '/' . $id . '.sig';
        if (!move_uploaded_file($pkg['tmp_name'], $zip) || ($needSig && !move_uploaded_file($sig['tmp_name'], $sigPath))) {
            throw new RuntimeException('Upload konnte nicht gespeichert werden');
        }
        try {
            if ($needSig) {
                Packages::verifySignature($zip, $sigPath);
            }
            $m = Packages::manifest($zip);
            Packages::validateManifest($m, $type);
            if ($type === 'core') {
                $cur = $this->currentVersion();
                if (!version_compare($m['version'], $cur, '>')) {
                    throw new PackageException('Version ' . $m['version'] . ' ist nicht neuer als ' . $cur);
                }
                if (isset($m['min_version']) && version_compare($cur, (string)$m['min_version'], '<')) {
                    throw new PackageException('Zuerst Version ' . $m['min_version'] . ' einspielen (aktuell ' . $cur . ')');
                }
            }
            if (isset($m['requires_php']) && version_compare(PHP_VERSION, (string)$m['requires_php'], '<')) {
                throw new PackageException('PHP ' . $m['requires_php'] . ' oder neuer erforderlich');
            }
        } catch (Throwable $e) {
            @unlink($zip);
            @unlink($sigPath);
            throw $e instanceof PackageException ? $e : new PackageException($e->getMessage());
        }
        $job = [
            'id' => $id,
            'kind' => $type,
            'module' => $type === 'module' ? $m['key'] : null,
            'target_version' => $m['version'],
            'state' => 'verified',
            'message' => $needSig ? 'Signatur geprüft' : 'Ohne Signaturprüfung (Testmodus)',
            'started_at' => date('c'),
            'finished_at' => null,
            'actor' => $actor,
            'previous_release' => null,
            'release' => null,
            'backup' => null,
        ];
        $this->save($job);
        return $job;
    }

    /** Spielt ein geprüftes Core-Paket ein. Bei Fehlern wird zurückgesetzt (Symlink und, falls nötig, Datenbank). */
    public function apply(string $id): void
    {
        $job = $this->load($id);
        if ($job === null || $job['kind'] !== 'core' || $job['state'] !== 'verified') {
            return;
        }
        $lock = $this->lock();
        if ($lock === null) {
            $this->finish($job, 'failed', 'Ein anderes Update läuft bereits');
            return;
        }
        $zip = $this->dir('shared/updates') . '/' . $id . '.zip';
        $release = null;
        $prev = null;
        $migrated = false;
        $switched = false;
        try {
            $m = Packages::manifest($zip);
            $this->step($job, 'backup', 'Datenbank-Backup wird erstellt');
            $job['backup'] = $this->backup($m['version']);
            $this->step($job, 'applying', 'Dateien werden entpackt');
            $release = $this->dir('releases') . '/r' . date('YmdHis') . '-' . $m['version'];
            $job['release'] = $release;
            Packages::extract($zip, $release, $m['files'], ['manifest.json']);
            $cur = $this->base . '/current';
            $real = is_link($cur) ? realpath($cur) : false;
            $prev = $real === false ? null : $real;
            $job['previous_release'] = $prev;
            $this->maintenance(true);
            $this->step($job, 'migrating', 'Datenbank wird migriert');
            $migrated = true;
            $order = isset($m['migration_order']) && is_array($m['migration_order']) ? $m['migration_order'] : null;
            Migrations::run($release . '/migrations', $order);
            $this->switchTo($release);
            $switched = true;
            $this->step($job, 'health_check', 'Funktionsprüfung läuft');
            if (!$this->health()) {
                throw new RuntimeException('Funktionsprüfung fehlgeschlagen');
            }
            $this->maintenance(false);
            $this->prune();
            $this->finish($job, 'done', 'Version ' . $m['version'] . ' ist aktiv');
            Audit::log($job['actor'], 'update_done', 'system', $id, ['version' => $m['version']]);
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            try {
                if ($switched && $prev !== null) {
                    $this->switchTo($prev);
                }
                if ($migrated && !empty($job['backup'])) {
                    $this->restore($job['backup']);
                    $msg .= ' - Datenbank aus Backup wiederhergestellt';
                }
            } catch (Throwable $e2) {
                $msg .= ' - Rollback unvollständig: ' . $e2->getMessage();
            }
            if (!$switched && $release !== null) {
                Packages::rrmdir($release);
            }
            $this->maintenance(false);
            $this->finish($job, ($switched || $migrated) ? 'rolled_back' : 'failed', $msg);
            try {
                Audit::log($job['actor'], 'update_failed', 'system', $id, ['error' => $msg]);
            } catch (Throwable) {
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Setzt die aktuell aktive Version auf den Vorgänger zurück (Datenbank bleibt unverändert, Migrationen sind nur vorwärts). */
    public function rollback(string $id, ?string $actor): array
    {
        $job = $this->load($id);
        $prev = $job['previous_release'] ?? null;
        if ($job === null || ($job['kind'] ?? '') !== 'core' || ($job['state'] ?? '') !== 'done'
            || !is_string($prev) || !is_dir($prev)) {
            throw new PackageException('Für dieses Update ist kein Rollback möglich', 409);
        }
        $cur = realpath($this->base . '/current');
        if ($cur === false || $cur !== realpath((string)$job['release'])) {
            throw new PackageException('Nur die aktuell aktive Version kann zurückgesetzt werden', 409);
        }
        $lock = $this->lock();
        if ($lock === null) {
            throw new PackageException('Ein anderes Update läuft bereits', 409);
        }
        try {
            $this->switchTo($prev);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $new = [
            'id' => $this->newId(),
            'kind' => 'rollback',
            'module' => null,
            'target_version' => trim((string)@file_get_contents($prev . '/VERSION')) ?: 'unbekannt',
            'state' => 'done',
            'message' => 'Zurückgesetzt auf ' . basename($prev),
            'started_at' => date('c'),
            'finished_at' => date('c'),
            'actor' => $actor,
        ];
        $this->save($new);
        Audit::log($actor, 'update_rollback', 'system', $new['id'], ['from' => $id]);
        return $new;
    }

    public function backup(string $label): string
    {
        $d = $this->dir('shared/backups');
        $f = $d . '/pre-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $label) . '-' . date('YmdHis') . '.dump';
        $c = Db::conn();
        $this->run(['/usr/bin/pg_dump', '-Fc', '-h', $c['host'], '-p', (string)$c['port'], '-U', $c['user'], '-f', $f, $c['name']], $c['pass']);
        chmod($f, 0600);
        $all = glob($d . '/pre-*.dump') ?: [];
        rsort($all);
        foreach (array_slice($all, 5) as $old) {
            @unlink($old);
        }
        return $f;
    }

    public function restore(string $file): void
    {
        $c = Db::conn();
        $this->run(['/usr/bin/pg_restore', '--clean', '--if-exists', '--no-owner', '-h', $c['host'], '-p', (string)$c['port'],
            '-U', $c['user'], '-d', $c['name'], $file], $c['pass']);
    }

    private function run(array $cmd, string $pgPassword): void
    {
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            ['PGPASSWORD' => $pgPassword, 'PATH' => '/usr/bin:/bin', 'LANG' => 'C']);
        if (!is_resource($p)) {
            throw new RuntimeException('Prozess nicht startbar: ' . basename($cmd[0]));
        }
        stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($p) !== 0) {
            throw new RuntimeException(basename($cmd[0]) . ' fehlgeschlagen: ' . trim((string)$err));
        }
    }

    private function maintenance(bool $on): void
    {
        $f = $this->base . '/shared/maintenance.flag';
        if ($on) {
            file_put_contents($f, (string)time());
        } else {
            @unlink($f);
        }
    }

    private function switchTo(string $target): void
    {
        $tmp = $this->base . '/current.tmp';
        @unlink($tmp);
        if (!symlink($target, $tmp) || !rename($tmp, $this->base . '/current')) {
            throw new RuntimeException('Symlink current konnte nicht umgeschaltet werden');
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    private function health(): bool
    {
        $ctx = stream_context_create(['http' => [
            'timeout' => 10,
            'ignore_errors' => true,
            'header' => ['Host: ' . Env::get('APP_HOST', 'localhost')],
        ]]);
        for ($i = 0; $i < 10; $i++) {
            $r = @file_get_contents('http://127.0.0.1/api/v1/health', false, $ctx);
            $j = $r === false ? null : json_decode($r, true);
            if (is_array($j) && ($j['status'] ?? '') === 'ok') {
                return true;
            }
            sleep(1);
        }
        return false;
    }

    private function prune(): void
    {
        $current = realpath($this->base . '/current');
        $all = glob($this->dir('releases') . '/r*', GLOB_ONLYDIR) ?: [];
        rsort($all);
        $kept = 0;
        foreach ($all as $d) {
            if (realpath($d) === $current || $kept < 3) {
                $kept++;
                continue;
            }
            Packages::rrmdir($d);
        }
    }
}
