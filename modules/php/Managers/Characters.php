<?php

namespace Bga\Games\trickerionlegendsofillusion\Managers;

use Bga\Games\trickerionlegendsofillusion\Framework\Db\CachedPieces;
use Bga\Games\trickerionlegendsofillusion\Framework\Db\Collection;
use Bga\Games\trickerionlegendsofillusion\Game;
use Bga\Games\trickerionlegendsofillusion\Models\Assignment;
use Bga\Games\trickerionlegendsofillusion\Models\Character;

class Characters extends CachedPieces
{
  protected static ?Collection $datas = null;
  protected static string $table = 'character';
  protected static string $prefix = 'character_';
  protected static array $customFields = ['player_id', 'character_type', 'character_idle_location'];
  protected static bool $autoIncrement = true;
  protected static bool $autoremovePrefix = false;
  protected static bool $autoreshuffle = false;
  protected static array $autoreshuffleCustom = [];

  public static function autoreshuffleListener(string $location) {}

  public static function cast(array $raw): Character
  {
    return new Character($raw);
  }

  public static function getUiData($playerId = null): array
  {
    return [
      'supply' => self::getInLocation(self::LOCATION_SUPPLY)->toArray(),
      'visible' => self::getInLocation(self::LOCATION_BOARD_ANY)->merge(self::getInLocation(self::LOCATION_IDLE_ANY))->toArray(),
      'hiredSpecialists' => Players::getAll()->map(function ($player) {
        return self::getFiltered($player->id)
          ->if('specialist')
          ->whereNot('location', [self::LOCATION_SUPPLY, self::LOCATION_INCOMING])
          ->map(fn($character) => $character->getType())
          ->toArray();
      }),
    ];
  }

  /*
  ███████╗███████╗████████╗██╗   ██╗██████╗
  ██╔════╝██╔════╝╚══██╔══╝██║   ██║██╔══██╗
  ███████╗█████╗     ██║   ██║   ██║██████╔╝
  ╚════██║██╔══╝     ██║   ██║   ██║██╔═══╝
  ███████║███████╗   ██║   ╚██████╔╝██║
  ╚══════╝╚══════╝   ╚═╝    ╚═════╝ ╚═╝
  */

  /* Creation of the cards */
  public static function setupNewGame()
  {
    $characters = [];
    foreach (Players::getAll() as $playerId => $_) {
      foreach (
        [
          Character::TYPE_MAGICIAN,
          Character::TYPE_ENGINEER,
          Character::TYPE_MANAGER,
          Character::TYPE_ASSISTANT,
          Character::TYPE_APPRENTICE,
        ]
        as $type
      ) {
        $characters[] = [
          'player_id' => $playerId,
          'character_type' => $type,
          'nbr' => $type === Character::TYPE_APPRENTICE ? 4 : 1,
          'character_idle_location' => Character::getCharacterIdleLocation($type, $playerId),
        ];
      }
    }

    // Create the characters
    self::create($characters, self::LOCATION_SUPPLY, 0);

    foreach (Players::getAll() as $playerId => $_) {
      self::getFiltered($playerId, self::LOCATION_SUPPLY, Character::TYPE_MAGICIAN)
        ->first()
        ->setLocation(self::LOCATION_IDLE_PLAYER_BOARD);

      self::getFiltered($playerId, self::LOCATION_SUPPLY, Character::TYPE_APPRENTICE)
        ->first()
        ->setLocation(self::LOCATION_IDLE_APPRENTICE_1);
    }
  }

  /*
    ██╗  ██╗███████╗██╗     ██████╗ ███████╗██████╗ ███████╗
    ██║  ██║██╔════╝██║     ██╔══██╗██╔════╝██╔══██╗██╔════╝
    ███████║█████╗  ██║     ██████╔╝█████╗  ██████╔╝███████╗
    ██╔══██║██╔══╝  ██║     ██╔═══╝ ██╔══╝  ██╔══██╗╚════██║
    ██║  ██║███████╗███████╗██║     ███████╗██║  ██║███████║
    ╚═╝  ╚═╝╚══════╝╚══════╝╚═╝     ╚══════╝╚═╝  ╚═╝╚══════╝

    */

  public static function hire(string $type, int $playerId, string $location, bool $isSetup = false)
  {
    $character = self::getFiltered($playerId, Characters::LOCATION_SUPPLY, $type)->first();

    // Set the idle location based on where the character is being placed
    // Computed while the character is still in the supply, so it doesn't count as occupying a slot
    $idleLocation = Character::getCharacterIdleLocation($type, $playerId);
    if ($isSetup && $location == Characters::LOCATION_IDLE_ASSISTANT_BOARD) {
      $idleLocation = $location;
    }
    $character->setLocation($location);
    $character->setIdleLocation($idleLocation);

    Game::get()->bga->notify->all('characterHired', clienttranslate('${player_name} hires ${character}'), [
      'player_id' => $playerId,
      'character' => $character,
    ]);
  }

  public static function getPossibleLocations($type, $boardLocation)
  {
    $locations = [
      Assignment::BOARD_LOCATION_DOWNTOWN => [
        self::LOCATION_BOARD_DOWNTOWN_1,
        self::LOCATION_BOARD_DOWNTOWN_2,
        self::LOCATION_BOARD_DOWNTOWN_3,
        self::LOCATION_BOARD_DOWNTOWN_4,
      ],
      Assignment::BOARD_LOCATION_MARKET_ROW => [
        self::LOCATION_BOARD_MARKET_ROW_1,
        self::LOCATION_BOARD_MARKET_ROW_2,
        self::LOCATION_BOARD_MARKET_ROW_3,
        self::LOCATION_BOARD_MARKET_ROW_4,
      ],
      Assignment::BOARD_LOCATION_THEATER =>
        $type == Character::TYPE_MAGICIAN
          ? [
            self::LOCATION_BOARD_THEATER_THURSDAY_BASIC_1,
            self::LOCATION_BOARD_THEATER_THURSDAY_BASIC_2,
            self::LOCATION_BOARD_THEATER_THURSDAY_MAGICIAN,
            self::LOCATION_BOARD_THEATER_FRIDAY_BASIC_1,
            self::LOCATION_BOARD_THEATER_FRIDAY_BASIC_2,
            self::LOCATION_BOARD_THEATER_FRIDAY_MAGICIAN,
            self::LOCATION_BOARD_THEATER_SATURDAY_BASIC_1,
            self::LOCATION_BOARD_THEATER_SATURDAY_BASIC_2,
            self::LOCATION_BOARD_THEATER_SATURDAY_MAGICIAN,
            self::LOCATION_BOARD_THEATER_SUNDAY_BASIC_1,
            self::LOCATION_BOARD_THEATER_SUNDAY_BASIC_2,
            self::LOCATION_BOARD_THEATER_SUNDAY_MAGICIAN,
          ]
          : [
            self::LOCATION_BOARD_THEATER_THURSDAY_BASIC_1,
            self::LOCATION_BOARD_THEATER_THURSDAY_BASIC_2,
            self::LOCATION_BOARD_THEATER_FRIDAY_BASIC_1,
            self::LOCATION_BOARD_THEATER_FRIDAY_BASIC_2,
            self::LOCATION_BOARD_THEATER_SATURDAY_BASIC_1,
            self::LOCATION_BOARD_THEATER_SATURDAY_BASIC_2,
            self::LOCATION_BOARD_THEATER_SUNDAY_BASIC_1,
            self::LOCATION_BOARD_THEATER_SUNDAY_BASIC_2,
          ],
      Assignment::BOARD_LOCATION_WORKSHOP => [self::LOCATION_BOARD_WORKSHOP_1, self::LOCATION_BOARD_WORKSHOP_2],
      Assignment::BOARD_LOCATION_DARK_ALLEY => [
        self::LOCATION_BOARD_DARK_ALLEY_1,
        self::LOCATION_BOARD_DARK_ALLEY_2,
        self::LOCATION_BOARD_DARK_ALLEY_3,
        self::LOCATION_BOARD_DARK_ALLEY_4,
      ],
    ][$boardLocation];

    return new Collection($locations);
  }

  // 2-3 player rules: two or one +1 Action Point slots are not used (same slots Board.ts leaves out)
  public static function isBlockedLocation($location): bool
  {
    $minPlayers = match ($location) {
      self::LOCATION_BOARD_DOWNTOWN_2, self::LOCATION_BOARD_MARKET_ROW_2, self::LOCATION_BOARD_DARK_ALLEY_2 => 3,
      self::LOCATION_BOARD_DOWNTOWN_3, self::LOCATION_BOARD_MARKET_ROW_3, self::LOCATION_BOARD_DARK_ALLEY_3 => 4,
      default => 0,
    };

    return Players::count() < $minPlayers;
  }

  public static function isTheaterLocation($location)
  {
    return in_array($location, [
      self::LOCATION_BOARD_THEATER_THURSDAY_BASIC_1,
      self::LOCATION_BOARD_THEATER_THURSDAY_BASIC_2,
      self::LOCATION_BOARD_THEATER_THURSDAY_MAGICIAN,
      self::LOCATION_BOARD_THEATER_FRIDAY_BASIC_1,
      self::LOCATION_BOARD_THEATER_FRIDAY_BASIC_2,
      self::LOCATION_BOARD_THEATER_FRIDAY_MAGICIAN,
      self::LOCATION_BOARD_THEATER_SATURDAY_BASIC_1,
      self::LOCATION_BOARD_THEATER_SATURDAY_BASIC_2,
      self::LOCATION_BOARD_THEATER_SATURDAY_MAGICIAN,
      self::LOCATION_BOARD_THEATER_SUNDAY_BASIC_1,
      self::LOCATION_BOARD_THEATER_SUNDAY_BASIC_2,
      self::LOCATION_BOARD_THEATER_SUNDAY_MAGICIAN,
    ]);
  }

  public static function isWorkshopLocation($location)
  {
    return in_array($location, [self::LOCATION_BOARD_WORKSHOP_1, self::LOCATION_BOARD_WORKSHOP_2]);
  }

  private static function getLocationDay($location)
  {
    if (!self::isTheaterLocation($location)) {
      return null;
    }

    return explode('-', $location)[2];
  }

  public static function getTheaterPlayerForDay($location)
  {
    if (!self::isTheaterLocation($location)) {
      return null;
    }

    $day = self::getLocationDay($location);
    $character = self::getInLocation(self::LOCATION_BOARD_DAY_ANY($day))->first();

    return is_null($character) ? null : $character->getPlayerId();
  }

  public static function getTheaterDayForPlayer($playerId)
  {
    $character = self::getFiltered($playerId, self::LOCATION_BOARD_THEATER_ANY)->first();

    if ($character === null) {
      return null;
    }

    return self::getLocationDay($character->getLocation());
  }

  public static function getPerformingPlayers()
  {
    return Characters::getAll()
      ->where('location', self::LOCATION_BOARD_THEATER_MAGICIAN)
      ->reduce(function ($carry, $character) {
        if ($character->getType() === Character::TYPE_MAGICIAN) {
          $day = self::getLocationDay($character->getLocation());
          $carry[$day] = $character->getPlayerId();
        }
        return $carry;
      }, []);
  }

  public static function return()
  {
    $allCharacters = self::getAll()
      ->whereNot('location', self::LOCATION_SUPPLY)
      ->forEach(function ($character) {
        $character->setLocation($character->getIdleLocation());
      });

    Game::get()->bga->notify->all('charactersReturned', clienttranslate('All characters return to respective players\' boards'), [
      'characters' => $allCharacters->toArray(),
    ]);
  }

  public static function payWages()
  {
    $playerCharacters = self::getAll()
      ->whereNot('location', self::LOCATION_SUPPLY)
      ->whereNot('location', self::LOCATION_IDLE_ANY)
      ->group('playerId');

    $playerCharacters->forEach(function ($characters, $playerId) {
      $totalWages = 0;
      foreach ($characters as $character) {
        $totalWages += $character->getWage(true);
      }

      $player = Players::get($playerId);
      // Rule: a player who cannot pay loses 2 Fame per unpaid Coin, to a minimum of 0.
      $paid = max(0, min($player->getCoins(), $totalWages));
      $unpaid = $totalWages - $paid;

      $player->payCoins(
        $paid,
        clienttranslate('${player_name} pays ${abs_coins} for wages for ${characterCount} characters'),
        [
          'characterCount' => count($characters),
        ],
      );

      if ($unpaid > 0) {
        $fameLoss = min(2 * $unpaid, max(0, $player->getScore()));
        if ($fameLoss > 0) {
          $player->addFame(-$fameLoss, true);
        }
        Game::get()->bga->notify->all(
          'message',
          clienttranslate('${player_name} cannot pay ${unpaid} coin(s) of wages and loses ${fameLoss} <fame>'),
          [
            'player_id' => $playerId,
            'player_name' => $player->getName(),
            'unpaid' => $unpaid,
            'fameLoss' => $fameLoss,
          ],
        );
      }
    });
  }

  public static function getLocationActionPoints($location)
  {
    return match ($location) {
      self::LOCATION_BOARD_DOWNTOWN_1, self::LOCATION_BOARD_MARKET_ROW_1, self::LOCATION_BOARD_DARK_ALLEY_1 => 2,

      self::LOCATION_BOARD_DOWNTOWN_2,
      self::LOCATION_BOARD_DOWNTOWN_3,
      self::LOCATION_BOARD_MARKET_ROW_2,
      self::LOCATION_BOARD_MARKET_ROW_3,
      self::LOCATION_BOARD_DARK_ALLEY_2,
      self::LOCATION_BOARD_DARK_ALLEY_3,
      self::LOCATION_BOARD_THEATER_THURSDAY_BASIC_1,
      self::LOCATION_BOARD_THEATER_THURSDAY_BASIC_2,
      self::LOCATION_BOARD_THEATER_THURSDAY_MAGICIAN
        => 1,

      self::LOCATION_BOARD_WORKSHOP_1,
      self::LOCATION_BOARD_WORKSHOP_2,
      self::LOCATION_BOARD_DOWNTOWN_4,
      self::LOCATION_BOARD_MARKET_ROW_4,
      self::LOCATION_BOARD_DARK_ALLEY_4,
      self::LOCATION_BOARD_THEATER_FRIDAY_BASIC_1,
      self::LOCATION_BOARD_THEATER_FRIDAY_BASIC_2,
      self::LOCATION_BOARD_THEATER_FRIDAY_MAGICIAN,
      self::LOCATION_BOARD_THEATER_SATURDAY_BASIC_1,
      self::LOCATION_BOARD_THEATER_SATURDAY_BASIC_2,
      self::LOCATION_BOARD_THEATER_SATURDAY_MAGICIAN
        => 0,

      self::LOCATION_BOARD_THEATER_SUNDAY_BASIC_1,
      self::LOCATION_BOARD_THEATER_SUNDAY_BASIC_2,
      self::LOCATION_BOARD_THEATER_SUNDAY_MAGICIAN
        => -1,

      default => 0,
    };
  }

  public static function isAssistantApprenticeSlotAvailable($playerId)
  {
    $isApprenticeOnAssistantBoard =
      self::getFiltered($playerId)->where('idleLocation', self::LOCATION_IDLE_ASSISTANT_BOARD)->count() > 0;

    return !$isApprenticeOnAssistantBoard;
  }

  /*
     ██████╗ ██████╗ ███╗   ██╗████████╗ █████╗ ███╗   ██╗████████╗███████╗
    ██╔════╝██╔═══██╗████╗  ██║██╔════╝╚══██╔══╝██╔══██╗████╗  ██║╚══██╔══╝██╔════╝
    ██║     ██║   ██║██╔██╗ ██║███████╗   ██║   ███████║██╔██╗ ██║   ██║   ███████╗
    ██║     ██║   ██║██║╚██╗██║╚════██║   ██║   ██╔══██║██║╚██╗██║   ██║   ╚════██║
    ╚██████╗╚██████╔╝██║ ╚████║███████║   ██║   ██║  ██║██║ ╚████║   ██║   ███████║
    ╚═════╝ ╚═════╝ ╚═╝  ╚═══╝╚══════╝   ╚═╝   ╚═╝  ╚═╝╚═╝  ╚═══╝   ╚═╝   ╚══════╝

    */

  const LOCATION_SUPPLY = 'supply';
  const LOCATION_INCOMING = 'incoming';

  const LOCATION_IDLE_ANY = 'idle-%';
  const LOCATION_IDLE_PLAYER_BOARD = 'idle-player-board';
  const LOCATION_IDLE_APPRENTICE_1 = 'idle-apprentice-1';
  const LOCATION_IDLE_APPRENTICE_2 = 'idle-apprentice-2';
  const LOCATION_IDLE_APPRENTICE_3 = 'idle-apprentice-3';
  const LOCATION_IDLE_MANAGER_BOARD = 'idle-manager-board';
  const LOCATION_IDLE_ASSISTANT_BOARD = 'idle-assistant-board';
  const LOCATION_IDLE_ENGINEER_BOARD = 'idle-engineer-board';

  /**
   * Where a newly hired apprentice would idle: the first free slot of the Player Board, else the
   * Assistant's Board Extension slot (when the player has an Assistant and no apprentice is there).
   * Null when there is none: two apprentices never share a slot, so no more can be hired.
   */
  public static function getFreeApprenticeSlot(int $playerId): ?string
  {
    // Idle location, not the current one: an apprentice out on the board keeps its slot
    $hired = self::getFiltered($playerId)->filter(fn($character) => $character->getLocation() !== self::LOCATION_SUPPLY);
    $takenSlots = $hired->map(fn($character) => $character->getIdleLocation())->toArray();

    $slots = [self::LOCATION_IDLE_APPRENTICE_1, self::LOCATION_IDLE_APPRENTICE_2, self::LOCATION_IDLE_APPRENTICE_3];
    foreach ($slots as $slot) {
      if (!in_array($slot, $takenSlots)) {
        return $slot;
      }
    }

    // The Assistant itself also idles on its board, so only an apprentice there takes the slot
    $hasAssistant = $hired->where('type', Character::TYPE_ASSISTANT)->count() > 0;
    $apprenticeOnAssistantBoard =
      $hired->where('type', Character::TYPE_APPRENTICE)->where('idleLocation', self::LOCATION_IDLE_ASSISTANT_BOARD)->count() > 0;
    if ($hasAssistant && !$apprenticeOnAssistantBoard) {
      return self::LOCATION_IDLE_ASSISTANT_BOARD;
    }

    return null;
  }

  const LOCATION_BOARD_ANY = 'board-%';

  const LOCATION_BOARD_DOWNTOWN_1 = 'board-downtown-1';
  const LOCATION_BOARD_DOWNTOWN_2 = 'board-downtown-2';
  const LOCATION_BOARD_DOWNTOWN_3 = 'board-downtown-3';
  const LOCATION_BOARD_DOWNTOWN_4 = 'board-downtown-4';
  const LOCATION_BOARD_MARKET_ROW_1 = 'board-market-row-1';
  const LOCATION_BOARD_MARKET_ROW_2 = 'board-market-row-2';
  const LOCATION_BOARD_MARKET_ROW_3 = 'board-market-row-3';
  const LOCATION_BOARD_MARKET_ROW_4 = 'board-market-row-4';
  const LOCATION_BOARD_THEATER_THURSDAY_BASIC_1 = 'board-theater-thursday-basic-1';
  const LOCATION_BOARD_THEATER_THURSDAY_BASIC_2 = 'board-theater-thursday-basic-2';
  const LOCATION_BOARD_THEATER_THURSDAY_MAGICIAN = 'board-theater-thursday-magician';
  const LOCATION_BOARD_THEATER_FRIDAY_BASIC_1 = 'board-theater-friday-basic-1';
  const LOCATION_BOARD_THEATER_FRIDAY_BASIC_2 = 'board-theater-friday-basic-2';
  const LOCATION_BOARD_THEATER_FRIDAY_MAGICIAN = 'board-theater-friday-magician';
  const LOCATION_BOARD_THEATER_SATURDAY_BASIC_1 = 'board-theater-saturday-basic-1';
  const LOCATION_BOARD_THEATER_SATURDAY_BASIC_2 = 'board-theater-saturday-basic-2';
  const LOCATION_BOARD_THEATER_SATURDAY_MAGICIAN = 'board-theater-saturday-magician';
  const LOCATION_BOARD_THEATER_SUNDAY_BASIC_1 = 'board-theater-sunday-basic-1';
  const LOCATION_BOARD_THEATER_SUNDAY_BASIC_2 = 'board-theater-sunday-basic-2';
  const LOCATION_BOARD_THEATER_SUNDAY_MAGICIAN = 'board-theater-sunday-magician';
  const LOCATION_BOARD_THEATER_ANY = 'board-theater-%';
  const LOCATION_BOARD_THEATER_MAGICIAN = 'board-theater-%-magician';
  public static function LOCATION_BOARD_DAY_ANY($day)
  {
    return "board-theater-{$day}-%";
  }
  const LOCATION_BOARD_WORKSHOP_1 = 'board-workshop-1';
  const LOCATION_BOARD_WORKSHOP_2 = 'board-workshop-2';
  const LOCATION_BOARD_DARK_ALLEY_1 = 'board-dark-alley-1';
  const LOCATION_BOARD_DARK_ALLEY_2 = 'board-dark-alley-2';
  const LOCATION_BOARD_DARK_ALLEY_3 = 'board-dark-alley-3';
  const LOCATION_BOARD_DARK_ALLEY_4 = 'board-dark-alley-4';
}
