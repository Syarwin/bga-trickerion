<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game\Checks;

use Bga\Games\trickerionlegendsofillusion\Constants\States as S;
use Bga\Games\trickerionlegendsofillusion\Managers\Globals;
use Bga\Games\trickerionlegendsofillusion\Managers\Tricks;
use BgaTools\Harness\Db;

/**
 * Checks of what a step *did*, against the rulebook's own arithmetic. They
 * complement {@see Validate}, which only sees whether the table is
 * well-formed: a wrong payment, a wrong score or a wrong order leaves a
 * well-formed table, and only an independent recount catches it.
 *
 * Two kinds:
 * - **Step checks** ({@see onEnterState()}): the table is read when a GAME state
 *   is entered, before its `onEnteringState()` runs, and compared at the next
 *   transition, after the step and before anything else runs.
 *   - **W1** Pay Wages (End Turn), **S1** final scoring, **I1** Initiative Order.
 * - **Move checks** ({@see afterRequest()}): the table after a request against
 *   the table after the one before. Skipped after an Undo, which plays moves
 *   backwards.
 *   - **F1** Fame lost, **AD1** Advertise, **L1** Learn Trick, **PR1–PR3** Prepare.
 * - **E1** tie-break, at the end of the game.
 *
 * Each rule says where it comes from: `RB <line>` is a line of
 * doc/RULEBOOK-verbatim.md (text in doc/RULEBOOK.md). Only the standard and
 * beginners' games are played by the bot: rules for the Dark Alley are not
 * checked, and checks a Dark Alley card or Prophecy could break are skipped
 * on a Dark Alley table.
 *
 * Known, not fixed yet (doc/bugs.md), switched off below: C7 (tie-break),
 * C5 (2-player Advertise cost), D5 (beginners' setup prepares Stocks Escape).
 */
final class Rules
{
    /** TEMPORARY: off until doc/bugs.md C7 (tie-break) is fixed; set to true then. */
    private const CHECK_TIE_BREAK = false;

    /** TEMPORARY: off until doc/bugs.md C5 (2-player Initiative slots 1 and 3) is fixed; set to true then. */
    private const CHECK_TWO_PLAYER_ADVERTISE = false;

    /**
     * TEMPORARY: off until doc/bugs.md D5 is fixed; set to true then. The beginners' setup
     * (Magician::doBeginnersSetup) prepares every Trick it hands out, the Escape player's Stocks
     * Escape too, without its 2 Metal: PR2/PR3 fail on every beginners' table with an Escape Magician.
     */
    private const CHECK_BEGINNERS_SETUP_PREPARE = false;

    private const SPECIALISTS = ['manager', 'assistant', 'engineer'];

    /** @var list<string> found inside a request, reported after it */
    private array $failures = [];

    /** The step being checked: its state id and the table as it found it. */
    private ?array $step = null;

    /** The table after the last request. */
    private ?array $last = null;

    // ── Step checks ─────────────────────────────────────────────────────────

    /** {@see \BgaTools\Harness\Harness::$onEnterState}: inside the request. */
    public function onEnterState(int $stateId): void
    {
        if ($this->step !== null) {
            $this->failures = [...$this->failures, ...$this->checkStep($this->step['state'], $this->step['before'], self::snapshot())];
            $this->step = null;
        }
        if (in_array($stateId, [S::ST_END_TURN_PHASE, S::ST_END_GAME_SCORING, S::ST_TURN_PREPARATION], true)) {
            $this->step = ['state' => $stateId, 'before' => self::snapshot()];
        }
    }

    /** @return list<string> */
    private function checkStep(int $stateId, array $before, array $after): array
    {
        return match ($stateId) {
            S::ST_END_TURN_PHASE   => Globals::isDarkAlley() ? [] : self::wages($before, $after),
            S::ST_END_GAME_SCORING => Globals::isDarkAlley() ? [] : self::finalScoring($before, $after),
            S::ST_TURN_PREPARATION => $before['turn'] > 1 ? self::initiative($before, $after) : [],
            default                => [],
        };
    }

    /**
     * W1 (RB Pay Wages): 1 Coin per non-Idle Apprentice, except the one on the Assistant's extension,
     * 2 per non-Idle Specialist; whoever cannot pay loses 2 Fame per unpaid Coin, to a minimum of 0.
     * Non-Idle: placed on the board this turn. A character hired this turn has not worked (B1).
     *
     * @return list<string>
     */
    private static function wages(array $before, array $after): array
    {
        $failures = [];
        foreach ($before['players'] as $pId => $p) {
            $wage = 0;
            foreach ($before['characters'] as $c) {
                if ((int) $c['player_id'] !== $pId || !str_starts_with($c['character_location'], 'board-')) {
                    continue;
                }
                $wage += match (true) {
                    $c['character_type'] === 'apprentice' => $c['character_idle_location'] === 'idle-assistant-board' ? 0 : 1,
                    in_array($c['character_type'], self::SPECIALISTS, true) => 2,
                    default => 0,
                };
            }
            $paid   = min($p['coins'], $wage);
            $coins  = $p['coins'] - $paid;
            $fame   = max(0, $p['fame'] - 2 * ($wage - $paid));
            $now    = $after['players'][$pId];
            if ($now['coins'] !== $coins || $now['fame'] !== $fame) {
                $failures[] = "W1: player {$pId} owes {$wage} in wages with {$p['coins']} Coins and {$p['fame']} Fame: expected {$coins} Coins and {$fame} Fame, has {$now['coins']} and {$now['fame']}";
            }
        }

        return $failures;
    }

    /**
     * S1 (RB Game end): 1 Fame per Shard, 1 per 3 Coins, 2 per Apprentice, 3 per Specialist (without the
     * Dark Alley), each category at most 20. Shards and Coins are not spent by scoring.
     *
     * @return list<string>
     */
    private static function finalScoring(array $before, array $after): array
    {
        $failures = [];
        foreach ($before['players'] as $pId => $p) {
            $apprentices = 0;
            $specialists = 0;
            foreach ($before['characters'] as $c) {
                if ((int) $c['player_id'] !== $pId || $c['character_location'] === 'supply') {
                    continue;
                }
                $apprentices += $c['character_type'] === 'apprentice' ? 1 : 0;
                $specialists += in_array($c['character_type'], self::SPECIALISTS, true) ? 1 : 0;
            }
            $parts = [
                'shards'      => min(20, $p['shards']),
                'coins'       => min(20, intdiv($p['coins'], 3)),
                'apprentices' => min(20, 2 * $apprentices),
                'specialists' => min(20, 3 * $specialists),
            ];
            $expected = $p['fame'] + array_sum($parts);
            $now      = $after['players'][$pId];
            if ($now['fame'] !== $expected || $now['coins'] !== $p['coins'] || $now['shards'] !== $p['shards']) {
                $failures[] = "S1: player {$pId} scores from {$p['fame']} Fame with " . json_encode($parts) . ": expected {$expected} Fame, {$p['coins']} Coins, {$p['shards']} Shards; has {$now['fame']}, {$now['coins']}, {$now['shards']}";
            }
        }

        return $failures;
    }

    /**
     * I1 (RB Set Initiative Order): fewest Fame first; players who ended the turn on the same Fame swap
     * their order (the one who was ahead goes behind). Turn 1 has no Set Initiative Order.
     *
     * @return list<string>
     */
    private static function initiative(array $before, array $after): array
    {
        $order = array_keys($before['players']);
        usort($order, fn(int $a, int $b) => [$before['players'][$a]['fame'], -$before['players'][$a]['initiative']]
            <=> [$before['players'][$b]['fame'], -$before['players'][$b]['initiative']]);
        $expected = array_flip($order);
        $failures = [];
        foreach ($order as $pId) {
            if ($after['players'][$pId]['initiative'] !== $expected[$pId] + 1) {
                $failures[] = 'I1: from Fame/initiative ' . json_encode(array_map(fn(array $p) => [$p['fame'], $p['initiative']], $before['players']))
                    . ', initiatives should be ' . json_encode(array_map(fn(int $i) => $i + 1, $expected))
                    . ', are ' . json_encode(array_map(fn(array $p) => $p['initiative'], $after['players']));
                break;
            }
        }
        // G3 (RB End Turn: Return Characters, Remove Posters): a turn starts with every Character home, every Poster in hand
        foreach ($before['characters'] as $c) {
            if (str_starts_with($c['character_location'], 'board-')) {
                $failures[] = "G3: turn {$before['turn']} starts with character {$c['character_id']} on {$c['character_location']}";
            }
        }
        foreach ($before['posters'] as $pId => $where) {
            if ($where !== 'supply') {
                $failures[] = "G3: turn {$before['turn']} starts with player {$pId}'s poster on the {$where}";
            }
        }

        return $failures;
    }

    // ── Move checks ─────────────────────────────────────────────────────────

    /**
     * After a committed request, in a read: what the step checks found during it, then the move checks.
     *
     * @param list<int> $transitions the states the request entered
     * @return list<string>
     */
    public function afterRequest(string $label, array $transitions, int $stateId): array
    {
        $failures       = $this->failures;
        $this->failures = [];
        $now            = self::snapshot();
        if ($this->last !== null && !str_starts_with($label, 'actUndo') && !Globals::isDarkAlley()) {
            $prepare  = self::CHECK_BEGINNERS_SETUP_PREPARE || $label !== 'actChooseMagician' || !Globals::isBeginnersSetup();
            $failures = [...$failures, ...self::move($this->last, $now, $transitions, $prepare)];
        }
        if ($stateId === 99 && self::CHECK_TIE_BREAK) {
            $failures = [...$failures, ...self::tieBreak($now)];
        }
        $this->last = $now;

        return $failures;
    }

    /** @param list<int> $transitions @return list<string> */
    private static function move(array $before, array $after, array $transitions, bool $prepare): array
    {
        $failures = [];
        $endTurn  = in_array(S::ST_END_TURN_PHASE, $transitions, true);
        foreach ($after['players'] as $pId => $p) {
            $was = $before['players'][$pId];
            // F1 (RB, no Dark Alley): only unpaid wages take Fame away (Pay Wages, End Turn)
            if ($p['fame'] < $was['fame'] && !$endTurn) {
                $failures[] = "F1: player {$pId} lost Fame ({$was['fame']} → {$p['fame']}) outside End Turn";
            }
            // AD1 (RB Advertise): pay Coins equal to your Initiative slot, receive 2 Fame
            if ($before['posters'][$pId] === 'supply' && $after['posters'][$pId] === 'board'
                && (count($after['players']) > 2 || self::CHECK_TWO_PLAYER_ADVERTISE)) {
                if ($p['fame'] - $was['fame'] !== 2 || $was['coins'] - $p['coins'] !== $was['initiative']) {
                    $failures[] = "AD1: player {$pId} advertised from initiative {$was['initiative']}: Fame {$was['fame']} → {$p['fame']}, Coins {$was['coins']} → {$p['coins']}";
                }
            }
        }

        foreach ($after['tricks'] as $trickId => $t) {
            $pId   = (int) $t['player_id'];
            $trick = Tricks::get($trickId);
            if (!isset($before['tricks'][$trickId]) || (int) $before['tricks'][$trickId]['player_id'] !== $pId) {
                // L1 (RB Setup step 1 "leave all Level 3 Tricks in the box", Learn Trick): no Level 3 without the
                // Dark Alley; a Trick above your Fame costs the difference in Coins (C4: not offered yet)
                if ($trick->getLevel() === 3) {
                    $failures[] = "L1: player {$pId} learned Level 3 trick {$trickId} without the Dark Alley";
                }
                $short = $trick->getThreshold() - $before['players'][$pId]['fame'];
                if ($short > 0 && $before['players'][$pId]['coins'] - $after['players'][$pId]['coins'] < $short) {
                    $failures[] = "L1: player {$pId} learned trick {$trickId} (threshold {$trick->getThreshold()}) with {$before['players'][$pId]['fame']} Fame without paying {$short} Coins";
                }
            }

            $had = $before['prepared'][$trickId] ?? 0;
            $has = $after['prepared'][$trickId] ?? 0;
            if ($has <= $had || !$prepare) {
                continue;
            }
            // PR1 (RB Prepare): only a Trick with no Trick markers on the card itself
            if ($had > 0) {
                $failures[] = "PR1: player {$pId}'s trick {$trickId} was prepared again with {$had} markers on it ({$had} → {$has})";
                continue;
            }
            // PR2 (RB Prepare, VERY IMPORTANT): the player has the Trick's Components (a Manager pile counts one more)
            foreach ($trick->getComponentsNeeded() as $type => $n) {
                $held = $after['components'][$pId][$type] ?? 0;
                if ($held < $n) {
                    $failures[] = "PR2: player {$pId} prepared trick {$trickId} ({$trick->getType()}) with {$held} {$type}, needs {$n}";
                }
            }
            // PR3 (RB Prepare): as many markers as the slot's squares, +1 on the Engineer's slot, out of the
            // markers of its symbol still unused (4 per symbol)
            $slots    = $trick->getSlots() + ($t['trick_location'] === 'engineer-board' ? 1 : 0);
            $unused   = $before['unused']["{$pId}/{$t['trick_suit']}"] ?? 0;
            $expected = min($slots, $unused);
            if ($has !== $expected) {
                $failures[] = "PR3: player {$pId} prepared trick {$trickId} ({$trick->getType()}, {$t['trick_location']}, {$trick->getSlots()} squares) with {$unused} unused markers: got {$has}, expected {$expected}";
            }
        }

        return $failures;
    }

    /**
     * E1 (RB Game end): on a tie in Fame, whoever is ahead in the Initiative Order wins: BGA ranks by
     * `player_score_aux` after the score.
     *
     * @return list<string>
     */
    private static function tieBreak(array $now): array
    {
        $failures = [];
        foreach ($now['players'] as $a => $pa) {
            foreach ($now['players'] as $b => $pb) {
                if ($a < $b && $pa['fame'] === $pb['fame']
                    && ($pa['aux'] <=> $pb['aux']) !== ($pb['initiative'] <=> $pa['initiative'])) {
                    $failures[] = "E1: players {$a} and {$b} tie on {$pa['fame']} Fame; initiatives {$pa['initiative']}/{$pb['initiative']}, score_aux {$pa['aux']}/{$pb['aux']}";
                }
            }
        }

        return $failures;
    }

    // ── The table ───────────────────────────────────────────────────────────

    /** Plain SQL, so it reads the same inside a request and in a rolled-back read. */
    private static function snapshot(): array
    {
        $players = [];
        foreach (Db::rows('SELECT * FROM `player` ORDER BY `player_id`') as $row) {
            $players[(int) $row['player_id']] = [
                'fame'       => (int) $row['player_score'],
                'coins'      => (int) $row['player_coins'],
                'shards'     => (int) $row['player_shards'],
                'initiative' => (int) $row['player_initiative'],
                'aux'        => (int) $row['player_score_aux'],
            ];
        }
        $components = [];
        foreach (Db::rows('SELECT * FROM `component` WHERE `component_count` > 0') as $row) {
            $n = (int) $row['component_count'] + ($row['component_location'] === 'manager-board' ? 1 : 0);
            $components[(int) $row['player_id']][$row['component_type']] = ($components[(int) $row['player_id']][$row['component_type']] ?? 0) + $n;
        }
        $tricks = [];
        foreach (Db::rows("SELECT * FROM `trick` WHERE `trick_location` LIKE '%-board'") as $row) {
            $tricks[(int) $row['trick_id']] = $row;
        }
        $prepared = [];
        $unused   = [];
        foreach (Db::rows('SELECT * FROM `trick_marker`') as $m) {
            if ($m['trick_marker_location'] === 'prepared') {
                $prepared[(int) $m['trick_id']] = ($prepared[(int) $m['trick_id']] ?? 0) + 1;
            } elseif ($m['trick_marker_location'] === 'available') {
                $key          = "{$m['player_id']}/{$m['trick_marker_suit']}";
                $unused[$key] = ($unused[$key] ?? 0) + 1;
            }
        }
        $posters = [];
        foreach (Db::rows('SELECT `player_id`, `poster_location` FROM `poster`') as $row) {
            $posters[(int) $row['player_id']] = $row['poster_location'];
        }

        return [
            'turn'       => Globals::getCurrentTurn(),
            'players'    => $players,
            'characters' => Db::rows('SELECT * FROM `character`'),
            'components' => $components,
            'tricks'     => $tricks,
            'prepared'   => $prepared,
            'unused'     => $unused,
            'posters'    => $posters,
        ];
    }
}
