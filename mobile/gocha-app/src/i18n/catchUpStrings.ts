/**
 * Words for the Catch Up upgrade (4-05): the overall summary, the "Follow up"
 * section, item counts and states, and opening a chat at a message; and for
 * 4-06: the signal of an item and dismissing it. The older
 * Catch Up keys stay in screenStrings.ts.
 *
 * One entry per key with every language side by side; a missing language
 * falls back to English. `{name}`-style tokens are filled by the screen.
 */
import type { AppLanguageCode } from './languages';

type Translations = { en: string } & Partial<Record<AppLanguageCode, string>>;

const STRINGS = {
  "catchUp.overallAcross": { en: "Across {count} chats", he: "על פני {count} צ׳אטים", ar: "عبر {count} محادثات", es: "En {count} chats", fr: "Sur {count} discussions", ru: "По {count} чатам", de: "Aus {count} Chats", pt: "Em {count} conversas" },
  "catchUp.followUp": { en: "FOLLOW UP", he: "למעקב", ar: "للمتابعة", es: "PARA DAR SEGUIMIENTO", fr: "À SUIVRE", ru: "НЕ ЗАБЫТЬ", de: "NACHFASSEN", pt: "PARA ACOMPANHAR" },
  "catchUp.itemHint": { en: "Opens the chat at this message", he: "פותח את הצ׳אט בהודעה הזו", ar: "يفتح المحادثة عند هذه الرسالة", es: "Abre el chat en este mensaje", fr: "Ouvre la discussion à ce message", ru: "Открывает чат на этом сообщении", de: "Öffnet den Chat bei dieser Nachricht", pt: "Abre a conversa nesta mensagem" },
  "catchUp.nothingOpen": { en: "Nothing needs you right now.", he: "שום דבר לא מחכה לך כרגע.", ar: "لا شيء يحتاج إليك الآن.", es: "Nada te necesita ahora mismo.", fr: "Rien ne vous attend pour l'instant.", ru: "Сейчас ничего не требует вашего внимания.", de: "Gerade wartet nichts auf dich.", pt: "Nada precisa de você agora." },
  "catchUp.unavailableMessage": { en: "Check your connection and try again.", he: "בדקו את החיבור ונסו שוב.", ar: "تحقق من اتصالك وحاول مرة أخرى.", es: "Revisa tu conexión e inténtalo de nuevo.", fr: "Vérifiez votre connexion et réessayez.", ru: "Проверьте подключение и попробуйте ещё раз.", de: "Prüfe deine Verbindung und versuche es erneut.", pt: "Verifique sua conexão e tente de novo." },
  "catchUp.emptyMessage": { en: "Summaries show up here a few minutes after new messages arrive.", he: "סיכומים יופיעו כאן כמה דקות אחרי שיגיעו הודעות חדשות.", ar: "تظهر الملخصات هنا بعد دقائق من وصول رسائل جديدة.", es: "Los resúmenes aparecen aquí unos minutos después de que lleguen mensajes nuevos.", fr: "Les résumés apparaissent ici quelques minutes après l'arrivée de nouveaux messages.", ru: "Сводки появятся здесь через несколько минут после новых сообщений.", de: "Zusammenfassungen erscheinen hier ein paar Minuten nach neuen Nachrichten.", pt: "Os resumos aparecem aqui alguns minutos depois que chegam mensagens novas." },
  "catchUp.retry": { en: "Try again", he: "נסו שוב", ar: "حاول مرة أخرى", es: "Reintentar", fr: "Réessayer", ru: "Повторить", de: "Erneut versuchen", pt: "Tentar de novo" },
  "catchUp.group": { en: "Group", he: "קבוצה", ar: "مجموعة", es: "Grupo", fr: "Groupe", ru: "Группа", de: "Gruppe", pt: "Grupo" },
  "catchUp.needsYouCount": { en: "{count} need you", he: "{count} מחכים לך", ar: "{count} بانتظارك", es: "{count} te necesitan", fr: "{count} vous attendent", ru: "Ждут вас: {count}", de: "{count} warten auf dich", pt: "{count} precisam de você" },
  "catchUp.followUpCount": { en: "{count} to follow up", he: "{count} למעקב", ar: "{count} للمتابعة", es: "{count} para seguimiento", fr: "{count} à suivre", ru: "Не забыть: {count}", de: "{count} zum Nachfassen", pt: "{count} para acompanhar" },
  "catchUp.aiNote": { en: "Written by AI from your chats. It can be wrong: tap an item to see the message.", he: "נכתב על ידי AI מהצ׳אטים שלך. ייתכנו טעויות: הקישו על פריט כדי לראות את ההודעה.", ar: "كتبه الذكاء الاصطناعي من محادثاتك. قد يخطئ: اضغط على عنصر لرؤية الرسالة.", es: "Escrito por IA a partir de tus chats. Puede equivocarse: toca un elemento para ver el mensaje.", fr: "Rédigé par l'IA à partir de vos discussions. Elle peut se tromper : touchez un élément pour voir le message.", ru: "Составлено ИИ по вашим чатам. Возможны ошибки: нажмите на пункт, чтобы увидеть сообщение.", de: "Von KI aus deinen Chats geschrieben. Sie kann sich irren: Tippe auf einen Eintrag, um die Nachricht zu sehen.", pt: "Escrito por IA a partir das suas conversas. Pode errar: toque num item para ver a mensagem." },

  // 4-06: what kind of item it is, and dismissing it
  "catchUp.signalQuestion": { en: "Unanswered question", he: "שאלה שלא נענתה", ar: "سؤال بلا رد", es: "Pregunta sin responder", fr: "Question sans réponse", ru: "Вопрос без ответа", de: "Unbeantwortete Frage", pt: "Pergunta sem resposta" },
  "catchUp.signalPromise": { en: "You promised", he: "הבטחת", ar: "وعد منك", es: "Lo prometiste", fr: "Vous l'avez promis", ru: "Вы обещали", de: "Von dir zugesagt", pt: "Você prometeu" },
  "catchUp.signalDeadline": { en: "Deadline", he: "מועד אחרון", ar: "موعد نهائي", es: "Fecha límite", fr: "Échéance", ru: "Срок", de: "Frist", pt: "Prazo" },
  "catchUp.dueOn": { en: "Due {date}", he: "עד {date}", ar: "حتى {date}", es: "Para el {date}", fr: "Pour le {date}", ru: "До {date}", de: "Fällig {date}", pt: "Até {date}" },
  "catchUp.dismiss": { en: "Dismiss", he: "הסרה", ar: "تجاهل", es: "Descartar", fr: "Ignorer", ru: "Скрыть", de: "Ausblenden", pt: "Dispensar" },
  "catchUp.dismissed": { en: "Removed from Catch Up.", he: "הוסר מקאצ׳ אפ.", ar: "تمت الإزالة من الملخص.", es: "Quitado del resumen.", fr: "Retiré du résumé.", ru: "Убрано из сводки.", de: "Aus Catch Up entfernt.", pt: "Removido do resumo." },
  "catchUp.undo": { en: "Undo", he: "ביטול", ar: "تراجع", es: "Deshacer", fr: "Annuler", ru: "Отменить", de: "Rückgängig", pt: "Desfazer" },
  "catchUp.dismissFailed": { en: "Couldn't remove it. Try again.", he: "לא ניתן היה להסיר. נסו שוב.", ar: "تعذّرت الإزالة. حاول مرة أخرى.", es: "No se pudo quitar. Inténtalo de nuevo.", fr: "Impossible de le retirer. Réessayez.", ru: "Не удалось убрать. Попробуйте ещё раз.", de: "Konnte nicht entfernt werden. Versuch es erneut.", pt: "Não foi possível remover. Tente de novo." },

  // Opening a chat at a message (ChatDetailScreen)
  "chat.jumpMissing": { en: "That message is no longer in this chat.", he: "ההודעה הזו כבר לא נמצאת בצ׳אט.", ar: "لم تعد هذه الرسالة في هذه المحادثة.", es: "Ese mensaje ya no está en este chat.", fr: "Ce message n'est plus dans cette discussion.", ru: "Этого сообщения больше нет в чате.", de: "Diese Nachricht ist nicht mehr in diesem Chat.", pt: "Essa mensagem não está mais nesta conversa." },
  "chat.jumpedTo": { en: "Message from Catch Up", he: "ההודעה מקאצ׳ אפ", ar: "الرسالة من الملخص", es: "Mensaje del resumen", fr: "Message du résumé", ru: "Сообщение из сводки", de: "Nachricht aus Catch Up", pt: "Mensagem do resumo" },
} satisfies Record<string, Translations>;

export type CatchUpStringKey = keyof typeof STRINGS;

/** The word for `key` in `language`, English when missing; null when `key` is not one of these. */
export function catchUpString(language: string, key: string): string | null {
  const entry = (STRINGS as Record<string, Translations>)[key];
  if (!entry) {
    return null;
  }
  return entry[language as AppLanguageCode] ?? entry.en;
}
