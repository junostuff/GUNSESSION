<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\Termine;

use PDOException;
use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Http;
use Schiessbuch\Request;
use Schiessbuch\ScopedRouter;

/**
 * Termine: Betreiber, Beauftragte und Schützen legen Termine an, alle Mitglieder sagen zu oder ab.
 * Ändern und Löschen dürfen der Ersteller sowie Beauftragte und Betreiber. Gastkonten legen keine Termine an.
 */
final class Termine
{
    private const COLS = "e.id::text AS id, e.title, to_char(e.event_date, 'YYYY-MM-DD') AS event_date, "
        . "to_char(e.time_from, 'HH24:MI') AS time_from, to_char(e.time_to, 'HH24:MI') AS time_to, e.location, e.note, "
        . "e.created_by::text AS created_by, u.first_name || ' ' || u.last_name AS author";

    private static function id(string $s): string
    {
        return preg_match('/^[0-9a-f-]{36}$/', $s) ? $s : Http::error(404, 'not_found', 'Nicht gefunden');
    }

    private static function isStaff(Request $req): bool
    {
        return in_array($req->user['role'], ['range_officer', 'admin'], true);
    }

    private static function isGuest(string $userId): bool
    {
        try {
            $st = Db::pdo()->prepare('SELECT 1 FROM gs_guests WHERE user_id = CAST(:u AS uuid)');
            $st->execute([':u' => $userId]);
            return (bool)$st->fetchColumn();
        } catch (PDOException) {
            return false;
        }
    }

    private static function validDate(string $d): bool
    {
        $x = \DateTime::createFromFormat('Y-m-d', $d);
        return $x !== false && $x->format('Y-m-d') === $d;
    }

    private static function time(Request $req, string $key): ?string
    {
        $t = $req->optStr($key, 5);
        if ($t !== null && !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $t)) {
            Http::error(422, 'validation_error', $key . ' muss eine Uhrzeit (HH:MM) sein');
        }
        return $t;
    }

    private static function data(Request $req): array
    {
        $date = $req->str('event_date', 10, 10);
        if (!self::validDate($date)) {
            Http::error(422, 'validation_error', 'event_date ist kein gültiges Datum');
        }
        $from = self::time($req, 'time_from');
        $to = self::time($req, 'time_to');
        if ($from !== null && $to !== null && $to < $from) {
            Http::error(422, 'validation_error', 'Das Ende liegt vor dem Beginn.');
        }
        return [
            ':t' => $req->str('title', 1, 120),
            ':d' => $date,
            ':f' => $from,
            ':o' => $to,
            ':l' => $req->str('location', 1, 120),
            ':n' => $req->optStr('note', 500),
        ];
    }

    private static function event(string $id): array
    {
        $st = Db::pdo()->prepare('SELECT ' . self::COLS . ' FROM tm_events e LEFT JOIN users u ON u.id = e.created_by WHERE e.id = CAST(:i AS uuid)');
        $st->execute([':i' => $id]);
        $e = $st->fetch();
        if (!$e) {
            Http::error(404, 'not_found', 'Termin nicht gefunden');
        }
        return $e;
    }

    private static function canEdit(Request $req, array $e): bool
    {
        return self::isStaff($req) || $e['created_by'] === $req->user['id'];
    }

    private static function editable(Request $req, string $id): array
    {
        $e = self::event($id);
        if (!self::canEdit($req, $e)) {
            Http::error(403, 'forbidden', 'Nur der Ersteller sowie Beauftragte und Betreiber dürfen diesen Termin ändern.');
        }
        return $e;
    }

    public static function register(ScopedRouter $r): void
    {
        $r->add('GET', '/ui.js', static function (Request $req): never {
            header('Content-Type: application/javascript; charset=utf-8');
            header('Cache-Control: no-cache');
            readfile(dirname(__DIR__) . '/ui.js');
            exit;
        }, null);

        // Kommende Termine (heute und später) oder mit scope=past die vergangenen.
        $r->add('GET', '/events', static function (Request $req): array {
            $past = ($req->query['scope'] ?? '') === 'past';
            $sql = 'SELECT ' . self::COLS . ", (SELECT count(*) FROM tm_rsvp r WHERE r.event_id = e.id AND r.response = 'yes') AS yes_count, "
                . "(SELECT count(*) FROM tm_rsvp r WHERE r.event_id = e.id AND r.response = 'no') AS no_count, "
                . 'm.response AS my_response, m.comment AS my_comment '
                . 'FROM tm_events e LEFT JOIN users u ON u.id = e.created_by '
                . 'LEFT JOIN tm_rsvp m ON m.event_id = e.id AND m.user_id = CAST(:u AS uuid) '
                . 'WHERE e.event_date ' . ($past ? '<' : '>=') . ' CAST(:d AS date) '
                . 'ORDER BY e.event_date ' . ($past ? 'DESC' : 'ASC') . ', e.time_from NULLS FIRST LIMIT 100';
            $st = Db::pdo()->prepare($sql);
            $st->execute([':u' => $req->user['id'], ':d' => date('Y-m-d')]);
            $uid = $req->user['id'];
            $staff = self::isStaff($req);
            $today = date('Y-m-d');
            return array_map(static function (array $e) use ($uid, $staff, $today): array {
                $e['yes_count'] = (int)$e['yes_count'];
                $e['no_count'] = (int)$e['no_count'];
                $e['is_today'] = $e['event_date'] === $today;
                $e['is_past'] = $e['event_date'] < $today;
                $e['can_edit'] = $staff || $e['created_by'] === $uid;
                return $e;
            }, $st->fetchAll());
        });

        $r->add('POST', '/events', static function (Request $req): never {
            if (self::isGuest($req->user['id'])) {
                Http::error(403, 'forbidden', 'Gäste können keine Termine anlegen.');
            }
            $st = Db::pdo()->prepare('INSERT INTO tm_events(title, event_date, time_from, time_to, location, note, created_by) '
                . 'VALUES (:t, CAST(:d AS date), CAST(:f AS time), CAST(:o AS time), :l, :n, CAST(:u AS uuid)) RETURNING id::text AS id');
            $st->execute(self::data($req) + [':u' => $req->user['id']]);
            $id = (string)$st->fetchColumn();
            Audit::log($req->user['id'], 'event_create', 'tm_event', $id);
            Http::json(201, ['id' => $id]);
        });

        $r->add('PUT', '/events/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            self::editable($req, $id);
            $st = Db::pdo()->prepare('UPDATE tm_events SET title = :t, event_date = CAST(:d AS date), time_from = CAST(:f AS time), '
                . 'time_to = CAST(:o AS time), location = :l, note = :n, updated_at = now() WHERE id = CAST(:i AS uuid)');
            $st->execute(self::data($req) + [':i' => $id]);
            Audit::log($req->user['id'], 'event_update', 'tm_event', $id);
            return null;
        });

        $r->add('DELETE', '/events/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            self::editable($req, $id);
            Db::pdo()->prepare('DELETE FROM tm_events WHERE id = CAST(:i AS uuid)')->execute([':i' => $id]);
            Audit::log($req->user['id'], 'event_delete', 'tm_event', $id);
            return null;
        });

        // Zusage oder Absage des angemeldeten Mitglieds (nur für heutige und kommende Termine).
        $r->add('PUT', '/events/{id}/rsvp', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $e = self::event($id);
            if ($e['event_date'] < date('Y-m-d')) {
                Http::error(409, 'conflict', 'Für vergangene Termine kann nicht mehr zu- oder abgesagt werden.');
            }
            $response = $req->json()['response'] ?? null;
            if (!in_array($response, ['yes', 'no'], true)) {
                Http::error(422, 'validation_error', 'response muss yes oder no sein');
            }
            $st = Db::pdo()->prepare('INSERT INTO tm_rsvp(event_id, user_id, response, comment) VALUES (CAST(:e AS uuid), CAST(:u AS uuid), :r, :c) '
                . 'ON CONFLICT (event_id, user_id) DO UPDATE SET response = EXCLUDED.response, comment = EXCLUDED.comment, updated_at = now()');
            $st->execute([':e' => $id, ':u' => $req->user['id'], ':r' => $response, ':c' => $req->optStr('comment', 200)]);
            Audit::log($req->user['id'], 'event_rsvp', 'tm_event', $id, ['response' => $response]);
            return null;
        });

        $r->add('DELETE', '/events/{id}/rsvp', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $e = self::event($id);
            if ($e['event_date'] < date('Y-m-d')) {
                Http::error(409, 'conflict', 'Für vergangene Termine kann die Antwort nicht mehr zurückgenommen werden.');
            }
            Db::pdo()->prepare('DELETE FROM tm_rsvp WHERE event_id = CAST(:e AS uuid) AND user_id = CAST(:u AS uuid)')
                ->execute([':e' => $id, ':u' => $req->user['id']]);
            return null;
        });

        // Zusagen sehen alle Mitglieder. Absagen mit Namen und Anmerkungen sehen nur Ersteller, Beauftragte und Betreiber.
        $r->add('GET', '/events/{id}/rsvp', static function (Request $req, array $p): array {
            $id = self::id($p['id']);
            $e = self::event($id);
            $edit = self::canEdit($req, $e);
            $st = Db::pdo()->prepare("SELECT r.response, r.comment, u.first_name || ' ' || u.last_name AS name FROM tm_rsvp r "
                . 'JOIN users u ON u.id = r.user_id WHERE r.event_id = CAST(:i AS uuid) ORDER BY u.last_name, u.first_name');
            $st->execute([':i' => $id]);
            $yes = [];
            $no = [];
            $noCount = 0;
            foreach ($st->fetchAll() as $row) {
                if ($row['response'] === 'yes') {
                    $yes[] = ['name' => $row['name'], 'comment' => $edit ? $row['comment'] : null];
                } else {
                    $noCount++;
                    $no[] = ['name' => $row['name'], 'comment' => $row['comment']];
                }
            }
            return ['yes' => $yes, 'no' => $edit ? $no : null, 'no_count' => $noCount];
        });
    }
}
