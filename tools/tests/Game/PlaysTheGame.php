<?php
declare(strict_types=1);

namespace BgaTools\Tests\Game;

use Bga\GameFramework\Table;
use BgaTools\Harness\Harness;
use BgaTools\Tests\Game\Checks\Payloads;
use BgaTools\Tests\Game\Checks\Rules;
use BgaTools\Tests\Game\Checks\Undo;
use BgaTools\Tests\Game\Checks\Validate;

/**
 * What every test of this game needs: a harness on it that checks the table
 * after every request ({@see Validate}, {@see Rules}, {@see Undo}) and what
 * the clients are sent ({@see Payloads}), and the steps most tests share. The
 * steps play the table in `$this->h`.
 */
trait PlaysTheGame
{
    private Rules $rules;
    private Undo $undo;
    private Payloads $payloads;

    private static function gameDir(): string
    {
        return dirname(__DIR__, 3);
    }

    private function harness(): Harness
    {
        $h = new Harness(self::gameDir(), 'Bga\\Games\\trickerionlegendsofillusion');
        $rules           = $this->rules    = new Rules();
        $undo            = $this->undo     = new Undo();
        $payloads        = $this->payloads = new Payloads();
        $h->onEnterState = fn(int $stateId) => $rules->onEnterState($stateId);
        $h->afterNotifications = fn(string $request, array $notifications) => $this->assertSame(
            [],
            $h->read(fn() => $payloads->afterRequest($notifications)),
            "Payloads after {$request}",
        );
        $h->afterRequest = fn(string $request) => $this->assertSame(
            [],
            $h->read(fn() => [...Validate::run($h->stateId()), ...$rules->afterRequest($request, $h->transitions(), $h->stateId()), ...$undo->afterRequest($request)]),
            "Validate/Rules/Undo after {$request}",
        );

        return $h;
    }

    /** A move, sent: the checks of what an action did need to know which one it was. */
    private function act(int $playerId, string $action, array $args): array
    {
        $this->rules->onAct($playerId, $action, $args);
        $this->undo->onAct($action, $args);

        return $this->h->act($playerId, $action, $args);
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
}
