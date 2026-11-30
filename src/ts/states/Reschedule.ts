import { State } from '../framework/State';
import { onClick } from '../framework/event';
import { formatIcon } from '../format';
import { meeples } from '../Meeples';

/**
 * Reschedule - 4-phase flow:
 *   1. Select a trick marker (server state)
 *   2. Select target performance card (client state: ClientRescheduleSelectPerformance)
 *   3. Select target slot (client state: ClientRescheduleSelectSlot)
 *   4. Select direction with preview (client state: ClientRescheduleSelectDirection)
 */

// ========== Server State: Phase 1 - Select Trick Marker ==========

export class Reschedule extends State {
  onEnteringState(args: RescheduleArgs, isCurrentPlayerActive: boolean) {
    if (!isCurrentPlayerActive) return;

    args.availableTrickMarkers.forEach((tm) => {
      const meepleEl = $(`meeple-trickMarker-${tm.id}`);
      onClick(meepleEl, () => {
        // meepleEl.classList.add('selected-for-reschedule');
        this.bga.states.setClientState('client_rescheduleSelectPerformance', {
          descriptionmyturn: _('Select a performance for the trick marker'),
          args: {
            availableTrickMarkers: args.availableTrickMarkers,
            possiblePerformances: args.possiblePerformances,
            selectedTrickMarker: tm,
          },
        });
      });
    });
  }
}

// ========== Client State: Phase 2 - Select Performance ==========

interface ClientRescheduleSelectPerformanceArgs extends RescheduleArgs {
  selectedTrickMarker: TrickMarker;
}

export class ClientRescheduleSelectPerformance extends State {
  onEnteringState(args: ClientRescheduleSelectPerformanceArgs, isCurrentPlayerActive: boolean) {
    if (!isCurrentPlayerActive) return;

    this.addCancelStateBtn();

    const perfData = args.possiblePerformances[args.selectedTrickMarker.id];
    Object.entries(perfData).forEach(([perfId, data]) => {
      const perf = data.performance;
      const el = $(`performance-${perf.id}`);
      onClick(el, () => {
        this.bga.states.setClientState('client_rescheduleSelectSlot', {
          descriptionmyturn: _('Select a slot on the performance'),
          args: {
            ...args,
            selectedPerformanceId: perf.id,
          },
        });
      });
    });
  }
}

// ========== Client State: Phase 3 - Select Slot ==========

interface ClientRescheduleSelectSlotArgs extends ClientRescheduleSelectPerformanceArgs {
  selectedPerformanceId: string;
}

export class ClientRescheduleSelectSlot extends State {
  onEnteringState(args: ClientRescheduleSelectSlotArgs, isCurrentPlayerActive: boolean) {
    if (!isCurrentPlayerActive) return;

    this.addCancelStateBtn();

    const perfData = args.possiblePerformances[args.selectedTrickMarker.id];
    const perf = Object.values(perfData).find((d) => String(d.performance.id) === String(args.selectedPerformanceId))!;
    const possibleSlots = perf.possibleSlots;

    const perfEl = $(`performance-${args.selectedPerformanceId}`);
    Object.keys(possibleSlots).forEach((slotId) => {
      const slot = possibleSlots[slotId];
      const slotEl = perfEl?.querySelector(`.trick-marker-slot[data-slotid="${slotId}"]`) as HTMLElement;
      onClick(slotEl, () => {
        this.bga.states.setClientState('client_rescheduleSelectDirection', {
          descriptionmyturn: _('Select a direction for the trick marker'),
          args: {
            ...args,
            selectedSlotId: slotId,
            slotLinks: slot.links,
          },
        });
      });
    });
  }
}

// ========== Client State: Phase 4 - Select Direction ==========

interface ClientRescheduleSelectDirectionArgs extends ClientRescheduleSelectSlotArgs {
  selectedSlotId: string;
  slotLinks: Link[];
}

export class ClientRescheduleSelectDirection extends State {
  private _previewMeeple: HTMLElement | null = null;
  private _selectedLink: Link | null = null;

  onEnteringState(args: ClientRescheduleSelectDirectionArgs, isCurrentPlayerActive: boolean) {
    if (!isCurrentPlayerActive) return;

    this.addCancelStateBtn();

    const perfEl = $(`performance-${args.selectedPerformanceId}`);
    const slotEl = perfEl?.querySelector(`.trick-marker-slot[data-slotid="${args.selectedSlotId}"]`) as HTMLElement;

    // Add direction buttons
    const dirIcons: Record<string, string> = { up: '↑', down: '↓', left: '←', right: '→' };
    args.slotLinks.forEach((link) => {
      const dirIcon = dirIcons[link.direction] ?? '?';
      const shardLabel = link.shard ? ` (${formatIcon('shard')})` : '';
      this.bga.statusBar.addActionButton(
        `${dirIcon} ${shardLabel}`,
        () => {
          this._selectedLink = link;
          this._updatePreviewRotation(slotEl, args.selectedTrickMarker, link.direction);
        },
        { id: `btnDir${link.direction}` }
      );
    });

    this.bga.statusBar.addActionButton(_('Confirm'), () => {
      if (this._selectedLink) {
        this.bga.actions.performAction('actRescheduleTrick', {
          trickMarkerId: args.selectedTrickMarker.id,
          performanceId: args.selectedPerformanceId,
          slotId: args.selectedSlotId,
          direction: this._selectedLink.direction,
        });
      }
    });

    // Create preview at the slot
    this._selectedLink = args.slotLinks[0];
    this._createPreview(slotEl, args.selectedTrickMarker, this._selectedLink.direction);
  }

  onLeavingState() {
    this._removePreview();
  }

  private _createPreview(slotEl: HTMLElement, tm: TrickMarker, direction: string) {
    this._removePreview();

    const sourceMeepleEl = $(`meeple-trickMarker-${tm.id}`);
    this._previewMeeple = sourceMeepleEl?.cloneNode(true) as HTMLElement;
    if (this._previewMeeple) {
      this._previewMeeple.classList.add('preview');
      slotEl.insertAdjacentElement('beforeend', this._previewMeeple);
    }
    this._updatePreviewRotation(slotEl, tm, direction);
  }

  private _removePreview() {
    if (this._previewMeeple) {
      this._previewMeeple.remove();
      this._previewMeeple = null;
    }
  }

  private _updatePreviewRotation(_slotEl: HTMLElement, tm: TrickMarker, direction: string) {
    if (!this._previewMeeple) return;

    const rotation = this._computeRotation(tm, direction);
    this._previewMeeple.style.rotate = `${rotation}deg`;

    $('generalactions')
      .querySelectorAll('.selected')
      .forEach((o) => o.classList.remove('selected'));
    $(`btnDir${direction}`).classList.add('selected');
  }

  private _computeRotation(tm: TrickMarker, direction: string): number {
    const categoryToCorner: Record<string, number> = {
      spiritual: 0,
      mechanical: 1,
      optical: 2,
      escape: 3,
    };

    const directionToTarget: Record<string, number> = {
      up: 0,
      right: 1,
      down: 2,
      left: 3,
    };

    const cornerIndex = categoryToCorner[tm.topTrickCategory ?? ''] ?? 0;
    const targetIndex = directionToTarget[direction] ?? 0;

    const baseRotation = -90;
    const additionalRotation = (targetIndex - cornerIndex) * 90;

    return baseRotation + additionalRotation;
  }
}
