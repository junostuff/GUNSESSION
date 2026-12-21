<?php
declare(strict_types=1);

namespace Schiessbuch;

/**
 * Lizenz: signierte Datei (Ed25519) vom Lizenzserver. Ohne gültige Lizenz ist ein Verein erlaubt.
 * Nach Ablauf plus Karenzzeit wird nur die Neuanlage weiterer Vereine gesperrt, vorhandene Daten bleiben nutzbar.
 * Die kommerzielle Nutzung wird nicht technisch, sondern über den Lizenztext geregelt.
 */
final class License
{
    public const FREE_CLUBS = 1;

    private static function b64d(string $s): ?string
    {
        $r = base64_decode(strtr($s, '-_', '+/'), true);
        return $r === false ? null : $r;
    }

    public static function installId(): string
    {
        $f = Env::base() . '/shared/install_id';
        $v = is_readable($f) ? trim((string)file_get_contents($f)) : '';
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $v)) {
            $b = bin2hex(random_bytes(16));
            $v = substr($b, 0, 8) . '-' . substr($b, 8, 4) . '-4' . substr($b, 13, 3) . '-a' . substr($b, 17, 3) . '-' . substr($b, 20, 12);
            @file_put_contents($f, $v . "\n", LOCK_EX);
            @chmod($f, 0640);
        }
        return $v;
    }

    private static function pubkey(): ?string
    {
        $f = Env::base() . '/shared/keys/license.pub';
        $k = is_readable($f) ? base64_decode(trim((string)file_get_contents($f)), true) : false;
        return ($k !== false && strlen($k) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) ? $k : null;
    }

    private static function file(): string
    {
        return Env::base() . '/shared/license.json';
    }

    /** Prüft Signatur und Installations-ID, liefert die Nutzdaten oder null. */
    public static function verify(string $token): ?array
    {
        $pk = self::pubkey();
        $parts = explode('.', trim($token));
        if ($pk === null || count($parts) !== 2) {
            return null;
        }
        $payload = self::b64d($parts[0]);
        $sig = self::b64d($parts[1]);
        if ($payload === null || $sig === null || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($sig, $payload, $pk)) {
            return null;
        }
        $d = json_decode($payload, true);
        if (!is_array($d) || ($d['install_id'] ?? '') !== self::installId() || !isset($d['expires_at'], $d['max_tenants'])) {
            return null;
        }
        return $d;
    }

    public static function status(): array
    {
        $f = self::file();
        $d = is_readable($f) ? self::verify((string)file_get_contents($f)) : null;
        $state = 'unlicensed';
        $max = self::FREE_CLUBS;
        $exp = null;
        if ($d !== null) {
            $exp = (int)strtotime((string)$d['expires_at']);
            $grace = max(0, (int)($d['grace_days'] ?? 0)) * 86400;
            $now = time();
            if ($now <= $exp) {
                $state = 'valid';
                $max = max(self::FREE_CLUBS, (int)$d['max_tenants']);
            } elseif ($now <= $exp + $grace) {
                $state = 'grace';
                $max = max(self::FREE_CLUBS, (int)$d['max_tenants']);
            } else {
                $state = 'expired';
            }
        }
        return [
            'state' => $state,
            'max_clubs' => $max,
            'expires_at' => $exp === null ? null : gmdate('c', $exp),
            'install_id' => self::installId(),
            'server' => Env::get('LICENSE_SERVER_URL', 'https://lizenz.gunsession.de'),
        ];
    }

    public static function allowsNewClub(int $current): bool
    {
        return $current < (int)self::status()['max_clubs'];
    }

    /**
     * Meldet die Installation an den Lizenzserver und speichert die erneuerte Lizenz.
     * Gesendet werden nur: Installations-ID, Version, Kanal, Betriebsart, Zahl der Vereine, PHP-Version
     * und (nur mit LICENSE_REPORT_NAMES=true) die Vereinsnamen. Keine Mitglieder- oder Schießdaten.
     */
    public static function report(int $clubs, array $names = []): array
    {
        if (Env::get('LICENSE_REPORT', 'true') === 'false') {
            return ['ok' => false, 'reason' => 'deaktiviert'];
        }
        $body = [
            'install_id' => self::installId(),
            'version' => (new Updater())->currentVersion(),
            'channel' => Channel::current(),
            'mode' => Tenancy::enabled() ? 'multi' : 'single',
            'tenants' => $clubs,
            'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
        ];
        if (Env::get('LICENSE_REPORT_NAMES', 'false') === 'true' && $names !== []) {
            $body['names'] = array_slice(array_values($names), 0, 100);
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'timeout' => 10,
            'ignore_errors' => true,
            'header' => "Content-Type: application/json\r\nUser-Agent: gunsession-log\r\n",
            'content' => json_encode($body, JSON_UNESCAPED_UNICODE),
        ]]);
        $url = rtrim(Env::get('LICENSE_SERVER_URL', 'https://lizenz.gunsession.de') ?? '', '/') . '/v1/report';
        $raw = @file_get_contents($url, false, $ctx);
        $j = $raw === false ? null : json_decode($raw, true);
        if (!is_array($j) || !isset($j['license']) || !is_string($j['license'])) {
            return ['ok' => false, 'reason' => 'Lizenzserver nicht erreichbar oder Antwort ungültig'];
        }
        if (self::verify($j['license']) === null) {
            return ['ok' => false, 'reason' => 'Lizenz hat keine gültige Signatur'];
        }
        $tmp = self::file() . '.tmp';
        file_put_contents($tmp, $j['license'] . "\n", LOCK_EX);
        @chmod($tmp, 0640);
        rename($tmp, self::file());
        return ['ok' => true, 'status' => self::status()];
    }
}
