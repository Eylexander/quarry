<?php

declare(strict_types=1);

// The panel loads the extension's classes itself; tests of plain classes do it here.
spl_autoload_register(static function (string $class): void {
    if (! str_starts_with($class, 'Quarry\\')) {
        return;
    }

    $file = (getenv('QUARRY_DIR') ?: dirname(__DIR__, 2).'/..').'/quarry/src/'.str_replace('\\', '/', substr($class, 7)).'.php';
    if (is_file($file)) {
        require_once $file;
    }
});
