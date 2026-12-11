/**
 * Words for structured cards (2-02). The server sends a `labelKey` and an
 * English `label`; a key found here wins, anything else shows the server's
 * English. Kept apart from strings.ts so a new key never breaks the typed
 * dictionaries; `{name}` / `{count}` are filled from the slot's params.
 */
import type { AppLanguageCode } from './languages';

type CardDictionary = Record<string, string>;

const en: CardDictionary = {
  'card.action.claim': 'Claim',
  'card.action.unclaim': 'Unclaim',
  'card.action.markTaken': 'Mark as taken',
  'card.action.release': 'Release',
  'card.action.closePoll': 'Close poll',
  'card.action.closeRsvp': 'Close RSVP',
  'card.offer.pickup': 'Pickup',
  'card.offer.meetup': 'Meetup',
  'card.offer.ship': 'Ship',
  'card.offer.youClaimed': 'You claimed this',
  'card.offer.claimedBy': 'Claimed by {name}',
  'card.status.taken': 'Taken',
  'card.status.closed': 'Closed',
  'card.poll.oneVote': '1 vote',
  'card.poll.votes': '{count} votes',
  'card.poll.oneVoteAnonymous': '1 vote · Anonymous',
  'card.poll.votesAnonymous': '{count} votes · Anonymous',
  'card.rsvp.going': 'Going',
  'card.rsvp.maybe': 'Maybe',
  'card.rsvp.cant': "Can't go",
  'card.updateToRespond': 'Update Gocha to respond',
};

const he: CardDictionary = {
  'card.action.claim': 'אני לוקח',
  'card.action.unclaim': 'ביטול',
  'card.action.markTaken': 'סמן כנלקח',
  'card.action.release': 'שחרר',
  'card.action.closePoll': 'סגור סקר',
  'card.action.closeRsvp': 'סגור אישורי הגעה',
  'card.offer.pickup': 'איסוף',
  'card.offer.meetup': 'מפגש',
  'card.offer.ship': 'משלוח',
  'card.offer.youClaimed': 'לקחת את זה',
  'card.offer.claimedBy': 'נלקח על ידי {name}',
  'card.status.taken': 'נלקח',
  'card.status.closed': 'סגור',
  'card.poll.oneVote': 'הצבעה אחת',
  'card.poll.votes': '{count} הצבעות',
  'card.poll.oneVoteAnonymous': 'הצבעה אחת · אנונימי',
  'card.poll.votesAnonymous': '{count} הצבעות · אנונימי',
  'card.rsvp.going': 'מגיע',
  'card.rsvp.maybe': 'אולי',
  'card.rsvp.cant': 'לא מגיע',
  'card.updateToRespond': 'עדכן את Gocha כדי להגיב',
};

const es: CardDictionary = {
  'card.action.claim': 'Lo quiero',
  'card.action.unclaim': 'Cancelar',
  'card.action.markTaken': 'Marcar como entregado',
  'card.action.release': 'Liberar',
  'card.action.closePoll': 'Cerrar encuesta',
  'card.action.closeRsvp': 'Cerrar RSVP',
  'card.offer.pickup': 'Recoger',
  'card.offer.meetup': 'Encuentro',
  'card.offer.ship': 'Envío',
  'card.offer.youClaimed': 'Lo pediste tú',
  'card.offer.claimedBy': 'Pedido por {name}',
  'card.status.taken': 'Entregado',
  'card.status.closed': 'Cerrado',
  'card.poll.oneVote': '1 voto',
  'card.poll.votes': '{count} votos',
  'card.poll.oneVoteAnonymous': '1 voto · Anónima',
  'card.poll.votesAnonymous': '{count} votos · Anónima',
  'card.rsvp.going': 'Voy',
  'card.rsvp.maybe': 'Quizás',
  'card.rsvp.cant': 'No puedo',
  'card.updateToRespond': 'Actualiza Gocha para responder',
};

const fr: CardDictionary = {
  'card.action.claim': 'Je le prends',
  'card.action.unclaim': 'Annuler',
  'card.action.markTaken': 'Marquer comme pris',
  'card.action.release': 'Libérer',
  'card.action.closePoll': 'Clore le sondage',
  'card.action.closeRsvp': 'Clore les réponses',
  'card.offer.pickup': 'À retirer',
  'card.offer.meetup': 'Rendez-vous',
  'card.offer.ship': 'Envoi',
  'card.offer.youClaimed': 'Vous l’avez pris',
  'card.offer.claimedBy': 'Pris par {name}',
  'card.status.taken': 'Pris',
  'card.status.closed': 'Clos',
  'card.poll.oneVote': '1 vote',
  'card.poll.votes': '{count} votes',
  'card.poll.oneVoteAnonymous': '1 vote · Anonyme',
  'card.poll.votesAnonymous': '{count} votes · Anonyme',
  'card.rsvp.going': 'J’y vais',
  'card.rsvp.maybe': 'Peut-être',
  'card.rsvp.cant': 'Je ne peux pas',
  'card.updateToRespond': 'Mettez Gocha à jour pour répondre',
};

const ar: CardDictionary = {
  'card.action.claim': 'أريده',
  'card.action.unclaim': 'إلغاء',
  'card.action.markTaken': 'تحديد كمأخوذ',
  'card.action.release': 'إتاحة من جديد',
  'card.action.closePoll': 'إغلاق الاستطلاع',
  'card.action.closeRsvp': 'إغلاق الردود',
  'card.offer.pickup': 'استلام',
  'card.offer.meetup': 'لقاء',
  'card.offer.ship': 'شحن',
  'card.offer.youClaimed': 'أنت أخذته',
  'card.offer.claimedBy': 'أخذه {name}',
  'card.status.taken': 'مأخوذ',
  'card.status.closed': 'مغلق',
  'card.poll.oneVote': 'صوت واحد',
  'card.poll.votes': '{count} أصوات',
  'card.poll.oneVoteAnonymous': 'صوت واحد · مجهول',
  'card.poll.votesAnonymous': '{count} أصوات · مجهول',
  'card.rsvp.going': 'سأحضر',
  'card.rsvp.maybe': 'ربما',
  'card.rsvp.cant': 'لا أستطيع',
  'card.updateToRespond': 'حدّث Gocha للرد',
};

const ru: CardDictionary = {
  'card.action.claim': 'Забрать',
  'card.action.unclaim': 'Отменить',
  'card.action.markTaken': 'Отметить как отданное',
  'card.action.release': 'Вернуть',
  'card.action.closePoll': 'Закрыть опрос',
  'card.action.closeRsvp': 'Закрыть ответы',
  'card.offer.pickup': 'Самовывоз',
  'card.offer.meetup': 'Встреча',
  'card.offer.ship': 'Доставка',
  'card.offer.youClaimed': 'Вы забрали это',
  'card.offer.claimedBy': 'Забрал(а) {name}',
  'card.status.taken': 'Отдано',
  'card.status.closed': 'Закрыто',
  'card.poll.oneVote': '1 голос',
  'card.poll.votes': 'Голосов: {count}',
  'card.poll.oneVoteAnonymous': '1 голос · Анонимно',
  'card.poll.votesAnonymous': 'Голосов: {count} · Анонимно',
  'card.rsvp.going': 'Иду',
  'card.rsvp.maybe': 'Может быть',
  'card.rsvp.cant': 'Не смогу',
  'card.updateToRespond': 'Обновите Gocha, чтобы ответить',
};

const de: CardDictionary = {
  'card.action.claim': 'Nehmen',
  'card.action.unclaim': 'Zurückgeben',
  'card.action.markTaken': 'Als vergeben markieren',
  'card.action.release': 'Freigeben',
  'card.action.closePoll': 'Umfrage beenden',
  'card.action.closeRsvp': 'Zusagen beenden',
  'card.offer.pickup': 'Abholung',
  'card.offer.meetup': 'Treffen',
  'card.offer.ship': 'Versand',
  'card.offer.youClaimed': 'Du hast es genommen',
  'card.offer.claimedBy': 'Genommen von {name}',
  'card.status.taken': 'Vergeben',
  'card.status.closed': 'Beendet',
  'card.poll.oneVote': '1 Stimme',
  'card.poll.votes': '{count} Stimmen',
  'card.poll.oneVoteAnonymous': '1 Stimme · Anonym',
  'card.poll.votesAnonymous': '{count} Stimmen · Anonym',
  'card.rsvp.going': 'Dabei',
  'card.rsvp.maybe': 'Vielleicht',
  'card.rsvp.cant': 'Kann nicht',
  'card.updateToRespond': 'Aktualisiere Gocha, um zu antworten',
};

const pt: CardDictionary = {
  'card.action.claim': 'Quero',
  'card.action.unclaim': 'Desistir',
  'card.action.markTaken': 'Marcar como entregue',
  'card.action.release': 'Liberar',
  'card.action.closePoll': 'Encerrar enquete',
  'card.action.closeRsvp': 'Encerrar RSVP',
  'card.offer.pickup': 'Retirada',
  'card.offer.meetup': 'Encontro',
  'card.offer.ship': 'Envio',
  'card.offer.youClaimed': 'Você pegou',
  'card.offer.claimedBy': 'Pego por {name}',
  'card.status.taken': 'Entregue',
  'card.status.closed': 'Encerrado',
  'card.poll.oneVote': '1 voto',
  'card.poll.votes': '{count} votos',
  'card.poll.oneVoteAnonymous': '1 voto · Anônima',
  'card.poll.votesAnonymous': '{count} votos · Anônima',
  'card.rsvp.going': 'Vou',
  'card.rsvp.maybe': 'Talvez',
  'card.rsvp.cant': 'Não posso',
  'card.updateToRespond': 'Atualize o Gocha para responder',
};

const DICTIONARIES: Partial<Record<AppLanguageCode, CardDictionary>> = { en, he, es, fr, ar, ru, de, pt };

/** The template for a card key in this language, English next, else null. */
export function cardString(language: string, key: string): string | null {
  const dict = DICTIONARIES[language as AppLanguageCode] ?? en;
  return dict[key] ?? en[key] ?? null;
}
