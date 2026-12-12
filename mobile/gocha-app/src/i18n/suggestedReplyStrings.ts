/**
 * Words for suggested replies in a chat (4-07). One entry per key with every
 * language side by side; a missing language falls back to English.
 */
import type { AppLanguageCode } from './languages';

type Translations = { en: string } & Partial<Record<AppLanguageCode, string>>;

const STRINGS = {
  "chat.suggested.label": { en: "Suggested replies", he: "תשובות מוצעות", ar: "ردود مقترحة", es: "Respuestas sugeridas", fr: "Réponses suggérées", ru: "Варианты ответа", de: "Antwortvorschläge", pt: "Respostas sugeridas" },
  "chat.suggested.hint": { en: "Tap to send. Touch and hold to edit first.", he: "הקישו כדי לשלוח. לחיצה ארוכה כדי לערוך קודם.", ar: "اضغط للإرسال. اضغط مطولًا للتعديل أولًا.", es: "Toca para enviar. Mantén pulsado para editar antes.", fr: "Touchez pour envoyer. Appui long pour modifier d'abord.", ru: "Нажмите, чтобы отправить. Удерживайте, чтобы сначала изменить.", de: "Tippen zum Senden. Gedrückt halten, um vorher zu bearbeiten.", pt: "Toque para enviar. Toque e segure para editar antes." },
  "chat.suggested.edit": { en: "Edit", he: "עריכה", ar: "تعديل", es: "Editar", fr: "Modifier", ru: "Изменить", de: "Bearbeiten", pt: "Editar" },
  "chat.suggested.dismiss": { en: "Hide suggested replies", he: "הסתרת התשובות המוצעות", ar: "إخفاء الردود المقترحة", es: "Ocultar respuestas sugeridas", fr: "Masquer les réponses suggérées", ru: "Скрыть варианты ответа", de: "Antwortvorschläge ausblenden", pt: "Ocultar respostas sugeridas" },
} satisfies Record<string, Translations>;

export type SuggestedReplyStringKey = keyof typeof STRINGS;

/** The word for `key` in `language`, English when missing; null when `key` is not one of these. */
export function suggestedReplyString(language: string, key: string): string | null {
  const entry = (STRINGS as Record<string, Translations>)[key];
  if (!entry) {
    return null;
  }
  return entry[language as AppLanguageCode] ?? entry.en;
}
