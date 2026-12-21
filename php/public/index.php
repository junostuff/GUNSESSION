<?php
declare(strict_types=1);

use Schiessbuch\AccountRoutes;
use Schiessbuch\Channel;
use Schiessbuch\CoreRoutes;
use Schiessbuch\Env;
use Schiessbuch\GastRoutes;
use Schiessbuch\GithubUpdate;
use Schiessbuch\Http;
use Schiessbuch\Modules;
use Schiessbuch\ProfileRoutes;
use Schiessbuch\Request;
use Schiessbuch\Router;
use Schiessbuch\ScopedRouter;
use Schiessbuch\Setup;
use Schiessbuch\SystemRoutes;
use Schiessbuch\Tenancy;
use Schiessbuch\Theme;
use Schiessbuch\Updater;

$src = __DIR__ . '/../src/';
foreach (['Support', 'Router', 'Auth', 'Packages', 'Updater', 'Modules', 'Routes', 'Account', 'GithubUpdate', 'Setup', 'Channel', 'License', 'Tenancy', 'Theme', 'Profile', 'Gast'] as $f) {
    require_once $src . $f . '.php';
}

set_exception_handler(static function (Throwable $e): void {
    error_log((string)$e);
    Http::error(500, 'internal_error', 'Interner Fehler');
});

Env::load();
Channel::applyDefaults();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$rawPath = rtrim((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');

if ($method === 'GET' && $rawPath === '/setup') {
    Setup::page();
}

$path = rtrim((string)preg_replace('#^/api/v1#', '', $rawPath), '/');
if ($path === '') {
    $path = '/';
}

if (Tenancy::enabled()) {
    // Funktionsprüfung ohne Mandant (Updater, Installer): Modulliste aus dem Dateisystem.
    if ($method === 'GET' && $path === '/health') {
        $mods = [];
        foreach (glob(Env::base() . '/shared/modules/*/current', GLOB_ONLYDIR) ?: [] as $d) {
            $mods[] = basename(dirname($d));
        }
        Http::json(200, ['status' => 'ok', 'version' => (new Updater())->currentVersion(), 'modules' => $mods, 'tenancy' => 'multi']);
    }
    if (Tenancy::boot((string)($_SERVER['HTTP_HOST'] ?? '')) === null) {
        Http::error(404, 'unknown_tenant', 'Unbekannter Verein');
    }
    if (!Tenancy::isPlatform() && Tenancy::platformOnly($method, $path)) {
        Http::error(403, 'platform_only', 'Nur im Betreiber-Bereich verfügbar');
    }
    Channel::applyTenant();
}

if ($method === 'GET' && $path === '/health') {
    Http::json(200, [
        'status' => 'ok',
        'version' => (new Updater())->currentVersion(),
        'modules' => array_keys(Modules::enabledPaths()),
    ]);
}

if (Updater::inMaintenance() && !($method === 'GET' && str_starts_with($path, '/system/updates/'))) {
    Http::error(503, 'maintenance', 'Wartungsmodus: Ein Update läuft');
}

$router = new Router();
// AccountRoutes zuerst: ersetzt den Passwortwechsel aus CoreRoutes (die erste passende Route gewinnt).
AccountRoutes::register($router);
CoreRoutes::register($router);
SystemRoutes::register($router);
GithubUpdate::register($router);
Channel::register($router);
Setup::register($router);
Tenancy::register($router);
Theme::register($router);
ProfileRoutes::register($router);
GastRoutes::register($router);

// Oberflächen-Skripte der aktiven Module (ui.js im Modulordner), von der Weboberfläche nach der Anmeldung geladen.
$router->add('GET', '/modules/ui', static function (Request $req): array {
    $out = [];
    foreach (Modules::all() as $m) {
        $dir = Modules::root() . '/' . $m['key'] . '/current';
        if ($m['enabled'] && is_file($dir . '/ui.js')) {
            $out[] = ['key' => $m['key'], 'script' => '/api/v1/' . $m['key'] . '/ui.js?v=' . rawurlencode($m['version'])];
        }
    }
    return $out;
}, 'user');

// Module: <Modulordner>/<key>/current/module.php liefert eine Funktion function (ScopedRouter $r): void.
// Ein defektes Modul wird protokolliert und übersprungen, der Kern bleibt erreichbar.
foreach (Modules::enabledPaths() as $key => $dir) {
    $file = $dir . '/module.php';
    if (!is_file($file)) {
        continue;
    }
    try {
        $register = require $file;
        if (is_callable($register)) {
            $register(new ScopedRouter($router, $key));
        }
    } catch (Throwable $e) {
        error_log('Modul ' . $key . ' konnte nicht geladen werden: ' . $e->getMessage());
    }
}

$router->dispatch(new Request($method, $path, $_GET));
