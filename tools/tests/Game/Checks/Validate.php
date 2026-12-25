<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game\Checks;

use Bga\Games\trickerionlegendsofillusion\Managers\Globals;
use Bga\Games\trickerionlegendsofillusion\Managers\Performances;
use Bga\Games\trickerionlegendsofillusion\Managers\Tricks;
use BgaTools\Harness\Db;

/**
 * The table's consistency check, against the DB as it stands: run after every
 * committed request ({@see \BgaTools\Harness\Harness::$afterRequest}), inside a
 * rolled-back read. It never deploys to BGA. Plain SQL reads, so it costs a
 * few milliseconds per request.
 *
 * Each rule says where it comes from: `RB <line>` is a line of
 * doc/RULEBOOK-verbatim.md, `code` is a fact of the implementation (a count
 * set up once, a location shape). Failures are prefixed with their area and
 * number:
 *
 * - **P** each player: resources, initiative, magician, poster.
 * - **K** components on the player's and Manager's boards.
 * - **T** tricks and trick markers.
 * - **C** characters.
 * - **A** assignment cards.
 * - **G** the game's turn: G1 turn number, G2 Performance cards out.
 * - **MR** the Market Row, and **AP** the Action Points left.
 * - **TH** the Theater's weekdays, and T10 (Level 3 Tricks) with it.
 *
 * What a move did (payments, scores, orders) is checked by {@see Rules}.
 *
 * Dark Alley tables are not played by the bot yet.
 *
 * Expect the first bot runs to find bugs in this file as well as in the game
 * (a rule read too strictly, a legitimate mid-flow state): fix the check, say
 * why next to it.
 */
final class Validate
{
    /** @return list<string> what is wrong, empty when nothing is */
    public static function run(int $stateId): array
    {
        $players = [];
        foreach (Db::rows('SELECT * FROM `player`') as $row) {
            $players[(int) $row['player_id']] = $row;
        }

        return [
            ...self::players($players),
            ...self::components($players),
            ...self::tricks($players),
            ...self::characters($players),
            ...self::assignments($players),
            ...self::turn($stateId, count($players)),
            ...self::theater($players),
            ...self::market(),
        ];
    }

    /** @param array<int, array<string, string>> $players @return list<string> */
    private static function players(array $players): array
    {
        $failures = [];
        foreach ($players as $pId => $p) {
            // P1 (code: payments refuse a debt, yields are floored at 0): Coins, Shards and Fame never go below 0
            foreach (['player_coins' => 'Coins', 'player_shards' => 'Shards', 'player_score' => 'Fame'] as $column => $name) {
                if ((int) $p[$column] < 0) {
                    $failures[] = "P1: player {$pId} has {$p[$column]} {$name}";
                }
            }
        }

        // P2 (RB 563-566): the Initiative Order is a ranking of all players over the slots in use (1 to N; 2 players: 1 and 3), no ties
        $initiatives = array_map(fn(array $p) => (int) $p['player_initiative'], $players);
        sort($initiatives);
        if ($initiatives !== (count($players) === 2 ? [1, 3] : range(1, count($players)))) {
            $failures[] = 'P2: initiatives are ' . implode(',', $initiatives) . ', not the Initiative slots in use (1 to N, 2 players: 1 and 3)';
        }

        // P3 (RB 472, code): one Magician per player at most; nobody holds a magician still `available`
        foreach (Db::rows("SELECT `player_id`, COUNT(*) AS n FROM `magician` WHERE `magician_location` = 'player' GROUP BY `player_id`") as $row) {
            if ((int) $row['n'] > 1 || !isset($players[(int) $row['player_id']])) {
                $failures[] = "P3: player {$row['player_id']} has {$row['n']} magicians";
            }
        }

        // P4 (RB 39 "8x Magician Poster cards", code): exactly one poster per player, in the supply or on the board
        foreach ($players as $pId => $_) {
            $posters = Db::rows("SELECT `poster_location` FROM `poster` WHERE `player_id` = {$pId}");
            if (count($posters) !== 1 || !in_array($posters[0]['poster_location'], ['supply', 'board'], true)) {
                $failures[] = "P4: player {$pId} has posters " . json_encode(array_column($posters, 'poster_location'));
            }
        }

        return $failures;
    }

    /** @param array<int, array<string, string>> $players @return list<string> */
    private static function components(array $players): array
    {
        $failures = [];
        $managers = self::playersWithSpecialist('manager');
        foreach ($players as $pId => $_) {
            $rows  = Db::rows("SELECT * FROM `component` WHERE `player_id` = {$pId}");
            $types = array_count_values(array_column($rows, 'component_type'));
            foreach ($types as $type => $n) {
                // K1 (code): one row per component type and player (piles of the same type: RB 702)
                if ($n !== 1) {
                    $failures[] = "K1: player {$pId} has {$n} rows of {$type}";
                }
            }
            $used = ['player-board' => 0, 'manager-board' => 0];
            foreach ($rows as $row) {
                $count = (int) $row['component_count'];
                $where = $row['component_location'];
                if (!isset($used[$where])) {
                    // K2 (code): a component is on the player's board or the Manager's
                    $failures[] = "K2: player {$pId}'s {$row['component_type']} is at {$where}";
                    continue;
                }
                // K3 (RB 702-705): at most 3 of a type, the Manager's +1 included (2 there count 3)
                $limit = $where === 'manager-board' ? 2 : 3;
                if ($count < 0 || $count > $limit) {
                    $failures[] = "K3: player {$pId} has {$count} {$row['component_type']} on the {$where} (0 to {$limit})";
                }
                if ($count > 0) {
                    $used[$where]++;
                }
            }
            // K4 (code, Components::getAvailableSlots): 6 piles on the player's board, 2 on the Manager's, none without a Manager
            $managerSlots = isset($managers[$pId]) ? 2 : 0;
            if ($used['player-board'] > 6 || $used['manager-board'] > $managerSlots) {
                $failures[] = "K4: player {$pId} uses {$used['player-board']} player-board slots (6) and {$used['manager-board']} manager-board slots ({$managerSlots})";
            }
        }

        return $failures;
    }

    /** @param array<int, array<string, string>> $players @return list<string> */
    private static function tricks(array $players): array
    {
        $failures = [];
        $owned    = [];
        foreach (Db::rows("SELECT * FROM `trick` WHERE `trick_location` LIKE '%-board'") as $row) {
            $owned[(int) $row['trick_id']] = $row;
        }
        foreach ($players as $pId => $_) {
            $mine = array_filter($owned, fn(array $t) => (int) $t['player_id'] === $pId);
            // T1 (RB 212): each of a player's Tricks has its own Symbol (one of four sets)
            $suits = array_column($mine, 'trick_suit');
            if (in_array(null, $suits, true) || count(array_unique($suits)) !== count($suits)) {
                $failures[] = "T1: player {$pId}'s tricks have symbols " . json_encode($suits);
            }
            // T2 (RB 502, code): at most one Trick on the Engineer's board extension
            $onEngineer = count(array_filter($mine, fn(array $t) => $t['trick_location'] === 'engineer-board'));
            if ($onEngineer > 1) {
                $failures[] = "T2: player {$pId} has {$onEngineer} tricks on the engineer board";
            }
            // T11 (code, LearnTrick::getTargetLocation): 3 Trick slots on the player's board
            $onBoard = count(array_filter($mine, fn(array $t) => $t['trick_location'] === 'player-board'));
            if ($onBoard > 3) {
                $failures[] = "T11: player {$pId} has {$onBoard} tricks on the player board (3 slots)";
            }
        }

        $markers = Db::rows('SELECT * FROM `trick_marker`');
        // T3 (RB 472, 736): 4 Trick markers of each of the 4 symbols per player, always
        $perSet = [];
        foreach ($markers as $m) {
            $perSet["{$m['player_id']}/{$m['trick_marker_suit']}"] = ($perSet["{$m['player_id']}/{$m['trick_marker_suit']}"] ?? 0) + 1;
        }
        if (count($perSet) !== 4 * count($players) || array_filter($perSet, fn(int $n) => $n !== 4) !== []) {
            $failures[] = 'T3: trick markers per player/symbol: ' . json_encode($perSet);
        }

        $onTrick = [];
        $slots   = [];
        $perCard = [];
        $active  = array_flip(array_map('intval', Db::column("SELECT `performance_id` FROM `performance` WHERE `performance_location` = 'active'")));
        foreach ($markers as $m) {
            $id = $m['trick_marker_id'];
            switch ($m['trick_marker_location']) {
                case 'available':
                    break;
                case 'prepared':
                    $trick = $owned[(int) $m['trick_id']] ?? null;
                    // T4 (RB 736): a prepared marker sits on its owner's learned Trick of the same symbol
                    if ($trick === null || (int) $trick['player_id'] !== (int) $m['player_id'] || $trick['trick_suit'] !== $m['trick_marker_suit']) {
                        $failures[] = "T4: prepared marker {$id} ({$m['player_id']}/{$m['trick_marker_suit']}) is on trick " . json_encode($trick === null ? $m['trick_id'] : [$trick['player_id'], $trick['trick_suit']]);
                        break;
                    }
                    $onTrick[(int) $m['trick_id']] = ($onTrick[(int) $m['trick_id']] ?? 0) + 1;
                    break;
                case 'scheduled':
                    $perf = (int) $m['trick_marker_state'];
                    // T5 (RB 553, code): a scheduled marker is in a slot of an active Performance card
                    if (!isset($active[$perf]) || ($m['performance_slot_id'] ?? '') === '') {
                        $failures[] = "T5: scheduled marker {$id} is on performance {$perf}, slot " . json_encode($m['performance_slot_id']);
                        break;
                    }
                    // T6 (code): one marker per slot
                    $slot = "{$perf}/{$m['performance_slot_id']}";
                    if (isset($slots[$slot])) {
                        $failures[] = "T6: markers {$slots[$slot]} and {$id} share slot {$slot}";
                    }
                    $slots[$slot] = $id;
                    // T7 (code, Performance::canAddTrick): one marker per player and symbol on a card
                    $key = "{$perf}/{$m['player_id']}/{$m['trick_marker_suit']}";
                    $perCard[$key] = ($perCard[$key] ?? 0) + 1;
                    // T12 (RB "Rules of Trick marker placement"): the corner with the Trick's category is in a Link circle
                    $category = Tricks::get((int) $m['trick_id'])->getCategory();
                    $circles  = array_filter(['up', 'right', 'down', 'left'], fn(string $d) => Links::corner($m['trick_marker_top_trick_category'], $d) === $category
                        && Links::hasCircle(Performances::get($perf)->getSlots(), $m['performance_slot_id'], $d));
                    if ($circles === []) {
                        $failures[] = "T12: scheduled marker {$id} in slot {$slot} has {$m['trick_marker_top_trick_category']} on top: its {$category} corner is in no Link circle";
                    }
                    break;
                default:
                    // T8 (code): a marker is available, prepared or scheduled
                    $failures[] = "T8: marker {$id} is at {$m['trick_marker_location']}";
            }
        }
        foreach ($perCard as $key => $n) {
            if ($n > 1) {
                $failures[] = "T7: {$n} markers of player/symbol {$key} on one performance";
            }
        }
        foreach ($onTrick as $trickId => $n) {
            // T9 (RB 736, 739, code Trick::prepare): no more markers on a Trick than its slots, +1 for the Engineer's
            // slot (max 4). The extra marker comes "when Prepared" and nothing takes it back when Move Tricks (RB 741)
            // takes the Trick off that slot, so the +1 is allowed wherever the Trick now is
            $trick = Tricks::get($trickId);
            $max   = min(4, $trick->getSlots() + 1);
            if ($n > $max) {
                $failures[] = "T9: trick {$trickId} ({$trick->getType()}) holds {$n} markers, at most {$max}";
            }
        }

        return $failures;
    }

    /** @param array<int, array<string, string>> $players @return list<string> */
    private static function characters(array $players): array
    {
        $failures = [];
        $rows     = Db::rows('SELECT * FROM `character`');
        // C1 (RB 39 "8 in each player's color", code): per player 1 Magician, Engineer, Manager, Assistant and 4 Apprentices
        $want = ['apprentice' => 4, 'assistant' => 1, 'engineer' => 1, 'magician' => 1, 'manager' => 1];
        foreach ($players as $pId => $_) {
            $types = array_count_values(array_column(array_filter($rows, fn(array $c) => (int) $c['player_id'] === $pId), 'character_type'));
            ksort($types);
            if ($types !== $want) {
                $failures[] = "C1: player {$pId} has characters " . json_encode($types);
            }
        }

        $taken = [];
        foreach ($rows as $c) {
            $loc = $c['character_location'];
            if (!str_starts_with($loc, 'board-')) {
                // C2 (code): off the board, a character is in the supply, incoming or idle
                if (!in_array($loc, ['supply', 'incoming'], true) && !str_starts_with($loc, 'idle-')) {
                    $failures[] = "C2: character {$c['character_id']} is at {$loc}";
                }
                continue;
            }
            // C3 (RB 636-640, code): one character per board slot; the Workshop is each player's own
            $key = str_starts_with($loc, 'board-workshop-') ? "{$loc}/{$c['player_id']}" : $loc;
            if (isset($taken[$key])) {
                $failures[] = "C3: characters {$taken[$key]} and {$c['character_id']} are both on {$key}";
            }
            $taken[$key] = $c['character_id'];
            // C4 (code, Characters::LOCATION_BOARD_THEATER_MAGICIAN): only Magicians on the Theater's magician slots
            if (str_ends_with($loc, '-magician') && $c['character_type'] !== 'magician') {
                $failures[] = "C4: {$c['character_type']} {$c['character_id']} is on {$loc}";
            }
        }

        // C5 (code, B12): no two of a player's apprentices share an idle apprentice slot.
        $idle = [];
        foreach ($rows as $c) {
            if ($c['character_type'] === 'apprentice' && str_starts_with($c['character_idle_location'], 'idle-apprentice-') && $c['character_location'] !== 'supply') {
                $key = "{$c['player_id']}/{$c['character_idle_location']}";
                if (isset($idle[$key])) {
                    $failures[] = "C5: apprentices {$idle[$key]} and {$c['character_id']} share {$key}";
                }
                $idle[$key] = $c['character_id'];
            }
        }

        return $failures;
    }

    /** @param array<int, array<string, string>> $players @return list<string> */
    private static function assignments(array $players): array
    {
        $failures   = [];
        $characters = [];
        foreach (Db::rows('SELECT `character_id`, `player_id`, `character_location` FROM `character`') as $c) {
            $characters[(int) $c['character_id']] = $c;
        }
        $used      = [];
        $permanent = [];
        foreach (Db::rows("SELECT * FROM `assignment` WHERE `player_id` IS NOT NULL") as $a) {
            $pId = (int) $a['player_id'];
            if (preg_match('/^A0[1-5]_/', $a['assignment_type']) === 1) {
                $permanent[$pId] = ($permanent[$pId] ?? 0) + 1;
            }
            if (!str_starts_with($a['assignment_location'], 'assigned-')) {
                continue;
            }
            // A1 (RB 127, code): an assigned card lies under one of its owner's hired characters
            $char = $characters[(int) $a['assignment_state']] ?? null;
            if ($char === null || (int) $char['player_id'] !== $pId || in_array($char['character_location'], ['supply', 'incoming'], true)) {
                $failures[] = "A1: player {$pId}'s {$a['assignment_type']} is assigned to character " . json_encode($a['assignment_state']);
                continue;
            }
            // A2 (code): one card per character
            if (isset($used[(int) $a['assignment_state']])) {
                $failures[] = "A2: character {$a['assignment_state']} has cards {$used[(int) $a['assignment_state']]} and {$a['assignment_id']}";
            }
            $used[(int) $a['assignment_state']] = $a['assignment_id'];
        }
        // A3 (RB 145, 39 "10 for each player"): every player keeps the same Permanent Assignment cards (none ever leave)
        if (count(array_unique($permanent)) > 1 || count($permanent) !== count($players)) {
            $failures[] = 'A3: permanent assignment cards per player: ' . json_encode($permanent);
        }

        return $failures;
    }

    /** @return list<string> */
    private static function turn(int $stateId, int $playerCount): array
    {
        // G1 (RB, EndTurnPhase): turns 1 to 5, 7 with the Dark Alley
        $turn = Globals::getCurrentTurn();
        $last = Globals::isDarkAlley() ? 7 : 5;
        if ($turn < 1 || $turn > $last) {
            return ["G1: turn {$turn} (1 to {$last}, state {$stateId})"];
        }
        if ($stateId === 99 || $stateId === 999) {
            // The game's end (999: DummyEnd, its Finish button): the last End Turn discarded a card with the deck empty
            return [];
        }
        // G2 (RB Setup step 3, End Turn "Move Performance cards"): players − 1 Performance cards in turn 1, one more
        // each End Turn, and from the third turn one discarded as one comes: 3/4/5 for 2/3/4 players
        $active = (int) Db::value("SELECT COUNT(*) FROM `performance` WHERE `performance_location` = 'active'");
        $want   = $playerCount - 1 + min($turn - 1, 2);
        if ($active !== $want) {
            return ["G2: {$active} active performance cards in turn {$turn}, expected {$want}"];
        }

        return [];
    }

    /** @param array<int, array<string, string>> $players @return list<string> */
    private static function theater(array $players): array
    {
        // TH1 (RB Theater "Weekday Restriction"): a player places Characters on exactly one weekday per turn,
        // and no weekday holds two players' Characters
        $byDay    = [];
        $byPlayer = [];
        foreach (Db::rows("SELECT `player_id`, `character_location` FROM `character` WHERE `character_location` LIKE 'board-theater-%'") as $c) {
            $day                         = explode('-', $c['character_location'])[2];
            $byDay[$day][(int) $c['player_id']]     = true;
            $byPlayer[(int) $c['player_id']][$day] = true;
        }
        $failures = [];
        foreach ($byDay as $day => $who) {
            if (count($who) > 1) {
                $failures[] = "TH1: players " . implode(',', array_keys($who)) . " share {$day}";
            }
        }
        foreach ($byPlayer as $pId => $days) {
            if (count($days) > 1) {
                $failures[] = "TH1: player {$pId} is on " . implode(',', array_keys($days));
            }
        }
        if (!Globals::isDarkAlley()) {
            // T10 (RB Setup step 1): without the Dark Alley, Level 3 Tricks stay in the box
            foreach (Db::column("SELECT `trick_id` FROM `trick` WHERE `trick_location` <> 'box'") as $id) {
                if (Tricks::get((int) $id)->getLevel() === 3) {
                    $failures[] = "T10: Level 3 trick {$id} is out of the box without the Dark Alley";
                }
            }
        }

        return $failures;
    }

    /** @return list<string> */
    private static function market(): array
    {
        $failures = [];
        ['buyArea' => $buy, 'orderArea' => $orders, 'quickOrder' => $quick] = Globals::getMarketRow();
        // MR1 (RB Market Row, code): 4 different Components on sale; Orders in 4 slots, each type once and none that is
        // on sale; the Quick Order slot holds one that the Buy area does not
        ksort($buy);
        if (array_keys($buy) !== [0, 1, 2, 3] || count(array_unique($buy)) !== 4) {
            $failures[] = 'MR1: the Buy area is ' . json_encode($buy);
        }
        if (array_diff(array_keys($orders), [0, 1, 2, 3]) !== [] || count(array_unique($orders)) !== count($orders) || array_intersect($orders, $buy) !== []) {
            $failures[] = 'MR1: the Order area is ' . json_encode($orders) . ', with on sale ' . json_encode($buy);
        }
        if ($quick !== null && in_array($quick, $buy, true)) {
            $failures[] = "MR1: {$quick} is on the Quick Order slot and in the Buy area";
        }
        // AP1 (RB "The Action Point system"): a Character never spends more than it has
        $points = (int) (Globals::getLocationActions()['remainingActionPoints'] ?? 0);
        if ($points < 0) {
            $failures[] = "AP1: {$points} Action Points left";
        }

        return $failures;
    }

    /** @return array<int, true> the players whose Specialist of `$type` is hired (not in the supply) */
    private static function playersWithSpecialist(string $type): array
    {
        $out = [];
        foreach (Db::column("SELECT `player_id` FROM `character` WHERE `character_type` = '{$type}' AND `character_location` NOT IN ('supply', 'incoming')") as $pId) {
            $out[(int) $pId] = true;
        }

        return $out;
    }
}
