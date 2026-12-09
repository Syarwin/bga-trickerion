<?php
declare(strict_types=1);

namespace BgaTools\Client;

use BgaTools\Harness\Db;

/**
 * The table's `gamelog` rows as the notification packets BGA's client takes
 * in `notifqueue.onNotification()`: one per row, on the table's channel or
 * on the recipient's own.
 *
 * A move's packets carry its `move_id`, so the client holds a private packet
 * until the move's public one arrives and then interleaves them (by each
 * private notification's `synchro`). A move with no public packet would be
 * held forever: its private packets go out without a `move_id`, straight to
 * the queue.
 *
 * Within a move, private packets go first: the public one flushes the move,
 * and a private packet arriving after it waits for another public packet of
 * that move that never comes.
 */
final class Packets
{
    public function __construct(private readonly int $tableId) {}

    /**
     * Every packet `$playerId` gets after packet `$after`, move by move.
     *
     * @param 'sequence'|'history' $type 'history' only writes to the log, as on a page load
     * @return list<array<string, mixed>>
     */
    public function after(int $playerId, int $after, string $type = 'sequence'): array
    {
        // What was sent, not what the game still has in its log: it may have deleted packets after sending them
        $log  = $type === 'history' ? 'gamelog' : 'harness_sent';
        $rows = Db::rows(sprintf(
            'SELECT g.`gamelog_packet_id` AS id, g.`gamelog_move_id` AS move, g.`gamelog_player` AS player,
                    UNIX_TIMESTAMP(g.`gamelog_time`) AS time, g.`gamelog_notification` AS data,
                    EXISTS (SELECT 1 FROM `%1$s` p WHERE p.`gamelog_move_id` = g.`gamelog_move_id` AND p.`gamelog_private` = 0) AS has_public
             FROM `%1$s` g
             WHERE g.`gamelog_packet_id` > %2$d AND (g.`gamelog_player` IS NULL OR g.`gamelog_player` = %3$d)
             ORDER BY COALESCE(g.`gamelog_move_id`, 0), g.`gamelog_private` DESC, g.`gamelog_packet_id`',
            $log,
            $after,
            $playerId,
        ));

        $clocks = array_fill_keys(Db::column('SELECT `player_id` FROM `player`'), 7776000);

        return array_map(fn(array $row): array => array_filter([
            'channel'     => $row['player'] === null ? $this->tableChannel() : self::playerChannel((int) $row['player']),
            'table_id'    => $this->tableId,
            'packet_id'   => (int) $row['id'],
            'packet_type' => $type,
            'move_id'     => $row['move'] !== null && (int) $row['has_public'] === 1 ? (int) $row['move'] : null,
            'time'        => (int) $row['time'],
            'data'        => self::withClocks(json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR), $clocks),
        ], fn($v) => $v !== null), $rows);
    }

    /**
     * BGA's framework adds the players' clocks to each `gameStateChange`, and
     * the client reads them; the harness has no clocks. Every player gets
     * the 90 days of a turn-based table, as on page load.
     */
    private static function withClocks(array $notifs, array $clocks): array
    {
        foreach ($notifs as &$n) {
            if ($n['type'] === 'gameStateChange') {
                $n['args']['reflexion'] ??= ['total' => $clocks];
            }
        }

        return $notifs;
    }

    public function last(): int
    {
        return (int) Db::value('SELECT MAX(`gamelog_packet_id`) FROM `harness_sent`');
    }

    /** The newest packet `$playerId` gets: a tab that has it is up to date. */
    public function lastFor(int $playerId): int
    {
        return (int) Db::value(sprintf(
            'SELECT MAX(`gamelog_packet_id`) FROM `harness_sent` WHERE `gamelog_player` IS NULL OR `gamelog_player` = %d',
            $playerId,
        ));
    }

    public function tableChannel(): string
    {
        return "/table/t{$this->tableId}";
    }

    public static function playerChannel(int $playerId): string
    {
        return "/player/p{$playerId}";
    }
}
