<?php
declare(strict_types=1);

namespace Schiessbuch;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Update und Modulauswahl direkt aus dem GitHub-Repository. Es gibt keine Signaturprüfung: Vertraut wird TLS und dem Repo.
 * Im Mehrmandanten-Betrieb installiert jeder Verein seine Module selbst; der Update-Stand wird je Verein geführt,
 * das Kern-Update bleibt dem Betreiber-Mandanten vorbehalten. Der Betreiber kann den Zweig (Kanal) wechseln;
 * ist die Version im Zweig älter als die installierte, ist das ein Downgrade, das ausdrücklich bestätigt werden muss.
 * Die Version eines Moduls steht in modules/<key>/VERSION. Fehlt die Datei oder ist ihre Version nicht höher als die
 * installierte, wird wie bisher die Patch-Stelle hochgezählt.
 */
final class GithubUpdate
{
    private const MAX_TGZ = 52428800;
    private const VERSION_RE = '/^[0-9]+[.][0-9]+[.][0-9]+(-[0-9A-Za-z.]+)?$/';

    private static function repo(): string
    {
        $r = Env::get('UPDATE_GITHUB_REPO', 'junostuff/GUNSESSION') ?? '';
        if (!preg_match('#^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$#', $r)) {
            throw new PackageException('UPDATE_GITHUB_REPO ist ungültig');
        }
        return $r;
    }

    private static function branch(): string
    {
        $b = Env::get('UPDATE_GITHUB_BRANCH', 'main') ?? '';
        if (!preg_match('#^[A-Za-z0-9._/-]+$#', $b) || str_contains($b, '..')) {
            throw new PackageException('UPDATE_GITHUB_BRANCH ist ungültig');
        }
        return $b;
    }

    /** Zweig nur für diese Anfrage wählen (Betreiber und Einzelbetrieb). Ungültige Werte werden ignoriert. */
    private static function useChannel(mixed $c): ?string
    {
        if (!is_string($c) || !in_array($c, Channel::ALL, true)) {
            return null;
        }
        if (Tenancy::enabled() && !Tenancy::isPlatform()) {
            return null;
        }
        Env::override('UPDATE_GITHUB_BRANCH', $c);
        return $c;
    }

    private static function stateFile(): string
    {
        $t = Tenancy::current();
        $suffix = ($t !== null && !$t['is_platform']) ? '-' . $t['slug'] : '';
        return Env::base() . '/shared/update-state' . $suffix . '.json';
    }

    private static function state(): array
    {
        $f = self::stateFile();
        $s = is_readable($f) ? json_decode((string)file_get_contents($f), true) : null;
        return is_array($s) ? $s : [];
    }

    private static function saveState(string $kind, ?string $key, string $hash): void
    {
        $s = self::state();
        if ($kind === 'core') {
            $s['core'] = $hash;
        } else {
            $s['modules'][(string)$key] = $hash;
        }
        file_put_contents(self::stateFile(), json_encode($s, JSON_PRETTY_PRINT), LOCK_EX);
        @chmod(self::stateFile(), 0640);
    }

    /** Lädt das Repo als Tarball und entpackt es in einen temporären Ordner. */
    private static function fetch(Updater $u): string
    {
        $root = $u->dir('shared/updates') . '/src-' . bin2hex(random_bytes(6));
        $tgz = $root . '.tgz';
        $ctx = stream_context_create(['http' => [
            'timeout' => 40,
            'follow_location' => 1,
            'max_redirects' => 5,
            'header' => "User-Agent: schiessbuch-updater\r\nAccept: application/vnd.github+json\r\n",
        ]]);
        $data = @file_get_contents('https://api.github.com/repos/' . self::repo() . '/tarball/' . self::branch(), false, $ctx);
        if ($data === false || $data === '' || strlen($data) > self::MAX_TGZ) {
            throw new PackageException('GitHub ist nicht erreichbar, das Repository ist nicht öffentlich oder der Zweig ' . self::branch() . ' existiert nicht');
        }
        file_put_contents($tgz, $data);
        unset($data);
        if (!mkdir($root, 0750, true) && !is_dir($root)) {
            @unlink($tgz);
            throw new RuntimeException('Arbeitsordner nicht anlegbar');
        }
        $p = proc_open(['/usr/bin/tar', '-xzf', $tgz, '-C', $root, '--strip-components=1'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => '/usr/bin:/bin', 'LANG' => 'C']);
        $rc = 1;
        if (is_resource($p)) {
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $rc = proc_close($p);
        }
        @unlink($tgz);
        if ($rc !== 0 || !is_file($root . '/VERSION') || !is_dir($root . '/php/src')) {
            Packages::rrmdir($root);
            throw new PackageException('Repository-Inhalt konnte nicht gelesen werden');
        }
        return $root;
    }

    private static function treeHash(string $root, array $dirs): string
    {
        $h = [];
        foreach ($dirs as $d) {
            $p = rtrim($root . '/' . $d, '/');
            if (!is_dir($p)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && !$f->isLink()) {
                    $h[substr($f->getPathname(), strlen($root) + 1)] = hash_file('sha256', $f->getPathname());
                }
            }
        }
        ksort($h);
        return hash('sha256', (string)json_encode($h));
    }

    private static function bump(string $v): string
    {
        [$a, $b, $c] = array_map('intval', explode('.', explode('-', $v)[0]));
        return $a . '.' . $b . '.' . ($c + 1);
    }

    /** Version aus modules/<key>/VERSION, oder null, wenn die Datei fehlt oder ungültig ist. */
    private static function moduleVersion(string $dir): ?string
    {
        $f = $dir . '/VERSION';
        if (!is_file($f)) {
            return null;
        }
        $v = trim((string)file_get_contents($f));
        return preg_match(self::VERSION_RE, $v) ? $v : null;
    }

    /**
     * Vergleicht das Repo mit dem installierten Stand. core.direction: upgrade (Repo neuer), downgrade (Repo älter,
     * dann ist nur downgrade_to gesetzt), rebuild (gleiche Version, anderer Code) oder current.
     */
    private static function plan(Updater $u, string $src): array
    {
        $state = self::state();
        $repoV = trim((string)file_get_contents($src . '/VERSION'));
        if (!preg_match(self::VERSION_RE, $repoV)) {
            throw new PackageException('VERSION im Repository ist ungültig');
        }
        $cur = $u->currentVersion();
        $coreHash = self::treeHash($src, ['php', 'web', 'migrations']);
        $target = null;
        $down = null;
        $dir = 'current';
        $cmp = version_compare($repoV, $cur);
        if ($cmp > 0) {
            $target = $repoV;
            $dir = 'upgrade';
        } elseif ($cmp < 0) {
            $down = $repoV;
            $dir = 'downgrade';
        } elseif (($state['core'] ?? '') !== $coreHash) {
            $target = self::bump($cur);
            $dir = 'rebuild';
        }

        $installed = [];
        foreach (Modules::all() as $m) {
            $installed[$m['key']] = $m;
        }
        $mods = [];
        foreach (glob($src . '/modules/*', GLOB_ONLYDIR) ?: [] as $dirM) {
            $key = basename($dirM);
            if (!preg_match('/^[a-z][a-z0-9_]{1,30}$/', $key) || !is_file($dirM . '/module.php')) {
                continue;
            }
            $hash = self::treeHash($dirM, ['']);
            $inst = $installed[$key] ?? null;
            $fileV = self::moduleVersion($dirM);
            if ($inst === null) {
                $status = 'new';
                $t = $fileV ?? '1.0.0';
            } elseif (($state['modules'][$key] ?? '') !== $hash) {
                $status = 'update';
                $t = ($fileV !== null && version_compare($fileV, $inst['version'], '>')) ? $fileV : self::bump($inst['version']);
            } else {
                $status = 'current';
                $t = null;
            }
            $mods[$key] = ['key' => $key, 'installed' => $inst['version'] ?? null, 'status' => $status, 'target' => $t, 'hash' => $hash];
        }
        return [
            'core' => ['installed' => $cur, 'available' => $repoV, 'target' => $target, 'downgrade_to' => $down, 'direction' => $dir, 'hash' => $coreHash],
            'modules' => $mods,
        ];
    }

    private static function makeJob(Updater $u, string $type, string $root, array $dirs, string $version, ?string $module, ?string $actor, array $extra): array
    {
        $files = [];
        foreach ($dirs as $d) {
            $p = rtrim($root . '/' . $d, '/');
            if (!is_dir($p)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!$f->isFile() || $f->isLink()) {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
                if (preg_match('#(^|/)(\.git|__pycache__|node_modules|dist)(/|$)#', $rel)
                    || preg_match('#[.](pyc|key)$#', $rel) || basename($rel) === '.env') {
                    continue;
                }
                if (!preg_match('#^[A-Za-z0-9._/-]+$#', $rel)) {
                    throw new PackageException('Unzulässiger Dateiname: ' . $rel);
                }
                $files[$rel] = $f->getPathname();
            }
        }
        if ($files === []) {
            throw new PackageException('Keine Dateien gefunden');
        }
        ksort($files);
        $hashes = [];
        foreach ($files as $rel => $abs) {
            $hashes[$rel] = hash_file('sha256', $abs);
        }
        $versionFile = null;
        if ($type === 'core') {
            $versionFile = $version . PHP_EOL;
            $hashes['VERSION'] = hash('sha256', $versionFile);
            ksort($hashes);
        }
        $manifest = ['type' => $type, 'version' => $version, 'requires_php' => '8.2', 'created_at' => date('c'), 'files' => $hashes] + $extra;

        $b = bin2hex(random_bytes(16));
        $id = substr($b, 0, 8) . '-' . substr($b, 8, 4) . '-4' . substr($b, 13, 3) . '-a' . substr($b, 17, 3) . '-' . substr($b, 20, 12);
        $zipPath = $u->dir('shared/updates') . '/' . $id . '.zip';
        $z = new ZipArchive();
        if ($z->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('ZIP konnte nicht erstellt werden');
        }
        foreach ($files as $rel => $abs) {
            $z->addFile($abs, $rel);
            $z->setExternalAttributesName($rel, ZipArchive::OPSYS_UNIX, 0100644 << 16);
        }
        if ($versionFile !== null) {
            $z->addFromString('VERSION', $versionFile);
        }
        $z->addFromString('manifest.json', (string)json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $z->close();
        Packages::validateManifest(Packages::manifest($zipPath), $type);

        $job = [
            'id' => $id,
            'kind' => $type,
            'module' => $module,
            'target_version' => $version,
            'state' => 'verified',
            'message' => 'Aus GitHub-Repository ' . self::repo() . ', Zweig ' . self::branch() . ' (ohne Signaturprüfung)',
            'started_at' => date('c'),
            'finished_at' => null,
            'actor' => $actor,
            'previous_release' => null,
            'release' => null,
            'backup' => null,
        ];
        $u->save($job);
        return $job;
    }

    private static function view(array $j): array
    {
        return array_intersect_key($j, array_flip(['id', 'kind', 'target_version', 'state', 'message', 'started_at', 'finished_at']));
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
        $r->add('GET', '/system/repo', static function (Request $req): array {
            self::useChannel($req->query['channel'] ?? null);
            $u = new Updater();
            $src = self::fetch($u);
            try {
                $p = self::plan($u, $src);
            } finally {
                Packages::rrmdir($src);
            }
            unset($p['core']['hash']);
            if (Tenancy::enabled() && !Tenancy::isPlatform()) {
                $p['core']['target'] = null;
                $p['core']['downgrade_to'] = null;
                $p['core']['direction'] = 'current';
            }
            return [
                'repo' => self::repo(),
                'branch' => self::branch(),
                'core' => $p['core'],
                'modules' => array_values(array_map(static function (array $m): array {
                    unset($m['hash']);
                    return $m;
                }, $p['modules'])),
            ];
        }, 'admin');

        $r->add('POST', '/system/repo/core', static function (Request $req): never {
            $ch = self::useChannel($req->json()['channel'] ?? null);
            $u = new Updater();
            $src = self::fetch($u);
            $down = false;
            try {
                $p = self::plan($u, $src);
                $target = $p['core']['target'];
                if ($target === null && $p['core']['downgrade_to'] !== null) {
                    if (($req->json()['downgrade'] ?? false) !== true) {
                        throw new PackageException('Der Zweig ' . self::branch() . ' enthält die ältere Version ' . $p['core']['downgrade_to']
                            . '. Ein Downgrade muss ausdrücklich bestätigt werden.', 409);
                    }
                    $target = $p['core']['downgrade_to'];
                    $down = true;
                }
                if ($target === null) {
                    throw new PackageException('Der Kern ist bereits aktuell', 409);
                }
                $job = self::makeJob($u, 'core', $src, ['php', 'web', 'migrations'], $target, null, $req->user['id'], []);
            } finally {
                Packages::rrmdir($src);
            }
            Audit::log($req->user['id'], 'repo_update_core', 'system', $job['id'], ['version' => $target, 'downgrade' => $down, 'branch' => self::branch()]);
            Http::send(202, self::view($job));
            $hash = $p['core']['hash'];
            self::afterResponse(static function () use ($u, $job, $hash, $ch): void {
                $u->apply($job['id']);
                $j = $u->load($job['id']);
                if (($j['state'] ?? '') === 'done') {
                    self::saveState('core', null, $hash);
                    if ($ch !== null) {
                        try {
                            Env::set('UPDATE_CHANNEL', $ch);
                            Env::set('UPDATE_GITHUB_BRANCH', $ch);
                        } catch (Throwable $e) {
                            error_log('Update-Kanal nicht speicherbar: ' . $e->getMessage());
                        }
                    }
                }
            });
            exit;
        }, 'admin');

        $r->add('POST', '/system/repo/modules/{key}', static function (Request $req, array $params): never {
            $key = (string)$params['key'];
            if (!preg_match('/^[a-z][a-z0-9_]{1,30}$/', $key)) {
                throw new PackageException('Modul-Key ungültig', 404);
            }
            $u = new Updater();
            $src = self::fetch($u);
            try {
                $p = self::plan($u, $src);
                $m = $p['modules'][$key] ?? null;
                if ($m === null) {
                    throw new PackageException('Modul nicht im Repository gefunden', 404);
                }
                if ($m['status'] === 'current') {
                    throw new PackageException('Das Modul ist bereits aktuell', 409);
                }
                $job = self::makeJob($u, 'module', $src . '/modules/' . $key, [''], (string)$m['target'], $key, $req->user['id'],
                    ['key' => $key, 'depends' => [], 'min_core' => $u->currentVersion()]);
            } finally {
                Packages::rrmdir($src);
            }
            Audit::log($req->user['id'], 'repo_update_module', 'system', $job['id'], ['module' => $key, 'version' => $m['target']]);
            Http::send(202, self::view($job));
            $hash = $m['hash'];
            self::afterResponse(static function () use ($u, $job, $key, $hash): void {
                Modules::apply($u, $job['id']);
                $j = $u->load($job['id']);
                if (($j['state'] ?? '') === 'done') {
                    self::saveState('module', $key, $hash);
                }
            });
            exit;
        }, 'admin');
    }
}
