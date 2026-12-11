<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game;

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Node\File;

/**
 * `composer bot-coverage`: a bot run with code coverage on `modules/php`,
 * written to `tools/bot-runs/coverage/<run>/` (gitignored): `html/`, the
 * full report; `coverage.php`, the raw data; `never-run.txt`, every class
 * of the folders in {@see NEVER_RUN_FOLDERS} that has code and ran none of
 * it, the list that points the bot at what it never reaches. Written last,
 * `never-run.txt` also marks the report finished, for {@see BotRemote} to
 * bring back.
 *
 * Uses pcov when it is loaded, Xdebug otherwise (much slower).
 */
final class BotCoverage
{
    /** The folders of `modules/php` whose never-run classes are listed. */
    private const NEVER_RUN_FOLDERS = ['Actions', 'Managers', 'Models', 'States'];

    /** Every run's reports, or `$run`'s. */
    public static function dir(?string $run = null): string
    {
        return BotRuns::dir() . '/coverage' . ($run === null ? '' : "/{$run}");
    }

    /** `pcov` or `xdebug`, null when neither is loaded. */
    public static function driver(): ?string
    {
        return match (true) {
            extension_loaded('pcov')   => 'pcov',
            extension_loaded('xdebug') => 'xdebug',
            default                    => null,
        };
    }

    /**
     * What ParaTest needs to collect the coverage and write `$run`'s
     * reports. pcov's workers are told where the code is: left to guess,
     * pcov picked the wrong folder in Robinson Crusoe and recorded nothing
     * of `modules/php`.
     *
     * @return list<string>
     */
    public static function paratestArgs(string $run): array
    {
        $args = ['--coverage-html', self::dir($run) . '/html', '--coverage-php', self::dir($run) . '/coverage.php'];
        if (self::driver() === 'pcov') {
            $args[] = "--passthru-php='-d' 'pcov.directory=" . dirname(__DIR__, 3) . "/modules/php'";
        }

        return $args;
    }

    /**
     * Writes `never-run.txt` from the run's `coverage.php`, null when the
     * run wrote none (it stopped before the end).
     *
     * @return ?list<string> the never-run classes, by folder then name
     */
    public static function writeNeverRun(string $run): ?array
    {
        $file = self::dir($run) . '/coverage.php';
        if (!is_file($file)) {
            return null;
        }
        /** @var CodeCoverage $coverage */
        $coverage = require $file;
        $root     = dirname(__DIR__, 3) . '/modules/php/';

        $classes = [];
        foreach ($coverage->getReport() as $node) {
            if (!$node instanceof File || !str_starts_with($node->pathAsString(), $root)) {
                continue;
            }
            $path = substr($node->pathAsString(), strlen($root));
            if (!in_array(strtok($path, '/'), self::NEVER_RUN_FOLDERS, true)) {
                continue;
            }
            foreach ($node->classes() as $class) {
                if ($class->executableLines > 0 && $class->executedLines === 0) {
                    $classes[] = $path;
                }
            }
        }
        sort($classes);

        file_put_contents(self::dir($run) . '/never-run.txt', implode("\n", [
            sprintf('Run %s on code %s: %d classes in %s never ran', $run, BotRuns::code(), count($classes), implode(', ', self::NEVER_RUN_FOLDERS)),
            '',
            ...$classes,
        ]) . "\n");

        return $classes;
    }
}
