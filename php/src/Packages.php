<?php
declare(strict_types=1);

namespace Schiessbuch;

use RuntimeException;
use ZipArchive;

/** Fehler im hochgeladenen Paket. Der Code steuert den HTTP-Status (404, 409, sonst 422). */
final class PackageException extends RuntimeException
{
}

final class Packages
{
    private const MAX_ENTRIES = 5000;
    private const MAX_TOTAL = 314572800;
    private const MAX_FILE = 104857600;

    public static function publicKey(): string
    {
        $b64 = Env::get('UPDATE_PUBKEY');
        if ($b64 === null || $b64 === '') {
            $f = Env::base() . '/shared/keys/update.pub';
            $b64 = is_readable($f) ? trim((string)file_get_contents($f)) : '';
        }
        $k = base64_decode($b64, true);
        if ($k === false || strlen($k) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException('Öffentlicher Update-Schlüssel fehlt oder ist ungültig (shared/keys/update.pub)');
        }
        return $k;
    }

    /** Die Signatur gilt dem SHA-256-Hash der ZIP-Datei (roh oder base64 in der .sig-Datei). */
    public static function verifySignature(string $zipPath, string $sigPath): void
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new RuntimeException('PHP-Erweiterung sodium fehlt');
        }
        $raw = (string)file_get_contents($sigPath);
        $sig = strlen($raw) === SODIUM_CRYPTO_SIGN_BYTES ? $raw : base64_decode(trim($raw), true);
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new PackageException('Signaturdatei ungültig');
        }
        $digest = hash_file('sha256', $zipPath, true);
        if ($digest === false || !sodium_crypto_sign_verify_detached($sig, $digest, self::publicKey())) {
            throw new PackageException('Signatur stimmt nicht - Paket abgelehnt');
        }
    }

    public static function manifest(string $zipPath): array
    {
        $z = new ZipArchive();
        if ($z->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new PackageException('ZIP-Datei nicht lesbar');
        }
        $raw = $z->getFromName('manifest.json');
        $z->close();
        if ($raw === false || strlen($raw) > 1048576) {
            throw new PackageException('manifest.json fehlt oder ist zu groß');
        }
        $m = json_decode($raw, true);
        if (!is_array($m)) {
            throw new PackageException('manifest.json ungültig');
        }
        return $m;
    }

    public static function validateManifest(array $m, string $type): void
    {
        if (($m['type'] ?? '') !== $type) {
            throw new PackageException('Falscher Pakettyp (erwartet: ' . $type . ')');
        }
        if (!is_string($m['version'] ?? null)
            || !preg_match('/^[0-9]+[.][0-9]+[.][0-9]+(-[0-9A-Za-z.]+)?$/', $m['version'])) {
            throw new PackageException('Version im Manifest ungültig');
        }
        if (!is_array($m['files'] ?? null) || $m['files'] === []) {
            throw new PackageException('Dateiliste im Manifest fehlt');
        }
        foreach ($m['files'] as $n => $h) {
            self::checkName((string)$n);
            if (!is_string($h) || !preg_match('/^[0-9a-f]{64}$/', strtolower($h))) {
                throw new PackageException('Prüfsumme im Manifest ungültig: ' . $n);
            }
        }
        if ($type === 'module') {
            if (!is_string($m['key'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{1,30}$/', $m['key'])) {
                throw new PackageException('Modul-Key ungültig');
            }
            $deps = $m['depends'] ?? [];
            if (!is_array($deps)) {
                throw new PackageException('depends muss eine Liste sein');
            }
            foreach ($deps as $d) {
                if (!is_string($d) || !preg_match('/^[a-z][a-z0-9_]{1,30}$/', $d)) {
                    throw new PackageException('Abhängigkeit ungültig');
                }
            }
        }
    }

    public static function checkName(string $n): void
    {
        if ($n === '' || strlen($n) > 255 || !preg_match('#^[A-Za-z0-9._/-]+$#', $n)) {
            throw new PackageException('Unzulässiger Dateiname im Paket');
        }
        foreach (explode('/', $n) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                throw new PackageException('Unzulässiger Pfad im Paket: ' . $n);
            }
        }
    }

    /**
     * Entpackt Datei für Datei, verwirft Symlinks und Pfade außerhalb des Ziels und prüft jede SHA-256-Summe.
     * @param array<string,string> $files Pfad => SHA-256 aus dem Manifest
     * @param list<string> $skip Einträge, die nicht entpackt werden (z. B. manifest.json)
     */
    public static function extract(string $zipPath, string $dest, array $files, array $skip = []): void
    {
        $z = new ZipArchive();
        if ($z->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new PackageException('ZIP-Datei nicht lesbar');
        }
        if ($z->numFiles > self::MAX_ENTRIES) {
            throw new PackageException('Zu viele Dateien im Paket');
        }
        if (!is_dir($dest) && !mkdir($dest, 0755, true) && !is_dir($dest)) {
            throw new RuntimeException('Zielordner nicht anlegbar');
        }
        $total = 0;
        $seen = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $st = $z->statIndex($i);
            $n = (string)($st['name'] ?? '');
            if (str_ends_with($n, '/')) {
                continue;
            }
            self::checkName($n);
            if (in_array($n, $skip, true)) {
                continue;
            }
            if (!isset($files[$n])) {
                throw new PackageException('Datei nicht im Manifest: ' . $n);
            }
            $z->getExternalAttributesIndex($i, $opsys, $attr);
            if ($opsys === ZipArchive::OPSYS_UNIX && ((($attr >> 16) & 0170000) === 0120000)) {
                throw new PackageException('Symlinks sind nicht erlaubt: ' . $n);
            }
            if (($st['size'] ?? 0) > self::MAX_FILE) {
                throw new PackageException('Datei zu groß: ' . $n);
            }
            $total += (int)$st['size'];
            if ($total > self::MAX_TOTAL) {
                throw new PackageException('Paket entpackt zu groß');
            }
            $in = $z->getStream($n);
            if ($in === false) {
                throw new PackageException('Datei nicht lesbar: ' . $n);
            }
            $target = $dest . '/' . $n;
            $dir = dirname($target);
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException('Ordner nicht anlegbar: ' . $dir);
            }
            $out = fopen($target, 'wb');
            if ($out === false) {
                throw new RuntimeException('Datei nicht schreibbar: ' . $n);
            }
            $ctx = hash_init('sha256');
            $written = 0;
            while (!feof($in)) {
                $buf = fread($in, 65536);
                if ($buf === false || $buf === '') {
                    break;
                }
                $written += strlen($buf);
                if ($written > self::MAX_FILE) {
                    throw new PackageException('Datei zu groß: ' . $n);
                }
                hash_update($ctx, $buf);
                fwrite($out, $buf);
            }
            fclose($in);
            fclose($out);
            chmod($target, 0644);
            if (!hash_equals(strtolower((string)$files[$n]), hash_final($ctx))) {
                throw new PackageException('Prüfsumme stimmt nicht: ' . $n);
            }
            $seen[$n] = true;
        }
        $z->close();
        foreach (array_keys($files) as $n) {
            if (!isset($seen[(string)$n])) {
                throw new PackageException('Datei fehlt im Paket: ' . $n);
            }
        }
    }

    public static function rrmdir(string $d): void
    {
        if (!is_dir($d) || is_link($d)) {
            return;
        }
        foreach (scandir($d) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $p = $d . '/' . $e;
            if (is_dir($p) && !is_link($p)) {
                self::rrmdir($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($d);
    }
}
