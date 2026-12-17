import { meeples } from '../Meeples.js';
import { players } from '../Players.js';
import { formatIcon } from '../format.js';
import { bga, closeCurrentTooltip } from '../framework/utils.js';
import { getAnimationManager } from '../libLoader.js';

export class ComponentNotifications {
  constructor() {}

  async notif_componentBought(args: ComponentBoughtArgs) {
    const component = args.component;
    const playerId = args.player_id;
    // The server's new total: the client copy is stale after a discard
    const newCount = component.count;

    const gamedatas = bga.gameui.gamedatas as TrickerionGamedatas;
    const playerComponents = gamedatas.components.player[playerId];
    if (playerComponents) {
      const existing = playerComponents.find((c: Component) => c.type === component.type);
      if (existing) {
        existing.count = newCount;
        existing.location = component.location;
      }
    }

    const meepleEl = $(`meeple-${component.type}-${component.id}`);
    if (meepleEl) {
      meepleEl.dataset.count = String(newCount);
      const newContainer = meeples.getMeepleContainer(component);
      const currentParent = meepleEl.parentElement;
      if (currentParent && currentParent !== newContainer) {
        newContainer.appendChild(meepleEl);
      }
    } else {
      meeples.addMeeple(component);
    }

    if (args.cost > 0) {
      await players.animatePlayerCounter(playerId, 'coin', -args.cost);
    }
  }

  async notif_componentMoved(args: ComponentMovedArgs) {
    // A tooltip opened by a quick hover + click would stay behind when the meeple flies away
    closeCurrentTooltip();
    const component = args.component;
    const secondComponent = args.secondComponent;
    const el = $(`meeple-${component.type}-${component.id}`);
    const secondEl = secondComponent ? $(`meeple-${secondComponent.type}-${secondComponent.id}`) : null;
    const animationManager = await getAnimationManager();

    // Swap: the meeples trade places, one bowing up and the other down on the way (as the trick swap).
    // They fly in an overlay on <body>: the manager board may clip its content (overflow: hidden)
    if (el && secondEl && secondComponent) {
      const targetA = meeples.getMeepleContainer(component);
      const targetB = meeples.getMeepleContainer(secondComponent);
      if (!animationManager.animationsActive()) {
        targetA.appendChild(el);
        targetB.appendChild(secondEl);
        return;
      }

      const ARC = 30;
      const fly = (meeple: HTMLElement, from: DOMRect, toSlot: HTMLElement, arc: number) => {
        const slot = toSlot.getBoundingClientRect();
        const dx = slot.left + (slot.width - from.width) / 2 - from.left;
        const dy = slot.top + (slot.height - from.height) / 2 - from.top;
        Object.assign(meeple.style, {
          position: 'fixed',
          left: `${from.left}px`,
          top: `${from.top}px`,
          width: `${from.width}px`,
          height: `${from.height}px`,
          margin: '0',
          zIndex: '1000',
          pointerEvents: 'none',
        });
        document.body.appendChild(meeple);
        const animation = meeple.animate(
          [
            { transform: 'translate(0, 0)' },
            { transform: `translate(${dx * 0.5}px, ${dy * 0.5 + arc}px)`, offset: 0.5 },
            { transform: `translate(${dx}px, ${dy}px)` },
          ],
          { duration: 600, easing: 'ease-in-out' }
        );
        return animation.finished.finally(() => {
          ['position', 'left', 'top', 'width', 'height', 'margin', 'z-index', 'pointer-events'].forEach((prop) => meeple.style.removeProperty(prop));
          toSlot.appendChild(meeple);
        });
      };
      const fromA = el.getBoundingClientRect();
      const fromB = secondEl.getBoundingClientRect();
      await Promise.all([fly(el, fromA, targetA, -ARC), fly(secondEl, fromB, targetB, ARC)]);
      return;
    }

    // Plain move into the free manager slot
    if (el && !secondComponent) {
      await animationManager.slideAndAttach(el, meeples.getMeepleContainer(component), {
        duration: 500,
        fromPlaceholder: 'off',
        toPlaceholder: 'off',
      });
      return;
    }

    // A meeple is missing from the DOM: rebuild both
    el?.remove();
    secondEl?.remove();
    meeples.addMeeple(component);
    if (secondComponent) meeples.addMeeple(secondComponent);
  }
}
