<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\Book;

use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Http;
use Schiessbuch\Request;
use Schiessbuch\ScopedRouter;

final class Routes
{
    private const WEAPON_COLS = 'id::text AS id, label, manufacturer, model, caliber, kind, wbk_no';
    private const ENTRY_COLS = "e.id::text AS id, e.user_id::text AS user_id, to_char(e.shot_date, 'YYYY-MM-DD') AS shot_date, "
        . "to_char(e.time_from, 'HH24:MI') AS time_from, to_char(e.time_to, 'HH24:MI') AS time_to, e.activity, e.discipline, "
        . 'COALESCE(e.weapon_id, e.club_weapon_id)::text AS weapon_id, e.weapon_label, e.caliber, e.weapon_kind, e.shots, e.score, e.range_name, e.note, '
        . 'e.status, e.reject_reason, e.confirmed_at';

    public static function register(ScopedRouter $r): void
    {
        $r->add('GET', '/ui.js', static function (Request $req): never {
            header('Content-Type: application/javascript; charset=utf-8');
            header('Cache-Control: no-cache');
            echo UiPatch::build(dirname(__DIR__));
            exit;
        }, null);

        self::weaponRoutes($r);
        self::entryRoutes($r);
        self::reviewRoutes($r);
        self::reportRoutes($r);
    }

    private static function id(string $s): string
    {
        return preg_match('/^[0-9a-f-]{36}$/', $s) ? $s : Http::error(404, 'not_found', 'Nicht gefunden');
    }

    private static function isStaff(Request $req): bool
    {
        return in_array($req->user['role'], ['range_officer', 'admin'], true);
    }

    /** Eigene Benutzer-ID; Beauftragte dürfen mit user_id auch fremde Daten lesen. */
    private static function subject(Request $req): string
    {
        $q = (string)($req->query['user_id'] ?? '');
        if ($q === '' || $q === $req->user['id']) {
            return $req->user['id'];
        }
        if (!self::isStaff($req)) {
            Http::error(403, 'forbidden', 'Keine Berechtigung');
        }
        return self::id($q);
    }

    private static function dateParam(Request $req, string $key): ?string
    {
        $v = (string)($req->query[$key] ?? '');
        if ($v === '') {
            return null;
        }
        $d = \DateTime::createFromFormat('Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) {
            Http::error(422, 'validation_error', $key . ' muss ein Datum (JJJJ-MM-TT) sein');
        }
        return $v;
    }

    /* ---------- Waffen ---------- */

    /** Ist das Modul Vereinswaffen in diesem Verein installiert? */
    public static function hasClubWeapons(): bool
    {
        $v = Db::pdo()->query("SELECT to_regclass('vw_weapons')::text")->fetchColumn();
        return is_string($v) && $v !== '';
    }

    /**
     * Sucht eine Waffe für einen Eintrag: erst unter den eigenen Waffen, dann unter den verfügbaren Vereinswaffen.
     * Ergebnis: [Bezeichnung, Kaliber, Art, ID der eigenen Waffe oder null, ID der Vereinswaffe oder null].
     *
     * @return array{0:string,1:string,2:string,3:?string,4:?string}|null
     */
    public static function lookupWeapon(string $id, string $userId): ?array
    {
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT label, caliber, kind FROM sb_weapons WHERE id = CAST(:i AS uuid) AND user_id = CAST(:u AS uuid)');
        $st->execute([':i' => $id, ':u' => $userId]);
        $w = $st->fetch();
        if ($w) {
            return [$w['label'], $w['caliber'], $w['kind'], $id, null];
        }
        if (self::hasClubWeapons()) {
            $st = $pdo->prepare("SELECT label, caliber, kind FROM vw_weapons WHERE id = CAST(:i AS uuid) AND status = 'available'");
            $st->execute([':i' => $id]);
            $w = $st->fetch();
            if ($w) {
                return ['Vereinswaffe: ' . $w['label'], $w['caliber'], $w['kind'], null, $id];
            }
        }
        return null;
    }

    private static function weaponData(Request $req): array
    {
        $kind = $req->str('kind', 1, 10);
        if (!in_array($kind, ['kurz', 'lang'], true)) {
            Http::error(422, 'validation_error', 'kind muss kurz oder lang sein');
        }
        return [
            ':label' => $req->str('label', 1, 80),
            ':man' => $req->optStr('manufacturer', 80),
            ':model' => $req->optStr('model', 80),
            ':cal' => $req->str('caliber', 1, 30),
            ':kind' => $kind,
            ':wbk' => $req->optStr('wbk_no', 40),
        ];
    }

    private static function weaponRoutes(ScopedRouter $r): void
    {
        $r->add('GET', '/weapons', static function (Request $req): array {
            $st = Db::pdo()->prepare('SELECT ' . Routes::WEAPON_COLS . ' FROM sb_weapons WHERE user_id = CAST(:u AS uuid) ORDER BY sort_order, label');
            $st->execute([':u' => $req->user['id']]);
            $rows = $st->fetchAll();
            if (($req->query['own'] ?? '') !== '1' && self::hasClubWeapons()) {
                $club = Db::pdo()->query("SELECT id::text AS id, 'Vereinswaffe: ' || label AS label, manufacturer, model, caliber, kind, "
                    . "'Vereinswaffe' AS wbk_no FROM vw_weapons WHERE status = 'available' ORDER BY label");
                $rows = array_merge($rows, $club->fetchAll());
            }
            return $rows;
        });

        $r->add('POST', '/weapons', static function (Request $req): never {
            $data = self::weaponData($req);
            $st = Db::pdo()->prepare('INSERT INTO sb_weapons(user_id, label, manufacturer, model, caliber, kind, wbk_no, sort_order) '
                . 'VALUES (CAST(:u AS uuid), :label, :man, :model, :cal, :kind, :wbk, '
                . '(SELECT COALESCE(max(sort_order), 0) + 1 FROM sb_weapons WHERE user_id = CAST(:u2 AS uuid))) RETURNING ' . Routes::WEAPON_COLS);
            $st->execute([':u' => $req->user['id'], ':u2' => $req->user['id']] + $data);
            Http::json(201, $st->fetch());
        });

        // Vor PUT /weapons/{id} registrieren, sonst würde {id} das Wort order verschlucken.
        $r->add('PUT', '/weapons/order', static function (Request $req): ?array {
            $ids = $req->json()['ids'] ?? null;
            if (!is_array($ids) || count($ids) > 500) {
                Http::error(422, 'validation_error', 'ids muss eine Liste von Waffen-IDs sein');
            }
            $clean = [];
            foreach ($ids as $i) {
                $clean[] = self::id(is_string($i) ? $i : '');
            }
            $pdo = Db::pdo();
            $st = $pdo->prepare('UPDATE sb_weapons SET sort_order = :o WHERE id = CAST(:i AS uuid) AND user_id = CAST(:u AS uuid)');
            $pdo->beginTransaction();
            foreach ($clean as $n => $id) {
                $st->execute([':o' => $n + 1, ':i' => $id, ':u' => $req->user['id']]);
            }
            $pdo->commit();
            return null;
        });

        $r->add('PUT', '/weapons/{id}', static function (Request $req, array $p): array {
            $id = self::id($p['id']);
            $data = self::weaponData($req);
            $st = Db::pdo()->prepare('UPDATE sb_weapons SET label = :label, manufacturer = :man, model = :model, caliber = :cal, '
                . 'kind = :kind, wbk_no = :wbk WHERE id = CAST(:i AS uuid) AND user_id = CAST(:u AS uuid) RETURNING ' . Routes::WEAPON_COLS);
            $st->execute([':i' => $id, ':u' => $req->user['id']] + $data);
            $row = $st->fetch();
            if (!$row) {
                Http::error(404, 'not_found', 'Waffe nicht gefunden');
            }
            return $row;
        });

        $r->add('DELETE', '/weapons/{id}', static function (Request $req, array $p): ?array {
            $st = Db::pdo()->prepare('DELETE FROM sb_weapons WHERE id = CAST(:i AS uuid) AND user_id = CAST(:u AS uuid) RETURNING id');
            $st->execute([':i' => self::id($p['id']), ':u' => $req->user['id']]);
            if (!$st->fetch()) {
                Http::error(404, 'not_found', 'Waffe nicht gefunden');
            }
            return null;
        });
    }

    /* ---------- Einträge ---------- */

    private static function time(Request $req, string $key): ?string
    {
        $t = $req->optStr($key, 5);
        if ($t !== null && !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $t)) {
            Http::error(422, 'validation_error', $key . ' muss eine Uhrzeit (HH:MM) sein');
        }
        return $t;
    }

    private static function intField(array $j, string $key, int $min, int $max, bool $required): ?int
    {
        $v = $j[$key] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                Http::error(422, 'validation_error', $key . ' fehlt');
            }
            return null;
        }
        if (!is_int($v) || $v < $min || $v > $max) {
            Http::error(422, 'validation_error', $key . ' muss eine ganze Zahl von ' . $min . ' bis ' . $max . ' sein');
        }
        return $v;
    }

    private static function entryData(Request $req): array
    {
        $j = $req->json();
        $date = $req->str('shot_date', 10, 10);
        $d = \DateTime::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            Http::error(422, 'validation_error', 'shot_date ist kein gültiges Datum');
        }
        if ($date > date('Y-m-d')) {
            Http::error(422, 'validation_error', 'Das Datum liegt in der Zukunft');
        }
        $activity = $req->optStr('activity', 12) ?? 'training';
        if (!in_array($activity, ['training', 'competition'], true)) {
            Http::error(422, 'validation_error', 'activity muss training oder competition sein');
        }
        $weaponId = $req->optStr('weapon_id', 36);
        $clubId = null;
        if ($weaponId !== null) {
            $found = self::lookupWeapon(self::id($weaponId), $req->user['id']);
            if ($found === null) {
                Http::error(422, 'validation_error', 'Waffe nicht gefunden');
            }
            [$label, $caliber, $kind, $weaponId, $clubId] = $found;
        } else {
            $label = $req->str('weapon_label', 1, 80);
            $caliber = $req->str('caliber', 1, 30);
            $kind = $req->str('weapon_kind', 1, 10);
            if (!in_array($kind, ['kurz', 'lang'], true)) {
                Http::error(422, 'validation_error', 'weapon_kind muss kurz oder lang sein');
            }
        }
        return [
            ':date' => $date,
            ':tf' => self::time($req, 'time_from'),
            ':tt' => self::time($req, 'time_to'),
            ':act' => $activity,
            ':disc' => $req->str('discipline', 1, 120),
            ':wid' => $weaponId,
            ':cwid' => $clubId,
            ':wl' => $label,
            ':cal' => $caliber,
            ':wk' => $kind,
            ':shots' => self::intField($j, 'shots', 0, 10000, true),
            ':score' => self::intField($j, 'score', 0, 100000, false),
            ':range' => $req->str('range_name', 1, 120),
            ':note' => $req->optStr('note', 500),
        ];
    }

    private static function entryRoutes(ScopedRouter $r): void
    {
        $r->add('GET', '/entries', static function (Request $req): array {
            $sql = 'SELECT ' . Routes::ENTRY_COLS . ' FROM sb_entries e WHERE e.user_id = CAST(:u AS uuid)';
            $p = [':u' => self::subject($req)];
            if (($from = self::dateParam($req, 'from')) !== null) {
                $sql .= ' AND e.shot_date >= CAST(:from AS date)';
                $p[':from'] = $from;
            }
            if (($to = self::dateParam($req, 'to')) !== null) {
                $sql .= ' AND e.shot_date <= CAST(:to AS date)';
                $p[':to'] = $to;
            }
            $status = (string)($req->query['status'] ?? '');
            if (in_array($status, ['pending', 'confirmed', 'rejected'], true)) {
                $sql .= ' AND e.status = :s';
                $p[':s'] = $status;
            }
            $st = Db::pdo()->prepare($sql . ' ORDER BY e.shot_date DESC, e.created_at DESC LIMIT 500');
            $st->execute($p);
            return $st->fetchAll();
        });

        $r->add('POST', '/entries', static function (Request $req): never {
            $data = self::entryData($req);
            $st = Db::pdo()->prepare('INSERT INTO sb_entries(user_id, shot_date, time_from, time_to, activity, discipline, weapon_id, club_weapon_id, '
                . 'weapon_label, caliber, weapon_kind, shots, score, range_name, note) VALUES (CAST(:u AS uuid), CAST(:date AS date), '
                . 'CAST(:tf AS time), CAST(:tt AS time), :act, :disc, CAST(:wid AS uuid), CAST(:cwid AS uuid), :wl, :cal, :wk, :shots, :score, :range, :note) '
                . 'RETURNING id::text AS id');
            $st->execute([':u' => $req->user['id']] + $data);
            $id = (string)$st->fetchColumn();
            Audit::log($req->user['id'], 'book_entry_create', 'sb_entry', $id);
            Http::json(201, ['id' => $id]);
        });

        $r->add('PUT', '/entries/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $data = self::entryData($req);
            $st = Db::pdo()->prepare('UPDATE sb_entries SET shot_date = CAST(:date AS date), time_from = CAST(:tf AS time), '
                . 'time_to = CAST(:tt AS time), activity = :act, discipline = :disc, weapon_id = CAST(:wid AS uuid), '
                . 'club_weapon_id = CAST(:cwid AS uuid), weapon_label = :wl, '
                . "caliber = :cal, weapon_kind = :wk, shots = :shots, score = :score, range_name = :range, note = :note, status = 'pending', "
                . 'reject_reason = NULL, confirmed_by = NULL, confirmed_at = NULL, updated_at = now() '
                . "WHERE id = CAST(:i AS uuid) AND user_id = CAST(:u AS uuid) AND status IN ('pending', 'rejected') RETURNING id");
            $st->execute([':i' => $id, ':u' => $req->user['id']] + $data);
            if (!$st->fetch()) {
                Http::error(409, 'conflict', 'Der Eintrag ist bereits bestätigt oder nicht vorhanden und kann nicht geändert werden.');
            }
            Audit::log($req->user['id'], 'book_entry_update', 'sb_entry', $id);
            return null;
        });

        $r->add('DELETE', '/entries/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $st = Db::pdo()->prepare("DELETE FROM sb_entries WHERE id = CAST(:i AS uuid) AND user_id = CAST(:u AS uuid) AND status IN ('pending', 'rejected') RETURNING id");
            $st->execute([':i' => $id, ':u' => $req->user['id']]);
            if (!$st->fetch()) {
                Http::error(409, 'conflict', 'Der Eintrag ist bereits bestätigt oder nicht vorhanden und kann nicht gelöscht werden.');
            }
            Audit::log($req->user['id'], 'book_entry_delete', 'sb_entry', $id);
            return null;
        });
    }

    /* ---------- Bestätigung durch Beauftragte ---------- */

    private static function decide(Request $req, string $id, string $status, ?string $reason): ?array
    {
        $st = Db::pdo()->prepare('UPDATE sb_entries SET status = :s, confirmed_by = CAST(:c AS uuid), confirmed_at = now(), '
            . 'reject_reason = :r, updated_at = now() WHERE id = CAST(:i AS uuid) AND status = \'pending\' '
            . 'AND user_id <> CAST(:c AS uuid) RETURNING id');
        $st->execute([':s' => $status, ':c' => $req->user['id'], ':r' => $reason, ':i' => $id]);
        if (!$st->fetch()) {
            $o = Db::pdo()->prepare('SELECT user_id::text FROM sb_entries WHERE id = CAST(:i AS uuid)');
            $o->execute([':i' => $id]);
            $owner = $o->fetchColumn();
            if ($owner === false) {
                Http::error(404, 'not_found', 'Eintrag nicht gefunden');
            }
            if ($owner === $req->user['id']) {
                Http::error(403, 'forbidden', 'Eigene Einträge können nicht selbst bestätigt werden.');
            }
            Http::error(409, 'conflict', 'Der Eintrag wartet nicht mehr auf Bestätigung.');
        }
        Audit::log($req->user['id'], 'book_entry_' . $status, 'sb_entry', $id, $reason === null ? [] : ['reason' => $reason]);
        return null;
    }

    private static function reviewRoutes(ScopedRouter $r): void
    {
        $r->add('GET', '/entries/pending', static function (Request $req): array {
            $st = Db::pdo()->query('SELECT ' . Routes::ENTRY_COLS . ", u.first_name || ' ' || u.last_name AS member, u.member_no "
                . "FROM sb_entries e JOIN users u ON u.id = e.user_id WHERE e.status = 'pending' "
                . 'ORDER BY e.shot_date, e.created_at LIMIT 500');
            return $st->fetchAll();
        }, 'staff');

        $r->add('POST', '/entries/{id}/confirm', static fn(Request $req, array $p): ?array =>
            self::decide($req, self::id($p['id']), 'confirmed', null), 'staff');

        $r->add('POST', '/entries/{id}/reject', static function (Request $req, array $p): ?array {
            $reason = $req->str('reason', 1, 300);
            return self::decide($req, self::id($p['id']), 'rejected', $reason);
        }, 'staff');
    }

    /* ---------- Übersicht und Export ---------- */

    private static function reportRoutes(ScopedRouter $r): void
    {
        $r->add('GET', '/summary', static function (Request $req): array {
            $uid = self::subject($req);
            $pdo = Db::pdo();
            $st = $pdo->prepare("SELECT count(*) FROM sb_entries WHERE user_id = CAST(:u AS uuid) AND status = 'confirmed' "
                . "AND shot_date > current_date - interval '12 months'");
            $st->execute([':u' => $uid]);
            $total = (int)$st->fetchColumn();
            $st = $pdo->prepare("SELECT to_char(m, 'YYYY-MM') AS month, count(e.id) AS n FROM generate_series("
                . "date_trunc('month', current_date) - interval '12 months', date_trunc('month', current_date) - interval '1 month', "
                . "interval '1 month') AS m LEFT JOIN sb_entries e ON e.user_id = CAST(:u AS uuid) AND e.status = 'confirmed' "
                . "AND date_trunc('month', e.shot_date) = m GROUP BY m ORDER BY m");
            $st->execute([':u' => $uid]);
            $months = [];
            $all = true;
            foreach ($st->fetchAll() as $row) {
                $months[] = ['month' => $row['month'], 'count' => (int)$row['n']];
                $all = $all && (int)$row['n'] > 0;
            }
            return [
                'total_12m' => $total,
                'meets_18' => $total >= 18,
                'months' => $months,
                'all_months_covered' => $all,
                'note' => 'Orientierung nach § 14 Abs. 3 WaffG (in 12 Monaten jeden Monat oder 18 Mal). Maßgeblich ist die Bescheinigung von Verband und Behörde.',
            ];
        });

        $r->add('GET', '/export', static function (Request $req): never {
            $uid = self::subject($req);
            $from = self::dateParam($req, 'from');
            $to = self::dateParam($req, 'to');
            $sql = 'SELECT ' . Routes::ENTRY_COLS . " FROM sb_entries e WHERE e.user_id = CAST(:u AS uuid) AND e.status = 'confirmed'";
            $p = [':u' => $uid];
            if ($from === null) {
                $sql .= " AND e.shot_date > current_date - interval '12 months'";
            } else {
                $sql .= ' AND e.shot_date >= CAST(:from AS date)';
                $p[':from'] = $from;
            }
            if ($to !== null) {
                $sql .= ' AND e.shot_date <= CAST(:to AS date)';
                $p[':to'] = $to;
            }
            $st = Db::pdo()->prepare($sql . ' ORDER BY e.shot_date, e.time_from NULLS FIRST');
            $st->execute($p);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="schiessbuch-' . date('Y-m-d') . '.csv"');
            header('Cache-Control: no-store');
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            $safe = static fn($v): string => preg_match('/^[=+@\-]/', (string)$v) ? "'" . $v : (string)$v;
            fputcsv($out, ['Datum', 'Von', 'Bis', 'Art', 'Disziplin', 'Waffe', 'Kaliber', 'Schüsse', 'Ergebnis', 'Schießstand', 'Notiz'], ';');
            foreach ($st->fetchAll() as $e) {
                fputcsv($out, [
                    $e['shot_date'], $e['time_from'], $e['time_to'], $e['activity'] === 'competition' ? 'Wettkampf' : 'Training',
                    $safe($e['discipline']), $safe($e['weapon_label']), $safe($e['caliber']), $e['shots'], $e['score'],
                    $safe($e['range_name']), $safe((string)$e['note']),
                ], ';');
            }
            fclose($out);
            exit;
        });
    }
}
