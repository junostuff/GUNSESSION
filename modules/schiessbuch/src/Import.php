<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\Book;

use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Http;
use Schiessbuch\Request;
use Schiessbuch\ScopedRouter;
use Throwable;

/** CSV-Import von Schießbuch-Einträgen: erst prüfen (Trockenlauf), dann alles oder nichts importieren. Nur für Betreiber. */
final class Import
{
    private const MAX_BYTES = 1048576;
    private const MAX_ROWS = 2000;
    private const HEADERS = [
        'date' => ['datum', 'date', 'tag'],
        'kind' => ['waffenart', 'waffengattung', 'gattung', 'kind'],
        'discipline' => ['disziplin', 'discipline'],
        'weapon' => ['waffe', 'waffenbezeichnung', 'weapon'],
        'caliber' => ['kaliber', 'caliber'],
        'shots' => ['schüsse', 'schuesse', 'schusszahl', 'shots'],
        'range' => ['schießstand', 'schiessstand', 'stand', 'ort', 'range'],
        'score' => ['ergebnis', 'ringe', 'score'],
        'from' => ['von', 'uhrzeit von', 'beginn'],
        'to' => ['bis', 'uhrzeit bis', 'ende'],
        'note' => ['notiz', 'bemerkung', 'note'],
        'activity' => ['aktivität', 'aktivitaet', 'training/wettkampf', 'activity'],
    ];

    private static function readRows(string $csv): array
    {
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        if (!mb_check_encoding($csv, 'UTF-8')) {
            $csv = mb_convert_encoding($csv, 'UTF-8', 'Windows-1252');
        }
        $first = strtok($csv, "\n") ?: '';
        $delim = ';';
        $best = -1;
        foreach ([';', ',', "\t"] as $d) {
            $n = substr_count($first, $d);
            if ($n > $best) {
                $best = $n;
                $delim = $d;
            }
        }
        $h = fopen('php://temp', 'r+b');
        fwrite($h, $csv);
        rewind($h);
        $rows = [];
        while (($r = fgetcsv($h, 0, $delim, '"', '')) !== false) {
            $r = array_map(static fn($v): string => trim((string)$v), $r);
            if (count(array_filter($r, static fn(string $v): bool => $v !== '')) === 0) {
                continue;
            }
            $rows[] = $r;
            if (count($rows) > self::MAX_ROWS + 1) {
                break;
            }
        }
        fclose($h);
        return $rows;
    }

    private static function parseDate(string $s): ?string
    {
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2})$/', $s, $m)) {
            $y = (int)$m[3];
            if ($y < 100) {
                $y += 2000;
            }
            $d = (int)$m[1];
            $mo = (int)$m[2];
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) {
            [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        } else {
            return null;
        }
        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    private static function kinds(string $s): array
    {
        $l = mb_strtolower($s);
        $k = str_contains($l, 'kurz');
        $g = str_contains($l, 'lang');
        if (str_contains($l, '+') || ($k && $g)) {
            return ['kurz', 'lang'];
        }
        return $k ? ['kurz'] : ($g ? ['lang'] : []);
    }

    /** @return array{0: list<array>, 1: list<array>} Einträge und Fehler */
    private static function build(array $table, array $def, string $today): array
    {
        $head = array_map(static fn(string $h): string => mb_strtolower($h), $table[0]);
        $idx = [];
        foreach (self::HEADERS as $key => $names) {
            foreach ($head as $i => $h) {
                if (in_array($h, $names, true)) {
                    $idx[$key] = $i;
                    break;
                }
            }
        }
        if (!isset($idx['date'])) {
            return [[], [['line' => 1, 'message' => 'Die Spalte "Datum" fehlt in der Kopfzeile']]];
        }
        $get = static fn(array $r, string $k): string => isset($idx[$k]) ? (string)($r[$idx[$k]] ?? '') : '';
        $entries = [];
        $errors = [];
        foreach (array_slice($table, 1) as $n => $r) {
            $line = $n + 2;
            $date = self::parseDate($get($r, 'date'));
            if ($date === null) {
                $errors[] = ['line' => $line, 'message' => 'Datum ungültig: ' . $get($r, 'date')];
                continue;
            }
            if ($date > $today) {
                $errors[] = ['line' => $line, 'message' => 'Das Datum liegt in der Zukunft: ' . $date];
                continue;
            }
            if ($date < '2000-01-01') {
                $errors[] = ['line' => $line, 'message' => 'Das Datum ist zu alt: ' . $date];
                continue;
            }
            $kinds = self::kinds($get($r, 'kind'));
            if ($kinds === []) {
                $dk = (string)($def['weapon_kind'] ?? '');
                if (in_array($dk, ['kurz', 'lang'], true)) {
                    $kinds = [$dk];
                }
            }
            if ($kinds === []) {
                $errors[] = ['line' => $line, 'message' => 'Waffenart fehlt (Spalte "Waffenart" oder Standard wählen)'];
                continue;
            }
            if (count($kinds) === 2 && ($get($r, 'discipline') !== '' || $get($r, 'weapon') !== '' || $get($r, 'caliber') !== '')) {
                $errors[] = ['line' => $line, 'message' => 'Bei "Kurzwaffe + Langwaffe" keine Disziplin, Waffe oder Kaliber in der Zeile angeben, sondern zwei Zeilen verwenden'];
                continue;
            }
            foreach ($kinds as $kind) {
                $discipline = $get($r, 'discipline') !== '' ? $get($r, 'discipline') : (string)($def['discipline_' . $kind] ?? '');
                $label = $get($r, 'weapon') !== '' ? $get($r, 'weapon') : (string)($def['weapon_' . $kind] ?? '');
                $caliber = $get($r, 'caliber') !== '' ? $get($r, 'caliber') : (string)($def['caliber_' . $kind] ?? '');
                $range = $get($r, 'range') !== '' ? $get($r, 'range') : (string)($def['range_name'] ?? '');
                $shots = $get($r, 'shots') !== '' ? $get($r, 'shots') : (string)($def['shots'] ?? '');
                $missing = [];
                foreach ([['Disziplin', $discipline], ['Waffe', $label], ['Kaliber', $caliber], ['Schießstand', $range], ['Schüsse', $shots]] as [$name, $v]) {
                    if (trim($v) === '') {
                        $missing[] = $name;
                    }
                }
                if ($missing !== []) {
                    $errors[] = ['line' => $line, 'message' => 'Angaben fehlen (' . ($kind === 'kurz' ? 'Kurzwaffe' : 'Langwaffe') . '): ' . implode(', ', $missing) . ' - als Spalte oder Standardwert angeben'];
                    continue;
                }
                if (!ctype_digit($shots) || (int)$shots > 10000) {
                    $errors[] = ['line' => $line, 'message' => 'Schüsse müssen eine ganze Zahl von 0 bis 10000 sein: ' . $shots];
                    continue;
                }
                if (mb_strlen($discipline) > 120 || mb_strlen($label) > 80 || mb_strlen($caliber) > 30 || mb_strlen($range) > 120) {
                    $errors[] = ['line' => $line, 'message' => 'Ein Text ist zu lang (Disziplin 120, Waffe 80, Kaliber 30, Schießstand 120 Zeichen)'];
                    continue;
                }
                $score = $get($r, 'score');
                if ($score !== '' && (!ctype_digit($score) || (int)$score > 100000)) {
                    $errors[] = ['line' => $line, 'message' => 'Ergebnis muss eine ganze Zahl sein: ' . $score];
                    continue;
                }
                $times = [];
                foreach (['from', 'to'] as $tk) {
                    $t = $get($r, $tk);
                    if ($t !== '' && !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $t)) {
                        $errors[] = ['line' => $line, 'message' => 'Uhrzeit muss HH:MM sein: ' . $t];
                        continue 2;
                    }
                    $times[$tk] = $t === '' ? null : $t;
                }
                $entries[] = [
                    'date' => $date, 'kind' => $kind, 'discipline' => $discipline, 'label' => $label, 'caliber' => $caliber,
                    'shots' => (int)$shots, 'range' => $range, 'score' => $score === '' ? null : (int)$score,
                    'from' => $times['from'], 'to' => $times['to'],
                    'note' => mb_substr($get($r, 'note') !== '' ? $get($r, 'note') : 'CSV-Import', 0, 500),
                    'activity' => str_contains(mb_strtolower($get($r, 'activity')), 'wett') ? 'competition' : 'training',
                ];
            }
        }
        return [$entries, $errors];
    }

    public static function register(ScopedRouter $r): void
    {
        $r->add('POST', '/import', static function (Request $req): array {
            $j = $req->json();
            $csv = $j['csv'] ?? null;
            if (!is_string($csv) || trim($csv) === '') {
                Http::error(422, 'validation_error', 'csv fehlt');
            }
            if (strlen($csv) > self::MAX_BYTES) {
                Http::error(422, 'validation_error', 'Die Datei ist zu groß (höchstens 1 MB).');
            }
            $dry = ($j['dry_run'] ?? true) !== false;
            $def = is_array($j['defaults'] ?? null) ? $j['defaults'] : [];
            $def = array_map(static fn($v): string => is_string($v) ? trim($v) : '', $def);

            $me = $req->user['id'];
            $staff = in_array($req->user['role'], ['range_officer', 'admin'], true);
            $target = $me;
            $uidIn = $j['user_id'] ?? null;
            if (is_string($uidIn) && $uidIn !== '' && $uidIn !== $me) {
                if (!$staff) {
                    Http::error(403, 'forbidden', 'Keine Berechtigung');
                }
                if (!preg_match('/^[0-9a-f-]{36}$/', $uidIn)) {
                    Http::error(404, 'not_found', 'Mitglied nicht gefunden');
                }
                $chk = Db::pdo()->prepare('SELECT 1 FROM users WHERE id = CAST(:u AS uuid)');
                $chk->execute([':u' => $uidIn]);
                if (!$chk->fetch()) {
                    Http::error(404, 'not_found', 'Mitglied nicht gefunden');
                }
                $target = $uidIn;
            }
            $confirm = ($j['confirm'] ?? false) === true;
            if ($confirm) {
                if (!$staff) {
                    Http::error(403, 'forbidden', 'Nur Beauftragte können Einträge als bestätigt importieren.');
                }
                if ($target === $me) {
                    Http::error(403, 'forbidden', 'Eigene Einträge können nicht selbst bestätigt werden.');
                }
            }

            $table = self::readRows($csv);
            if (count($table) < 2) {
                Http::error(422, 'validation_error', 'Die Datei enthält keine Datenzeilen.');
            }
            if (count($table) > self::MAX_ROWS + 1) {
                Http::error(422, 'validation_error', 'Zu viele Zeilen (höchstens ' . self::MAX_ROWS . ').');
            }
            [$entries, $errors] = self::build($table, $def, date('Y-m-d'));

            $seen = [];
            if ($entries !== []) {
                $dates = array_column($entries, 'date');
                $st = Db::pdo()->prepare("SELECT to_char(shot_date, 'YYYY-MM-DD') AS d, weapon_kind AS k FROM sb_entries "
                    . 'WHERE user_id = CAST(:u AS uuid) AND shot_date BETWEEN CAST(:a AS date) AND CAST(:b AS date)');
                $st->execute([':u' => $target, ':a' => min($dates), ':b' => max($dates)]);
                foreach ($st->fetchAll() as $row) {
                    $seen[$row['d'] . '|' . $row['k']] = true;
                }
            }
            $unique = [];
            $dups = 0;
            foreach ($entries as $e) {
                $key = $e['date'] . '|' . $e['kind'];
                if (isset($seen[$key])) {
                    $dups++;
                    continue;
                }
                $seen[$key] = true;
                $unique[] = $e;
            }

            $result = [
                'dry_run' => $dry,
                'ok' => $errors === [],
                'to_import' => count($unique),
                'duplicates' => $dups,
                'imported' => 0,
                'error_count' => count($errors),
                'errors' => array_slice($errors, 0, 50),
                'preview' => array_slice($unique, 0, 8),
            ];
            if ($errors !== [] || $dry || $unique === []) {
                return $result;
            }

            $pdo = Db::pdo();
            $ins = $pdo->prepare('INSERT INTO sb_entries(user_id, shot_date, time_from, time_to, activity, discipline, weapon_label, caliber, '
                . 'weapon_kind, shots, score, range_name, note, status, confirmed_by, confirmed_at) '
                . 'VALUES (CAST(:u AS uuid), CAST(:d AS date), CAST(:f AS time), CAST(:t AS time), :act, :disc, :wl, :cal, :wk, :shots, :score, '
                . ':range, :note, :st, CAST(:cb AS uuid), CAST(:ca AS timestamptz))');
            $pdo->beginTransaction();
            try {
                foreach ($unique as $e) {
                    $ins->execute([
                        ':u' => $target, ':d' => $e['date'], ':f' => $e['from'], ':t' => $e['to'], ':act' => $e['activity'],
                        ':disc' => $e['discipline'], ':wl' => $e['label'], ':cal' => $e['caliber'], ':wk' => $e['kind'],
                        ':shots' => $e['shots'], ':score' => $e['score'], ':range' => $e['range'], ':note' => $e['note'],
                        ':st' => $confirm ? 'confirmed' : 'pending', ':cb' => $confirm ? $me : null, ':ca' => $confirm ? date('c') : null,
                    ]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            Audit::log($me, 'book_import', 'user', $target, ['entries' => count($unique), 'confirmed' => $confirm]);
            $result['imported'] = count($unique);
            return $result;
        }, 'admin');
    }
}
