import { State } from '../framework/State.js';
import { clearPossible, getCurrentPlayerId } from '../framework/utils.js';
import { onClick, detachAll } from '../framework/event.js';
import { board } from '../Board.js';
import { meeples } from '../Meeples.js';
import { staticData } from '../staticData.js';

/** Map idle location → assignment slot suffix (same as AssignCharacters.IDLE_TO_SLOT) */
const IDLE_TO_SLOT: Record<string, string> = {
  'idle-player-board': 'magician',
  'idle-apprentice-1': 'apprentice-1',
  'idle-apprentice-2': 'apprentice-2',
  'idle-apprentice-3': 'apprentice-3',
  'idle-engineer-board': 'engineer',
  'idle-manager-board': 'manager',
  'idle-assistant-board': 'assistant',
};

export class PlaceCharacter extends State {
  private _selectedCharacterId: number | null = null;
  private _selectedSlotHolder: Element | null = null;
  /** Store the full args so we can re-render on cancel without a server round-trip */
  private _currentArgs: PlaceCharacterArgs | null = null;

  /** Get the DOM ID for a character's idle slot */
  private _getIdleElementId(character: Character): string | null {
    const playerId = character.playerId;
    if (!playerId) return null;

    const idleLoc = character.idleLocation;
    if (idleLoc === 'idle-player-board') {
      return `idle-${playerId}-magician`;
    } else if (idleLoc === 'idle-assistant-board' && character.type === 'apprentice') {
      return `idle-${playerId}-apprentice-assistant`;
    } else if (idleLoc.match(/^idle-(apprentice-\d+)$/)) {
      return `idle-${playerId}-${idleLoc.replace('idle-', '')}`;
    } else if (idleLoc.match(/^idle-(engineer|manager|assistant)-board$/)) {
      return `idle-${playerId}-${idleLoc.replace('idle-', '').replace('-board', '')}`;
    }
    return null;
  }

  onEnteringState(args: PlaceCharacterArgs, isCurrentPlayerActive: boolean) {
    this._currentArgs = args;
    this.onPlayerActivationChange(args, isCurrentPlayerActive);
  }

  onLeavingState(_args: PlaceCharacterArgs, _isCurrentPlayerActive: boolean) {
    clearPossible();
    this._cleanup();
  }

  onPlayerActivationChange(args: PlaceCharacterArgs, isCurrentPlayerActive: boolean) {
    clearPossible();
    this._cleanup();

    if (!isCurrentPlayerActive) return;

    this._currentArgs = args;
    this.bga.statusBar.removeActionButtons();
    const playerId = getCurrentPlayerId();

    // Make each available character meeple clickable
    for (const entry of args.availableAssignments) {
      const meepleEl = meeples.getMeeple(entry.character);
      onClick(meepleEl, () => this._selectCharacter(entry));
    }

    // One-click Workshop placement: both Workshop slots are equivalent, no need to pick one
    const workshopEntries = args.availableAssignments.filter((entry) => this._isWorkshopOnly(entry));
    for (const entry of workshopEntries) {
      const type = entry.character.type;
      let label = _('Place ${character} in the Workshop').replace('${character}', _(staticData.characters[type].name));
      // Two apprentices can both hold Workshop cards: tell them apart by idle slot number
      const slotNumber = entry.character.idleLocation.match(/^idle-apprentice-(\d+)$/)?.[1];
      if (slotNumber && workshopEntries.filter((e) => e.character.type === type).length > 1) {
        label += ` (${slotNumber})`;
      }
      this.bga.statusBar.addActionButton(label, () => this._placeInWorkshop(entry), { color: 'primary' });
    }
  }

  // ── Selection Logic ────────────────────────────────────

  private _selectCharacter(entry: PlaceCharacterArgs['availableAssignments'][0]) {
    // Deselect previous
    this._deselect();
    // Drop the per-character Workshop buttons: only this character's choices remain
    this.bga.statusBar.removeActionButtons();

    // Select this one
    const meepleEl = meeples.getMeeple(entry.character);
    const idleLoc = entry.character.idleLocation;
    const suffix = IDLE_TO_SLOT[idleLoc];
    const slotHolder = $(`assignment-slot-${entry.character.playerId}-${suffix}`);

    // Add selected class to the meeple element
    this._selectedCharacterId = entry.character.id;
    meepleEl.classList.add('selected');
    this._selectedSlotHolder = slotHolder;
    slotHolder.classList.add('selected');

    // Highlight possible board locations
    const playerId = getCurrentPlayerId();
    for (const locationId of entry.possibleLocations) {
      const el = $(this._resolveLocationDomId(locationId, playerId));
      if (!el) {
        continue;
      }
      el.classList.add('selectable');

      // Each location click fires the place action immediately
      onClick(el, () => {
        this.bga.actions.performAction('actPlace', {
          characterId: entry.character.id,
          locationId: locationId,
        });
      });
    }

    if (this._isWorkshopOnly(entry)) {
      this.bga.statusBar.addActionButton(_('Place in the Workshop'), () => this._placeInWorkshop(entry), {
        color: 'primary',
      });
    }

    // "Leave idle" button for this character
    this.bga.statusBar.addActionButton(
      _('Leave idle'),
      () => {
        this.bga.actions.performAction('actLeaveIdle', {
          characterId: entry.character.id,
        });
      },
      { color: 'secondary' }
    );

    // Cancel button to go back to initial state
    this.bga.statusBar.addActionButton(
      _('Cancel'),
      () => {
        const args: PlaceCharacterArgs = {
          anytimeActions: [],
          availableAssignments: this._getCurrentArgs(),
        };
        this.onPlayerActivationChange(args, true);
      },
      { color: 'alert' }
    );
  }

  /** True if every possible location is a Workshop slot (both give 0 AP, so either is fine) */
  private _isWorkshopOnly(entry: PlaceCharacterArgs['availableAssignments'][0]): boolean {
    return (
      entry.possibleLocations.length > 0 &&
      entry.possibleLocations.every((locationId) => /^board-workshop-\d+$/.test(locationId))
    );
  }

  private _placeInWorkshop(entry: PlaceCharacterArgs['availableAssignments'][0]) {
    this.bga.actions.performAction('actPlace', {
      characterId: entry.character.id,
      locationId: entry.possibleLocations[0],
    });
  }

  private _deselect() {
    clearPossible();
    if (this._selectedSlotHolder) {
      this._selectedSlotHolder.classList.remove('selected');
    }
    this._cleanup();
  }

  private _cleanup() {
    this._selectedCharacterId = null;
    this._selectedSlotHolder = null;

    // Remove selectable and selected from all character meeples
    document.querySelectorAll('.trickerion-meeple.meeple-character.selectable').forEach((el) => {
      el.classList.remove('selectable');
    });

    document.querySelectorAll('.trickerion-meeple.meeple-character.selected').forEach((el) => {
      el.classList.remove('selected');
    });
  }

  /**
   * Resolve a backend CharacterLocation to a DOM element ID.
   * Workshop locations use per-player IDs: board-workshop-{playerId}-{n}.
   */
  private _resolveLocationDomId(locationId: string, playerId: number): string | null {
    const wsMatch = locationId.match(/^board-workshop-(\d+)$/);
    if (wsMatch) {
      return `board-workshop-${playerId}-${wsMatch[1]}`;
    }
    return locationId;
  }

  /**
   * Return the current available assignments from the stored args.
   * Used when re-rendering after cancel without a server round-trip.
   */
  private _getCurrentArgs(): PlaceCharacterArgs['availableAssignments'] {
    return this._currentArgs?.availableAssignments ?? [];
  }

  // ── Notification handlers ──────────────────────────────

  async notif_characterIdled(args: CharacterIdledArgs) {
    // Character was left idle — clear the assignment card from the slot
    const playerId = args.player_id;
    const idleLoc = args.character.idleLocation;
    const suffix = IDLE_TO_SLOT[idleLoc];
    if (!suffix) return;

    const slotHolder = $(`assignment-slot-${playerId}-${suffix}`);
    if (!slotHolder) return;
    const slot = slotHolder.querySelector('.assignment-slot') as HTMLElement;
    if (!slot) return;

    slot.innerHTML = '';
    delete slot.dataset.assignmentId;
    delete slot.dataset.characterId;
    slot.classList.remove('assigned');
  }

  async notif_characterPlaced(args: CharacterPlacedArgs) {
    // Deselect after placement so UI is clean for the next placement
    this._deselect();

    const character = args.character;
    const meepleEl = meeples.getMeeple(character);
    const targetEl = meeples.getMeepleContainer(character);

    // Size the meeple will have in its slot (slot CSS may resize it), measured with a throwaway copy
    const probe = meepleEl.cloneNode(false) as HTMLElement;
    probe.removeAttribute('id');
    targetEl.appendChild(probe);
    const slideScale = probe.getBoundingClientRect().width / meepleEl.getBoundingClientRect().width;
    probe.remove();

    const duration = 1200;
    // Resize gradually during the slide instead of snapping on landing; the shift (half the lost size) re-centres
    // the pawn, since the library positions the flying box as if it already had the slot size
    meepleEl.style.setProperty('--meeple-slide-scale', String(slideScale));
    meepleEl.style.setProperty('--meeple-slide-duration', `${duration}ms`);
    meepleEl.style.setProperty('--meeple-slide-shift', `${(meepleEl.offsetWidth * (slideScale - 1)) / 2}px`);
    meepleEl.classList.add('meeple-flying');
    // Use animation manager to slide the meeple
    const animManager = await board.getAnimationManager();
    const slide = animManager.slideAndAttach(meepleEl, targetEl, {
      duration,
      toPlaceholder: 'off',
      fromPlaceholder: 'off',
      preserveScale: true,
      bump: 1,
    });
    requestAnimationFrame(() => meepleEl.classList.add('meeple-sliding'));
    await slide;
    meepleEl.classList.remove('meeple-sliding', 'meeple-flying');
    meepleEl.style.removeProperty('--meeple-slide-scale');
    meepleEl.style.removeProperty('--meeple-slide-duration');
    meepleEl.style.removeProperty('--meeple-slide-shift');

  }
}
