<?php
declare(strict_types=1);

namespace Schiessbuch\Mod\ClubWeapons;

use Schiessbuch\Audit;
use Schiessbuch\Db;
use Schiessbuch\Http;
use Schiessbuch\Request;
use Schiessbuch\ScopedRouter;

/** Vereinswaffen: Beauftragte pflegen den Bestand, alle Mitglieder wählen verfügbare Waffen im Schießbuch aus. */
final class Weapons
{
    private const COLS = 'id::text AS id, label, manufacturer, model, caliber, kind, serial_no, wbk_no, location, status, note';
    private const MEMBER_COLS = 'id::text AS id, label, manufacturer, model, caliber, kind, status, note';
    private const STATUS = ['available', 'maintenance', 'retired'];

    private static function id(string $s): string
    {
        return preg_match('/^[0-9a-f-]{36}$/', $s) ? $s : Http::error(404, 'not_found', 'Nicht gefunden');
    }

    private static function data(Request $req): array
    {
        $kind = $req->str('kind', 1, 10);
        if (!in_array($kind, ['kurz', 'lang'], true)) {
            Http::error(422, 'validation_error', 'kind muss kurz oder lang sein');
        }
        $status = $req->optStr('status', 12) ?? 'available';
        if (!in_array($status, self::STATUS, true)) {
            Http::error(422, 'validation_error', 'status muss available, maintenance oder retired sein');
        }
        return [
            ':label' => $req->str('label', 1, 80),
            ':man' => $req->optStr('manufacturer', 80),
            ':model' => $req->optStr('model', 80),
            ':cal' => $req->str('caliber', 1, 30),
            ':kind' => $kind,
            ':ser' => $req->optStr('serial_no', 60),
            ':wbk' => $req->optStr('wbk_no', 40),
            ':loc' => $req->optStr('location', 80),
            ':st' => $status,
            ':note' => $req->optStr('note', 300),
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

        $r->add('GET', '/weapons', static function (Request $req): array {
            $staff = in_array($req->user['role'], ['range_officer', 'admin'], true);
            $sql = $staff
                ? 'SELECT ' . self::COLS . " FROM vw_weapons ORDER BY (status = 'available') DESC, label"
                : 'SELECT ' . self::MEMBER_COLS . " FROM vw_weapons WHERE status = 'available' ORDER BY label";
            return Db::pdo()->query($sql)->fetchAll();
        });

        $r->add('POST', '/weapons', static function (Request $req): never {
            $st = Db::pdo()->prepare('INSERT INTO vw_weapons(label, manufacturer, model, caliber, kind, serial_no, wbk_no, location, status, note) '
                . 'VALUES (:label, :man, :model, :cal, :kind, :ser, :wbk, :loc, :st, :note) RETURNING ' . self::COLS);
            $st->execute(self::data($req));
            $row = $st->fetch();
            Audit::log($req->user['id'], 'club_weapon_create', 'vw_weapon', $row['id']);
            Http::json(201, $row);
        }, 'staff');

        $r->add('PUT', '/weapons/{id}', static function (Request $req, array $p): array {
            $id = self::id($p['id']);
            $st = Db::pdo()->prepare('UPDATE vw_weapons SET label = :label, manufacturer = :man, model = :model, caliber = :cal, kind = :kind, '
                . 'serial_no = :ser, wbk_no = :wbk, location = :loc, status = :st, note = :note, updated_at = now() '
                . 'WHERE id = CAST(:i AS uuid) RETURNING ' . self::COLS);
            $st->execute([':i' => $id] + self::data($req));
            $row = $st->fetch();
            if (!$row) {
                Http::error(404, 'not_found', 'Waffe nicht gefunden');
            }
            Audit::log($req->user['id'], 'club_weapon_update', 'vw_weapon', $id);
            return $row;
        }, 'staff');

        $r->add('DELETE', '/weapons/{id}', static function (Request $req, array $p): ?array {
            $id = self::id($p['id']);
            $st = Db::pdo()->prepare('DELETE FROM vw_weapons WHERE id = CAST(:i AS uuid) RETURNING id');
            $st->execute([':i' => $id]);
            if (!$st->fetch()) {
                Http::error(404, 'not_found', 'Waffe nicht gefunden');
            }
            Audit::log($req->user['id'], 'club_weapon_delete', 'vw_weapon', $id);
            return null;
        }, 'staff');
    }
}
