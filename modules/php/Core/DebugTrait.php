<?php

declare(strict_types=1);

namespace Bga\Games\trickerionlegendsofillusion\Core;

use Bga\GameFramework\VisibleSystemException;
use Bga\Games\trickerionlegendsofillusion\Constants\States;
use Bga\Games\trickerionlegendsofillusion\Framework\Db\Log;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\Engine;
use Bga\Games\trickerionlegendsofillusion\Framework\Managers\Config;

/**
 * Studio debug helpers, callable from the Debug button on the right of the Studio top bar.
 */
trait DebugTrait
{
  /**
   * Unlimited undo for Studio testing (ported from Libertalia / Robinson Crusoe), no button: call it from the
   * Studio debug panel. One call takes back exactly one move — a player action plus everything the game cascaded
   * from it — ignoring checkpoints; call it repeatedly to walk back across turns and phases to the start of the game.
   *
   * The undo log only covers our own tables, so BGA's state machine is restored separately: the state the game
   * sat in before the first undone move is read from the gamelog. Assign Characters runs outside the Engine and
   * is jumped to directly (with its multiactive players); everything else is resumed through the Engine.
   */
  public function debug_undo()
  {
    if (self::getBgaEnvironment() !== 'studio') {
      throw new VisibleSystemException('debug_undo is only available in Studio');
    }

    $boundary = Log::getLastMoveBoundary();
    if ($boundary === null) {
      $this->notify->all('message', 'DEBUG undo: nothing to take back', []);
      return;
    }

    $targetState = Log::getStateBeforeMove(Log::getFirstMoveIdAfter($boundary));

    Log::revertTo($boundary);
    Config::fetch();

    if (in_array($targetState['id'] ?? null, [States::ST_START_ASSIGNMENT, States::ST_ASSIGN_CHARACTERS])) {
      // Re-entering re-activates everybody and initializes their private states, then drop who had already finished
      $this->gamestate->jumpToState(States::ST_START_ASSIGNMENT);
      if (!is_null($targetState['multiactive'])) {
        $this->gamestate->setPlayersMultiactive($targetState['multiactive'], '', true);
      }
    } else {
      Engine::boot();
      $next = Engine::proceed(false, true);
      if (is_int($next) || is_string($next)) {
        $this->gamestate->jumpToState($next);
      }
    }
    Log::mergeIntoPreviousMove($boundary);

    $current = $this->gamestate->getCurrentMainState();
    $actual = $current?->name ?? ($current ? (new \ReflectionClass($current))->getShortName() : '?');
    if (is_null($targetState)) {
      $message = 'DEBUG undo: took back the last move, now in ${actual} (could not check: no state found in gamelog before that move)';
    } elseif ($targetState['id'] === $this->gamestate->getCurrentMainStateId()) {
      $message = 'DEBUG undo: took back the last move, back in ${actual}';
    } else {
      $message = 'DEBUG undo: took back the last move, but landed in ${actual} instead of ${expected} — state restore went wrong';
    }
    $this->notify->all('message', $message, [
      'actual' => $actual,
      'expected' => ($targetState['name'] ?? null) ?: ('state ' . ($targetState['id'] ?? '?')),
    ]);
  }

    /**
     * Jump to a state you want to test (by default, jump to next player state)
     */
    public function debug_goToState(int $state = 3)
    {
        $this->gamestate->jumpToState($state);
    }
}
