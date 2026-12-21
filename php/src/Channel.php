<?php
declare(strict_types=1);

namespace Schiessbuch;

/** Update-Kanäle: Beta (Zweig beta), Release Candidate (Zweig rc), Approved (Zweig approved). */
final class Channel
{
    public const ALL = ['beta', 'rc', 'approved'];

    public static function current(): string
    {
        $c = Env::get('UPDATE_CHANNEL', 'approved');
        return in_array($c, self::ALL, true) ? (string)$c : 'approved';
    }

    /** Standardwerte für den GitHub-Updater, falls die .env nichts Eigenes festlegt. */
    public static function applyDefaults(): void
    {
        Env::fallback('UPDATE_GITHUB_REPO', 'junostuff/GUNSESSION-LOG');
        Env::fallback('UPDATE_GITHUB_BRANCH', self::current());
    }

    public static function register(Router $r): void
    {
        $r->add('GET', '/system/repo/channel', static fn(Request $req): array => [
            'channel' => Channel::current(),
            'channels' => Channel::ALL,
            'branch' => Env::get('UPDATE_GITHUB_BRANCH'),
        ], 'admin');

        $r->add('PUT', '/system/repo/channel', static function (Request $req): array {
            $c = $req->str('channel', 1, 20);
            if (!in_array($c, Channel::ALL, true)) {
                Http::error(422, 'validation_error', 'channel muss beta, rc oder approved sein');
            }
            Env::set('UPDATE_CHANNEL', $c);
            Env::set('UPDATE_GITHUB_BRANCH', $c);
            Audit::log($req->user['id'], 'update_channel', 'system', null, ['channel' => $c]);
            return ['channel' => $c, 'branch' => $c];
        }, 'admin');
    }
}
