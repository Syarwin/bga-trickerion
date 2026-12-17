<?php

declare(strict_types=1);

namespace Bga\Games\trickerionlegendsofillusion\States\Actions;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\PossibleAction;
use Bga\GameFramework\UserException;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\AbstractNode;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\ActionStateWithRevert;
use Bga\Games\trickerionlegendsofillusion\Framework\TurnOrderManager;
use Bga\Games\trickerionlegendsofillusion\Game;
use Bga\Games\trickerionlegendsofillusion\Managers\Assignments;
use Bga\Games\trickerionlegendsofillusion\Managers\Characters;
use Bga\Games\trickerionlegendsofillusion\Managers\Players;
use Bga\Games\trickerionlegendsofillusion\Constants\States;
use Bga\Games\trickerionlegendsofillusion\Framework\Db\Log;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\Engine;
use Bga\Games\trickerionlegendsofillusion\Managers\DrawAssignmentCardsAction;
use Bga\Games\trickerionlegendsofillusion\Managers\LocationActions;
use Bga\Games\trickerionlegendsofillusion\Models\Character;

class PlaceCharacter extends ActionStateWithRevert
{
  function __construct(protected Game $game, protected ?AbstractNode $node = null)
  {
    parent::__construct(
      $game,
      node: $node,
      id: States::ST_PLACE_CHARACTER,
      type: StateType::ACTIVE_PLAYER,
      description: clienttranslate('${actplayer} must place a character'),
      descriptionMyTurn: clienttranslate('${you} must place a character'),
    );
  }

  private function isSkipped()
  {
    return count(Assignments::getAvailableAssignments(Players::getActiveId())) == 0;
  }

  public function onEnteringState(int $activePlayerId, array $args)
  {
    DrawAssignmentCardsAction::init(); //it needs to be reset at the beginning of each placement
    $remainingUnassignedCharacters = count(Assignments::getAvailableAssignments());
    if ($remainingUnassignedCharacters == 0) {
      $this->bga->notify->all('message', clienttranslate('Players placed all of their characters.'), []);
      return TurnOrderManager::end('turn');
    }

    if ($this->isSkipped()) {
      $this->bga->notify->all('message', clienttranslate('${player_name} has no available characters and is skipped.'), [
        'player_id' => $activePlayerId,
      ]);

      return $this->resolve(['skipped' => true, 'automatic' => true]);
    }
  }

  public function getActionArgs(int $activePlayerId): array
  {
    // private: with the P20 prophecy these cards are still hidden from the opponents
    return [
      '_private' => [
        'active' => ['availableAssignments' => Assignments::getAvailableAssignments($activePlayerId)],
      ],
    ];
  }

  #[PossibleAction]
  public function actPlace(int $characterId, string $locationId, int $activePlayerId)
  {
    Log::step();
    $character = Characters::get($characterId);

    if ($character->getPlayerId() !== $activePlayerId) {
      throw new UserException('You can only place your own characters');
    }

    $assignment = $character->getAssignmentCard();

    $availableAssignments = array_map(function ($availableAssignment) {
      return $availableAssignment['assignment'];
    }, Assignments::getAvailableAssignments($activePlayerId));

    if (!in_array($assignment, $availableAssignments)) {
      throw new UserException('You can only place a character with a valid assignment card');
    }

    if (!in_array($locationId, $character->getPossibleLocations($assignment->getBoardLocation()))) {
      throw new UserException('This character cannot be placed on this location');
    }

    if (Assignments::isRevealAsYouPlay()) {
      $assignment->setLocation(Assignments::LOCATION_ASSIGNED_FACEUP);
      $this->bga->notify->all('assignmentsRevealed', clienttranslate('${player_name} reveals an assignment card: ${assignment_name}'), [
        'player_id' => $activePlayerId,
        'assignments' => [$assignment],
        'assignment_name' => $assignment->getName(),
        'i18n' => ['assignment_name'],
      ]);
    }

    $character->setLocation($locationId);
    LocationActions::resolvePlaceCharacter($character, $locationId);

    return $this->resolve(['characterId' => $characterId, 'locationId' => $locationId]);
  }

  #[PossibleAction]
  public function actLeaveIdle(int $characterId, int $activePlayerId)
  {
    Log::step();
    $revealAsYouPlay = Assignments::isRevealAsYouPlay();
    $assignment = Assignments::getFiltered($activePlayerId, Assignments::getPlaceableLocation())
      ->where('state', $characterId)
      ->first();

    if (is_null($assignment)) {
      throw new UserException('You can only leave idle a character that is waiting to be placed');
    }

    // Normally the card is turned face down; in reveal-as-you-play it was never revealed, so it is parked instead
    $assignment->setLocation($revealAsYouPlay ? Assignments::LOCATION_ASSIGNED_IDLE : Assignments::LOCATION_ASSIGNED_FACEDOWN);

    $this->bga->notify->all('characterIdled', clienttranslate('${player_name} leaves ${character} idle'), [
      'player_id' => $activePlayerId,
      'character' => Characters::get($characterId),
      // an unrevealed card must stay secret
      'assignment' => $revealAsYouPlay ? null : $assignment,
    ]);

    return $this->resolve(['idleCharacterId' => $characterId]);
  }
}
