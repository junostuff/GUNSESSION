<?php
declare(strict_types=1);

require __DIR__ . '/../src/Lizenz.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function requireAdmin(): void
{
    $tok = trim((string)@file_get_contents((string)Lizenz::cfg()['admin_token']));
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if ($tok === '' || !preg_match('/^Bearer (.+)$/', $h, $m) || !hash_equals($tok, trim($m[1]))) {
        out(401, ['error' => 'unauthorized']);
    }
}

set_exception_handler(static function (Throwable $e): void {
    error_log((string)$e);
    out(500, ['error' => 'internal']);
});

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = rtrim((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');

if ($method === 'POST' && $path === '/v1/report') {
    $raw = (string)file_get_contents('php://input', false, null, 0, 65537);
    if (strlen($raw) > 65536) {
        out(413, ['error' => 'too_large']);
    }
    $in = json_decode($raw, true);
    if (!is_array($in)) {
        out(400, ['error' => 'invalid_json']);
    }
    try {
        out(200, ['license' => Lizenz::report($in)]);
    } catch (InvalidArgumentException $e) {
        out(422, ['error' => $e->getMessage()]);
    }
}
if ($method === 'GET' && $path === '/v1/stats') {
    requireAdmin();
    out(200, Lizenz::stats());
}
if ($method === 'GET' && $path === '/v1/installs') {
    requireAdmin();
    out(200, ['installs' => Lizenz::installs()]);
}
if ($method === 'GET' && $path === '') {
    out(200, ['service' => 'gunsession-lizenz']);
}
out(404, ['error' => 'not_found']);
