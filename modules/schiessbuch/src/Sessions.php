<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\Book;

use PDOException;
use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Http;
use Schiessbuch\Request;
use Schiessbuch\ScopedRouter;

/** Termine (Trainings) mit Check-in. Ein Check-in erzeugt einen Schießbuch-Eintrag, den die Aufsicht bestätigt. */
final class Sessions
{
    private const COLS = "s.id::text AS id, s.title, to_char(s.session_date, 'YYYY-MM-DD') AS session_date, "
        . "to_char(s.time_from, 'HH24:MI') AS time_from, to_char(s.time_to, 'HH24:MI') AS time_to, s.range_name, s.note";

    private static function id(string $s): string
    {
        return preg_match('/^[0-9a-f-]{36}$/', $s) ? $s : Http::error(404, 'not_found', 'Nicht gefunden');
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

    public static function register(ScopedRouter $r): void
    {
        $r->add('GET', '/sessions', static function (Request $req): array {
            $past = ($req->query['scope'] ?? '') === 'past';
            $sql = 'SELECT ' . self::COLS . ', (SELECT count(*) FROM sb_entries x WHERE x.session_id = s.id) AS checkins, '
                . 'm.id::text AS my_entry, m.status AS my_status FROM sb_sessions s '
                . 'LEFT JOIN sb_entries m ON m.session_id = s.id AND m.user_id = CAST(:u AS uuid) '
                . 'WHERE s.session_date ' . ($past ? '<' : '>=') . ' CAST(:d AS date) '
                . 'ORDER BY s.session_date ' . ($past ? 'DESC' : '') . ', s.time_from NULLS FIRST LIMIT 60';
            $st = Db::pdo()->prepare($sql);
            $st->execute([':u' => $req->user['id'], ':d' => date('Y-m-d')]);
            $today = date('Y-m-d');
            return array_map(static function (array $s) use ($today): array {
                $s['checkins'] = (int)$s['checkins'];
                $s['is_today'] = $s['session_date'] === $today;
                return $s;
            }, $st->fetchAll());
        });

        $r->add('POST', '/sessions', static function (Request $req): never {
            $date = $req->str('session_date', 10, 10);
            if (!self::validDate($date)) {
                Http::error(422, 'validation_error', 'session_date ist kein gültiges Datum');
            }
            $st = Db::pdo()->prepare('INSERT INTO sb_sessions(title, session_date, time_from, time_to, range_name, note, created_by) '
                . 'VALUES (:t, CAST(:d AS date), CAST(:f AS time), CAST(:o AS time), :r, :n, CAST(:u AS uuid)) RETURNING id::text AS id');
            $st->execute([
                ':t' => $req->str('title', 1, 120),
                ':d' => $date,
                ':f' => self::time($req, 'time_from'),
                ':o' => self::time($req, 'time_to'),
                ':r' => $req->str('range_name', 1, 120),
                ':n' => $req->optStr('note', 500),
                ':u' => $req->user['id'],
            ]);
            $id = (string)$st->fetchColumn();
            Audit::log($req->user['id'], 'session_create', 'sb_session', $id);
            Http::json(201, ['id' => $id]);
        }, 'staff');

        $r->add('DELETE', '/sessions/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $st = Db::pdo()->prepare('DELETE FROM sb_sessions WHERE id = CAST(:i AS uuid) '
                . 'AND NOT EXISTS (SELECT 1 FROM sb_entries e WHERE e.session_id = sb_sessions.id) RETURNING id');
            $st->execute([':i' => $id]);
            if (!$st->fetch()) {
                Http::error(409, 'conflict', 'Der Termin existiert nicht oder hat bereits Check-ins und kann nicht gelöscht werden.');
            }
            Audit::log($req->user['id'], 'session_delete', 'sb_session', $id);
            return null;
        }, 'staff');

        $r->add('POST', '/sessions/{id}/checkin', static function (Request $req, array $p): never {
            $id = self::id($p['id']);
            $pdo = Db::pdo();
            $st = $pdo->prepare('SELECT ' . self::COLS . ' FROM sb_sessions s WHERE s.id = CAST(:i AS uuid)');
            $st->execute([':i' => $id]);
            $s = $st->fetch();
            if (!$s) {
                Http::error(404, 'not_found', 'Termin nicht gefunden');
            }
            if ($s['session_date'] !== date('Y-m-d')) {
                Http::error(409, 'conflict', 'Einchecken ist nur am Tag des Termins möglich.');
            }
            $j = $req->json();
            $shots = $j['shots'] ?? null;
            if (!is_int($shots) || $shots < 0 || $shots > 10000) {
                Http::error(422, 'validation_error', 'shots muss eine ganze Zahl von 0 bis 10000 sein');
            }
            $score = $j['score'] ?? null;
            if ($score !== null && (!is_int($score) || $score < 0 || $score > 100000)) {
                Http::error(422, 'validation_error', 'score muss eine ganze Zahl von 0 bis 100000 sein');
            }
            $activity = $req->optStr('activity', 12) ?? 'training';
            if (!in_array($activity, ['training', 'competition'], true)) {
                Http::error(422, 'validation_error', 'activity muss training oder competition sein');
            }
            $weaponId = $req->optStr('weapon_id', 36);
            if ($weaponId !== null) {
                $weaponId = self::id($weaponId);
                $w = $pdo->prepare('SELECT label, caliber, kind FROM sb_weapons WHERE id = CAST(:i AS uuid) AND user_id = CAST(:u AS uuid)');
                $w->execute([':i' => $weaponId, ':u' => $req->user['id']]);
                $row = $w->fetch();
                if (!$row) {
                    Http::error(422, 'validation_error', 'Waffe nicht gefunden');
                }
                [$label, $caliber, $kind] = [$row['label'], $row['caliber'], $row['kind']];
            } else {
                $label = $req->str('weapon_label', 1, 80);
                $caliber = $req->str('caliber', 1, 30);
                $kind = $req->str('weapon_kind', 1, 10);
                if (!in_array($kind, ['kurz', 'lang'], true)) {
                    Http::error(422, 'validation_error', 'weapon_kind muss kurz oder lang sein');
                }
            }
            try {
                $ins = $pdo->prepare('INSERT INTO sb_entries(user_id, shot_date, time_from, time_to, activity, discipline, weapon_id, '
                    . 'weapon_label, caliber, weapon_kind, shots, score, range_name, note, session_id) '
                    . 'VALUES (CAST(:u AS uuid), CAST(:d AS date), CAST(:f AS time), CAST(:t AS time), :act, :disc, CAST(:wid AS uuid), '
                    . ':wl, :cal, :wk, :shots, :score, :range, :note, CAST(:sid AS uuid)) RETURNING id::text AS id');
                $ins->execute([
                    ':u' => $req->user['id'], ':d' => $s['session_date'], ':f' => $s['time_from'], ':t' => $s['time_to'],
                    ':act' => $activity, ':disc' => $req->str('discipline', 1, 120), ':wid' => $weaponId,
                    ':wl' => $label, ':cal' => $caliber, ':wk' => $kind, ':shots' => $shots, ':score' => $score,
                    ':range' => $s['range_name'], ':note' => $req->optStr('note', 500), ':sid' => $id,
                ]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23505') {
                    Http::error(409, 'conflict', 'Du bist für diesen Termin bereits eingecheckt.');
                }
                throw $e;
            }
            $entryId = (string)$ins->fetchColumn();
            Audit::log($req->user['id'], 'book_checkin', 'sb_entry', $entryId, ['session' => $id]);
            Http::json(201, ['id' => $entryId]);
        });

        $r->add('GET', '/sessions/{id}/entries', static function (Request $req, array $p): array {
            $st = Db::pdo()->prepare("SELECT e.id::text AS id, u.first_name || ' ' || u.last_name AS member, u.member_no, e.discipline, "
                . 'e.weapon_label, e.caliber, e.shots, e.status, e.reject_reason '
                . 'FROM sb_entries e JOIN users u ON u.id = e.user_id WHERE e.session_id = CAST(:s AS uuid) '
                . 'ORDER BY u.last_name, u.first_name');
            $st->execute([':s' => self::id($p['id'])]);
            return $st->fetchAll();
        }, 'staff');

        $r->add('POST', '/sessions/{id}/confirm-all', static function (Request $req, array $p): array {
            $id = self::id($p['id']);
            $st = Db::pdo()->prepare("UPDATE sb_entries SET status = 'confirmed', confirmed_by = CAST(:c1 AS uuid), confirmed_at = now(), "
                . "reject_reason = NULL, updated_at = now() WHERE session_id = CAST(:s AS uuid) AND status = 'pending' "
                . 'AND user_id <> CAST(:c2 AS uuid) RETURNING id');
            $st->execute([':c1' => $req->user['id'], ':c2' => $req->user['id'], ':s' => $id]);
            $n = count($st->fetchAll());
            Audit::log($req->user['id'], 'session_confirm_all', 'sb_session', $id, ['confirmed' => $n]);
            return ['confirmed' => $n];
        }, 'staff');
    }
}
