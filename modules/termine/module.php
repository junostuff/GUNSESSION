<?php
declare(strict_types=1);

use Schiessbuch\Mod\Termine\Termine;
use Schiessbuch\ScopedRouter;

require_once __DIR__ . '/src/Termine.php';

return static function (ScopedRouter $r): void {
    Termine::register($r);
};
