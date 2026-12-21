<?php
declare(strict_types=1);

/**
 * Lizenzserver-CLI (als Benutzer gslizenz bzw. root bei keygen):
 *   keygen | approve <install_id> <max_vereine> [tage] | revoke <install_id> | list | stats
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../src/Lizenz.php';

$cmd = $argv[1] ?? 'help';
switch ($cmd) {
    case 'keygen':
        echo Lizenz::keygen() . PHP_EOL;
        break;
    case 'approve':
        Lizenz::approve((string)($argv[2] ?? ''), (int)($argv[3] ?? 1), (int)($argv[4] ?? 90));
        echo 'ok' . PHP_EOL;
        break;
    case 'revoke':
        echo Lizenz::revoke((string)($argv[2] ?? '')) ? 'ok' . PHP_EOL : 'nicht gefunden' . PHP_EOL;
        break;
    case 'list':
        foreach (Lizenz::installs() as $r) {
            echo $r['install_id'] . '  ' . str_pad((string)$r['last_seen'], 26) . str_pad((string)$r['version'], 16)
                . str_pad((string)$r['channel'], 10) . str_pad((string)$r['mode'], 8) . 'Vereine: ' . $r['tenants']
                . ((int)$r['revoked'] === 1 ? '  GESPERRT' : '') . PHP_EOL;
        }
        break;
    case 'stats':
        echo json_encode(Lizenz::stats(), JSON_PRETTY_PRINT) . PHP_EOL;
        break;
    default:
        echo 'Aufruf: lizenz.php keygen | approve <install_id> <max_vereine> [tage] | revoke <install_id> | list | stats' . PHP_EOL;
}
