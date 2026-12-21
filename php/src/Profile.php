<?php
declare(strict_types=1);

namespace Schiessbuch;

use PDOException;

/**
 * Stammdaten ändern: Jeder Benutzer seinen eigenen Datensatz (PUT /auth/me), der Betreiber (Rolle admin) den jedes Mitglieds
 * (PUT /users/{id}). Rolle und Status lassen sich hier nicht ändern.
 */
final class ProfileRoutes
{
    private const EMAIL = '/^[^@ ]+@[^@ ]+[.][^@ ]+$/';

    /** @return array{0:string,1:string,2:?string,3:string} */
    private static function fields(Request $req): array
    {
        $email = strtolower($req->str('email', 3, 254));
        if (!preg_match(self::EMAIL, $email)) {
            Http::error(422, 'validation_error', 'E-Mail-Adresse ungültig');
        }
        return [$req->str('first_name', 1, 80), $req->str('last_name', 1, 80), $req->optStr('member_no', 40), $email];
    }

    private static function update(string $id, array $f): array
    {
        [$first, $last, $no, $email] = $f;
        try {
            $st = Db::pdo()->prepare('UPDATE users SET first_name = :f, last_name = :l, member_no = :m, email = :e '
                . 'WHERE id = CAST(:i AS uuid) RETURNING id::text AS id, email, first_name, last_name, member_no, '
                . 'role::text AS role, status::text AS status');
            $st->execute([':f' => $first, ':l' => $last, ':m' => $no, ':e' => $email, ':i' => $id]);
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23505') {
                if (str_contains($e->getMessage(), 'member_no')) {
                    Http::error(409, 'member_no_taken', 'Diese Mitgliedsnummer ist bereits vergeben.');
                }
                Http::error(409, 'email_taken', 'Diese E-Mail-Adresse ist bereits vergeben.');
            }
            throw $e;
        }
        $row = $st->fetch();
        if (!$row) {
            Http::error(404, 'not_found', 'Benutzer nicht gefunden');
        }
        return $row;
    }

    public static function register(Router $r): void
    {
        $r->add('PUT', '/auth/me', static function (Request $req): array {
            $f = self::fields($req);
            $emailChanged = $f[3] !== strtolower((string)$req->user['email']);
            if ($emailChanged) {
                $pw = $req->json()['current_password'] ?? null;
                if (!is_string($pw) || $pw === '') {
                    Http::error(422, 'validation_error', 'Zum Ändern der E-Mail-Adresse ist das aktuelle Passwort nötig.');
                }
                $st = Db::pdo()->prepare('SELECT password_hash FROM users WHERE id = CAST(:u AS uuid)');
                $st->execute([':u' => $req->user['id']]);
                if (!password_verify($pw, (string)$st->fetchColumn())) {
                    Http::error(400, 'wrong_password', 'Das aktuelle Passwort ist falsch.');
                }
            }
            $row = self::update($req->user['id'], $f);
            Audit::log($req->user['id'], 'profile_update', 'user', $req->user['id'], ['email_changed' => $emailChanged]);
            return $row;
        }, 'user');

        $r->add('PUT', '/users/{id}', static function (Request $req, array $p): array {
            $id = preg_match('/^[0-9a-f-]{36}$/', (string)$p['id']) ? (string)$p['id'] : Http::error(404, 'not_found', 'Nicht gefunden');
            $row = self::update($id, self::fields($req));
            Audit::log($req->user['id'], 'user_update', 'user', $id);
            return $row;
        }, 'admin');
    }
}
