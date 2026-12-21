<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\Book;

use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Http;
use Schiessbuch\Request;
use Schiessbuch\ScopedRouter;

/**
 * Auszüge ohne Zeitbegrenzung und mit allen Status:
 * - je Mitglied (Beauftragte und Betreiber): anzeigen, drucken, PDF
 * - Behördenauskunft über alle Einträge des Vereins einschließlich Gäste (nur Betreiber): anzeigen, PDF, CSV.
 *   Der Anlass ist Pflicht, jeder Abruf landet im unveränderlichen Protokoll (audit_log).
 */
final class Auszug
{
    private const STATUS = ['confirmed' => 'Bestätigt', 'pending' => 'Offen', 'rejected' => 'Abgelehnt'];
    private const ACTIVITY = ['training' => 'Training', 'competition' => 'Wettkampf'];

    private static function date(Request $req, string $key): ?string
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

    private static function status(Request $req): ?string
    {
        $s = (string)($req->query['status'] ?? '');
        if ($s === '') {
            return null;
        }
        if (!isset(self::STATUS[$s])) {
            Http::error(422, 'validation_error', 'status muss confirmed, pending oder rejected sein');
        }
        return $s;
    }

    private static function reason(Request $req): string
    {
        $v = trim((string)($req->query['reason'] ?? ''));
        $len = mb_strlen($v);
        if ($len < 5 || $len > 200) {
            Http::error(422, 'validation_error', 'Bitte Anlass oder Aktenzeichen der Behörde angeben (5 bis 200 Zeichen).');
        }
        return $v;
    }

    private static function de(?string $iso): string
    {
        return $iso === null || $iso === '' ? '' : implode('.', array_reverse(explode('-', substr($iso, 0, 10))));
    }

    private static function period(?string $from, ?string $to): string
    {
        if ($from === null && $to === null) {
            return 'gesamter Zeitraum';
        }
        return ($from !== null ? self::de($from) : 'Beginn') . ' bis ' . ($to !== null ? self::de($to) : 'heute');
    }

    /** @return list<array<string,mixed>> */
    private static function rows(?string $uid, ?string $from, ?string $to, ?string $status): array
    {
        $sql = "SELECT e.id::text AS id, to_char(e.shot_date, 'YYYY-MM-DD') AS shot_date, to_char(e.time_from, 'HH24:MI') AS time_from, "
            . "to_char(e.time_to, 'HH24:MI') AS time_to, e.activity, e.discipline, e.weapon_label, e.weapon_kind, e.caliber, e.shots, e.score, "
            . "e.range_name, e.note, e.status, e.reject_reason, to_char(e.confirmed_at, 'DD.MM.YYYY') AS confirmed_on, "
            . "c.first_name || ' ' || c.last_name AS confirmer, u.id::text AS user_id, u.last_name, u.first_name, u.member_no, g.home_club "
            . 'FROM sb_entries e JOIN users u ON u.id = e.user_id LEFT JOIN users c ON c.id = e.confirmed_by '
            . 'LEFT JOIN gs_guests g ON g.user_id = e.user_id WHERE true';
        $p = [];
        if ($uid !== null) {
            $sql .= ' AND e.user_id = CAST(:u AS uuid)';
            $p[':u'] = $uid;
        }
        if ($from !== null) {
            $sql .= ' AND e.shot_date >= CAST(:f AS date)';
            $p[':f'] = $from;
        }
        if ($to !== null) {
            $sql .= ' AND e.shot_date <= CAST(:t AS date)';
            $p[':t'] = $to;
        }
        if ($status !== null) {
            $sql .= ' AND e.status = :s';
            $p[':s'] = $status;
        }
        $sql .= ' ORDER BY u.last_name, u.first_name, e.shot_date, e.time_from NULLS FIRST, e.created_at';
        $st = Db::pdo()->prepare($sql);
        $st->execute($p);
        return array_map(static fn(array $e): array => [
            'id' => $e['id'],
            'shot_date' => $e['shot_date'],
            'time_from' => $e['time_from'],
            'time_to' => $e['time_to'],
            'activity' => $e['activity'],
            'discipline' => $e['discipline'],
            'weapon_label' => $e['weapon_label'],
            'weapon_kind' => $e['weapon_kind'],
            'caliber' => $e['caliber'],
            'shots' => (int)$e['shots'],
            'score' => $e['score'] === null ? null : (int)$e['score'],
            'range_name' => $e['range_name'],
            'note' => $e['note'],
            'status' => $e['status'],
            'reject_reason' => $e['reject_reason'],
            'confirmer' => trim((string)$e['confirmer']),
            'confirmed_on' => (string)$e['confirmed_on'],
            'user_id' => $e['user_id'],
            'member' => $e['last_name'] . ', ' . $e['first_name'],
            'member_no' => $e['member_no'],
            'guest_of' => $e['home_club'],
        ], $st->fetchAll());
    }

    private static function club(): array
    {
        return Db::pdo()->query('SELECT club_name, address FROM club_settings WHERE id = 1')->fetch() ?: ['club_name' => '', 'address' => null];
    }

    private static function clubLine(): string
    {
        $c = self::club();
        return 'Verein: ' . $c['club_name'] . ($c['address'] ? ', ' . $c['address'] : '');
    }

    private static function member(Request $req): array
    {
        $uid = (string)($req->query['user_id'] ?? '');
        if (!preg_match('/^[0-9a-f-]{36}$/', $uid)) {
            Http::error(404, 'not_found', 'Mitglied nicht gefunden');
        }
        $st = Db::pdo()->prepare('SELECT id::text AS id, first_name, last_name, member_no FROM users WHERE id = CAST(:u AS uuid)');
        $st->execute([':u' => $uid]);
        $m = $st->fetch();
        if (!$m) {
            Http::error(404, 'not_found', 'Mitglied nicht gefunden');
        }
        return ['id' => $m['id'], 'name' => $m['first_name'] . ' ' . $m['last_name'], 'member_no' => $m['member_no']];
    }

    private static function who(Request $req): string
    {
        return $req->user['first_name'] . ' ' . $req->user['last_name'];
    }

    /** Erzeugt das PDF (A4 quer) mit Kopfzeilen, Tabelle über alle Seiten und Unterschriftszeile. */
    private static function pdf(string $title, array $meta, array $rows, bool $withMember, string $footer): string
    {
        $pdf = new Pdf();
        $pdf->footer = $footer;
        $x0 = 40.0;
        $tableW = 762.0;
        $cols = $withMember
            ? [['Datum', 52], ['Mitglied', 120], ['Art', 48], ['Disziplin', 130], ['Waffe', 100], ['Kaliber', 44], ['Schüsse', 36], ['Schießstand', 90], ['Status', 70], ['Bestätigt durch', 72]]
            : [['Datum', 54], ['Uhrzeit', 58], ['Art', 50], ['Disziplin', 140], ['Waffe', 120], ['Kaliber', 48], ['Schüsse', 38], ['Schießstand', 100], ['Status', 64], ['Bestätigt durch', 90]];
        $head = static function (Pdf $pdf, array $cols, float $x0, float $tableW, float $y): float {
            $x = $x0;
            foreach ($cols as [$name, $w]) {
                $pdf->text($x, $y, $name, 8.5, true);
                $x += $w;
            }
            $pdf->line($x0, $y + 4, $x0 + $tableW, $y + 4, 0.8);
            return $y + 17;
        };
        $pdf->text($x0, 55, $title, 16, true);
        $y = 80.0;
        foreach ($meta as $m) {
            $pdf->text($x0, $y, $m, 10);
            $y += 16;
        }
        $y = $head($pdf, $cols, $x0, $tableW, $y + 8);
        if ($rows === []) {
            $pdf->text($x0, $y, 'Keine Einträge im gewählten Bereich.', 10);
            $y += 20;
        }
        foreach ($rows as $e) {
            if ($y > 505) {
                $pdf->newPage();
                $y = $head($pdf, $cols, $x0, $tableW, 60.0);
            }
            $time = $e['time_from'] ? $e['time_from'] . ($e['time_to'] ? '-' . $e['time_to'] : '') : '';
            $by = trim($e['confirmer'] . ' ' . $e['confirmed_on']);
            $status = self::STATUS[$e['status']] ?? $e['status'];
            $activity = self::ACTIVITY[$e['activity']] ?? $e['activity'];
            if ($withMember) {
                $cells = [self::de($e['shot_date']), $e['member'] . ($e['member_no'] ? ' (' . $e['member_no'] . ')' : ''), $activity, $e['discipline'],
                    $e['weapon_label'], $e['caliber'], (string)$e['shots'], $e['range_name'], $status, $by];
            } else {
                $cells = [self::de($e['shot_date']), $time, $activity, $e['discipline'], $e['weapon_label'], $e['caliber'],
                    (string)$e['shots'], $e['range_name'], $status, $by];
            }
            $x = $x0;
            foreach ($cols as $k => [, $w]) {
                $pdf->text($x, $y, Pdf::fit((string)$cells[$k], $w - 4, 8), 8);
                $x += $w;
            }
            $y += 15;
        }
        if ($y > 450) {
            $pdf->newPage();
            $y = 60.0;
        }
        $y += 36;
        $pdf->line($x0, $y, $x0 + 230, $y, 0.6);
        $pdf->line($x0 + 300, $y, $x0 + 640, $y, 0.6);
        $pdf->text($x0, $y + 12, 'Ort, Datum', 8);
        $pdf->text($x0 + 300, $y + 12, 'Stempel und Unterschrift des Vereins / der Schießleitung', 8);
        return $pdf->output();
    }

    private static function sendPdf(string $body, string $name): never
    {
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $name . '-' . date('Y-m-d') . '.pdf"');
        header('Cache-Control: no-store');
        header('Content-Length: ' . strlen($body));
        echo $body;
        exit;
    }

    private static function cell(mixed $v): string
    {
        $s = (string)$v;
        return $s !== '' && str_contains("=+-@\t\r", $s[0]) ? "'" . $s : $s;
    }

    private static function csv(array $rows): string
    {
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, ['Datum', 'Von', 'Bis', 'Mitglied', 'Mitgliedsnummer', 'Gast von', 'Art', 'Disziplin', 'Waffe', 'Waffenart', 'Kaliber',
            'Schüsse', 'Ergebnis', 'Schießstand', 'Status', 'Bestätigt durch', 'Bestätigt am', 'Ablehnungsgrund', 'Notiz'], ';', '"', '');
        foreach ($rows as $e) {
            fputcsv($fh, array_map([self::class, 'cell'], [
                self::de($e['shot_date']), $e['time_from'], $e['time_to'], $e['member'], $e['member_no'], $e['guest_of'],
                self::ACTIVITY[$e['activity']] ?? $e['activity'], $e['discipline'], $e['weapon_label'],
                $e['weapon_kind'] === 'lang' ? 'Langwaffe' : 'Kurzwaffe', $e['caliber'], $e['shots'], $e['score'], $e['range_name'],
                self::STATUS[$e['status']] ?? $e['status'], $e['confirmer'], $e['confirmed_on'], $e['reject_reason'], $e['note'],
            ]), ';', '"', '');
        }
        rewind($fh);
        return (string)stream_get_contents($fh);
    }

    private static function authority(Request $req, string $format): array
    {
        $reason = self::reason($req);
        $from = self::date($req, 'from');
        $to = self::date($req, 'to');
        $status = self::status($req);
        $rows = self::rows(null, $from, $to, $status);
        $members = [];
        $guests = [];
        foreach ($rows as $e) {
            $members[$e['user_id']] = true;
            if ($e['guest_of'] !== null) {
                $guests[$e['user_id']] = true;
            }
        }
        Audit::log($req->user['id'], 'authority_export', 'sb_entries', null, [
            'format' => $format, 'reason' => $reason, 'from' => $from, 'to' => $to, 'status' => $status,
            'rows' => count($rows), 'members' => count($members),
        ]);
        return [
            'rows' => $rows, 'reason' => $reason, 'from' => $from, 'to' => $to, 'status' => $status,
            'members' => count($members), 'guests' => count($guests),
        ];
    }

    public static function register(ScopedRouter $r): void
    {
        // Alle Einträge eines Mitglieds als Anzeige.
        $r->add('GET', '/auszug', static function (Request $req): array {
            $m = self::member($req);
            $from = self::date($req, 'from');
            $to = self::date($req, 'to');
            $status = self::status($req);
            $rows = self::rows($m['id'], $from, $to, $status);
            Audit::log($req->user['id'], 'member_export', 'user', $m['id'], ['format' => 'view', 'from' => $from, 'to' => $to, 'status' => $status, 'rows' => count($rows)]);
            return ['member' => $m, 'period' => self::period($from, $to), 'entries' => $rows];
        }, 'staff');

        $r->add('GET', '/auszug.pdf', static function (Request $req): never {
            $m = self::member($req);
            $from = self::date($req, 'from');
            $to = self::date($req, 'to');
            $status = self::status($req);
            $rows = self::rows($m['id'], $from, $to, $status);
            Audit::log($req->user['id'], 'member_export', 'user', $m['id'], ['format' => 'pdf', 'from' => $from, 'to' => $to, 'status' => $status, 'rows' => count($rows)]);
            $meta = [
                self::clubLine(),
                'Mitglied: ' . $m['name'] . ($m['member_no'] ? ' (Mitgl.-Nr. ' . $m['member_no'] . ')' : ''),
                'Zeitraum: ' . self::period($from, $to) . '   Status: ' . ($status !== null ? self::STATUS[$status] : 'alle') . '   Einträge: ' . count($rows),
            ];
            $body = self::pdf('Schießbuch - alle Einträge eines Mitglieds', $meta, $rows, false,
                'erstellt am ' . date('d.m.Y') . ' von ' . self::who($req) . ' mit dem digitalen Schiessbuch');
            self::sendPdf($body, 'schiessbuch-mitglied');
        }, 'staff');

        // Behördenauskunft: alle Einträge des Vereins, nur Betreiber, mit Anlass und Protokoll.
        $r->add('GET', '/behoerde', static function (Request $req): array {
            $a = self::authority($req, 'view');
            return [
                'club' => self::club()['club_name'], 'period' => self::period($a['from'], $a['to']), 'reason' => $a['reason'],
                'count' => count($a['rows']), 'members' => $a['members'], 'guests' => $a['guests'], 'entries' => $a['rows'],
            ];
        }, 'admin');

        $r->add('GET', '/behoerde.pdf', static function (Request $req): never {
            $a = self::authority($req, 'pdf');
            $meta = [
                self::clubLine(),
                'Zeitraum: ' . self::period($a['from'], $a['to']) . '   Status: ' . ($a['status'] !== null ? self::STATUS[$a['status']] : 'alle'),
                'Einträge: ' . count($a['rows']) . '   Mitglieder: ' . $a['members'] . ' (davon Gäste: ' . $a['guests'] . ')',
                'Anlass / Aktenzeichen: ' . $a['reason'],
            ];
            $body = self::pdf('Auskunft an die Behörde - alle Schießbucheinträge des Vereins', $meta, $a['rows'], true,
                'abgerufen am ' . date('d.m.Y') . ' von ' . self::who($req) . ' - Abruf im Protokoll gespeichert');
            self::sendPdf($body, 'behoerdenauskunft');
        }, 'admin');

        $r->add('GET', '/behoerde.csv', static function (Request $req): never {
            $a = self::authority($req, 'csv');
            $body = self::csv($a['rows']);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="behoerdenauskunft-' . date('Y-m-d') . '.csv"');
            header('Cache-Control: no-store');
            header('Content-Length: ' . strlen($body));
            echo $body;
            exit;
        }, 'admin');
    }
}
