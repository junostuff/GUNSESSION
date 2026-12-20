<?php
declare(strict_types=1);

namespace Schiessbuch;

use RuntimeException;

/** Minimaler SMTP-Client (SSL, STARTTLS oder unverschlüsselt, AUTH LOGIN). Das Passwort liegt verschlüsselt in der Datenbank. */
final class Mailer
{
    public static function settings(): array
    {
        $row = Db::pdo()->query('SELECT host, port, security, username, password_enc, from_email, from_name, base_url '
            . 'FROM smtp_settings WHERE id = 1')->fetch();
        return $row ?: [];
    }

    public static function configured(): bool
    {
        $s = self::settings();
        return $s !== [] && $s['host'] !== '' && $s['from_email'] !== '' && $s['base_url'] !== '';
    }

    private static function key(): string
    {
        return hash('sha256', 'schiessbuch-smtp|' . Db::conn()['pass'], true);
    }

    public static function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    private static function decrypt(string $enc): string
    {
        $raw = base64_decode($enc, true);
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if ($raw === false || strlen($raw) <= $n) {
            return '';
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, $n), substr($raw, 0, $n), self::key());
        return $plain === false ? '' : $plain;
    }

    private static function clean(string $s): string
    {
        return str_replace(["\r", "\n", '<', '>'], '', trim($s));
    }

    private static function header(string $s): string
    {
        return '=?UTF-8?B?' . base64_encode($s) . '?=';
    }

    /** @param resource $fp */
    private static function expect($fp, array $ok): string
    {
        $text = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $text .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        if ($text === '') {
            throw new RuntimeException('Keine Antwort vom SMTP-Server.');
        }
        if (!in_array((int)substr($text, 0, 3), $ok, true)) {
            throw new RuntimeException('SMTP-Fehler: ' . trim($text));
        }
        return $text;
    }

    /** @param resource $fp */
    private static function cmd($fp, string $line, array $ok): string
    {
        fwrite($fp, $line . "\r\n");
        return self::expect($fp, $ok);
    }

    public static function send(string $to, string $subject, string $text): void
    {
        if (!self::configured()) {
            throw new RuntimeException('SMTP ist nicht eingerichtet.');
        }
        $s = self::settings();
        $to = self::clean($to);
        $from = self::clean((string)$s['from_email']);
        $fromName = self::clean((string)$s['from_name']);
        $security = (string)$s['security'];
        $host = (string)$s['host'];
        $port = (int)$s['port'];
        $remote = ($security === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $fp = @stream_socket_client($remote, $errno, $errstr, 15);
        if ($fp === false) {
            throw new RuntimeException('Verbindung zu ' . $host . ':' . $port . ' fehlgeschlagen: ' . $errstr);
        }
        stream_set_timeout($fp, 15);
        try {
            self::expect($fp, [220]);
            $name = preg_replace('/[^A-Za-z0-9.-]/', '', (string)gethostname());
            $ehlo = 'EHLO ' . ($name !== '' && $name !== null ? $name : 'localhost');
            self::cmd($fp, $ehlo, [250]);
            if ($security === 'starttls') {
                self::cmd($fp, 'STARTTLS', [220]);
                if (stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new RuntimeException('TLS-Verbindung konnte nicht aufgebaut werden.');
                }
                self::cmd($fp, $ehlo, [250]);
            }
            $user = (string)$s['username'];
            if ($user !== '') {
                self::cmd($fp, 'AUTH LOGIN', [334]);
                self::cmd($fp, base64_encode($user), [334]);
                self::cmd($fp, base64_encode(self::decrypt((string)$s['password_enc'])), [235]);
            }
            self::cmd($fp, 'MAIL FROM:<' . $from . '>', [250]);
            self::cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251]);
            self::cmd($fp, 'DATA', [354]);
            $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
            $headers = [
                'Date: ' . date('r'),
                'From: ' . ($fromName !== '' ? self::header($fromName) . ' <' . $from . '>' : $from),
                'To: <' . $to . '>',
                'Subject: ' . self::header(self::clean($subject)),
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];
            $msg = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($text), 76, "\r\n");
            fwrite($fp, $msg . ".\r\n");
            self::expect($fp, [250]);
            fwrite($fp, "QUIT\r\n");
        } finally {
            fclose($fp);
        }
    }
}

final class AccountRoutes
{
    private const EMAIL = '/^[^@ ]+@[^@ ]+[.][^@ ]+$/';
    private const FORGOT_MSG = 'Wenn ein aktives Konto mit dieser E-Mail-Adresse existiert, ist ein Link zum Zurücksetzen unterwegs.';

    public static function register(Router $r): void
    {
        self::password($r);
        self::smtp($r);
        self::twofa($r);
    }

    private static function password(Router $r): void
    {
        // Ersetzt die Route aus CoreRoutes (die erste passende Route gewinnt): neues Passwort muss wiederholt werden.
        $r->add('POST', '/auth/me/password', static function (Request $req): ?array {
            $current = $req->str('current', 1, 256, false);
            $new = $req->str('new', 12, 256, false);
            $again = $req->str('new_confirm', 1, 256, false);
            if (!hash_equals($new, $again)) {
                Http::error(422, 'password_mismatch', 'Die beiden neuen Passwörter stimmen nicht überein.');
            }
            $pdo = Db::pdo();
            $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = CAST(:u AS uuid)');
            $st->execute([':u' => $req->user['id']]);
            if (!password_verify($current, (string)$st->fetchColumn())) {
                Http::error(400, 'wrong_password', 'Das aktuelle Passwort ist falsch.');
            }
            $pdo->prepare('UPDATE users SET password_hash = :h WHERE id = CAST(:u AS uuid)')
                ->execute([':h' => password_hash($new, PASSWORD_ARGON2ID), ':u' => $req->user['id']]);
            $pdo->prepare('UPDATE auth_devices SET revoked_at = now() WHERE user_id = CAST(:u AS uuid) '
                . 'AND id <> CAST(:d AS uuid) AND revoked_at IS NULL')
                ->execute([':u' => $req->user['id'], ':d' => $req->deviceId]);
            Audit::log($req->user['id'], 'password_change', 'user', $req->user['id']);
            return null;
        }, 'user');

        $r->add('POST', '/auth/forgot', static function (Request $req): never {
            $ip = $req->ip();
            $email = strtolower($req->str('email', 3, 254));
            if (Auth::tooMany('f:' . $ip, 10)) {
                Http::error(429, 'too_many_attempts', 'Zu viele Anfragen. Bitte später erneut versuchen.');
            }
            Auth::hit('f:' . $ip);
            // Antwort geht sofort raus, damit die Antwortzeit nicht verrät, ob das Konto existiert.
            Http::send(200, ['ok' => true, 'message' => self::FORGOT_MSG]);
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            try {
                self::sendReset($email);
            } catch (\Throwable $e) {
                error_log('Passwort-vergessen-Mail fehlgeschlagen: ' . $e->getMessage());
            }
            exit;
        });

        $r->add('POST', '/auth/reset', static function (Request $req): ?array {
            $ip = $req->ip();
            if (Auth::tooMany('p:' . $ip, 10)) {
                Http::error(429, 'too_many_attempts', 'Zu viele Versuche. Bitte später erneut versuchen.');
            }
            Auth::hit('p:' . $ip);
            $token = $req->str('token', 1, 100, false);
            $new = $req->str('new', 12, 256, false);
            $again = $req->str('new_confirm', 1, 256, false);
            if (!hash_equals($new, $again)) {
                Http::error(422, 'password_mismatch', 'Die beiden Passwörter stimmen nicht überein.');
            }
            if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
                Http::error(400, 'invalid_token', 'Der Link ist ungültig oder abgelaufen.');
            }
            $pdo = Db::pdo();
            $pdo->beginTransaction();
            $st = $pdo->prepare('SELECT p.user_id::text AS user_id FROM password_resets p JOIN users u ON u.id = p.user_id '
                . "WHERE p.token_hash = :h AND p.used_at IS NULL AND p.expires_at > now() AND u.status = 'active' FOR UPDATE OF p");
            $st->execute([':h' => Auth::hash($token)]);
            $row = $st->fetch();
            if (!$row) {
                $pdo->rollBack();
                Http::error(400, 'invalid_token', 'Der Link ist ungültig oder abgelaufen.');
            }
            $uid = $row['user_id'];
            $pdo->prepare('UPDATE users SET password_hash = :h WHERE id = CAST(:u AS uuid)')
                ->execute([':h' => password_hash($new, PASSWORD_ARGON2ID), ':u' => $uid]);
            $pdo->prepare('UPDATE password_resets SET used_at = now() WHERE user_id = CAST(:u AS uuid) AND used_at IS NULL')
                ->execute([':u' => $uid]);
            $pdo->prepare('UPDATE auth_devices SET revoked_at = now() WHERE user_id = CAST(:u AS uuid) AND revoked_at IS NULL')
                ->execute([':u' => $uid]);
            $pdo->commit();
            Audit::log($uid, 'password_reset', 'user', $uid, ['ip' => $ip]);
            return null;
        });
    }

    private static function sendReset(string $email): void
    {
        if (Auth::tooMany('fe:' . $email, 3)) {
            return;
        }
        Auth::hit('fe:' . $email);
        if (!Mailer::configured()) {
            return;
        }
        $pdo = Db::pdo();
        $st = $pdo->prepare("SELECT id::text AS id, first_name FROM users WHERE email = :e AND status = 'active'");
        $st->execute([':e' => $email]);
        $u = $st->fetch();
        if (!$u) {
            return;
        }
        $token = bin2hex(random_bytes(32));
        $pdo->exec("DELETE FROM password_resets WHERE expires_at < now() - make_interval(days => 1)");
        $pdo->prepare('UPDATE password_resets SET used_at = now() WHERE user_id = CAST(:u AS uuid) AND used_at IS NULL')
            ->execute([':u' => $u['id']]);
        $pdo->prepare('INSERT INTO password_resets(token_hash, user_id, expires_at) '
            . 'VALUES (:h, CAST(:u AS uuid), now() + make_interval(hours => 1))')
            ->execute([':h' => Auth::hash($token), ':u' => $u['id']]);
        $club = (string)$pdo->query('SELECT club_name FROM club_settings WHERE id = 1')->fetchColumn();
        $link = rtrim((string)Mailer::settings()['base_url'], '/') . '/#/reset/' . $token;
        $body = 'Hallo ' . $u['first_name'] . ",\r\n\r\n"
            . "für dein Konto bei " . $club . " wurde ein neues Passwort angefordert.\r\n\r\n"
            . "Mit diesem Link kannst du es festlegen (eine Stunde gültig, einmal verwendbar):\r\n"
            . $link . "\r\n\r\n"
            . "Wenn du das nicht angefordert hast, kannst du diese Mail ignorieren. Dein Passwort bleibt dann unverändert.\r\n";
        Mailer::send($email, 'Passwort zurücksetzen – ' . $club, $body);
        Audit::log($u['id'], 'password_reset_request', 'user', $u['id']);
    }

    private static function smtp(Router $r): void
    {
        $r->add('GET', '/system/smtp', static function (Request $req): array {
            $s = Mailer::settings();
            return [
                'host' => $s['host'],
                'port' => (int)$s['port'],
                'security' => $s['security'],
                'username' => $s['username'],
                'has_password' => $s['password_enc'] !== '',
                'from_email' => $s['from_email'],
                'from_name' => $s['from_name'],
                'base_url' => $s['base_url'],
            ];
        }, 'admin');

        $r->add('PUT', '/system/smtp', static function (Request $req): ?array {
            $host = $req->str('host', 1, 253);
            if (!preg_match('/^[A-Za-z0-9.-]+$/', $host)) {
                Http::error(422, 'validation_error', 'host: nur Buchstaben, Ziffern, Punkt und Bindestrich');
            }
            $j = $req->json();
            $port = $j['port'] ?? null;
            if (!is_int($port) || $port < 1 || $port > 65535) {
                Http::error(422, 'validation_error', 'port: 1 bis 65535');
            }
            $security = $req->str('security', 1, 10);
            if (!in_array($security, ['ssl', 'starttls', 'none'], true)) {
                Http::error(422, 'validation_error', 'security muss ssl, starttls oder none sein');
            }
            $user = $req->optStr('username', 254) ?? '';
            $from = strtolower($req->str('from_email', 3, 254));
            if (!preg_match(self::EMAIL, $from)) {
                Http::error(422, 'validation_error', 'Absender-Adresse ungültig');
            }
            $name = $req->optStr('from_name', 80) ?? '';
            $base = rtrim($req->str('base_url', 8, 200), '/');
            if (!preg_match('#^https?://[^\s/]+(/[^\s]*)?$#', $base)) {
                Http::error(422, 'validation_error', 'Adresse der Seite muss mit https:// oder http:// beginnen');
            }
            $pdo = Db::pdo();
            $pdo->prepare('UPDATE smtp_settings SET host = :h, port = :p, security = :s, username = :u, from_email = :f, '
                . 'from_name = :n, base_url = :b, updated_at = now() WHERE id = 1')
                ->execute([':h' => $host, ':p' => $port, ':s' => $security, ':u' => $user, ':f' => $from, ':n' => $name, ':b' => $base]);
            $pw = $j['password'] ?? null;
            if ($user === '') {
                $pdo->exec("UPDATE smtp_settings SET password_enc = '' WHERE id = 1");
            } elseif (is_string($pw) && $pw !== '') {
                $pdo->prepare('UPDATE smtp_settings SET password_enc = :p WHERE id = 1')->execute([':p' => Mailer::encrypt($pw)]);
            }
            Audit::log($req->user['id'], 'smtp_update', 'smtp_settings', '1', ['host' => $host, 'port' => $port]);
            return null;
        }, 'admin');

        $r->add('POST', '/system/smtp/test', static function (Request $req): array {
            $to = strtolower($req->str('to', 3, 254));
            if (!preg_match(self::EMAIL, $to)) {
                Http::error(422, 'validation_error', 'E-Mail-Adresse ungültig');
            }
            try {
                Mailer::send($to, 'Testmail vom Schießbuch', "Wenn du diese Mail liest, funktioniert der E-Mail-Versand.\r\n");
            } catch (RuntimeException $e) {
                Http::error(502, 'smtp_failed', $e->getMessage());
            }
            Audit::log($req->user['id'], 'smtp_test', 'smtp_settings', '1');
            return ['ok' => true];
        }, 'admin');
    }

    private static function base32(string $bin): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($bin) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= $alphabet[(int)bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    private static function isTrue(mixed $v): bool
    {
        return $v === true || $v === 't';
    }

    private static function checkPassword(Request $req): void
    {
        $uid = (string)$req->user['id'];
        if (Auth::tooMany('t:' . $uid, 5)) {
            Http::error(429, 'too_many_attempts', 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.');
        }
        $password = $req->str('password', 1, 256, false);
        $st = Db::pdo()->prepare('SELECT password_hash FROM users WHERE id = CAST(:u AS uuid)');
        $st->execute([':u' => $uid]);
        if (!password_verify($password, (string)$st->fetchColumn())) {
            Auth::hit('t:' . $uid);
            Http::error(400, 'wrong_password', 'Das Passwort ist falsch.');
        }
    }

    private static function totpRow(string $uid): array
    {
        $st = Db::pdo()->prepare('SELECT totp_enabled, totp_secret FROM users WHERE id = CAST(:u AS uuid)');
        $st->execute([':u' => $uid]);
        return $st->fetch() ?: ['totp_enabled' => false, 'totp_secret' => null];
    }

    private static function checkCode(Request $req, string $secret): void
    {
        $uid = (string)$req->user['id'];
        if (Auth::tooMany('t:' . $uid, 5)) {
            Http::error(429, 'too_many_attempts', 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.');
        }
        $code = (string)preg_replace('/\s+/', '', $req->str('code', 6, 12));
        if ($secret === '' || !Totp::verify($secret, $code)) {
            Auth::hit('t:' . $uid);
            Http::error(400, 'totp_invalid', 'Code falsch');
        }
    }

    private static function twofa(Router $r): void
    {
        $r->add('GET', '/auth/2fa', static function (Request $req): array {
            return ['enabled' => self::isTrue(self::totpRow((string)$req->user['id'])['totp_enabled'])];
        }, 'user');

        $r->add('POST', '/auth/2fa/setup', static function (Request $req): array {
            $uid = (string)$req->user['id'];
            self::checkPassword($req);
            if (self::isTrue(self::totpRow($uid)['totp_enabled'])) {
                Http::error(409, 'already_enabled', '2FA ist bereits eingeschaltet.');
            }
            $secret = self::base32(random_bytes(20));
            $pdo = Db::pdo();
            $pdo->prepare('UPDATE users SET totp_secret = :s WHERE id = CAST(:u AS uuid)')->execute([':s' => $secret, ':u' => $uid]);
            $club = (string)$pdo->query('SELECT club_name FROM club_settings WHERE id = 1')->fetchColumn();
            $uri = 'otpauth://totp/' . rawurlencode($club . ':' . $req->user['email']) . '?secret=' . $secret
                . '&issuer=' . rawurlencode($club) . '&algorithm=SHA1&digits=6&period=30';
            return ['secret' => trim(chunk_split($secret, 4, ' ')), 'uri' => $uri];
        }, 'user');

        $r->add('POST', '/auth/2fa/enable', static function (Request $req): ?array {
            $uid = (string)$req->user['id'];
            $row = self::totpRow($uid);
            if (self::isTrue($row['totp_enabled'])) {
                Http::error(409, 'already_enabled', '2FA ist bereits eingeschaltet.');
            }
            self::checkCode($req, (string)$row['totp_secret']);
            Db::pdo()->prepare('UPDATE users SET totp_enabled = true WHERE id = CAST(:u AS uuid)')->execute([':u' => $uid]);
            Audit::log($uid, '2fa_enable', 'user', $uid);
            return null;
        }, 'user');

        $r->add('POST', '/auth/2fa/disable', static function (Request $req): ?array {
            $uid = (string)$req->user['id'];
            self::checkPassword($req);
            $row = self::totpRow($uid);
            if (!self::isTrue($row['totp_enabled'])) {
                Http::error(409, 'not_enabled', '2FA ist nicht eingeschaltet.');
            }
            self::checkCode($req, (string)$row['totp_secret']);
            Db::pdo()->prepare('UPDATE users SET totp_enabled = false, totp_secret = NULL WHERE id = CAST(:u AS uuid)')
                ->execute([':u' => $uid]);
            Audit::log($uid, '2fa_disable', 'user', $uid);
            return null;
        }, 'user');
    }
}
