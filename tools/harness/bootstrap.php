<?php
/**
 * Bootstrap: the harness's autoloader (no Composer in this project), the fake
 * framework, and the database connection. Each Harness registers its game's own
 * autoloader.
 */
declare(strict_types=1);

use BgaTools\Harness\Db;

// The game's models create properties dynamically: deprecated in PHP 8.2+ but fine on BGA's PHP, and the
// notices would otherwise land in the middle of JSON replies
error_reporting(E_ALL & ~E_DEPRECATED);

spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'BgaTools\\Harness\\')) {
        $file = __DIR__ . '/' . substr($class, strlen('BgaTools\\Harness\\')) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
require __DIR__ . '/framework.php';

Db::connect(
    getenv('HARNESS_DB_HOST') ?: '127.0.0.1',
    (int) (getenv('HARNESS_DB_PORT') ?: 3307),
    getenv('HARNESS_DB_USER') ?: 'root',
    getenv('HARNESS_DB_PASSWORD') ?: 'root',
);
