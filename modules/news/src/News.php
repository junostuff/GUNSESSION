<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\News;

use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Http;
use Schiessbuch\Request;
use Schiessbuch\ScopedRouter;

/** News: Beauftragte und Betreiber veröffentlichen Meldungen mit Laufzeit, alle Mitglieder lesen die gültigen. */
final class News
{
    private const COLS = "n.id::text AS id, n.title, n.body, n.pinned, to_char(n.starts_on, 'YYYY-MM-DD') AS starts_on, "
        . "to_char(n.ends_on, 'YYYY-MM-DD') AS ends_on, n.created_at, u.first_name || ' ' || u.last_name AS author";

    private static function id(string $s): string
    {
        return preg_match('/^[0-9a-f-]{36}$/', $s) ? $s : Http::error(404, 'not_found', 'Nicht gefunden');
    }

    private static function isStaff(Request $req): bool
    {
        return in_array($req->user['role'], ['range_officer', 'admin'], true);
    }

    private static function validDate(string $d): bool
    {
        $x = \DateTime::createFromFormat('Y-m-d', $d);
        return $x !== false && $x->format('Y-m-d') === $d;
    }

    private static function data(Request $req): array
    {
        $pinned = $req->json()['pinned'] ?? false;
        if (!is_bool($pinned)) {
            Http::error(422, 'validation_error', 'pinned muss true oder false sein');
        }
        $from = $req->optStr('starts_on', 10) ?? date('Y-m-d');
        if (!self::validDate($from)) {
            Http::error(422, 'validation_error', 'starts_on ist kein gültiges Datum');
        }
        $until = $req->optStr('ends_on', 10);
        if ($until !== null) {
            if (!self::validDate($until)) {
                Http::error(422, 'validation_error', 'ends_on ist kein gültiges Datum');
            }
            if ($until < $from) {
                Http::error(422, 'validation_error', 'Das Ende liegt vor dem Beginn.');
            }
        }
        return [
            ':title' => $req->str('title', 1, 120),
            ':body' => $req->str('body', 1, 5000),
            ':pin' => $pinned ? 'true' : 'false',
            ':from' => $from,
            ':until' => $until,
        ];
    }

    public static function register(ScopedRouter $r): void
    {
        $r->add('GET', '/ui.js', static function (Request $req): never {
            header('Content-Type: application/javascript; charset=utf-8');
            header('Cache-Control: no-cache');
            readfile(dirname(__DIR__) . '/ui.js');
            exit;
        }, null);

        // Mitglieder sehen nur gültige News (Beginn erreicht, Ende nicht überschritten). Beauftragte sehen mit all=1 auch geplante und abgelaufene.
        $r->add('GET', '/news', static function (Request $req): array {
            $all = self::isStaff($req) && ($req->query['all'] ?? '') === '1';
            $limit = (int)($req->query['limit'] ?? 0);
            $limit = $limit > 0 ? min($limit, 200) : 200;
            $t = date('Y-m-d');
            $sql = 'SELECT ' . self::COLS . ", CASE WHEN n.starts_on > CAST(:t1 AS date) THEN 'scheduled' "
                . "WHEN n.ends_on IS NOT NULL AND n.ends_on < CAST(:t2 AS date) THEN 'expired' ELSE 'active' END AS status "
                . 'FROM nw_news n LEFT JOIN users u ON u.id = n.created_by';
            $p = [':t1' => $t, ':t2' => $t];
            if (!$all) {
                $sql .= ' WHERE n.starts_on <= CAST(:t3 AS date) AND (n.ends_on IS NULL OR n.ends_on >= CAST(:t4 AS date))';
                $p[':t3'] = $t;
                $p[':t4'] = $t;
            }
            $order = '';
            if ($all) {
                $order = 'CASE WHEN n.starts_on > CAST(:t5 AS date) THEN 1 WHEN n.ends_on IS NOT NULL AND n.ends_on < CAST(:t6 AS date) THEN 2 ELSE 0 END, ';
                $p[':t5'] = $t;
                $p[':t6'] = $t;
            }
            $st = Db::pdo()->prepare($sql . ' ORDER BY ' . $order . 'n.pinned DESC, n.starts_on DESC, n.created_at DESC LIMIT ' . $limit);
            $st->execute($p);
            return array_map(static function (array $n): array {
                $n['pinned'] = $n['pinned'] === true || $n['pinned'] === 't';
                $n['created_at'] = gmdate('c', (int)strtotime((string)$n['created_at']));
                return $n;
            }, $st->fetchAll());
        });

        $r->add('POST', '/news', static function (Request $req): never {
            $st = Db::pdo()->prepare('INSERT INTO nw_news(title, body, pinned, starts_on, ends_on, created_by) '
                . 'VALUES (:title, :body, CAST(:pin AS boolean), CAST(:from AS date), CAST(:until AS date), CAST(:u AS uuid)) RETURNING id::text AS id');
            $st->execute(self::data($req) + [':u' => $req->user['id']]);
            $id = (string)$st->fetchColumn();
            Audit::log($req->user['id'], 'news_create', 'nw_news', $id);
            Http::json(201, ['id' => $id]);
        }, 'staff');

        $r->add('PUT', '/news/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $st = Db::pdo()->prepare('UPDATE nw_news SET title = :title, body = :body, pinned = CAST(:pin AS boolean), '
                . 'starts_on = CAST(:from AS date), ends_on = CAST(:until AS date), updated_at = now() WHERE id = CAST(:i AS uuid) RETURNING id');
            $st->execute(self::data($req) + [':i' => $id]);
            if (!$st->fetch()) {
                Http::error(404, 'not_found', 'News nicht gefunden');
            }
            Audit::log($req->user['id'], 'news_update', 'nw_news', $id);
            return null;
        }, 'staff');

        $r->add('DELETE', '/news/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $st = Db::pdo()->prepare('DELETE FROM nw_news WHERE id = CAST(:i AS uuid) RETURNING id');
            $st->execute([':i' => $id]);
            if (!$st->fetch()) {
                Http::error(404, 'not_found', 'News nicht gefunden');
            }
            Audit::log($req->user['id'], 'news_delete', 'nw_news', $id);
            return null;
        }, 'staff');
    }
}
