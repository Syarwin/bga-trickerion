<?php

declare(strict_types=1);

namespace Bga\Games\trickerionlegendsofillusion\States\Actions;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\PossibleAction;
use Bga\GameFramework\UserException;
use Bga\Games\trickerionlegendsofillusion\Framework\Db\Log;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\AbstractNode;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\ActionStateWithRevert;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\Engine;
use Bga\Games\trickerionlegendsofillusion\Game;
use Bga\Games\trickerionlegendsofillusion\Managers\Components;
use Bga\Games\trickerionlegendsofillusion\Managers\Globals;
use Bga\Games\trickerionlegendsofillusion\Managers\Players;
use Bga\Games\trickerionlegendsofillusion\Models\Component;
use Bga\Games\trickerionlegendsofillusion\Models\Player;
use Bga\Games\trickerionlegendsofillusion\Constants\States;

class PickComponents extends ActionStateWithRevert
{
  function __construct(protected Game $game, protected ?AbstractNode $node = null)
  {
    parent::__construct(
      $game,
      node: $node,
      id: States::ST_PICK_COMPONENTS,
      type: StateType::ACTIVE_PLAYER,
      description: clienttranslate(
        '${actplayer} must choose free components for their ${location} (value left: ${remainingValue} of ${totalValue})',
      ),
      descriptionMyTurn: clienttranslate(
        '${you} must choose free components for your ${location} (value left: ${remainingValue} of ${totalValue})',
      ),
    );
  }

  public function getDescription()
  {
    return clienttranslate('Pick components');
  }

  public function getActionArgs(int $activePlayerId): array
  {
    $pickingComponents = Globals::getPickingComponents();
    $totalPickedValue = 0;
    foreach ($pickingComponents as $component) {
      $totalPickedValue += Component::getCostValue($component);
    }

    $totalValue = $this->getNodeArgs('totalValue', 2);
    $location = $this->getNodeArgs('location', Components::LOCATION_PLAYER_BOARD);
    // Components of the same type share one pile: no pick of a type that is already on the other board
    $typesOnOtherBoard = Components::getFiltered($activePlayerId)
      ->whereNot('count', 0)
      ->whereNot('location', $location)
      ->map(fn($component) => $component->getType())
      ->toArray();
    $pickableTypes = array_values(array_diff(Components::getAllComponents(), $typesOnOtherBoard));

    $args = [
      'totalValue' => $totalValue,
      'remainingValue' => $totalValue - $totalPickedValue,
      'availableComponents' => Components::getAffordableComponents($totalValue - $totalPickedValue, $pickableTypes),
      'location' => Components::getLocationName($location),
      'i18n' => ['location'],
    ];
    return $args;
  }

  /**
   * Player must resolve the choice.
   *
   * @throws UserException
   */
  #[PossibleAction]
  public function actPickComponent(int $activePlayerId, string $component)
  {
    Log::step();
    $pickingComponents = Globals::getPickingComponents();

    $availableComponents = $this->getActionArgs($activePlayerId)['availableComponents'];

    if (!in_array($component, $availableComponents, true)) {
      throw new UserException(clienttranslate('You cannot pick this component'));
    }

    $pickingComponents[] = $component;
    Globals::setPickingComponents($pickingComponents);

    $totalPickedValue = 0;
    foreach ($pickingComponents as $component) {
      $totalPickedValue += Component::getCostValue($component);
    }

    $totalValue = $this->getNodeArgs('totalValue', 2);

    if ($totalPickedValue >= $totalValue) {
      return $this->actDone($activePlayerId);
    }

    return Engine::proceed();
  }

  #[PossibleAction]
  public function actDone(int $activePlayerId)
  {
    Log::step();
    $pickingComponents = Globals::getPickingComponents();

    /** @var Player $player */
    $player = Players::get($activePlayerId);

    $location = $this->getNodeArgs('location', Components::LOCATION_PLAYER_BOARD);

    foreach ($pickingComponents as $component) {
      $player->incComponent($component, 1, $location);
    }
    Globals::setPickingComponents([]);

    return $this->resolve(['components' => $pickingComponents]);
  }
}
