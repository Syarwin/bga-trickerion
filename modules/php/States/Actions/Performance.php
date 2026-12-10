<?php

declare(strict_types=1);

namespace Bga\Games\trickerionlegendsofillusion\States\Actions;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\PossibleAction;
use Bga\GameFramework\UserException;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\AbstractNode;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\ActionStateWithRevert;
use Bga\Games\trickerionlegendsofillusion\Game;
use Bga\Games\trickerionlegendsofillusion\Managers\Performances;
use Bga\Games\trickerionlegendsofillusion\Managers\TrickMarkers;
use Bga\Games\trickerionlegendsofillusion\Constants\States;
use Bga\Games\trickerionlegendsofillusion\Framework\Db\Log;

class Performance extends ActionStateWithRevert
{
  function __construct(protected Game $game, protected ?AbstractNode $node = null)
  {
    parent::__construct(
      $game,
      node: $node,
      id: States::ST_PERFORMANCE,
      type: StateType::ACTIVE_PLAYER,
      description: clienttranslate('${actplayer} must choose a performance to perform for ${day}'),
      descriptionMyTurn: clienttranslate('${you} must choose a performance to perform for ${day}'),
    );
  }

  /** Active performances that carry at least one Trick marker of the given player. */
  private function getPerformablePerformances(int $playerId): array
  {
    return Performances::getInLocation(Performances::LOCATION_ACTIVE)
      ->filter(fn($performance) => TrickMarkers::getOnPerformance($performance->getId())->where('playerId', $playerId)->count() > 0)
      ->toArray();
  }

  public function onEnteringState(int $activePlayerId)
  {
    $skip = $this->getNodeArgs('skip') ?? false;
    if (!$skip && empty($this->getPerformablePerformances($activePlayerId))) {
      $this->bga->notify->all('message', clienttranslate('${player_name} has no Trick markers on any Performance card and cannot perform for ${day}'), [
        'player_id' => $activePlayerId,
        'day' => $this->getNodeArgs('day'),
      ]);

      return $this->resolve(['skipped' => true, 'automatic' => true]);
    }
    if ($skip) {
      $this->bga->notify->all('message', clienttranslate('No player is performing for ${day}, skipping'), [
        'day' => $this->getNodeArgs('day'),
      ]);

      return $this->resolve(['skipped' => true, 'automatic' => true]);
    }
  }

  public function getActionArgs(int $activePlayerId): array
  {
    $args = [
      'day' => $this->getNodeArgs('day'),
      'availablePerformances' => $this->getPerformablePerformances($activePlayerId),
    ];
    return $args;
  }

  /**
   * Player must resolve the choice.
   *
   * @throws UserException
   */
  #[PossibleAction]
  public function actSelectPerformance(int $activePlayerId, int $performanceId, array $args)
  {
    Log::step();
    $performance = Performances::get($performanceId);
    if (!in_array($performance, $args['availablePerformances'])) {
      throw new UserException(clienttranslate('This performance is not available'));
    }
    $this->bga->notify->all('performanceChosen', clienttranslate('${player_name} chooses performance ${performance}'), [
      'player_id' => $activePlayerId,
      'performance' => $performance,
    ]);

    $performance->perform($activePlayerId);

    return $this->resolve(['performanceId' => $performanceId]);
  }
}
