import { board } from '../Board';
import { meeples } from '../Meeples';
import { formatIcon } from '../format';
import { bga } from '../framework/utils';
import { getAnimationManager } from '../libLoader';
import { staticData } from '../staticData';

function _trickNameForMarker(tm: TrickMarker, gamedatas: TrickerionGamedatas): string {
  const allTricks: Trick[] = [...Object.values(gamedatas.tricks.player).flat(), ...gamedatas.tricks.available];
  const trick = allTricks.find((t) => t.id === tm.trickId);
  if (trick) {
    const staticTrick = (staticData.tricks as any)[trick.type];
    return staticTrick?.name ?? trick.name ?? trick.type ?? `Trick #${tm.trickId}`;
  }
  return `Trick #${tm.trickId}`;
}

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

  private async _patchTooltip(meepleEl: HTMLElement, tm: TrickMarker) {
    if (!meepleEl) return;
    const gamedatas = bga.gameui.gamedatas as TrickerionGamedatas;
    const trickName = _trickNameForMarker(tm, gamedatas);
    const playerName = gamedatas.players[tm.playerId]?.name ?? _('Unknown');

    const tooltip = `<div style="font-family:'Brandon Text Medium';padding:4px">
          <strong>${_(trickName)}</strong><br/>
          ${formatIcon('trick-marker')} ${_(playerName)}<br/>
          <span style="font-size:0.85em;opacity:0.7">${_(tm.suit)}</span>
        </div>`;

    const { addCustomTooltip } = await import('../framework/utils');
    addCustomTooltip(meepleEl, tooltip);
  }

  async notif_trickMarkersReturned(args: TrickMarkersReturnedArgs) {
    for (const tm of args.trickMarkers) {
      const el = $(`meeple-${tm.type}-${tm.id}`);
      if (el) el.remove();
      meeples.addMeeple(tm);
    }
  }
}
