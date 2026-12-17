import { bga } from './framework/utils.js';
import { staticData } from './staticData.js';

const SVG_ICONS = [
  'action-point',
  'active-player',
  'advertise',
  'apprentice',
  'assignment',
  'assistant',
  'coin',
  'component',
  'diamond-ring',
  'die',
  'disk-apprentice',
  'disk-assistant',
  'disk-engineer',
  'disk-magician',
  'disk-manager',
  'disk',
  'end',
  'engineer',
  'fame',
  'fame-threshold',
  'link-shard',
  'link',
  'magician',
  'manager',
  'other-players',
  'performance',
  'perform',
  'shard',
  'special-assignment',
  'spend',
  'trick-marker',
  'trick',
  'spiritual',
  'escape',
  'mechanical',
  'optical',
];
const ICONS = [
  ...SVG_ICONS,
  'wood',
  'glass',
  'metal',
  'fabric',
  'rope',
  'petroleum',
  'saw',
  'animal',
  'padlock',
  'mirror',
  'disguise',
  'cog',
];

export const formatIcon = function (name: string, n = null, lowerCase = true) {
  let type = lowerCase ? name.toLowerCase() : name;

  const NO_TEXT_ICONS = [];
  let noText = NO_TEXT_ICONS.includes(name);
  let text = n == null ? '' : `<span>${n}</span>`;

  if (SVG_ICONS.includes(type)) {
    let icon = `<i class='svgicon-${type}'>`;
    //   let nGlyphs = glyphs[type];
    //   if (nGlyphs > 1) {
    //     for (let i = 1; i <= nGlyphs; i++) {
    //       icon += `<span class="path${i}"></span>`;
    //     }
    //   }
    icon += '</i>';
    return text + icon;
  }

  return `${noText ? text : ''}<div class="icon-container icon-container-${type}"><div class="trickerion-meeple meeple-${type}">${
    noText ? '' : text
  }</div></div>`;
};

export const formatString = function (str: string) {
  str = str.replaceAll('\n', '<br />');
  ICONS.forEach((name) => {
    str = str.replaceAll(new RegExp('<' + name + '>', 'g'), formatIcon(name));
  });
  str = str.replaceAll(new RegExp('<bullet>', 'g'), '&nbsp;&nbsp;·');
  str = str.replace(/\{\{([^\}]+)\}\}/gi, '<span class="emph">$1</span>'); // Replace {{my wrapped text}} by <span class="emph">my wrapped text</span>

  return str;
};

export const NOT_AVAILABLE = 'not-available';
export const ANY = 'any';

/** Human-readable labels for tooltips */
export const getFaceLabels = function (): Record<string, Record<string | number, string>> {
  return {
    trick: {
      escape: _('Escape'),
      mechanical: _('Mechanical'),
      optical: _('Optical'),
      spiritual: _('Spiritual'),
      any: _('Any'),
    },
    character: {
      apprentice: _('Apprentice'),
      assistant: _('Assistant'),
      manager: _('Manager'),
      engineer: _('Engineer'),
    },
    money: {},
  };
};

/**
 * Get a human-readable label for a die face.
 *
 * @param face the face value (e.g., 'escape', 'apprentice', 3, 'not-available', 'any')
 * @param dieType the die type ('character', 'trick', or 'money')
 * @returns a human-readable label
 */
export function getFaceLabel(face: string | number, dieType: string): string {
  if (face === NOT_AVAILABLE) return 'X';
  if (face === ANY) return '?';

  const labels = getFaceLabels();

  if (typeof face === 'string' && labels[dieType]?.[face]) {
    return labels[dieType][face];
  }

  return `${face} ${dieType === 'money' ? 'coins' : ''}`.trim();
}

// Readable name of a die face in the log
const formatDieFace = function (face: string | number, dieType: string): string {
  // Characters and Trick categories have icons, as on the dice themselves
  if (dieType !== 'money' && face !== NOT_AVAILABLE && face !== ANY) return formatIcon(String(face));
  return dieType === 'money' && !isNaN(Number(face)) ? formatIcon('coin', face) : getFaceLabel(face, dieType);
};

export const logOverride = {
  coin: (args: { coin: string }) => {
    return formatIcon('coin');
  },
  shard: (args: { coin: string }) => {
    return formatIcon('shard');
  },
  AP: (args: { AP: string }) => {
    return formatIcon('action-point');
  },
  magician: (args: { magician: Magician }) => {
    return args.magician.type;
  },
  trick: (args: { trick: Trick }) => {
    // Enhanced trick formatting with name, suit, and category icons
    const trick = Object.assign(args.trick, staticData.tricks[args.trick?.type]);

    if (!trick) return 'unknown';

    // Get the trick type and name - use name if available, otherwise type
    const type = trick.type || 'unknown';
    const name = trick.name || '';

    // Get suit and category for icons
    const suit = trick.suit || '';
    const category = trick.category || '';

    // Build the formatted string with icons
    let result = _(name);

    // Add category icon if available
    if (category) {
      result += ` (<i class='svgicon-${category.toLowerCase()}'></i>)`;
    }

    // Add suit icon if available
    // if (suit) {
    //     result += ` <i class='svgicon-${suit.toLowerCase()}'></i>`;
    // }

    return result;
  },
  previousTrick: (args: { previousTrick?: Trick }) => {
    if (!args.previousTrick) return 'unknown';
    const trick = Object.assign(args.previousTrick, staticData.tricks[args.previousTrick.type]);

    // Get the trick type and name
    const type = trick.type || 'unknown';
    const name = trick.name || '';
    const suit = trick.suit || '';
    const category = trick.category || '';

    // Build the formatted string with icons
    let result = '';

    // Add category icon if available
    if (category) {
      result += `<i class='svgicon-${category.toLowerCase()}'></i> `;
    }

    // Add the trick name/translation
    if (name) {
      result += typeof _ !== 'undefined' ? _(name) : name;
    } else {
      result += type;
    }

    // Add suit icon if available
    if (suit) {
      result += ` <i class='svgicon-${suit.toLowerCase()}'></i>`;
    }

    return result;
  },
  character: (args: { character: Character }) => {
    const data = staticData.characters[args.character?.type];
    return data ? _(data.name) : args.character?.type;
  },
  component: (args: { component: Component }) => {
    return formatIcon('component-' + args.component.type);
  },
  secondComponent: (args: { secondComponent?: Component }) => {
    return args.secondComponent ? formatIcon('component-' + args.secondComponent.type) : args.secondComponent;
  },
  dice: (args: { dice: Dice }) => {
    return (['trick', 'character', 'money'] as const)
      .flatMap((dieType) => args.dice[dieType].map((face: string | number) => formatDieFace(face, dieType)))
      .join(', ');
  },
  dieFace: (args: { dieFace: string | number; dieType: string }) => {
    return formatDieFace(args.dieFace, args.dieType);
  },
  oldDieFace: (args: { oldDieFace: string | number; dieType: string }) => {
    return formatDieFace(args.oldDieFace, args.dieType);
  },
  newDieFace: (args: { newDieFace: string | number; dieType: string }) => {
    return formatDieFace(args.newDieFace, args.dieType);
  },
  // Translated name, tinted by theater; Cards.watchLogPerformances binds the card preview on hover
  performance: (args: { performance: Performance }) => {
    const perf = args.performance;
    const data = staticData.performances[perf?.type];
    if (!data) return perf?.type ?? 'unknown';

    return `<span class="log-performance" data-performance-id="${perf.id}" data-performance-type="${perf.type}" data-theater="${data.theater}">${_(data.name)}</span>`;
  },
  // Non-zero Yields as icons with amounts ("2 <fame> 1 <coin>")
  yields: (args: { yields: { fame?: number; coins?: number; shards?: number } }) => {
    const y = args.yields ?? {};
    const parts = [
      y.fame ? formatIcon('fame', y.fame) : '',
      y.coins ? formatIcon('coin', y.coins) : '',
      y.shards ? formatIcon('shard', y.shards) : '',
    ].filter((p) => p);
    return parts.length ? parts.join(' ') : _('nothing');
  },
  // Prophecies have no name: show what they do
  prophecy: (args: { prophecy: Prophecy }) => {
    const data = staticData.prophecies[args.prophecy?.type];
    return data ? `<i>${data.ability.map((t: string) => formatString(_(t))).join(' ')}</i>` : args.prophecy?.type;
  },
  assignments: (args: { assignments: Assignment[] }) => {
    return args.assignments
      .map((a) => {
        const data = staticData.assignments[a.type];
        return data?.name ? _(data.name) : a.type;
      })
      .join(', ');
  },
};

export const translate = function (log: string, args: Object): string {
  return bga.gameui.format_string_recursive(log, args);
};

export const onLogAdded = {};

/**
 * Get translated and properly formatted string for a component type (capitalized).
 * Maps internal component type IDs to display names.
 */
export const getComponentDisplayName = function (componentType: string): string {
  const componentMap: Record<string, string> = {
    wood: _('Wood'),
    glass: _('Glass'),
    metal: _('Metal'),
    fabric: _('Fabric'),
    rope: _('Rope'),
    petroleum: _('Petroleum'),
    saw: _('Saw'),
    animal: _('Animal'),
    padlock: _('Padlock'),
    mirror: _('Mirror'),
    disguise: _('Disguise'),
    cog: _('Cog'),
  };
  return componentMap[componentType] ?? _(componentType);
};
