import { State } from '../framework/State.js';
import { confirmationDialog } from '../framework/utils.js';
import { onClick } from '../framework/event.js';
import { staticData } from '../staticData.js';
import { formatIcon, translate } from '../format.js';
import { cards } from '../Cards.js';

export class LearnTrick extends State {
  onEnteringState(args: LearnTrickArgs, isCurrentPlayerActive: boolean) {
    if (!isCurrentPlayerActive) return;

    const selectableTrickIds = new Set(args.availableTricks.map((t) => t.id));

    $('tricks-decks')
      .querySelectorAll('.trick-card')
      .forEach((el) => {
        const trickId = parseInt((el as HTMLElement).dataset.id);
        if (selectableTrickIds.has(trickId)) {
          const learn = () => this.bga.actions.performAction('actLearnTrick', { trickId });
          const cost = args.trickCosts[trickId];

          onClick(el, async () => {
            if (!cost) {
              learn();
              return;
            }

            // Not enough Fame: the difference is paid in Coins. The decks would cover the dialog
            await cards._deckModal.hide();
            confirmationDialog(
              translate(_('You do not have enough Fame for this trick. Pay ${cost}${coin} to learn it?'), {
                cost,
                coin: formatIcon('coin'),
              }),
              (confirmed) => {
                if (confirmed) learn();
                else cards._deckModal.show();
              }
            );
          });
        } else {
          el.classList.add('unselectable');
        }
      });

    // Highlight the trick deck buttons on the board
    let decks = [];
    for (const trick of args.availableTricks) {
      const card = Object.assign(trick, staticData.tricks[trick.type]);
      const deckKey = card.category;
      if (!decks.includes(deckKey)) {
        decks.push(deckKey);
        $(`trick-deck-${deckKey}`).classList.add('highlighted');
      }
    }

    // Fallback: action buttons
    this.bga.statusBar.addActionButton(_('Open tricks decks'), () => {
      const firstAvail = args.availableTricks[0];
      if (firstAvail?.category) {
        $('tricks-decks').dataset.visible = firstAvail.category;
        cards._deckModal.show();
      }
    });
  }
}
