<?php
namespace Bga\Games\trickerionlegendsofillusion\Framework\Db;

use Bga\GameFramework\VisibleSystemException;
use Bga\Games\trickerionlegendsofillusion\Framework\Managers\Players;

/**
 * Class that allows to log DB change: useful for undo feature
 *
 * Associated DB table :
 *  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
 *  `move_id` int(10),
 *  `table` varchar(32) NOT NULL,
 *  `primary` varchar(32) NOT NULL,
 *  `type` varchar(32) NOT NULL,
 *  `affected` JSON,
 */

class Log extends WithGame
{
  private static $resetCallback = null;
  public static function setResetCallback($callback)
  {
    self::$resetCallback = $callback;
  }

  public static function enable()
  {
    self::$game->setGameStateValue('logging', 1);
  }

  public static function disable()
  {
    self::$game->setGameStateValue('logging', 0);
  }

  /**
   * Add an entry
   */
  public static function addEntry($entry)
  {
    if (isset($entry['affected'])) {
      $entry['affected'] = \json_encode($entry['affected']);
    }
    if (!isset($entry['table'])) {
      $entry['table'] = '';
    }
    if (!isset($entry['primary'])) {
      $entry['primary'] = '';
    }

    $entry['move_id'] = self::$game::getUniqueValueFromDB('SELECT global_value FROM global WHERE global_id = 3');
    $query = new QueryBuilder('log', null, 'id');
    return $query->insert($entry);
  }

  // Create a new checkpoint : anything before that checkpoint cannot be undo (unless in studio)
  public static function checkpoint()
  {
    self::clearUndoableStepNotifications();
    return self::addEntry(['type' => 'checkpoint']);
  }

  // Create a new step to allow undo step-by-step
  public static function step()
  {
    return self::addEntry(['type' => 'step']);
  }

  // Log the start of engine to allow "restart turn"
  public static function startEngine()
  {
    self::checkpoint();
    return self::addEntry(['type' => 'engine']);
  }

  // Find the last checkpoint
  public static function getLastCheckpoint($includeEngineStarts = false)
  {
    $query = new QueryBuilder('log', null, 'id');
    $query = $query->select(['id']);
    if ($includeEngineStarts) {
      $query = $query->whereIn('type', ['checkpoint', 'engine']);
    } else {
      $query = $query->where('type', 'checkpoint');
    }

    $log = $query->orderBy('id', 'DESC')->limit(1)->get()->first();

    return is_null($log) ? 1 : $log['id'];
  }

  // Find all the moments available to undo
  public static function getUndoableSteps($onlyIds = true)
  {
    $checkpoint = self::getLastCheckpoint();
    $query = new QueryBuilder('log', null, 'id');
    $logs = $query
      ->select(['id', 'move_id'])
      ->where('type', 'step')
      ->where('id', '>', $checkpoint)
      ->orderBy('id', 'DESC')
      ->get();
    return $onlyIds ? $logs->getIds() : $logs;
  }

  /**
   * Revert all the way to the last checkpoint or the last start of turn
   */
  public static function undoTurn()
  {
    $checkpoint = static::getLastCheckpoint(true);
    return self::revertTo($checkpoint);
  }

  /**
   * Revert to a given step (checking first that it exists)
   */
  public static function undoToStep($stepId)
  {
    $query = new QueryBuilder('log', null, 'id');
    $step = $query->where('id', '=', $stepId)->get()->first();
    if (is_null($step)) {
      throw new VisibleSystemException('Cant undo here');
    }

    self::revertTo($stepId - 1);
  }

  /**
   * Revert all the logged changes up to an id
   */
  public static function revertTo($id)
  {
    $query = new QueryBuilder('log', null, 'id');
    $logs = $query
      ->select(['id', 'table', 'primary', 'type', 'affected', 'move_id'])
      ->where('id', '>', $id)
      ->orderBy('id', 'DESC')
      ->get();

    $moveIds = [];
    foreach ($logs as $log) {
      // Marker rows carry no data; 'checkpoint' is only crossed by the Studio debug_undo
      if (in_array($log['type'], ['step', 'engine', 'checkpoint'])) {
        continue;
      }

      $log['affected'] = json_decode($log['affected'], true);
      $moveIds[] = intval($log['move_id']);

      foreach ($log['affected'] as $row) {
        $q = new QueryBuilder($log['table'], null, $log['primary']);
        if ($log['type'] != 'create') {
          foreach ($row as $key => $val) {
            if (is_string($val) && $val !== '' && $val[0] === '{') {
              // This looks like JSON, try to decode it
              $decoded = json_decode($val, true);
              if (json_last_error() === JSON_ERROR_NONE) {
                // Re-encode to get proper escaping
                $encoded = json_encode($decoded);
                $row[$key] = str_replace('\\', '\\\\', $encoded);
              }
            } elseif (isset($row[$key])) {
              $row[$key] = str_replace("'", "\\'", \stripcslashes($val));
            }
          }
        }

        // UNDO UPDATE -> NEW UPDATE
        if ($log['type'] == 'update') {
          $q->update($row)->run($row[$log['primary']]);
        }
        // UNDO DELETE -> CREATE
        elseif ($log['type'] == 'delete') {
          $q->insert($row);
        }
        // UNDO CREATE -> DELETE
        elseif ($log['type'] == 'create') {
          $q->delete()->run($row);
        }
      }
    }

    // Clear logs
    $query = new QueryBuilder('log', null, 'id');
    $query->where('id', '>', $id)->delete()->run();

    // Cancel the game notifications
    $query = new QueryBuilder('gamelog', null, 'gamelog_packet_id');
    $notifIds = [];
    if (!empty($moveIds)) {
      $packets = $query->whereIn('gamelog_move_id', $moveIds)->get();
      $notifIds = self::extractNotifIds($packets);
      self::$game->bga->notify->all('clearTurn', clienttranslate('${player_name} restarts their turn'), [
        'player' => Players::getCurrent(),
        'notifIds' => $notifIds,
      ]);
    }

    if (self::$resetCallback != null) {
      call_user_func(self::$resetCallback);
    }

    // Notify
    Players::getAll()->forEach(function ($player) {
      $data = self::$game->getAllDatas($player->getId());
      self::$game->bga->notify->player($player->getId(), 'refreshUI', '', [
        'data' => $data,
      ]);
    });

    // Force notif flush to be able to delete "restart turn" notif
    self::$game->sendNotifications();
    if (!empty($moveIds)) {
      // Delete notifications
      $query = new QueryBuilder('gamelog', null, 'gamelog_packet_id');
      $query->delete()->where('gamelog_move_id', '>=', min($moveIds))->run();
    }

    return $moveIds;
  }

  /**
   * Debug-only (DebugTrait::debug_undo()): revert boundary for "one move back" — the log id just before
   * the first row of the most recent move that changed game state. A player action and the
   * automatic states it cascaded into share one BGA move_id, so each move is taken back as a whole.
   * Moves that wrote nothing (eg. "done" in a multiactive state) have no rows and are not counted.
   *
   * Returns null when there is nothing to take back.
   */
  public static function getLastMoveBoundary(): ?int
  {
    $last = (new QueryBuilder('log', null, 'id'))
      ->select(['move_id'])
      ->whereNotIn('type', ['step', 'checkpoint', 'engine'])
      ->orderBy('id', 'DESC')
      ->limit(1)
      ->get()
      ->first();
    if (is_null($last)) {
      return null;
    }

    $targetMoveId = (int) $last['move_id'];
    // Every row of that move goes, including the 'step' row an action writes before its first write
    $first = (new QueryBuilder('log', null, 'id'))
      ->select(['id'])
      ->where('move_id', $targetMoveId)
      ->orderBy('id', 'ASC')
      ->limit(1)
      ->get()
      ->first();

    return is_null($first) ? null : (int) $first['id'] - 1;
  }

  /**
   * Debug-only: the BGA move_id of the first row after $boundary (ie. the first move being taken back).
   */
  public static function getFirstMoveIdAfter(int $boundary): ?int
  {
    $row = (new QueryBuilder('log', null, 'id'))
      ->select(['move_id'])
      ->where('id', '>', $boundary)
      ->orderBy('id', 'ASC')
      ->limit(1)
      ->get()
      ->first();
    return is_null($row) ? null : (int) $row['move_id'];
  }

  /**
   * Debug-only: the main state the game was sitting in when move $moveId started, read from BGA's own
   * gamelog (the 'gameStateChange' notifs it records), plus the multiactive players at that moment.
   * The undo log only tracks our tables, not BGA's state machine, so this is the only place it survives.
   *
   * @return array{id: int, name: ?string, activePlayer: ?int, multiactive: ?int[]}|null
   */
  public static function getStateBeforeMove(int $moveId): ?array
  {
    $packets = (new QueryBuilder('gamelog', null, 'gamelog_packet_id'))
      ->where('gamelog_move_id', '<', $moveId)
      ->orderBy('gamelog_packet_id', 'DESC')
      ->limit(200)
      ->get();

    $multiactive = null; // latest multiactive update seen while walking backwards
    foreach ($packets as $packet) {
      $notifs = \json_decode($packet['gamelog_notification'], true) ?? [];
      foreach (array_reverse($notifs) as $notif) {
        $type = $notif['type'] ?? '';
        $args = $notif['args'] ?? [];
        if ($type === 'gameStateMultipleActiveUpdate' && is_null($multiactive)) {
          $multiactive = array_map('intval', array_values($args));
        }
        if ($type === 'gameStateChange' && isset($args['id'])) {
          return [
            'id' => (int) $args['id'],
            'name' => $args['name'] ?? null,
            'activePlayer' => isset($args['active_player']) ? (int) $args['active_player'] : null,
            'multiactive' => $multiactive ?? (isset($args['multiactive']) ? array_map('intval', array_values($args['multiactive'])) : null),
          ];
        }
      }
    }
    return null;
  }

  /**
   * Debug-only: re-stamps every row after $boundary with the move just before it. Re-entering a state
   * replays its onEnteringState, and those rows would otherwise carry the debug call's own move_id — the
   * next debug_undo would then take back only that replay instead of the real previous move.
   */
  public static function mergeIntoPreviousMove(int $boundary): void
  {
    $previous = (new QueryBuilder('log', null, 'id'))
      ->select(['move_id'])
      ->where('id', '<=', $boundary)
      ->orderBy('id', 'DESC')
      ->limit(1)
      ->get()
      ->first();
    if (is_null($previous)) {
      return;
    }

    (new QueryBuilder('log', null, 'id'))
      ->update(['move_id' => (int) $previous['move_id']])
      ->where('id', '>', $boundary)
      ->run();
  }

  /**
   * getCancelMoveIds : get all cancelled notifs IDs from BGA gamelog, used for styling the notifications on page reload
   */
  protected static function extractNotifIds($notifications)
  {
    $notificationUIds = [];
    foreach ($notifications as $packet) {
      $data = \json_decode($packet['gamelog_notification'], true);
      foreach ($data as $notification) {
        array_push($notificationUIds, $notification['uid']);
      }
    }
    return $notificationUIds;
  }

  /**
   * clearUndoableStepNotifications : extract and remove all notifications of type 'newUndoableStep' in the gamelog
   */
  public static function clearUndoableStepNotifications($clearAll = false)
  {
    // Get move ids corresponding to last step
    if ($clearAll) {
      $minMoveId = 1;
    } else {
      $moveIds = [];
      foreach (self::getUndoableSteps(false) as $step) {
        $moveIds[] = (int) $step['move_id'];
      }
      if (empty($moveIds)) {
        return;
      }
      $minMoveId = min($moveIds);
    }

    // Get packets
    $query = new QueryBuilder('gamelog', null, 'gamelog_packet_id');
    $packets = $query->where('gamelog_move_id', '>=', $minMoveId)->get();
    foreach ($packets as $packet) {
      $id = $packet['gamelog_packet_id'];

      // Filter notifs based on type
      $data = \json_decode($packet['gamelog_notification'], true);
      $notifs = [];
      $ignored = 0;
      foreach ($data as $notification) {
        if ($notification['type'] != 'newUndoableStep') {
          $notifs[] = $notification;
        } else {
          $ignored++;
        }
      }
      if ($ignored == 0) {
        continue;
      }

      $query = new QueryBuilder('gamelog', null, 'gamelog_packet_id');

      // Delete or update
      if (empty($notifs)) {
        $query->delete($id);
      } else {
        $query->update(
          [
            'gamelog_notification' => addslashes(json_encode($notifs)),
          ],
          $id,
        );
      }
    }
  }
}
