<?php
declare(strict_types=1);

namespace Schiessbuch;

use Throwable;

/** Farbschema je Verein. Fehlende Werte gelten als Standard (Logo-Farben); die Standardfarben stehen in web/public/theme.js. */
final class Theme
{
    public const KEYS = ['bg', 'card', 'text', 'accent'];

    public static function colors(): array
    {
        try {
            $v = Db::pdo()->query('SELECT colors::text FROM club_theme WHERE id = 1')->fetchColumn();
        } catch (Throwable) {
            return [];
        }
        $a = is_string($v) ? json_decode($v, true) : null;
        $out = [];
        if (is_array($a)) {
            foreach (self::KEYS as $k) {
                if (isset($a[$k]) && is_string($a[$k]) && preg_match('/^#[0-9a-fA-F]{6}$/', $a[$k])) {
                    $out[$k] = strtolower($a[$k]);
                }
            }
        }
        return $out;
    }

    public static function register(Router $r): void
    {
        $r->add('GET', '/theme', static fn(Request $req): array => ['colors' => (object)Theme::colors()]);

        $r->add('PUT', '/theme', static function (Request $req): array {
            $in = $req->json()['colors'] ?? null;
            if (!is_array($in)) {
                Http::error(422, 'validation_error', 'colors muss ein Objekt sein');
            }
            $out = [];
            foreach (Theme::KEYS as $k) {
                if (!isset($in[$k])) {
                    continue;
                }
                if (!is_string($in[$k]) || !preg_match('/^#[0-9a-fA-F]{6}$/', $in[$k])) {
                    Http::error(422, 'validation_error', 'Farbe ungültig: ' . $k);
                }
                $out[$k] = strtolower($in[$k]);
            }
            Db::pdo()->prepare('INSERT INTO club_theme(id, colors) VALUES (1, CAST(:c AS jsonb)) '
                . 'ON CONFLICT (id) DO UPDATE SET colors = EXCLUDED.colors, updated_at = now()')
                ->execute([':c' => json_encode($out === [] ? new \stdClass() : $out)]);
            Audit::log($req->user['id'], 'theme_update', 'club_settings', '1', $out);
            return ['colors' => (object)$out];
        }, 'admin');
    }
}
