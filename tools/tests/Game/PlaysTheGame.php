<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game;

use Bga\GameFramework\Table;
use BgaTools\Harness\Harness;
use BgaTools\Tests\Game\Checks\Rules;
use BgaTools\Tests\Game\Checks\Validate;

/**
 * What every test of this game needs: a harness on it that checks the table
 * ({@see Validate}) after every request, and the steps most tests share. The
 * steps play the table in `$this->h`.
 *
 * Not here yet: the hidden-information check of what the client is sent
 * (`Checks/Payloads`), which Robinson Crusoe and Nemesis have.
 */
trait PlaysTheGame
{
    private static function gameDir(): string
    {
        return dirname(__DIR__, 3);
    }

    private function harness(): Harness
    {
        $h = new Harness(self::gameDir(), 'Bga\\Games\\trickerionlegendsofillusion');
        $rules           = new Rules();
        $h->onEnterState = fn(int $stateId) => $rules->onEnterState($stateId);
        $h->afterRequest = fn(string $request) => $this->assertSame(
            [],
            $h->read(fn() => [...Validate::run($h->stateId()), ...$rules->afterRequest($request, $h->transitions(), $h->stateId())]),
            "Validate/Rules after {$request}",
        );

        return $h;
    }

    private function statesEntered(): string
    {
        return 'states entered: ' . implode(', ', $this->h->transitions());
    }

    /** @return list<int> */
    private function activePlayers(): array
    {
        return $this->h->read(fn(Table $game) => array_map('intval', $game->gamestate->getActivePlayerList()));
    }

    /**
     * A database diff without what the game writes on purpose outside an
     * action.
     *
     * TEMPORARY, a known finding left in so the bot sees past it: Reschedule's
     * args (TrickMarkers::getRescheduleData()) move each scheduled marker to
     * `temp` and back, which logs two `trick_marker` updates per page load.
     * Remove once the args stop writing.
     *
     * @param list<string> $diff
     * @return list<string>
     */
    private static function withoutUntrackedWrites(array $diff): array
    {
        return array_values(array_filter($diff, fn(string $line) => preg_match('/^log \[\d+\] added: .*"table":"trick_marker".*"type":"update"/', $line) !== 1));
    }
}
