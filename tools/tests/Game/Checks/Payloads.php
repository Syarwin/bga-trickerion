<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game\Checks;

use BgaTools\Harness\Db;

/**
 * **H1**: no page and no notification shows a player (or a spectator) what is
 * hidden from them:
 * - an opponent's Assignment card in hand or face down, and which card they
 *   are about to assign;
 * - the cards of a Special Assignment deck and of the Performance deck.
 *
 * A notification reaches a viewer as BGA sends it: the public args without
 * `_private`, with that viewer's own slice merged in. A card is hidden during
 * a request when it is hidden both before and after it: one revealed in the
 * request, or turned face down again after everyone saw it, is not.
 *
 * Not checked: the page data an Undo sends every player (the harness hands
 * over only what a request sent last; it is `getAllDatas()`, as a page load),
 * and kw-boilerplate's size limits.
 */
final class Payloads
{
    /** The viewer id of a spectator, who is not a row in `player`. */
    private const SPECTATOR = 0;

    private const HIDDEN_ASSIGNMENTS = "`assignment_location` IN ('hand', 'drawn', 'assigned-facedown', 'assigned-idle') OR `assignment_location` LIKE '%\\_deck'";

    /** @var array{players: list<int>, assignments: array<int, int>, performances: array<int, int>}|null what is hidden now */
    private ?array $hidden = null;

    /**
     * One committed request's notifications, in a read.
     *
     * @param list<array{player: ?int, type: string, log: string, args: array}> $notifications
     * @return list<string>
     */
    public function afterRequest(array $notifications): array
    {
        $now          = self::hidden();
        $before       = $this->hidden ?? $now;
        $this->hidden = $now;
        $during       = [
            'players'      => $now['players'],
            'assignments'  => array_intersect_key($now['assignments'], $before['assignments']),
            'performances' => array_intersect_key($now['performances'], $before['performances']),
        ];

        $failures = [];
        foreach ($notifications as $i => $n) {
            $args = json_decode(json_encode($n['args'], JSON_THROW_ON_ERROR), true);
            if (!is_array($args)) {
                continue;
            }
            $private = is_array($args['_private'] ?? null) ? $args['_private'] : [];
            unset($args['_private']);
            foreach ([...$now['players'], self::SPECTATOR] as $viewer) {
                if ($n['player'] === null || (int) $n['player'] === $viewer) {
                    // The public part and the viewer's own, side by side: merged, one would cover the other
                    array_push($failures, ...self::leaks([$args, $private[$viewer] ?? []], $viewer, $during, "notification {$i} ({$n['type']})"));
                }
            }
        }

        return $failures;
    }

    /** A page load by `$viewer`: `getAllDatas()` and the state's args, through JSON. @return list<string> */
    public function page(array $datas, array $args, int $viewer): array
    {
        return $this->hidden === null ? [] : [
            ...self::leaks($datas, $viewer, $this->hidden, 'gamedatas'),
            ...self::leaks($args, $viewer, $this->hidden, 'args'),
        ];
    }

    /** @return array{players: list<int>, assignments: array<int, int>, performances: array<int, int>} card id => its owner, 0 for a deck */
    private static function hidden(): array
    {
        $assignments = [];
        foreach (Db::rows('SELECT `assignment_id`, `player_id` FROM `assignment` WHERE ' . self::HIDDEN_ASSIGNMENTS) as $row) {
            $assignments[(int) $row['assignment_id']] = (int) $row['player_id'];
        }

        return [
            'players'      => array_map('intval', Db::column('SELECT `player_id` FROM `player`')),
            'assignments'  => $assignments,
            'performances' => array_fill_keys(array_map('intval', Db::column("SELECT `performance_id` FROM `performance` WHERE `performance_location` = 'deck'")), 0),
        ];
    }

    /** Every hidden thing `$payload` shows `$viewer`, at any depth. @return list<string> */
    private static function leaks(mixed $payload, int $viewer, array $hidden, string $path): array
    {
        if (!is_array($payload)) {
            return [];
        }
        $failures = [];
        $to       = $viewer === self::SPECTATOR ? 'a spectator' : "player {$viewer}";
        if (isset($payload['id'], $payload['type']) && is_string($payload['type'])) {
            $id   = (int) $payload['id'];
            $kind = match (1) {
                preg_match('/^A\d\d_/', $payload['type'])                                            => 'assignments',
                preg_match('/^P\d\d_(RiversideTheater|GrandMagorian|MagnusPantheon)$/', $payload['type']) => 'performances',
                default                                                                              => null,
            };
            $owner = $kind === null ? null : $hidden[$kind][$id] ?? null;
            if ($owner !== null && ($owner === 0 || $owner !== $viewer)) {
                $failures[] = "H1: {$path} shows {$to} {$payload['type']} [{$id}], hidden " . ($owner === 0 ? 'in its deck' : "by player {$owner}");
            }
        }
        foreach ($payload as $key => $value) {
            if ($key === 'pendingAssignments' && is_array($value)) {
                // By player in the page's data, a plain list of one's own in the state's args
                foreach (array_intersect(array_keys($value), $hidden['players']) as $pId) {
                    if ($pId !== $viewer && $value[$pId] !== []) {
                        $failures[] = "H1: {$path} shows {$to} the pending assignments of player {$pId}";
                    }
                }
            }
            array_push($failures, ...self::leaks($value, $viewer, $hidden, "{$path}.{$key}"));
        }

        return $failures;
    }
}
