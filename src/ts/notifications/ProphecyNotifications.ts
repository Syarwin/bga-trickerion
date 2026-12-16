import { cards } from '../Cards.js';
import { attachRegisteredTooltips, closeCurrentTooltip } from '../framework/utils.js';
import { getAnimationManager } from '../libLoader.js';

async function slideToRing(prophecy: Prophecy) {
  const el = $(`prophecy-${prophecy.id}`);
  const ring = $(cards.getProphecyContainerId(prophecy));
  if (!el || !ring) return;

  const animationManager = await getAnimationManager();
  await animationManager.slideAndAttach(el, ring, { duration: 500, fromPlaceholder: 'off', toPlaceholder: 'off' });
}

export class ProphecyNotifications {
  constructor() {}

  async notif_activeProphecyDiscarded(args: ActiveProphecyDiscardedArgs) {
    const el = $(`prophecy-${args.prophecy.id}`);
    if (!el) return;

    closeCurrentTooltip();
    const animationManager = await getAnimationManager();
    await animationManager.fadeOutAndDestroy(el);
  }

  async notif_activeProphecySet(args: ActiveProphecySetArgs) {
    closeCurrentTooltip();
    await slideToRing(args.prophecy);
  }

  async notif_pendingPropheciesRotated(args: PendingPropheciesRotatedArgs) {
    closeCurrentTooltip();
    await Promise.all(args.prophecies.map(slideToRing));
  }

  async notif_newPendingProphecyRevealed(args: NewPendingProphecyRevealedArgs) {
    cards.addProphecy(args.prophecy);
    attachRegisteredTooltips();
  }
}
