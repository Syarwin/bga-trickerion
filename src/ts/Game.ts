import { ConfirmTurn } from './framework/states/ConfirmTurn.js';
import { StateProcessor } from './framework/StateProcessor.js';
import {
  clearPersistantActionButtonsNode,
  clearPossible,
  clearRestartActionButtonsNode,
  debug,
  initUtils,
} from './framework/utils.js';
import { ResolveChoice } from './framework/states/ResolveChoice.js';
import { overrideGamePrototype } from './framework/overrideGamePrototype.js';
import { DummyEnd } from './framework/states/DummyEnd.js';
import { showEngine } from './framework/engine.js';
import { AnytimeActions } from './framework/states/AnytimeActions.js';
import { ChooseMagician } from './states/ChooseMagician.js';
import { LearnTrick } from './states/LearnTrick.js';
import { PickComponents } from './states/PickComponents.js';
import { HireCharacter } from './states/HireCharacter.js';
import { PrepareTrick } from './states/PrepareTrick.js';
import { Advertise } from './states/Advertise.js';
import { PlaceCharacter } from './states/PlaceCharacter.js';
import { AssignCharacters } from './states/AssignCharacters.js';
import { StartAssignment } from './states/StartAssignment.js';
import { PlayLocationAction } from './states/PlayLocationAction.js';
import { DrawAssignmentCards } from './states/DrawAssignmentCards.js';
import { MakeDieUnavailable } from './states/MakeDieUnavailable.js';
import { TakeCoins } from './states/TakeCoins.js';
import { RerollDie } from './states/RerollDie.js';
import { SetDie, ClientSetDieFace } from './states/SetDie.js';
import {
  BuyComponents,
  ClientBuyComponentsLocation,
  ClientBuyComponentsCount,
  ClientBuyComponentsBargain,
} from './states/BuyComponents.js';
import { ClientOrderComponentSlot, OrderComponent } from './states/OrderComponent.js';
import { QuickOrderComponent } from './states/QuickOrderComponent.js';
import { DiscardComponents } from './states/DiscardComponents.js';
import { DiscardTrick } from './states/DiscardTrick.js';
import { MoveTrick } from './states/MoveTrick.js';
import { MoveComponents } from './states/MoveComponents.js';
import { MoveApprentice } from './states/MoveApprentice.js';
import {
  SetupTrick,
  ClientSetupTrickSelectSlot,
  ClientSetupTrickSelectDirection,
} from './states/SetupTrick.js';
import {
  Reschedule,
  ClientRescheduleSelectPerformance,
  ClientRescheduleSelectSlot,
  ClientRescheduleSelectDirection,
} from './states/Reschedule.js';
import { Performance } from './states/Performance.js';
import { board } from './Board.js';
import notifications from './notifications/index.js';
import { EnhanceCharacter } from './states/EnhanceCharacter.js';
import { FortuneTelling } from './states/FortuneTelling.js';
import { FinishSetup } from './states/FinishSetup.js';
import { PlaceCharacters } from './states/PlaceCharacters.js';
import { cards } from './Cards.js';
import { meeples } from './Meeples.js';
import { players } from './Players.js';

export class Game {
  bga: ExtendedBga;
  stateProcessor: StateProcessor;
  gamedatas: TrickerionGamedatas;

  constructor(bga: ExtendedBga) {
    this.bga = bga;
    initUtils(this.bga);

    // Declare the State classes
    this.bga.states.register('ConfirmTurn', new ConfirmTurn(this, bga));
    this.bga.states.register('ConfirmPartialTurn', new ConfirmTurn(this, bga));
    this.bga.states.register('ResolveChoice', new ResolveChoice(this, bga));
    this.bga.states.register('client_selectAnytimeAction', new AnytimeActions(this, bga));
    this.bga.states.register('DummyEnd', new DummyEnd(this, bga));

    this.bga.states.register('ChooseMagician', new ChooseMagician(this, bga));
    this.bga.states.register('EnhanceCharacter', new EnhanceCharacter(this, bga));
    this.bga.states.register('LearnTrick', new LearnTrick(this, bga));
    this.bga.states.register('PickComponents', new PickComponents(this, bga));
    this.bga.states.register('HireCharacter', new HireCharacter(this, bga));
    this.bga.states.register('PrepareTrick', new PrepareTrick(this, bga));
    this.bga.states.register('Advertise', new Advertise(this, bga));
    this.bga.states.register('PlaceCharacter', new PlaceCharacter(this, bga));
    this.bga.states.register('AssignCharacters', new AssignCharacters(this, bga));
    this.bga.states.register('StartAssignment', new StartAssignment(this, bga));
    this.bga.states.register('Performance', new Performance(this, bga));
    this.bga.states.register('PlayLocationAction', new PlayLocationAction(this, bga));
    this.bga.states.register('DrawAssignmentCards', new DrawAssignmentCards(this, bga));
    this.bga.states.register('MakeDieUnavailable', new MakeDieUnavailable(this, bga));
    this.bga.states.register('TakeCoins', new TakeCoins(this, bga));
    this.bga.states.register('RerollDie', new RerollDie(this, bga));
    this.bga.states.register('SetDie', new SetDie(this, bga));
    this.bga.states.register('client_setDieFace', new ClientSetDieFace(this, bga));
    this.bga.states.register('BuyComponents', new BuyComponents(this, bga));
    this.bga.states.register('client_buyComponentsLocation', new ClientBuyComponentsLocation(this, bga));
    this.bga.states.register('client_buyComponentsCount', new ClientBuyComponentsCount(this, bga));
    this.bga.states.register('client_buyComponentsBargain', new ClientBuyComponentsBargain(this, bga));
    this.bga.states.register('OrderComponent', new OrderComponent(this, bga));
    this.bga.states.register('client_orderComponentSlot', new ClientOrderComponentSlot(this, bga));
    this.bga.states.register('QuickOrderComponent', new QuickOrderComponent(this, bga));
    this.bga.states.register('DiscardComponents', new DiscardComponents(this, bga));
    this.bga.states.register('DiscardTrick', new DiscardTrick(this, bga));
    this.bga.states.register('MoveTrick', new MoveTrick(this, bga));
    this.bga.states.register('MoveComponents', new MoveComponents(this, bga));
    this.bga.states.register('MoveApprentice', new MoveApprentice(this, bga));
    this.bga.states.register('SetupTrick', new SetupTrick(this, bga));
    this.bga.states.register('client_setupTrickSelectSlot', new ClientSetupTrickSelectSlot(this, bga));
    this.bga.states.register('client_setupTrickSelectDirection', new ClientSetupTrickSelectDirection(this, bga));
    this.bga.states.register('Reschedule', new Reschedule(this, bga));
    this.bga.states.register('client_rescheduleSelectPerformance', new ClientRescheduleSelectPerformance(this, bga));
    this.bga.states.register('client_rescheduleSelectSlot', new ClientRescheduleSelectSlot(this, bga));
    this.bga.states.register('client_rescheduleSelectDirection', new ClientRescheduleSelectDirection(this, bga));
    this.bga.states.register('FortuneTelling', new FortuneTelling(this, bga));
    this.bga.states.register('FinishSetup', new FinishSetup(this, bga));
    this.bga.states.register('PlaceCharacters', new PlaceCharacters(this, bga));

    this.stateProcessor = new StateProcessor(this, bga);
  }

  setup(gamedatas: TrickerionGamedatas) {
    debug('Setup', gamedatas);
    this.gamedatas = gamedatas;
    this.render(gamedatas);
    this.setupNotifications();
    overrideGamePrototype(this.bga.gameui);
  }

  render(gamedatas: TrickerionGamedatas) {
    board.init(gamedatas);
    cards.init(gamedatas);
    meeples.init(gamedatas);
    players.init(gamedatas, this, this.bga);

    window['players'] = players;
  }

  onEnteringState(stateName: string, args: Gamestate) {
    debug(`Entering state: ${stateName}`, args);
    this.stateProcessor.process(args.args, args);
  }

  onLeavingState(stateName: string, args: Gamestate) {
    clearPossible();
    clearPersistantActionButtonsNode();
    clearRestartActionButtonsNode();
  }

  ///////////////////////////////////////////////////
  //// Reaction to cometD notifications

  /*
        setupNotifications:
        
        In this method, you associate each of your game notifications with your local method to handle it.
        
        Note: game notification names correspond to "notifyAllPlayers" and "notifyPlayer" calls in
                your fivepairs.game.php file.
    
    */
  setupNotifications() {
    console.log('notifications subscriptions setup');

    // automatically listen to the notifications, based on the `notif_xxx` function on this class.
    // Uncomment the logger param to see debug information in the console about notifications.
    this.bga.notifications.setupPromiseNotifications({
      handlers: [this, ...this.bga.states.getStateClasses(), ...notifications],
      onStart: (notifName, msg, args) => {
        debug(`Notification ${notifName}`, args);
        clearPossible();
        $('pagemaintitletext').innerHTML = msg;
        $('gameaction_status').innerHTML = msg;
      },
      onEnd: (notifName, msg, args) => {
        // $('pagemaintitletext').innerHTML = '';
        // $('gameaction_status').innerHTML = '';
      },
    });
  }

  async notif_refreshUI(args: RefreshUIArgs) {
    this.bga.gameArea.getElement().innerHTML = '';

    for (const playerId in args.data.players) {
      this.bga.playerPanels.getElement(+playerId).innerHTML = '';
    }

    Object.entries(args.data).forEach(([key, value]) => (this.bga.gameui.gamedatas[key] = value));
    this.render(args.data as TrickerionGamedatas);
  }

  async notif_newTurn(args: NewTurnArgs) {
    this.gamedatas.globals.currentTurn = args.turn;
    board.updateTurnCounter(args.turn);
  }

  async notif_clearTurn(args: ClearTurnArgs) {
    this.bga.gameui.cancelLogs(args.notifIds);
  }

  async notif_engineShown(args: EngineShownArgs) {
    showEngine(args.engine);
  }
}
