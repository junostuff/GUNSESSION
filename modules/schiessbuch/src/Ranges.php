<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\Book;

use PDO;
use PDOException;
use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Http;
use Schiessbuch\Request;
use Schiessbuch\ScopedRouter;

/** Stände mit Bahnen, Anmeldung an der Bahn (per NFC-Tag oder Auswahl) und Live-Übersicht. */
final class Ranges
{
    private static function flag(mixed $v): bool
    {
        return $v === true || $v === 't';
    }

    private static function id(string $s): string
    {
        return preg_match('/^[0-9a-f-]{36}$/', $s) ? $s : Http::error(404, 'not_found', 'Nicht gefunden');
    }

    private static function iso(mixed $t): ?string
    {
        return $t === null ? null : gmdate('c', (int)strtotime((string)$t));
    }

    private static function isStaff(Request $req): bool
    {
        return in_array($req->user['role'], ['range_officer', 'admin'], true);
    }

    /** Vergessene Abmeldungen nach 12 Stunden automatisch beenden. */
    private static function expire(): void
    {
        Db::pdo()->exec("UPDATE sb_occupancy SET ended_at = started_at + interval '12 hours' "
            . "WHERE ended_at IS NULL AND started_at < now() - interval '12 hours'");
    }

    private static function bool(Request $req, string $key): bool
    {
        $a = $req->json()[$key] ?? null;
        if (!is_bool($a)) {
            Http::error(422, 'validation_error', $key . ' muss true oder false sein');
        }
        return $a;
    }

    public static function register(ScopedRouter $r): void
    {
        self::read($r);
        self::occupancy($r);
        self::admin($r);
    }

    private static function read(ScopedRouter $r): void
    {
        $r->add('GET', '/ranges', static function (Request $req): array {
            self::expire();
            $admin = $req->user['role'] === 'admin';
            $staff = self::isStaff($req);
            $tags = $admin && ($req->query['tags'] ?? '') === '1';
            $pdo = Db::pdo();
            $ranges = $pdo->query('SELECT id::text AS id, name, note, active FROM sb_ranges ORDER BY sort_order, name')->fetchAll();
            $st = $pdo->prepare('SELECT l.id::text AS id, l.range_id::text AS range_id, l.label, l.active, l.blocked, l.tag_token, '
                . '(o.id IS NOT NULL) AS occupied, COALESCE(o.user_id = CAST(:u AS uuid), false) AS mine, '
                . "u.first_name || ' ' || u.last_name AS occupant FROM sb_lanes l "
                . 'LEFT JOIN sb_occupancy o ON o.lane_id = l.id AND o.ended_at IS NULL LEFT JOIN users u ON u.id = o.user_id '
                . 'ORDER BY length(l.label), l.label');
            $st->execute([':u' => $req->user['id']]);
            $lanes = [];
            foreach ($st->fetchAll() as $l) {
                $item = [
                    'id' => $l['id'],
                    'label' => $l['label'],
                    'active' => self::flag($l['active']),
                    'blocked' => self::flag($l['blocked']),
                    'occupied' => self::flag($l['occupied']),
                    'mine' => self::flag($l['mine']),
                    'occupant' => $staff ? $l['occupant'] : null,
                ];
                if ($tags) {
                    $item['token'] = $l['tag_token'];
                }
                $lanes[$l['range_id']][] = $item;
            }
            $out = [];
            foreach ($ranges as $rg) {
                $active = self::flag($rg['active']);
                if (!$active && !$admin) {
                    continue;
                }
                $ls = array_values(array_filter($lanes[$rg['id']] ?? [], static fn(array $l): bool => $admin || $l['active']));
                $out[] = ['id' => $rg['id'], 'name' => $rg['name'], 'note' => $rg['note'], 'active' => $active, 'lanes' => $ls];
            }
            return $out;
        });

        $r->add('GET', '/lanes/by-tag/{token}', static function (Request $req, array $p): array {
            self::expire();
            if (!preg_match('/^[0-9a-f]{32}$/', $p['token'])) {
                Http::error(404, 'not_found', 'Dieses Tag ist unbekannt.');
            }
            $st = Db::pdo()->prepare('SELECT l.id::text AS id, l.label, l.blocked, r.id::text AS range_id, r.name AS range_name, '
                . '(o.id IS NOT NULL) AS occupied, COALESCE(o.user_id = CAST(:u AS uuid), false) AS mine '
                . 'FROM sb_lanes l JOIN sb_ranges r ON r.id = l.range_id '
                . 'LEFT JOIN sb_occupancy o ON o.lane_id = l.id AND o.ended_at IS NULL '
                . 'WHERE l.tag_token = :t AND l.active AND r.active');
            $st->execute([':u' => $req->user['id'], ':t' => $p['token']]);
            $row = $st->fetch();
            if (!$row) {
                Http::error(404, 'not_found', 'Dieses Tag ist unbekannt oder die Bahn ist ausgeblendet.');
            }
            return [
                'lane' => ['id' => $row['id'], 'label' => $row['label'], 'range_id' => $row['range_id'], 'range_name' => $row['range_name']],
                'occupied' => self::flag($row['occupied']),
                'mine' => self::flag($row['mine']),
                'blocked' => self::flag($row['blocked']),
            ];
        });
    }

    private static function occupancy(ScopedRouter $r): void
    {
        $r->add('GET', '/occupancy/mine', static function (Request $req): array {
            self::expire();
            $st = Db::pdo()->prepare('SELECT o.id::text AS id, o.lane_id::text AS lane_id, o.started_at, l.label AS lane_label, r.name AS range_name '
                . 'FROM sb_occupancy o JOIN sb_lanes l ON l.id = o.lane_id JOIN sb_ranges r ON r.id = l.range_id '
                . 'WHERE o.user_id = CAST(:u AS uuid) AND o.ended_at IS NULL');
            $st->execute([':u' => $req->user['id']]);
            $row = $st->fetch();
            return ['open' => $row ? [
                'id' => $row['id'], 'lane_id' => $row['lane_id'], 'lane_label' => $row['lane_label'],
                'range_name' => $row['range_name'], 'started_at' => self::iso($row['started_at']),
            ] : null];
        });

        $r->add('GET', '/occupancy/live', static function (Request $req): array {
            self::expire();
            $st = Db::pdo()->query("SELECT o.id::text AS id, u.first_name || ' ' || u.last_name AS member, u.member_no, "
                . 'l.label AS lane_label, r.name AS range_name, o.started_at FROM sb_occupancy o '
                . 'JOIN sb_lanes l ON l.id = o.lane_id JOIN sb_ranges r ON r.id = l.range_id JOIN users u ON u.id = o.user_id '
                . 'WHERE o.ended_at IS NULL ORDER BY r.sort_order, r.name, length(l.label), l.label');
            return array_map(static function (array $o): array {
                $o['started_at'] = self::iso($o['started_at']);
                return $o;
            }, $st->fetchAll());
        }, 'staff');

        $r->add('POST', '/lanes/{id}/checkin', static function (Request $req, array $p): array {
            self::expire();
            $id = self::id($p['id']);
            $pdo = Db::pdo();
            $st = $pdo->prepare('SELECT l.label, l.blocked, r.name AS range_name FROM sb_lanes l JOIN sb_ranges r ON r.id = l.range_id '
                . 'WHERE l.id = CAST(:i AS uuid) AND l.active AND r.active');
            $st->execute([':i' => $id]);
            $lane = $st->fetch();
            if (!$lane) {
                Http::error(404, 'not_found', 'Bahn nicht gefunden oder ausgeblendet');
            }
            if (self::flag($lane['blocked'])) {
                Http::error(409, 'conflict', 'Diese Bahn ist gesperrt.');
            }
            $uid = (string)$req->user['id'];
            try {
                $pdo->beginTransaction();
                $mv = $pdo->prepare('UPDATE sb_occupancy SET ended_at = now() WHERE user_id = CAST(:u AS uuid) '
                    . 'AND ended_at IS NULL AND lane_id <> CAST(:l AS uuid)');
                $mv->execute([':u' => $uid, ':l' => $id]);
                $moved = $mv->rowCount() > 0;
                $ins = $pdo->prepare('INSERT INTO sb_occupancy(lane_id, user_id) VALUES (CAST(:l AS uuid), CAST(:u AS uuid)) '
                    . 'RETURNING id::text AS id, started_at');
                $ins->execute([':l' => $id, ':u' => $uid]);
                $row = $ins->fetch();
                $pdo->commit();
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e->getCode() === '23505') {
                    Http::error(409, 'conflict', 'Die Bahn ist belegt oder du bist hier schon angemeldet.');
                }
                throw $e;
            }
            Audit::log($uid, 'lane_checkin', 'sb_lane', $id);
            return [
                'id' => $row['id'], 'started_at' => self::iso($row['started_at']),
                'lane_label' => $lane['label'], 'range_name' => $lane['range_name'], 'moved' => $moved,
            ];
        });

        $r->add('POST', '/occupancy/{id}/checkout', static function (Request $req, array $p): array {
            $id = self::id($p['id']);
            $st = Db::pdo()->prepare('UPDATE sb_occupancy o SET ended_at = now() FROM sb_lanes l JOIN sb_ranges r ON r.id = l.range_id '
                . 'WHERE o.id = CAST(:i AS uuid) AND o.ended_at IS NULL AND l.id = o.lane_id '
                . 'AND (o.user_id = CAST(:u AS uuid) OR CAST(:s AS boolean)) '
                . 'RETURNING o.started_at, o.ended_at, o.user_id::text AS user_id, l.label AS lane_label, r.name AS range_name');
            $st->execute([':i' => $id, ':u' => $req->user['id'], ':s' => self::isStaff($req) ? 'true' : 'false']);
            $row = $st->fetch();
            if (!$row) {
                Http::error(404, 'not_found', 'Anmeldung nicht gefunden oder bereits beendet');
            }
            Audit::log($req->user['id'], 'lane_checkout', 'sb_occupancy', $id, ['own' => $row['user_id'] === $req->user['id']]);
            return [
                'started_at' => self::iso($row['started_at']), 'ended_at' => self::iso($row['ended_at']),
                'lane_label' => $row['lane_label'], 'range_name' => $row['range_name'],
                'own' => $row['user_id'] === $req->user['id'],
            ];
        });
    }

    private static function admin(ScopedRouter $r): void
    {
        $r->add('POST', '/ranges', static function (Request $req): never {
            try {
                $st = Db::pdo()->prepare('INSERT INTO sb_ranges(name, note, sort_order) VALUES (:n, :o, '
                    . '(SELECT COALESCE(MAX(sort_order), 0) + 1 FROM sb_ranges)) RETURNING id::text AS id');
                $st->execute([':n' => $req->str('name', 1, 80), ':o' => $req->optStr('note', 200)]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23505') {
                    Http::error(409, 'conflict', 'Einen Stand mit diesem Namen gibt es schon.');
                }
                throw $e;
            }
            $id = (string)$st->fetchColumn();
            Audit::log($req->user['id'], 'range_create', 'sb_range', $id);
            Http::json(201, ['id' => $id]);
        }, 'admin');

        $r->add('PUT', '/ranges/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $st = Db::pdo()->prepare('UPDATE sb_ranges SET active = CAST(:a AS boolean) WHERE id = CAST(:i AS uuid) RETURNING id');
            $st->execute([':a' => self::bool($req, 'active') ? 'true' : 'false', ':i' => $id]);
            if (!$st->fetch()) {
                Http::error(404, 'not_found', 'Stand nicht gefunden');
            }
            Audit::log($req->user['id'], 'range_update', 'sb_range', $id);
            return null;
        }, 'admin');

        $r->add('PUT', '/ranges/{id}/move', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $dir = $req->json()['direction'] ?? null;
            if ($dir !== 'up' && $dir !== 'down') {
                Http::error(422, 'validation_error', 'direction muss up oder down sein');
            }
            $pdo = Db::pdo();
            $pdo->beginTransaction();
            $ids = $pdo->query('SELECT id::text FROM sb_ranges ORDER BY sort_order, name FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
            $i = array_search($id, $ids, true);
            if ($i === false) {
                $pdo->rollBack();
                Http::error(404, 'not_found', 'Stand nicht gefunden');
            }
            $j = $dir === 'up' ? $i - 1 : $i + 1;
            if ($j < 0 || $j >= count($ids)) {
                $pdo->rollBack();
                return null;
            }
            [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
            $up = $pdo->prepare('UPDATE sb_ranges SET sort_order = :o WHERE id = CAST(:i AS uuid)');
            foreach ($ids as $pos => $rid) {
                $up->execute([':o' => $pos + 1, ':i' => $rid]);
            }
            $pdo->commit();
            Audit::log($req->user['id'], 'range_move', 'sb_range', $id, ['direction' => $dir]);
            return null;
        }, 'admin');

        $r->add('POST', '/ranges/{id}/lanes', static function (Request $req, array $p): never {
            $rid = self::id($p['id']);
            $pdo = Db::pdo();
            $chk = $pdo->prepare('SELECT 1 FROM sb_ranges WHERE id = CAST(:i AS uuid)');
            $chk->execute([':i' => $rid]);
            if (!$chk->fetch()) {
                Http::error(404, 'not_found', 'Stand nicht gefunden');
            }
            try {
                $st = $pdo->prepare('INSERT INTO sb_lanes(range_id, label) VALUES (CAST(:r AS uuid), :l) RETURNING id::text AS id');
                $st->execute([':r' => $rid, ':l' => $req->str('label', 1, 40)]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23505') {
                    Http::error(409, 'conflict', 'Diese Bahn gibt es an diesem Stand schon.');
                }
                throw $e;
            }
            $id = (string)$st->fetchColumn();
            Audit::log($req->user['id'], 'lane_create', 'sb_lane', $id);
            Http::json(201, ['id' => $id]);
        }, 'admin');

        $r->add('PUT', '/lanes/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $st = Db::pdo()->prepare('UPDATE sb_lanes SET active = CAST(:a AS boolean) WHERE id = CAST(:i AS uuid) RETURNING id');
            $st->execute([':a' => self::bool($req, 'active') ? 'true' : 'false', ':i' => $id]);
            if (!$st->fetch()) {
                Http::error(404, 'not_found', 'Bahn nicht gefunden');
            }
            Audit::log($req->user['id'], 'lane_update', 'sb_lane', $id);
            return null;
        }, 'admin');

        $r->add('PUT', '/lanes/{id}/block', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $blocked = self::bool($req, 'blocked');
            $st = Db::pdo()->prepare('UPDATE sb_lanes SET blocked = CAST(:b AS boolean) WHERE id = CAST(:i AS uuid) RETURNING id');
            $st->execute([':b' => $blocked ? 'true' : 'false', ':i' => $id]);
            if (!$st->fetch()) {
                Http::error(404, 'not_found', 'Bahn nicht gefunden');
            }
            Audit::log($req->user['id'], $blocked ? 'lane_block' : 'lane_unblock', 'sb_lane', $id);
            return null;
        }, 'staff');

        $r->add('POST', '/lanes/{id}/token', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $st = Db::pdo()->prepare("UPDATE sb_lanes SET tag_token = replace(gen_random_uuid()::text, '-', '') WHERE id = CAST(:i AS uuid) RETURNING id");
            $st->execute([':i' => $id]);
            if (!$st->fetch()) {
                Http::error(404, 'not_found', 'Bahn nicht gefunden');
            }
            Audit::log($req->user['id'], 'lane_token_reset', 'sb_lane', $id);
            return null;
        }, 'admin');
    }
}
