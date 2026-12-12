/**
 * Words for "Find it" (4-08): the search section and the message cards under
 * a Gocha AI answer. Kept apart so other batches do not edit the same file;
 * `translate()` reads it after catchUpStrings.ts. One entry per key with
 * every language side by side; a missing language falls back to English.
 */
import type { AppLanguageCode } from './languages';

type Translations = { en: string } & Partial<Record<AppLanguageCode, string>>;

const STRINGS = {
  "findIt.section": { en: "Find it", he: "מצא את זה", es: "Encuéntralo", fr: "Retrouver", ar: "اعثر عليه", ru: "Найти", de: "Finden", pt: "Encontrar" },
  "findIt.sectionHint": { en: "Searches your chats by meaning, including file names and voice notes. Only you see the results.", he: "מחפש בצ׳אטים שלך לפי משמעות, כולל שמות קבצים והודעות קוליות. רק את/ה רואה את התוצאות.", es: "Busca en tus chats por significado, incluidos nombres de archivo y notas de voz. Solo tú ves los resultados.", fr: "Cherche dans vos discussions par le sens, noms de fichiers et messages vocaux compris. Vous seul voyez les résultats.", ar: "يبحث في دردشاتك حسب المعنى، بما في ذلك أسماء الملفات والرسائل الصوتية. أنت فقط ترى النتائج.", ru: "Ищет в ваших чатах по смыслу, включая имена файлов и голосовые. Результаты видите только вы.", de: "Durchsucht deine Chats nach Bedeutung, auch Dateinamen und Sprachnachrichten. Nur du siehst die Ergebnisse.", pt: "Busca nas suas conversas pelo sentido, incluindo nomes de arquivos e mensagens de voz. Só você vê os resultados." },
  "findIt.search": { en: "Find “{query}” in your chats", he: "חיפוש „{query}” בצ׳אטים שלך", es: "Buscar «{query}» en tus chats", fr: "Retrouver « {query} » dans vos discussions", ar: "ابحث عن «{query}» في دردشاتك", ru: "Найти «{query}» в ваших чатах", de: "„{query}“ in deinen Chats finden", pt: "Encontrar “{query}” nas suas conversas" },
  "findIt.ask": { en: "Ask Gocha AI", he: "לשאול את Gocha AI", es: "Preguntar a Gocha AI", fr: "Demander à Gocha AI", ar: "اسأل Gocha AI", ru: "Спросить Gocha AI", de: "Gocha AI fragen", pt: "Perguntar ao Gocha AI" },
  "findIt.none": { en: "Nothing found. Try other words.", he: "לא נמצא דבר. נסו מילים אחרות.", es: "No se encontró nada. Prueba con otras palabras.", fr: "Rien trouvé. Essayez d'autres mots.", ar: "لم يُعثر على شيء. جرّب كلمات أخرى.", ru: "Ничего не найдено. Попробуйте другие слова.", de: "Nichts gefunden. Versuche andere Wörter.", pt: "Nada encontrado. Tente outras palavras." },
  "findIt.unavailable": { en: "Find it is not available right now.", he: "החיפוש לא זמין כרגע.", es: "Encuéntralo no está disponible ahora.", fr: "Retrouver n'est pas disponible pour le moment.", ar: "البحث غير متاح الآن.", ru: "Поиск сейчас недоступен.", de: "Finden ist gerade nicht verfügbar.", pt: "Encontrar não está disponível agora." },
  "findIt.openHint": { en: "Opens the chat at this message", he: "פותח את הצ׳אט בהודעה הזו", es: "Abre el chat en este mensaje", fr: "Ouvre la discussion à ce message", ar: "يفتح المحادثة عند هذه الرسالة", ru: "Открывает чат на этом сообщении", de: "Öffnet den Chat bei dieser Nachricht", pt: "Abre a conversa nesta mensagem" },
  "findIt.cards": { en: "Messages Gocha AI found", he: "הודעות ש־Gocha AI מצא", es: "Mensajes que encontró Gocha AI", fr: "Messages trouvés par Gocha AI", ar: "رسائل عثر عليها Gocha AI", ru: "Сообщения, найденные Gocha AI", de: "Von Gocha AI gefundene Nachrichten", pt: "Mensagens que o Gocha AI encontrou" },
  "chat.jumpedToFindIt": { en: "Message from Find it", he: "הודעה מהחיפוש", es: "Mensaje de Encuéntralo", fr: "Message de Retrouver", ar: "رسالة من البحث", ru: "Сообщение из поиска", de: "Nachricht aus Finden", pt: "Mensagem de Encontrar" },
} satisfies Record<string, Translations>;

export type FindItStringKey = keyof typeof STRINGS;

/** The word for `key` in `language`, English when missing; null when `key` is not one of these. */
export function findItString(language: string, key: string): string | null {
  const entry = (STRINGS as Record<string, Translations>)[key];
  if (!entry) {
    return null;
  }
  return entry[language as AppLanguageCode] ?? entry.en;
}
