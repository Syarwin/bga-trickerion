<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game;

use Bga\Games\trickerionlegendsofillusion\Constants\States as S;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\Constants\States as E;

/**
 * Picks one random move the client could send, from what the state's args
 * offer (as src/ts/states/*.ts and src/ts/framework/ build their buttons and
 * click targets), with its own seeded generator: the game's `bga_rand()`
 * keeps the one the Harness seeds, so a seed replays the same game. Seeded
 * apart from the game's ({@see BOT_SEED_MIX}): two Mersenne Twisters on one
 * seed draw the same numbers, and the bot's choices would echo the dice.
 *
 * Before the state's own move, each with its own chance: Undo last step,
 * an Anytime action (discard components / a trick), and Skip on an optional
 * action. Then one of the state's moves, at random.
 *
 * Where the client offers a click the server refuses for a reason the player
 * can see (Advertise without the coins), the bot does not click it: such a
 * refusal is a message, not a bug.
 *
 * Not played: RerollDie's Cancel (`actPass`, which no state has), and
 * StartAssignment's `actChangeAssignment` by a player already done.
 *
 * A state offering nothing but Undo is a dead end: the bot undoes to its
 * earliest step and plays on ({@see deadEnd()}).
 */
final class RandomPlayer
{
    private \Random\Randomizer $random;

    /** XOR keeps every one of the 2³² seeds apart. */
    private const BOT_SEED_MIX = 0x9E3779B9;

    /** Undo is kept rare: it plays back what the game just did. */
    private const UNDO_CHANCE = 0.03;

    /**
     * TEMPORARY (doc/bugs.md B10): a 5th Trick crashes the game (no symbol left), so the bot
     * never learns one while it holds 4. Remove with the checks using it once B10 is fixed.
     */
    private const MAX_TRICKS = 4;

    /** Anytime discards throw things away: rare. */
    private const ANYTIME_CHANCE = 0.02;

    private const SKIP_OPTIONAL_CHANCE = 0.15;

    /** Leave idle instead of placing a character. */
    private const LEAVE_IDLE_CHANCE = 0.1;

    /** Assign characters: Done before every character has a card. */
    private const DONE_EARLY_CHANCE = 0.05;

    public function __construct(int $seed)
    {
        $this->random = new \Random\Randomizer(new \Random\Engine\Mt19937(($seed ^ self::BOT_SEED_MIX) & 0xFFFFFFFF));
    }

    /** One of the active players, at random. @param list<int> $active */
    public function anyOf(array $active): int
    {
        return $this->pick($active);
    }

    /**
     * The next move by `$playerId`.
     *
     * @param int   $stateId the player's private state in a multiactive one, else the main state
     * @param array $args    that state's args as `$playerId` gets them
     * @param array $datas   `getAllDatas()` for `$playerId`
     * @return array{player: int, action: string, args: array<string, mixed>}
     */
    public function move(int $stateId, int $playerId, array $args, array $datas): array
    {
        $steps = $args['previousSteps'] ?? [];
        if ($steps !== [] && $this->chance(self::UNDO_CHANCE)) {
            return ['player' => $playerId, 'action' => 'actUndoToStep', 'args' => ['stepId' => max($steps)]];
        }
        if (($args['anytimeActions'] ?? []) !== [] && $this->chance(self::ANYTIME_CHANCE)) {
            return ['player' => $playerId, 'action' => 'actAnytimeAction', 'args' => ['actionId' => $this->pick($args['anytimeActions'])['id']]];
        }
        if (($args['optionalAction'] ?? false) && $this->chance(self::SKIP_OPTIONAL_CHANCE)) {
            return ['player' => $playerId, 'action' => 'actPassOptionalAction', 'args' => []];
        }

        return ['player' => $playerId] + $this->mainMove($stateId, $playerId, $args, $datas);
    }

    /** @return array{action: string, args: array<string, mixed>} */
    private function mainMove(int $stateId, int $playerId, array $args, array $datas): array
    {
        return match ($stateId) {
            S::ST_CHOOSE_MAGICIAN         => $this->one('actChooseMagician', 'magicianId', array_column($args['availableMagicians'], 'id'), $args),
            S::ST_PICK_COMPONENTS         => $this->pickComponents($playerId, $args, $datas),
            S::ST_LEARN_TRICK             => $this->tricksHeld($playerId, $datas) >= self::MAX_TRICKS
                                                ? $this->skipOrDeadEnd('Learn a 5th trick (B10, avoided)', $args)
                                                : $this->one('actLearnTrick', 'trickId', array_column($args['availableTricks'], 'id'), $args),
            S::ST_HIRE_CHARACTER          => $this->one('actHireCharacter', 'characterType', $args['availableCharacterTypes'], $args),
            S::ST_PREPARE_TRICK           => $this->one('actPrepareTrick', 'trickId', array_column($args['availableTricks'], 'id'), $args),
            S::ST_DRAW_ASSIGNMENT_CARDS   => $this->drawAssignmentCards($args),
            S::ST_MAKE_DIE_UNAVAILABLE    => $this->one('actMakeDieUnavailable', 'dieFace', array_map('strval', $args['availableDice']), $args),
            S::ST_TAKE_COINS              => $this->one('actTakeCoins', 'coins', $args['availableCoins'], $args),
            S::ST_REROLL_DIE              => $this->rerollDie($args),
            S::ST_SET_DIE                 => $this->setDie($args),
            S::ST_BUY_COMPONENTS          => $this->buyComponents($args),
            S::ST_ORDER_COMPONENT         => $this->orderComponent($args),
            S::ST_QUICK_ORDER_COMPONENT   => $this->one('actQuickOrderComponents', 'componentType', $args['availableComponents'], $args),
            S::ST_MOVE_COMPONENTS         => $this->moveComponents($args),
            S::ST_MOVE_TRICK              => $this->one('actMoveTrick', 'trickId', array_column($args['availableTricks'], 'id'), $args),
            S::ST_MOVE_APPRENTICE         => $this->one('actMoveApprentice', 'apprenticeId', array_column($args['availableApprentices'], 'id'), $args),
            S::ST_SETUP_TRICK             => $this->setupTrick($args),
            S::ST_RESCHEDULE              => $this->reschedule($args),
            S::ST_ADVERTISE               => ($datas['players'][$playerId]['coins'] ?? PHP_INT_MAX) >= $args['cost']
                                                ? ['action' => 'actAdvertise', 'args' => []]
                                                : $this->skipOrDeadEnd('Advertise without the coins', $args),
            S::ST_PLACE_CHARACTER         => $this->placeCharacter($args),
            S::ST_PLAY_LOCATION_ACTIONS   => $this->one('actPlayAction', 'actionId', $this->locationActions($playerId, $args, $datas), $args),
            S::ST_PERFORMANCE             => $this->one('actSelectPerformance', 'performanceId', array_column($args['availablePerformances'], 'id'), $args),
            S::ST_DISCARD_COMPONENT       => $this->one('actDiscardComponent', 'componentId', array_column($args['availableComponents'], 'id'), $args),
            S::ST_DISCARD_TRICK           => $this->one('actDiscardTrick', 'trickId', array_column($args['availableTricks'], 'id'), $args),
            S::ST_ASSIGN_CHARACTERS       => $this->assignCharacters($args),
            E::ST_RESOLVE_CHOICE          => $this->choose($args),
            E::ST_CONFIRM_TURN,
            E::ST_CONFIRM_PARTIAL_TURN    => ['action' => 'actConfirmTurn', 'args' => []],
            E::ST_DUMMY_END               => ['action' => 'actEnd', 'args' => []],
            default                       => throw new \LogicException("The bot has no move for state {$stateId}"),
        };
    }

    // ── Moves ────────────────────────────────────────────────────────────────

    /**
     * One of `$values` as the action's only argument; when there is none,
     * Skip on an optional action, else a dead end.
     */
    private function one(string $action, string $param, array $values, array $args): array
    {
        if ($values === []) {
            return $this->skipOrDeadEnd("{$action} with nothing to choose", $args);
        }

        return ['action' => $action, 'args' => [$param => $this->pick($values)]];
    }

    /** A component within the budget; Done once something is picked (the client shows it then), sometimes or when nothing fits. */
    private function pickComponents(int $playerId, array $args, array $datas): array
    {
        // TEMPORARY (doc/bugs.md B9, setup path): a type the player already has a pile of joins that
        // pile, whichever board it was picked for, and nothing checks the limit of 3. Not picked until
        // B9 is fixed; then use $args['availableComponents'] again
        $held      = array_column(array_filter($datas['components']['player'][$playerId] ?? [], fn(array $c) => (int) $c['count'] > 0), 'type');
        $available = array_values(array_diff($args['availableComponents'], $held));
        $canStop   = $args['remainingValue'] < $args['totalValue'];
        if ($available === [] || ($canStop && $this->chance(0.2))) {
            return $canStop ? ['action' => 'actDone', 'args' => []] : $this->skipOrDeadEnd('Pick components with nothing affordable', $args);
        }

        return ['action' => 'actPickComponent', 'args' => ['component' => $this->pick($available)]];
    }

    /** Draw from a deck while the AP last, or (once cards are drawn) discard some of them and keep the rest. */
    private function drawAssignmentCards(array $args): array
    {
        $moves = [];
        if ($args['canDraw']) {
            foreach ($args['availableLocations'] as $location) {
                $moves[] = ['action' => 'actDrawAssignmentCards', 'args' => ['deckLocationId' => $location]];
            }
        }
        if ($args['drawnCards'] !== []) {
            // Half of each deck's draw, as the rules and the server want (keep one of every two).
            // The client lets any selection through and the server refuses it: finding, not played
            $byDeck = [];
            foreach ($args['drawnCards'] as $card) {
                $byDeck[self::boardLocation($card['type'])][] = $card['id'];
            }
            $ids = [];
            foreach ($byDeck as $deck) {
                array_push($ids, ...array_slice($this->shuffle($deck), 0, intdiv(count($deck), 2)));
            }
            $moves[] = ['action' => 'actDiscardCards', 'args' => ['cardIds' => $ids]];
        }

        return $moves === [] ? $this->skipOrDeadEnd('Draw assignment cards with no draw and nothing drawn', $args) : $this->pick($moves);
    }

    /** Any die of the board (the client makes every die slot clickable). */
    private function rerollDie(array $args): array
    {
        $dice = [];
        foreach ($args['availableDice'] as $type => $faces) {
            foreach (array_keys($faces) as $id) {
                $dice[] = ['dieType' => $type, 'dieId' => $id];
            }
        }

        return $dice === [] ? $this->skipOrDeadEnd('Reroll a die with no die', $args) : ['action' => 'actRerollDie', 'args' => $this->pick($dice)];
    }

    /** A die and one of its faces, as SetDie.ts's buttons. */
    private function setDie(array $args): array
    {
        $moves = [];
        foreach ($args['availableDice'] as $type => $faces) {
            foreach (array_keys($faces) as $id) {
                foreach (array_unique(array_map('strval', $args['availableFaces'][$type][$id] ?? [])) as $face) {
                    $moves[] = ['dieType' => $type, 'dieId' => $id, 'dieFace' => $face];
                }
            }
        }

        return $moves === [] ? $this->skipOrDeadEnd('Set a die with no face', $args) : ['action' => 'actSetDie', 'args' => $this->pick($moves)];
    }

    /**
     * As BuyComponents.ts, but only what the server takes: a component, a
     * location, a count up to `max` (the client offers up to `maxWithBargain`,
     * and the server refuses anything past `max`), and a bargain from 0 to
     * min(AP, total cost - 1) (the client offers up to the full cost; the
     * rules: "You may never decrease the total price to 0").
     */
    private function buyComponents(array $args): array
    {
        $options = [];
        foreach ($args['availableComponents'] as $component => $locations) {
            foreach ($locations as $locationId => $loc) {
                if ((int) $loc['max'] >= 1) {
                    $options[] = [$component, (string) $locationId, $loc];
                }
            }
        }
        if ($options === []) {
            return $this->skipOrDeadEnd('Buy components with nothing to buy', $args);
        }
        [$component, $locationId, $loc] = $this->pick($options);
        $count   = $this->random->getInt(1, (int) $loc['max']);
        $total   = (int) $loc['effectiveCost'] * $count;
        $bargain = $this->random->getInt(0, max(0, min((int) $args['remainingActionPoints'], $total - 1)));

        return ['action' => 'actBuyComponents', 'args' => ['component' => $component, 'locationId' => $locationId, 'count' => $count, 'bargain' => $bargain]];
    }

    private function orderComponent(array $args): array
    {
        if ($args['availableComponents'] === [] || $args['availableOrderSlots'] === []) {
            return $this->skipOrDeadEnd('Order a component with no component or slot', $args);
        }

        return ['action' => 'actOrderComponents', 'args' => [
            'componentType' => $this->pick($args['availableComponents']),
            'slotId'        => $this->pick($args['availableOrderSlots']),
        ]];
    }

    /** A component to the manager board; one there replaced once both slots are taken. */
    private function moveComponents(array $args): array
    {
        // TEMPORARY (doc/bugs.md B9): the game offers a pile of 3, which becomes 4 on the Manager's
        // board (Validate K3). Not moved until B9 is fixed; then use $args['availableComponents'] again
        $piles = array_values(array_filter($args['availableComponents'], fn(array $c) => (int) $c['count'] <= 2));
        if ($piles === []) {
            return $this->skipOrDeadEnd('Move components with none to move', $args);
        }
        $move = ['componentId' => $this->pick($piles)['id']];
        if (count($args['usedSlots']) >= 2) {
            $move['toReplaceComponentId'] = $this->pick($args['usedSlots'])['id'];
        }

        return ['action' => 'actMoveComponent', 'args' => $move];
    }

    /** A trick, a performance that takes it, one of its free slots and a direction of that slot. */
    private function setupTrick(array $args): array
    {
        $moves = [];
        foreach ($args['availablePerformances'] as $perf) {
            $data = $args['possibleTricksAndSlots'][$perf['id']] ?? null;
            if ($data === null) {
                continue;
            }
            foreach ($data['possibleTricks'] as $trick) {
                foreach ($data['possibleSlots'] as $slotId => $slot) {
                    foreach ($slot['links'] ?? [] as $link) {
                        $moves[] = ['trickId' => $trick['id'], 'performanceId' => $perf['id'], 'slotId' => (string) $slotId, 'direction' => $link['direction']];
                    }
                }
            }
        }

        return $moves === [] ? $this->skipOrDeadEnd('Set up a trick with nowhere to put it', $args) : ['action' => 'actSetupTrick', 'args' => $this->pick($moves)];
    }

    private function reschedule(array $args): array
    {
        $moves = [];
        foreach ($args['availableTrickMarkers'] as $marker) {
            foreach ($args['possiblePerformances'][$marker['id']] ?? [] as $performanceId => $data) {
                foreach ($data['possibleSlots'] as $slotId => $slot) {
                    foreach ($slot['links'] ?? [] as $link) {
                        $moves[] = ['trickMarkerId' => $marker['id'], 'performanceId' => $performanceId, 'slotId' => (string) $slotId, 'direction' => $link['direction']];
                    }
                }
            }
        }

        return $moves === [] ? $this->skipOrDeadEnd('Reschedule with nowhere to move a marker', $args) : ['action' => 'actRescheduleTrick', 'args' => $this->pick($moves)];
    }

    /** A character to one of its possible locations, or left idle. */
    private function placeCharacter(array $args): array
    {
        $entries = $args['availableAssignments'];
        if ($entries === []) {
            return $this->skipOrDeadEnd('Place a character with none to place', $args);
        }
        $entry = $this->pick($entries);
        if ($entry['possibleLocations'] === [] || $this->chance(self::LEAVE_IDLE_CHANCE)) {
            return ['action' => 'actLeaveIdle', 'args' => ['characterId' => $entry['character']['id']]];
        }

        return ['action' => 'actPlace', 'args' => ['characterId' => $entry['character']['id'], 'locationId' => $this->pick($entry['possibleLocations'])]];
    }

    /**
     * A card from the hand onto a free character; Done once no pair is left
     * (or now and then before); rarely one card taken back, or Reset.
     */
    private function assignCharacters(array $args): array
    {
        $pending = $args['pendingAssignments'] ?? [];
        if ($pending !== [] && $this->chance(0.03)) {
            return $this->chance(0.5)
                ? ['action' => 'actReset', 'args' => []]
                : ['action' => 'actUnassignCharacter', 'args' => ['assignmentId' => $this->pick($pending)['assignmentId']]];
        }
        $pendingCards = array_column($pending, 'assignmentId');
        $cards        = array_values(array_filter(array_column($args['availableAssignments'], 'id'), fn($id) => !in_array($id, $pendingCards)));
        $characters   = array_column($args['availableCharacters'], 'id');
        if ($cards === [] || $characters === [] || $this->chance(self::DONE_EARLY_CHANCE)) {
            return ['action' => 'actDone', 'args' => []];
        }

        return ['action' => 'actAssignCharacter', 'args' => ['assignmentId' => $this->pick($cards), 'characterId' => $this->pick($characters)]];
    }

    /** A live branch, as ResolveChoice.ts's buttons send it. */
    private function choose(array $args): array
    {
        $choices = $args['choices'] ?? [];
        if ($choices === []) {
            return $this->deadEnd('a mandatory choice with no doable branch', $args);
        }

        return ['action' => 'actChooseAction', 'args' => ['choiceId' => $this->pick(array_keys($choices))]];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** The location's actions, but Learn Trick while the player holds {@see MAX_TRICKS} (TEMPORARY, B10). @return list<string> */
    private function locationActions(int $playerId, array $args, array $datas): array
    {
        $actions = array_map('strval', array_keys($args['availableActions']));
        if ($this->tricksHeld($playerId, $datas) >= self::MAX_TRICKS) {
            $actions = array_values(array_diff($actions, ['learn_trick']));
        }

        return $actions;
    }

    /** How many Tricks the player holds, from `getAllDatas()`. */
    private function tricksHeld(int $playerId, array $datas): int
    {
        return count($datas['tricks']['player'][$playerId] ?? []);
    }

    private function skipOrDeadEnd(string $what, array $args): array
    {
        return ($args['optionalAction'] ?? false)
            ? ['action' => 'actPassOptionalAction', 'args' => []]
            : $this->deadEnd($what, $args);
    }

    /**
     * A state that offers nothing but Undo, as a player sees it: the bot
     * undoes to its earliest step and plays on. A failure only when there is
     * no step to undo to.
     */
    private function deadEnd(string $what, array $args): array
    {
        $steps = $args['previousSteps'] ?? [];
        if ($steps === []) {
            throw new \LogicException("A dead end: {$what}");
        }

        return ['action' => 'actUndoToStep', 'args' => ['stepId' => min($steps)]];
    }

    /**
     * The Location of an Assignment card type (`A12_ArrangedFiasco`): its
     * class sets it, and the client has it in staticData.ts; the args do not
     * carry it.
     */
    private static function boardLocation(string $type): string
    {
        static $cache = [];
        if (!isset($cache[$type])) {
            $source = (string) file_get_contents(dirname(__DIR__, 3) . "/modules/php/Assignments/{$type}.php");
            $cache[$type] = preg_match('/boardLocation = Assignment::(\w+);/', $source, $m) === 1
                ? $m[1]
                : throw new \LogicException("No boardLocation in Assignments/{$type}.php");
        }

        return $cache[$type];
    }

    private function chance(float $p): bool
    {
        return $this->random->nextFloat() < $p;
    }

    /**
     * @template T
     * @param array<T> $items
     * @return T
     */
    public function pick(array $items): mixed
    {
        $items = array_values($items);
        if ($items === []) {
            throw new \LogicException('Nothing to pick from');
        }

        return $items[$this->random->getInt(0, count($items) - 1)];
    }

    /**
     * @template T
     * @param array<T> $items
     * @return list<T>
     */
    public function shuffle(array $items): array
    {
        return $this->random->shuffleArray(array_values($items));
    }
}
