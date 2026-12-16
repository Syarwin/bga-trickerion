import { State } from '../framework/State.js';
import { cards } from '../Cards.js';
import { attachRegisteredTooltips } from '../framework/utils.js';

/**
 * FinishSetup visual state.
 *
 * Transitional state at the end of setup. Renders initial pending prophecies
 * on the Dark Alley board (if Dark Alley expansion is active).
 */
export class FinishSetup extends State {
  onEnteringState(_args: object, _isCurrentPlayerActive: boolean) {
    // Transition state — UI setup is already complete from board.init()
  }

  onLeavingState(_args: object, _isCurrentPlayerActive: boolean) {
    // Nothing to clean up
  }

  onPlayerActivationChange(_args: object, _isCurrentPlayerActive: boolean) {
    // Game state — not player-interactive
  }

  async notif_pendingProphecies(args: PendingPropheciesArgs) {
    // Initial pending prophecies are revealed — render them in the Dark Alley area
    args.prophecies.forEach((prophecy) => cards.addProphecy(prophecy));
    attachRegisteredTooltips();

    // Update gamedatas
    const gamedatas = this.bga.gameui.gamedatas as TrickerionGamedatas;
    gamedatas.prophecies.pending = args.prophecies;
  }
}
