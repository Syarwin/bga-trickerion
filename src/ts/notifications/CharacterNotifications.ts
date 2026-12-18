import { board } from '../Board.js';
import { meeples } from '../Meeples.js';
import { getAnimationManager } from '../libLoader.js';
import { formatIcon } from '../format.js';
import { bga, closeCurrentTooltip } from '../framework/utils.js';

export class CharacterNotifications {
  constructor() {}

  async notif_characterHired(args: CharacterHiredArgs) {
    const playerId = args.player_id;
    const character = args.character;
    const isSpecialist = ['engineer', 'manager', 'assistant'].includes(character.type);
    const gamedatas = bga.gameui.gamedatas as TrickerionGamedatas;

    // Hired at Downtown: waits at the Inn, joins the team (and gets its extension) when characters return
    if (character.location === 'incoming') return;

    // 1. If specialist, update the board to show the new workshop section
    if (isSpecialist) {
      const player = gamedatas.players[playerId];
      const hiredSpecialists = gamedatas.characters.hiredSpecialists[playerId] ?? [];
      if (!hiredSpecialists.includes(character.type)) {
        hiredSpecialists.push(character.type);
      }
      board.updateHiredSpecialists(player, hiredSpecialists);
    }

    // 2. Find the target idle slot using the meeple container logic,
    //    which already handles all location→DOM id mappings correctly.
    const targetEl = meeples.getMeepleContainer(character);
    if (!targetEl || targetEl.id === 'trickerion-default-container') {
      // Fallback: no visible slot, just add the meeple
      meeples.addMeeple(character);
      return;
    }

    const titleContainer = document.getElementById('pagemaintitletext');

    // 3. Create a temporary animation element BEFORE the title (as a sibling)
    //    so it can float freely with absolute positioning relative to the page.
    const animId = `animation-hire-${character.id}`;
    const iconHtml = formatIcon(character.type);
    const animEl = document.createElement('span');
    animEl.id = animId;
    animEl.className = 'animation-elt';
    animEl.style.display = 'inline-block';
    animEl.style.fontSize = '32px';
    animEl.innerHTML = iconHtml;

    if (titleContainer) {
      titleContainer.insertAdjacentElement('beforebegin', animEl);
    } else {
      // No title container — no animation possible, place directly
      meeples.addMeeple(character);
      return;
    }

    // 4. Slide from the title to the target slot
    const animationManager = await getAnimationManager();
    try {
      await animationManager.slideFloatingElement($(animId), titleContainer, targetEl, {
        duration: 800,
        fromPlaceholder: 'off',
        toPlaceholder: 'off',
      });
    } catch (e) {
      // If the slide animation fails, just clean up
      $(animId)?.remove();
      meeples.addMeeple(character);
      return;
    }

    // 5. Remove the temporary animation element
    $(animId)?.remove();

    // 6. Create the actual meeple directly in the idle slot
    const meepleInfos = meeples.tplMeeple(character) as { html: string; tooltip: string };
    targetEl.insertAdjacentHTML('beforeend', meepleInfos.html);
    const newMeeple = targetEl.lastElementChild as HTMLElement;
    if (newMeeple && meepleInfos.tooltip) {
      const { addCustomTooltip } = await import('../framework/utils.js');
      addCustomTooltip(newMeeple, meepleInfos.tooltip);
    }
  }

  async notif_charactersReturned(args: CharacterReturnedArgs) {
    const gamedatas = bga.gameui.gamedatas as TrickerionGamedatas;
    for (const character of args.characters) {
      // Keep the client copy in sync with the new (idle) location
      const known = gamedatas.characters?.visible?.find((c) => c.id === character.id);
      if (known) Object.assign(known, character);

      $(`meeple-${character.type}-${character.id}`)?.remove();
      if (character.location === 'supply' || character.location === 'incoming') continue;
      meeples.addMeeple(character);

      // A specialist hired this turn only now gets its Board Extension
      if (['engineer', 'manager', 'assistant'].includes(character.type)) {
        const hired = gamedatas.characters.hiredSpecialists[character.playerId] ?? [];
        if (!hired.includes(character.type)) {
          hired.push(character.type);
          gamedatas.characters.hiredSpecialists[character.playerId] = hired;
          board.updateHiredSpecialists(gamedatas.players[character.playerId], hired);
        }
      }
    }
  }

  async notif_wagesPaid(_args: WagesPaidArgs) {}

  async notif_apprenticeMovedToAssistant(args: ApprenticeMovedToAssistantArgs) {
    closeCurrentTooltip();
    const character = args.character;
    const el = $(`meeple-${character.type}-${character.id}`);
    // The backend only changes idleLocation: `location` still names the old apprentice slot
    const moved = { ...character, location: character.idleLocation } as Character;
    const target = meeples.getMeepleContainer(moved);

    // Keep the client copy in sync, the assignment notifications look the slot up from it
    const known = (bga.gameui.gamedatas as TrickerionGamedatas).characters?.visible?.find((c) => c.id === character.id);
    if (known) known.idleLocation = character.idleLocation;

    // The assignment card travels with its apprentice: from the old assignment slot to the assistant's one
    const playerId = character.playerId;
    const oldSlotNumber = el?.parentElement?.id.match(/-apprentice-(\d+)$/)?.[1];
    const oldSlot = oldSlotNumber
      ? ($(`assignment-slot-${playerId}-apprentice-${oldSlotNumber}`)?.querySelector('.assignment-slot') as HTMLElement | null)
      : null;
    const newHolder = $(`assignment-slot-${playerId}-apprentice-assistant`);
    const newSlot = newHolder?.querySelector('.assignment-slot') as HTMLElement | null;
    const card = oldSlot?.querySelector('.assignment-card') as HTMLElement | null;

    if (!el) {
      meeples.addMeeple(moved);
    } else {
      const animationManager = await getAnimationManager();
      const slides: Promise<unknown>[] = [
        animationManager.slideAndAttach(el, target, { duration: 500, fromPlaceholder: 'off', toPlaceholder: 'off' }),
      ];
      if (card && oldSlot && newSlot) {
        slides.push(animationManager.slideAndAttach(card, newSlot, { duration: 500, fromPlaceholder: 'off', toPlaceholder: 'off' }));
      }
      await Promise.all(slides);
    }

    if (card && oldSlot && newSlot) {
      newSlot.classList.add('assigned');
      newHolder?.classList.remove('slot-available');
      for (const key of ['characterId', 'assignmentId']) {
        if (oldSlot.dataset[key] !== undefined) newSlot.dataset[key] = oldSlot.dataset[key];
        delete oldSlot.dataset[key];
      }
      oldSlot.classList.remove('assigned');
    }
  }
}
