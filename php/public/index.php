<?php
declare(strict_types=1);

use Schiessbuch\Audit;
use Schiessbuch\Auth;
use Schiessbuch\Db;
use Schiessbuch\Env;
use Schiessbuch\Http;
use Schiessbuch\Modules;
use Schiessbuch\PackageException;
use Schiessbuch\Updater;

$src = __DIR__ . '/../src/';
foreach (['Support', 'Packages', 'Updater', 'Modules'] as $f) {
    require_once $src . $f . '.php';
}

set_exception_handler(static function (Throwable $e): void {
    error_log((string)$e);
    Http::error(500, 'internal_error', 'Interner Fehler');
});

Env::load();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = rtrim((string)preg_replace('#^/api/v1#', '', $path), '/');
if ($path === '') {
    $path = '/';
}

if ($method === 'GET' && $path === '/health') {
    Http::json(200, [
        'status' => 'ok',
        'version' => (new Updater())->currentVersion(),
        'modules' => array_keys(Modules::enabledPaths()),
    ]);
}

if (!str_starts_with($path, '/system')) {
    Http::error(404, 'not_found', 'Nicht gefunden');
}
if (Updater::inMaintenance() && !($method === 'GET' && str_starts_with($path, '/system/updates/'))) {
    Http::error(503, 'maintenance', 'Wartungsmodus: Ein Update läuft');
}

$admin = Auth::admin();
$updater = new Updater();

$view = static fn(array $j): array => array_intersect_key(
    $j,
    array_flip(['id', 'kind', 'target_version', 'state', 'message', 'started_at', 'finished_at'])
);
$runAfterResponse = static function (callable $fn): void {
    ignore_user_abort(true);
    set_time_limit(900);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    $fn();
};
$body = static function (): array {
    $d = json_decode((string)file_get_contents('php://input'), true);
    return is_array($d) ? $d : [];
};

try {
    if ($method === 'GET' && $path === '/system/info') {
        Http::json(200, [
            'version' => $updater->currentVersion(),
            'php_version' => PHP_VERSION,
            'db_version' => (string)Db::pdo()->query('SHOW server_version')->fetchColumn(),
            'modules' => Modules::all(),
            'last_update_at' => $updater->lastUpdate(),
        ]);
    }

    if ($method === 'POST' && $path === '/system/updates') {
        $job = $updater->prepare('core', $admin['id']);
        Audit::log($admin['id'], 'update_upload', 'system', $job['id'], ['version' => $job['target_version']]);
        Http::send(202, $view($job));
        $runAfterResponse(static fn() => $updater->apply($job['id']));
        exit;
    }

    if (preg_match('#^/system/updates/([0-9a-f-]{36})$#', $path, $m) && $method === 'GET') {
        $job = $updater->load($m[1]);
        $job === null ? Http::error(404, 'not_found', 'Update nicht gefunden') : Http::json(200, $view($job));
    }

    if (preg_match('#^/system/updates/([0-9a-f-]{36})/rollback$#', $path, $m) && $method === 'POST') {
        $new = $updater->rollback($m[1], $admin['id']);
        Http::json(202, $view($new));
    }

    if ($method === 'GET' && $path === '/system/modules') {
        Http::json(200, Modules::all());
    }

    if ($method === 'POST' && $path === '/system/modules') {
        $job = $updater->prepare('module', $admin['id']);
        Audit::log($admin['id'], 'module_upload', 'system', $job['id'], ['module' => $job['module'], 'version' => $job['target_version']]);
        Http::send(202, $view($job));
        $runAfterResponse(static fn() => Modules::apply($updater, $job['id']));
        exit;
    }

    if (preg_match('#^/system/modules/([a-z][a-z0-9_]{1,30})$#', $path, $m)) {
        if ($method === 'PUT') {
            $enabled = $body()['enabled'] ?? null;
            if (!is_bool($enabled)) {
                Http::error(422, 'validation_error', 'enabled muss true oder false sein');
            }
            $mod = Modules::setEnabled($m[1], $enabled);
            Audit::log($admin['id'], $enabled ? 'module_enable' : 'module_disable', 'module', $m[1]);
            Http::json(200, $mod);
        }
        if ($method === 'DELETE') {
            Modules::remove($m[1]);
            Audit::log($admin['id'], 'module_remove', 'module', $m[1]);
            Http::json(204);
        }
    }

    Http::error(404, 'not_found', 'Nicht gefunden');
} catch (PackageException $e) {
    $c = $e->getCode();
    $http = in_array($c, [404, 409], true) ? $c : 422;
    Http::error($http, $c === 404 ? 'not_found' : ($c === 409 ? 'conflict' : 'validation_error'), $e->getMessage());
}
