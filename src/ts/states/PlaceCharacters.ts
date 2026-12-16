import { State } from '../framework/State.js';
import { cards } from '../Cards.js';
import { attachRegisteredTooltips } from '../framework/utils.js';

const IDLE_TO_SLOT: Record<string, string> = {
  'idle-player-board': 'magician',
  'idle-apprentice-1': 'apprentice-1',
  'idle-apprentice-2': 'apprentice-2',
  'idle-apprentice-3': 'apprentice-3',
  'idle-engineer-board': 'engineer',
  'idle-manager-board': 'manager',
  'idle-assistant-board': 'assistant',
};

export class PlaceCharacters extends State {
  onEnteringState(_args: object, _isCurrentPlayerActive: boolean) {}

  onLeavingState(_args: object, _isCurrentPlayerActive: boolean) {}

  onPlayerActivationChange(_args: object, _isCurrentPlayerActive: boolean) {}

  /**
   * Fires from PlaceCharacters.onEnteringState() after ResolveAssignments.
   * All facedown assignment cards become faceup — just add .flipped to the
   * flip container to trigger the CSS 3D rotation.
   */
  async notif_assignmentsRevealed(args: AssignmentsRevealedArgs) {
    for (const assignment of args.assignments) {
      // Query the flip container by id
      const flipContainer = $(`flip-assignment-card-${assignment.id}`);
      if (flipContainer) {
        flipContainer.classList.add('flipped');
        continue;
      }
      // Opponents' facedown cards are generic backs without an id (only the owner has a flip container):
      // replace the back in the character's slot with the revealed card (reveal-as-you-play)
      this._revealInSlot(assignment);
    }
  }

  private _revealInSlot(assignment: Assignment) {
    const gamedatas = this.bga.gameui.gamedatas as TrickerionGamedatas;
    const character = gamedatas.characters.visible.find((c) => c.id === assignment.state);
    if (!character) return;

    let suffix = IDLE_TO_SLOT[character.idleLocation];
    if (character.idleLocation === 'idle-assistant-board' && character.type === 'apprentice') {
      suffix = 'apprentice-assistant';
    }
    const slot = $(`assignment-slot-${assignment.playerId}-${suffix}`)?.querySelector('.assignment-slot') as HTMLElement | null;
    if (!slot) return;

    slot.innerHTML = cards.tplAssignmentCard(assignment);
    slot.dataset.assignmentId = String(assignment.id);
    slot.dataset.characterId = String(character.id);
    slot.classList.add('assigned');
    attachRegisteredTooltips();
  }
}
