<?php

declare(strict_types=1);

namespace Bga\Games\trickerionlegendsofillusion\States\Flow;

use Bga\Games\trickerionlegendsofillusion\Managers\Globals;
use Bga\GameFramework\StateType;
use Bga\GameFramework\States\GameState;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\Engine;
use Bga\Games\trickerionlegendsofillusion\Framework\TurnOrderManager;
use Bga\Games\trickerionlegendsofillusion\Game;
use Bga\Games\trickerionlegendsofillusion\Managers\Assignments;
use Bga\Games\trickerionlegendsofillusion\Managers\Players;
use Bga\Games\trickerionlegendsofillusion\Constants\States;
use Bga\Games\trickerionlegendsofillusion\States\Actions\PlaceCharacter;

class PlaceCharacters extends GameState
{
  function __construct(protected Game $game)
  {
    parent::__construct($game, id: States::ST_PLACE_CHARACTERS, type: StateType::GAME, updateGameProgression: true);
  }

  function onEnteringState(int $activePlayerId)
  {
    Globals::setTurnProgress(35);
    if (Assignments::isRevealAsYouPlay()) {
      // cards stay face down; each one is revealed in PlaceCharacter right before its Character is placed
      $this->notify->all('message', clienttranslate('Because of the active Prophecy, assignment cards stay hidden and are revealed one by one when placed'), []);
      return $this->startTurnOrder();
    }

    //reveal characters
    $revealedAssignments = Assignments::getInLocation(Assignments::LOCATION_ASSIGNED_FACEDOWN)->update(
      'location',
      Assignments::LOCATION_ASSIGNED_FACEUP,
    );

    $this->notify->all('assignmentsRevealed', clienttranslate('All assignment cards are revealed'), [
      'assignments' => $revealedAssignments->toArray(),
    ]);

    return $this->startTurnOrder();
  }

  private function startTurnOrder()
  {
    //start initiative turn order
    return TurnOrderManager::launch(
      'turn',
      Players::getOrderByInitiative(),
      [self::class, 'startPlaceCharacterTurn'],
      PerformancePhase::class,
      true,
    );
  }

  public static function startPlaceCharacterTurn()
  {
    Game::get()->giveExtraTime(Players::getActiveId());
    $node = [
      'state' => PlaceCharacter::class,
    ];

    Engine::setup($node, ['order' => 'turn']);
    return Engine::proceed();
  }
}
