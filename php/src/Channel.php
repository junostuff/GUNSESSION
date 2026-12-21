<?php
declare(strict_types=1);

namespace Schiessbuch;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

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

    /**
     * Legt den Basisstand für die Update-Prüfung an, wenn noch keiner existiert. Ohne ihn hält der Updater jede frische
     * Installation für "geändert" und bietet sofort ein Update an. Der Hash entsteht wie in GithubUpdate::treeHash.
     */
    public static function ensureBaseline(): void
    {
        $f = Env::base() . '/shared/update-state.json';
        if (is_file($f)) {
            return;
        }
        try {
            $root = Env::base() . '/current';
            $h = [];
            foreach (['php', 'web', 'migrations'] as $d) {
                $p = rtrim($root . '/' . $d, '/');
                if (!is_dir($p)) {
                    continue;
                }
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS));
                foreach ($it as $x) {
                    if ($x->isFile() && !$x->isLink()) {
                        $h[substr($x->getPathname(), strlen($root) + 1)] = hash_file('sha256', $x->getPathname());
                    }
                }
            }
            ksort($h);
            file_put_contents($f, json_encode(['core' => hash('sha256', (string)json_encode($h))], JSON_PRETTY_PRINT), LOCK_EX);
            @chmod($f, 0640);
        } catch (Throwable $e) {
            error_log('Basisstand für Updates nicht anlegbar: ' . $e->getMessage());
        }
    }

    public static function register(Router $r): void
    {
        if (str_starts_with((string)($_SERVER['REQUEST_URI'] ?? ''), '/api/v1/system/repo')) {
            self::ensureBaseline();
        }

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
