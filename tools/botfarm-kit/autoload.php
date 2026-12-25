<?php
declare(strict_types=1);

/**
 * `Botfarm\Kit\…`: a copy of bga-botfarm's packages/bot-kit (src/ and bin/), so that nobody needs the
 * farm to install or run the bot. Don't change it here: a test of bga-botfarm compares the two.
 */
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Botfarm\\Kit\\')) {
        $file = __DIR__ . '/src/' . substr($class, strlen('Botfarm\\Kit\\')) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
