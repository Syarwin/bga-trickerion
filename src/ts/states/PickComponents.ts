import { State } from '../framework/State.js';
import { clearPossible } from '../framework/utils.js';
import { formatIcon, getComponentDisplayName } from '../format.js';

/**
 * PickComponents visual state.
 *
 * The player has a budget (totalValue) and can pick components up to that value.
 * Shows available component types as clickable icons with cost.
 * When the value is used up, auto-resolves. Player can "Done" early.
 */
export class PickComponents extends State {
  private _currentArgs: PickComponentsArgs | null = null;

  onEnteringState(args: PickComponentsArgs, isCurrentPlayerActive: boolean) {
    this._currentArgs = args;
    this.onPlayerActivationChange(args, isCurrentPlayerActive);
  }

  onLeavingState(_args: PickComponentsArgs, _isCurrentPlayerActive: boolean) {
    clearPossible();
  }

  onPlayerActivationChange(args: PickComponentsArgs, isCurrentPlayerActive: boolean) {
    clearPossible();
    if (!isCurrentPlayerActive) return;

    this._currentArgs = args;
    this._showPicker(args);
  }

  private _showPicker(args: PickComponentsArgs) {
    this.bga.statusBar.removeActionButtons();

    const remaining = args.remainingValue;
    const total = args.totalValue;

    if (!args.availableComponents.length && remaining <= 0) {
      this.bga.statusBar.addActionButton(_('Budget used — resolving...'), () => {}, { disabled: true });
      return;
    }

    // Show available components as clickable icons with cost
    for (const component of args.availableComponents) {
      const cost = this._componentCost(component);
      // Use component icon + name + value
      const icon = formatIcon('component-' + component);
      const label = `${icon} ${getComponentDisplayName(component)} (${cost})`;
      const canAfford = cost <= remaining;

      this.bga.statusBar.addActionButton(
        label,
        () => {
          clearPossible();
          this.bga.statusBar.removeActionButtons();
          this.bga.actions.performAction('actPickComponent', {
            component: component,
          });
        },
        { disabled: !canAfford }
      );
    }

    // Done button (optional, lets player stop early)
    if (remaining < total) {
      this.bga.statusBar.addActionButton(
        _('Done'),
        () => {
          clearPossible();
          this.bga.statusBar.removeActionButtons();
          this.bga.actions.performAction('actDone', {});
        },
        { color: 'secondary' }
      );
    }
  }

  private _componentCost(type: string): number {
    const map: Record<string, number> = {
      wood: 1,
      glass: 1,
      metal: 1,
      fabric: 1,
      rope: 2,
      petroleum: 2,
      saw: 2,
      animal: 2,
      padlock: 3,
      mirror: 3,
      disguise: 3,
      cog: 3,
    };
    return map[type] ?? 1;
  }
}
