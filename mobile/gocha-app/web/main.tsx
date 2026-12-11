import 'react-native-gesture-handler';
import { AppRegistry } from 'react-native';
import { name as appName } from '../app.json';
import App from '../App';
import { takeChatLinkFromLocation } from '../src/notifications/chatLink';
import { takePaymentReturnFromLocation } from '../src/commerce/paymentReturn';

const root = document.getElementById('root');

if (!root) {
  throw new Error('Missing #root element');
}

// A web push opens `/?account=…&conversation=…`. Read it before the app and
// its router touch the address bar.
// Back from Stripe (3-15): a card check returns with its keys (and a chat
// link), owner onboarding with `payments=`. Taken first; the chat link stays.
takePaymentReturnFromLocation();
takeChatLinkFromLocation();

AppRegistry.registerComponent(appName, () => App);
AppRegistry.runApplication(appName, { rootTag: root });
