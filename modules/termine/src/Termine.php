<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\Termine;

use DateTimeImmutable;
use PDOException;
use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Http;
use Schiessbuch\Request;
use Schiessbuch\ScopedRouter;

/**
 * Termine: Betreiber, Beauftragte und Schützen legen Termine an, alle Mitglieder sagen zu oder ab.
 * Ändern und Löschen dürfen der Ersteller sowie Beauftragte und Betreiber. Gastkonten legen keine Termine an.
 * Serientermine (wöchentlich, monatlich, jährlich, Enddatum optional): Von einer Serie existiert immer nur der nächste anstehende
 * Termin. Ist er vorbei, wird beim nächsten Aufruf der Liste der folgende angelegt. Zu- und Absagen hängen am einzelnen Termin
 * und bleiben unter den vergangenen Terminen sichtbar. Eine Serie lässt sich bis zu einem Datum aussetzen (paused_until)
 * und die Pause lässt sich vorzeitig beenden.
 */
final class Termine
{
    private const FREQ = ['weekly', 'monthly', 'yearly'];

    private const COLS = "e.id::text AS id, e.title, to_char(e.event_date, 'YYYY-MM-DD') AS event_date, "
        . "to_char(e.time_from, 'HH24:MI') AS time_from, to_char(e.time_to, 'HH24:MI') AS time_to, e.location, e.note, "
        . "e.created_by::text AS created_by, u.first_name || ' ' || u.last_name AS author, "
        . "e.series_id::text AS series_id, s.freq AS freq, to_char(s.until_date, 'YYYY-MM-DD') AS repeat_until, "
        . "to_char(s.paused_until, 'YYYY-MM-DD') AS paused_until";

    private const FROM = 'tm_events e LEFT JOIN users u ON u.id = e.created_by LEFT JOIN tm_series s ON s.id = e.series_id';

    private const SERIES_COLS = "s.id::text AS id, s.title, to_char(s.start_date, 'YYYY-MM-DD') AS start_date, "
        . "to_char(s.time_from, 'HH24:MI') AS time_from, to_char(s.time_to, 'HH24:MI') AS time_to, s.location, s.note, s.freq, "
        . "to_char(s.until_date, 'YYYY-MM-DD') AS until_date, to_char(s.paused_until, 'YYYY-MM-DD') AS paused_until, "
        . "array_to_string(ARRAY(SELECT to_char(x, 'YYYY-MM-DD') FROM unnest(s.skip_dates) x), ',') AS skip, s.created_by::text AS created_by";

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
        if ($t === '') {
            $t = null;
        }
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

    /** Wiederholung aus der Anfrage: [Muster oder null, Enddatum oder null]. */
    private static function rule(Request $req, string $date, ?string $keep = null): array
    {
        $f = $req->optStr('repeat', 10);
        if ($f === null || $f === '') {
            $f = $keep;
        }
        if ($f !== null && !in_array($f, self::FREQ, true)) {
            Http::error(422, 'validation_error', 'repeat muss weekly, monthly oder yearly sein');
        }
        $u = $req->optStr('repeat_until', 10);
        if ($u === '') {
            $u = null;
        }
        if ($u !== null) {
            if (!self::validDate($u)) {
                Http::error(422, 'validation_error', 'repeat_until ist kein gültiges Datum');
            }
            if ($u < $date) {
                Http::error(422, 'validation_error', 'Das Enddatum liegt vor dem Termin.');
            }
        }
        return [$f, $u];
    }

    private static function event(string $id): array
    {
        $st = Db::pdo()->prepare('SELECT ' . self::COLS . ' FROM ' . self::FROM . ' WHERE e.id = CAST(:i AS uuid)');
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

    /** n-tes Vorkommen ab dem Starttag. Monatsende wird abgeschnitten (31. Januar -> 28. Februar). */
    private static function occurrence(string $start, string $freq, int $n): string
    {
        $s = new DateTimeImmutable($start);
        if ($freq === 'weekly') {
            return $s->modify('+' . (7 * $n) . ' days')->format('Y-m-d');
        }
        $months = $freq === 'monthly' ? $n : 12 * $n;
        $m0 = (int)$s->format('n') - 1 + $months;
        $y = (int)$s->format('Y') + intdiv($m0, 12);
        $m = $m0 % 12 + 1;
        $last = (int)(new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->format('t');
        return sprintf('%04d-%02d-%02d', $y, $m, min((int)$s->format('j'), $last));
    }

    /** Erstes Vorkommen am oder nach $from, ohne ausgelassene Tage und nicht nach dem Enddatum. */
    private static function nextDate(array $s, string $from): ?string
    {
        $skip = ($s['skip'] ?? '') === '' ? [] : explode(',', (string)$s['skip']);
        $n = 0;
        $diff = (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($s['start_date']))->format('%r%a');
        if ($diff < 0) {
            $per = ['weekly' => 7, 'monthly' => 31, 'yearly' => 366][$s['freq']];
            $n = max(0, intdiv(-$diff, $per) - 1);
        }
        for ($i = 0; $i < 5000; $i++, $n++) {
            $d = self::occurrence($s['start_date'], $s['freq'], $n);
            if ($s['until_date'] !== null && $d > $s['until_date']) {
                return null;
            }
            if ($d >= $from && !in_array($d, $skip, true)) {
                return $d;
            }
        }
        return null;
    }

    private static function insertEvent(array $d, ?string $seriesId, ?string $userId): string
    {
        $st = Db::pdo()->prepare('INSERT INTO tm_events(title, event_date, time_from, time_to, location, note, created_by, series_id) '
            . 'VALUES (:t, CAST(:d AS date), CAST(:f AS time), CAST(:o AS time), :l, :n, CAST(:u AS uuid), CAST(:s AS uuid)) '
            . 'ON CONFLICT (series_id, event_date) WHERE series_id IS NOT NULL DO NOTHING RETURNING id::text AS id');
        $st->execute($d + [':u' => $userId, ':s' => $seriesId]);
        return (string)$st->fetchColumn();
    }

    /** Legt für jede Serie ohne kommenden Termin den nächsten an, bei einer Pause erst nach deren Ende. */
    public static function ensure(): void
    {
        $today = date('Y-m-d');
        $st = Db::pdo()->prepare('SELECT ' . self::SERIES_COLS . ' FROM tm_series s WHERE (s.until_date IS NULL OR s.until_date >= CAST(:d AS date)) '
            . 'AND NOT EXISTS (SELECT 1 FROM tm_events e WHERE e.series_id = s.id AND e.event_date >= CAST(:d AS date))');
        $st->execute([':d' => $today]);
        foreach ($st->fetchAll() as $s) {
            $from = $today;
            if ($s['paused_until'] !== null && $s['paused_until'] >= $from) {
                $from = date('Y-m-d', strtotime($s['paused_until'] . ' +1 day'));
            }
            $d = self::nextDate($s, $from);
            if ($d === null) {
                continue;
            }
            self::insertEvent([':t' => $s['title'], ':d' => $d, ':f' => $s['time_from'], ':o' => $s['time_to'], ':l' => $s['location'], ':n' => $s['note']],
                $s['id'], $s['created_by']);
        }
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
            self::ensure();
            $sql = 'SELECT ' . self::COLS . ", (SELECT count(*) FROM tm_rsvp r WHERE r.event_id = e.id AND r.response = 'yes') AS yes_count, "
                . "(SELECT count(*) FROM tm_rsvp r WHERE r.event_id = e.id AND r.response = 'no') AS no_count, "
                . 'm.response AS my_response, m.comment AS my_comment '
                . 'FROM ' . self::FROM . ' '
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
            $d = self::data($req);
            [$freq, $until] = self::rule($req, $d[':d']);
            $pdo = Db::pdo();
            if ($freq === null) {
                $id = self::insertEvent($d, null, $req->user['id']);
            } else {
                $pdo->beginTransaction();
                try {
                    $st = $pdo->prepare('INSERT INTO tm_series(title, start_date, time_from, time_to, location, note, freq, until_date, created_by) '
                        . 'VALUES (:t, CAST(:d AS date), CAST(:f AS time), CAST(:o AS time), :l, :n, :q, CAST(:e AS date), CAST(:u AS uuid)) RETURNING id::text AS id');
                    $st->execute($d + [':q' => $freq, ':e' => $until, ':u' => $req->user['id']]);
                    $sid = (string)$st->fetchColumn();
                    $id = self::insertEvent($d, $sid, $req->user['id']);
                    $pdo->commit();
                } catch (\Throwable $x) {
                    $pdo->rollBack();
                    throw $x;
                }
                self::ensure();
            }
            Audit::log($req->user['id'], 'event_create', 'tm_event', $id, $freq !== null ? ['repeat' => $freq] : null);
            Http::json(201, ['id' => $id]);
        });

        // scope=this (Standard): nur dieser Termin. scope=series: Vorlage der Serie und alle kommenden Termine (nur für anstehende Termine).
        $r->add('PUT', '/events/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $e = self::editable($req, $id);
            $d = self::data($req);
            $scope = (string)($req->json()['scope'] ?? 'this');
            $pdo = Db::pdo();
            if ($e['series_id'] !== null && $scope === 'series') {
                if ($e['event_date'] < date('Y-m-d')) {
                    Http::error(409, 'conflict', 'Vergangene Termine lassen sich nur einzeln ändern.');
                }
                [$freq, $until] = self::rule($req, $d[':d'], (string)$e['freq']);
                $start = $d[':d'] !== $e['event_date'] ? $d[':d'] : null;
                $pdo->beginTransaction();
                try {
                    $pdo->prepare('UPDATE tm_series SET title = :t, time_from = CAST(:f AS time), time_to = CAST(:o AS time), location = :l, note = :n, '
                        . 'freq = :q, until_date = CAST(:e AS date), start_date = COALESCE(CAST(:s AS date), start_date), updated_at = now() WHERE id = CAST(:i AS uuid)')
                        ->execute([':t' => $d[':t'], ':f' => $d[':f'], ':o' => $d[':o'], ':l' => $d[':l'], ':n' => $d[':n'],
                            ':q' => $freq, ':e' => $until, ':s' => $start, ':i' => $e['series_id']]);
                    $pdo->prepare('UPDATE tm_events SET title = :t, time_from = CAST(:f AS time), time_to = CAST(:o AS time), location = :l, note = :n, updated_at = now() '
                        . 'WHERE series_id = CAST(:i AS uuid) AND event_date >= CAST(:today AS date)')
                        ->execute([':t' => $d[':t'], ':f' => $d[':f'], ':o' => $d[':o'], ':l' => $d[':l'], ':n' => $d[':n'],
                            ':i' => $e['series_id'], ':today' => date('Y-m-d')]);
                    if ($start !== null) {
                        $pdo->prepare('UPDATE tm_events SET event_date = CAST(:d AS date) WHERE id = CAST(:i AS uuid)')->execute([':d' => $start, ':i' => $id]);
                    }
                    $pdo->commit();
                } catch (\Throwable $x) {
                    $pdo->rollBack();
                    throw $x;
                }
                Audit::log($req->user['id'], 'event_update', 'tm_event', $id, ['scope' => 'series']);
                return null;
            }
            $st = $pdo->prepare('UPDATE tm_events SET title = :t, event_date = CAST(:d AS date), time_from = CAST(:f AS time), '
                . 'time_to = CAST(:o AS time), location = :l, note = :n, updated_at = now() WHERE id = CAST(:i AS uuid)');
            $st->execute($d + [':i' => $id]);
            Audit::log($req->user['id'], 'event_update', 'tm_event', $id);
            return null;
        });

        // Serie bis einschließlich $until aussetzen: Termine bis dahin entfallen, der nächste folgt danach.
        $r->add('POST', '/events/{id}/pause', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $e = self::editable($req, $id);
            if ($e['series_id'] === null) {
                Http::error(409, 'conflict', 'Nur Serientermine lassen sich aussetzen.');
            }
            $until = $req->str('until', 10, 10);
            $today = date('Y-m-d');
            if (!self::validDate($until) || $until < $today) {
                Http::error(422, 'validation_error', 'until muss ein gültiges Datum ab heute sein');
            }
            $pdo = Db::pdo();
            $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE tm_series SET paused_until = CAST(:u AS date), updated_at = now() WHERE id = CAST(:s AS uuid)')
                    ->execute([':u' => $until, ':s' => $e['series_id']]);
                $pdo->prepare('DELETE FROM tm_events WHERE series_id = CAST(:s AS uuid) AND event_date >= CAST(:d AS date) AND event_date <= CAST(:u AS date)')
                    ->execute([':s' => $e['series_id'], ':d' => $today, ':u' => $until]);
                $pdo->commit();
            } catch (\Throwable $x) {
                $pdo->rollBack();
                throw $x;
            }
            self::ensure();
            Audit::log($req->user['id'], 'event_pause', 'tm_event', $id, ['until' => $until]);
            return null;
        });

        // Pause vorzeitig beenden: Der nächste Termin ab heute gilt wieder, spätere überschüssige Termine der Serie werden gelöscht.
        $r->add('POST', '/events/{id}/resume', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $e = self::editable($req, $id);
            if ($e['series_id'] === null) {
                Http::error(409, 'conflict', 'Nur Serientermine lassen sich aussetzen.');
            }
            $pdo = Db::pdo();
            $today = date('Y-m-d');
            $st = $pdo->prepare('SELECT ' . self::SERIES_COLS . ' FROM tm_series s WHERE s.id = CAST(:s AS uuid)');
            $st->execute([':s' => $e['series_id']]);
            $s = $st->fetch();
            if (!$s || $s['paused_until'] === null || $s['paused_until'] < $today) {
                Http::error(409, 'conflict', 'Die Serie ist nicht ausgesetzt.');
            }
            $next = self::nextDate($s, $today);
            $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE tm_series SET paused_until = NULL, updated_at = now() WHERE id = CAST(:s AS uuid)')
                    ->execute([':s' => $e['series_id']]);
                $pdo->prepare('DELETE FROM tm_events WHERE series_id = CAST(:s AS uuid) AND event_date >= CAST(:d AS date) '
                    . 'AND (CAST(:n AS date) IS NULL OR event_date <> CAST(:n AS date))')
                    ->execute([':s' => $e['series_id'], ':d' => $today, ':n' => $next]);
                $pdo->commit();
            } catch (\Throwable $x) {
                $pdo->rollBack();
                throw $x;
            }
            self::ensure();
            Audit::log($req->user['id'], 'event_resume', 'tm_event', $id);
            return null;
        });

        // scope=this (Standard): nur dieser Termin. Bei anstehenden Serienterminen entfällt er, die Serie läuft weiter.
        // scope=series: Serie beenden, dieser und alle kommenden Termine werden gelöscht, vergangene bleiben.
        $r->add('DELETE', '/events/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $e = self::editable($req, $id);
            $scope = (string)($req->query['scope'] ?? 'this');
            $pdo = Db::pdo();
            $today = date('Y-m-d');
            if ($e['series_id'] !== null && $scope === 'series') {
                $pdo->beginTransaction();
                try {
                    $pdo->prepare('DELETE FROM tm_events WHERE series_id = CAST(:s AS uuid) AND event_date >= CAST(:d AS date)')
                        ->execute([':s' => $e['series_id'], ':d' => $today]);
                    $pdo->prepare('UPDATE tm_series SET until_date = CAST(:y AS date), updated_at = now() WHERE id = CAST(:s AS uuid)')
                        ->execute([':y' => date('Y-m-d', strtotime('-1 day')), ':s' => $e['series_id']]);
                    $pdo->commit();
                } catch (\Throwable $x) {
                    $pdo->rollBack();
                    throw $x;
                }
                Audit::log($req->user['id'], 'event_delete', 'tm_event', $id, ['scope' => 'series']);
                return null;
            }
            if ($e['series_id'] !== null && $e['event_date'] >= $today) {
                $pdo->prepare('UPDATE tm_series SET skip_dates = array_append(skip_dates, CAST(:d AS date)), updated_at = now() WHERE id = CAST(:s AS uuid)')
                    ->execute([':d' => $e['event_date'], ':s' => $e['series_id']]);
            }
            $pdo->prepare('DELETE FROM tm_events WHERE id = CAST(:i AS uuid)')->execute([':i' => $id]);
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
