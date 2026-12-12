import { DEFAULT_LANGUAGE, type AppLanguageCode } from './languages';
import { isScreenStringKey, screenString, type ScreenStringKey } from './screenStrings';
import { settingsString, type SettingsStringKey } from './settingsStrings';
import { chatString, type ChatStringKey } from './chatStrings';
import { businessString, type BusinessStringKey } from './businessStrings';
import { catalogString, type CatalogStringKey } from './catalogStrings';
import { photoString, type PhotoStringKey } from './photoStrings';
import { orderString, type OrderStringKey } from './orderStrings';
import { commerceString, type CommerceStringKey } from './commerceStrings';
import { aiSetupString, type AiSetupStringKey } from './aiSetupStrings';
import { paymentString, type PaymentStringKey } from './paymentStrings';
import { aiConsentString, type AiConsentStringKey } from './aiConsentStrings';
import { catchUpString, type CatchUpStringKey } from './catchUpStrings';
import { suggestedReplyString, type SuggestedReplyStringKey } from './suggestedReplyStrings';
import { findItString, type FindItStringKey } from './findItStrings';
import { aiOrderingString, type AiOrderingStringKey } from './aiOrderingStrings';

/**
 * Every key `t()` accepts: this file's keys, the settings keys in
 * settingsStrings.ts (2-03 batch A), the screen keys in screenStrings.ts
 * (2-03 batch B), the chat keys in chatStrings.ts (2-03 batch C) and the
 * Gocha Business keys in businessStrings.ts (Phase 3) and the catalog keys in
 * catalogStrings.ts (3-09) and the business photo keys in photoStrings.ts (3-07)
 * and the order screen keys in orderStrings.ts (3-12) and the ordering /
 * booking keys in commerceStrings.ts (3-11) and the "Set up with AI" keys in
 * aiSetupStrings.ts (3-06) and the payment keys in paymentStrings.ts (3-15)
 * and the AI consent update keys in aiConsentStrings.ts (4-02)
 * and the Catch Up upgrade keys in catchUpStrings.ts (4-05)
 * and the Find it keys in findItStrings.ts (4-08)
 * and the AI ordering keys in aiOrderingStrings.ts (4-09).
 */
export type StringKey =
  | CoreStringKey
  | SettingsStringKey
  | ScreenStringKey
  | ChatStringKey
  | BusinessStringKey
  | CatalogStringKey
  | PhotoStringKey
  | OrderStringKey
  | CommerceStringKey
  | AiSetupStringKey
  | AiConsentStringKey
  | CatchUpStringKey
  | SuggestedReplyStringKey
  | FindItStringKey
  | AiOrderingStringKey
  | PaymentStringKey;

type CoreStringKey =
  | 'tabs.chats'
  | 'tabs.catchUp'
  | 'tabs.discover'
  | 'tabs.calls'
  | 'tabs.settings'
  | 'settings.title'
  | 'settings.account'
  | 'settings.language'
  | 'settings.chats'
  | 'settings.privacy'
  | 'settings.notifications'
  | 'settings.ai'
  | 'settings.appearance'
  | 'settings.lightMode'
  | 'settings.signOut'
  | 'settings.signOutThis'
  | 'settings.accounts'
  | 'accounts.logo'
  | 'accounts.logoUnread'
  | 'status.reply'
  | 'status.message'
  | 'status.replyPlaceholder'
  | 'settings.chatProfile'
  | 'settings.username'
  | 'settings.profileCards'
  | 'settings.myListings'
  | 'settings.listBusiness'
  | 'settings.adminReview'
  | 'settings.verified'
  | 'language.title'
  | 'language.subtitle'
  | 'language.saved'
  | 'language.couldNotSave'
  | 'chat.showOriginal'
  | 'chat.showTranslation'
  | 'chat.showTranscript'
  | 'chat.hideTranscript'
  | 'chat.transcribing'
  | 'chat.placeholder'
  | 'chat.typingOne'
  | 'chat.typingTwo'
  | 'chat.typingMany'
  | 'auth.tagline'
  | 'auth.signInNote'
  | 'auth.signUp'
  | 'auth.signIn'
  | 'status.myStatus'
  | 'status.add'
  | 'status.post'
  | 'status.text'
  | 'status.photo'
  | 'status.video'
  | 'status.color'
  | 'status.textPlaceholder'
  | 'status.captionPlaceholder'
  | 'status.textRequired'
  | 'status.postFailed'
  | 'status.loadFailed'
  | 'status.delete'
  | 'status.deleteFailed'
  | 'status.seenBy'
  | 'status.viewersFailed'
  | 'status.closeViewers'
  | 'status.noViews'
  | 'status.viewer'
  | 'status.confirmDeleteTitle'
  | 'status.confirmDeleteBody'
  | 'status.edit'
  | 'status.save'
  | 'status.empty'
  | 'status.manageHint'
  | 'status.updateFailed'
  | 'status.mediaRequired'
  | 'notifications.genericTitle'
  | 'notifications.newMessage'
  | 'notifications.openChatHint'
  | 'notifications.switchTitle'
  | 'notifications.switchBody'
  | 'notifications.switchConfirm'
  | 'calls.voiceCall'
  | 'calls.videoCall'
  | 'calls.missedVoice'
  | 'calls.missedVideo'
  | 'calls.notAnswered'
  | 'calls.callBack'
  | 'calls.calling'
  | 'calls.incomingVoice'
  | 'calls.incomingVideo'
  | 'calls.connecting'
  | 'calls.reconnecting'
  | 'calls.accept'
  | 'calls.decline'
  | 'calls.cancel'
  | 'calls.hangUp'
  | 'calls.mute'
  | 'calls.unmute'
  | 'calls.cameraOn'
  | 'calls.cameraOff'
  | 'calls.flipCamera'
  | 'calls.speaker'
  | 'calls.poorConnection'
  | 'calls.outcomeEnded'
  | 'calls.outcomeDeclined'
  | 'calls.outcomeNoAnswer'
  | 'calls.outcomeMissed'
  | 'calls.outcomeCancelled'
  | 'calls.outcomeAnsweredElsewhere'
  | 'calls.outcomeBusy'
  | 'calls.outcomeBlocked'
  | 'calls.outcomeUnavailable'
  | 'calls.outcomeFailed'
  | 'calls.outcomeUpdateRequired'
  | 'calls.alreadyInCallTitle'
  | 'calls.alreadyInCallBody'
  | 'calls.leaveOtherCall'
  | 'calls.close'
  | 'calls.unknownPeer'
  | 'calls.micUnavailable'
  | 'calls.groupCallInProgress'
  | 'calls.join'
  | 'calls.inCallCount'
  | 'calls.incomingGroupVoice'
  | 'calls.incomingGroupVideo'
  | 'calls.participants'
  | 'calls.you'
  | 'calls.stateInCall'
  | 'calls.stateRinging'
  | 'calls.stateNotInCall'
  | 'calls.muted'
  | 'calls.audioOnly'
  | 'calls.outcomeLeft'
  | 'calls.outcomeDisconnected'
  | 'calls.outcomeTooLarge'
  | 'calls.encrypted'
  | 'calls.outcomeEncryptionFailed'
  | 'calls.nextPage'
  | 'calls.previousPage'
  | 'calls.historyEmpty'
  | 'calls.historyFailed'
  | 'calls.retry'
  | 'calls.incoming'
  | 'calls.outgoing'
  | 'calls.missed'
  | 'calls.openChat'
  | 'calls.groupCall';

type Dictionary = Record<CoreStringKey, string>;

const en: Dictionary = {
  'tabs.chats': 'Chats',
  'tabs.catchUp': 'Catch up',
  'tabs.discover': 'Discover',
  'tabs.calls': 'Calls',
  'tabs.settings': 'Settings',
  'settings.title': 'Settings',
  'settings.account': 'ACCOUNT',
  'settings.language': 'Language',
  'settings.chats': 'CHATS',
  'settings.privacy': 'PRIVACY',
  'settings.notifications': 'NOTIFICATIONS',
  'settings.ai': 'AI SETTINGS',
  'settings.appearance': 'APPEARANCE',
  'settings.lightMode': 'Light mode',
  'settings.signOut': 'Sign out',
  'settings.signOutThis': 'Sign out of this account',
  'settings.accounts': 'Accounts',
  'accounts.logo': 'View statuses. Hold to switch account.',
  'accounts.logoUnread': 'View statuses. Other accounts have new messages. Hold to switch account.',
  'status.reply': 'Reply',
  'status.message': 'Message',
  'status.replyPlaceholder': 'Message',
  'settings.chatProfile': 'Chat profile',
  'settings.username': 'Username',
  'settings.profileCards': 'Profile cards',
  'settings.myListings': 'My business listings',
  'settings.listBusiness': 'List a new business',
  'settings.adminReview': 'Admin review queue',
  'settings.verified': 'Verified',
  'language.title': 'Language',
  'language.subtitle': 'App language and incoming message translations in chats and groups. New accounts default to the language of your country.',
  'language.saved': 'Language saved.',
  'language.couldNotSave': 'Could not save language.',
  'chat.showOriginal': 'Show original',
  'chat.showTranslation': 'Show translation',
  'chat.showTranscript': 'Show transcript',
  'chat.hideTranscript': 'Hide transcript',
  'chat.transcribing': 'Transcribing…',
  'chat.placeholder': 'Message',
  'chat.typingOne': '{name} is typing',
  'chat.typingTwo': '{name1} and {name2} are typing',
  'chat.typingMany': 'Several people are typing',
  'auth.tagline': 'Connect. Catch up. Discover.',
  'auth.signInNote': 'Sign in with email or phone.',
  'auth.signUp': 'Sign up',
  'auth.signIn': 'Sign in',
  'status.myStatus': 'My status',
  'status.add': 'Add status',
  'status.post': 'Post',
  'status.text': 'Text',
  'status.photo': 'Photo',
  'status.video': 'Video',
  'status.color': 'Color',
  'status.textPlaceholder': 'Type a status',
  'status.captionPlaceholder': 'Add a caption',
  'status.textRequired': 'Write something first.',
  'status.postFailed': 'Could not post that status.',
  'status.loadFailed': 'Could not load status.',
  'status.delete': 'Delete',
  'status.deleteFailed': 'Could not delete that status.',
  'status.seenBy': 'Seen by',
  'status.viewersFailed': 'Could not load viewers.',
  'status.closeViewers': 'Close',
  'status.noViews': 'No views yet',
  'status.viewer': 'Status',
  'status.confirmDeleteTitle': 'Delete this status?',
  'status.confirmDeleteBody': 'This status will be removed for everyone.',
  'status.edit': 'Edit status',
  'status.save': 'Save',
  'status.empty': 'No status updates yet.',
  'status.manageHint': 'Add, edit, or delete your 24-hour status updates.',
  'status.updateFailed': 'Could not save that status.',
  'status.mediaRequired': 'Choose a photo or video.',
  'notifications.genericTitle': 'Gocha',
  'notifications.newMessage': 'New message',
  'notifications.openChatHint': 'Opens the chat',
  'notifications.switchTitle': 'Switch account?',
  'notifications.switchBody': 'Switch to {name} to open this chat?',
  'notifications.switchConfirm': 'Switch',
  'calls.voiceCall': 'Voice call',
  'calls.videoCall': 'Video call',
  'calls.missedVoice': 'Missed voice call',
  'calls.missedVideo': 'Missed video call',
  'calls.notAnswered': 'Not answered',
  'calls.callBack': 'Call back',
  'calls.calling': 'Calling…',
  'calls.incomingVoice': 'Incoming voice call',
  'calls.incomingVideo': 'Incoming video call',
  'calls.connecting': 'Connecting…',
  'calls.reconnecting': 'Reconnecting…',
  'calls.accept': 'Accept',
  'calls.decline': 'Decline',
  'calls.cancel': 'Cancel',
  'calls.hangUp': 'End call',
  'calls.mute': 'Mute',
  'calls.unmute': 'Unmute',
  'calls.cameraOn': 'Turn camera on',
  'calls.cameraOff': 'Turn camera off',
  'calls.flipCamera': 'Switch camera',
  'calls.speaker': 'Speaker',
  'calls.poorConnection': 'Poor connection',
  'calls.outcomeEnded': 'Call ended',
  'calls.outcomeDeclined': 'Call declined',
  'calls.outcomeNoAnswer': 'No answer',
  'calls.outcomeMissed': 'Missed call',
  'calls.outcomeCancelled': 'Call cancelled',
  'calls.outcomeAnsweredElsewhere': 'Answered on another device',
  'calls.outcomeBusy': 'Busy on another call',
  'calls.outcomeBlocked': 'You can\'t call this person',
  'calls.outcomeUnavailable': 'Calls are not available right now',
  'calls.outcomeFailed': 'Call couldn\'t connect',
  'calls.outcomeUpdateRequired': 'Update Gocha to join this call',
  'calls.alreadyInCallTitle': 'You\'re already in a call',
  'calls.alreadyInCallBody': 'Leave that call to start a new one.',
  'calls.leaveOtherCall': 'Leave that call',
  'calls.close': 'Close',
  'calls.unknownPeer': 'Gocha user',
  'calls.micUnavailable': 'Microphone is off: allow it in Settings to be heard',
  'calls.groupCallInProgress': 'Call in progress',
  'calls.join': 'Join',
  'calls.inCallCount': '{count} in call',
  'calls.incomingGroupVoice': 'Incoming group voice call',
  'calls.incomingGroupVideo': 'Incoming group video call',
  'calls.participants': 'Participants',
  'calls.you': 'You',
  'calls.stateInCall': 'In call',
  'calls.stateRinging': 'Ringing',
  'calls.stateNotInCall': 'Not in call',
  'calls.muted': 'Muted',
  'calls.audioOnly': 'Video paused: weak connection',
  'calls.outcomeLeft': 'You left the call',
  'calls.outcomeDisconnected': 'You were disconnected',
  'calls.outcomeTooLarge': 'Too many people for this call',
  'calls.encrypted': 'Encrypted',
  'calls.outcomeEncryptionFailed': 'Couldn\'t encrypt this call on this device',
  'calls.nextPage': 'Next page',
  'calls.previousPage': 'Previous page',
  'calls.historyEmpty': 'No calls yet',
  'calls.historyFailed': 'Could not load your calls',
  'calls.retry': 'Try again',
  'calls.incoming': 'Incoming',
  'calls.outgoing': 'Outgoing',
  'calls.missed': 'Missed',
  'calls.openChat': 'Open chat',
  'calls.groupCall': 'Group call',
};

const he: Dictionary = {
  ...en,
  'tabs.chats': 'צ׳אטים',
  'tabs.catchUp': 'קאצ׳ אפ',
  'tabs.discover': 'גלה',
  'tabs.calls': 'שיחות',
  'tabs.settings': 'הגדרות',
  'settings.title': 'הגדרות',
  'settings.account': 'חשבון',
  'settings.language': 'שפה',
  'settings.chats': 'צ׳אטים',
  'settings.privacy': 'פרטיות',
  'settings.notifications': 'התראות',
  'settings.ai': 'הגדרות בינה מלאכותית',
  'settings.appearance': 'מראה',
  'settings.lightMode': 'מצב בהיר',
  'settings.signOut': 'התנתקות',
  'settings.signOutThis': 'התנתקות מהחשבון הזה',
  'settings.accounts': 'חשבונות',
  'accounts.logo': 'צפה בסטטוסים. החזק להחלפת חשבון.',
  'accounts.logoUnread': 'צפה בסטטוסים. לחשבונות אחרים יש הודעות חדשות. החזק להחלפת חשבון.',
  'status.reply': 'השב',
  'status.message': 'הודעה',
  'status.replyPlaceholder': 'הודעה',
  'settings.chatProfile': 'פרופיל צ׳אט',
  'settings.username': 'שם משתמש',
  'settings.profileCards': 'כרטיסי פרופיל',
  'settings.myListings': 'העסק שלי',
  'settings.listBusiness': 'הוסף עסק חדש',
  'settings.adminReview': 'תור בדיקת מנהל',
  'settings.verified': 'מאומת',
  'language.title': 'שפה',
  'language.subtitle': 'שפת האפליקציה ותרגום הודעות נכנסות בצ׳אטים ובקבוצות. חשבונות חדשים מקבלים את שפת מדינת המוצא.',
  'language.saved': 'השפה נשמרה.',
  'language.couldNotSave': 'לא ניתן לשמור את השפה.',
  'chat.showOriginal': 'הצג מקור',
  'chat.showTranslation': 'הצג תרגום',
  'chat.showTranscript': 'הצג תמלול',
  'chat.hideTranscript': 'הסתר תמלול',
  'chat.transcribing': 'מתמלל…',
  'chat.placeholder': 'הודעה',
  'auth.tagline': 'התחברו. תתעדכנו. תגלו.',
  'auth.signInNote': 'התחברות עם אימייל או טלפון.',
  'auth.signUp': 'הרשמה',
  'auth.signIn': 'התחברות',
  'notifications.newMessage': 'הודעה חדשה',
  'notifications.openChatHint': 'פותח את הצ׳אט',
  'status.myStatus': 'הסטטוס שלי',
  'status.add': 'הוסף סטטוס',
  'status.post': 'פרסם',
  'status.text': 'טקסט',
  'status.photo': 'תמונה',
  'status.video': 'וידאו',
  'status.color': 'צבע',
  'status.textPlaceholder': 'כתוב סטטוס',
  'status.captionPlaceholder': 'הוסף כיתוב',
  'status.textRequired': 'כתוב משהו קודם.',
  'status.postFailed': 'לא ניתן לפרסם את הסטטוס.',
  'status.loadFailed': 'לא ניתן לטעון את הסטטוס.',
  'status.delete': 'מחק',
  'status.deleteFailed': 'לא ניתן למחוק את הסטטוס.',
  'status.seenBy': 'נצפה על ידי',
  'status.viewersFailed': 'לא ניתן לטעון צפיות.',
  'status.closeViewers': 'סגור',
  'status.noViews': 'אין צפיות עדיין',
  'status.viewer': 'סטטוס',
  'status.confirmDeleteTitle': 'למחוק את הסטטוס?',
  'status.confirmDeleteBody': 'הסטטוס יוסר לכולם.',
  'status.edit': 'ערוך סטטוס',
  'status.save': 'שמור',
  'status.empty': 'אין עדכוני סטטוס עדיין.',
  'status.manageHint': 'הוסף, ערוך או מחק את עדכוני הסטטוס ל-24 שעות.',
  'status.updateFailed': 'לא ניתן לשמור את הסטטוס.',
  'status.mediaRequired': 'בחר תמונה או סרטון.',
  'calls.voiceCall': 'שיחה קולית',
  'calls.videoCall': 'שיחת וידאו',
  'calls.missedVoice': 'שיחה קולית שלא נענתה',
  'calls.missedVideo': 'שיחת וידאו שלא נענתה',
  'calls.notAnswered': 'לא נענתה',
  'calls.callBack': 'התקשר בחזרה',
  'calls.calling': 'מתקשר…',
  'calls.incomingVoice': 'שיחה קולית נכנסת',
  'calls.incomingVideo': 'שיחת וידאו נכנסת',
  'calls.connecting': 'מתחבר…',
  'calls.reconnecting': 'מתחבר מחדש…',
  'calls.accept': 'קבל',
  'calls.decline': 'דחה',
  'calls.cancel': 'ביטול',
  'calls.hangUp': 'סיים שיחה',
  'calls.mute': 'השתק',
  'calls.unmute': 'בטל השתקה',
  'calls.cameraOn': 'הפעל מצלמה',
  'calls.cameraOff': 'כבה מצלמה',
  'calls.flipCamera': 'החלף מצלמה',
  'calls.speaker': 'רמקול',
  'calls.poorConnection': 'חיבור חלש',
  'calls.outcomeEnded': 'השיחה הסתיימה',
  'calls.outcomeDeclined': 'השיחה נדחתה',
  'calls.outcomeNoAnswer': 'אין מענה',
  'calls.outcomeMissed': 'שיחה שלא נענתה',
  'calls.outcomeCancelled': 'השיחה בוטלה',
  'calls.outcomeAnsweredElsewhere': 'נענתה במכשיר אחר',
  'calls.outcomeBusy': 'תפוס בשיחה אחרת',
  'calls.outcomeBlocked': 'אי אפשר להתקשר לאדם הזה',
  'calls.outcomeUnavailable': 'שיחות לא זמינות כרגע',
  'calls.outcomeFailed': 'לא ניתן לחבר את השיחה',
  'calls.outcomeUpdateRequired': 'עדכן את Gocha כדי להצטרף לשיחה',
  'calls.alreadyInCallTitle': 'אתה כבר בשיחה',
  'calls.alreadyInCallBody': 'צא מהשיחה ההיא כדי להתחיל שיחה חדשה.',
  'calls.leaveOtherCall': 'צא מהשיחה ההיא',
  'calls.close': 'סגור',
  'calls.unknownPeer': 'משתמש Gocha',
  'calls.micUnavailable': 'המיקרופון כבוי: אפשר אותו בהגדרות כדי שישמעו אותך',
  'calls.groupCallInProgress': 'שיחה מתקיימת',
  'calls.join': 'הצטרפות',
  'calls.inCallCount': '{count} בשיחה',
  'calls.incomingGroupVoice': 'שיחה קולית קבוצתית נכנסת',
  'calls.incomingGroupVideo': 'שיחת וידאו קבוצתית נכנסת',
  'calls.participants': 'משתתפים',
  'calls.you': 'את/ה',
  'calls.stateInCall': 'בשיחה',
  'calls.stateRinging': 'מצלצל',
  'calls.stateNotInCall': 'לא בשיחה',
  'calls.muted': 'מושתק',
  'calls.audioOnly': 'הווידאו הושהה: חיבור חלש',
  'calls.outcomeLeft': 'יצאת מהשיחה',
  'calls.outcomeDisconnected': 'נותקת מהשיחה',
  'calls.outcomeTooLarge': 'יותר מדי אנשים לשיחה הזו',
  'calls.encrypted': 'מוצפנת',
  'calls.outcomeEncryptionFailed': 'לא ניתן להצפין את השיחה במכשיר הזה',
  'calls.nextPage': 'הדף הבא',
  'calls.previousPage': 'הדף הקודם',
  'calls.historyEmpty': 'אין עדיין שיחות',
  'calls.historyFailed': 'לא ניתן לטעון את השיחות',
  'calls.retry': 'נסה שוב',
  'calls.incoming': 'נכנסת',
  'calls.outgoing': 'יוצאת',
  'calls.missed': 'לא נענתה',
  'calls.openChat': 'פתח צ׳אט',
  'calls.groupCall': 'שיחה קבוצתית',
};

const es: Dictionary = {
  ...en,
  'status.reply': 'Responder',
  'status.message': 'Mensaje',
  'status.replyPlaceholder': 'Mensaje',
  'status.myStatus': 'Mi estado',
  'status.add': 'Añadir estado',
  'status.post': 'Publicar',
  'status.text': 'Texto',
  'status.photo': 'Foto',
  'status.video': 'Vídeo',
  'status.color': 'Color',
  'status.textPlaceholder': 'Escribe un estado',
  'status.captionPlaceholder': 'Añade un pie de foto',
  'status.textRequired': 'Escribe algo primero.',
  'status.postFailed': 'No se pudo publicar el estado.',
  'status.loadFailed': 'No se pudo cargar el estado.',
  'status.delete': 'Eliminar',
  'status.deleteFailed': 'No se pudo eliminar el estado.',
  'status.seenBy': 'Visto por',
  'status.viewersFailed': 'No se pudieron cargar las vistas.',
  'status.closeViewers': 'Cerrar',
  'status.noViews': 'Aún sin vistas',
  'status.viewer': 'Estado',
  'status.confirmDeleteTitle': '¿Eliminar este estado?',
  'status.confirmDeleteBody': 'Este estado se eliminará para todos.',
  'status.edit': 'Editar estado',
  'status.save': 'Guardar',
  'status.empty': 'Aún no hay estados.',
  'status.manageHint': 'Añade, edita o elimina tus estados de 24 horas.',
  'status.updateFailed': 'No se pudo guardar el estado.',
  'status.mediaRequired': 'Elige una foto o un vídeo.',
  'tabs.chats': 'Chats',
  'tabs.catchUp': 'Resumen',
  'tabs.discover': 'Descubrir',
  'tabs.calls': 'Llamadas',
  'tabs.settings': 'Ajustes',
  'settings.title': 'Ajustes',
  'settings.account': 'CUENTA',
  'settings.language': 'Idioma',
  'settings.chats': 'CHATS',
  'settings.privacy': 'PRIVACIDAD',
  'settings.notifications': 'NOTIFICACIONES',
  'settings.ai': 'AJUSTES DE IA',
  'settings.appearance': 'APARIENCIA',
  'settings.lightMode': 'Modo claro',
  'settings.signOut': 'Cerrar sesión',
  'settings.signOutThis': 'Cerrar sesión de esta cuenta',
  'settings.accounts': 'Cuentas',
  'settings.chatProfile': 'Perfil de chat',
  'settings.username': 'Nombre de usuario',
  'settings.profileCards': 'Tarjetas de perfil',
  'settings.myListings': 'Mis negocios',
  'settings.listBusiness': 'Publicar un negocio',
  'settings.adminReview': 'Cola de revisión',
  'settings.verified': 'Verificado',
  'language.title': 'Idioma',
  'language.subtitle': 'Idioma de la app y traducción de mensajes recibidos en chats y grupos. Las cuentas nuevas usan el idioma de tu país.',
  'language.saved': 'Idioma guardado.',
  'language.couldNotSave': 'No se pudo guardar el idioma.',
  'chat.showOriginal': 'Ver original',
  'chat.showTranslation': 'Ver traducción',
  'chat.showTranscript': 'Ver transcripción',
  'chat.hideTranscript': 'Ocultar transcripción',
  'chat.transcribing': 'Transcribiendo…',
  'chat.placeholder': 'Mensaje',
  'auth.tagline': 'Conecta. Ponte al día. Descubre.',
  'auth.signInNote': 'Entra con email o teléfono.',
  'auth.signUp': 'Crear cuenta',
  'auth.signIn': 'Iniciar sesión',
  'notifications.newMessage': 'Nuevo mensaje',
  'notifications.openChatHint': 'Abre el chat',
  'calls.voiceCall': 'Llamada de voz',
  'calls.videoCall': 'Videollamada',
  'calls.missedVoice': 'Llamada de voz perdida',
  'calls.missedVideo': 'Videollamada perdida',
  'calls.notAnswered': 'Sin respuesta',
  'calls.callBack': 'Devolver llamada',
  'calls.calling': 'Llamando…',
  'calls.incomingVoice': 'Llamada de voz entrante',
  'calls.incomingVideo': 'Videollamada entrante',
  'calls.connecting': 'Conectando…',
  'calls.reconnecting': 'Reconectando…',
  'calls.accept': 'Aceptar',
  'calls.decline': 'Rechazar',
  'calls.cancel': 'Cancelar',
  'calls.hangUp': 'Colgar',
  'calls.mute': 'Silenciar',
  'calls.unmute': 'Activar micrófono',
  'calls.cameraOn': 'Activar cámara',
  'calls.cameraOff': 'Desactivar cámara',
  'calls.flipCamera': 'Cambiar cámara',
  'calls.speaker': 'Altavoz',
  'calls.poorConnection': 'Conexión débil',
  'calls.outcomeEnded': 'Llamada finalizada',
  'calls.outcomeDeclined': 'Llamada rechazada',
  'calls.outcomeNoAnswer': 'Sin respuesta',
  'calls.outcomeMissed': 'Llamada perdida',
  'calls.outcomeCancelled': 'Llamada cancelada',
  'calls.outcomeAnsweredElsewhere': 'Contestada en otro dispositivo',
  'calls.outcomeBusy': 'Ocupado en otra llamada',
  'calls.outcomeBlocked': 'No puedes llamar a esta persona',
  'calls.outcomeUnavailable': 'Las llamadas no están disponibles ahora',
  'calls.outcomeFailed': 'No se pudo conectar la llamada',
  'calls.outcomeUpdateRequired': 'Actualiza Gocha para unirte a esta llamada',
  'calls.alreadyInCallTitle': 'Ya estás en una llamada',
  'calls.alreadyInCallBody': 'Sal de esa llamada para empezar otra.',
  'calls.leaveOtherCall': 'Salir de esa llamada',
  'calls.close': 'Cerrar',
  'calls.unknownPeer': 'Usuario de Gocha',
  'calls.micUnavailable': 'Micrófono desactivado: permítelo en Ajustes para que te oigan',
  'calls.groupCallInProgress': 'Llamada en curso',
  'calls.join': 'Unirse',
  'calls.inCallCount': '{count} en la llamada',
  'calls.incomingGroupVoice': 'Llamada de voz grupal entrante',
  'calls.incomingGroupVideo': 'Videollamada grupal entrante',
  'calls.participants': 'Participantes',
  'calls.you': 'Tú',
  'calls.stateInCall': 'En la llamada',
  'calls.stateRinging': 'Sonando',
  'calls.stateNotInCall': 'No está en la llamada',
  'calls.muted': 'Silenciado',
  'calls.audioOnly': 'Video en pausa: conexión débil',
  'calls.outcomeLeft': 'Saliste de la llamada',
  'calls.outcomeDisconnected': 'Se cortó tu conexión',
  'calls.outcomeTooLarge': 'Demasiadas personas para esta llamada',
  'calls.encrypted': 'Cifrada',
  'calls.outcomeEncryptionFailed': 'No se pudo cifrar la llamada en este dispositivo',
  'calls.nextPage': 'Página siguiente',
  'calls.previousPage': 'Página anterior',
  'calls.historyEmpty': 'Aún no hay llamadas',
  'calls.historyFailed': 'No se pudieron cargar tus llamadas',
  'calls.retry': 'Reintentar',
  'calls.incoming': 'Entrante',
  'calls.outgoing': 'Saliente',
  'calls.missed': 'Perdida',
  'calls.openChat': 'Abrir chat',
  'calls.groupCall': 'Llamada grupal',
};

const fr: Dictionary = {
  ...en,
  'status.reply': 'Répondre',
  'status.message': 'Message',
  'status.replyPlaceholder': 'Message',
  'status.myStatus': 'Mon statut',
  'status.add': 'Ajouter un statut',
  'status.post': 'Publier',
  'status.text': 'Texte',
  'status.photo': 'Photo',
  'status.video': 'Vidéo',
  'status.color': 'Couleur',
  'status.textPlaceholder': 'Écrivez un statut',
  'status.captionPlaceholder': 'Ajouter une légende',
  'status.textRequired': 'Écrivez d\'abord quelque chose.',
  'status.postFailed': 'Impossible de publier ce statut.',
  'status.loadFailed': 'Impossible de charger le statut.',
  'status.delete': 'Supprimer',
  'status.deleteFailed': 'Impossible de supprimer ce statut.',
  'status.seenBy': 'Vu par',
  'status.viewersFailed': 'Impossible de charger les vues.',
  'status.closeViewers': 'Fermer',
  'status.noViews': 'Aucune vue pour le moment',
  'status.viewer': 'Statut',
  'status.confirmDeleteTitle': 'Supprimer ce statut ?',
  'status.confirmDeleteBody': 'Ce statut sera supprimé pour tout le monde.',
  'status.edit': 'Modifier le statut',
  'status.save': 'Enregistrer',
  'status.empty': 'Aucun statut pour le moment.',
  'status.manageHint': 'Ajoutez, modifiez ou supprimez vos statuts de 24 heures.',
  'status.updateFailed': 'Impossible d’enregistrer ce statut.',
  'status.mediaRequired': 'Choisissez une photo ou une vidéo.',
  'tabs.chats': 'Discussions',
  'tabs.catchUp': 'Résumé',
  'tabs.discover': 'Découvrir',
  'tabs.calls': 'Appels',
  'tabs.settings': 'Réglages',
  'settings.title': 'Réglages',
  'settings.account': 'COMPTE',
  'settings.language': 'Langue',
  'settings.chats': 'DISCUSSIONS',
  'settings.privacy': 'CONFIDENTIALITÉ',
  'settings.notifications': 'NOTIFICATIONS',
  'settings.ai': 'RÉGLAGES IA',
  'settings.appearance': 'APPARENCE',
  'settings.lightMode': 'Mode clair',
  'settings.signOut': 'Se déconnecter',
  'settings.signOutThis': 'Se déconnecter de ce compte',
  'settings.accounts': 'Comptes',
  'settings.chatProfile': 'Profil de discussion',
  'settings.username': 'Nom d’utilisateur',
  'settings.profileCards': 'Cartes de profil',
  'settings.myListings': 'Mes entreprises',
  'settings.listBusiness': 'Ajouter une entreprise',
  'settings.adminReview': 'File d’examen',
  'settings.verified': 'Vérifié',
  'language.title': 'Langue',
  'language.subtitle': 'Langue de l’app et traduction des messages reçus dans les discussions et les groupes. Les nouveaux comptes utilisent la langue de votre pays.',
  'language.saved': 'Langue enregistrée.',
  'language.couldNotSave': 'Impossible d’enregistrer la langue.',
  'chat.showOriginal': 'Voir l’original',
  'chat.showTranslation': 'Voir la traduction',
  'chat.showTranscript': 'Afficher la transcription',
  'chat.hideTranscript': 'Masquer la transcription',
  'chat.transcribing': 'Transcription…',
  'chat.placeholder': 'Message',
  'auth.tagline': 'Connectez-vous. Rattrapez. Découvrez.',
  'auth.signInNote': 'Connexion par e-mail ou téléphone.',
  'auth.signUp': 'S’inscrire',
  'auth.signIn': 'Se connecter',
  'notifications.newMessage': 'Nouveau message',
  'notifications.openChatHint': 'Ouvre la discussion',
  'calls.voiceCall': 'Appel vocal',
  'calls.videoCall': 'Appel vidéo',
  'calls.missedVoice': 'Appel vocal manqué',
  'calls.missedVideo': 'Appel vidéo manqué',
  'calls.notAnswered': 'Sans réponse',
  'calls.callBack': 'Rappeler',
  'calls.calling': 'Appel en cours…',
  'calls.incomingVoice': 'Appel vocal entrant',
  'calls.incomingVideo': 'Appel vidéo entrant',
  'calls.connecting': 'Connexion…',
  'calls.reconnecting': 'Reconnexion…',
  'calls.accept': 'Accepter',
  'calls.decline': 'Refuser',
  'calls.cancel': 'Annuler',
  'calls.hangUp': 'Raccrocher',
  'calls.mute': 'Couper le micro',
  'calls.unmute': 'Activer le micro',
  'calls.cameraOn': 'Activer la caméra',
  'calls.cameraOff': 'Désactiver la caméra',
  'calls.flipCamera': 'Changer de caméra',
  'calls.speaker': 'Haut-parleur',
  'calls.poorConnection': 'Connexion faible',
  'calls.outcomeEnded': 'Appel terminé',
  'calls.outcomeDeclined': 'Appel refusé',
  'calls.outcomeNoAnswer': 'Pas de réponse',
  'calls.outcomeMissed': 'Appel manqué',
  'calls.outcomeCancelled': 'Appel annulé',
  'calls.outcomeAnsweredElsewhere': 'Répondu sur un autre appareil',
  'calls.outcomeBusy': 'Occupé sur un autre appel',
  'calls.outcomeBlocked': 'Vous ne pouvez pas appeler cette personne',
  'calls.outcomeUnavailable': 'Les appels ne sont pas disponibles pour le moment',
  'calls.outcomeFailed': 'Impossible de connecter l’appel',
  'calls.outcomeUpdateRequired': 'Mettez à jour Gocha pour rejoindre cet appel',
  'calls.alreadyInCallTitle': 'Vous êtes déjà en appel',
  'calls.alreadyInCallBody': 'Quittez cet appel pour en commencer un autre.',
  'calls.leaveOtherCall': 'Quitter cet appel',
  'calls.close': 'Fermer',
  'calls.unknownPeer': 'Utilisateur Gocha',
  'calls.micUnavailable': 'Micro désactivé : autorisez-le dans Réglages pour être entendu',
  'calls.groupCallInProgress': 'Appel en cours',
  'calls.join': 'Rejoindre',
  'calls.inCallCount': '{count} dans l’appel',
  'calls.incomingGroupVoice': 'Appel vocal de groupe entrant',
  'calls.incomingGroupVideo': 'Appel vidéo de groupe entrant',
  'calls.participants': 'Participants',
  'calls.you': 'Vous',
  'calls.stateInCall': 'Dans l’appel',
  'calls.stateRinging': 'Sonnerie',
  'calls.stateNotInCall': 'Pas dans l’appel',
  'calls.muted': 'Micro coupé',
  'calls.audioOnly': 'Vidéo en pause : connexion faible',
  'calls.outcomeLeft': 'Vous avez quitté l’appel',
  'calls.outcomeDisconnected': 'Vous avez été déconnecté',
  'calls.outcomeTooLarge': 'Trop de personnes pour cet appel',
  'calls.encrypted': 'Chiffré',
  'calls.outcomeEncryptionFailed': 'Impossible de chiffrer l’appel sur cet appareil',
  'calls.nextPage': 'Page suivante',
  'calls.previousPage': 'Page précédente',
  'calls.historyEmpty': 'Aucun appel pour l’instant',
  'calls.historyFailed': 'Impossible de charger vos appels',
  'calls.retry': 'Réessayer',
  'calls.incoming': 'Entrant',
  'calls.outgoing': 'Sortant',
  'calls.missed': 'Manqué',
  'calls.openChat': 'Ouvrir la discussion',
  'calls.groupCall': 'Appel de groupe',
};

const ar: Dictionary = {
  ...en,
  'status.reply': 'رد',
  'status.message': 'رسالة',
  'status.replyPlaceholder': 'رسالة',
  'status.myStatus': 'حالتي',
  'status.add': 'إضافة حالة',
  'status.post': 'نشر',
  'status.text': 'نص',
  'status.photo': 'صورة',
  'status.video': 'فيديو',
  'status.color': 'لون',
  'status.textPlaceholder': 'اكتب حالة',
  'status.captionPlaceholder': 'أضف تعليقًا',
  'status.textRequired': 'اكتب شيئًا أولًا.',
  'status.postFailed': 'تعذّر نشر هذه الحالة.',
  'status.loadFailed': 'تعذّر تحميل الحالة.',
  'status.delete': 'حذف',
  'status.deleteFailed': 'تعذّر حذف هذه الحالة.',
  'status.seenBy': 'شاهدها',
  'status.viewersFailed': 'تعذّر تحميل المشاهدات.',
  'status.closeViewers': 'إغلاق',
  'status.noViews': 'لا توجد مشاهدات بعد',
  'status.viewer': 'الحالة',
  'status.confirmDeleteTitle': 'حذف هذه الحالة؟',
  'status.confirmDeleteBody': 'ستُحذف هذه الحالة لدى الجميع.',
  'status.edit': 'تعديل الحالة',
  'status.save': 'حفظ',
  'status.empty': 'لا توجد حالات بعد.',
  'status.manageHint': 'أضف حالاتك لمدة 24 ساعة أو عدّلها أو احذفها.',
  'status.updateFailed': 'تعذّر حفظ هذه الحالة.',
  'status.mediaRequired': 'اختر صورة أو فيديو.',
  'tabs.chats': 'الدردشات',
  'tabs.catchUp': 'الملخص',
  'tabs.discover': 'اكتشف',
  'tabs.calls': 'المكالمات',
  'tabs.settings': 'الإعدادات',
  'settings.title': 'الإعدادات',
  'settings.account': 'الحساب',
  'settings.language': 'اللغة',
  'settings.chats': 'الدردشات',
  'settings.privacy': 'الخصوصية',
  'settings.notifications': 'الإشعارات',
  'settings.ai': 'إعدادات الذكاء الاصطناعي',
  'settings.appearance': 'المظهر',
  'settings.lightMode': 'الوضع الفاتح',
  'settings.signOut': 'تسجيل الخروج',
  'settings.signOutThis': 'تسجيل الخروج من هذا الحساب',
  'settings.accounts': 'الحسابات',
  'settings.chatProfile': 'ملف الدردشة',
  'settings.username': 'اسم المستخدم',
  'settings.profileCards': 'بطاقات الملف',
  'settings.myListings': 'أعمالي',
  'settings.listBusiness': 'إضافة عمل جديد',
  'settings.adminReview': 'قائمة مراجعة المشرف',
  'settings.verified': 'موثّق',
  'language.title': 'اللغة',
  'language.subtitle': 'لغة التطبيق وترجمة الرسائل الواردة في الدردشات والمجموعات. الحسابات الجديدة تستخدم لغة بلدك.',
  'language.saved': 'تم حفظ اللغة.',
  'language.couldNotSave': 'تعذر حفظ اللغة.',
  'chat.showOriginal': 'عرض الأصل',
  'chat.showTranslation': 'عرض الترجمة',
  'chat.showTranscript': 'عرض النص',
  'chat.hideTranscript': 'إخفاء النص',
  'chat.transcribing': 'جارٍ التفريغ…',
  'chat.placeholder': 'رسالة',
  'auth.tagline': 'تواصل. تابع. اكتشف.',
  'auth.signInNote': 'تسجيل الدخول بالبريد أو الهاتف.',
  'auth.signUp': 'إنشاء حساب',
  'auth.signIn': 'تسجيل الدخول',
  'notifications.newMessage': 'رسالة جديدة',
  'notifications.openChatHint': 'يفتح المحادثة',
  'calls.voiceCall': 'مكالمة صوتية',
  'calls.videoCall': 'مكالمة فيديو',
  'calls.missedVoice': 'مكالمة صوتية فائتة',
  'calls.missedVideo': 'مكالمة فيديو فائتة',
  'calls.notAnswered': 'لم يتم الرد',
  'calls.callBack': 'معاودة الاتصال',
  'calls.calling': 'جارٍ الاتصال…',
  'calls.incomingVoice': 'مكالمة صوتية واردة',
  'calls.incomingVideo': 'مكالمة فيديو واردة',
  'calls.connecting': 'جارٍ التوصيل…',
  'calls.reconnecting': 'جارٍ إعادة الاتصال…',
  'calls.accept': 'قبول',
  'calls.decline': 'رفض',
  'calls.cancel': 'إلغاء',
  'calls.hangUp': 'إنهاء المكالمة',
  'calls.mute': 'كتم الصوت',
  'calls.unmute': 'إلغاء الكتم',
  'calls.cameraOn': 'تشغيل الكاميرا',
  'calls.cameraOff': 'إيقاف الكاميرا',
  'calls.flipCamera': 'تبديل الكاميرا',
  'calls.speaker': 'مكبر الصوت',
  'calls.poorConnection': 'اتصال ضعيف',
  'calls.outcomeEnded': 'انتهت المكالمة',
  'calls.outcomeDeclined': 'تم رفض المكالمة',
  'calls.outcomeNoAnswer': 'لا يوجد رد',
  'calls.outcomeMissed': 'مكالمة فائتة',
  'calls.outcomeCancelled': 'تم إلغاء المكالمة',
  'calls.outcomeAnsweredElsewhere': 'تم الرد على جهاز آخر',
  'calls.outcomeBusy': 'مشغول بمكالمة أخرى',
  'calls.outcomeBlocked': 'لا يمكنك الاتصال بهذا الشخص',
  'calls.outcomeUnavailable': 'المكالمات غير متاحة الآن',
  'calls.outcomeFailed': 'تعذر توصيل المكالمة',
  'calls.outcomeUpdateRequired': 'حدّث Gocha للانضمام إلى هذه المكالمة',
  'calls.alreadyInCallTitle': 'أنت بالفعل في مكالمة',
  'calls.alreadyInCallBody': 'غادر تلك المكالمة لبدء مكالمة جديدة.',
  'calls.leaveOtherCall': 'مغادرة تلك المكالمة',
  'calls.close': 'إغلاق',
  'calls.unknownPeer': 'مستخدم Gocha',
  'calls.micUnavailable': 'الميكروفون متوقف: اسمح به في الإعدادات ليسمعك الآخرون',
  'calls.groupCallInProgress': 'مكالمة جارية',
  'calls.join': 'انضمام',
  'calls.inCallCount': '{count} في المكالمة',
  'calls.incomingGroupVoice': 'مكالمة صوتية جماعية واردة',
  'calls.incomingGroupVideo': 'مكالمة فيديو جماعية واردة',
  'calls.participants': 'المشاركون',
  'calls.you': 'أنت',
  'calls.stateInCall': 'في المكالمة',
  'calls.stateRinging': 'يرن',
  'calls.stateNotInCall': 'ليس في المكالمة',
  'calls.muted': 'مكتوم',
  'calls.audioOnly': 'الفيديو متوقف: اتصال ضعيف',
  'calls.outcomeLeft': 'غادرت المكالمة',
  'calls.outcomeDisconnected': 'انقطع اتصالك',
  'calls.outcomeTooLarge': 'عدد كبير جدًا لهذه المكالمة',
  'calls.encrypted': 'مشفّرة',
  'calls.outcomeEncryptionFailed': 'تعذر تشفير المكالمة على هذا الجهاز',
  'calls.nextPage': 'الصفحة التالية',
  'calls.previousPage': 'الصفحة السابقة',
  'calls.historyEmpty': 'لا توجد مكالمات بعد',
  'calls.historyFailed': 'تعذر تحميل مكالماتك',
  'calls.retry': 'إعادة المحاولة',
  'calls.incoming': 'واردة',
  'calls.outgoing': 'صادرة',
  'calls.missed': 'فائتة',
  'calls.openChat': 'فتح الدردشة',
  'calls.groupCall': 'مكالمة جماعية',
};

const ru: Dictionary = {
  ...en,
  'status.reply': 'Ответить',
  'status.message': 'Сообщение',
  'status.replyPlaceholder': 'Сообщение',
  'status.myStatus': 'Мой статус',
  'status.add': 'Добавить статус',
  'status.post': 'Опубликовать',
  'status.text': 'Текст',
  'status.photo': 'Фото',
  'status.video': 'Видео',
  'status.color': 'Цвет',
  'status.textPlaceholder': 'Напишите статус',
  'status.captionPlaceholder': 'Добавьте подпись',
  'status.textRequired': 'Сначала напишите что-нибудь.',
  'status.postFailed': 'Не удалось опубликовать статус.',
  'status.loadFailed': 'Не удалось загрузить статус.',
  'status.delete': 'Удалить',
  'status.deleteFailed': 'Не удалось удалить статус.',
  'status.seenBy': 'Просмотрели',
  'status.viewersFailed': 'Не удалось загрузить просмотры.',
  'status.closeViewers': 'Закрыть',
  'status.noViews': 'Пока нет просмотров',
  'status.viewer': 'Статус',
  'status.confirmDeleteTitle': 'Удалить этот статус?',
  'status.confirmDeleteBody': 'Статус будет удалён для всех.',
  'status.edit': 'Изменить статус',
  'status.save': 'Сохранить',
  'status.empty': 'Статусов пока нет.',
  'status.manageHint': 'Добавляйте, изменяйте и удаляйте статусы на 24 часа.',
  'status.updateFailed': 'Не удалось сохранить статус.',
  'status.mediaRequired': 'Выберите фото или видео.',
  'tabs.chats': 'Чаты',
  'tabs.catchUp': 'Сводка',
  'tabs.discover': 'Обзор',
  'tabs.calls': 'Звонки',
  'tabs.settings': 'Настройки',
  'settings.title': 'Настройки',
  'settings.account': 'АККАУНТ',
  'settings.language': 'Язык',
  'settings.chats': 'ЧАТЫ',
  'settings.privacy': 'КОНФИДЕНЦИАЛЬНОСТЬ',
  'settings.notifications': 'УВЕДОМЛЕНИЯ',
  'settings.ai': 'НАСТРОЙКИ ИИ',
  'settings.appearance': 'ОФОРМЛЕНИЕ',
  'settings.lightMode': 'Светлая тема',
  'settings.signOut': 'Выйти',
  'settings.signOutThis': 'Выйти из этого аккаунта',
  'settings.accounts': 'Аккаунты',
  'settings.chatProfile': 'Профиль чата',
  'settings.username': 'Имя пользователя',
  'settings.profileCards': 'Карточки профиля',
  'settings.myListings': 'Мои компании',
  'settings.listBusiness': 'Добавить компанию',
  'settings.adminReview': 'Очередь проверки',
  'settings.verified': 'Подтверждён',
  'language.title': 'Язык',
  'language.subtitle': 'Язык приложения и перевод входящих сообщений в чатах и группах. Новые аккаунты получают язык вашей страны.',
  'language.saved': 'Язык сохранён.',
  'language.couldNotSave': 'Не удалось сохранить язык.',
  'chat.showOriginal': 'Показать оригинал',
  'chat.showTranslation': 'Показать перевод',
  'chat.showTranscript': 'Показать расшифровку',
  'chat.hideTranscript': 'Скрыть расшифровку',
  'chat.transcribing': 'Расшифровка…',
  'chat.placeholder': 'Сообщение',
  'auth.tagline': 'Общайтесь. Будьте в курсе. Открывайте.',
  'auth.signInNote': 'Вход по почте или телефону.',
  'auth.signUp': 'Регистрация',
  'auth.signIn': 'Войти',
  'notifications.newMessage': 'Новое сообщение',
  'notifications.openChatHint': 'Открывает чат',
  'calls.voiceCall': 'Голосовой звонок',
  'calls.videoCall': 'Видеозвонок',
  'calls.missedVoice': 'Пропущенный голосовой звонок',
  'calls.missedVideo': 'Пропущенный видеозвонок',
  'calls.notAnswered': 'Без ответа',
  'calls.callBack': 'Перезвонить',
  'calls.calling': 'Вызов…',
  'calls.incomingVoice': 'Входящий голосовой звонок',
  'calls.incomingVideo': 'Входящий видеозвонок',
  'calls.connecting': 'Подключение…',
  'calls.reconnecting': 'Переподключение…',
  'calls.accept': 'Принять',
  'calls.decline': 'Отклонить',
  'calls.cancel': 'Отмена',
  'calls.hangUp': 'Завершить',
  'calls.mute': 'Выключить микрофон',
  'calls.unmute': 'Включить микрофон',
  'calls.cameraOn': 'Включить камеру',
  'calls.cameraOff': 'Выключить камеру',
  'calls.flipCamera': 'Сменить камеру',
  'calls.speaker': 'Динамик',
  'calls.poorConnection': 'Слабое соединение',
  'calls.outcomeEnded': 'Звонок завершён',
  'calls.outcomeDeclined': 'Звонок отклонён',
  'calls.outcomeNoAnswer': 'Нет ответа',
  'calls.outcomeMissed': 'Пропущенный звонок',
  'calls.outcomeCancelled': 'Звонок отменён',
  'calls.outcomeAnsweredElsewhere': 'Принят на другом устройстве',
  'calls.outcomeBusy': 'Занят другим звонком',
  'calls.outcomeBlocked': 'Вы не можете позвонить этому человеку',
  'calls.outcomeUnavailable': 'Звонки сейчас недоступны',
  'calls.outcomeFailed': 'Не удалось подключить звонок',
  'calls.outcomeUpdateRequired': 'Обновите Gocha, чтобы присоединиться к звонку',
  'calls.alreadyInCallTitle': 'Вы уже в звонке',
  'calls.alreadyInCallBody': 'Завершите тот звонок, чтобы начать новый.',
  'calls.leaveOtherCall': 'Завершить тот звонок',
  'calls.close': 'Закрыть',
  'calls.unknownPeer': 'Пользователь Gocha',
  'calls.micUnavailable': 'Микрофон выключен: разрешите его в настройках, чтобы вас слышали',
  'calls.groupCallInProgress': 'Идёт звонок',
  'calls.join': 'Присоединиться',
  'calls.inCallCount': '{count} в звонке',
  'calls.incomingGroupVoice': 'Входящий групповой аудиозвонок',
  'calls.incomingGroupVideo': 'Входящий групповой видеозвонок',
  'calls.participants': 'Участники',
  'calls.you': 'Вы',
  'calls.stateInCall': 'В звонке',
  'calls.stateRinging': 'Звонит',
  'calls.stateNotInCall': 'Не в звонке',
  'calls.muted': 'Микрофон выключен',
  'calls.audioOnly': 'Видео приостановлено: слабая связь',
  'calls.outcomeLeft': 'Вы вышли из звонка',
  'calls.outcomeDisconnected': 'Соединение прервано',
  'calls.outcomeTooLarge': 'Слишком много людей для этого звонка',
  'calls.encrypted': 'Зашифровано',
  'calls.outcomeEncryptionFailed': 'Не удалось зашифровать звонок на этом устройстве',
  'calls.nextPage': 'Следующая страница',
  'calls.previousPage': 'Предыдущая страница',
  'calls.historyEmpty': 'Звонков пока нет',
  'calls.historyFailed': 'Не удалось загрузить звонки',
  'calls.retry': 'Повторить',
  'calls.incoming': 'Входящий',
  'calls.outgoing': 'Исходящий',
  'calls.missed': 'Пропущенный',
  'calls.openChat': 'Открыть чат',
  'calls.groupCall': 'Групповой звонок',
};

const de: Dictionary = {
  ...en,
  'status.reply': 'Antworten',
  'status.message': 'Nachricht',
  'status.replyPlaceholder': 'Nachricht',
  'status.myStatus': 'Mein Status',
  'status.add': 'Status hinzufügen',
  'status.post': 'Posten',
  'status.text': 'Text',
  'status.photo': 'Foto',
  'status.video': 'Video',
  'status.color': 'Farbe',
  'status.textPlaceholder': 'Status schreiben',
  'status.captionPlaceholder': 'Bildunterschrift hinzufügen',
  'status.textRequired': 'Schreib zuerst etwas.',
  'status.postFailed': 'Status konnte nicht gepostet werden.',
  'status.loadFailed': 'Status konnte nicht geladen werden.',
  'status.delete': 'Löschen',
  'status.deleteFailed': 'Status konnte nicht gelöscht werden.',
  'status.seenBy': 'Gesehen von',
  'status.viewersFailed': 'Aufrufe konnten nicht geladen werden.',
  'status.closeViewers': 'Schließen',
  'status.noViews': 'Noch keine Aufrufe',
  'status.viewer': 'Status',
  'status.confirmDeleteTitle': 'Diesen Status löschen?',
  'status.confirmDeleteBody': 'Dieser Status wird für alle entfernt.',
  'status.edit': 'Status bearbeiten',
  'status.save': 'Speichern',
  'status.empty': 'Noch keine Status-Updates.',
  'status.manageHint': 'Füge deine 24-Stunden-Status hinzu, bearbeite oder lösche sie.',
  'status.updateFailed': 'Status konnte nicht gespeichert werden.',
  'status.mediaRequired': 'Wähle ein Foto oder Video.',
  'tabs.chats': 'Chats',
  'tabs.catchUp': 'Überblick',
  'tabs.discover': 'Entdecken',
  'tabs.calls': 'Anrufe',
  'tabs.settings': 'Einstellungen',
  'settings.title': 'Einstellungen',
  'settings.account': 'KONTO',
  'settings.language': 'Sprache',
  'settings.chats': 'CHATS',
  'settings.privacy': 'DATENSCHUTZ',
  'settings.notifications': 'BENACHRICHTIGUNGEN',
  'settings.ai': 'KI-EINSTELLUNGEN',
  'settings.appearance': 'DARSTELLUNG',
  'settings.lightMode': 'Heller Modus',
  'settings.signOut': 'Abmelden',
  'settings.signOutThis': 'Von diesem Konto abmelden',
  'settings.accounts': 'Konten',
  'settings.chatProfile': 'Chat-Profil',
  'settings.username': 'Benutzername',
  'settings.profileCards': 'Profilkarten',
  'settings.myListings': 'Meine Unternehmen',
  'settings.listBusiness': 'Unternehmen eintragen',
  'settings.adminReview': 'Admin-Prüfung',
  'settings.verified': 'Verifiziert',
  'language.title': 'Sprache',
  'language.subtitle': 'App-Sprache und Übersetzung eingehender Nachrichten in Chats und Gruppen. Neue Konten nutzen die Sprache deines Landes.',
  'language.saved': 'Sprache gespeichert.',
  'language.couldNotSave': 'Sprache konnte nicht gespeichert werden.',
  'chat.showOriginal': 'Original anzeigen',
  'chat.showTranslation': 'Übersetzung anzeigen',
  'chat.showTranscript': 'Transkript anzeigen',
  'chat.hideTranscript': 'Transkript ausblenden',
  'chat.transcribing': 'Wird transkribiert…',
  'chat.placeholder': 'Nachricht',
  'auth.tagline': 'Verbinden. Aufholen. Entdecken.',
  'auth.signInNote': 'Mit E-Mail oder Telefon anmelden.',
  'auth.signUp': 'Registrieren',
  'auth.signIn': 'Anmelden',
  'notifications.newMessage': 'Neue Nachricht',
  'notifications.openChatHint': 'Öffnet den Chat',
  'calls.voiceCall': 'Sprachanruf',
  'calls.videoCall': 'Videoanruf',
  'calls.missedVoice': 'Verpasster Sprachanruf',
  'calls.missedVideo': 'Verpasster Videoanruf',
  'calls.notAnswered': 'Nicht angenommen',
  'calls.callBack': 'Zurückrufen',
  'calls.calling': 'Anruf läuft…',
  'calls.incomingVoice': 'Eingehender Sprachanruf',
  'calls.incomingVideo': 'Eingehender Videoanruf',
  'calls.connecting': 'Verbinden…',
  'calls.reconnecting': 'Erneut verbinden…',
  'calls.accept': 'Annehmen',
  'calls.decline': 'Ablehnen',
  'calls.cancel': 'Abbrechen',
  'calls.hangUp': 'Auflegen',
  'calls.mute': 'Stummschalten',
  'calls.unmute': 'Stummschaltung aufheben',
  'calls.cameraOn': 'Kamera einschalten',
  'calls.cameraOff': 'Kamera ausschalten',
  'calls.flipCamera': 'Kamera wechseln',
  'calls.speaker': 'Lautsprecher',
  'calls.poorConnection': 'Schwache Verbindung',
  'calls.outcomeEnded': 'Anruf beendet',
  'calls.outcomeDeclined': 'Anruf abgelehnt',
  'calls.outcomeNoAnswer': 'Keine Antwort',
  'calls.outcomeMissed': 'Verpasster Anruf',
  'calls.outcomeCancelled': 'Anruf abgebrochen',
  'calls.outcomeAnsweredElsewhere': 'Auf einem anderen Gerät angenommen',
  'calls.outcomeBusy': 'In einem anderen Anruf',
  'calls.outcomeBlocked': 'Du kannst diese Person nicht anrufen',
  'calls.outcomeUnavailable': 'Anrufe sind gerade nicht verfügbar',
  'calls.outcomeFailed': 'Anruf konnte nicht verbunden werden',
  'calls.outcomeUpdateRequired': 'Aktualisiere Gocha, um diesem Anruf beizutreten',
  'calls.alreadyInCallTitle': 'Du bist bereits in einem Anruf',
  'calls.alreadyInCallBody': 'Verlasse diesen Anruf, um einen neuen zu starten.',
  'calls.leaveOtherCall': 'Diesen Anruf verlassen',
  'calls.close': 'Schließen',
  'calls.unknownPeer': 'Gocha-Nutzer',
  'calls.micUnavailable': 'Mikrofon aus: erlaube es in den Einstellungen, damit man dich hört',
  'calls.groupCallInProgress': 'Anruf läuft',
  'calls.join': 'Beitreten',
  'calls.inCallCount': '{count} im Anruf',
  'calls.incomingGroupVoice': 'Eingehender Gruppen-Sprachanruf',
  'calls.incomingGroupVideo': 'Eingehender Gruppen-Videoanruf',
  'calls.participants': 'Teilnehmende',
  'calls.you': 'Du',
  'calls.stateInCall': 'Im Anruf',
  'calls.stateRinging': 'Klingelt',
  'calls.stateNotInCall': 'Nicht im Anruf',
  'calls.muted': 'Stumm',
  'calls.audioOnly': 'Video pausiert: schwache Verbindung',
  'calls.outcomeLeft': 'Du hast den Anruf verlassen',
  'calls.outcomeDisconnected': 'Deine Verbindung wurde getrennt',
  'calls.outcomeTooLarge': 'Zu viele Personen für diesen Anruf',
  'calls.encrypted': 'Verschlüsselt',
  'calls.outcomeEncryptionFailed': 'Anruf konnte auf diesem Gerät nicht verschlüsselt werden',
  'calls.nextPage': 'Nächste Seite',
  'calls.previousPage': 'Vorherige Seite',
  'calls.historyEmpty': 'Noch keine Anrufe',
  'calls.historyFailed': 'Anrufe konnten nicht geladen werden',
  'calls.retry': 'Erneut versuchen',
  'calls.incoming': 'Eingehend',
  'calls.outgoing': 'Ausgehend',
  'calls.missed': 'Verpasst',
  'calls.openChat': 'Chat öffnen',
  'calls.groupCall': 'Gruppenanruf',
};

const pt: Dictionary = {
  ...en,
  'status.reply': 'Responder',
  'status.message': 'Mensagem',
  'status.replyPlaceholder': 'Mensagem',
  'status.myStatus': 'Meu status',
  'status.add': 'Adicionar status',
  'status.post': 'Publicar',
  'status.text': 'Texto',
  'status.photo': 'Foto',
  'status.video': 'Vídeo',
  'status.color': 'Cor',
  'status.textPlaceholder': 'Escreva um status',
  'status.captionPlaceholder': 'Adicione uma legenda',
  'status.textRequired': 'Escreva algo primeiro.',
  'status.postFailed': 'Não foi possível publicar o status.',
  'status.loadFailed': 'Não foi possível carregar o status.',
  'status.delete': 'Excluir',
  'status.deleteFailed': 'Não foi possível excluir o status.',
  'status.seenBy': 'Visto por',
  'status.viewersFailed': 'Não foi possível carregar as visualizações.',
  'status.closeViewers': 'Fechar',
  'status.noViews': 'Nenhuma visualização ainda',
  'status.viewer': 'Status',
  'status.confirmDeleteTitle': 'Excluir este status?',
  'status.confirmDeleteBody': 'Este status será removido para todos.',
  'status.edit': 'Editar status',
  'status.save': 'Salvar',
  'status.empty': 'Nenhum status ainda.',
  'status.manageHint': 'Adicione, edite ou exclua seus status de 24 horas.',
  'status.updateFailed': 'Não foi possível salvar o status.',
  'status.mediaRequired': 'Escolha uma foto ou um vídeo.',
  'tabs.chats': 'Chats',
  'tabs.catchUp': 'Resumo',
  'tabs.discover': 'Descobrir',
  'tabs.calls': 'Chamadas',
  'tabs.settings': 'Ajustes',
  'settings.title': 'Ajustes',
  'settings.account': 'CONTA',
  'settings.language': 'Idioma',
  'settings.chats': 'CHATS',
  'settings.privacy': 'PRIVACIDADE',
  'settings.notifications': 'NOTIFICAÇÕES',
  'settings.ai': 'AJUSTES DE IA',
  'settings.appearance': 'APARÊNCIA',
  'settings.lightMode': 'Modo claro',
  'settings.signOut': 'Sair',
  'settings.signOutThis': 'Sair desta conta',
  'settings.accounts': 'Contas',
  'settings.chatProfile': 'Perfil do chat',
  'settings.username': 'Nome de usuário',
  'settings.profileCards': 'Cartões de perfil',
  'settings.myListings': 'Meus negócios',
  'settings.listBusiness': 'Cadastrar negócio',
  'settings.adminReview': 'Fila de revisão',
  'settings.verified': 'Verificado',
  'language.title': 'Idioma',
  'language.subtitle': 'Idioma do app e tradução das mensagens recebidas em conversas e grupos. Novas contas usam o idioma do seu país.',
  'language.saved': 'Idioma salvo.',
  'language.couldNotSave': 'Não foi possível salvar o idioma.',
  'chat.showOriginal': 'Ver original',
  'chat.showTranslation': 'Ver tradução',
  'chat.showTranscript': 'Ver transcrição',
  'chat.hideTranscript': 'Ocultar transcrição',
  'chat.transcribing': 'Transcrevendo…',
  'chat.placeholder': 'Mensagem',
  'auth.tagline': 'Conecte. Atualize. Descubra.',
  'auth.signInNote': 'Entre com e-mail ou telefone.',
  'auth.signUp': 'Criar conta',
  'auth.signIn': 'Entrar',
  'notifications.newMessage': 'Nova mensagem',
  'notifications.openChatHint': 'Abre a conversa',
  'calls.voiceCall': 'Chamada de voz',
  'calls.videoCall': 'Videochamada',
  'calls.missedVoice': 'Chamada de voz perdida',
  'calls.missedVideo': 'Videochamada perdida',
  'calls.notAnswered': 'Não atendida',
  'calls.callBack': 'Ligar de volta',
  'calls.calling': 'Chamando…',
  'calls.incomingVoice': 'Chamada de voz recebida',
  'calls.incomingVideo': 'Videochamada recebida',
  'calls.connecting': 'Conectando…',
  'calls.reconnecting': 'Reconectando…',
  'calls.accept': 'Aceitar',
  'calls.decline': 'Recusar',
  'calls.cancel': 'Cancelar',
  'calls.hangUp': 'Desligar',
  'calls.mute': 'Silenciar',
  'calls.unmute': 'Ativar microfone',
  'calls.cameraOn': 'Ligar câmera',
  'calls.cameraOff': 'Desligar câmera',
  'calls.flipCamera': 'Trocar câmera',
  'calls.speaker': 'Alto-falante',
  'calls.poorConnection': 'Conexão fraca',
  'calls.outcomeEnded': 'Chamada encerrada',
  'calls.outcomeDeclined': 'Chamada recusada',
  'calls.outcomeNoAnswer': 'Sem resposta',
  'calls.outcomeMissed': 'Chamada perdida',
  'calls.outcomeCancelled': 'Chamada cancelada',
  'calls.outcomeAnsweredElsewhere': 'Atendida em outro dispositivo',
  'calls.outcomeBusy': 'Ocupado em outra chamada',
  'calls.outcomeBlocked': 'Você não pode ligar para esta pessoa',
  'calls.outcomeUnavailable': 'As chamadas não estão disponíveis agora',
  'calls.outcomeFailed': 'Não foi possível conectar a chamada',
  'calls.outcomeUpdateRequired': 'Atualize o Gocha para entrar nesta chamada',
  'calls.alreadyInCallTitle': 'Você já está em uma chamada',
  'calls.alreadyInCallBody': 'Saia dessa chamada para iniciar outra.',
  'calls.leaveOtherCall': 'Sair dessa chamada',
  'calls.close': 'Fechar',
  'calls.unknownPeer': 'Usuário do Gocha',
  'calls.micUnavailable': 'Microfone desligado: permita nos Ajustes para ser ouvido',
  'calls.groupCallInProgress': 'Chamada em andamento',
  'calls.join': 'Entrar',
  'calls.inCallCount': '{count} na chamada',
  'calls.incomingGroupVoice': 'Chamada de voz em grupo recebida',
  'calls.incomingGroupVideo': 'Videochamada em grupo recebida',
  'calls.participants': 'Participantes',
  'calls.you': 'Você',
  'calls.stateInCall': 'Na chamada',
  'calls.stateRinging': 'Tocando',
  'calls.stateNotInCall': 'Fora da chamada',
  'calls.muted': 'Silenciado',
  'calls.audioOnly': 'Vídeo pausado: conexão fraca',
  'calls.outcomeLeft': 'Você saiu da chamada',
  'calls.outcomeDisconnected': 'Você foi desconectado',
  'calls.outcomeTooLarge': 'Pessoas demais para esta chamada',
  'calls.encrypted': 'Criptografada',
  'calls.outcomeEncryptionFailed': 'Não foi possível criptografar a chamada neste dispositivo',
  'calls.nextPage': 'Próxima página',
  'calls.previousPage': 'Página anterior',
  'calls.historyEmpty': 'Nenhuma chamada ainda',
  'calls.historyFailed': 'Não foi possível carregar suas chamadas',
  'calls.retry': 'Tentar de novo',
  'calls.incoming': 'Recebida',
  'calls.outgoing': 'Feita',
  'calls.missed': 'Perdida',
  'calls.openChat': 'Abrir conversa',
  'calls.groupCall': 'Chamada em grupo',
};

const DICTIONARIES: Partial<Record<AppLanguageCode, Dictionary>> = {
  en,
  he,
  es,
  fr,
  ar,
  ru,
  de,
  pt,
};

export function translate(language: string, key: StringKey): string {
  const settings = settingsString(language, key);
  if (settings !== null) {
    return settings;
  }
  if (isScreenStringKey(key)) {
    return screenString(language, key);
  }
  const chat = chatString(language, key);
  if (chat !== null) {
    return chat;
  }
  const business = businessString(language, key);
  if (business !== null) {
    return business;
  }
  const catalog = catalogString(language, key);
  if (catalog !== null) {
    return catalog;
  }
  const photo = photoString(language, key);
  if (photo !== null) {
    return photo;
  }
  const order = orderString(language, key);
  if (order !== null) {
    return order;
  }
  const commerce = commerceString(language, key);
  if (commerce !== null) {
    return commerce;
  }
  const aiSetup = aiSetupString(language, key);
  if (aiSetup !== null) {
    return aiSetup;
  }
  const payment = paymentString(language, key);
  if (payment !== null) {
    return payment;
  }
  const aiConsent = aiConsentString(language, key);
  if (aiConsent !== null) {
    return aiConsent;
  }
  const catchUp = catchUpString(language, key);
  if (catchUp !== null) {
    return catchUp;
  }
  const suggestedReply = suggestedReplyString(language, key);
  if (suggestedReply !== null) {
    return suggestedReply;
  }
  const findIt = findItString(language, key);
  if (findIt !== null) {
    return findIt;
  }
  const aiOrdering = aiOrderingString(language, key);
  if (aiOrdering !== null) {
    return aiOrdering;
  }
  const coreKey = key as CoreStringKey;
  const dict = DICTIONARIES[language as AppLanguageCode] ?? en;
  return dict[coreKey] ?? en[coreKey] ?? key;
}

export { DEFAULT_LANGUAGE };
