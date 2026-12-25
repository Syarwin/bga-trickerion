<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game;

use Bga\GameFramework\StateType;
use Bga\GameFramework\Table;
use Bga\Games\trickerionlegendsofillusion\Game;
use Bga\Games\trickerionlegendsofillusion\Managers\Globals;
use BgaTools\Harness\Db;
use BgaTools\Harness\DbState;
use BgaTools\Harness\Harness;
use Botfarm\Kit\FailureReport;
use Botfarm\Kit\FarmCases;
use Botfarm\Kit\FarmResults;
use Botfarm\Kit\MemoryHygiene;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

// Not through Composer: nobody has to run `composer install` again for it
require_once dirname(__DIR__, 2) . '/botfarm-kit/autoload.php';

/**
 * Whole games of random legal moves ({@see RandomPlayer}), at every player
 * count and table variant, one game per seed. After every request:
 * - no exception;
 * - the request sent a notification or changed state;
 * - a page load (`getAllDatas()` and the state's args) writes nothing, and
 *   neither it nor a notification shows hidden cards ({@see Checks\Payloads});
 * - the table is sound, and the move did what the rules say ({@see Checks\Validate},
 *   {@see Checks\Rules}); an Undo restores the table ({@see Checks\Undo});
 * - someone is active, and the table never rests in a GAME state;
 * and the game ends within {@see MAX_MOVES}. Each game logs the turn it
 * reached (`composer bot-report`).
 *
 * Not in the default run: `composer bot` ({@see tools/bot.php}). `BOT_SEEDS`
 * picks the seeds (`7`, `1-20`, `3,9`; default `1`; `new:20` through
 * `composer bot` only). Every game goes into the bot's log, a failure
 * with a file of its own ({@see BotRuns}); a seed replays the same game on
 * the same code.
 *
 * Also played by Pavel's botfarm (`composer bot-farm`), which hands each
 * worker its games and takes their results through `tools/botfarm-kit/`.
 */
#[Group('bot')]
final class RandomPlayTest extends TestCase
{
    use FarmCases;
    use PlaysTheGame;

    private const PLAYER_IDS = [2001, 2002, 2003, 2004];

    /**
     * Table options by variant (110 beginners' setup, 120 Dark Alley).
     * Dark Alley (with or without prophecies, 125) is left out until it is
     * ready: its Special Assignments, Magician abilities and Prophecies are
     * not implemented yet.
     */
    private const VARIANTS = [
        'beginner' => [110 => 1, 120 => 0],
        'standard' => [110 => 0, 120 => 0],
    ];

    /** BGA's own end-of-game state. */
    private const END_GAME = 99;

    /** A safety stop, far beyond a 7-turn game. */
    private const MAX_MOVES = 5000;

    /** Every this many moves, the page-load check copies the undo log in full ({@see loadPageAndWrites()}). */
    private const FULL_LOG_CHECK_EVERY = 50;

    /** Moves printed with a failure, the last ones; its file has them all. */
    private const MOVES_SHOWN = 20;

    /** Requests whose trace a failure's file shows, the last ones. */
    private const REQUESTS_TRACED = 10;

    private Harness $h;

    /** @var list<string> every move sent so far, the last one included when it fails */
    private array $moves = [];

    /** The args the last move was picked from, as its player got them. */
    private array $lastArgs = [];

    /** @var list<array{int, int, string, array}>|null the moves of a replayed failure: player, state, action, args */
    private ?array $replay = null;

    /** When the game started, by `hrtime()`: the farm is told how long it took. */
    private int $startedAt = 0;

    /** @return iterable<string, array{int, string, int}> */
    public static function games(): iterable
    {
        // On the farm, the batch this worker was handed; otherwise BOT_REPLAY's game or every seed of BOT_SEEDS
        return self::farmCases(fn() => self::gamesFromSeeds());
    }

    /** @return iterable<string, array{int, string, int}> */
    private static function gamesFromSeeds(): iterable
    {
        if (($file = getenv('BOT_REPLAY')) !== false && $file !== '') {
            [$count, $variant, $seed] = self::parseReplay($file)[0];
            yield "replay {$file}" => [$count, $variant, $seed];

            return;
        }
        foreach (self::seeds() as $seed) {
            foreach ([2, 3, 4] as $count) {
                foreach (array_keys(self::VARIANTS) as $variant) {
                    yield "{$count}p {$variant}, seed {$seed}" => [$count, $variant, $seed];
                }
            }
        }
    }

    /**
     * A failure's file ({@see failureReport()}): the table it was played at and every move it sent.
     *
     * @return array{array{int, string, int}, list<array{int, int, string, array}>}
     */
    private static function parseReplay(string $file): array
    {
        $path = is_file($file) ? $file : dirname(__DIR__, 3) . '/' . $file;
        $text = @file_get_contents($path);
        if ($text === false || !preg_match('/^(\d+) players (\w+), seed (\d+), move /', $text, $head)) {
            throw new \LogicException("BOT_REPLAY={$file}: not a failure file of the bot");
        }
        $moves = [];
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^\s*\d+\. (\d+) \[(\d+)\] (\w+) (.*)$/', $line, $m)) {
                $moves[] = [(int) $m[1], (int) $m[2], $m[3], json_decode($m[4], true, 512, JSON_THROW_ON_ERROR)];
            }
        }
        if ($moves === []) {
            throw new \LogicException("BOT_REPLAY={$file}: no moves in it");
        }

        return [[(int) $head[1], $head[2], (int) $head[3]], $moves];
    }

    /** @return list<int> */
    private static function seeds(): array
    {
        $spec = getenv('BOT_SEEDS') ?: '1';
        if (str_starts_with($spec, 'new:')) {
            // Every ParaTest worker builds this list again, while the log grows
            throw new \LogicException('BOT_SEEDS=new:N needs `composer bot`, which picks the seeds once for the whole run');
        }

        return BotRuns::parseSeeds($spec);
    }

    protected function setUp(): void
    {
        MemoryHygiene::startGame();
        $this->startedAt    = hrtime(true);
        $this->h            = $this->harness();
        $this->h->traceKept = self::REQUESTS_TRACED;
        // A long game's notifications run to tens of MB; every game here is set up once
        $this->h->keepNotifications = false;
        $this->h->cacheSetups       = false;
    }

    protected function tearDown(): void
    {
        $this->h->dropTable();
        DbState::forgetSchema();
        // The harness and its hooks, which hold this test, are a cycle only gc frees
        $this->h->release();
        unset($this->h, $this->rules, $this->undo, $this->payloads);
        gc_collect_cycles();
    }

    #[DataProvider('games')]
    public function testARandomGameEndsClean(int $count, string $variant, int $seed): void
    {
        $players = array_slice(self::PLAYER_IDS, 0, $count);

        try {
            // Dice and shuffles drawn from the seed, the move number and the action alone: a code
            // change that adds or drops a random draw somewhere no longer shifts the rest of the game
            $this->h->requestSeed = $seed;
            if (getenv('BOT_REPLAY')) {
                $this->replay = self::parseReplay(getenv('BOT_REPLAY'))[1];
            }
            $this->h->createTable($players, self::VARIANTS[$variant], $seed);
            $bot = new RandomPlayer($seed);
            while ($this->h->stateId() !== self::END_GAME) {
                $this->assertLessThan(self::MAX_MOVES, count($this->moves), 'the game never ends');
                if ($this->replay !== null && count($this->moves) >= count($this->replay)) {
                    // Every recorded move was played and nothing failed: the failure is gone
                    fwrite(STDERR, sprintf("\nREPLAY: all %d moves played, no failure\n", count($this->replay)));

                    return;
                }
                $this->playOneMove($bot, $players);
                // Cycles are collected every few moves, not left to PHP (why: MemoryHygiene::GC_EVERY)
                MemoryHygiene::afterMove(count($this->moves));
            }
        } catch (\Throwable $e) {
            $failure = sprintf(
                '%d players %s, seed %d, move %d: %s',
                $count,
                $variant,
                $seed,
                count($this->moves),
                match (true) {
                    $e instanceof ExpectationFailedException => $e->getMessage() . "\n" . $e->getComparisonFailure()?->getDiff(),
                    $e instanceof AssertionFailedError       => $e->getMessage(),
                    default                                  => (string) $e,
                },
            );
            if ($this->replay !== null) {
                // A replay is not a game of the log: no entry, no failure file
                // The table failing a check is the bug; a move it refuses is a replay that no longer fits
                $this->fail(($e instanceof AssertionFailedError ? 'REPLAY: the failure is still there, at move ' : 'REPLAY DIVERGED: a recorded move was refused, at move ') . count($this->moves) . ": {$failure}");
            }
            $file = $this->record($variant, $count, $seed, $this->failureReport($failure, $variant, $count, $seed), $e);
            $this->fail(sprintf(
                "%s\n\nlast moves:\n%s\n\nDetails: %s",
                $failure,
                implode("\n", array_slice($this->moves, -self::MOVES_SHOWN)),
                $file,
            ));
        }
        if ($this->replay === null) {
            $this->record($variant, $count, $seed, null);
        }
    }

    /**
     * The game into the bot's log ({@see BotRuns::record()}), or to the farm,
     * whose server writes the line and the failure's file.
     *
     * @return ?string the failure's file
     */
    private function record(string $variant, int $count, int $seed, ?string $failure, ?\Throwable $thrown = null): ?string
    {
        [$turn, $end] = $this->reached();
        $game = [$variant, $count, $seed, count($this->moves), $turn, $end, null, false, null, $failure];
        if (!FarmResults::enabled()) {
            return BotRuns::record(...$game);
        }
        $entry = BotRuns::entry(...$game);
        FarmResults::record(
            FarmResults::jobFor((string) $this->dataName()) ?? throw new \LogicException("BOTFARM_JOBS has no job named \"{$this->dataName()}\""),
            $entry['result'],
            $entry,
            $thrown === null ? null : $this->structuredFailure($thrown, (string) $failure),
            MemoryHygiene::peakMb(),
            (int) round((hrtime(true) - $this->startedAt) / 1e6),
        );

        return $entry['file'];
    }

    /**
     * What the farm groups failures by: the message's first line, and the id
     * of the broken rule (`T2`). What {@see PlaysTheGame::harness()}'s checks
     * found is in the diff, which an assertion keeps outside its message.
     *
     * @return array<string, mixed>
     */
    private function structuredFailure(\Throwable $e, string $text): array
    {
        $seen = $e instanceof ExpectationFailedException
            ? new ExpectationFailedException($e->getMessage() . "\n" . $e->getComparisonFailure()?->getDiff(), null, $e)
            : $e;

        return FailureReport::fromThrowable($seen, [
            'kind' => match (true) {
                str_starts_with($e->getMessage(), 'the game never ends') => 'stuck',
                str_starts_with($e->getMessage(), 'Payloads ')           => 'payload',
                str_starts_with($e->getMessage(), 'Validate/')           => 'validate',
                $e instanceof AssertionFailedError                       => 'assertion',
                default                                                  => 'exception',
            },
            'moves'         => $this->moves,
            'args'          => $this->lastArgs,
            'trace'         => $this->h->recentTrace(),
            'text'          => $text,
            // A line of the diff: `+    0 => 'T2: player 2001 has …'`
            'check_pattern' => "/^\\+\\s+\\d+ => '([A-Z]+\\d+): /m",
        ]);
    }

    /**
     * The turn the game reached and, once it ended, how (`scored`: the only
     * way a Trickerion game ends). Both null when a failure left the table
     * unreadable.
     *
     * @return array{?int, ?string}
     */
    private function reached(): array
    {
        try {
            return $this->h->read(fn() => [
                Globals::getCurrentTurn(),
                $this->h->stateId() === self::END_GAME ? 'scored' : null,
            ]);
        } catch (\Throwable) {
            return [null, null];
        }
    }

    /** A failure's file: what failed, how to replay it, every move, the args of the last one, the last requests. */
    private function failureReport(string $failure, string $variant, int $count, int $seed): string
    {
        $moves = [];
        foreach ($this->moves as $i => $move) {
            $moves[] = sprintf('%4d. %s', $i + 1, $move);
        }

        return implode("\n", [
            $failure,
            '',
            'Code:   ' . BotRuns::code(),
            'Run:    ' . (getenv('BOT_RUN') ?: '-'),
            'Replay: ' . BotRuns::replayCommand($variant, $count, $seed),
            'Replay mode: moves (composer bot-replay -- <this file>)',
            '',
            '── Moves (player, [state], action, args)',
            ...$moves,
            '',
            '── The args the last move was picked from',
            json_encode($this->lastArgs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            '',
            '── The last ' . self::REQUESTS_TRACED . ' requests',
            ...$this->h->recentTrace(),
        ]) . "\n";
    }

    /**
     * One move, checked: by the active player, or a random one of the
     * active players in a multiactive state (in their private state when
     * they have one).
     *
     * @param list<int> $players
     */
    private function playOneMove(RandomPlayer $bot, array $players): void
    {
        $multi    = $this->stateType() === StateType::MULTIPLE_ACTIVE_PLAYER;
        $playerId = match (true) {
            $this->replay !== null => $this->replay[count($this->moves)][0],
            $multi                 => $bot->anyOf($this->activePlayers()),
            default                => $this->h->activePlayerId(),
        };

        [$stateId, $args, $datas, $writes] = $this->loadPageAndWrites($playerId);
        $this->lastArgs = $args;
        $this->assertSame([], $writes, "a page load for player {$playerId} wrote to the database");
        $this->assertSame([], $this->payloads->page($datas, $args, $playerId), "Payloads of the page of player {$playerId}");

        if ($this->replay !== null) {
            [$rPlayer, $rState, $rAction, $rArgs] = $this->replay[count($this->moves)];
            $this->assertSame($rState, $stateId, 'REPLAY DIVERGED: move ' . (count($this->moves) + 1) . " was sent in state {$rState}, the table is in {$stateId}");
            $move = ['player' => $rPlayer, 'action' => $rAction, 'args' => $rArgs];
        } else {
            $move = $bot->move($stateId, $playerId, $args, $datas);
        }
        $line = sprintf('%d [%d] %s %s', $move['player'], $stateId, $move['action'], json_encode($move['args']));
        $this->moves[] = $line;

        $notifs = $this->act($move['player'], $move['action'], $move['args']);
        $this->assertTrue($notifs !== [] || $this->h->transitions() !== [], "{$line}: no notification and no state change");

        [$type, $active] = $this->h->read(fn(Table $game) => $this->h->stateId() === self::END_GAME
            ? [null, []]
            : [$game->gamestate->getCurrentMainState()->type, array_map('intval', $game->gamestate->getActivePlayerList())]);
        $this->assertNotSame(StateType::GAME, $type, "{$line}: the table rests in a GAME state; " . $this->statesEntered());
        if ($type !== null) {
            $this->assertNotSame([], array_intersect($active, $players), "{$line}: nobody is active; " . $this->statesEntered());
        }
    }

    /**
     * The player's page load and the args of the state they act in (their
     * private state in a multiactive one), with what they wrote to the
     * database: they run in one rolled-back read, so the writes are only
     * seen from inside it.
     *
     * Between full snapshots, MySQL's table checksums stand in for the row
     * copies (the page-load check's main cost).
     *
     * The undo log (`log`) is left out of the snapshots except every
     * {@see FULL_LOG_CHECK_EVERY} moves (Nemesis: copying it twice per move
     * took ~40 % of a long game); in between, only its rows past the last id
     * are read, and its row count catches a deletion.
     *
     * @return array{int, array, array, list<string>} the state id, its args and the page's data through JSON, as BGA sends them; the diff
     */
    private function loadPageAndWrites(int $playerId): array
    {
        $full = count($this->moves) % self::FULL_LOG_CHECK_EVERY === 0 || getenv('BOT_FULL_DIFF') === '1';

        return $this->h->read(function (Game $game) use ($playerId, $full): array {
            $skip    = $full ? ['gamelog'] : ['gamelog', 'log'];
            $before  = $full ? DbState::capture($skip) : DbState::checksums($skip);
            $logMark = self::logMark();
            $datas   = (new \ReflectionMethod($game, 'getAllDatas'))->invoke($game, $playerId);
            $state   = $game->gamestate->getCurrentMainState();
            $private = $game->gamestate->isMultiactiveState() && $game->gamestate->isPlayerActive($playerId)
                ? $game->gamestate->getPrivateState($playerId)
                : null;
            if ($private !== null) {
                $stateId = (int) $private;
                $args    = $game->gamestate->privateArgs($playerId) ?? [];
            } else {
                $stateId = $state->id;
                $args    = $state->type !== StateType::GAME && method_exists($state, 'getArgs') ? $this->h->invoke($state, 'getArgs', []) : [];
                $args    = Harness::argsFor($args, $playerId, $game->gamestate->isPlayerActive($playerId)) ?? [];
            }
            $after = $full ? DbState::capture($skip) : DbState::checksums($skip);

            if ($full) {
                $writes = DbState::diff($before, $after);
            } else {
                $added = [];
                foreach (Db::rows('SELECT * FROM `log` WHERE `id` > ' . $logMark['last'] . ' ORDER BY `id`') as $row) {
                    $added[(string) $row['id']] = $row;
                }
                // MySQL's checksums say which tables changed, not which rows: BOT_FULL_DIFF=1 replays the game with the rows
                $writes = array_map(
                    fn(string $table) => "{$table}: changed by the page load (BOT_FULL_DIFF=1 shows the rows)",
                    array_keys(array_filter($after, fn(?int $sum, string $table) => $sum !== ($before[$table] ?? null), ARRAY_FILTER_USE_BOTH)),
                );
                array_push($writes, ...DbState::diff(['log' => []], ['log' => $added]));
                $logNow = self::logMark();
                if ($logNow['rows'] - count($added) !== $logMark['rows']) {
                    $writes[] = sprintf('log: %d rows up to id %d, then %d up to id %d', $logMark['rows'], $logMark['last'], $logNow['rows'], $logNow['last']);
                }
            }

            return [
                $stateId,
                json_decode(json_encode($args, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
                json_decode(json_encode($datas, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
                $writes,
            ];
        }, $playerId);
    }

    /** @return array{rows: int, last: int} the undo log's row count and last id */
    private static function logMark(): array
    {
        $mark = Db::rows('SELECT COUNT(*) AS `rows`, COALESCE(MAX(`id`), 0) AS `last` FROM `log`')[0];

        return ['rows' => (int) $mark['rows'], 'last' => (int) $mark['last']];
    }

    /** Null once the game has ended. */
    private function stateType(): ?StateType
    {
        return $this->h->read(fn(Table $game) => $this->h->stateId() === self::END_GAME ? null : $game->gamestate->getCurrentMainState()->type);
    }
}
