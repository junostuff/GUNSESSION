<?php
declare(strict_types=1);

/**
 * Betreiber-CLI (als Benutzer schiessbuch ausführen, nicht über den Webserver).
 *   init <kürzel|-> <Vereinsname> <E-Mail> <Vorname> <Nachname>   Passwort über STDIN
 *   list | sync | can-create | license | report
 *   reset-admin <kürzel> <E-Mail>
 */

use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Env;
use Schiessbuch\License;
use Schiessbuch\Migrations;
use Schiessbuch\Tenancy;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$src = __DIR__ . '/../src/';
foreach (['Support', 'Router', 'Auth', 'Packages', 'Updater', 'Modules', 'Channel', 'License', 'Tenancy'] as $f) {
    require_once $src . $f . '.php';
}
Env::load();

function fail(string $m, int $code = 1): never
{
    fwrite(STDERR, $m . PHP_EOL);
    exit($code);
}

/** Mandant per Kürzel aktivieren (nur im Mehrmandanten-Betrieb). */
function useSlug(string $slug): void
{
    if (!Tenancy::enabled()) {
        return;
    }
    $t = Tenancy::find('slug', $slug);
    if ($t === null) {
        fail('Mandant nicht gefunden: ' . $slug);
    }
    Tenancy::activate($t);
}

$cmd = $argv[1] ?? 'help';
switch ($cmd) {
    case 'init':
        [$slug, $club, $email, $first, $last] = array_pad(array_slice($argv, 2), 5, '');
        $pw = trim((string)stream_get_contents(STDIN));
        $email = strtolower($email);
        if (strlen($pw) < 12 || $club === '' || $first === '' || $last === '' || !preg_match('/^[^@ ]+@[^@ ]+[.][^@ ]+$/', $email)) {
            fail('Angaben unvollständig (Passwort mindestens 12 Zeichen)');
        }
        if (Tenancy::enabled()) {
            useSlug($slug);
        } else {
            fwrite(STDERR, 'Migrationen angewendet: ' . Migrations::run(Env::base() . '/current/migrations') . PHP_EOL);
        }
        $pdo = Db::pdo();
        $pdo->prepare('UPDATE club_settings SET club_name = :n WHERE id = 1')->execute([':n' => $club]);
        $pdo->prepare("INSERT INTO users(email, password_hash, first_name, last_name, role, status, approved_at) "
            . "VALUES (:e, :h, :f, :l, 'admin', 'active', now()) ON CONFLICT (email) DO NOTHING")
            ->execute([':e' => $email, ':h' => password_hash($pw, PASSWORD_ARGON2ID), ':f' => $first, ':l' => $last]);
        Audit::log(null, 'init', 'system', null, ['admin' => $email, 'tenant' => $slug]);
        echo 'ok' . PHP_EOL;
        break;

    case 'list':
        foreach (Tenancy::all() as $t) {
            echo str_pad($t['slug'], 20) . str_pad($t['host'], 40) . ($t['is_platform'] ? 'Betreiber' : 'Verein') . PHP_EOL;
        }
        break;

    case 'sync':
        Tenancy::each(static function (array $t): void {
            echo 'synchronisiert: ' . $t['slug'] . PHP_EOL;
        });
        break;

    case 'can-create':
        $n = Tenancy::clubCount();
        if (!License::allowsNewClub($n)) {
            $s = License::status();
            fail('Lizenz (' . $s['state'] . ') erlaubt höchstens ' . $s['max_clubs'] . ' Verein(e), vorhanden: ' . $n, 3);
        }
        break;

    case 'license':
        echo json_encode(License::status(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        break;

    case 'report':
        $names = [];
        $n = 1;
        if (Tenancy::enabled()) {
            $n = Tenancy::clubCount();
            foreach (Tenancy::all() as $t) {
                if (!$t['is_platform']) {
                    $names[] = $t['slug'];
                }
            }
        }
        echo json_encode(License::report($n, $names), JSON_UNESCAPED_UNICODE) . PHP_EOL;
        break;

    case 'reset-admin':
        [$slug, $email] = array_pad(array_slice($argv, 2), 2, '');
        useSlug($slug);
        $pw = bin2hex(random_bytes(10));
        $st = Db::pdo()->prepare("UPDATE users SET password_hash = :h, status = 'active' WHERE email = :e AND role = 'admin' RETURNING id");
        $st->execute([':h' => password_hash($pw, PASSWORD_ARGON2ID), ':e' => strtolower($email)]);
        if (!$st->fetch()) {
            fail('Kein Admin mit dieser E-Mail gefunden.');
        }
        echo $pw . PHP_EOL;
        break;

    default:
        echo 'Aufruf: tenant.php init|list|sync|can-create|license|report|reset-admin' . PHP_EOL;
}
