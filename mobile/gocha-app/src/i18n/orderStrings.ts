/**
 * Words for ordering and booking in business chats (3-11): the order and
 * booking sheets, the order / reservation card's buttons and confirms, and the
 * `card.order*` / `card.reservation*` label keys the server sends on those
 * cards (read by `cardString()`). Kept apart from strings.ts so parallel
 * Phase 3 work does not edit the same dictionaries. One entry per key with
 * every language side by side; a missing language falls back to English.
 * `{name}`-style placeholders are filled by the caller (or the card params).
 */
import type { AppLanguageCode } from './languages';

type Translations = { en: string } & Partial<Record<AppLanguageCode, string>>;

const STRINGS = {
  // Order sheet: items and options
  "order.sheet.title": { en: "Order from {name}", he: "הזמנה מ-{name}", es: "Pedir a {name}", fr: "Commander chez {name}", ar: "اطلب من {name}", ru: "Заказ в {name}", de: "Bei {name} bestellen", pt: "Pedir em {name}" },
  "order.sheet.empty": { en: "Nothing to order here yet.", he: "עדיין אין כאן מה להזמין.", es: "Aún no hay nada para pedir.", fr: "Rien à commander pour l'instant.", ar: "لا يوجد ما يمكن طلبه بعد.", ru: "Здесь пока нечего заказать.", de: "Hier gibt es noch nichts zu bestellen.", pt: "Ainda não há nada para pedir." },
  "order.sheet.loadFailed": { en: "Couldn't load the catalog.", he: "לא ניתן לטעון את הקטלוג.", es: "No se pudo cargar el catálogo.", fr: "Impossible de charger le catalogue.", ar: "تعذّر تحميل الكتالوج.", ru: "Не удалось загрузить каталог.", de: "Katalog konnte nicht geladen werden.", pt: "Não foi possível carregar o catálogo." },
  "order.sheet.add": { en: "Add", he: "הוספה", es: "Añadir", fr: "Ajouter", ar: "إضافة", ru: "Добавить", de: "Hinzufügen", pt: "Adicionar" },
  "order.sheet.addA11y": { en: "Add {name}", he: "הוספת {name}", es: "Añadir {name}", fr: "Ajouter {name}", ar: "إضافة {name}", ru: "Добавить {name}", de: "{name} hinzufügen", pt: "Adicionar {name}" },
  "order.sheet.removeA11y": { en: "Remove one {name}", he: "הסרת {name} אחד", es: "Quitar un {name}", fr: "Retirer un {name}", ar: "إزالة واحد من {name}", ru: "Убрать один {name}", de: "Ein {name} entfernen", pt: "Remover um {name}" },
  "order.sheet.required": { en: "Required", he: "חובה", es: "Obligatorio", fr: "Obligatoire", ar: "مطلوب", ru: "Обязательно", de: "Pflicht", pt: "Obrigatório" },
  "order.sheet.chooseOne": { en: "Choose one", he: "בחרו אחד", es: "Elige uno", fr: "Choisissez-en un", ar: "اختر واحدًا", ru: "Выберите один", de: "Eins wählen", pt: "Escolha um" },
  "order.sheet.chooseAny": { en: "Optional", he: "לא חובה", es: "Opcional", fr: "Facultatif", ar: "اختياري", ru: "По желанию", de: "Optional", pt: "Opcional" },
  "order.sheet.quantity": { en: "Quantity", he: "כמות", es: "Cantidad", fr: "Quantité", ar: "الكمية", ru: "Количество", de: "Menge", pt: "Quantidade" },
  "order.sheet.fewer": { en: "One fewer", he: "אחד פחות", es: "Uno menos", fr: "Un de moins", ar: "واحد أقل", ru: "На один меньше", de: "Eins weniger", pt: "Um a menos" },
  "order.sheet.more": { en: "One more", he: "עוד אחד", es: "Uno más", fr: "Un de plus", ar: "واحد آخر", ru: "Ещё один", de: "Eins mehr", pt: "Mais um" },
  "order.sheet.addToOrder": { en: "Add to order · {price}", he: "הוספה להזמנה · {price}", es: "Añadir al pedido · {price}", fr: "Ajouter à la commande · {price}", ar: "أضف إلى الطلب · {price}", ru: "В заказ · {price}", de: "Zur Bestellung · {price}", pt: "Adicionar ao pedido · {price}" },
  "order.sheet.pickItems": { en: "Pick items", he: "בחרו פריטים", es: "Elige productos", fr: "Choisissez des articles", ar: "اختر عناصر", ru: "Выберите товары", de: "Artikel wählen", pt: "Escolha itens" },
  "order.sheet.continue": { en: "Continue · {total}", he: "המשך · {total}", es: "Continuar · {total}", fr: "Continuer · {total}", ar: "متابعة · {total}", ru: "Далее · {total}", de: "Weiter · {total}", pt: "Continuar · {total}" },

  // Order sheet: details
  "order.details.title": { en: "Pickup or delivery", he: "איסוף או משלוח", es: "Recogida o entrega", fr: "Retrait ou livraison", ar: "استلام أو توصيل", ru: "Самовывоз или доставка", de: "Abholung oder Lieferung", pt: "Retirada ou entrega" },
  "order.details.pickup": { en: "Pickup", he: "איסוף", es: "Recogida", fr: "Retrait", ar: "استلام", ru: "Самовывоз", de: "Abholung", pt: "Retirada" },
  "order.details.delivery": { en: "Delivery", he: "משלוח", es: "Entrega", fr: "Livraison", ar: "توصيل", ru: "Доставка", de: "Lieferung", pt: "Entrega" },
  "order.details.address": { en: "Delivery address", he: "כתובת למשלוח", es: "Dirección de entrega", fr: "Adresse de livraison", ar: "عنوان التوصيل", ru: "Адрес доставки", de: "Lieferadresse", pt: "Endereço de entrega" },
  "order.details.addressRequired": { en: "Enter the delivery address.", he: "הזינו כתובת למשלוח.", es: "Escribe la dirección de entrega.", fr: "Saisissez l'adresse de livraison.", ar: "أدخل عنوان التوصيل.", ru: "Укажите адрес доставки.", de: "Gib die Lieferadresse ein.", pt: "Informe o endereço de entrega." },
  "order.details.pickupNote": { en: "Pickup note", he: "הערה לאיסוף", es: "Nota de recogida", fr: "Note pour le retrait", ar: "ملاحظة الاستلام", ru: "Комментарий к самовывозу", de: "Hinweis zur Abholung", pt: "Nota de retirada" },
  "order.details.pickupNotePlaceholder": { en: "e.g. I'll come at 7", he: "למשל: אגיע ב-7", es: "p. ej., paso a las 7", fr: "ex. : je passe à 19 h", ar: "مثلًا: سآتي الساعة 7", ru: "например: приду в 7", de: "z. B. Ich komme um 7", pt: "ex.: passo às 7" },
  "order.details.note": { en: "Note for the business", he: "הערה לעסק", es: "Nota para la empresa", fr: "Note pour l'entreprise", ar: "ملاحظة للنشاط", ru: "Комментарий для компании", de: "Hinweis für das Geschäft", pt: "Nota para a empresa" },
  "order.details.total": { en: "Total", he: "סה״כ", es: "Total", fr: "Total", ar: "الإجمالي", ru: "Итого", de: "Gesamt", pt: "Total" },
  "order.details.paymentNote": { en: "Your order appears in your chat with the business. You pay from the order card.", he: "ההזמנה תופיע בצ׳אט עם העסק. התשלום מתבצע מכרטיס ההזמנה.", es: "Tu pedido aparece en tu chat con la empresa. Pagas desde la tarjeta del pedido.", fr: "Votre commande apparaît dans votre discussion avec l'entreprise. Vous payez depuis la carte de commande.", ar: "يظهر طلبك في محادثتك مع النشاط. تدفع من بطاقة الطلب.", ru: "Заказ появится в чате с компанией. Оплата — из карточки заказа.", de: "Deine Bestellung erscheint im Chat mit dem Geschäft. Du bezahlst über die Bestellkarte.", pt: "Seu pedido aparece no chat com a empresa. Você paga pelo cartão do pedido." },
  "order.details.place": { en: "Place order", he: "שליחת הזמנה", es: "Hacer pedido", fr: "Passer la commande", ar: "إرسال الطلب", ru: "Оформить заказ", de: "Bestellen", pt: "Fazer pedido" },

  // Why an order was refused
  "order.error.outOfStock": { en: "Something in your order just sold out.", he: "פריט בהזמנה אזל הרגע.", es: "Algo de tu pedido se acaba de agotar.", fr: "Un article de votre commande vient d'être épuisé.", ar: "نفد أحد عناصر طلبك للتو.", ru: "Что-то из заказа только что закончилось.", de: "Etwas aus deiner Bestellung ist gerade ausverkauft.", pt: "Algo do seu pedido acabou de esgotar." },
  "order.error.unavailable": { en: "An item is no longer available.", he: "פריט כבר לא זמין.", es: "Un producto ya no está disponible.", fr: "Un article n'est plus disponible.", ar: "أحد العناصر لم يعد متاحًا.", ru: "Один из товаров больше недоступен.", de: "Ein Artikel ist nicht mehr verfügbar.", pt: "Um item não está mais disponível." },
  "order.error.invalidOptions": { en: "Check the choices for each item.", he: "בדקו את הבחירות לכל פריט.", es: "Revisa las opciones de cada producto.", fr: "Vérifiez les choix de chaque article.", ar: "راجع الخيارات لكل عنصر.", ru: "Проверьте выбранные варианты.", de: "Prüfe die Auswahl für jeden Artikel.", pt: "Confira as opções de cada item." },
  "order.error.businessUnavailable": { en: "This business isn't taking orders right now.", he: "העסק לא מקבל הזמנות כרגע.", es: "Esta empresa no acepta pedidos ahora.", fr: "Cette entreprise ne prend pas de commandes pour le moment.", ar: "هذا النشاط لا يستقبل الطلبات حاليًا.", ru: "Компания сейчас не принимает заказы.", de: "Dieses Geschäft nimmt gerade keine Bestellungen an.", pt: "Esta empresa não está aceitando pedidos agora." },
  "order.error.chatClosed": { en: "This business isn't taking messages right now.", he: "העסק לא מקבל הודעות כרגע.", es: "Esta empresa no recibe mensajes ahora.", fr: "Cette entreprise ne reçoit pas de messages pour le moment.", ar: "هذا النشاط لا يستقبل الرسائل حاليًا.", ru: "Компания сейчас не принимает сообщения.", de: "Dieses Geschäft nimmt gerade keine Nachrichten an.", pt: "Esta empresa não está recebendo mensagens agora." },
  "order.error.tooMany": { en: "You have too many open orders here. Finish or cancel one first.", he: "יש לכם יותר מדי הזמנות פתוחות כאן. סיימו או בטלו אחת קודם.", es: "Tienes demasiados pedidos abiertos aquí. Termina o cancela uno primero.", fr: "Vous avez trop de commandes en cours ici. Terminez-en ou annulez-en une d'abord.", ar: "لديك طلبات مفتوحة كثيرة هنا. أنهِ أو ألغِ واحدًا أولًا.", ru: "Слишком много открытых заказов. Завершите или отмените один.", de: "Du hast hier zu viele offene Bestellungen. Schließe oder storniere zuerst eine.", pt: "Você tem pedidos demais em aberto aqui. Conclua ou cancele um primeiro." },
  "order.error.rateLimited": { en: "Too many tries. Wait a moment and try again.", he: "יותר מדי ניסיונות. המתינו רגע ונסו שוב.", es: "Demasiados intentos. Espera un momento e inténtalo de nuevo.", fr: "Trop d'essais. Patientez un instant puis réessayez.", ar: "محاولات كثيرة. انتظر قليلًا ثم أعد المحاولة.", ru: "Слишком много попыток. Подождите и повторите.", de: "Zu viele Versuche. Warte kurz und versuch es erneut.", pt: "Tentativas demais. Aguarde um pouco e tente de novo." },
  "order.error.generic": { en: "Couldn't send that. Try again.", he: "לא ניתן לשלוח. נסו שוב.", es: "No se pudo enviar. Inténtalo de nuevo.", fr: "Envoi impossible. Réessayez.", ar: "تعذّر الإرسال. أعد المحاولة.", ru: "Не удалось отправить. Попробуйте ещё раз.", de: "Senden fehlgeschlagen. Versuch es erneut.", pt: "Não foi possível enviar. Tente de novo." },

  // Booking sheet
  "reserve.sheet.title": { en: "Book with {name}", he: "הזמנת תור ב-{name}", es: "Reservar en {name}", fr: "Réserver chez {name}", ar: "احجز لدى {name}", ru: "Запись в {name}", de: "Bei {name} buchen", pt: "Reservar em {name}" },
  "reserve.sheet.empty": { en: "Nothing to book here yet.", he: "עדיין אין כאן מה להזמין.", es: "Aún no hay nada para reservar.", fr: "Rien à réserver pour l'instant.", ar: "لا يوجد ما يمكن حجزه بعد.", ru: "Здесь пока не на что записаться.", de: "Hier gibt es noch nichts zu buchen.", pt: "Ainda não há nada para reservar." },
  "reserve.sheet.service": { en: "Service", he: "שירות", es: "Servicio", fr: "Prestation", ar: "الخدمة", ru: "Услуга", de: "Leistung", pt: "Serviço" },
  "reserve.sheet.date": { en: "Date", he: "תאריך", es: "Fecha", fr: "Date", ar: "التاريخ", ru: "Дата", de: "Datum", pt: "Data" },
  "reserve.sheet.time": { en: "Time", he: "שעה", es: "Hora", fr: "Heure", ar: "الوقت", ru: "Время", de: "Uhrzeit", pt: "Horário" },
  "reserve.sheet.party": { en: "People", he: "אנשים", es: "Personas", fr: "Personnes", ar: "الأشخاص", ru: "Человек", de: "Personen", pt: "Pessoas" },
  "reserve.sheet.fewer": { en: "One person fewer", he: "אדם אחד פחות", es: "Una persona menos", fr: "Une personne de moins", ar: "شخص أقل", ru: "На одного меньше", de: "Eine Person weniger", pt: "Uma pessoa a menos" },
  "reserve.sheet.more": { en: "One more person", he: "עוד אדם", es: "Una persona más", fr: "Une personne de plus", ar: "شخص إضافي", ru: "На одного больше", de: "Eine Person mehr", pt: "Mais uma pessoa" },
  "reserve.sheet.hint": { en: "The business confirms or declines your request in the chat.", he: "העסק יאשר או ידחה את הבקשה בצ׳אט.", es: "La empresa confirma o rechaza tu solicitud en el chat.", fr: "L'entreprise confirme ou refuse votre demande dans la discussion.", ar: "يؤكد النشاط طلبك أو يرفضه في المحادثة.", ru: "Компания подтвердит или отклонит запрос в чате.", de: "Das Geschäft bestätigt oder lehnt deine Anfrage im Chat ab.", pt: "A empresa confirma ou recusa seu pedido no chat." },
  "reserve.sheet.request": { en: "Request booking", he: "שליחת בקשה", es: "Solicitar reserva", fr: "Demander la réservation", ar: "طلب الحجز", ru: "Отправить запрос", de: "Buchung anfragen", pt: "Solicitar reserva" },
  "reserve.error.pickTime": { en: "Pick a date and time.", he: "בחרו תאריך ושעה.", es: "Elige fecha y hora.", fr: "Choisissez une date et une heure.", ar: "اختر التاريخ والوقت.", ru: "Выберите дату и время.", de: "Wähle Datum und Uhrzeit.", pt: "Escolha data e horário." },
  "reserve.error.past": { en: "Pick a time in the future.", he: "בחרו שעה עתידית.", es: "Elige una hora futura.", fr: "Choisissez une heure à venir.", ar: "اختر وقتًا في المستقبل.", ru: "Выберите время в будущем.", de: "Wähle eine Uhrzeit in der Zukunft.", pt: "Escolha um horário futuro." },
  "reserve.error.slotFull": { en: "That time is taken. Pick another.", he: "השעה הזו תפוסה. בחרו אחרת.", es: "Esa hora está ocupada. Elige otra.", fr: "Ce créneau est pris. Choisissez-en un autre.", ar: "هذا الوقت محجوز. اختر وقتًا آخر.", ru: "Это время занято. Выберите другое.", de: "Diese Zeit ist vergeben. Wähle eine andere.", pt: "Esse horário está ocupado. Escolha outro." },
  "reserve.error.unavailable": { en: "This service can't be booked right now.", he: "לא ניתן להזמין את השירות כרגע.", es: "Este servicio no se puede reservar ahora.", fr: "Cette prestation ne peut pas être réservée pour le moment.", ar: "لا يمكن حجز هذه الخدمة حاليًا.", ru: "На эту услугу сейчас нельзя записаться.", de: "Diese Leistung kann gerade nicht gebucht werden.", pt: "Este serviço não pode ser reservado agora." },
  "reserve.error.tooMany": { en: "You have too many open bookings here.", he: "יש לכם יותר מדי הזמנות פתוחות כאן.", es: "Tienes demasiadas reservas abiertas aquí.", fr: "Vous avez trop de réservations en cours ici.", ar: "لديك حجوزات مفتوحة كثيرة هنا.", ru: "Слишком много открытых записей.", de: "Du hast hier zu viele offene Buchungen.", pt: "Você tem reservas demais em aberto aqui." },

  // Entry points (business chat and business page)
  "commerce.entry.title": { en: "Order or book", he: "הזמנה או תור", es: "Pedir o reservar", fr: "Commander ou réserver", ar: "اطلب أو احجز", ru: "Заказ или запись", de: "Bestellen oder buchen", pt: "Pedir ou reservar" },
  "commerce.entry.order": { en: "Order", he: "הזמנה", es: "Pedir", fr: "Commander", ar: "اطلب", ru: "Заказать", de: "Bestellen", pt: "Pedir" },
  "commerce.entry.book": { en: "Book", he: "קביעת תור", es: "Reservar", fr: "Réserver", ar: "احجز", ru: "Записаться", de: "Buchen", pt: "Reservar" },
  "commerce.entry.a11y": { en: "Order or book", he: "הזמנה או תור", es: "Pedir o reservar", fr: "Commander ou réserver", ar: "اطلب أو احجز", ru: "Заказ или запись", de: "Bestellen oder buchen", pt: "Pedir ou reservar" },

  // Card buttons: confirms and refusals
  "commerce.confirm.declineTitle": { en: "Decline this order?", he: "לדחות את ההזמנה?", es: "¿Rechazar este pedido?", fr: "Refuser cette commande ?", ar: "رفض هذا الطلب؟", ru: "Отклонить заказ?", de: "Bestellung ablehnen?", pt: "Recusar este pedido?" },
  "commerce.confirm.declineReservationTitle": { en: "Decline this booking?", he: "לדחות את בקשת התור?", es: "¿Rechazar esta reserva?", fr: "Refuser cette réservation ?", ar: "رفض هذا الحجز؟", ru: "Отклонить запись?", de: "Buchung ablehnen?", pt: "Recusar esta reserva?" },
  "commerce.confirm.cancelOrderTitle": { en: "Cancel this order?", he: "לבטל את ההזמנה?", es: "¿Cancelar este pedido?", fr: "Annuler cette commande ?", ar: "إلغاء هذا الطلب؟", ru: "Отменить заказ?", de: "Bestellung stornieren?", pt: "Cancelar este pedido?" },
  "commerce.confirm.cancelReservationTitle": { en: "Cancel this booking?", he: "לבטל את התור?", es: "¿Cancelar esta reserva?", fr: "Annuler cette réservation ?", ar: "إلغاء هذا الحجز؟", ru: "Отменить запись?", de: "Buchung stornieren?", pt: "Cancelar esta reserva?" },
  "commerce.confirm.declineAction": { en: "Decline", he: "דחייה", es: "Rechazar", fr: "Refuser", ar: "رفض", ru: "Отклонить", de: "Ablehnen", pt: "Recusar" },
  "commerce.confirm.cancelAction": { en: "Yes, cancel", he: "כן, לבטל", es: "Sí, cancelar", fr: "Oui, annuler", ar: "نعم، إلغاء", ru: "Да, отменить", de: "Ja, stornieren", pt: "Sim, cancelar" },
  "commerce.confirm.keepPayment": { en: "Cancel without refund", he: "ביטול ללא החזר", es: "Cancelar sin reembolso", fr: "Annuler sans remboursement", ar: "إلغاء دون استرداد", ru: "Отменить без возврата", de: "Ohne Erstattung stornieren", pt: "Cancelar sem reembolso" },
  "commerce.confirm.keepPaymentHint": { en: "Keep the payment only if the customer never collected the order or the delivery failed.", he: "השאירו את התשלום רק אם הלקוח לא אסף את ההזמנה או שהמשלוח נכשל.", es: "Conserva el pago solo si el cliente no recogió el pedido o la entrega falló.", fr: "Ne gardez le paiement que si le client n'est jamais venu chercher la commande ou si la livraison a échoué.", ar: "احتفظ بالدفعة فقط إذا لم يستلم العميل الطلب أو فشل التوصيل.", ru: "Оставляйте оплату, только если клиент не забрал заказ или доставка не удалась.", de: "Behalte die Zahlung nur, wenn der Kunde die Bestellung nie abgeholt hat oder die Lieferung gescheitert ist.", pt: "Fique com o pagamento só se o cliente não retirou o pedido ou a entrega falhou." },
  "commerce.confirm.back": { en: "Keep it", he: "להשאיר", es: "Mantener", fr: "Conserver", ar: "إبقاء", ru: "Оставить", de: "Behalten", pt: "Manter" },
  "commerce.confirm.refundBody": { en: "A refund of the customer's payment is requested.", he: "תתבקש החזרה של תשלום הלקוח.", es: "Se solicita el reembolso del pago del cliente.", fr: "Un remboursement du paiement du client est demandé.", ar: "سيُطلب استرداد دفعة العميل.", ru: "Будет запрошен возврат оплаты клиенту.", de: "Eine Erstattung der Zahlung des Kunden wird angefordert.", pt: "O reembolso do pagamento do cliente é solicitado." },
  "commerce.confirm.body": { en: "The other side sees it on the card in the chat.", he: "הצד השני יראה זאת בכרטיס בצ׳אט.", es: "La otra parte lo verá en la tarjeta del chat.", fr: "L'autre partie le verra sur la carte dans la discussion.", ar: "سيراه الطرف الآخر على البطاقة في المحادثة.", ru: "Собеседник увидит это на карточке в чате.", de: "Die andere Seite sieht es auf der Karte im Chat.", pt: "A outra parte verá isso no cartão do chat." },
  "commerce.paymentsSoon": { en: "Payments are coming soon.", he: "תשלומים יגיעו בקרוב.", es: "Los pagos llegarán pronto.", fr: "Les paiements arrivent bientôt.", ar: "المدفوعات قادمة قريبًا.", ru: "Оплата скоро появится.", de: "Zahlungen kommen bald.", pt: "Pagamentos em breve." },
  "commerce.error.refundRequired": { en: "This order has to be refunded to cancel it.", he: "כדי לבטל את ההזמנה יש להחזיר את התשלום.", es: "Para cancelar este pedido hay que reembolsarlo.", fr: "Cette commande doit être remboursée pour être annulée.", ar: "يجب استرداد هذا الطلب لإلغائه.", ru: "Чтобы отменить заказ, нужен возврат.", de: "Diese Bestellung muss zum Stornieren erstattet werden.", pt: "Este pedido precisa ser reembolsado para ser cancelado." },
  "commerce.error.tooEarly": { en: "It's too early for that.", he: "מוקדם מדי לזה.", es: "Es demasiado pronto para eso.", fr: "C'est trop tôt pour cela.", ar: "الوقت مبكر جدًا لذلك.", ru: "Для этого ещё рано.", de: "Dafür ist es noch zu früh.", pt: "Ainda é cedo para isso." },
  "commerce.error.tooLate": { en: "It's too late to cancel.", he: "מאוחר מדי לבטל.", es: "Es demasiado tarde para cancelar.", fr: "Il est trop tard pour annuler.", ar: "فات أوان الإلغاء.", ru: "Отменить уже нельзя.", de: "Zum Stornieren ist es zu spät.", pt: "É tarde demais para cancelar." },
  "commerce.error.paymentPending": { en: "Wait until the payment finishes.", he: "המתינו לסיום התשלום.", es: "Espera a que termine el pago.", fr: "Attendez la fin du paiement.", ar: "انتظر حتى يكتمل الدفع.", ru: "Дождитесь завершения оплаты.", de: "Warte, bis die Zahlung abgeschlossen ist.", pt: "Aguarde o pagamento terminar." },
  "commerce.error.generic": { en: "Couldn't do that. Try again.", he: "הפעולה נכשלה. נסו שוב.", es: "No se pudo hacer. Inténtalo de nuevo.", fr: "Action impossible. Réessayez.", ar: "تعذّر تنفيذ ذلك. أعد المحاولة.", ru: "Не получилось. Попробуйте ещё раз.", de: "Das hat nicht geklappt. Versuch es erneut.", pt: "Não foi possível. Tente de novo." },

  // Server card labels (labelKey on order / reservation cards)
  "card.order.pay": { en: "Pay", he: "תשלום", es: "Pagar", fr: "Payer", ar: "ادفع", ru: "Оплатить", de: "Bezahlen", pt: "Pagar" },
  "card.order.placeOrder": { en: "Place order", he: "שליחת הזמנה", es: "Hacer pedido", fr: "Passer la commande", ar: "إرسال الطلب", ru: "Оформить заказ", de: "Bestellen", pt: "Fazer pedido" },
  "card.order.cancel": { en: "Cancel order", he: "ביטול הזמנה", es: "Cancelar pedido", fr: "Annuler la commande", ar: "إلغاء الطلب", ru: "Отменить заказ", de: "Bestellung stornieren", pt: "Cancelar pedido" },
  "card.order.decline": { en: "Decline order", he: "דחיית הזמנה", es: "Rechazar pedido", fr: "Refuser la commande", ar: "رفض الطلب", ru: "Отклонить заказ", de: "Bestellung ablehnen", pt: "Recusar pedido" },
  "card.order.accept": { en: "Accept order", he: "אישור הזמנה", es: "Aceptar pedido", fr: "Accepter la commande", ar: "قبول الطلب", ru: "Принять заказ", de: "Bestellung annehmen", pt: "Aceitar pedido" },
  "card.order.startPreparing": { en: "Start preparing", he: "התחלת הכנה", es: "Empezar a preparar", fr: "Commencer la préparation", ar: "بدء التحضير", ru: "Начать готовить", de: "Zubereitung starten", pt: "Começar a preparar" },
  "card.order.outForDelivery": { en: "Out for delivery", he: "יצא למשלוח", es: "En reparto", fr: "En livraison", ar: "خرج للتوصيل", ru: "Передан в доставку", de: "Unterwegs", pt: "Saiu para entrega" },
  "card.order.readyForPickup": { en: "Ready for pickup", he: "מוכן לאיסוף", es: "Listo para recoger", fr: "Prête à retirer", ar: "جاهز للاستلام", ru: "Готов к выдаче", de: "Abholbereit", pt: "Pronto para retirada" },
  "card.order.markDelivered": { en: "Mark delivered", he: "סימון כנמסר", es: "Marcar entregado", fr: "Marquer livrée", ar: "تحديد كمُسلَّم", ru: "Отметить доставленным", de: "Als geliefert markieren", pt: "Marcar como entregue" },
  "card.order.markPickedUp": { en: "Mark picked up", he: "סימון כנאסף", es: "Marcar recogido", fr: "Marquer retirée", ar: "تحديد كمُستلَم", ru: "Отметить выданным", de: "Als abgeholt markieren", pt: "Marcar como retirado" },
  "card.order.total": { en: "Total", he: "סה״כ", es: "Total", fr: "Total", ar: "الإجمالي", ru: "Итого", de: "Gesamt", pt: "Total" },
  "card.order.delivery": { en: "Delivery", he: "משלוח", es: "Entrega", fr: "Livraison", ar: "توصيل", ru: "Доставка", de: "Lieferung", pt: "Entrega" },
  "card.order.pickup": { en: "Pickup", he: "איסוף", es: "Recogida", fr: "Retrait", ar: "استلام", ru: "Самовывоз", de: "Abholung", pt: "Retirada" },
  "card.order.note": { en: "Note", he: "הערה", es: "Nota", fr: "Note", ar: "ملاحظة", ru: "Комментарий", de: "Hinweis", pt: "Nota" },
  "card.order.unavailable": { en: "Unavailable", he: "לא זמין", es: "No disponible", fr: "Indisponible", ar: "غير متاح", ru: "Недоступно", de: "Nicht verfügbar", pt: "Indisponível" },
  "card.order.paymentsSoon": { en: "Payments are coming soon", he: "תשלומים יגיעו בקרוב", es: "Los pagos llegarán pronto", fr: "Les paiements arrivent bientôt", ar: "المدفوعات قادمة قريبًا", ru: "Оплата скоро появится", de: "Zahlungen kommen bald", pt: "Pagamentos em breve" },
  "card.order.waitingForPayment": { en: "Waiting for payment", he: "ממתין לתשלום", es: "Esperando el pago", fr: "En attente du paiement", ar: "بانتظار الدفع", ru: "Ожидается оплата", de: "Warten auf Zahlung", pt: "Aguardando pagamento" },
  "card.order.draft": { en: "Not sent to the business yet", he: "עדיין לא נשלח לעסק", es: "Aún no enviado a la empresa", fr: "Pas encore envoyée à l'entreprise", ar: "لم يُرسل إلى النشاط بعد", ru: "Ещё не отправлен компании", de: "Noch nicht an das Geschäft gesendet", pt: "Ainda não enviado à empresa" },
  "card.order.refundRequested": { en: "Refund requested", he: "התבקש החזר", es: "Reembolso solicitado", fr: "Remboursement demandé", ar: "طُلب الاسترداد", ru: "Запрошен возврат", de: "Erstattung angefordert", pt: "Reembolso solicitado" },
  "card.order.receipt": { en: "Receipt · Order #{number}", he: "קבלה · הזמנה #{number}", es: "Recibo · Pedido n.º {number}", fr: "Reçu · Commande n° {number}", ar: "إيصال · الطلب رقم {number}", ru: "Чек · Заказ №{number}", de: "Beleg · Bestellung #{number}", pt: "Recibo · Pedido nº {number}" },
  "card.order.number": { en: "Order #{number}", he: "הזמנה #{number}", es: "Pedido n.º {number}", fr: "Commande n° {number}", ar: "الطلب رقم {number}", ru: "Заказ №{number}", de: "Bestellung #{number}", pt: "Pedido nº {number}" },
  "card.reservation.cancel": { en: "Cancel booking", he: "ביטול תור", es: "Cancelar reserva", fr: "Annuler la réservation", ar: "إلغاء الحجز", ru: "Отменить запись", de: "Buchung stornieren", pt: "Cancelar reserva" },
  "card.reservation.confirm": { en: "Confirm", he: "אישור", es: "Confirmar", fr: "Confirmer", ar: "تأكيد", ru: "Подтвердить", de: "Bestätigen", pt: "Confirmar" },
  "card.reservation.decline": { en: "Decline", he: "דחייה", es: "Rechazar", fr: "Refuser", ar: "رفض", ru: "Отклонить", de: "Ablehnen", pt: "Recusar" },
  "card.reservation.markCompleted": { en: "Mark completed", he: "סימון כהושלם", es: "Marcar completada", fr: "Marquer terminée", ar: "تحديد كمكتمل", ru: "Отметить выполненной", de: "Als erledigt markieren", pt: "Marcar como concluída" },
  "card.reservation.noShow": { en: "No-show", he: "לא הגיע", es: "No se presentó", fr: "Absent", ar: "لم يحضر", ru: "Не пришёл", de: "Nicht erschienen", pt: "Não compareceu" },
  "card.reservation.party": { en: "People", he: "אנשים", es: "Personas", fr: "Personnes", ar: "الأشخاص", ru: "Человек", de: "Personen", pt: "Pessoas" },
  "card.reservation.price": { en: "Price", he: "מחיר", es: "Precio", fr: "Prix", ar: "السعر", ru: "Цена", de: "Preis", pt: "Preço" },
  "card.reservation.respond": { en: "Confirm or decline this request", he: "אשרו או דחו את הבקשה", es: "Confirma o rechaza esta solicitud", fr: "Confirmez ou refusez cette demande", ar: "أكّد هذا الطلب أو ارفضه", ru: "Подтвердите или отклоните запрос", de: "Bestätige oder lehne diese Anfrage ab", pt: "Confirme ou recuse esta solicitação" },
  "card.reservation.waiting": { en: "Waiting for the business to confirm", he: "ממתין לאישור העסק", es: "Esperando la confirmación de la empresa", fr: "En attente de la confirmation de l'entreprise", ar: "بانتظار تأكيد النشاط", ru: "Ждём подтверждения компании", de: "Warten auf Bestätigung des Geschäfts", pt: "Aguardando a confirmação da empresa" },

  "card.orderStatus.draft": { en: "Draft", he: "טיוטה", es: "Borrador", fr: "Brouillon", ar: "مسودة", ru: "Черновик", de: "Entwurf", pt: "Rascunho" },
  "card.orderStatus.awaiting_payment": { en: "Awaiting payment", he: "ממתין לתשלום", es: "Pendiente de pago", fr: "Paiement en attente", ar: "بانتظار الدفع", ru: "Ждёт оплаты", de: "Zahlung ausstehend", pt: "Aguardando pagamento" },
  "card.orderStatus.paid": { en: "Paid", he: "שולם", es: "Pagado", fr: "Payée", ar: "مدفوع", ru: "Оплачен", de: "Bezahlt", pt: "Pago" },
  "card.orderStatus.received": { en: "Accepted", he: "התקבל", es: "Aceptado", fr: "Acceptée", ar: "مقبول", ru: "Принят", de: "Angenommen", pt: "Aceito" },
  "card.orderStatus.preparing": { en: "Preparing", he: "בהכנה", es: "En preparación", fr: "En préparation", ar: "قيد التحضير", ru: "Готовится", de: "In Zubereitung", pt: "Em preparo" },
  "card.orderStatus.out_for_delivery": { en: "Out for delivery", he: "במשלוח", es: "En reparto", fr: "En livraison", ar: "في الطريق", ru: "В доставке", de: "Unterwegs", pt: "Saiu para entrega" },
  "card.orderStatus.ready": { en: "Ready for pickup", he: "מוכן לאיסוף", es: "Listo para recoger", fr: "Prête à retirer", ar: "جاهز للاستلام", ru: "Готов к выдаче", de: "Abholbereit", pt: "Pronto para retirada" },
  "card.orderStatus.delivered": { en: "Delivered", he: "נמסר", es: "Entregado", fr: "Livrée", ar: "تم التسليم", ru: "Доставлен", de: "Geliefert", pt: "Entregue" },
  "card.orderStatus.completed": { en: "Completed", he: "הושלם", es: "Completado", fr: "Terminée", ar: "مكتمل", ru: "Выполнен", de: "Abgeschlossen", pt: "Concluído" },
  "card.orderStatus.cancelled": { en: "Cancelled", he: "בוטל", es: "Cancelado", fr: "Annulée", ar: "ملغى", ru: "Отменён", de: "Storniert", pt: "Cancelado" },
  "card.orderStatus.expired": { en: "Expired", he: "פג תוקף", es: "Caducado", fr: "Expirée", ar: "منتهي", ru: "Истёк", de: "Abgelaufen", pt: "Expirado" },
  "card.orderStatus.refunded": { en: "Refunded", he: "הוחזר", es: "Reembolsado", fr: "Remboursée", ar: "مسترد", ru: "Возвращён", de: "Erstattet", pt: "Reembolsado" },
  "card.reservationStatus.requested": { en: "Requested", he: "התבקש", es: "Solicitada", fr: "Demandée", ar: "مطلوب", ru: "Запрошена", de: "Angefragt", pt: "Solicitada" },
  "card.reservationStatus.confirmed": { en: "Confirmed", he: "אושר", es: "Confirmada", fr: "Confirmée", ar: "مؤكد", ru: "Подтверждена", de: "Bestätigt", pt: "Confirmada" },
  "card.reservationStatus.declined": { en: "Declined", he: "נדחה", es: "Rechazada", fr: "Refusée", ar: "مرفوض", ru: "Отклонена", de: "Abgelehnt", pt: "Recusada" },
  "card.reservationStatus.completed": { en: "Completed", he: "הושלם", es: "Completada", fr: "Terminée", ar: "مكتمل", ru: "Выполнена", de: "Erledigt", pt: "Concluída" },
  "card.reservationStatus.no_show": { en: "No-show", he: "לא הגיע", es: "No se presentó", fr: "Absent", ar: "لم يحضر", ru: "Неявка", de: "Nicht erschienen", pt: "Não compareceu" },
  "card.reservationStatus.cancelled": { en: "Cancelled", he: "בוטל", es: "Cancelada", fr: "Annulée", ar: "ملغى", ru: "Отменена", de: "Storniert", pt: "Cancelada" },
} satisfies Record<string, Translations>;

export type OrderStringKey = keyof typeof STRINGS;

/** The word for `key` in `language`, English when missing; null when `key` is not one of these. */
export function orderString(language: string, key: string): string | null {
  const entry = (STRINGS as Record<string, Translations>)[key];
  if (!entry) {
    return null;
  }
  return entry[language as AppLanguageCode] ?? entry.en;
}
