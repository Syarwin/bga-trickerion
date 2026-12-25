<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game;

/**
 * What the random-play bot keeps between runs, in `tools/bot-runs/`
 * (gitignored): `runs.jsonl`, one line per game played, and
 * `failures/`, one file per failed game with everything needed to look
 * into it.
 *
 * A seed replays the same game only on the same code, so every game is
 * filed under the code it ran on: the commit, plus a hash of the
 * uncommitted changes to tracked files when there are any
 * (`a1b2c3d4e5+0f9e8d7c`).
 */
final class BotRuns
{
    private static ?string $code = null;

    public static function dir(): string
    {
        return dirname(__DIR__, 3) . '/tools/bot-runs';
    }

    /** The code the games run on: `<commit>` or `<commit>+<hash of the diff>`. */
    public static function code(): string
    {
        if (self::$code === null && getenv('BOT_CODE') !== false) {
            // Played on another computer: the code is the one named here (BotRemote)
            self::$code = getenv('BOT_CODE');
        }
        if (self::$code === null) {
            $root   = escapeshellarg(dirname(__DIR__, 3));
            $commit = trim((string) shell_exec("git -C {$root} rev-parse --short=10 HEAD"));
            $diff   = (string) shell_exec("git -C {$root} diff HEAD");
            self::$code = $diff === '' ? $commit : $commit . '+' . substr(sha1($diff), 0, 8);
        }

        return self::$code;
    }

    /**
     * One game's line into the log ({@see entry()}), its failure's text into a file of its own.
     *
     * @return ?string the failure's file, from the repository root
     */
    public static function record(string $variant, int $players, int $seed, int $moves, ?int $round, ?string $end, ?array $stacked, bool $cantLose, ?array $branch, ?string $failure): ?string
    {
        $entry = self::entry($variant, $players, $seed, $moves, $round, $end, $stacked, $cantLose, $branch, $failure);
        if ($failure !== null) {
            self::writeFailure($entry['file'], $failure);
        }
        self::ensureDir(self::dir());
        file_put_contents(self::dir() . '/runs.jsonl', json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);

        return $entry['file'];
    }

    /**
     * What {@see record()} logs, written nowhere (on the farm, its server writes
     * it: tools/README.md). `$round`: the round the game reached;
     * `$end`: its end reason once it ended ({@see RandomPlayTest::reached()});
     * each null when the table could not be read. `$stacked`, `$cantLose`,
     * `$branch`: the bot modes of Robinson Crusoe and Nemesis (stacked decks,
     * no deaths, branched games), kept in the line so every project's log has
     * the same shape; Trickerion has none of them yet (null, false, null).
     * `$failure`: the failure's full text; the log keeps its first line and
     * the path of its file.
     *
     * @return array<string, mixed>
     */
    public static function entry(string $variant, int $players, int $seed, int $moves, ?int $round, ?string $end, ?array $stacked, bool $cantLose, ?array $branch, ?string $failure): array
    {
        return [
            'time'     => date('c'),
            'run'      => getenv('BOT_RUN') ?: null,
            // The machine that played it: a remote run's games come back into this log
            'host'     => gethostname() ?: null,
            'code'     => self::code(),
            'variant'  => $variant,
            'players'  => $players,
            'seed'     => $seed,
            'moves'    => $moves,
            'round'    => $round,
            'end'      => $end,
            'stacked'  => $stacked,
            'cantLose' => $cantLose,
            'branch'   => $branch,
            'result'   => $failure === null ? 'pass' : 'fail',
            'failure'  => $failure === null ? null : strtok($failure, "\n"),
            'file'     => $failure === null ? null : self::failureFile($variant, $players, $seed),
        ];
    }

    /**
     * A share of the games from an env var, from 0 to 1, `$default` when it is
     * not set. Anything else (a decimal comma: `0,5`) stops the run before a
     * game starts, rather than leaving junk failure files.
     */
    public static function share(string $name, float $default): float
    {
        $env = getenv($name);
        if ($env === false || $env === '') {
            return $default;
        }
        if (!is_numeric($env) || (float) $env < 0 || (float) $env > 1) {
            throw new \InvalidArgumentException("{$name}={$env}: a share of the games, from 0 to 1");
        }

        return (float) $env;
    }

    /**
     * `BOT_SEEDS` read as seeds: `7`, `3,9`, `1-20`, or a mix (`1-3,7`).
     *
     * @return list<int>
     */
    public static function parseSeeds(string $spec): array
    {
        $seeds = [];
        foreach (explode(',', $spec) as $part) {
            [$from, $to] = str_contains($part, '-') ? explode('-', $part, 2) : [$part, $part];
            array_push($seeds, ...range((int) $from, (int) $to));
        }

        return $seeds;
    }

    /** @return list<array<string, mixed>> every game played, oldest first */
    public static function all(): array
    {
        $file = self::dir() . '/runs.jsonl';
        if (!is_file($file)) {
            return [];
        }
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        return array_values(array_filter(array_map(fn(string $line) => json_decode($line, true), $lines), 'is_array'));
    }

    /**
     * The `$count` lowest seeds no game in the log has been played with, on
     * any code and in any variant: a new variant, or a new commit, gets
     * fresh seeds instead of replaying the old ones.
     *
     * @return list<int>
     */
    public static function newSeeds(int $count): array
    {
        $played = [];
        foreach (self::all() as $entry) {
            $played[$entry['seed']] = true;
        }
        $seeds = [];
        for ($seed = 1; count($seeds) < $count; $seed++) {
            if (!isset($played[$seed])) {
                $seeds[] = $seed;
            }
        }

        return $seeds;
    }

    /** How to play the game again, alone. */
    public static function replayCommand(string $variant, int $players, int $seed): string
    {
        return "BOT_SEEDS={$seed} composer bot -- --filter '{$players}p {$variant},'";
    }

    /** @return string the failure file's path from the repository root */
    private static function failureFile(string $variant, int $players, int $seed): string
    {
        return sprintf('tools/bot-runs/failures/%dp-%s-seed%d-%s.txt', $players, $variant, $seed, self::code());
    }

    /** `$path`: from the repository root. */
    private static function writeFailure(string $path, string $failure): void
    {
        $file = dirname(__DIR__, 3) . '/' . $path;
        self::ensureDir(dirname($file));
        file_put_contents($file, $failure);
    }

    /** Parallel workers may race to create it. */
    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create {$dir}");
        }
    }
}
