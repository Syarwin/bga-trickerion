<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game\Checks;

use Bga\Games\trickerionlegendsofillusion\Constants\States as S;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\Constants\States as E;
use Bga\Games\trickerionlegendsofillusion\Managers\Globals;
use Bga\Games\trickerionlegendsofillusion\Managers\Performances;
use Bga\Games\trickerionlegendsofillusion\Managers\Players;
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
 *   - **W1** Pay Wages (End Turn), **S1** final scoring, **I1** Initiative Order,
 *     **MR3** Orders Arrive.
 *   - **PF1, PF2** a Performance: read before the move, and at the first
 *     transition after it, as the wages may be paid in the same request.
 * - **Move checks** ({@see afterRequest()}): the table after a request against
 *   the table after the one before. Skipped after an Undo, which plays moves
 *   backwards.
 *   - **F1** Fame lost, **AD1** Advertise, **L1** Learn Trick, **PR1–PR3** Prepare.
 * - **Action checks** ({@see action()}): the same two tables, against the move
 *   that was sent ({@see onAct()}).
 *   - **AP2** Action Points, **D1–D4** the Downtown dice, **HI1** Hire,
 *     **BU1, BU2** Buy, **MR2** Market Row, **SU1** Set Up Trick, **RS1, RS2** Reschedule.
 *   - **LB1** Link bonuses, once the player has chosen all of them.
 * - **E1** tie-break, at the end of the game.
 *
 * Each rule says where it comes from: `RB <line>` is a line of
 * doc/RULEBOOK-verbatim.md (text in doc/RULEBOOK.md). Only the standard and
 * beginners' games are played by the bot: rules for the Dark Alley are not
 * checked, and checks a Dark Alley card or Prophecy could break are skipped
 * on a Dark Alley table.
 */
final class Rules
{
    private const SPECIALISTS = ['manager', 'assistant', 'engineer'];

    /** RB Actions: the Action Points of each. Prepare pays its Trick's cost when the Trick is chosen; Enhance gives one. */
    private const ACTION_COSTS = [
        'learn_trick' => 3, 'hire_character' => 3, 'take_coins' => 3, 'reroll_die' => 1, 'set_die' => 2,
        'buy' => 1, 'order' => 1, 'quick_order' => 2,
        'prepare' => 0, 'move_trick' => 1, 'move_components' => 1, 'move_apprentice' => 1,
        'set_up_trick' => 1, 'reschedule' => 1,
        'enhance_character' => -1,
    ];

    /** RB "Type of the Character". */
    private const BASE_POINTS = ['apprentice' => 1, 'assistant' => 2, 'engineer' => 2, 'manager' => 2, 'magician' => 3];

    /** RB 116: Basic 1, Advanced 2, Superior 3 Coins. */
    private const PRICES = [
        'wood' => 1, 'glass' => 1, 'metal' => 1, 'fabric' => 1,
        'rope' => 2, 'petroleum' => 2, 'saw' => 2, 'animal' => 2,
        'padlock' => 3, 'mirror' => 3, 'disguise' => 3, 'cog' => 3,
    ];

    private const DIE_X = 'not-available';

    /** The move being sent: {@see onAct()}. @var array{player: int, action: string, args: array}|null */
    private ?array $act = null;

    /** Link bonuses not all chosen yet: the players before the Set Up, and what they are owed. */
    private ?array $bonus = null;

    /** @var list<string> found inside a request, reported after it */
    private array $failures = [];

    /** The step being checked: its state id and the table as it found it. */
    private ?array $step = null;

    /** The table after the last request. */
    private ?array $last = null;

    /** Before a move is sent. */
    public function onAct(int $playerId, string $action, array $args): void
    {
        $this->act = ['player' => $playerId, 'action' => $action, 'args' => $args];
        if ($action === 'actSelectPerformance' && $this->last !== null) {
            $this->step = ['state' => S::ST_PERFORMANCE, 'before' => $this->last];
        }
    }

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
            S::ST_END_TURN_PHASE   => Globals::isDarkAlley() ? [] : [...self::wages($before, $after), ...self::ordersArrive($before, $after)],
            S::ST_PERFORMANCE      => Globals::isDarkAlley() ? [] : self::performance($before, $after, $this->act['player'], (int) $this->act['args']['performanceId']),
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
        $slots = count($order) === 2 ? [1, 3] : range(1, count($order)); // 2 players: slots 1 and 3
        $expected = array_combine($order, $slots);
        $failures = [];
        foreach ($order as $pId) {
            if ($after['players'][$pId]['initiative'] !== $expected[$pId]) {
                $failures[] = 'I1: from Fame/initiative ' . json_encode(array_map(fn(array $p) => [$p['fame'], $p['initiative']], $before['players']))
                    . ', initiatives should be ' . json_encode($expected)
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

    /**
     * PF1 (RB Perform): every marker on the card gives its owner the Trick's Yields, Fame and Coins 1 less with a
     * Character on Thursday, 1 more with one on Sunday, as the performer's when the owner has none in the Theater, at
     * least 0 each. The performer also gets 1 Fame per Link, 2 Fame for an Assistant, 3 Coins for a Manager and 1 Shard
     * for an Engineer in the Theater, and the card's bonus.
     * PF2: the card had a marker of the performer's, and its markers all go back to their owners' supply.
     *
     * @return list<string>
     */
    private static function performance(array $before, array $after, int $performer, int $performanceId): array
    {
        $markers = array_values(array_filter($before['markers'], fn(array $m) => $m['trick_marker_location'] === 'scheduled' && (int) $m['trick_marker_state'] === $performanceId));
        $card    = Performances::get($performanceId);
        $gains   = array_map(fn() => ['fame' => 0, 'coins' => 0, 'shards' => 0], $before['players']);

        $days        = [];
        $specialists = [];
        foreach ($before['characters'] as $c) {
            if (str_starts_with($c['character_location'], 'board-theater-')) {
                $days[(int) $c['player_id']] = explode('-', $c['character_location'])[2];
                if ((int) $c['player_id'] === $performer) {
                    $specialists[] = $c['character_type'];
                }
            }
        }
        foreach ($markers as $m) {
            $owner    = (int) $m['player_id'];
            $yields   = (array) Tricks::get((int) $m['trick_id'])->getYields();
            $modifier = match ($days[$owner] ?? $days[$performer] ?? null) {
                'thursday' => -1,
                'sunday'   => 1,
                default    => 0,
            };
            $gains[$owner]['fame']   += max(0, $yields['fame'] + $modifier);
            $gains[$owner]['coins']  += max(0, $yields['coins'] + $modifier);
            $gains[$owner]['shards'] += $yields['shards'];
        }
        $links = count(Links::all($card->getSlots(), $markers));
        $bonus = (array) $card->getBonus();
        $gains[$performer]['fame']   += $links + ($bonus['fame'] ?? 0) + (in_array('assistant', $specialists, true) ? 2 : 0);
        $gains[$performer]['coins']  += ($bonus['coins'] ?? 0) + (in_array('manager', $specialists, true) ? 3 : 0);
        $gains[$performer]['shards'] += ($bonus['shards'] ?? 0) + (in_array('engineer', $specialists, true) ? 1 : 0);

        $failures = [];
        foreach ($gains as $pId => $gain) {
            $got = self::gained($before, $after, $pId);
            if ($got !== $gain) {
                $failures[] = "PF1: player {$pId} got " . json_encode($got) . ', expected ' . json_encode($gain) . ", from {$card->getType()} [{$performanceId}] performed by {$performer} with "
                    . count($markers) . " markers, {$links} Links, " . json_encode($specialists) . ' in the Theater, days ' . json_encode($days);
            }
        }
        if (!in_array($performer, array_map(fn(array $m) => (int) $m['player_id'], $markers), true)) {
            $failures[] = "PF2: player {$performer} performed card {$performanceId} without a marker on it";
        }
        foreach ($markers as $m) {
            $now = $after['markers'][(int) $m['trick_marker_id']];
            if ($now['trick_marker_location'] !== 'available' || $now['trick_id'] !== null) {
                $failures[] = "PF2: marker {$m['trick_marker_id']} is {$now['trick_marker_location']} after card {$performanceId} was performed";
            }
        }

        return $failures;
    }

    /**
     * MR3 (RB Orders Arrive, Quick Order): each ordered Component takes the place of the one in its slot of the Buy
     * area; the Order area and the Quick Order slot are emptied.
     *
     * @return list<string>
     */
    private static function ordersArrive(array $before, array $after): array
    {
        $expected = ['buyArea' => array_replace($before['market']['buyArea'], $before['market']['orderArea']), 'orderArea' => [], 'quickOrder' => null];

        return $after['market'] == $expected ? [] : ['MR3: the Market Row was ' . json_encode($before['market']) . ', is ' . json_encode($after['market']) . ' after End Turn, expected ' . json_encode($expected)];
    }

    /** @return array{fame: int, coins: int, shards: int} */
    private static function gained(array $before, array $after, int $playerId): array
    {
        $gained = [];
        foreach (['fame', 'coins', 'shards'] as $what) {
            $gained[$what] = $after['players'][$playerId][$what] - $before['players'][$playerId][$what];
        }

        return $gained;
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
        if ($this->step !== null && $this->step['state'] === S::ST_PERFORMANCE) {
            // The move entered no state: what it did is all there is
            $failures   = [...$failures, ...$this->checkStep(S::ST_PERFORMANCE, $this->step['before'], $now)];
            $this->step = null;
        }
        if (str_starts_with($label, 'actUndo')) {
            $this->bonus = null;
        }
        if ($this->last !== null && !str_starts_with($label, 'actUndo') && !Globals::isDarkAlley()) {
            $failures = [...$failures, ...self::move($this->last, $now, $transitions)];
            if ($this->act !== null) {
                $failures = [...$failures, ...self::action($this->act, $this->last, $now, $transitions), ...$this->linkBonus($this->last, $now, $transitions, $stateId)];
            }
        }
        if ($stateId === 99) {
            $failures = [...$failures, ...self::tieBreak($now)];
        }
        $this->last = $now;
        $this->act  = null;

        return $failures;
    }

    /** @param list<int> $transitions @return list<string> */
    private static function move(array $before, array $after, array $transitions): array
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
            if ($before['posters'][$pId] === 'supply' && $after['posters'][$pId] === 'board') {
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
                // Dark Alley; a Trick above your Fame costs the difference in Coins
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
            if ($has <= $had) {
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

    // ── Action checks ───────────────────────────────────────────────────────

    /**
     * @param array{player: int, action: string, args: array} $act
     * @param list<int> $transitions
     * @return list<string>
     */
    private static function action(array $act, array $before, array $after, array $transitions): array
    {
        ['player' => $pId, 'action' => $action, 'args' => $args] = $act;

        return [
            ...self::actionPoints($action, $args, $before, $after),
            ...(in_array(S::ST_TURN_PREPARATION, $transitions, true) ? [] : self::dice($pId, $action, $args, $before, $after, $transitions)),
            ...(in_array(S::ST_END_TURN_PHASE, $transitions, true) ? [] : self::market($action, $args, $before, $after)),
            ...match ($action) {
                'actBuyComponents'   => self::buy($pId, $args, $before, $after),
                'actHireCharacter'   => self::hire($pId, $args, $before, $after),
                'actSetupTrick'      => self::setUp($pId, $args, $before, $after),
                'actRescheduleTrick' => self::reschedule($pId, $args, $before, $after),
                default              => [],
            },
        ];
    }

    /**
     * AP2 (RB "The Action Point system", Actions): a placed Character gets its type's points and the slot's
     * modifier; every Action costs what is printed, Bargain 1 per Coin, Prepare what the Trick says; Enhance gives 1
     * for a Shard. Nothing else changes them.
     *
     * @return list<string>
     */
    private static function actionPoints(string $action, array $args, array $before, array $after): array
    {
        $expected = $before['points'];
        $what     = $action;
        if ($action === 'actPlace' && !str_ends_with($args['locationId'], '-magician')) {
            $type     = array_column($before['characters'], 'character_type', 'character_id')[$args['characterId']];
            $expected = max(0, self::BASE_POINTS[$type] + self::slotModifier($args['locationId']));
            $what     = "{$type} on {$args['locationId']}";
        } elseif ($action === 'actPlayAction') {
            if (!isset(self::ACTION_COSTS[$args['actionId']])) {
                return ["AP2: no cost is known for {$args['actionId']}"];
            }
            $expected -= self::ACTION_COSTS[$args['actionId']];
            $what      = $args['actionId'];
        } elseif ($action === 'actPrepareTrick') {
            $expected -= Tricks::get((int) $args['trickId'])->getPreparationCost();
        } elseif ($action === 'actBuyComponents') {
            $expected -= (int) $args['bargain'];
        }

        return $after['points'] === $expected ? [] : ["AP2: {$what}: {$before['points']} → {$after['points']} Action Points, expected {$expected}"];
    }

    /** The modifier printed under a Character slot (doc/bugs.md D4: read from the rulebook's pictures). */
    private static function slotModifier(string $location): int
    {
        return match (true) {
            preg_match('/^board-(downtown|market-row)-(\d)$/', $location, $m) === 1 => [1 => 2, 2 => 1, 3 => 1, 4 => 0][(int) $m[2]],
            str_starts_with($location, 'board-theater-thursday-') => 1,
            str_starts_with($location, 'board-theater-sunday-')   => -1,
            default                                               => 0,
        };
    }

    /**
     * The Downtown dice (RB Downtown): D1 Take Coins gives a die's Coins and turns it to X; D2 Learn Trick and Hire
     * Character turn one die to X, one showing what was taken unless it is the Magician's favourite category (with two
     * to choose from, the player picks one next); D3 Reroll and Set change only their die; D4 nothing else changes one.
     *
     * @param list<int> $transitions
     * @return list<string>
     */
    private static function dice(int $pId, string $action, array $args, array $before, array $after, array $transitions): array
    {
        $changed = [];
        foreach ($before['dice'] as $type => $faces) {
            foreach ($faces as $id => $face) {
                if ((string) $face !== (string) $after['dice'][$type][$id]) {
                    $changed[] = ['type' => $type, 'id' => $id, 'from' => (string) $face, 'to' => (string) $after['dice'][$type][$id]];
                }
            }
        }
        $shown = json_encode($args) . ', dice ' . json_encode($before['dice']) . ' → ' . json_encode($after['dice']);
        $toX   = count($changed) === 1 && $changed[0]['to'] === self::DIE_X ? $changed[0] : null;

        if ($action === 'actTakeCoins') {
            $coins = $after['players'][$pId]['coins'] - $before['players'][$pId]['coins'];

            return $toX !== null && $toX['type'] === 'money' && $toX['from'] === (string) $args['coins'] && $coins === (int) $args['coins']
                ? [] : ["D1: player {$pId} got {$coins} Coins with {$shown}"];
        }
        if (in_array($action, ['actLearnTrick', 'actHireCharacter'], true) && str_starts_with((string) $before['location'], 'board-downtown-')) {
            if (in_array(S::ST_MAKE_DIE_UNAVAILABLE, $transitions, true)) {
                return $changed === [] ? [] : ["D2: a die changed before the player chose it: {$shown}"];
            }
            $learn = $action === 'actLearnTrick';
            $face  = $learn ? Tricks::get((int) $args['trickId'])->getCategory() : $args['characterType'];
            $free  = $learn && Players::get($pId)->getMagician()->getFavoriteTrickCategory() === $face;

            return $toX !== null && $toX['type'] === ($learn ? 'trick' : 'character') && ($free || in_array($toX['from'], [$face, 'any'], true))
                ? [] : ["D2: {$action} of {$face}: {$shown}"];
        }
        if ($action === 'actMakeDieUnavailable') {
            return $toX !== null && $toX['from'] === (string) $args['dieFace'] ? [] : ["D2: the chosen die did not turn to X: {$shown}"];
        }
        if (in_array($action, ['actRerollDie', 'actSetDie'], true)) {
            $others = array_filter($changed, fn(array $d) => $d['type'] !== $args['dieType'] || $d['id'] !== (int) $args['dieId']);
            $isSet  = $action === 'actRerollDie' || (string) $after['dice'][$args['dieType']][(int) $args['dieId']] === (string) $args['dieFace'];

            return $others === [] && $isSet ? [] : ["D3: {$action} {$shown}"];
        }

        return $changed === [] ? [] : ["D4: {$action} changed a die: {$shown}"];
    }

    /** MR2 (RB Order, Quick Order): they fill their slot, and nothing else changes the Market Row before End Turn. @return list<string> */
    private static function market(string $action, array $args, array $before, array $after): array
    {
        $expected = $before['market'];
        if ($action === 'actOrderComponents') {
            $expected['orderArea'][(int) $args['slotId']] = $args['componentType'];
        } elseif ($action === 'actQuickOrderComponents') {
            $expected['quickOrder'] = $args['componentType'];
        }

        return $after['market'] == $expected ? [] : ["MR2: {$action} " . json_encode($args) . ' made the Market Row ' . json_encode($after['market']) . ', expected ' . json_encode($expected)];
    }

    /**
     * BU1 (RB Buy): only a Component in stock, the Buy area or the Quick Order slot. BU2 (RB Buy, Quick Order,
     * Bargain): each costs 1/2/3 Coins, 1 more on the Quick Order slot, less 1 per Bargain point, at least 1 in all.
     *
     * @return list<string>
     */
    private static function buy(int $pId, array $args, array $before, array $after): array
    {
        $type     = $args['component'];
        $count    = (int) $args['count'];
        $quick    = $before['market']['quickOrder'] === $type;
        $failures = [];
        if (!$quick && !in_array($type, $before['market']['buyArea'], true)) {
            $failures[] = "BU1: player {$pId} bought {$type}, on sale: " . json_encode($before['market']);
        }
        $price = (self::PRICES[$type] + ($quick ? 1 : 0)) * $count - (int) $args['bargain'];
        $paid  = $before['players'][$pId]['coins'] - $after['players'][$pId]['coins'];
        $was   = $before['piles'][$pId][$type]['count'] ?? 0;
        $now   = $after['piles'][$pId][$type] ?? ['count' => 0, 'location' => null];
        if ($paid !== $price || $price < 1 || $now['count'] - $was !== $count || $now['location'] !== $args['locationId']) {
            $failures[] = "BU2: player {$pId} bought " . json_encode($args) . " for {$paid} Coins, expected {$price}: {$was} → {$now['count']} at {$now['location']}";
        }

        return $failures;
    }

    /** HI1 (RB Hire Character): at the Downtown, one Character of that type goes from the supply to the Inn. @return list<string> */
    private static function hire(int $pId, array $args, array $before, array $after): array
    {
        if (!str_starts_with((string) $before['location'], 'board-downtown-')) {
            return [];
        }
        $was   = array_column($before['characters'], 'character_location', 'character_id');
        $moved = [];
        foreach ($after['characters'] as $c) {
            if ($c['character_location'] !== $was[$c['character_id']]) {
                $moved[] = [(int) $c['player_id'], $c['character_type'], $was[$c['character_id']], $c['character_location']];
            }
        }

        return $moved === [[$pId, $args['characterType'], 'supply', 'incoming']] ? [] : ["HI1: player {$pId} hired {$args['characterType']}: moved " . json_encode($moved)];
    }

    /** SU1 (RB Set Up Trick): one marker goes from the player's Trick to the chosen slot, turned as chosen. @return list<string> */
    private static function setUp(int $pId, array $args, array $before, array $after): array
    {
        $moved = self::movedMarkers($before, $after);
        $m     = count($moved) === 1 ? $moved[0] : null;
        $ok    = $m !== null && $m['was']['trick_marker_location'] === 'prepared' && (int) $m['was']['trick_id'] === (int) $args['trickId'] && self::isPlacedAs($m['now'], $pId, $args);

        return $ok ? [] : ["SU1: player {$pId} set up " . json_encode($args) . ': moved ' . json_encode($moved)];
    }

    /** RS1 (RB Reschedule): only the chosen marker moves, to the chosen slot; RS2: no Link bonus. @return list<string> */
    private static function reschedule(int $pId, array $args, array $before, array $after): array
    {
        $moved    = self::movedMarkers($before, $after);
        $m        = count($moved) === 1 ? $moved[0] : null;
        $failures = [];
        if ($m === null || (int) $m['now']['trick_marker_id'] !== (int) $args['trickMarkerId'] || $m['was']['trick_marker_location'] !== 'scheduled' || !self::isPlacedAs($m['now'], $pId, $args)) {
            $failures[] = "RS1: player {$pId} rescheduled " . json_encode($args) . ': moved ' . json_encode($moved);
        }
        foreach (array_keys($before['players']) as $player) {
            $got = self::gained($before, $after, $player);
            if (array_filter($got) !== []) {
                $failures[] = "RS2: player {$player} got " . json_encode($got) . ' from a Reschedule';
            }
        }

        return $failures;
    }

    /** @return list<array{was: array, now: array}> the markers whose row changed */
    private static function movedMarkers(array $before, array $after): array
    {
        $moved = [];
        foreach ($after['markers'] as $id => $row) {
            if ($row !== $before['markers'][$id]) {
                $moved[] = ['was' => $before['markers'][$id], 'now' => $row];
            }
        }

        return $moved;
    }

    /** Is the player's marker in the slot the move named, its Trick's category on the corner it named, in a Link circle? */
    private static function isPlacedAs(array $marker, int $pId, array $args): bool
    {
        return (int) $marker['player_id'] === $pId
            && $marker['trick_marker_location'] === 'scheduled'
            && (int) $marker['trick_marker_state'] === (int) $args['performanceId']
            && $marker['performance_slot_id'] === $args['slotId']
            && Links::corner($marker['trick_marker_top_trick_category'], $args['direction']) === Tricks::get((int) $marker['trick_id'])->getCategory()
            && Links::hasCircle(Performances::get((int) $args['performanceId'])->getSlots(), $args['slotId'], $args['direction']);
    }

    /**
     * LB1 (RB "Bonus for Linking Tricks"): for each Link the new marker makes, its player gets Fame or Coins equal to
     * the Trick's Level, and with a Shard in the circle each player with a marker in the Link gets 1 (one in all when
     * both are theirs). The Fame or Coins are chosen in later moves: compared once no choice is left, and
     * dropped after an Undo.
     *
     * @param list<int> $transitions
     * @return list<string>
     */
    private function linkBonus(array $before, array $after, array $transitions, int $stateId): array
    {
        ['player' => $pId, 'action' => $action, 'args' => $args] = $this->act;
        if ($action === 'actSetupTrick') {
            $performanceId = (int) $args['performanceId'];
            $markers       = array_values(array_filter($after['markers'], fn(array $m) => $m['trick_marker_location'] === 'scheduled' && (int) $m['trick_marker_state'] === $performanceId));
            $level         = Tricks::get((int) $args['trickId'])->getLevel();
            $owed          = array_map(fn() => ['fameOrCoins' => 0, 'shards' => 0], $before['players']);
            foreach (Links::all(Performances::get($performanceId)->getSlots(), $markers) as $link) {
                if (!in_array($args['slotId'], array_column($link['markers'], 'performance_slot_id'), true)) {
                    continue;
                }
                $owed[$pId]['fameOrCoins'] += $level;
                foreach ($link['shard'] ? array_unique(array_column($link['markers'], 'player_id')) : [] as $owner) {
                    $owed[(int) $owner]['shards']++;
                }
            }
            $this->bonus = ['before' => $before, 'owed' => $owed, 'args' => $args];
        }
        if ($this->bonus === null) {
            return [];
        }
        if (array_intersect([S::ST_PLACE_CHARACTER, S::ST_PERFORMANCE_PHASE], $transitions) !== []) {
            $this->bonus = null;

            return [];
        }
        if (!in_array($stateId, [S::ST_PLAY_LOCATION_ACTIONS, E::ST_CONFIRM_TURN], true)) {
            return [];
        }
        ['before' => $start, 'owed' => $owed, 'args' => $setUp] = $this->bonus;
        $this->bonus = null;
        $failures    = [];
        foreach ($owed as $player => $due) {
            $gained = self::gained($start, $after, $player);
            $got    = ['fameOrCoins' => $gained['fame'] + $gained['coins'], 'shards' => $gained['shards']];
            if ($got !== $due) {
                $failures[] = "LB1: player {$player} got " . json_encode($got) . ' in Link bonuses, expected ' . json_encode($due) . ', for ' . json_encode($setUp);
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
        $piles      = [];
        foreach (Db::rows('SELECT * FROM `component` WHERE `component_count` > 0') as $row) {
            $piles[(int) $row['player_id']][$row['component_type']] = ['count' => (int) $row['component_count'], 'location' => $row['component_location']];
            $n = (int) $row['component_count'] + ($row['component_location'] === 'manager-board' ? 1 : 0);
            $components[(int) $row['player_id']][$row['component_type']] = ($components[(int) $row['player_id']][$row['component_type']] ?? 0) + $n;
        }
        $tricks = [];
        foreach (Db::rows("SELECT * FROM `trick` WHERE `trick_location` LIKE '%-board'") as $row) {
            $tricks[(int) $row['trick_id']] = $row;
        }
        $prepared = [];
        $unused   = [];
        $markers  = [];
        foreach (Db::rows('SELECT * FROM `trick_marker`') as $m) {
            $markers[(int) $m['trick_marker_id']] = $m;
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

        $placed = Globals::getLocationActions();

        return [
            'turn'       => Globals::getCurrentTurn(),
            'location'   => $placed['locationId'] ?? null,
            'points'     => (int) ($placed['remainingActionPoints'] ?? 0),
            'dice'       => Globals::getDice(),
            'market'     => Globals::getMarketRow(),
            'players'    => $players,
            'characters' => Db::rows('SELECT * FROM `character`'),
            'components' => $components,
            'piles'      => $piles,
            'markers'    => $markers,
            'tricks'     => $tricks,
            'prepared'   => $prepared,
            'unused'     => $unused,
            'posters'    => $posters,
        ];
    }
}
