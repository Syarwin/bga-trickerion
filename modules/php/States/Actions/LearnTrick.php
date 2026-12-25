<?php

declare(strict_types=1);

namespace Bga\Games\trickerionlegendsofillusion\States\Actions;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\PossibleAction;
use Bga\GameFramework\UserException;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\AbstractNode;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\ActionStateWithRevert;
use Bga\Games\trickerionlegendsofillusion\Game;
use Bga\Games\trickerionlegendsofillusion\Managers\Players;
use Bga\Games\trickerionlegendsofillusion\Managers\Tricks;
use Bga\Games\trickerionlegendsofillusion\Constants\States;
use Bga\Games\trickerionlegendsofillusion\Framework\Db\Log;
use Bga\Games\trickerionlegendsofillusion\Framework\Engine\Engine;
use Bga\Games\trickerionlegendsofillusion\Managers\Dice;
use Bga\Games\trickerionlegendsofillusion\Models\Character;
use Bga\Games\trickerionlegendsofillusion\Models\Player;
use Bga\Games\trickerionlegendsofillusion\Models\Trick;

class LearnTrick extends ActionStateWithRevert
{
  function __construct(protected Game $game, protected ?AbstractNode $node = null)
  {
    parent::__construct(
      $game,
      node: $node,
      id: States::ST_LEARN_TRICK,
      type: StateType::ACTIVE_PLAYER,
      description: clienttranslate('${actplayer} must learn a trick'),
      descriptionMyTurn: clienttranslate('${you} must learn a trick'),
    );
  }

  public function getCustomStateDescription()
  {
    if (!is_null($this->getNodeArgs('sourceName'))) {
      return [
        'description' => clienttranslate('${actplayer} must learn a trick (${sourceName})'),
        'descriptionMyTurn' => clienttranslate('${you} must learn a trick (${sourceName})'),
      ];
    }
    return null;
  }

  public function getDescription()
  {
    if (!is_null($this->getNodeArgs('sourceName'))) {
      return [
        'log' => clienttranslate('Learn a trick (${sourceName})'),
        'args' => [
          'sourceName' => $this->getNodeArgs('sourceName', ''),
        ],
      ];
    }
    return clienttranslate('Learn a trick');
  }

  public function isDoable(int $playerId): bool
  {
    return !is_null($this->getTargetLocation($playerId)) && !empty($this->getActionArgs($playerId)['availableTricks']);
  }

  /** Where the new Trick goes, null if the player has no empty Trick slot. */
  private function getTargetLocation(int $playerId): ?string
  {
    $location = $this->getNodeArgs('location');
    if (!is_null($location)) {
      return $location;
    }

    if (Tricks::getFiltered($playerId, Tricks::LOCATION_PLAYER_BOARD)->count() < 3) {
      return Tricks::LOCATION_PLAYER_BOARD;
    }

    $hasEngineerSlot =
      Players::get($playerId)->hasSpecialist(Character::TYPE_ENGINEER) &&
      Tricks::getFiltered($playerId, Tricks::LOCATION_ENGINEER_BOARD)->count() == 0;

    return $hasEngineerSlot ? Tricks::LOCATION_ENGINEER_BOARD : null;
  }

  /** Coins to pay for the Fame the player lacks to reach the Trick's Fame Threshold. */
  private function getThresholdCost(Trick $trick, Player $player): int
  {
    return max(0, $trick->getThreshold() - $player->getScore());
  }

  public function getActionArgs(int $activePlayerId): array
  {
    $player = Players::get($activePlayerId);
    $availableTricks = Tricks::getInLocation(Tricks::LOCATION_AVAILABLE);

    $availableCategories = $this->getNodeArgs('categories', Trick::getAllCategories());

    $useDice = $this->getNodeArgs('useDice', false);

    // The favourite category still costs a die, so it needs one that is not turned to 'x'
    $canTakeFavoriteCategory = $this->getNodeArgs('canTakeFavoriteCategory', false);
    if ($canTakeFavoriteCategory && (!$useDice || !empty(Dice::getDice(Dice::DICE_TYPE_TRICK)))) {
      $favoriteCategory = $player->getMagician()->getFavoriteTrickCategory();
      if (!in_array($favoriteCategory, $availableCategories)) {
        $availableCategories[] = $favoriteCategory;
      }
    }

    if ($useDice) {
      foreach (Dice::getDice(Dice::DICE_TYPE_TRICK) as $die) {
        if ($die == Dice::ANY) {
          $availableCategories = array_merge(Trick::getAllCategories(), $availableCategories);
        } else {
          $availableCategories[] = $die;
        }
      }
    }

    $availableTricks = $availableTricks->where('category', $availableCategories);

    // Matching Fame Thresholds: the missing Fame can be paid in Coins, but not during setup
    $maxCost = $this->getNodeArgs('canPayForThreshold', false) ? $player->getCoins() : 0;
    $availableTricks = $availableTricks->filter(fn($trick) => $this->getThresholdCost($trick, $player) <= $maxCost);

    $trickCosts = [];
    foreach ($availableTricks as $trick) {
      $trickCosts[$trick->getId()] = $this->getThresholdCost($trick, $player);
    }

    $args = [
      'availableTricks' => $availableTricks->toArray(),
      'trickCosts' => $trickCosts,
      'sourceName' => $this->getNodeArgs('sourceName'),
    ];
    return $args;
  }

  /**
   * Player must resolve the choice.
   *
   * @throws UserException
   */
  #[PossibleAction]
  public function actLearnTrick(int $activePlayerId, int $trickId)
  {
    Log::step();
    /* @var Trick $trick */
    $trick = Tricks::get($trickId);
    $availableTricks = $this->getActionArgs($activePlayerId)['availableTricks'];
    if (!in_array($trick, $availableTricks, true)) {
      throw new UserException(clienttranslate('You cannot take this trick.'));
    }

    $location = $this->getTargetLocation($activePlayerId);
    if (is_null($location)) {
      throw new UserException(clienttranslate('You have no empty Trick slot.'));
    }

    $player = Players::get($activePlayerId);
    $cost = $this->getThresholdCost($trick, $player);
    if ($cost > 0) {
      $player->payCoins($cost, clienttranslate('${player_name} pays ${abs_coins}${coin} to match the Fame Threshold'));
    }

    $trick->learnTrick($activePlayerId, $location);

    $useDice = $this->getNodeArgs('useDice', false);
    if ($useDice) {
      $allDice = Dice::getDice(Dice::DICE_TYPE_TRICK);
      $dice = array_values(
        array_filter($allDice, function ($die) use ($trick) {
          return $die == $trick->getCategory() || $die == Dice::ANY;
        }),
      );

      // Learned from the favourite category with no matching die: any remaining die can be turned to 'x'
      if (count($dice) == 0) {
        $dice = $allDice;
      }

      if (count($dice) == 1) {
        Dice::setDieUnavailable(Dice::DICE_TYPE_TRICK, $dice[0]);
      } else {
        Engine::insertAsChild([
          'state' => MakeDieUnavailable::class,
          'args' => [
            'dieType' => Dice::DICE_TYPE_TRICK,
            'sourceName' => clienttranslate('Learn Trick'),
          ],
        ]);
      }
    }

    return $this->resolve(['trickId' => $trickId]);
  }
}
