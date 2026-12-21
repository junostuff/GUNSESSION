<?php
declare(strict_types=1);

use Schiessbuch\Mod\Gast\Gast;
use Schiessbuch\ScopedRouter;

require_once __DIR__ . '/src/Gast.php';

return static function (ScopedRouter $r): void {
    Gast::register($r);
};
