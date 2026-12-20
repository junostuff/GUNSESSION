<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\Book;

use Schiessbuch\Db;
use Schiessbuch\Http;
use Schiessbuch\Request;
use Schiessbuch\ScopedRouter;

/** Minimaler PDF-Erzeuger: Text und Linien auf A4 quer, Standardschriften Helvetica (WinAnsi). */
final class Pdf
{
    public const W = 842;
    public const H = 595;
    public string $footer = '';
    /** @var list<string> */
    private array $pages = [];
    private string $cur = '';

    public function newPage(): void
    {
        $this->pages[] = $this->cur;
        $this->cur = '';
    }

    private static function esc(string $s): string
    {
        $s = (string)preg_replace('/[\x00-\x1F\x7F]/', '', $s);
        $s = mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }

    private static function t(float $x, float $yTop, string $s, float $size, bool $bold): string
    {
        return sprintf("BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, self::H - $yTop, self::esc($s));
    }

    /** Schneidet Text grob auf die Spaltenbreite zu (Helvetica ca. 0,5 em pro Zeichen). */
    public static function fit(string $s, float $width, float $size): string
    {
        $max = max(1, (int)floor($width / ($size * 0.5)));
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }

    public function text(float $x, float $yTop, string $s, float $size = 10, bool $bold = false): void
    {
        $this->cur .= self::t($x, $yTop, $s, $size, $bold);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $w = 0.5): void
    {
        $this->cur .= sprintf("%.2F w %.2F %.2F m %.2F %.2F l S\n", $w, $x1, self::H - $y1, $x2, self::H - $y2);
    }

    public function output(): string
    {
        $pages = $this->pages;
        if ($this->cur !== '') {
            $pages[] = $this->cur;
        }
        $total = count($pages);
        $objs = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];
        foreach ($pages as $i => $content) {
            $content .= self::t(40, 575, 'Seite ' . ($i + 1) . ' von ' . $total . ' - ' . $this->footer, 7, false);
            $cid = 5 + 2 * $i;
            $pid = 6 + 2 * $i;
            $objs[$cid] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream';
            $objs[$pid] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::W . ' ' . self::H . '] '
                . '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $cid . ' 0 R >>';
            $kids[] = $pid . ' 0 R';
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $total . ' >>';
        ksort($objs);
        $out = "%PDF-1.4\n";
        $off = [];
        foreach ($objs as $id => $body) {
            $off[$id] = strlen($out);
            $out .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $max = (int)max(array_keys($objs));
        $out .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $out .= sprintf("%010d 00000 n \n", $off[$i]);
        }
        return $out . "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }
}

final class Report
{
    /** Hinweise zu Erwerb und Besitz (§ 14 WaffG). Die erste Zeile ist die Überschrift. */
    private const NOTES = [
        'Hinweise zum Erwerb und Besitz von Waffen durch Sportschützen (§ 14 WaffG)',
        '- Erwerb (Abs. 3): Der Schießsport mit erlaubnispflichtigen Schusswaffen wird seit mindestens 12 Monaten im Verein betrieben, und in den letzten 12 Monaten wurde in jedem ganzen Monat mindestens einmal oder insgesamt 18 Mal geschossen.',
        '- Die zu erwerbende Waffe muss für eine Disziplin der Sportordnung des Schießsportverbandes zugelassen und erforderlich sein. Das bescheinigt der Schießsportverband, nicht der Verein.',
        '- Innerhalb von sechs Monaten dürfen in der Regel nicht mehr als zwei Schusswaffen erworben werden.',
        '- Mehr als drei halbautomatische Langwaffen oder mehr als zwei mehrschüssige Kurzwaffen für Patronenmunition: Der Verband muss zusätzlich bescheinigen, dass die Waffe für weitere Disziplinen oder den Wettkampfsport benötigt wird (Abs. 5).',
        '- Besitz (Abs. 4): In den letzten 24 Monaten mit einer eigenen Waffe mindestens einmal alle drei Monate oder mindestens sechsmal innerhalb von jeweils 12 Monaten schießen. Zehn Jahre nach der ersten Eintragung genügt die Vereinsmitgliedschaft.',
        'Maßgeblich sind Gesetz sowie die Vorgaben von Verband und Waffenbehörde. Dieser Hinweis ist keine Rechtsberatung.',
    ];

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

    private static function de(string $iso): string
    {
        return implode('.', array_reverse(explode('-', substr($iso, 0, 10))));
    }

    public static function register(ScopedRouter $r): void
    {
        $r->add('GET', '/export.pdf', static function (Request $req): never {
            $uid = $req->user['id'];
            $q = (string)($req->query['user_id'] ?? '');
            if ($q !== '' && $q !== $uid) {
                if (!in_array($req->user['role'], ['range_officer', 'admin'], true)) {
                    Http::error(403, 'forbidden', 'Keine Berechtigung');
                }
                if (!preg_match('/^[0-9a-f-]{36}$/', $q)) {
                    Http::error(404, 'not_found', 'Nicht gefunden');
                }
                $uid = $q;
            }
            $from = self::dateParam($req, 'from') ?? (new \DateTime('today'))->modify('-12 months +1 day')->format('Y-m-d');
            $to = self::dateParam($req, 'to') ?? date('Y-m-d');

            $pdo = Db::pdo();
            $st = $pdo->prepare('SELECT first_name, last_name, member_no FROM users WHERE id = CAST(:u AS uuid)');
            $st->execute([':u' => $uid]);
            $member = $st->fetch();
            if (!$member) {
                Http::error(404, 'not_found', 'Mitglied nicht gefunden');
            }
            $club = $pdo->query('SELECT club_name, address FROM club_settings WHERE id = 1')->fetch();

            $st = $pdo->prepare("SELECT to_char(e.shot_date, 'YYYY-MM-DD') AS shot_date, to_char(e.time_from, 'HH24:MI') AS time_from, "
                . "to_char(e.time_to, 'HH24:MI') AS time_to, e.activity, e.discipline, e.weapon_label, e.caliber, e.shots, e.range_name, "
                . "c.first_name || ' ' || c.last_name AS confirmer, to_char(e.confirmed_at, 'DD.MM.YY') AS confirmed_on "
                . 'FROM sb_entries e LEFT JOIN users c ON c.id = e.confirmed_by '
                . "WHERE e.user_id = CAST(:u AS uuid) AND e.status = 'confirmed' "
                . 'AND e.shot_date BETWEEN CAST(:f AS date) AND CAST(:t AS date) ORDER BY e.shot_date, e.time_from NULLS FIRST');
            $st->execute([':u' => $uid, ':f' => $from, ':t' => $to]);
            $rows = $st->fetchAll();
            $months = [];
            foreach ($rows as $e) {
                $months[substr($e['shot_date'], 0, 7)] = true;
            }

            $pdf = new Pdf();
            $pdf->footer = 'erstellt am ' . date('d.m.Y') . ' mit dem digitalen Schiessbuch. Der Auszug ersetzt keine Bescheinigung des Verbandes.';
            $x0 = 40.0;
            $cols = [['Nr', 22], ['Datum', 58], ['Uhrzeit', 60], ['Art', 52], ['Disziplin', 150], ['Waffe', 130],
                ['Kaliber', 50], ['Schüsse', 40], ['Schießstand', 110], ['Bestätigt durch', 90]];
            $tableW = 762.0;

            $pdf->text($x0, 55, 'Schießbuchauszug - Nachweis der schießsportlichen Aktivität', 16, true);
            $pdf->text($x0, 80, 'Verein: ' . $club['club_name'] . ($club['address'] ? ', ' . $club['address'] : ''), 10);
            $pdf->text($x0, 96, 'Mitglied: ' . $member['first_name'] . ' ' . $member['last_name']
                . ($member['member_no'] ? ' (Mitgl.-Nr. ' . $member['member_no'] . ')' : ''), 10);
            $pdf->text($x0, 112, 'Zeitraum: ' . self::de($from) . ' bis ' . self::de($to), 10);
            $pdf->text($x0, 128, 'Bestätigte Einträge: ' . count($rows) . '   Monate mit mindestens einem Eintrag: ' . count($months), 10, true);
            $pdf->text($x0, 144, 'Orientierung § 14 Abs. 3 WaffG: in 12 Monaten jeden Monat mindestens einmal oder insgesamt 18 Mal.', 8);

            $head = static function (Pdf $pdf, array $cols, float $x0, float $tableW, float $y): float {
                $x = $x0;
                foreach ($cols as [$name, $w]) {
                    $pdf->text($x, $y, $name, 8.5, true);
                    $x += $w;
                }
                $pdf->line($x0, $y + 4, $x0 + $tableW, $y + 4, 0.8);
                return $y + 17;
            };
            $y = $head($pdf, $cols, $x0, $tableW, 172);

            if ($rows === []) {
                $pdf->text($x0, $y, 'Keine bestätigten Einträge im Zeitraum.', 10);
                $y += 20;
            }
            foreach ($rows as $i => $e) {
                if ($y > 505) {
                    $pdf->newPage();
                    $y = $head($pdf, $cols, $x0, $tableW, 60);
                }
                $time = $e['time_from'] ? $e['time_from'] . ($e['time_to'] ? '-' . $e['time_to'] : '') : '';
                $cells = [
                    (string)($i + 1), self::de($e['shot_date']), $time, $e['activity'] === 'competition' ? 'Wettkampf' : 'Training',
                    $e['discipline'], $e['weapon_label'], $e['caliber'], (string)$e['shots'], $e['range_name'],
                    trim((string)$e['confirmer'] . ' ' . (string)$e['confirmed_on']),
                ];
                $x = $x0;
                foreach ($cols as $k => [, $w]) {
                    $pdf->text($x, $y, Pdf::fit($cells[$k], $w - 4, 8), 8);
                    $x += $w;
                }
                $y += 16;
            }

            if ($y > 450) {
                $pdf->newPage();
                $y = 60;
            }
            $y += 40;
            $pdf->line($x0, $y, $x0 + 230, $y, 0.6);
            $pdf->line($x0 + 300, $y, $x0 + 640, $y, 0.6);
            $pdf->text($x0, $y + 12, 'Ort, Datum', 8);
            $pdf->text($x0 + 300, $y + 12, 'Stempel und Unterschrift des Vereins / der Schießleitung', 8);
            $y += 36;

            $lines = [];
            foreach (self::NOTES as $i => $note) {
                foreach (explode("\n", wordwrap($note, 180, "\n", true)) as $k => $l) {
                    $lines[] = [$i === 0, ($k > 0 && $i > 0 ? '  ' : '') . $l];
                }
            }
            if ($y + count($lines) * 11 > 555) {
                $pdf->newPage();
                $y = 60;
            }
            foreach ($lines as [$bold, $l]) {
                $pdf->text($x0, $y, $l, 7.5, $bold);
                $y += 11;
            }

            $body = $pdf->output();
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="schiessbuchauszug-' . date('Y-m-d') . '.pdf"');
            header('Cache-Control: no-store');
            header('Content-Length: ' . strlen($body));
            echo $body;
            exit;
        });
    }
}
