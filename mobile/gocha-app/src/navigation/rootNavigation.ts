import { createNavigationContainerRef } from '@react-navigation/native';

import type { AppStackParamList } from './types';

export const appNavigationRef = createNavigationContainerRef<AppStackParamList>();

export function openStatusViewer(userId: number, startItemId?: number, userIds?: number[]): void {
  if (appNavigationRef.isReady()) {
    appNavigationRef.navigate('StatusViewer', { userId, startItemId, userIds });
  }
}

export function openStatusFeed(userIds: number[], startUserId?: number): void {
  const userId = startUserId ?? userIds[0];
  if (userId == null) {
    return;
  }
  openStatusViewer(userId, undefined, userIds);
}

export function openStatusComposer(params?: AppStackParamList['StatusComposer']): void {
  if (!appNavigationRef.isReady()) {
    return;
  }
  appNavigationRef.navigate('StatusComposer', params ?? {});
}

export function openPublicProfileCard(slug: string): void {
  if (!slug) {
    return;
  }
  if (appNavigationRef.isReady()) {
    appNavigationRef.navigate('PublicProfileCard', { slug });
  }
}

/** The Chats tab screens a notification or the in-app banner can open. */
export type ChatsLinkTarget =
  | { screen: 'ChatsList' }
  | { screen: 'HiddenChats' }
  | { screen: 'ChatLock'; params: { chatId: string } }
  | { screen: 'ChatDetail'; params: { chatId: string } };

/**
 * A screen of the Chats tab from anywhere. The chat list stays underneath, so
 * Back returns to it.
 */
export function openChatsScreen(target: ChatsLinkTarget): boolean {
  if (!appNavigationRef.isReady()) {
    return false;
  }
  appNavigationRef.navigate('Main', {
    screen: 'ChatsTab',
    params: { ...target, initial: false },
  });
  return true;
}
