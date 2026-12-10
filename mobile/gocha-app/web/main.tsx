import 'react-native-gesture-handler';
import { AppRegistry } from 'react-native';
import { name as appName } from '../app.json';
import App from '../App';
import { takeChatLinkFromLocation } from '../src/notifications/chatLink';

const root = document.getElementById('root');

if (!root) {
  throw new Error('Missing #root element');
}

// A web push opens `/?account=…&conversation=…`. Read it before the app and
// its router touch the address bar.
takeChatLinkFromLocation();

AppRegistry.registerComponent(appName, () => App);
AppRegistry.runApplication(appName, { rootTag: root });
