<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game\Checks;

/**
 * Trick Links counted from the marker rows, apart from the game's own
 * `Models/Performance.php`, so that a bug there is not repeated here. The
 * slots of a card (`x`, `y`, `links`) are the game's data.
 */
final class Links
{
    /** The categories on a Trick marker's corners, clockwise (code: TrickMarker::getNextCategory()). */
    private const RING = ['escape', 'spiritual', 'mechanical', 'optical'];

    /** Corners clockwise from the top one, and the step to the slot on that side. */
    private const CORNERS = ['up' => [0, 0, -1], 'right' => [1, 1, 0], 'down' => [2, 0, 1], 'left' => [3, -1, 0]];

    /** The category on `$direction`'s corner of a marker with `$top` on its top corner. */
    public static function corner(?string $top, string $direction): ?string
    {
        $i = array_search($top, self::RING, true);

        return $i === false || !isset(self::CORNERS[$direction]) ? null : self::RING[($i + self::CORNERS[$direction][0]) % 4];
    }

    /** Has the slot a Link circle on `$direction`'s side? */
    public static function hasCircle(array $slots, string $slotId, string $direction): bool
    {
        return in_array($direction, array_column($slots[$slotId]['links'] ?? [], 'direction'), true);
    }

    /**
     * The Links on a card, each once: two markers with the same category in one Link circle (RB "Trick Links").
     *
     * @param array<string, array> $slots   the card's
     * @param list<array>          $markers `trick_marker` rows on it
     * @return list<array{markers: array{array, array}, shard: bool}>
     */
    public static function all(array $slots, array $markers): array
    {
        $bySlot = array_column($markers, null, 'performance_slot_id');
        $links  = [];
        foreach ($slots as $slotId => $slot) {
            foreach ($slot['links'] as $link) {
                // A circle is listed by both of its slots: taken from the left or upper one
                if (!in_array($link['direction'], ['right', 'down'], true)) {
                    continue;
                }
                [, $dx, $dy] = self::CORNERS[$link['direction']];
                $a           = $bySlot[$slotId] ?? null;
                $b           = $bySlot[($slot['x'] + $dx) . '.' . ($slot['y'] + $dy)] ?? null;
                if ($a === null || $b === null) {
                    continue;
                }
                $corner = self::corner($a['trick_marker_top_trick_category'], $link['direction']);
                if ($corner !== null && $corner === self::corner($b['trick_marker_top_trick_category'], $link['direction'] === 'right' ? 'left' : 'up')) {
                    $links[] = ['markers' => [$a, $b], 'shard' => (bool) $link['shard']];
                }
            }
        }

        return $links;
    }
}
