import { AssignmentNotifications } from './AssignmentNotifications.js';
import { CharacterNotifications } from './CharacterNotifications.js';
import { ComponentNotifications } from './ComponentNotifications.js';
import { DieNotifications } from './DieNotifications.js';
import { MarketRowNotifications } from './MarketRowNotifications.js';
import { PerformanceNotifications } from './PerformanceNotifications.js';
import { PlayerNotifications } from './PlayerNotifications.js';
import { PosterNotifications } from './PosterNotifications.js';
import { ProphecyNotifications } from './ProphecyNotifications.js';
import { TrickMarkerNotifications } from './TrickMarkerNotifications.js';
import { TrickNotifications } from './TrickNotifications.js';

export default [
  new AssignmentNotifications(),
  new CharacterNotifications(),
  new ComponentNotifications(),
  new DieNotifications(),
  new MarketRowNotifications(),
  new PerformanceNotifications(),
  new PlayerNotifications(),
  new PosterNotifications(),
  new ProphecyNotifications(),
  new TrickNotifications(),
  new TrickMarkerNotifications(),
];
