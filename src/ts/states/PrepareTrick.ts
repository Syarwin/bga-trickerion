import { State } from '../framework/State.js';
import { clearPossible, getCurrentPlayerId } from '../framework/utils.js';
import { onClick } from '../framework/event.js';
import { cards } from '../Cards.js';

export class PrepareTrick extends State {
  private _currentArgs: PrepareTrickArgs | null = null;

  onEnteringState(args: PrepareTrickArgs, isCurrentPlayerActive: boolean) {
    this._currentArgs = args;
    this.onPlayerActivationChange(args, isCurrentPlayerActive);
  }

  onLeavingState(_args: PrepareTrickArgs, _isCurrentPlayerActive: boolean) {
    clearPossible();
    this._cleanup();
  }

  onPlayerActivationChange(args: PrepareTrickArgs, isCurrentPlayerActive: boolean) {
    clearPossible();
    this._cleanup();
    if (!isCurrentPlayerActive) return;

    this._currentArgs = args;
    this.bga.statusBar.removeActionButtons();

    if (!args.availableTricks.length) {
      const label = args.sourceName ? _('No tricks available to prepare') : _('No tricks available to prepare');
      this.bga.statusBar.addActionButton(_(label), () => {}, { disabled: true });
      return;
    }

    // Trick cards on the player board and one top-bar button per trick, sharing one callback
    for (const trick of args.availableTricks) {
      const prepare = () => {
        clearPossible();
        this.bga.statusBar.removeActionButtons();
        this.bga.actions.performAction('actPrepareTrick', { trickId: trick.id });
      };

      const el = $(`trick-${trick.id}`);
      if (el) {
        el.classList.add('selectable');
        onClick(el, prepare);
      }

      const btn = this.bga.statusBar.addActionButton(cards.trickButtonLabel(trick), prepare, { color: 'secondary' });
      cards.addTrickTooltip(btn, trick);
    }

    // Highlight the prepare action space on the workshop as visual context
    const playerId = getCurrentPlayerId();
    const prepareEl = $(`workshop-${playerId}-prepare`);
    if (prepareEl) {
      prepareEl.classList.add('target-highlight');
    }
  }

  private _cleanup() {
    if (this._currentArgs) {
      for (const trick of this._currentArgs.availableTricks) {
        const el = $(`trick-${trick.id}`);
        if (el) el.classList.remove('selectable');
      }
    }
    document.querySelectorAll('[id$="-prepare"]').forEach((el) => {
      el.classList.remove('target-highlight');
    });
  }
}
