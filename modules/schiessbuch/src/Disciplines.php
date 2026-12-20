<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\Book;

use PDOException;
use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Http;
use Schiessbuch\Request;
use Schiessbuch\ScopedRouter;

/** Verbände und Disziplinkatalog sowie lernende Vorschläge aus den bisherigen Einträgen. */
final class Disciplines
{
    private const COLS = 'id::text AS id, association, code, grp, kind, name, active';
    private const KEY = '/^[a-z][a-z0-9_]{1,19}$/';

    private static function flag(mixed $v): bool
    {
        return $v === true || $v === 't';
    }

    private static function id(string $s): string
    {
        return preg_match('/^[0-9a-f-]{36}$/', $s) ? $s : Http::error(404, 'not_found', 'Nicht gefunden');
    }

    private static function kind(Request $req, string $key): string
    {
        $k = $req->str($key, 1, 10);
        if (!in_array($k, ['kurz', 'lang'], true)) {
            Http::error(422, 'validation_error', $key . ' muss kurz oder lang sein');
        }
        return $k;
    }

    public static function register(ScopedRouter $r): void
    {
        $r->add('GET', '/associations', static function (Request $req): array {
            return Db::pdo()->query("SELECT key, name FROM sb_associations WHERE active ORDER BY (key = 'bds') DESC, name")->fetchAll();
        });

        $r->add('GET', '/disciplines', static function (Request $req): array {
            $assoc = (string)($req->query['association'] ?? '');
            if (!preg_match(self::KEY, $assoc)) {
                Http::error(422, 'validation_error', 'association fehlt oder ist ungültig');
            }
            $sql = 'SELECT ' . self::COLS . ' FROM sb_disciplines WHERE association = :a';
            $p = [':a' => $assoc];
            $kind = (string)($req->query['kind'] ?? '');
            if (in_array($kind, ['kurz', 'lang'], true)) {
                $sql .= ' AND kind = :k';
                $p[':k'] = $kind;
            }
            if (!(($req->query['all'] ?? '') === '1' && $req->user['role'] === 'admin')) {
                $sql .= ' AND active';
            }
            $st = Db::pdo()->prepare($sql . ' ORDER BY length(code), code');
            $st->execute($p);
            return array_map(static function (array $d): array {
                $d['active'] = self::flag($d['active']);
                return $d;
            }, $st->fetchAll());
        });

        $r->add('POST', '/associations', static function (Request $req): never {
            $key = $req->str('key', 2, 20);
            if (!preg_match(self::KEY, $key)) {
                Http::error(422, 'validation_error', 'key: Kleinbuchstaben, Ziffern und Unterstrich, mit Buchstabe beginnend');
            }
            try {
                Db::pdo()->prepare('INSERT INTO sb_associations(key, name) VALUES (:k, :n)')
                    ->execute([':k' => $key, ':n' => $req->str('name', 1, 120)]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23505') {
                    Http::error(409, 'conflict', 'Dieses Kürzel gibt es schon.');
                }
                throw $e;
            }
            Audit::log($req->user['id'], 'association_create', 'sb_association', $key);
            Http::json(201, ['key' => $key]);
        }, 'admin');

        $r->add('POST', '/disciplines', static function (Request $req): never {
            $assoc = $req->str('association', 2, 20);
            $code = $req->str('code', 1, 12);
            if (!preg_match('/^[A-Za-z0-9._-]+$/', $code)) {
                Http::error(422, 'validation_error', 'code: nur Buchstaben, Ziffern, Punkt, Bindestrich und Unterstrich');
            }
            $pdo = Db::pdo();
            $chk = $pdo->prepare('SELECT 1 FROM sb_associations WHERE key = :k');
            $chk->execute([':k' => $assoc]);
            if (!$chk->fetch()) {
                Http::error(404, 'not_found', 'Verband nicht gefunden');
            }
            try {
                $st = $pdo->prepare('INSERT INTO sb_disciplines(association, code, grp, kind, name) VALUES (:a, :c, :g, :k, :n) RETURNING id::text AS id');
                $st->execute([':a' => $assoc, ':c' => $code, ':g' => $req->str('grp', 1, 60), ':k' => self::kind($req, 'kind'), ':n' => $req->str('name', 1, 100)]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23505') {
                    Http::error(409, 'conflict', 'Diese Kennziffer gibt es in diesem Verband schon.');
                }
                throw $e;
            }
            $id = (string)$st->fetchColumn();
            Audit::log($req->user['id'], 'discipline_create', 'sb_discipline', $id, ['association' => $assoc, 'code' => $code]);
            Http::json(201, ['id' => $id]);
        }, 'admin');

        $r->add('PUT', '/disciplines/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $active = $req->json()['active'] ?? null;
            if (!is_bool($active)) {
                Http::error(422, 'validation_error', 'active muss true oder false sein');
            }
            $st = Db::pdo()->prepare('UPDATE sb_disciplines SET active = CAST(:a AS boolean) WHERE id = CAST(:i AS uuid) RETURNING id');
            $st->execute([':a' => $active ? 'true' : 'false', ':i' => $id]);
            if (!$st->fetch()) {
                Http::error(404, 'not_found', 'Disziplin nicht gefunden');
            }
            Audit::log($req->user['id'], $active ? 'discipline_enable' : 'discipline_disable', 'sb_discipline', $id);
            return null;
        }, 'admin');

        $r->add('GET', '/disciplines/suggest', static function (Request $req): array {
            $kind = (string)($req->query['weapon_kind'] ?? '');
            $label = trim((string)($req->query['weapon_label'] ?? ''));
            $caliber = trim((string)($req->query['caliber'] ?? ''));
            $wid = (string)($req->query['weapon_id'] ?? '');
            $pdo = Db::pdo();
            if ($wid !== '') {
                $w = $pdo->prepare('SELECT label, caliber, kind FROM sb_weapons WHERE id = CAST(:i AS uuid) AND user_id = CAST(:u AS uuid)');
                $w->execute([':i' => self::id($wid), ':u' => $req->user['id']]);
                if ($row = $w->fetch()) {
                    [$label, $caliber, $kind] = [$row['label'], $row['caliber'], $row['kind']];
                }
            }
            if (!in_array($kind, ['kurz', 'lang'], true)) {
                Http::error(422, 'validation_error', 'weapon_kind muss kurz oder lang sein');
            }
            $range = trim(mb_substr((string)($req->query['range'] ?? ''), 0, 120));
            $sql = <<<'SQL'
SELECT discipline, count(*) AS n, to_char(max(shot_date), 'YYYY-MM-DD') AS last_used, sum(x.w) AS score,
  bool_or(e.own AND e.wm AND e.rm) AS t1, bool_or(e.own AND e.wm) AS t2, bool_or(e.rm) AS t3
FROM (
  SELECT discipline, shot_date,
    user_id = CAST(:u AS uuid) AS own,
    (lower(weapon_label) = lower(:wl) AND lower(caliber) = lower(:cal)) AS wm,
    (lower(range_name) = lower(:rn)) AS rm
  FROM sb_entries
  WHERE weapon_kind = :k AND status <> 'rejected' AND shot_date > current_date - interval '36 months'
) e,
LATERAL (SELECT (CASE WHEN e.own THEN 4 ELSE 1 END) * (CASE WHEN e.wm THEN 4 ELSE 1 END) * (CASE WHEN e.rm THEN 3 ELSE 1 END)
  * (CASE WHEN e.shot_date > current_date - interval '12 months' THEN 2 ELSE 1 END) AS w) x
GROUP BY discipline
HAVING bool_or(e.own AND e.wm) OR bool_or(e.rm)
ORDER BY score DESC, max(shot_date) DESC
LIMIT 6
SQL;
            $st = $pdo->prepare($sql);
            $st->execute([':u' => $req->user['id'], ':wl' => $label, ':cal' => $caliber, ':rn' => $range, ':k' => $kind]);
            return array_map(static function (array $d): array {
                $reason = self::flag($d['t1']) ? 'Bisher mit dieser Waffe an diesem Stand'
                    : (self::flag($d['t2']) ? 'Bisher mit dieser Waffe' : 'An diesem Stand üblich');
                return ['discipline' => $d['discipline'], 'n' => (int)$d['n'], 'last_used' => $d['last_used'], 'reason' => $reason];
            }, $st->fetchAll());
        });
    }
}
