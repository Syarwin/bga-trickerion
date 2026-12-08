import { State } from '../framework/State';
import { formatIcon } from '../format';

/**
 * Advertise visual state.
 *
 * The player optionally pays their initiative in coins to place a poster on the board.
 * Highlights the player's Initiative Order slot + shows the cost with coin icon.
 * Optional action — player can Skip.
 * After advertising, renders the poster on the Initiative Order track via notif_advertised.
 */
export class Advertise extends State {
  onEnteringState(args: AdvertiseArgs, isCurrentPlayerActive: boolean) {
    if (!isCurrentPlayerActive) return;

    this.bga.statusBar.removeActionButtons();

    const cost = args.cost;

    // Highlight the player's Initiative Order slot: the poster goes there, and its number is the cost
    const actionEl = document.getElementById(`initiative-slot-${cost}`);
    if (actionEl) {
      actionEl.classList.add('selectable');
    }

    // Main advertise button with cost info
    const label = _('Advertise (${cost} ${coin})').replace('${cost}', String(cost)).replace('${coin}', formatIcon('coin'));

    this.bga.statusBar.addActionButton(label, () => {
      this.bga.statusBar.removeActionButtons();
      if (actionEl) actionEl.classList.remove('selectable');
      this.bga.actions.performAction('actAdvertise');
    });

    // Skip option
    this.bga.statusBar.addActionButton(
      _('Skip'),
      () => {
        this.bga.statusBar.removeActionButtons();
        if (actionEl) actionEl.classList.remove('selectable');
        this.bga.actions.performAction('actSkipAdvertise');
      },
      { color: 'secondary' }
    );
  }

  onLeavingState(_args: AdvertiseArgs, _isCurrentPlayerActive: boolean) {
    // Remove highlight from the Initiative Order slot
    document.querySelectorAll('.initiative-slot.selectable').forEach((el) => el.classList.remove('selectable'));
    // clearPossible() is handled by Game.onLeavingState
  }

  async notif_advertised(args: AdvertisedArgs) {
    // A poster was placed on the Initiative Order track, above the player's marker
    const playerId = args.player_id;
    const { board } = await import('../Board');
    await board.placePoster(args.poster);

    // Show poster overlay on magician card
    const magicianCard = document.querySelector(`#magician-board-${playerId} .magician-poster-overlay`);
    if (magicianCard) {
      magicianCard.classList.add('visible');
    }

    // Show poster overlay in player panel
    const playerPanel = document.getElementById(`player_board_${playerId}`);
    if (playerPanel) {
      const panelPosterOverlay = playerPanel.querySelector('.player-panel-poster-overlay');
      if (panelPosterOverlay) {
        panelPosterOverlay.classList.add('visible');
      } else {
        // Create poster overlay if it doesn't exist
        const overlay = document.createElement('div');
        overlay.className = 'player-panel-poster-overlay visible';
        playerPanel.prepend(overlay);
      }
    }
  }
}
