import { State } from '../framework/State.js';
import { getCurrentPlayerId } from '../framework/utils.js';
import { onClick } from '../framework/event.js';
import { cards } from '../Cards.js';

export class MoveTrick extends State {
  private _currentArgs: MoveTrickArgs | null = null;

  onEnteringState(args: MoveTrickArgs, isCurrentPlayerActive: boolean) {
    this._currentArgs = args;
    this._cleanup();

    if (!isCurrentPlayerActive) return;

    this.bga.statusBar.removeActionButtons();

    if (!args.availableTricks.length) {
      this.bga.statusBar.addActionButton(_('No tricks to move'), () => {}, { disabled: true });
      return;
    }

    const playerId = getCurrentPlayerId();

    // Trick cards on the player board and one top-bar button per trick, sharing one callback
    for (const trick of args.availableTricks) {
      const move = () => {
        this.bga.statusBar.removeActionButtons();
        this.bga.actions.performAction('actMoveTrick', { trickId: trick.id });
      };

      const el = $(`trick-${trick.id}`);
      if (el) {
        el.classList.add('selectable');
        onClick(el, move);
      }

      const btn = this.bga.statusBar.addActionButton(cards.trickButtonLabel(trick), move, { color: 'secondary' });
      cards.addTrickTooltip(btn, trick);
    }

    // Also highlight any trick card already on the engineer board (the swap target)
    // to give visual context — clicking it is not needed since the action resolves
    // by selecting the source trick. But we highlight the engineer slot container.
    const engineerTrickSlot = document.querySelector(`#magician-board-${playerId} .engineer-workshop .trick-slot`);
    if (engineerTrickSlot) {
      engineerTrickSlot.classList.add('target-highlight');
    }
  }

  onLeavingState(_args: MoveTrickArgs, _isCurrentPlayerActive: boolean) {
    this._cleanup();
    // clearPossible() is handled by Game.onLeavingState
  }

  private _cleanup() {
    // Remove highlights from trick cards
    if (this._currentArgs) {
      for (const trick of this._currentArgs.availableTricks) {
        const el = $(`trick-${trick.id}`);
        if (el) {
          el.classList.remove('selectable');
        }
      }
    }
    // Remove engineer slot highlight
    document.querySelectorAll('.engineer-workshop .trick-slot').forEach((el) => {
      el.classList.remove('target-highlight');
    });
  }
}
