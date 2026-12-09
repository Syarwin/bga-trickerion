import { State } from '../framework/State';
import { getCurrentPlayerId } from '../framework/utils';
import { formatIcon } from '../format';
/**
 * Map actionId from backend → DOM element id on the board.
 * Workshop actions are per-player, resolved at runtime.
 * 'enhance_character' is handled via shard-boost elements.
 */
const ACTION_DOM_IDS = {
    // Downtown
    learn_trick: 'downtown-learn-trick',
    hire_character: 'downtown-hire-character',
    take_coins: 'downtown-take-coins',
    reroll_die: 'downtown-reroll-die',
    set_die: 'downtown-set-die',
    // Market Row
    buy: 'market-buy',
    order: 'market-order',
    quick_order: 'market-quick-order',
    // Theater
    set_up_trick: 'theater-set-up-trick',
    reschedule: 'theater-reschedule',
    // Dark Alley
    draw_Assignment_cards: 'alley-draw-first-card',
    fortune_telling: 'alley-fortune-telling',
};
/** Workshop actions (per-player DOM: workshop-{playerId}-{action}) */
const WORKSHOP_ACTION_DOM_SUFFIXES = {
    prepare: 'prepare',
    move_trick: 'move-tricks',
    move_components: 'move-components',
    move_apprentice: 'move-apprentice',
};
/**
 * Map backend locationId prefix → shard-boost DOM element id.
 * Resolved by matching the start of the current location string.
 */
const LOCATION_SHARD_BOOST_IDS = {
    'board-downtown': 'downtown-shard-boost',
    'board-market-row': 'market-shard-boost',
    'board-dark-alley': 'alley-shard-boost',
    'board-workshop': 'workshop-{playerId}-shard-boost',
};
export class PlayLocationAction extends State {
    onEnteringState(args, isCurrentPlayerActive) {
        if (!isCurrentPlayerActive)
            return;
        const playerId = getCurrentPlayerId();
        for (const [actionId, action] of Object.entries(args.availableActions)) {
            const domId = this._resolveDomId(actionId, args.locationId, playerId);
            this.actionOnClick(domId, 'actPlayAction', { actionId });
        }
        if (args.locationId.startsWith('board-workshop')) {
            for (const [actionId, action] of Object.entries(args.availableActions)) {
                this.addActionBtn(this._workshopLabel(actionId, action), 'actPlayAction', { actionId }, { color: 'secondary' });
            }
        }
    }
    _workshopLabel(actionId, action) {
        const apCost = ` (${action.actionPoints ?? 1}${formatIcon('action-point')})`;
        switch (actionId) {
            case 'prepare':
                return _('Prepare a trick');
            case 'move_trick':
                return _('Move tricks') + apCost;
            case 'move_components':
                return _('Move components') + apCost;
            case 'move_apprentice':
                return _('Move apprentice') + apCost;
            case 'enhance_character':
                return _('Enhance character') + ` (${action.shardCost ?? 1}${formatIcon('shard')})`;
            default:
                return actionId;
        }
    }
    /**
     * Resolve a backend action ID to a DOM element ID.
     * Workshop actions are per-player: workshop-{playerId}-{action_suffix}.
     */
    _resolveDomId(actionId, locationId, playerId) {
        // Shard boost
        if (actionId === 'enhance_character') {
            // Determine which section of the board we're on
            for (const [prefix, idTemplate] of Object.entries(LOCATION_SHARD_BOOST_IDS)) {
                if (locationId.startsWith(prefix)) {
                    return idTemplate.replace('{playerId}', String(playerId));
                }
            }
        }
        // Check direct map first
        if (ACTION_DOM_IDS[actionId]) {
            return ACTION_DOM_IDS[actionId];
        }
        // Workshop actions
        const suffix = WORKSHOP_ACTION_DOM_SUFFIXES[actionId];
        if (suffix) {
            return `workshop-${playerId}-${suffix}`;
        }
        return null;
    }
}
