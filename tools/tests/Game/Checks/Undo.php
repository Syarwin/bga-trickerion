<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game\Checks;

use BgaTools\Harness\Db;
use BgaTools\Harness\DbState;

/**
 * **U1**: an Undo to a step leaves the table as it was before the move that
 * began that step: every row of the game's tables, the state and the active
 * player.
 *
 * Every request that starts with a step (`Log::step()`) has the table before
 * it kept, until a checkpoint makes the step impossible to undo to.
 */
final class Undo
{
    /** Logs, what was sent, and statistics: not part of the table's position. */
    private const SKIP_TABLES = ['gamelog', 'harness_sent', 'log', 'stats'];

    /** The move number (`global` row 3) only goes up. */
    private const SKIP_ROWS = ['global' => ['3']];

    /** BGA's clocks and counters, which an Undo does not turn back. */
    private const SKIP_PLAYER = ['player_start_reflexion_time', 'player_remaining_reflexion_time', 'player_next_notif_no', 'player_over_time'];

    /** The table after the last request, and the last row of the undo log then. */
    private ?array $last = null;
    private int $lastLogId = 0;

    /** @var array<int, array> step id => the table before the move that began it */
    private array $steps = [];

    /** The step the request being sent undoes to. */
    private ?int $undoTo = null;

    public function onAct(string $action, array $args): void
    {
        $this->undoTo = $action === 'actUndoToStep' ? (int) $args['stepId'] : null;
    }

    /** After a committed request, in a read. @return list<string> */
    public function afterRequest(string $label): array
    {
        $now      = self::capture();
        $failures = [];
        if (str_starts_with($label, 'actUndo')) {
            // A step begun later in a request than its first write has no table kept: not checked
            if ($this->undoTo !== null && isset($this->steps[$this->undoTo])) {
                foreach (DbState::diff($this->steps[$this->undoTo], $now) as $line) {
                    $failures[] = "U1: after the Undo to step {$this->undoTo}, before it → now: {$line}";
                }
            }
            $this->steps = array_filter($this->steps, fn(int $id) => $id < $this->undoTo, ARRAY_FILTER_USE_KEY);
        } elseif ($this->last !== null && ($step = $this->stepBegun()) !== null) {
            $this->steps[$step] = $this->last;
        }
        $checkpoint      = (int) Db::value("SELECT COALESCE(MAX(`id`), 0) FROM `log` WHERE `type` = 'checkpoint'");
        $this->steps     = array_filter($this->steps, fn(int $id) => $id > $checkpoint, ARRAY_FILTER_USE_KEY);
        $this->lastLogId = (int) Db::value('SELECT COALESCE(MAX(`id`), 0) FROM `log`');
        $this->last      = $now;
        $this->undoTo    = null;

        return $failures;
    }

    /** The step the last request began before it wrote anything else (a choice counts itself first: {@see capture()}). */
    private function stepBegun(): ?int
    {
        foreach (Db::rows("SELECT `id`, `type`, `table` FROM `log` WHERE `id` > {$this->lastLogId} ORDER BY `id` LIMIT 5") as $row) {
            if ($row['type'] === 'step') {
                return (int) $row['id'];
            }
            if ($row['type'] !== 'update' || $row['table'] !== 'global_variables') {
                return null;
            }
        }

        return null;
    }

    private static function capture(): array
    {
        $state = DbState::capture(self::SKIP_TABLES, self::SKIP_ROWS);
        foreach ($state['player'] as &$row) {
            $row = array_diff_key($row, array_flip(self::SKIP_PLAYER));
        }
        unset($row);
        // Engine::chooseNode() counts the choice before it opens the step, so an Undo keeps that count: it only
        // decides whether the turn asks to be confirmed
        unset($state['global_variables']['engineChoices']);

        return $state;
    }
}
