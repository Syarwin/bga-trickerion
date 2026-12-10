import { State } from '../framework/State.js';
import { clearPossible, getCurrentPlayerId } from '../framework/utils.js';
import { onClick } from '../framework/event.js';

/**
 * Map idle location suffix → DOM element id prefix
 * e.g. idle-apprentice-1 → #idle-{playerId}-apprentice-1
 */
const APPRENTICE_SLOT_SUFFIXES = ['apprentice-1', 'apprentice-2', 'apprentice-3'];

export class MoveApprentice extends State {
  onEnteringState(args: MoveApprenticeArgs, isCurrentPlayerActive: boolean) {
    this.onPlayerActivationChange(args, isCurrentPlayerActive);
  }

  onLeavingState(_args: MoveApprenticeArgs, _isCurrentPlayerActive: boolean) {
    clearPossible();
  }

  onPlayerActivationChange(args: MoveApprenticeArgs, isCurrentPlayerActive: boolean) {
    clearPossible();
    if (!isCurrentPlayerActive) return;

    this.bga.statusBar.removeActionButtons();

    if (!args.isSlotAvailable) {
      this.bga.statusBar.addActionButton(_('No slot available on assistant board'), () => {}, { disabled: true });
      return;
    }

    const playerId = getCurrentPlayerId();

    // Highlight each apprentice slot that has an available apprentice, and add one top-bar button
    // per apprentice sharing the same callback (apprentices are identical: the slot number tells them apart)
    for (const suffix of APPRENTICE_SLOT_SUFFIXES) {
      const idleLoc = `idle-${suffix}`;
      const apprentice = args.availableApprentices.find((a) => a.idleLocation === idleLoc);
      if (!apprentice) continue;

      const move = () => {
        clearPossible();
        this.bga.statusBar.removeActionButtons();
        this.bga.actions.performAction('actMoveApprentice', { apprenticeId: apprentice.id });
      };

      // The apprentice pawn carries the highlight; its idle slot stays clickable too
      for (const el of [$(`meeple-${apprentice.type}-${apprentice.id}`), $(`idle-${playerId}-${suffix}`)]) {
        if (!el) continue;
        el.classList.add('selectable');
        onClick(el, move);
      }

      // The slot number only matters when there is a choice between apprentices
      const label =
        args.availableApprentices.length > 1
          ? _('Apprentice ${n}').replace('${n}', suffix.slice(-1))
          : _('Move apprentice to the assistant board');
      this.bga.statusBar.addActionButton(label, move, { color: 'secondary' });
    }
  }
}
