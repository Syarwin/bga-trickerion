<?php
declare(strict_types=1);

/**
 * tools/bot.php — runs the random-play bot (RandomPlayTest) and reads its log.
 *
 *   composer bot                            seed 1
 *   BOT_SEEDS=1-20 composer bot             seeds 1 to 20 (also `7`, `3,9`)
 *   BOT_SEEDS=new:20 composer bot           20 seeds no game in the log has used yet
 *   composer bot -- --filter '4p darkalley,' extra arguments go to ParaTest
 *   composer bot-report                     every game in the log, by code
 *   BOT_SEEDS=1-5 composer bot-coverage     the same run, with code coverage (BotCoverage)
 *   composer bot-remote set user@host       remember another computer to play on
 *   composer bot-remote status / forget     which one / none any more
 *   composer bot-remote stop                stop the run playing there (detached too)
 *   BOT_FORCE_REMOTE=1 composer bot         play there
 *   BOT_DETACH=1 BOT_FORCE_REMOTE=1 composer bot   leave it playing there
 *   BOT_FORCE_REMOTE=1 composer bot-coverage       coverage there, its report brought back
 *   composer bot-remote sync                bring back the games played there, and their coverage
 *   BOT_SEEDS=new:20 composer bot-farm      play on Pavel's botfarm instead (tools/README.md)
 *
 * Picks `new:N` seeds once, before ParaTest starts: each worker builds the
 * test list again, and the log grows during the run. Names the run
 * (`BOT_RUN`), so its games can be told apart in the log, and prints its
 * failures at the end. The log and the failure files are in
 * tools/bot-runs/ (gitignored); see BotRuns.
 */

use BgaTools\Tests\Game\BotCoverage;
use BgaTools\Tests\Game\BotRemote;
use BgaTools\Tests\Game\BotRuns;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$args = array_slice($argv, 1);
if (($args[0] ?? null) === '--report') {
    report(BotRuns::all());
    exit(0);
}
if (($args[0] ?? null) === '--remote' && ($args[1] ?? null) === 'sync') {
    try {
        $games = BotRemote::sync();
    } catch (\RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    if ($games !== []) {
        echo "\n";
        report($games);
    }
    exit(0);
}
if (($args[0] ?? null) === '--farm') {
    exit(farm($root, array_slice($args, 1)));
}
if (($args[0] ?? null) === '--remote') {
    exit(BotRemote::command(array_slice($args, 1)));
}

$coverage = ($args[0] ?? null) === '--coverage';
if ($coverage) {
    $args = array_slice($args, 1);
    // There, the bot checks its own
    if (!BotRemote::enabled() && BotCoverage::driver() === null) {
        fwrite(STDERR, "No coverage driver: load pcov or Xdebug\n");
        exit(1);
    }
}

$seeds = getenv('BOT_SEEDS') ?: '1';
if (preg_match('/^new:(\d+)$/', $seeds, $m)) {
    $seeds = implode(',', BotRuns::newSeeds((int) $m[1]));
}
$run = getenv('BOT_RUN') ?: date('Ymd-His'); // named already when played on another computer (BotRemote)
if (BotRemote::enabled()) {
    $status = BotRemote::run($seeds, $run, $args, $coverage, $stopped);
    if ($stopped) {
        // The report there never ran
        echo "\n";
        report(array_filter(BotRuns::all(), fn(array $e) => $e['run'] === $run));
    }
    exit($status);
}
putenv("BOT_SEEDS={$seeds}");
putenv("BOT_RUN={$run}");
putenv('XDEBUG_MODE=' . ($coverage && BotCoverage::driver() === 'xdebug' ? 'coverage' : 'off'));
// Its own schemas, so `composer test` can run alongside without dropping its tables
if (getenv('HARNESS_DB_SCHEMA') === false) {
    putenv('HARNESS_DB_SCHEMA=bga_harness_tr_bot');
}
if ($coverage) {
    $args = [...BotCoverage::paratestArgs($run), ...$args];
}
if (getenv('HARNESS_TRACE') === false) {
    putenv('HARNESS_TRACE=0');
}

printf(
    "Run %s on code %s, seeds %s%s\n\n",
    $run,
    BotRuns::code(),
    compactSeeds(BotRuns::parseSeeds($seeds)),
    $coverage ? ', coverage with ' . BotCoverage::driver() : '',
);
// A new worker every 20 games, unless asked otherwise: a worker's memory only grows (PHP keeps
// what a long game took), and 16 of them fill the bot laptop's 8 GB in a night. Some seconds
// lost per worker every ~2 hours there; see also MemoryHygiene::GC_EVERY
if (preg_grep('/^(-m|--max-batch-size)(=|$)/', $args) === []) {
    $args = ['--max-batch-size=20', ...$args];
}
passthru(sprintf(
    'cd %s && %s vendor/bin/paratest -c tools/tests/phpunit.xml --functional --group bot %s',
    escapeshellarg($root),
    escapeshellarg(PHP_BINARY),
    implode(' ', array_map('escapeshellarg', $args)),
), $status);

$games = array_filter(BotRuns::all(), fn(array $e) => $e['run'] === $run);
echo "\n";
report($games);
if ($coverage) {
    $neverRun = BotCoverage::writeNeverRun($run);
    echo $neverRun === null
        ? "\nNo coverage written: the run stopped before the end\n"
        : sprintf("\nCoverage: %s/html/index.html\n%d classes never ran: %s/never-run.txt\n", BotCoverage::dir($run), count($neverRun), BotCoverage::dir($run));
}
exit($status);

/**
 * Starts a run on the farm (`farm run`): the working tree as it is now, the
 * seeds of `BOT_SEEDS`, and those variables botfarm.json's `env_allowed`
 * names that are set here. Only for who has bga-botfarm next to this repository.
 *
 * @param list<string> $args for `farm run`
 */
function farm(string $root, array $args): int
{
    $farm = dirname($root) . '/bga-botfarm/bin/farm';
    if (!is_file($farm)) {
        fwrite(STDERR, "No farm at {$farm}: play here with `composer bot`\n");

        return 1;
    }
    $manifest = json_decode((string) file_get_contents($root . '/botfarm.json'), true, flags: JSON_THROW_ON_ERROR);
    $command  = [PHP_BINARY, $farm, 'run', $manifest['name'], '--seeds', getenv('BOT_SEEDS') ?: '1'];
    foreach ($manifest['bot']['env_allowed'] as $name) {
        if ((string) getenv($name) !== '') {
            array_push($command, '--env', "{$name}=" . getenv($name));
        }
    }
    passthru(implode(' ', array_map('escapeshellarg', [...$command, ...$args])), $status);

    return $status;
}

/**
 * Per code, newest first: games, seeds, the turns reached (logged as
 * `round`, the field every project's log shares), the end reasons, the
 * variants, and each failure with its file.
 *
 * @param array<array<string, mixed>> $entries
 */
function report(array $entries): void
{
    if ($entries === []) {
        echo "No games in the log.\n";

        return;
    }
    $byCode = [];
    foreach ($entries as $entry) {
        $byCode[$entry['code']][] = $entry;
    }
    foreach (array_reverse($byCode, true) as $code => $games) {
        $failed = array_filter($games, fn(array $e) => $e['result'] === 'fail');
        printf(
            "Code %s%s: %d games, seeds %s, %d failed\n",
            $code,
            $code === BotRuns::code() ? ' (current)' : '',
            count($games),
            compactSeeds(array_map(fn(array $e) => $e['seed'], $games)),
            count($failed),
        );
        printf("  Turns: %s\n  Ends:  %s\n  By variant: %s\n", tally($games, 'round'), tally($games, 'end'), tally($games, 'variant'));
        foreach ($failed as $entry) {
            printf("  %s\n    %s\n", $entry['failure'], $entry['file']);
        }
    }
}

/**
 * `1 ×12, 2 ×40, ? ×3`: how many games have each value of `$key`, `?` for
 * those logged before it was or with the table unreadable, `not ended` for
 * a game without an end reason.
 *
 * @param array<array<string, mixed>> $games
 */
function tally(array $games, string $key): string
{
    $counts = [];
    foreach ($games as $game) {
        $value = match (true) {
            !array_key_exists($key, $game) => '?',
            $key === 'end'                 => $game['end'] ?? 'not ended',
            default                        => $game[$key] ?? '?',
        };
        $counts[$value] = ($counts[$value] ?? 0) + 1;
    }
    uksort($counts, fn($a, $b) => is_int($a) && is_int($b) ? $a <=> $b : (is_int($a) ? -1 : (is_int($b) ? 1 : $counts[$b] <=> $counts[$a])));

    return implode(', ', array_map(fn($value, int $n) => "{$value} ×{$n}", array_keys($counts), $counts));
}

/** `1-3,7`. @param list<int> $seeds */
function compactSeeds(array $seeds): string
{
    $seeds = array_values(array_unique($seeds));
    sort($seeds);
    $parts = [];
    for ($i = 0; $i < count($seeds); $i = $j) {
        for ($j = $i + 1; $j < count($seeds) && $seeds[$j] === $seeds[$j - 1] + 1; $j++) {
        }
        $parts[] = $j - 1 > $i ? "{$seeds[$i]}-{$seeds[$j - 1]}" : (string) $seeds[$i];
    }

    return implode(',', $parts);
}
