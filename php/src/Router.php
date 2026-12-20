<?php
declare(strict_types=1);

namespace Schiessbuch;

final class Request
{
    /** @var array{id:string,email:string,first_name:string,last_name:string,member_no:?string,role:string,status:string}|null */
    public ?array $user = null;
    public ?string $deviceId = null;
    private ?array $json = null;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
    ) {
    }

    public function json(): array
    {
        if ($this->json === null) {
            $d = json_decode((string)file_get_contents('php://input'), true);
            $this->json = is_array($d) ? $d : [];
        }
        return $this->json;
    }

    public function ip(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? '?');
    }

    /** Pflichtfeld als Text aus dem JSON-Body. */
    public function str(string $key, int $min = 1, int $max = 255, bool $trim = true): string
    {
        $v = $this->json()[$key] ?? null;
        if (!is_string($v)) {
            Http::error(422, 'validation_error', $key . ' fehlt oder ist ungültig');
        }
        if ($trim) {
            $v = trim($v);
        }
        $len = mb_strlen($v);
        if ($len < $min || $len > $max) {
            Http::error(422, 'validation_error', $key . ': ' . $min . ' bis ' . $max . ' Zeichen erforderlich');
        }
        return $v;
    }

    /** Optionales Textfeld, leer wird zu null. */
    public function optStr(string $key, int $max = 255): ?string
    {
        $v = $this->json()[$key] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v) || mb_strlen($v) > $max) {
            Http::error(422, 'validation_error', $key . ' ist ungültig (maximal ' . $max . ' Zeichen)');
        }
        $v = trim($v);
        return $v === '' ? null : $v;
    }
}

final class Router
{
    /** @var list<array{0:string,1:string,2:callable,3:?string}> */
    private array $routes = [];

    /**
     * @param ?string $access null = öffentlich, 'user' = angemeldet, 'staff' = Beauftragte und Betreiber, 'admin' = Betreiber
     * Der Handler liefert ein Array (200), null (204) oder beendet selbst über Http::json().
     */
    public function add(string $method, string $pattern, callable $handler, ?string $access = null): void
    {
        $rx = '#^' . preg_replace('#[{]([a-z_]+)[}]#', '(?P<$1>[^/]+)', $pattern) . '$#';
        $this->routes[] = [$method, $rx, $handler, $access];
    }

    public function dispatch(Request $req): void
    {
        $pathMatched = false;
        foreach ($this->routes as [$method, $rx, $handler, $access]) {
            if (!preg_match($rx, $req->path, $m)) {
                continue;
            }
            $pathMatched = true;
            if ($method !== $req->method) {
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            $this->guard($req, $access);
            try {
                $res = $handler($req, $params);
            } catch (PackageException $e) {
                $c = $e->getCode();
                $http = in_array($c, [404, 409], true) ? $c : 422;
                Http::error($http, $c === 404 ? 'not_found' : ($c === 409 ? 'conflict' : 'validation_error'), $e->getMessage());
            }
            $res === null ? Http::json(204) : Http::json(200, $res);
        }
        if ($pathMatched) {
            Http::error(405, 'method_not_allowed', 'Methode nicht erlaubt');
        }
        Http::error(404, 'not_found', 'Nicht gefunden');
    }

    private function guard(Request $req, ?string $access): void
    {
        $bearer = str_starts_with((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''), 'Bearer ');
        if (!in_array($req->method, ['GET', 'HEAD', 'OPTIONS'], true) && !$bearer
            && ($_SERVER['HTTP_X_SB_CSRF'] ?? '') !== '1') {
            Http::error(403, 'csrf', 'Anfrage abgelehnt (CSRF-Schutz)');
        }
        if ($access === null) {
            return;
        }
        $user = Auth::authenticate($req);
        $rank = ['shooter' => 1, 'range_officer' => 2, 'admin' => 3];
        $need = ['user' => 1, 'staff' => 2, 'admin' => 3][$access] ?? 3;
        if (($rank[$user['role']] ?? 0) < $need) {
            Http::error(403, 'forbidden', 'Keine Berechtigung');
        }
    }
}

/** Gibt einem Modul einen eigenen Namensraum: Routen landen unter /api/v1/<modul>/... */
final class ScopedRouter
{
    public function __construct(private readonly Router $router, private readonly string $key)
    {
    }

    public function add(string $method, string $pattern, callable $handler, ?string $access = 'user'): void
    {
        $this->router->add($method, '/' . $this->key . $pattern, $handler, $access);
    }
}
