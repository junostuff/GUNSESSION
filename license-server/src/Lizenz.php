<?php
declare(strict_types=1);

/** Lizenzserver: Register der Installationen und Ausstellung signierter Lizenzen (Ed25519). */
final class Lizenz
{
    private static ?array $cfg = null;
    private static ?\PDO $db = null;

    public static function cfg(): array
    {
        if (self::$cfg === null) {
            $f = getenv('GS_LICENSE_CONF') ?: '/etc/gunsession-lizenz/config.php';
            $c = is_readable($f) ? require $f : null;
            if (!is_array($c)) {
                throw new \RuntimeException('Konfiguration fehlt: ' . $f);
            }
            self::$cfg = $c;
        }
        return self::$cfg;
    }

    public static function db(): \PDO
    {
        if (self::$db === null) {
            $pdo = new \PDO('sqlite:' . self::cfg()['db']);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
            $pdo->exec('PRAGMA journal_mode=WAL');
            $pdo->exec('CREATE TABLE IF NOT EXISTS installs('
                . 'install_id TEXT PRIMARY KEY, first_seen TEXT NOT NULL, last_seen TEXT NOT NULL, '
                . 'version TEXT, channel TEXT, mode TEXT, tenants INTEGER NOT NULL DEFAULT 0, php TEXT, names TEXT, '
                . 'max_tenants INTEGER, license_days INTEGER, revoked INTEGER NOT NULL DEFAULT 0, note TEXT)');
            self::$db = $pdo;
        }
        return self::$db;
    }

    private static function b64u(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function clip(mixed $v, int $max): string
    {
        return substr(preg_replace('/[^\x20-\x7E\x{00C0}-\x{017F}]/u', '', (string)$v) ?? '', 0, $max);
    }

    /** Erzeugt das Schlüsselpaar, speichert den geheimen Schlüssel und liefert den öffentlichen (Base64). */
    public static function keygen(): string
    {
        $f = (string)self::cfg()['key'];
        if (file_exists($f)) {
            throw new \RuntimeException('Schlüssel existiert bereits: ' . $f);
        }
        $kp = sodium_crypto_sign_keypair();
        file_put_contents($f, base64_encode(sodium_crypto_sign_secretkey($kp)) . "\n");
        chmod($f, 0640);
        return base64_encode(sodium_crypto_sign_publickey($kp));
    }

    private static function secretKey(): string
    {
        $raw = base64_decode(trim((string)@file_get_contents((string)self::cfg()['key'])), true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new \RuntimeException('Signaturschlüssel unlesbar');
        }
        return $raw;
    }

    public static function issue(array $row): string
    {
        $c = self::cfg();
        $revoked = (int)($row['revoked'] ?? 0) === 1;
        $days = $revoked ? 7 : (int)($row['license_days'] ?? $c['license_days']);
        $max = $revoked ? 1 : (int)($row['max_tenants'] ?? $c['default_max_tenants']);
        $now = time();
        $payload = (string)json_encode([
            'v' => 1,
            'install_id' => $row['install_id'],
            'issued_at' => gmdate('c', $now),
            'expires_at' => gmdate('c', $now + $days * 86400),
            'grace_days' => $revoked ? 0 : (int)$c['grace_days'],
            'max_tenants' => $max,
            'features' => [],
        ], JSON_UNESCAPED_SLASHES);
        $sig = sodium_crypto_sign_detached($payload, self::secretKey());
        return self::b64u($payload) . '.' . self::b64u($sig);
    }

    /** Verarbeitet eine Meldung einer Installation und liefert die erneuerte Lizenz. */
    public static function report(array $in): string
    {
        $id = (string)($in['install_id'] ?? '');
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) {
            throw new \InvalidArgumentException('install_id ungültig');
        }
        $channel = in_array($in['channel'] ?? '', ['beta', 'rc', 'approved'], true) ? (string)$in['channel'] : 'unknown';
        $mode = in_array($in['mode'] ?? '', ['single', 'multi'], true) ? (string)$in['mode'] : 'unknown';
        $names = null;
        if (isset($in['names']) && is_array($in['names'])) {
            $n = [];
            foreach (array_slice($in['names'], 0, 100) as $x) {
                if (is_string($x)) {
                    $n[] = self::clip($x, 120);
                }
            }
            $names = json_encode($n, JSON_UNESCAPED_UNICODE);
        }
        $now = gmdate('c');
        $st = self::db()->prepare('INSERT INTO installs(install_id, first_seen, last_seen, version, channel, mode, tenants, php, names) '
            . 'VALUES (:i, :n1, :n2, :v, :c, :m, :t, :p, :nm) '
            . 'ON CONFLICT(install_id) DO UPDATE SET last_seen = excluded.last_seen, version = excluded.version, '
            . 'channel = excluded.channel, mode = excluded.mode, tenants = excluded.tenants, php = excluded.php, names = excluded.names');
        $st->execute([
            ':i' => $id, ':n1' => $now, ':n2' => $now,
            ':v' => self::clip($in['version'] ?? '', 40), ':c' => $channel, ':m' => $mode,
            ':t' => max(0, min(100000, (int)($in['tenants'] ?? 0))),
            ':p' => self::clip($in['php'] ?? '', 20), ':nm' => $names,
        ]);
        $r = self::db()->prepare('SELECT * FROM installs WHERE install_id = :i');
        $r->execute([':i' => $id]);
        return self::issue((array)$r->fetch());
    }

    public static function approve(string $id, int $max, int $days): void
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) {
            throw new \InvalidArgumentException('install_id ungültig');
        }
        $now = gmdate('c');
        self::db()->prepare('INSERT INTO installs(install_id, first_seen, last_seen, max_tenants, license_days, revoked) '
            . 'VALUES (:i, :n1, :n2, :m, :d, 0) '
            . 'ON CONFLICT(install_id) DO UPDATE SET max_tenants = excluded.max_tenants, license_days = excluded.license_days, revoked = 0')
            ->execute([':i' => $id, ':n1' => $now, ':n2' => $now, ':m' => $max, ':d' => $days]);
    }

    public static function revoke(string $id): bool
    {
        $st = self::db()->prepare('UPDATE installs SET revoked = 1 WHERE install_id = :i');
        $st->execute([':i' => $id]);
        return $st->rowCount() > 0;
    }

    public static function installs(): array
    {
        return self::db()->query('SELECT install_id, first_seen, last_seen, version, channel, mode, tenants, php, names, max_tenants, license_days, revoked, note '
            . 'FROM installs ORDER BY last_seen DESC')->fetchAll();
    }

    public static function stats(): array
    {
        $db = self::db();
        $d7 = gmdate('c', time() - 7 * 86400);
        $d30 = gmdate('c', time() - 30 * 86400);
        $one = static fn(string $sql, array $p = []): int => (int)(function () use ($db, $sql, $p) {
            $st = $db->prepare($sql);
            $st->execute($p);
            return $st->fetchColumn();
        })();
        $group = static function (string $col) use ($db, $d30): array {
            $st = $db->prepare('SELECT ' . $col . ' AS k, count(*) AS n FROM installs WHERE last_seen >= :d GROUP BY ' . $col);
            $st->execute([':d' => $d30]);
            return array_column($st->fetchAll(), 'n', 'k');
        };
        return [
            'installs_total' => $one('SELECT count(*) FROM installs'),
            'installs_active_7d' => $one('SELECT count(*) FROM installs WHERE last_seen >= :d', [':d' => $d7]),
            'installs_active_30d' => $one('SELECT count(*) FROM installs WHERE last_seen >= :d', [':d' => $d30]),
            'clubs_active_30d' => $one('SELECT coalesce(sum(tenants), 0) FROM installs WHERE last_seen >= :d', [':d' => $d30]),
            'by_version_30d' => $group('version'),
            'by_channel_30d' => $group('channel'),
        ];
    }
}
