import { board } from '../Board.js';
import { meeples } from '../Meeples.js';
import { getAnimationManager } from '../libLoader.js';

export class TrickMarkerNotifications {
  constructor() {}

  async notif_trickMarkerAddedToPerformance(args: TrickMarkerAddedToPerformanceArgs) {
    this._placeTrickMarker(args.trickMarker);
  }

  async notif_trickMarkerMovedToPerformance(args: TrickMarkerMovedToPerformanceArgs) {
    this._placeTrickMarker(args.trickMarker);
  }

  private async _placeTrickMarker(tm: TrickMarker) {
    const oldEl = document.querySelector(`.meeple-trick-marker.preview`);
    if (oldEl) oldEl.remove();

    const meepleEl = $(`meeple-trickMarker-${tm.id}`);
    meepleEl.classList.remove('selected-for-reschedule');

    const animManager = await board.getAnimationManager();
    await animManager.slideAndAttach(meepleEl, meeples.getMeepleContainer(tm), {
      duration: 1200,
      toPlaceholder: 'off',
      fromPlaceholder: 'off',
    });

    meepleEl.offsetHeight;

    // Set rotation based on topTrickCategory and direction
    const rotation = meeples.computeTrickMarkerRotation(tm.topTrickCategory);
    meepleEl.dataset.rotation = String(rotation);
  }

  async notif_trickMarkersReturned(args: TrickMarkersReturnedArgs) {
    for (const tm of args.trickMarkers) {
      tm.type = 'trickMarker';
      const el = $(`meeple-${tm.type}-${tm.id}`);
      if (el) el.remove();
      meeples.addMeeple(tm);
    }
  }
}
