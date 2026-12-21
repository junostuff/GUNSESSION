<?php
declare(strict_types=1);

use Schiessbuch\Mod\ClubWeapons\Weapons;
use Schiessbuch\ScopedRouter;

require_once __DIR__ . '/src/Weapons.php';

return static function (ScopedRouter $r): void {
    Weapons::register($r);
};
