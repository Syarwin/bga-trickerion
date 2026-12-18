<?php

namespace Bga\Games\trickerionlegendsofillusion\Managers;

use Bga\Games\trickerionlegendsofillusion\Framework\Db\Collection;
use Bga\Games\trickerionlegendsofillusion\Game;
use Bga\Games\trickerionlegendsofillusion\Models\Player;

/*
 * Players manager : allows to easily access players ...
 *  a player is an instance of Player class
 */

class Players extends \Bga\Games\trickerionlegendsofillusion\Framework\Managers\Players
{
  protected static ?Collection $datas = null;
  protected static function cast(array $row): Player
  {
    return new \Bga\Games\trickerionlegendsofillusion\Models\Player($row);
  }

  public static function setupNewGame(array $players): void
  {
    parent::setupNewGame($players);
    // do custom setup by using self::getAll() or similar
    $turnOrder = self::getTurnOrder();
    $slots = self::getInitiativeSlots(count($turnOrder));
    foreach ($turnOrder as $i => $pId) {
      $player = self::get($pId);
      $initiative = $slots[$i];
      // 10 Coins in slot 1, +2 for every further slot (2 players: slots 1 and 3 -> 10 and 14)
      $player->incCoins(10 + 2 * ($initiative - 1));

      $player->setInitiative($initiative);

      $player->setColorName(self::getColorName($player->getColor()));
      $player->setShards(1);
      $player->setScore(5);
    }
  }

  private static function getColorName($color)
  {
    return $colorNames =
      [
        '60aaa1' => 'blue',
        'cf4a1f' => 'red',
        'cc7f17' => 'orange',
        '85902b' => 'green',
      ][$color] ?? 'unknown';
  }

  /** Initiative Order slots in use: 2 players only use the first and third slot */
  public static function getInitiativeSlots(int $playerCount): array
  {
    return $playerCount === 2 ? [1, 3] : range(1, $playerCount);
  }

  public static function getOrderByInitiative()
  {
    return self::getAll()->orderBy('initiative', 'ASC')->pluck('id')->toArray();
  }

  public static function adjustInitiative()
  {
    $slots = self::getInitiativeSlots(self::getAll()->count());
    $i = 0;
    $players = self::getAll()
      ->orderBy('initiative', 'DESC')
      ->orderBy('score', 'ASC')
      ->forEach(function ($player) use (&$i, $slots) {
        $player->setInitiative($slots[$i++]);
      });

    Game::get()->bga->notify->all('initiativeAdjusted', clienttranslate('New initiative order: ${players_names}'), [
      'players' => $players,
      'newInitiatives' => $players->pluck('initiative')->toAssoc(),
    ]);
  }

  public static function score($scoringFunction, $message, $limitScore = 20)
  {
    Game::get()->bga->notify->all('message', $message, []);
    self::getAll()->forEach(function ($player) use ($scoringFunction, $limitScore) {
      if (is_callable($scoringFunction)) {
        $score = $scoringFunction($player);
      } else {
        $score = $player->{$scoringFunction}();
      }

      if ($limitScore) {
        $score = min($score, $limitScore);
      }
      $player->addFame($score);
    });
  }
}
