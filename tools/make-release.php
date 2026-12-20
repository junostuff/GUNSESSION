<?php
declare(strict_types=1);

// Baut und signiert ein Update-Paket.
//   Core:   php tools/make-release.php --type=core --version=0.3.0 --key=/pfad/geheim.key [--out=dist] [--min-version=0.2.0]
//   Modul:  php tools/make-release.php --type=module --version=1.0.0 --name=ranges --src=pfad/zum/modul --key=/pfad/geheim.key [--depends=auth,club] [--min-core=0.3.0]
// Ergebnis: <out>/schiessbuch-<typ>-<version>.zip und .zip.sig (Ed25519 über den SHA-256 der ZIP-Datei).
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$fail = static function (string $m): never {
    fwrite(STDERR, $m . PHP_EOL);
    exit(1);
};
$o = getopt('', ['type:', 'version:', 'key:', 'out::', 'src::', 'name::', 'depends::', 'min-core::', 'min-version::']);
$type = (string)($o['type'] ?? '');
$ver = (string)($o['version'] ?? '');
$keyFile = (string)($o['key'] ?? '');
$out = (string)($o['out'] ?? 'dist');
if (!in_array($type, ['core', 'module'], true)) {
    $fail('--type muss core oder module sein');
}
if (!preg_match('/^[0-9]+[.][0-9]+[.][0-9]+(-[0-9A-Za-z.]+)?$/', $ver)) {
    $fail('--version muss wie 1.2.3 aussehen');
}
$src = realpath((string)($o['src'] ?? dirname(__DIR__)));
if ($src === false) {
    $fail('--src nicht gefunden');
}
$sk = base64_decode(trim((string)@file_get_contents($keyFile)), true);
if ($sk === false || strlen($sk) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    $fail('Geheimer Schlüssel nicht lesbar (--key)');
}
$name = (string)($o['name'] ?? '');
if ($type === 'module' && !preg_match('/^[a-z][a-z0-9_]{1,30}$/', $name)) {
    $fail('--name (Modul-Key) fehlt oder ist ungültig');
}

$include = $type === 'core' ? ['backend', 'web', 'php', 'migrations'] : [''];
$files = [];
foreach ($include as $inc) {
    $p = rtrim($src . '/' . $inc, '/');
    if (!is_dir($p)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || $f->isLink()) {
            continue;
        }
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($src) + 1));
        if (preg_match('#(^|/)(\.git|__pycache__|node_modules|dist)(/|$)#', $rel)
            || preg_match('#[.](pyc|key)$#', $rel) || basename($rel) === '.env') {
            continue;
        }
        if (!preg_match('#^[A-Za-z0-9._/-]+$#', $rel)) {
            $fail('Unzulässiger Dateiname: ' . $rel);
        }
        $files[$rel] = $f->getPathname();
    }
}
if ($files === []) {
    $fail('Keine Dateien gefunden');
}
ksort($files);

$hashes = [];
foreach ($files as $rel => $abs) {
    $hashes[$rel] = hash_file('sha256', $abs);
}
$extra = [];
if ($type === 'core') {
    $extra['VERSION'] = $ver . PHP_EOL;
    $hashes['VERSION'] = hash('sha256', $extra['VERSION']);
    ksort($hashes);
}
$manifest = [
    'type' => $type,
    'version' => $ver,
    'requires_php' => '8.2',
    'created_at' => date('c'),
    'files' => $hashes,
];
if ($type === 'core' && isset($o['min-version'])) {
    $manifest['min_version'] = (string)$o['min-version'];
}
if ($type === 'module') {
    $manifest['key'] = $name;
    $manifest['depends'] = isset($o['depends']) && $o['depends'] !== '' ? explode(',', (string)$o['depends']) : [];
    if (isset($o['min-core'])) {
        $manifest['min_core'] = (string)$o['min-core'];
    }
}

if (!is_dir($out) && !mkdir($out, 0755, true) && !is_dir($out)) {
    $fail('Ausgabeordner nicht anlegbar');
}
$zipPath = rtrim($out, '/') . '/schiessbuch-' . ($type === 'core' ? 'core' : 'module-' . $name) . '-' . $ver . '.zip';
$z = new ZipArchive();
if ($z->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    $fail('ZIP konnte nicht erstellt werden');
}
foreach ($files as $rel => $abs) {
    $z->addFile($abs, $rel);
    $z->setExternalAttributesName($rel, ZipArchive::OPSYS_UNIX, 0100644 << 16);
}
foreach ($extra as $rel => $content) {
    $z->addFromString($rel, $content);
}
$z->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$z->close();

$sig = sodium_crypto_sign_detached(hash_file('sha256', $zipPath, true), $sk);
file_put_contents($zipPath . '.sig', base64_encode($sig) . PHP_EOL);
echo 'Paket:     ' . $zipPath . PHP_EOL . 'Signatur: ' . $zipPath . '.sig' . PHP_EOL . 'Dateien:   ' . count($hashes) . PHP_EOL;
