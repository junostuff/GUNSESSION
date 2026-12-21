<?php
declare(strict_types=1);

use Schiessbuch\Mod\Book\Auszug;
use Schiessbuch\Mod\Book\Disciplines;
use Schiessbuch\Mod\Book\Display;
use Schiessbuch\Mod\Book\Import;
use Schiessbuch\Mod\Book\Ranges;
use Schiessbuch\Mod\Book\Report;
use Schiessbuch\Mod\Book\Routes;
use Schiessbuch\Mod\Book\Sessions;
use Schiessbuch\ScopedRouter;

require_once __DIR__ . '/src/UiPatch.php';
require_once __DIR__ . '/src/Routes.php';
require_once __DIR__ . '/src/Report.php';
require_once __DIR__ . '/src/Auszug.php';
require_once __DIR__ . '/src/Sessions.php';
require_once __DIR__ . '/src/Import.php';
require_once __DIR__ . '/src/Disciplines.php';
require_once __DIR__ . '/src/Ranges.php';
require_once __DIR__ . '/src/Display.php';

return static function (ScopedRouter $r): void {
    Routes::register($r);
    Report::register($r);
    Auszug::register($r);
    Sessions::register($r);
    Import::register($r);
    Disciplines::register($r);
    Ranges::register($r);
    Display::register($r);
};
