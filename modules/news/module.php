<?php
declare(strict_types=1);

use Schiessbuch\Mod\News\News;
use Schiessbuch\ScopedRouter;

require_once __DIR__ . '/src/News.php';

return static function (ScopedRouter $r): void {
    News::register($r);
};
