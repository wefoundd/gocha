/**
 * Words for AI ordering (4-09): the draft cards under a Gocha AI answer. Kept
 * apart so other batches do not edit the same file; `translate()` reads it
 * after findItStrings.ts. One entry per key with every language side by side;
 * a missing language falls back to English.
 */
import type { AppLanguageCode } from './languages';

type Translations = { en: string } & Partial<Record<AppLanguageCode, string>>;

const STRINGS = {
  "aiOrdering.label": { en: "Draft · review before paying", he: "טיוטה · בדקו לפני התשלום", es: "Borrador · revísalo antes de pagar", fr: "Brouillon · à vérifier avant de payer", ar: "مسودة · راجعها قبل الدفع", ru: "Черновик · проверьте перед оплатой", de: "Entwurf · vor dem Bezahlen prüfen", pt: "Rascunho · revise antes de pagar" },
  "aiOrdering.labelBooking": { en: "Draft · review before sending", he: "טיוטה · בדקו לפני השליחה", es: "Borrador · revísalo antes de enviar", fr: "Brouillon · à vérifier avant l'envoi", ar: "مسودة · راجعها قبل الإرسال", ru: "Черновик · проверьте перед отправкой", de: "Entwurf · vor dem Senden prüfen", pt: "Rascunho · revise antes de enviar" },
  "aiOrdering.hint": { en: "Gocha AI prepared this. Nothing is sent to the business or charged until you place it.", he: "Gocha AI הכין את זה. שום דבר לא נשלח לעסק ולא מחויב עד שתאשרו.", es: "Gocha AI preparó esto. No se envía nada al negocio ni se cobra hasta que lo confirmes.", fr: "Gocha AI a préparé ceci. Rien n'est envoyé au commerce ni débité tant que vous ne validez pas.", ar: "أعدّ Gocha AI هذا. لن يُرسل شيء إلى النشاط التجاري ولن يُخصم أي مبلغ حتى تؤكد.", ru: "Это подготовил Gocha AI. Ничего не отправляется компании и не списывается, пока вы не подтвердите.", de: "Gocha AI hat das vorbereitet. Nichts wird an das Geschäft gesendet oder abgebucht, bis du bestätigst.", pt: "O Gocha AI preparou isto. Nada é enviado ao negócio nem cobrado até você confirmar." },
  "aiOrdering.cards": { en: "Drafts Gocha AI prepared", he: "טיוטות ש־Gocha AI הכין", es: "Borradores que preparó Gocha AI", fr: "Brouillons préparés par Gocha AI", ar: "مسودات أعدّها Gocha AI", ru: "Черновики, подготовленные Gocha AI", de: "Von Gocha AI vorbereitete Entwürfe", pt: "Rascunhos que o Gocha AI preparou" },
  "aiOrdering.draft": { en: "Draft", he: "טיוטה", es: "Borrador", fr: "Brouillon", ar: "مسودة", ru: "Черновик", de: "Entwurf", pt: "Rascunho" },
  "aiOrdering.review": { en: "Review booking", he: "בדיקת ההזמנה", es: "Revisar reserva", fr: "Vérifier la réservation", ar: "مراجعة الحجز", ru: "Проверить бронь", de: "Buchung prüfen", pt: "Revisar reserva" },
  "aiOrdering.when": { en: "When", he: "מתי", es: "Cuándo", fr: "Quand", ar: "متى", ru: "Когда", de: "Wann", pt: "Quando" },
  "aiOrdering.party": { en: "People", he: "אנשים", es: "Personas", fr: "Personnes", ar: "الأشخاص", ru: "Гостей", de: "Personen", pt: "Pessoas" },
  "aiOrdering.price": { en: "Price", he: "מחיר", es: "Precio", fr: "Prix", ar: "السعر", ru: "Цена", de: "Preis", pt: "Preço" },
  "aiOrdering.notSent": { en: "Not sent to the business yet", he: "עדיין לא נשלח לעסק", es: "Aún no se ha enviado al negocio", fr: "Pas encore envoyé au commerce", ar: "لم يُرسل إلى النشاط التجاري بعد", ru: "Ещё не отправлено компании", de: "Noch nicht an das Geschäft gesendet", pt: "Ainda não enviado ao negócio" },
  "aiOrdering.requested": { en: "Request sent", he: "הבקשה נשלחה", es: "Solicitud enviada", fr: "Demande envoyée", ar: "تم إرسال الطلب", ru: "Запрос отправлен", de: "Anfrage gesendet", pt: "Pedido enviado" },
  "aiOrdering.openChat": { en: "Open chat with the business", he: "פתיחת הצ׳אט עם העסק", es: "Abrir chat con el negocio", fr: "Ouvrir la discussion avec le commerce", ar: "فتح المحادثة مع النشاط التجاري", ru: "Открыть чат с компанией", de: "Chat mit dem Geschäft öffnen", pt: "Abrir conversa com o negócio" },
  "aiOrdering.gone": { en: "This draft is no longer available.", he: "הטיוטה הזו כבר לא זמינה.", es: "Este borrador ya no está disponible.", fr: "Ce brouillon n'est plus disponible.", ar: "هذه المسودة لم تعد متاحة.", ru: "Этот черновик больше недоступен.", de: "Dieser Entwurf ist nicht mehr verfügbar.", pt: "Este rascunho não está mais disponível." },
} satisfies Record<string, Translations>;

export type AiOrderingStringKey = keyof typeof STRINGS;

/** The word for `key` in `language`, English when missing; null when `key` is not one of these. */
export function aiOrderingString(language: string, key: string): string | null {
  const entry = (STRINGS as Record<string, Translations>)[key];
  if (!entry) {
    return null;
  }
  return entry[language as AppLanguageCode] ?? entry.en;
}
