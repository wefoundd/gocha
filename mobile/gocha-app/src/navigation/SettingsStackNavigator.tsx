import { createNativeStackNavigator } from '@react-navigation/native-stack';

import { AdminReviewScreen } from '../screens/settings/AdminReviewScreen';
import { AccountsScreen } from '../screens/settings/AccountsScreen';
import { MyBusinessListingsScreen } from '../screens/settings/MyBusinessListingsScreen';
import { BusinessVerificationScreen } from '../screens/settings/BusinessVerificationScreen';
import { ProfileModeScreen } from '../screens/settings/ProfileModeScreen';
import { ProfileSettingsScreen } from '../screens/settings/ProfileSettingsScreen';
import { SettingsScreen } from '../screens/settings/SettingsScreen';
import { SubmitBusinessScreen } from '../screens/settings/SubmitBusinessScreen';
import { UsernameSettingsScreen } from '../screens/settings/UsernameSettingsScreen';
import { LanguageSettingsScreen } from '../screens/settings/LanguageSettingsScreen';
import { BusinessAiSetupScreen } from '../screens/businesses/BusinessAiSetupScreen';
import { BusinessListingFormScreen } from '../screens/businesses/BusinessListingFormScreen';
import { BusinessPhotosScreen } from '../screens/businesses/BusinessPhotosScreen';
import { BusinessPaymentsScreen } from '../screens/businesses/BusinessPaymentsScreen';
import { CatalogEditorScreen } from '../screens/businesses/CatalogEditorScreen';
import { OrdersScreen } from '../screens/businesses/OrdersScreen';
import { OrderDetailScreen } from '../screens/businesses/OrderDetailScreen';
import { BlockedChatsScreen } from '../screens/chats/BlockedChatsScreen';
import { ChatLabelsSettingsScreen } from '../screens/chats/ChatLabelsSettingsScreen';
import { ChatListsSettingsScreen } from '../screens/chats/ChatListsSettingsScreen';
import { HiddenChatsScreen } from '../screens/chats/HiddenChatsScreen';
import { ProfileCardsScreen } from '../screens/settings/ProfileCardsScreen';
import { AddProfileCardScreen } from '../screens/settings/AddProfileCardScreen';
import { EditProfileCardScreen } from '../screens/settings/EditProfileCardScreen';
import { ProfileCardRequestsScreen } from '../screens/settings/ProfileCardRequestsScreen';
import { DisappearingMessagesSettingsScreen } from '../screens/settings/DisappearingMessagesSettingsScreen';
import { StatusSettingsScreen } from '../screens/settings/StatusSettingsScreen';
import { ComponentGalleryScreen } from '../screens/dev/ComponentGalleryScreen';
import type { SettingsStackParamList } from './types';

const Stack = createNativeStackNavigator<SettingsStackParamList>();

export function SettingsStackNavigator() {
  return (
    <Stack.Navigator screenOptions={{ headerShown: false }}>
      <Stack.Screen name="SettingsHome" component={SettingsScreen} />
      <Stack.Screen name="ProfileSettings" component={ProfileSettingsScreen} />
      <Stack.Screen name="Accounts" component={AccountsScreen} />
      <Stack.Screen name="ProfileMode" component={ProfileModeScreen} />
      <Stack.Screen name="SubmitBusiness" component={SubmitBusinessScreen} />
      <Stack.Screen name="MyBusinessListings" component={MyBusinessListingsScreen} />
      <Stack.Screen name="BusinessListingForm" component={BusinessListingFormScreen} />
      <Stack.Screen name="BusinessAiSetup" component={BusinessAiSetupScreen} />
      <Stack.Screen name="BusinessVerification" component={BusinessVerificationScreen} />
      <Stack.Screen name="BusinessCatalog" component={CatalogEditorScreen} />
      <Stack.Screen name="BusinessPhotos" component={BusinessPhotosScreen} />
      <Stack.Screen name="BusinessOrders" component={OrdersScreen} />
      <Stack.Screen name="BusinessPayments" component={BusinessPaymentsScreen} />
      <Stack.Screen name="OrderHistory" component={OrdersScreen} />
      <Stack.Screen name="OrderDetail" component={OrderDetailScreen} />
      <Stack.Screen name="UsernameSettings" component={UsernameSettingsScreen} />
      <Stack.Screen name="LanguageSettings" component={LanguageSettingsScreen} />
      <Stack.Screen name="BlockedChats" component={BlockedChatsScreen} />
      <Stack.Screen name="AdminReview" component={AdminReviewScreen} />
      <Stack.Screen name="ChatListsSettings" component={ChatListsSettingsScreen} />
      <Stack.Screen name="ChatLabelsSettings" component={ChatLabelsSettingsScreen} />
      <Stack.Screen name="HiddenChats" component={HiddenChatsScreen} />
      <Stack.Screen name="ProfileCards" component={ProfileCardsScreen} />
      <Stack.Screen name="AddProfileCard" component={AddProfileCardScreen} />
      <Stack.Screen name="EditProfileCard" component={EditProfileCardScreen} />
      <Stack.Screen name="ProfileCardRequests" component={ProfileCardRequestsScreen} />
      <Stack.Screen name="StatusSettings" component={StatusSettingsScreen} />
      <Stack.Screen
        name="DisappearingMessagesSettings"
        component={DisappearingMessagesSettingsScreen}
      />
      {__DEV__ ? (
        <Stack.Screen name="ComponentGallery" component={ComponentGalleryScreen} />
      ) : null}
    </Stack.Navigator>
  );
}
