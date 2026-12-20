<?php
declare(strict_types=1);

use Schiessbuch\Mod\Book\Report;
use Schiessbuch\Mod\Book\Routes;
use Schiessbuch\ScopedRouter;

require_once __DIR__ . '/src/Routes.php';
require_once __DIR__ . '/src/Report.php';

return static function (ScopedRouter $r): void {
    Routes::register($r);
    Report::register($r);
};
