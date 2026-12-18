<?php
declare(strict_types=1);

/**
 * Plays the moves of a failure file again, on the code as it is now:
 *
 *   composer bot-replay -- tools/bot-runs/failures/2p-standard-seed7782-416fde6a0d.txt
 *
 * It fails at the move where the table fails (the bug is still there),
 * says "REPLAY DIVERGED" where a recorded move no longer fits the table, and
 * ends with "REPLAY: all N moves played, no failure" when the bug is gone.
 * Dice and shuffles follow the seed, the move number and the action, so the
 * game stays the same whatever the code draws elsewhere. Needs a file written
 * after that was added (its header says `Replay mode: moves`).
 */
$file = $argv[1] ?? null;
if ($file === null) {
    fwrite(STDERR, "usage: composer bot-replay -- <failure file>\n");
    exit(2);
}
$root = dirname(__DIR__);
putenv('BOT_REPLAY=' . $file);
putenv('XDEBUG_MODE=off');
if (getenv('HARNESS_DB_SCHEMA') === false) {
    putenv('HARNESS_DB_SCHEMA=bga_harness_tr_replay');
}
passthru(sprintf(
    'cd %s && %s vendor/bin/phpunit -c tools/tests/phpunit.xml --group bot',
    escapeshellarg($root),
    escapeshellarg(PHP_BINARY),
), $status);
exit($status);
