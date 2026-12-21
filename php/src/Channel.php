<?php
declare(strict_types=1);

namespace Schiessbuch;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Update-Kanäle: Beta (Zweig beta), Release Candidate (Zweig rc), Approved (Zweig approved).
 * Der Kanal steht in der .env des Betreibers und gilt für Kern und alle Module, auch die der Vereine.
 * Vereine im Mehrmandanten-Betrieb können keinen eigenen Kanal wählen. Nur die oberste Verwaltung ändert ihn.
 */
final class Channel
{
    public const ALL = ['beta', 'rc', 'approved'];

    private static function isClub(): bool
    {
        return Tenancy::enabled() && Tenancy::current() !== null && !Tenancy::isPlatform();
    }

    private static function operator(): string
    {
        $c = Env::get('UPDATE_CHANNEL', 'approved');
        return in_array($c, self::ALL, true) ? (string)$c : 'approved';
    }

    public static function current(): string
    {
        return self::operator();
    }

    /** Standardwerte für den GitHub-Updater, falls die .env nichts Eigenes festlegt. */
    public static function applyDefaults(): void
    {
        Env::fallback('UPDATE_GITHUB_REPO', 'junostuff/GUNSESSION-LOG');
        Env::fallback('UPDATE_GITHUB_BRANCH', self::operator());
    }

    /** Nach der Mandantenerkennung: Ein Verein nutzt den Kanal des Betreibers. */
    public static function applyTenant(): void
    {
        if (self::isClub()) {
            Env::override('UPDATE_GITHUB_BRANCH', self::operator());
        }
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
        if (str_starts_with((string)($_SERVER['REQUEST_URI'] ?? ''), '/api/v1/system/repo') && !self::isClub()) {
            self::ensureBaseline();
        }

        $r->add('GET', '/system/repo/channel', static fn(Request $req): array => [
            'channel' => Channel::current(),
            'channels' => Channel::ALL,
            'branch' => Env::get('UPDATE_GITHUB_BRANCH'),
            'scope' => Tenancy::enabled() && !Tenancy::isPlatform() ? 'club' : 'platform',
        ], 'admin');

        $r->add('PUT', '/system/repo/channel', static function (Request $req): array {
            $c = $req->str('channel', 1, 20);
            if (!in_array($c, Channel::ALL, true)) {
                Http::error(422, 'validation_error', 'channel muss beta, rc oder approved sein');
            }
            if (Tenancy::enabled() && !Tenancy::isPlatform()) {
                Http::error(403, 'forbidden', 'Der Update-Kanal wird in der obersten Verwaltung festgelegt.');
            }
            Env::set('UPDATE_CHANNEL', $c);
            Env::set('UPDATE_GITHUB_BRANCH', $c);
            Audit::log($req->user['id'], 'update_channel', 'system', null, ['channel' => $c]);
            return ['channel' => $c, 'branch' => $c];
        }, 'admin');
    }
}
