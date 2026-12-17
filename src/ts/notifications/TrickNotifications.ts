import { cards } from '../Cards.js';
import { meeples } from '../Meeples.js';
import { bga, closeCurrentTooltip } from '../framework/utils.js';
import { getAnimationManager } from '../libLoader.js';

export class TrickNotifications {
  constructor() {}

  async notif_trickLearned(args: TrickLearnedArgs) {
    await cards._deckModal.hide();

    const oTrick = $(`trick-${args.trick.id}`);
    const targetEl = cards.getTrickCardContainer(args.trick);
    targetEl.insertAdjacentElement('beforeend', oTrick);

    const animationManager = await getAnimationManager();
    const titleContainer = document.getElementById('pagemaintitletext');
    await animationManager.slideIn(oTrick, titleContainer, {
      duration: 800,
      fromPlaceholder: 'off',
      toPlaceholder: 'off',
    });
    cards.updateTrickCard(args.trick);
  }

  async notif_trickDiscarded(args: TrickDiscardedArgs) {
    const el = $(`trick-${args.trick.id}`);
    if (el) {
      el.classList.add('trick-card-discarded');
      el.addEventListener('animationend', () => el.remove(), { once: true });
      setTimeout(() => {
        if (el.parentNode) el.remove();
      }, 600);
    }
  }

  async notif_trickPrepared(args: TrickPreparedArgs) {
    const el = $(`trick-${args.trick.id}`);
    if (el) {
      el.dataset.prepared = 'true';
    }

    // Update gamedatas and place trick markers on the trick card
    const gamedatas = bga.gameui.gamedatas as TrickerionGamedatas;

    for (const marker of args.markers ?? []) {
      // Not sent by the backend (same as in meeples.init), and it is part of the meeple's DOM id
      marker.type = 'trickMarker';

      // Update gamedatas
      if (gamedatas.trickMarkers.available) {
        const availableIndex = gamedatas.trickMarkers.available.findIndex((tm) => tm.id === marker.id);
        if (availableIndex !== -1) {
          gamedatas.trickMarkers.available.splice(availableIndex, 1);
        }
      }

      if (!gamedatas.trickMarkers.prepared) {
        gamedatas.trickMarkers.prepared = [];
      }

      const existingMarker = gamedatas.trickMarkers.prepared.find((tm) => tm.id === marker.id);
      if (existingMarker) {
        Object.assign(existingMarker, marker);
      } else {
        gamedatas.trickMarkers.prepared.push(marker);
      }

      // Remove existing meeple if any
      const existingEl = $(`meeple-${marker.type}-${marker.id}`);
      if (existingEl) {
        existingEl.remove();
      }

      // Add the marker to the trick card using meeples.addMeeple
      // The getMeepleContainer method should now handle placing prepared markers on trick cards
      if (marker.location === 'prepared' && marker.trickId) {
        meeples.addMeeple(marker);
      }
    }

    // Remove any markers that are no longer available
    if (gamedatas.trickMarkers.available) {
      gamedatas.trickMarkers.available = gamedatas.trickMarkers.available.filter(
        (tm) => !(args.markers ?? []).some((marker) => marker.id === tm.id)
      );
    }
  }

  async notif_trickMoved(args: TrickMovedArgs) {
    // A tooltip opened by a quick hover + click would stay behind when the card flies away
    closeCurrentTooltip();
    const el = $(`trick-${args.trick.id}`);
    const prevEl = args.previousTrick ? $(`trick-${args.previousTrick.id}`) : null;
    const animationManager = await getAnimationManager();

    // Swap: the cards trade slots, one bowing up and the other down on the way (as the Libertalia day slots).
    // They fly in an overlay on <body>: the Engineer workshop clips its content (overflow: hidden)
    if (el && prevEl) {
      const slotA = el.parentElement!;
      const slotB = prevEl.parentElement!;
      if (!animationManager.animationsActive()) {
        slotB.appendChild(el);
        slotA.appendChild(prevEl);
        return;
      }

      const ARC = 40;
      const fly = (card: HTMLElement, from: DOMRect, toSlot: HTMLElement, arc: number) => {
        const slot = toSlot.getBoundingClientRect();
        const dx = slot.left + (slot.width - from.width) / 2 - from.left;
        const dy = slot.top + (slot.height - from.height) / 2 - from.top;
        // The card's size comes from a scale variable set on the board: keep it outside the board
        card.style.setProperty('--trickCardScale', getComputedStyle(card).getPropertyValue('--trickCardScale'));
        Object.assign(card.style, {
          position: 'fixed',
          left: `${from.left}px`,
          top: `${from.top}px`,
          margin: '0',
          zIndex: '1000',
          pointerEvents: 'none',
        });
        document.body.appendChild(card);
        const animation = card.animate(
          [
            { transform: 'translate(0, 0)' },
            { transform: `translate(${dx * 0.5}px, ${dy * 0.5 + arc}px)`, offset: 0.5 },
            { transform: `translate(${dx}px, ${dy}px)` },
          ],
          { duration: 600, easing: 'ease-in-out' }
        );
        return animation.finished.finally(() => {
          ['position', 'left', 'top', 'margin', 'z-index', 'pointer-events', '--trickCardScale'].forEach((prop) => card.style.removeProperty(prop));
          toSlot.appendChild(card);
        });
      };
      const fromA = el.getBoundingClientRect();
      const fromB = prevEl.getBoundingClientRect();
      await Promise.all([fly(el, fromA, slotB, -ARC), fly(prevEl, fromB, slotA, ARC)]);
      return;
    }

    // Plain move into the free Engineer slot
    if (el && !args.previousTrick) {
      const target = cards.getTrickCardContainer(args.trick);
      await animationManager.slideAndAttach(el, target, { duration: 500, fromPlaceholder: 'off', toPlaceholder: 'off' });
      return;
    }

    // A card is missing from the DOM: rebuild both. Remove both cards first: re-adding a card needs its
    // target slot free, and on a swap each card's target is the slot the other one still occupies
    el?.remove();
    prevEl?.remove();
    cards.addTrickCard(args.trick);
    if (args.previousTrick) cards.addTrickCard(args.previousTrick);
  }
}
